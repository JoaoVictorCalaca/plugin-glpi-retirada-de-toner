<?php

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Tonerqr\Profile;
use GlpiPlugin\Tonerqr\QrService;
use GlpiPlugin\Tonerqr\Request;

include '../../../inc/includes.php';

Session::checkLoginUser();

// A página de detalhe mostra o QR vigente: sem cache nem Referer.
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');

if (!Request::canView()) {
    Html::displayRightError();
}

$users_id = (int) Session::getLoginUserID();

// ---- Ações (POST). O token CSRF é verificado pelo núcleo (csrf_compliant). ----

if (isset($_POST['add'])) {
    if (!Request::canCreate()) {
        Html::displayRightError();
    }
    $res = Request::createFor(
        $users_id,
        (int) ($_POST['printers_id'] ?? 0),
        (int) ($_POST['cartridgeitems_id'] ?? 0),
        trim((string) ($_POST['comment'] ?? ''))
    );
    if ($res['ok']) {
        Session::addMessageAfterRedirect(__('Requisição criada. Apresente o QR no almoxarifado.', 'tonerqr'));
        Html::redirect(Request::getFormURLWithID($res['id']));
    }
    foreach ($res['errors'] as $error) {
        Session::addMessageAfterRedirect(htmlspecialchars($error), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['cancel'])) {
    $id  = (int) ($_POST['id'] ?? 0);
    $res = Request::cancelRequest($id, $users_id);
    if ($res['ok']) {
        Session::addMessageAfterRedirect(__('Requisição cancelada.', 'tonerqr'));
    }
    foreach ($res['errors'] as $error) {
        Session::addMessageAfterRedirect(htmlspecialchars($error), false, ERROR);
    }
    Html::redirect(Request::getFormURLWithID($id));
}

// ---- Telas (GET) ----

Html::header(Request::getMenuName(), $_SERVER['PHP_SELF'], 'assets', Request::class);

$id = (int) ($_GET['id'] ?? 0);
global $CFG_GLPI;

if ($id > 0) {
    $request = new Request();
    if (!$request->getFromDB($id) || !$request->canViewItem()) {
        Html::displayRightError();
    }
    $f = $request->fields;

    $qr = null;
    $cached = $_SESSION['plugin_tonerqr_qr'][$id] ?? null;
    if (
        $f['status'] === Request::STATUS_PENDING
        && $cached !== null
        && (int) $f['users_id'] === $users_id
        && strtotime($cached['expires_at']) > time()
    ) {
        $qr = [
            'image'      => QrService::renderDataUri($cached['url']),
            'url'        => $cached['url'],
            'expires_at' => $cached['expires_at'],
            'remaining'  => strtotime($cached['expires_at']) - time(),
        ];
    }

    $names = static function (string $itemtype, int $items_id): string {
        $item = new $itemtype();
        return $item->getFromDB($items_id) ? (string) $item->fields['name'] : '#' . $items_id;
    };

    TemplateRenderer::getInstance()->display('@tonerqr/request.html.twig', [
        'mode'         => 'detail',
        'id'           => $id,
        'status'       => $f['status'],
        'status_label' => Request::getStatusLabel($f['status']),
        'requester'    => getUserName((int) $f['users_id']),
        'printer'      => $names('Printer', (int) $f['printers_id']),
        'toner'        => $names('CartridgeItem', (int) $f['cartridgeitems_id']),
        'reserved_until' => $f['reserved_until'],
        'delivered_at'   => $f['delivered_at'],
        'comment'        => $f['comment'],
        'qr'             => $qr,
        'can_act'        => $f['status'] === Request::STATUS_PENDING && Request::canActOn($f, $users_id),
        'is_owner'       => (int) $f['users_id'] === $users_id,
        'list_url'       => Request::getSearchURL(),
        'ajax_reissue'   => $CFG_GLPI['root_doc'] . '/plugins/tonerqr/ajax/reissue_qr.php',
        'form_url'       => Request::getFormURL(),
    ]);
} else {
    if (!Request::canCreate()) {
        Html::displayRightError();
    }

    $printer_dropdown = Printer::dropdown([
        'name'                => 'printers_id',
        'rand'                => 'tonerqr_printer',
        'display_emptychoice' => true,
        'display'             => false,
        'required'            => true,
        'entity'              => $_SESSION['glpiactiveentities'] ?? [],
    ]);

    TemplateRenderer::getInstance()->display('@tonerqr/request.html.twig', [
        'mode'             => 'new',
        'printer_dropdown' => $printer_dropdown,
        'ajax_toners'      => $CFG_GLPI['root_doc'] . '/plugins/tonerqr/ajax/printer_toners.php',
        'form_url'         => Request::getFormURL(),
        'list_url'         => Request::getSearchURL(),
    ]);
}

Html::footer();
