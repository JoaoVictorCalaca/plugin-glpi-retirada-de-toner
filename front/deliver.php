<?php

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Tonerqr\Profile;
use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\StockService;
use GlpiPlugin\Tonerqr\TokenService;

include '../../../inc/includes.php';

Session::checkLoginUser();

// A URL desta página carrega o token do QR: não vai em Referer nem fica em cache.
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

$users_id = (int) Session::getLoginUserID();

/**
 * Aceita o código puro ("id.token.hmac") ou a URL inteira do QR (leitor USB e colagem manual).
 * Devolve '' quando não for um conteúdo no formato esperado; nada do que vem do usuário é
 * usado antes dessa validação estrita.
 */
$extract = static function (string $raw): string {
    $raw = trim($raw);
    if (strpos($raw, 't=') !== false) {
        $query = (string) parse_url($raw, PHP_URL_QUERY);
        parse_str($query, $params);
        $raw = trim((string) ($params['t'] ?? ''));
    }
    return TokenService::parsePayload($raw) !== null ? $raw : '';
};

$messages = static function (): array {
    return [
        Request::STATE_READY               => ['info',    __('QR válido. Confira os dados e confirme a entrega.', 'tonerqr')],
        Request::STATE_INVALID             => ['danger',  __('Assinatura inválida: o QR foi adulterado, está incompleto ou foi substituído por um mais novo. Não entregue.', 'tonerqr')],
        Request::STATE_QR_EXPIRED          => ['warning', __('QR expirado. Peça ao solicitante para gerar um novo QR na requisição.', 'tonerqr')],
        Request::STATE_ALREADY_DELIVERED   => ['success', __('Esta requisição já foi entregue. Nenhuma nova baixa de estoque foi feita.', 'tonerqr')],
        Request::STATE_CANCELLED           => ['danger',  __('Requisição cancelada pelo solicitante. Não entregue.', 'tonerqr')],
        Request::STATE_RESERVATION_EXPIRED => ['danger',  __('A reserva venceu. O solicitante precisa fazer uma nova requisição.', 'tonerqr')],
        Request::STATE_NO_PERMISSION       => ['danger',  __('Você não tem permissão para confirmar entregas desta requisição.', 'tonerqr')],
        Request::STATE_SAME_USER           => ['danger',  __('O solicitante não pode confirmar a própria requisição. Outro almoxarife deve fazê-lo.', 'tonerqr')],
        Request::STATE_EMPTY_REQUIRED      => ['danger',  __('Confirme o recebimento do toner vazio do mesmo modelo para concluir a troca.', 'tonerqr')],
        Request::STATE_NO_STOCK            => ['danger',  __('Não há saldo físico deste toner no estoque. A entrega não pode ser confirmada.', 'tonerqr')],
        Request::STATE_BLOCKED             => ['danger',  __('Muitas leituras inválidas seguidas. Aguarde alguns minutos antes de tentar de novo.', 'tonerqr')],
        Request::STATE_ERROR               => ['danger',  __('Não foi possível concluir a entrega. Nada foi alterado; tente novamente.', 'tonerqr')],
    ];
};

// ---- Confirmação (POST + CSRF verificado pelo núcleo) -----------------------

if (isset($_POST['confirm'])) {
    $t = $extract((string) ($_POST['t'] ?? ''));
    if ($t === '') {
        Html::displayRightError();
    }
    $res = Request::deliver($t, $users_id, true, !empty($_POST['empty_returned']));
    if ($res['ok']) {
        Session::addMessageAfterRedirect(__('Entrega confirmada e estoque baixado.', 'tonerqr'));
    } else {
        [$level, $text] = $messages()[$res['state']] ?? ['danger', __('Entrega não confirmada.', 'tonerqr')];
        Session::addMessageAfterRedirect(htmlspecialchars($text), false, $level === 'danger' ? ERROR : WARNING);
    }
    Html::redirect(Plugin::getWebDir('tonerqr') . '/front/deliver.php?t=' . urlencode($t));
}

// ---- Telas (GET: nunca altera estoque) ---------------------------------------

if (!Profile::hasRight(Profile::RIGHT_DELIVER)) {
    Html::displayRightError();
}

Html::header(__('Entrega de toner', 'tonerqr'), $_SERVER['PHP_SELF'], 'assets', Request::class);

$deliverUrl = Plugin::getWebDir('tonerqr') . '/front/deliver.php';

$raw = (string) ($_GET['t'] ?? '');
if ($raw === '') {
    // Sem token: leitor por câmera (celular) e entrada manual / leitor USB
    TemplateRenderer::getInstance()->display('@tonerqr/deliver.html.twig', [
        'mode'        => 'reader',
        'deliver_url' => $deliverUrl,
        'js_url'      => Plugin::getWebDir('tonerqr') . '/public/js',
        'blocked'     => Request::isBlocked($users_id),
        'js_version'  => PLUGIN_TONERQR_VERSION,
    ]);
    Html::footer();
    return;
}

$t = $extract($raw);
if ($t === '') {
    // Conteúdo fora do formato: conta como leitura inválida, sem associar a nenhuma requisição
    $res = Request::scan('', $users_id);
} else {
    $res = Request::scan($t, $users_id);
}

$vars = [
    'mode'        => 'result',
    'state'       => $res['state'],
    'level'       => ($messages()[$res['state']] ?? ['danger', ''])[0],
    'message'     => ($messages()[$res['state']] ?? ['danger', ''])[1],
    'can_confirm' => $res['state'] === Request::STATE_READY,
    'token'       => $t,
    'deliver_url' => $deliverUrl,
    'details'     => null,
];

// Dados da requisição só aparecem quando a assinatura foi validada e o usuário pode entregar
if ($res['row'] !== null && $res['state'] !== Request::STATE_NO_PERMISSION) {
    $f = $res['row'];

    $name = static function (string $itemtype, int $items_id, string $field = 'name'): string {
        $item = new $itemtype();
        return $item->getFromDB($items_id) ? (string) ($item->fields[$field] ?? '') : '';
    };

    $printer = new Printer();
    $printer->getFromDB((int) $f['printers_id']);
    $cid = (int) $f['cartridgeitems_id'];

    $vars['details'] = [
        'id'            => (int) $f['id'],
        'requester'     => getUserName((int) $f['users_id']),
        'printer'       => (string) ($printer->fields['name'] ?? ''),
        'serial'        => (string) ($printer->fields['serial'] ?? ''),
        'sector'        => Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id']),
        'location'      => (int) ($printer->fields['locations_id'] ?? 0) > 0
            ? Dropdown::getDropdownName('glpi_locations', (int) $printer->fields['locations_id'])
            : '',
        'toner'         => $name('CartridgeItem', $cid),
        'physical'      => StockService::getPhysicalStock($cid),
        'reserved'      => StockService::getReservedCount($cid),
        'summary'       => StockService::getSummary($cid),
        'labels'        => StockService::getSummaryLabels(),
        'threshold'     => Cartridge::getAlarmThreshold($cid),
        'target'        => Cartridge::getStockTarget($cid),
        'delivered_by'  => (int) $f['delivered_by'] > 0 ? getUserName((int) $f['delivered_by']) : '',
        'delivered_at'  => $f['delivered_at'],
    ];
}

TemplateRenderer::getInstance()->display('@tonerqr/deliver.html.twig', $vars);

Html::footer();
