# omsy-youtube

Module **YouTube** pour la plateforme Omsy (floagg Studio) : savoir si une chaîne est **en direct** et récupérer les infos du live (titre, viewers, début, langue, miniature…) via la YouTube Data API v3, avec cache Redis pour économiser le quota.

Équivalent de `omsy-twitch`, adapté aux contraintes de YouTube.

## Fonctionnalités

- Statut live / hors ligne d'une chaîne
- Infos du live : titre, viewers, début, langue, contenu réservé aux adultes, miniature, lien
- Accepte un **ID de chaîne** (`UC…`) ou un **handle** (`@nom`)
- Détection du live **sans `search.list`** (100 unités) : ~2 unités par chaîne
- Plusieurs chaînes en une fois (`get_streams`), `videos.list` groupé par paquets de 50
- Cache des lives (y compris « hors ligne ») avec TTL configurable
- Cache des handles → ID (24 h) et des handles inconnus (1 h)
- Clé API envoyée en en-tête (`X-Goog-Api-Key`), jamais dans l'URL

## Structure

```
omsy-youtube/
├── main.php            # Classe Youtube (appels API, résolution handle, cache)
└── api/
    ├── prm.json        # Méthodes HTTP autorisées par route
    └── v1/stream.php   # Endpoint JSON : statut d'une chaîne
```

## Prérequis

- PHP avec l'extension `curl`
- **Redis** (extension `phpredis`), exposé via `__OmsyRedis`
- Le noyau Omsy (`__OmsyMain`)
- Un projet sur la [Google Cloud Console](https://console.cloud.google.com/) avec **YouTube Data API v3** activée et une **clé API**

## Configuration

Renseignez `__OmsyMain->__Applications->youtube` :

```xml
<applications>
	<youtube>
		<key>votre_cle_api</key>
		<ttl>60</ttl>
	</youtube>
</applications>
```

| Clé   | Description                                              |
|-------|----------------------------------------------------------|
| `key` | Clé API Google (à restreindre à l'API YouTube Data v3)   |
| `ttl` | Durée du cache des lives en secondes (défaut : `60`)     |

Aucun OAuth ni scope : les données publiques n'exigent qu'une clé API.

## Utilisation

### Via l'API

```
POST v1/stream?channel=<UC…|@handle>
```

Réponse, chaîne en direct :

```json
{
  "live": true,
  "channelId": "UCxxxxxxxxxxxxxxxxxxxxxx",
  "name": "Ma chaîne",
  "title": "Titre du live",
  "videoId": "abcdEFGhijk",
  "url": "https://www.youtube.com/watch?v=abcdEFGhijk",
  "viewers": 1234,
  "startedAt": "2026-01-01T18:00:00Z",
  "language": "fr",
  "mature": false,
  "thumbnail": "https://i.ytimg.com/vi/abcdEFGhijk/maxresdefault.jpg"
}
```

Chaîne hors ligne : `{ "live": false }`

| Code | Réponse                       | Signification                      |
|------|-------------------------------|------------------------------------|
| 400  | `Paramètre channel invalide`  | ID ou handle absent / mal formé    |
| 404  | `Chaîne introuvable`          | Le handle n'existe pas             |
| 502  | `Erreur API YouTube`          | Échec de l'appel (quota, clé…)     |

### Via PHP

```php
// Une chaîne (ID ou handle)
$stream = __Youtube->get_stream('@handle');

// Plusieurs chaînes, résultat indexé par entrée normalisée
$streams = __Youtube->get_streams(['@handle1', 'UCxxxxxxxxxxxxxxxxxxxxxx']);
```

## Fonctionnement du cache

| Clé Redis                 | Contenu                         | Durée                   |
|---------------------------|---------------------------------|-------------------------|
| `youtube:handle:<@h>`     | ID de chaîne (ou `-` si inconnu)| 24 h (1 h si inconnu)   |
| `youtube:stream:<UC…>`    | Infos du live (ou hors ligne)   | `ttl` (60 s par défaut) |

## Quota

Quota par défaut : 10 000 unités/jour.

| Appel                       | Coût       |
|-----------------------------|------------|
| `playlistItems.list`        | 1 / chaîne |
| `videos.list` (≤ 50 vidéos) | 1          |
| `channels.list` (handle)    | 1 (une fois, puis caché) |

Soit ~2 unités par chaîne et par rafraîchissement.

## Différences avec omsy-twitch

- Pas de token ni de verrou : une clé API suffit.
- Pas de requête unique pour N chaînes : 1 appel `playlistItems` par chaîne, puis un `videos.list` groupé.
- Pas de champ `game` (YouTube n'a pas d'équivalent fiable).
- `viewers` peut être `null` si le streamer masque le compteur.
- Un live qui vient de démarrer peut mettre quelques minutes à apparaître dans la playlist « uploads ». Les lives non répertoriés ou privés ne sont pas détectés. Pour une détection plus exhaustive, `search.list?eventType=live` existe mais coûte 100 unités par appel.

## Licence

© floagg Studio. Tous droits réservés, sauf mention contraire.