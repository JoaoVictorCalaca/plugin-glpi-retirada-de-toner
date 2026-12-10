<?php

use GlpiPlugin\Tonerqr\Request;

// O token CSRF chega no cabeçalho X-Glpi-Csrf-Token e é verificado pelo núcleo.
include '../../../inc/includes.php';

header('Content-Type: application/json; charset=UTF-8');
Html::header_nocache();

Session::checkLoginUser();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$res = Request::reissueQr((int) ($_POST['id'] ?? 0), (int) Session::getLoginUserID());
if (!$res['ok']) {
    http_response_code(422);
    echo json_encode(['errors' => $res['errors']], JSON_UNESCAPED_UNICODE);
    exit;
}

echo json_encode([
    'image'      => $res['qr']['qr'],
    'url'        => $res['qr']['url'],
    'expires_at' => $res['qr']['expires_at'],
    'remaining'  => max(0, strtotime($res['qr']['expires_at']) - time()),
], JSON_UNESCAPED_UNICODE);
