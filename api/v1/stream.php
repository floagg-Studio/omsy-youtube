<?php
header('Content-Type: application/json; charset=utf-8');

$channel = __Youtube->normalize($_GET['channel'] ?? '');
if ($channel === null) {
	http_response_code(400);
	echo json_encode(['error' => 'Paramètre channel invalide']);
	exit;
}

$id = __Youtube->resolve_channel($channel);
if ($id === '') {
	http_response_code(404);
	echo json_encode(['error' => 'Chaîne introuvable']);
	exit;
}

$stream = $id === null ? null : __Youtube->get_stream($channel);
if ($stream === null) {
	http_response_code(502);
	echo json_encode(['error' => 'Erreur API YouTube']);
	exit;
}

echo json_encode($stream);