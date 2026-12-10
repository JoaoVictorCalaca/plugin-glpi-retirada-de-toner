<?php

use GlpiPlugin\Tonerqr\Config;
use GlpiPlugin\Tonerqr\Profile;

include '../../../inc/includes.php';

Session::checkLoginUser();

// Só o direito "gerenciar" configura o plugin.
if (!Profile::hasRight(Profile::RIGHT_MANAGE)) {
    Html::displayRightError();
}

if (isset($_POST['update'])) {
    // O token CSRF é verificado pelo núcleo em todo POST (csrf_compliant).
    $errors = Config::save($_POST);
    if ($errors === []) {
        Session::addMessageAfterRedirect(__('Configuração salva.', 'tonerqr'));
    } else {
        foreach ($errors as $error) {
            Session::addMessageAfterRedirect(htmlspecialchars($error), false, ERROR);
        }
    }
    Html::back();
}

Html::header(__('Retirada de toner', 'tonerqr'), $_SERVER['PHP_SELF'], 'config', 'plugins');

echo "<div class='center spaced'>";
echo "<form method='post' action='" . htmlspecialchars(Config::getFormUrl()) . "'>";
echo "<table class='tab_cadre_fixe'>";
echo "<tr><th colspan='2'>" . htmlspecialchars(__('Configuração da retirada de toner', 'tonerqr')) . "</th></tr>";

echo "<tr class='tab_bg_2'><td width='50%'><label for='token_ttl_minutes'>"
    . htmlspecialchars(__('Validade do QR (minutos)', 'tonerqr')) . "</label></td><td>";
echo "<input type='number' class='form-control' id='token_ttl_minutes' name='token_ttl_minutes' min='1' max='1440' required value='"
    . Config::getTokenTtlMinutes() . "'>";
echo "</td></tr>";

echo "<tr class='tab_bg_2'><td><label for='reservation_hours'>"
    . htmlspecialchars(__('Validade da reserva (horas)', 'tonerqr')) . "</label></td><td>";
echo "<input type='number' class='form-control' id='reservation_hours' name='reservation_hours' min='1' max='720' required value='"
    . Config::getReservationHours() . "'>";
echo "</td></tr>";

echo "<tr class='tab_bg_2'><td>" . htmlspecialchars(__('Quantidade máxima por requisição', 'tonerqr')) . "</td><td>";
echo "<input type='number' class='form-control' value='" . Config::getMaxQuantityPerRequest() . "' disabled>";
echo "<span class='form-help'>" . htmlspecialchars(__('Fixa em 1 nesta versão.', 'tonerqr')) . "</span>";
echo "</td></tr>";

echo "<tr class='tab_bg_2'><td colspan='2' class='center'>";
echo Html::submit(_x('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
echo "</td></tr>";
echo "</table>";
Html::closeForm();
echo "</div>";

Html::footer();
