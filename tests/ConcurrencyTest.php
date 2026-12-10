<?php

use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\RequestLog;
use GlpiPlugin\Tonerqr\StockService;
use PHPUnit\Framework\TestCase;

/**
 * Várias confirmações simultâneas da MESMA requisição, em processos PHP separados (conexões de
 * banco distintas). Os dados são gravados de verdade (commit) e removidos no fim.
 */
class ConcurrencyTest extends TestCase
{
    private array $created = ['printers' => [], 'models' => [], 'items' => [], 'requests' => []];

    protected function tearDown(): void
    {
        global $DB;
        foreach ($this->created['requests'] as $id) {
            $DB->delete(RequestLog::getTable(), ['requests_id' => $id]);
            $DB->delete(Request::getTable(), ['id' => $id]);
        }
        foreach ($this->created['items'] as $id) {
            $DB->delete('glpi_cartridges', ['cartridgeitems_id' => $id]);
            $DB->delete('glpi_cartridgeitems_printermodels', ['cartridgeitems_id' => $id]);
            $DB->delete('glpi_cartridgeitems', ['id' => $id]);
        }
        foreach ($this->created['printers'] as $id) {
            $DB->delete('glpi_printers', ['id' => $id]);
        }
        foreach ($this->created['models'] as $id) {
            $DB->delete('glpi_printermodels', ['id' => $id]);
        }
        $DB->doQuery("DELETE FROM glpi_logs WHERE itemtype IN ('Printer','CartridgeItem') AND items_id IN (" .
            implode(',', array_merge([0], $this->created['printers'], $this->created['items'])) . ')');
    }

    /** @return array<int,array> resultados dos workers */
    private function runWorkers(string $payload, array $users): array
    {
        $startAt = microtime(true) + 3.0;
        $worker  = __DIR__ . '/bin/deliver_worker.php';
        $procs   = [];
        foreach ($users as $user) {
            $cmd = [PHP_BINARY, $worker, $payload, (string) $user, (string) $startAt];
            $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($p);
            $procs[] = [$p, $pipes];
        }

        $results = [];
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($p);
            $this->assertSame(1, preg_match('/^RESULT:(.*)$/m', $out, $m), "worker sem resultado. out=$out err=$err");
            $results[] = json_decode($m[1], true);
        }
        return $results;
    }

    public function testSimultaneousConfirmationsOfTheSameRequestConsumeOnlyOneUnit(): void
    {
        global $DB;
        $u = uniqid('c', true);

        $model   = (new PrinterModel())->add(['name' => "TQ conc modelo $u"]);
        $printer = (new Printer())->add(['name' => "TQ conc imp $u", 'entities_id' => 0, 'printermodels_id' => $model]);
        $item    = (new CartridgeItem())->add(['name' => "TQ conc toner $u", 'entities_id' => 0]);
        $DB->insert('glpi_cartridgeitems_printermodels', ['cartridgeitems_id' => $item, 'printermodels_id' => $model]);
        for ($i = 0; $i < 3; $i++) {
            (new Cartridge())->add(['cartridgeitems_id' => $item, 'entities_id' => 0]);
        }
        $this->created = ['printers' => [$printer], 'models' => [$model], 'items' => [$item], 'requests' => []];

        $res = Request::createFor(101, $printer, $item, '', false);
        $this->assertTrue($res['ok'], implode(' ', $res['errors']));
        $this->created['requests'][] = $res['id'];
        $this->assertSame(3, StockService::getPhysicalStock($item));

        $results = $this->runWorkers($res['qr']['payload'], [201, 202, 203, 204]);

        $ok = array_values(array_filter($results, static fn ($r) => $r['ok']));
        $this->assertCount(1, $ok, 'só uma confirmação vence: ' . json_encode($results));
        foreach ($results as $r) {
            if (!$r['ok']) {
                $this->assertSame(Request::STATE_ALREADY_DELIVERED, $r['state'], json_encode($r));
            }
        }

        $this->assertSame(2, StockService::getPhysicalStock($item), 'baixou exatamente uma unidade');

        $row = $DB->request(['FROM' => Request::getTable(), 'WHERE' => ['id' => $res['id']]])->current();
        $this->assertSame(Request::STATUS_DELIVERED, $row['status']);
        $this->assertSame($ok[0]['user'], (int) $row['delivered_by']);
        $this->assertSame($ok[0]['cartridges_id'], (int) $row['cartridges_id']);

        $delivered = count($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $res['id'], 'action' => 'delivered']]));
        $this->assertSame(1, $delivered, 'um único log de entrega');

        $linked = count($DB->request(['FROM' => 'glpi_cartridges', 'WHERE' => ['cartridgeitems_id' => $item, 'printers_id' => $printer]]));
        $this->assertSame(1, $linked, 'um único cartucho vinculado à impressora');
    }

    public function testSimultaneousDeliveriesOfDifferentRequestsForTheLastUnitLetOnlyOneWin(): void
    {
        global $DB;
        $u = uniqid('d', true);

        $model   = (new PrinterModel())->add(['name' => "TQ conc2 modelo $u"]);
        $printer = (new Printer())->add(['name' => "TQ conc2 imp $u", 'entities_id' => 0, 'printermodels_id' => $model]);
        $item    = (new CartridgeItem())->add(['name' => "TQ conc2 toner $u", 'entities_id' => 0]);
        $DB->insert('glpi_cartridgeitems_printermodels', ['cartridgeitems_id' => $item, 'printermodels_id' => $model]);
        (new Cartridge())->add(['cartridgeitems_id' => $item, 'entities_id' => 0]); // uma única unidade
        $this->created = ['printers' => [$printer], 'models' => [$model], 'items' => [$item], 'requests' => []];

        $a = Request::createFor(101, $printer, $item, '', false);
        $this->assertTrue($a['ok']);
        $this->created['requests'][] = $a['id'];

        // Um segundo pedido (outro usuário) só existe se houver saldo; força-o gravando direto,
        // simulando a reserva feita antes de o estoque físico cair por fora do plugin.
        $b = (new Request())->add([
            'entities_id' => 0, 'users_id' => 102, 'printers_id' => $printer, 'cartridgeitems_id' => $item,
            'status' => Request::STATUS_PENDING, 'reserved_until' => Request::now(3600),
        ]);
        $this->created['requests'][] = $b;
        $qrB = Request::issueQr($b, 102);

        $procs = [];
        $startAt = microtime(true) + 3.0;
        $worker  = __DIR__ . '/bin/deliver_worker.php';
        foreach ([[$a['qr']['payload'], 201], [$qrB['payload'], 202]] as [$payload, $user]) {
            $p = proc_open([PHP_BINARY, $worker, $payload, (string) $user, (string) $startAt], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $procs[] = [$p, $pipes];
        }
        $results = [];
        foreach ($procs as [$p, $pipes]) {
            $out = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($p);
            preg_match('/^RESULT:(.*)$/m', $out, $m);
            $results[] = json_decode($m[1], true);
        }

        $this->assertCount(1, array_filter($results, static fn ($r) => $r['ok']), json_encode($results));
        foreach ($results as $r) {
            if (!$r['ok']) {
                $this->assertSame(Request::STATE_NO_STOCK, $r['state'], json_encode($r));
            }
        }
        $this->assertSame(0, StockService::getPhysicalStock($item), 'estoque nunca fica negativo');
    }
}
