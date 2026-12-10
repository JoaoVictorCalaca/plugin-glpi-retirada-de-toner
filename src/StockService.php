<?php

namespace GlpiPlugin\Tonerqr;

use Cartridge;
use Printer;

/**
 * Compatibilidade e saldo de toner (RN01 e RN02). O estoque físico continua no módulo
 * Cartuchos do GLPI; o plugin só soma as reservas (requisições pendentes e ainda válidas).
 */
class StockService
{
    /**
     * IDs dos modelos de toner compatíveis com o modelo da impressora (RN01),
     * pelo vínculo nativo glpi_cartridgeitems_printermodels.
     *
     * @return int[]
     */
    public static function getCompatibleCartridgeItemIds(int $printers_id): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $printer = new Printer();
        if ($printers_id <= 0 || !$printer->getFromDB($printers_id)) {
            return [];
        }
        $model = (int) ($printer->fields['printermodels_id'] ?? 0);
        if ($model <= 0) {
            return [];
        }

        $ids = [];
        $rows = $DB->request([
            'SELECT'   => ['cartridgeitems_id'],
            'DISTINCT' => true,
            'FROM'     => 'glpi_cartridgeitems_printermodels',
            'WHERE'    => ['printermodels_id' => $model],
        ]);
        foreach ($rows as $row) {
            $ids[] = (int) $row['cartridgeitems_id'];
        }
        return $ids;
    }

    /** Cartuchos novos em estoque (método nativo do GLPI). */
    public static function getPhysicalStock(int $cartridgeitems_id): int
    {
        return (int) Cartridge::getUnusedNumber($cartridgeitems_id);
    }

    /** Reservas ativas: requisições pendentes cuja reserva ainda não venceu (RN02, RN05). */
    public static function getReservedCount(int $cartridgeitems_id, ?string $now = null): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => Request::getTable(),
            'WHERE' => [
                'cartridgeitems_id' => $cartridgeitems_id,
                'status'            => Request::STATUS_PENDING,
                'reserved_until'    => ['>', $now ?? Request::now()],
            ],
        ])->current();

        return (int) $row['cpt'];
    }

    /**
     * Controle do modelo, com a nomenclatura do GLPI:
     * total, novo (em estoque), usados (em uso nas impressoras) e gasto (vazios, aguardando recarga).
     * "available" = novos menos reservas ativas.
     *
     * @return array{total:int,new:int,reserved:int,available:int,used:int,worn:int}
     */
    public static function getSummary(int $cartridgeitems_id, ?string $now = null): array
    {
        $new      = self::getPhysicalStock($cartridgeitems_id);
        $reserved = self::getReservedCount($cartridgeitems_id, $now);
        return [
            'total'     => (int) Cartridge::getTotalNumber($cartridgeitems_id),
            'new'       => $new,
            'reserved'  => $reserved,
            'available' => max(0, $new - $reserved),
            'used'      => (int) Cartridge::getUsedNumber($cartridgeitems_id),
            'worn'      => (int) Cartridge::getOldNumber($cartridgeitems_id),
        ];
    }

    /** Rótulos iguais aos da lista de modelos do GLPI (traduções do núcleo). */
    public static function getSummaryLabels(): array
    {
        return [
            'total' => __('Total'),
            'new'   => _nx('cartridge', 'New', 'New', 2),
            'used'  => _nx('cartridge', 'Used', 'Used', 2),
            'worn'  => _nx('cartridge', 'Worn', 'Worn', 2),
        ];
    }

    /** Saldo disponível = estoque físico menos reservas (RN02), nunca negativo. */
    public static function getAvailable(int $cartridgeitems_id, ?string $now = null): int
    {
        return max(0, self::getPhysicalStock($cartridgeitems_id) - self::getReservedCount($cartridgeitems_id, $now));
    }

    /**
     * Toners que o solicitante pode escolher para a impressora: compatíveis e com saldo (RN01).
     *
     * @param bool $restrictEntities aplica as entidades ativas da sessão (desligar só em testes)
     *
     * @return array<int,array{id:int,name:string,physical:int,reserved:int,available:int}>
     */
    public static function getAvailableToners(int $printers_id, bool $restrictEntities = true): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = self::getCompatibleCartridgeItemIds($printers_id);
        if ($ids === []) {
            return [];
        }

        $where = ['id' => $ids, 'is_deleted' => 0];
        if ($restrictEntities) {
            $where += getEntitiesRestrictCriteria('glpi_cartridgeitems', 'entities_id', '', true);
        }

        $now    = Request::now();
        $result = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_cartridgeitems', 'WHERE' => $where, 'ORDER' => 'name']) as $item) {
            $s = self::getSummary((int) $item['id'], $now);
            if ($s['available'] > 0) {
                $result[] = [
                    'id'        => (int) $item['id'],
                    'name'      => (string) $item['name'],
                    'physical'  => $s['new'],
                    'reserved'  => $s['reserved'],
                    'available' => $s['available'],
                    'total'     => $s['total'],
                    'used'      => $s['used'],
                    'worn'      => $s['worn'],
                ];
            }
        }
        return $result;
    }
}
