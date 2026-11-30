<?php
header('Content-Type: application/json; charset=utf-8');

$channel = __Youtube->normalize($_GET['channel'] ?? '');
if ($channel === null) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre channel invalide']);
	exit;
}

$count = isset($_GET['count']) ? (int) $_GET['count'] : 4;
if ($count < 1 || $count > 10) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre count invalide (1 à 10)']);
	exit;
}

$id = __Youtube->resolve_channel($channel);
if ($id === '') {
	http_response_code(404);
	echo json_encode(['error' => 'Chaîne introuvable']);
	exit;
}

$videos = $id === null ? null : __Youtube->get_videos($channel, $count);
if ($videos === null) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API YouTube']);
	exit;
}

echo json_encode(['videos' => $videos]);