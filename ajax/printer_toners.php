<?php

use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\StockService;

include '../../../inc/includes.php';

header('Content-Type: application/json; charset=UTF-8');
Html::header_nocache();

Session::checkLoginUser();

// Só quem pode criar requisição consulta toners de uma impressora.
if (!Request::canCreate()) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$printers_id = (int) ($_GET['printers_id'] ?? 0);

$printer = new Printer();
if (
    $printers_id <= 0
    || !$printer->getFromDB($printers_id)
    || !Session::haveAccessToEntity((int) $printer->fields['entities_id'])
) {
    echo json_encode(['toners' => []]);
    exit;
}

echo json_encode([
    'toners' => StockService::getAvailableToners($printers_id),
    'labels' => StockService::getSummaryLabels(),
], JSON_UNESCAPED_UNICODE);
