<?php

namespace GlpiPlugin\Tonerqr;

/**
 * Relatório de consumo: usa só requisições entregues (delivered_at no período).
 * Agrupa por impressora, setor (entidade), local, centro de custo (orçamento do GLPI ligado à
 * impressora, na aba Financeiro) ou toner; ou lista cada entrega (detalhado).
 */
class Report
{
    public const GROUP_PRINTER    = 'printer';
    public const GROUP_ENTITY     = 'entity';
    public const GROUP_LOCATION   = 'location';
    public const GROUP_COSTCENTER = 'costcenter';
    public const GROUP_TONER      = 'toner';
    public const GROUP_DETAIL     = 'detail';

    public static function getGroups(): array
    {
        return [
            self::GROUP_PRINTER    => __('Impressora', 'tonerqr'),
            self::GROUP_ENTITY     => __('Setor (entidade)', 'tonerqr'),
            self::GROUP_LOCATION   => __('Setor (local)', 'tonerqr'),
            self::GROUP_COSTCENTER => __('Centro de custo', 'tonerqr'),
            self::GROUP_TONER      => __('Toner', 'tonerqr'),
            self::GROUP_DETAIL     => __('Detalhado (uma linha por entrega)', 'tonerqr'),
        ];
    }

    /** Aceita só Y-m-d válido; qualquer outra coisa vira null (sem filtro). */
    public static function normalizeDate(?string $date): ?string
    {
        $date = trim((string) $date);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }
        return $date;
    }

    /**
     * Entregas do período, já com nomes resolvidos.
     *
     * @param bool $restrictEntities limita às entidades ativas do usuário (desligado só em testes)
     *
     * @return array<int,array<string,mixed>>
     */
    public static function fetchDeliveries(?string $from, ?string $to, bool $restrictEntities = true): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = Request::getTable();
        $where = ['status' => Request::STATUS_DELIVERED];
        if ($from = self::normalizeDate($from)) {
            $where[] = ['delivered_at' => ['>=', $from . ' 00:00:00']];
        }
        if ($to = self::normalizeDate($to)) {
            $where[] = ['delivered_at' => ['<=', $to . ' 23:59:59']];
        }
        if ($restrictEntities) {
            $where += getEntitiesRestrictCriteria($table);
        }

        $cache = [];
        $name  = static function (string $class, int $id, string $field = 'name') use (&$cache): string {
            if ($id < 0 || ($id === 0 && $class !== 'Entity')) { // 0 é a entidade raiz
                return '';
            }
            $key = $class . ':' . $id . ':' . $field;
            if (!isset($cache[$key])) {
                $item = new $class();
                $cache[$key] = $item->getFromDB($id) ? (string) ($item->fields[$field] ?? '') : '';
            }
            return $cache[$key];
        };
        $budgetOf = static function (int $printers_id) use ($DB, &$cache): int {
            $key = 'budget:' . $printers_id;
            if (!isset($cache[$key])) {
                $row = $DB->request([
                    'SELECT' => ['budgets_id'],
                    'FROM'   => 'glpi_infocoms',
                    'WHERE'  => ['itemtype' => 'Printer', 'items_id' => $printers_id],
                    'LIMIT'  => 1,
                ])->current();
                $cache[$key] = (int) ($row['budgets_id'] ?? 0);
            }
            return $cache[$key];
        };

        $out = [];
        foreach ($DB->request(['FROM' => $table, 'WHERE' => $where, 'ORDER' => 'delivered_at ASC, id ASC']) as $r) {
            $pid  = (int) $r['printers_id'];
            $none = static fn (string $v, string $placeholder): string => $v !== '' ? $v : $placeholder;

            $printer = new \Printer();
            $printer->getFromDB($pid);
            $out[] = [
                'id'           => (int) $r['id'],
                'delivered_at' => (string) $r['delivered_at'],
                'requester'    => $none($name('User', (int) $r['users_id']), '(' . __('removido', 'tonerqr') . ')'),
                'delivered_by' => $none($name('User', (int) $r['delivered_by']), '(' . __('removido', 'tonerqr') . ')'),
                'printer'      => $none((string) ($printer->fields['name'] ?? ''), '(' . __('removida', 'tonerqr') . ')'),
                'entity'       => $none($name('Entity', (int) $r['entities_id'], 'completename'), '(' . __('sem setor', 'tonerqr') . ')'),
                'location'     => $none($name('Location', (int) ($printer->fields['locations_id'] ?? 0), 'completename'), '(' . __('sem local', 'tonerqr') . ')'),
                'costcenter'   => $none($name('Budget', $budgetOf($pid)), '(' . __('sem centro de custo', 'tonerqr') . ')'),
                'toner'        => $none($name('CartridgeItem', (int) $r['cartridgeitems_id']), '(' . __('removido', 'tonerqr') . ')'),
            ];
        }
        return $out;
    }

    /**
     * Monta a tabela do relatório.
     *
     * @return array{headers:string[],rows:array<int,array<int,string|int>>,total:int}
     */
    public static function build(?string $from, ?string $to, string $group, bool $restrictEntities = true): array
    {
        $deliveries = self::fetchDeliveries($from, $to, $restrictEntities);
        $total      = count($deliveries);

        if ($group === self::GROUP_DETAIL) {
            $rows = [];
            foreach ($deliveries as $d) {
                $rows[] = [$d['id'], $d['delivered_at'], $d['requester'], $d['delivered_by'], $d['printer'],
                    $d['entity'], $d['location'], $d['costcenter'], $d['toner']];
            }
            return [
                'headers' => ['ID', __('Entregue em', 'tonerqr'), __('Solicitante', 'tonerqr'), __('Entregue por', 'tonerqr'),
                    __('Impressora', 'tonerqr'), __('Setor (entidade)', 'tonerqr'), __('Setor (local)', 'tonerqr'),
                    __('Centro de custo', 'tonerqr'), __('Toner', 'tonerqr')],
                'rows'    => $rows,
                'total'   => $total,
            ];
        }

        $groups = self::getGroups();
        if (!isset($groups[$group])) {
            $group = self::GROUP_PRINTER;
        }
        $counts = [];
        foreach ($deliveries as $d) {
            $counts[$d[$group]] = ($counts[$d[$group]] ?? 0) + 1;
        }
        arsort($counts);
        // ordem estável entre iguais: por nome
        uksort($counts, static fn ($a, $b) => $counts[$b] <=> $counts[$a] ?: strcmp((string) $a, (string) $b));

        $rows = [];
        foreach ($counts as $label => $n) {
            $rows[] = [(string) $label, $n];
        }
        return [
            'headers' => [$groups[$group], __('Quantidade entregue', 'tonerqr')],
            'rows'    => $rows,
            'total'   => $total,
        ];
    }

    /** Neutraliza fórmulas (=, +, -, @) que o Excel executaria ao abrir o CSV. */
    public static function csvCell($value): string
    {
        $value = (string) $value;
        if ($value !== '' && strpos("=+-@\t\r", $value[0]) !== false && !is_numeric($value)) {
            $value = "'" . $value;
        }
        if (strpbrk($value, ";\"\r\n") !== false) {
            $value = '"' . str_replace('"', '""', $value) . '"';
        }
        return $value;
    }

    /**
     * CSV em UTF-8 com BOM, separado por ponto e vírgula (padrão do Excel em português do Brasil),
     * com linha de total ao final.
     */
    public static function toCsv(array $table): string
    {
        $lines = [implode(';', array_map([self::class, 'csvCell'], $table['headers']))];
        foreach ($table['rows'] as $row) {
            $lines[] = implode(';', array_map([self::class, 'csvCell'], $row));
        }
        $totalRow = array_merge([__('Total', 'tonerqr')], array_fill(0, max(0, count($table['headers']) - 2), ''), [$table['total']]);
        $lines[]  = implode(';', array_map([self::class, 'csvCell'], $totalRow));

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }
}
