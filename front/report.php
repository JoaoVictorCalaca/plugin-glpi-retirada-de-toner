<?php

use GlpiPlugin\Tonerqr\Profile;
use GlpiPlugin\Tonerqr\Report;
use GlpiPlugin\Tonerqr\Request;

include '../../../inc/includes.php';

Session::checkLoginUser();

// Só o direito "gerenciar" vê o relatório.
if (!Profile::hasRight(Profile::RIGHT_MANAGE)) {
    Html::displayRightError();
}

$from  = Report::normalizeDate($_GET['from'] ?? null) ?? '';
$to    = Report::normalizeDate($_GET['to'] ?? null) ?? '';
$group = (string) ($_GET['group'] ?? Report::GROUP_PRINTER);
if (!isset(Report::getGroups()[$group])) {
    $group = Report::GROUP_PRINTER;
}

$table = Report::build($from ?: null, $to ?: null, $group);

if (isset($_GET['csv'])) {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="tonerqr_relatorio_' . date('Ymd_His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    echo Report::toCsv($table);
    exit;
}

Html::header(__('Relatório de consumo de toner', 'tonerqr'), $_SERVER['PHP_SELF'], 'assets', Request::class, 'report');

$e   = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$url = Plugin::getWebDir('tonerqr') . '/front/report.php';

echo "<div class='container-fluid'>";
echo "<form method='get' action='" . $e($url) . "' class='card mb-3'><div class='card-body row g-3 align-items-end'>";
echo "<div class='col-md-3'><label class='form-label' for='tq_from'>" . $e(__('Entregue a partir de', 'tonerqr')) . "</label>"
    . "<input type='date' class='form-control' id='tq_from' name='from' value='" . $e($from) . "'></div>";
echo "<div class='col-md-3'><label class='form-label' for='tq_to'>" . $e(__('Entregue até', 'tonerqr')) . "</label>"
    . "<input type='date' class='form-control' id='tq_to' name='to' value='" . $e($to) . "'></div>";
echo "<div class='col-md-4'><label class='form-label' for='tq_group'>" . $e(__('Agrupar por', 'tonerqr')) . "</label>"
    . "<select class='form-select' id='tq_group' name='group'>";
foreach (Report::getGroups() as $key => $label) {
    echo "<option value='" . $e($key) . "'" . ($key === $group ? ' selected' : '') . '>' . $e($label) . '</option>';
}
echo "</select></div>";
echo "<div class='col-md-2'><button type='submit' class='btn btn-primary'>" . $e(__('Filtrar', 'tonerqr')) . "</button></div>";
echo "</div></form>";

$csvUrl = $url . '?' . http_build_query(['from' => $from, 'to' => $to, 'group' => $group, 'csv' => 1]);
echo "<div class='mb-2 d-flex justify-content-between align-items-center'>";
echo "<strong>" . $e(sprintf(__('Total de entregas no período: %d', 'tonerqr'), $table['total'])) . "</strong>";
echo "<a class='btn btn-outline-secondary' href='" . $e($csvUrl) . "'><i class='ti ti-download'></i> " . $e(__('Exportar CSV', 'tonerqr')) . "</a>";
echo "</div>";

echo "<div class='table-responsive'><table class='table table-striped card-table'><thead><tr>";
foreach ($table['headers'] as $h) {
    echo '<th>' . $e($h) . '</th>';
}
echo '</tr></thead><tbody>';
if ($table['rows'] === []) {
    echo "<tr><td colspan='" . count($table['headers']) . "' class='text-center text-muted'>" . $e(__('Nenhuma entrega no período.', 'tonerqr')) . '</td></tr>';
}
foreach ($table['rows'] as $row) {
    echo '<tr>';
    foreach ($row as $cell) {
        echo '<td>' . $e($cell) . '</td>';
    }
    echo '</tr>';
}
echo '</tbody></table></div></div>';

Html::footer();
