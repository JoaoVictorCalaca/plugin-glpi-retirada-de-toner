<?php

use GlpiPlugin\Tonerqr\Request;

include '../../../inc/includes.php';

Session::checkLoginUser();

// Qualquer um dos três direitos do plugin dá acesso à lista.
if (!Request::canView()) {
    Html::displayRightError();
}

Html::header(Request::getMenuName(), $_SERVER['PHP_SELF'], 'assets', Request::class);

if (\GlpiPlugin\Tonerqr\Profile::hasRight(\GlpiPlugin\Tonerqr\Profile::RIGHT_DELIVER)) {
    echo "<div class='mb-3'><a class='btn btn-primary' href='"
        . htmlspecialchars(Plugin::getWebDir('tonerqr') . '/front/deliver.php') . "'>"
        . "<i class='ti ti-qrcode'></i> " . htmlspecialchars(__('Entrega de toner', 'tonerqr')) . "</a></div>";
}

Search::show(Request::class);

Html::footer();
