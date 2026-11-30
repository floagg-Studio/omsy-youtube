<?php
class Youtube {
	const API = 'https://www.googleapis.com/youtube/v3';

	function __construct() {
		define('__Youtube', $this);
	}

	private function cfg() {
		return __OmsyMain->__Applications->youtube; // ->key ->ttl (TTL cache streams, ex: 60)
	}

	private function redis(): Redis {
		return __OmsyRedis;
	}

	function http(string $method, string $url, array $headers = [], ?string $body = null): array {
		$respHeaders = [];
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CUSTOMREQUEST  => $method,
			CURLOPT_HTTPHEADER     => $headers,
			CURLOPT_TIMEOUT        => 8,
			CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$respHeaders) {
				$p = explode(':', $h, 2);
				if (count($p) === 2) $respHeaders[strtolower(trim($p[0]))] = trim($p[1]);
				return strlen($h);
			},
		]);
		if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		$res  = curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		return [$code, $res ? json_decode($res, true) : null, $respHeaders];
	}

	/** Appel à YouTube Data API v3 (clé API passée en en-tête, jamais dans l'URL) */
	function api(string $endpoint, array $query = []): array {
		$url = self::API . $endpoint . ($query ? '?' . http_build_query($query) : '');
		return $this->http('GET', $url, [
			'X-Goog-Api-Key: ' . (string) $this->cfg()->key,
		]);
	}

	/** ID de chaîne : UC + 22 caractères (sensible à la casse) */
	function valid_channel_id(string $id): bool {
		return (bool) preg_match('/^UC[A-Za-z0-9_-]{22}$/', $id);
	}

	/** Handle normalisé (@minuscules) */
	function valid_handle(string $h): bool {
		return (bool) preg_match('/^@[a-z0-9._-]{3,30}$/', $h);
	}

	/**
	 * Normalise l'entrée : ID de chaîne tel quel, handle en "@minuscules".
	 * Retourne null si le format est invalide.
	 */
	function normalize(string $in): ?string {
		$in = trim($in);
		if ($this->valid_channel_id($in)) return $in;
		$h = '@' . strtolower(ltrim($in, '@'));
		return $this->valid_handle($h) ? $h : null;
	}

	/**
	 * Convertit une entrée normalisée en ID de chaîne.
	 * Retourne : l'ID | '' si la chaîne n'existe pas | null en cas d'erreur API
	 * (les handles sont cachés 24 h, les inconnus 1 h pour ne pas griller le quota)
	 */
	function resolve_channel(string $channel): ?string {
		if ($this->valid_channel_id($channel)) return $channel;
		if (!$this->valid_handle($channel)) return '';

		$r   = $this->redis();
		$key = "youtube:handle:$channel";
		if (($cached = $r->get($key)) !== false) return $cached === '-' ? '' : $cached;

		[$code, $data] = $this->api('/channels', ['part' => 'id', 'forHandle' => $channel]);
		if ($code !== 200) return null;

		$id = $data['items'][0]['id'] ?? '';
		$r->setex($key, $id ? 86400 : 3600, $id ?: '-');
		return $id;
	}

	/**
	 * Infos d'un live. Retourne :
	 *   ['live' => false]  si hors ligne
	 *   ['live' => true, title, viewers, startedAt, thumbnail, videoId, ...]
	 *   null               en cas d'erreur API ou d'entrée invalide
	 */
	function get_stream(string $channel): ?array {
		$c = $this->normalize($channel);
		if ($c === null) return null;
		return $this->get_streams([$c])[$c] ?? null;
	}

	/**
	 * Plusieurs chaînes d'un coup. Retourne [entrée normalisée => infos].
	 * Les chaînes en erreur API sont absentes du résultat (et jamais cachées).
	 */
	function get_streams(array $channels): array {
		// 1. entrée -> ID de chaîne
		$map = [];
		foreach (array_unique($channels) as $c) {
			$c = $this->normalize((string) $c);
			if ($c === null) continue;
			$id = $this->resolve_channel($c);
			if ($id) $map[$c] = $id;
		}
		if (!$map) return [];

		// 2. Ce qui est déjà en cache (un seul aller-retour Redis)
		$r       = $this->redis();
		$ids     = array_values(array_unique($map));
		$cached  = $r->mGet(array_map(fn($i) => "youtube:stream:$i", $ids));
		$byId    = [];
		$missing = [];
		foreach ($ids as $i => $id) {
			if ($cached[$i] !== false) $byId[$id] = json_decode($cached[$i], true);
			else $missing[] = $id;
		}

		// 3. Le reste auprès de YouTube
		if ($missing) {
			$ttl = (int) ($this->cfg()->ttl ?? 60);
			foreach ($this->fetch_live($missing) as $id => $info) {
				$byId[$id] = $info;
				$r->setex("youtube:stream:$id", $ttl, json_encode($info)); // on cache aussi le "hors ligne"
			}
		}

		$out = [];
		foreach ($map as $in => $id) {
			if (isset($byId[$id])) $out[$in] = $byId[$id];
		}
		return $out;
	}

	/**
	 * Détecte les lives sans passer par search.list (100 unités de quota) :
	 *   playlistItems.list sur la playlist "uploads" (UC... -> UU...)  = 1 unité / chaîne
	 *   videos.list sur tous les IDs récupérés (50 max par appel)       = 1 unité / paquet
	 * Retourne [channelId => infos] uniquement pour les chaînes vérifiées avec succès.
	 */
	private function fetch_live(array $ids): array {
		$checked  = [];
		$owner    = []; // videoId => channelId
		$videoIds = [];

		foreach ($ids as $id) {
			[$code, $data] = $this->api('/playlistItems', [
				'part'       => 'contentDetails',
				'playlistId' => 'UU' . substr($id, 2),
				'maxResults' => 10,
			]);
			if ($code === 404) { $checked[$id] = true; continue; } // chaîne sans aucune vidéo
			if ($code !== 200 || !isset($data['items'])) continue;

			$checked[$id] = true;
			foreach ($data['items'] as $it) {
				$v = $it['contentDetails']['videoId'] ?? null;
				if ($v) { $owner[$v] = $id; $videoIds[] = $v; }
			}
		}

		$live = [];
		foreach (array_chunk(array_values(array_unique($videoIds)), 50) as $chunk) {
			[$code, $data] = $this->api('/videos', [
				'part' => 'snippet,contentDetails,liveStreamingDetails',
				'id'   => implode(',', $chunk),
			]);

			if ($code !== 200 || !isset($data['items'])) {
				// on ne peut pas conclure "hors ligne" pour ces chaînes
				foreach ($chunk as $v) unset($checked[$owner[$v]]);
				continue;
			}

			foreach ($data['items'] as $v) {
				if (($v['snippet']['liveBroadcastContent'] ?? '') !== 'live') continue;
				$cid = $owner[$v['id']] ?? $v['snippet']['channelId'];
				$f   = $this->format_stream($v);
				// plusieurs lives simultanés : on garde le plus regardé
				if (!isset($live[$cid]) || ($f['viewers'] ?? 0) > ($live[$cid]['viewers'] ?? 0)) $live[$cid] = $f;
			}
		}

		$out = [];
		foreach ($checked as $id => $_) $out[$id] = $live[$id] ?? ['live' => false];
		return $out;
	}

	/**
	 * Dernières vidéos publiées d'une chaîne (ID ou handle), les plus récentes d'abord.
	 * Retourne [] si la chaîne n'a aucune vidéo, null en cas d'erreur API ou d'entrée invalide.
	 * Coût : 2 unités de quota (playlistItems + videos.list), puis cache Redis.
	 * Les vidéos privées/supprimées et les premières/lives programmés ("upcoming") sont ignorés.
	 */
	function get_videos(string $channel, int $count = 4): ?array {
		$c = $this->normalize($channel);
		if ($c === null) return null;
		$id = $this->resolve_channel($c);
		if (!$id) return null;

		$count = max(1, min(10, $count));
		$r     = $this->redis();
		$key   = "youtube:videos:$id:$count";

		if (($cached = $r->get($key)) !== false) return json_decode($cached, true);

		// On demande une marge : certaines entrées de la playlist peuvent être privées ou supprimées
		[$code, $data] = $this->api('/playlistItems', [
			'part'       => 'contentDetails',
			'playlistId' => 'UU' . substr($id, 2),
			'maxResults' => min(50, $count + 10),
		]);
		if ($code === 404) $items = []; // chaîne sans aucune vidéo
		elseif ($code !== 200 || !isset($data['items'])) return null;
		else $items = $data['items'];

		$ids = [];
		foreach ($items as $it) {
			if (!empty($it['contentDetails']['videoId'])) $ids[] = $it['contentDetails']['videoId'];
		}

		$out = [];
		if ($ids) {
			[$code, $data] = $this->api('/videos', [
				'part' => 'snippet,contentDetails,statistics',
				'id'   => implode(',', $ids),
			]);
			if ($code !== 200 || !isset($data['items'])) return null;

			$byId = [];
			foreach ($data['items'] as $v) $byId[$v['id']] = $v;

			// videos.list ne garantit pas l'ordre : on suit celui de la playlist (plus récent d'abord)
			foreach ($ids as $vid) {
				$v = $byId[$vid] ?? null;
				if (!$v || ($v['snippet']['liveBroadcastContent'] ?? '') === 'upcoming') continue;
				$out[] = $this->format_video($v);
				if (count($out) >= $count) break;
			}
		}

		$r->setex($key, (int) ($this->cfg()->ttl_videos ?? 600), json_encode($out));
		return $out;
	}

	private function format_video(array $v): array {
		$s = $v['snippet'];
		return [
			'id'          => $v['id'],
			'url'         => 'https://www.youtube.com/watch?v=' . $v['id'],
			'title'       => $s['title'],
			'publishedAt' => $s['publishedAt'],
			'thumbnail'   => $this->best_thumb($s['thumbnails'] ?? []),
			'duration'    => $this->iso_seconds($v['contentDetails']['duration'] ?? ''), // secondes (utile pour filtrer les Shorts)
			'views'       => isset($v['statistics']['viewCount']) ? (int) $v['statistics']['viewCount'] : null, // absent si masqué
			'live'        => ($s['liveBroadcastContent'] ?? '') === 'live',
		];
	}

	/** Durée ISO 8601 (PT1H2M3S) -> secondes */
	private function iso_seconds(string $iso): ?int {
		try { $d = new DateInterval($iso); } catch (Exception $e) { return null; }
		return $d->d * 86400 + $d->h * 3600 + $d->i * 60 + $d->s;
	}

	/** Meilleure miniature disponible */
	private function best_thumb(array $th): ?string {
		return ($th['maxres'] ?? $th['standard'] ?? $th['high'] ?? $th['medium'] ?? $th['default'] ?? [])['url'] ?? null;
	}

	private function format_stream(array $v): array {
		$s  = $v['snippet'];
		$ld = $v['liveStreamingDetails'] ?? [];
		$thumb = $this->best_thumb($s['thumbnails'] ?? []);

		return [
			'live'      => true,
			'channelId' => $s['channelId'],
			'name'      => $s['channelTitle'],
			'title'     => $s['title'],
			'videoId'   => $v['id'],
			'url'       => 'https://www.youtube.com/watch?v=' . $v['id'],
			'viewers'   => isset($ld['concurrentViewers']) ? (int) $ld['concurrentViewers'] : null, // absent si masqué
			'startedAt' => $ld['actualStartTime'] ?? null,
			'language'  => $s['defaultAudioLanguage'] ?? $s['defaultLanguage'] ?? null,
			'mature'    => ($v['contentDetails']['contentRating']['ytRating'] ?? '') === 'ytAgeRestricted',
			'thumbnail' => $thumb,
		];
	}
}