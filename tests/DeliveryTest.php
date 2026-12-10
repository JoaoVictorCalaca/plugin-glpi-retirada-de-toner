<?php

use GlpiPlugin\Tonerqr\Config;
use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\RequestLog;
use GlpiPlugin\Tonerqr\StockService;
use GlpiPlugin\Tonerqr\TokenService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

/** Estados da tela de entrega e a transação de baixa (RN06, RN07, RN08). */
class DeliveryTest extends TestCase
{
    use TonerFixtureTrait;

    private const REQUESTER = 101;
    private const STOREKEEPER = 202;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $_SESSION['plugin_tonerqr_qr'] = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_deliver'], $_SESSION['glpiactiveentities']);
        $this->tearDownFixtures();
    }

    /** @return array{id:int,payload:string} */
    private function newRequest(int $toner = null): array
    {
        $res = Request::createFor(self::REQUESTER, $this->printerA, $toner ?? $this->tonerA1, '', false);
        $this->assertTrue($res['ok'], implode(' ', $res['errors']));
        return ['id' => $res['id'], 'payload' => $res['qr']['payload']];
    }

    private function fields(int $id): array
    {
        $r = new Request();
        $r->getFromDB($id);
        return $r->fields;
    }

    private function state(string $payload, int $user = self::STOREKEEPER): string
    {
        return Request::inspectQr($payload, $user, false)['state'];
    }

    public function testValidPendingRequestIsReady(): void
    {
        $r = $this->newRequest();
        $this->assertSame(Request::STATE_READY, $this->state($r['payload']));
    }

    public function testReadingNeverChangesStockOrStatus(): void
    {
        $r = $this->newRequest();
        $before = StockService::getPhysicalStock($this->tonerA1);

        Request::scan($r['payload'], self::STOREKEEPER, false);
        Request::scan($r['payload'], self::STOREKEEPER, false);

        $this->assertSame($before, StockService::getPhysicalStock($this->tonerA1));
        $this->assertSame(Request::STATUS_PENDING, $this->fields($r['id'])['status']);
    }

    public function testDeliveryDecrementsStockAndLinksTheCartridgeToThePrinter(): void
    {
        global $DB;
        $r = $this->newRequest();
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1));

        $res = Request::deliver($r['payload'], self::STOREKEEPER, false, true);
        $this->assertTrue($res['ok'], $res['state']);
        $this->assertGreaterThan(0, $res['cartridges_id']);

        $this->assertSame(1, StockService::getPhysicalStock($this->tonerA1), 'baixou exatamente uma unidade');

        $f = $this->fields($r['id']);
        $this->assertSame(Request::STATUS_DELIVERED, $f['status']);
        $this->assertSame(self::STOREKEEPER, (int) $f['delivered_by']);
        $this->assertNotEmpty($f['delivered_at']);
        $this->assertSame($res['cartridges_id'], (int) $f['cartridges_id']);

        $c = $DB->request(['FROM' => 'glpi_cartridges', 'WHERE' => ['id' => $res['cartridges_id']]])->current();
        $this->assertSame($this->printerA, (int) $c['printers_id'], 'cartucho vinculado à impressora');
        $this->assertSame(date('Y-m-d'), $c['date_use'], 'com data de uso');
        $this->assertSame($this->tonerA1, (int) $c['cartridgeitems_id']);

        // a reserva some do saldo (já não está pendente) e o disponível reflete o físico
        $this->assertSame(0, StockService::getReservedCount($this->tonerA1));
        $this->assertSame(1, StockService::getAvailable($this->tonerA1));
    }

    public function testDeliveryRequiresTheEmptyTonerAndNothingChangesWithoutIt(): void
    {
        $r = $this->newRequest();
        $stock = StockService::getPhysicalStock($this->tonerA1);

        $res = Request::deliver($r['payload'], self::STOREKEEPER, false);
        $this->assertFalse($res['ok']);
        $this->assertSame(Request::STATE_EMPTY_REQUIRED, $res['state']);
        $this->assertSame($stock, StockService::getPhysicalStock($this->tonerA1));
        $this->assertSame(Request::STATUS_PENDING, $this->fields($r['id'])['status']);
    }

    public function testTheEmptyTonerLeftBecomesWornAndTotalIsKept(): void
    {
        $r1 = $this->newRequest();
        $this->assertTrue(Request::deliver($r1['payload'], self::STOREKEEPER, false, true)['ok']);
        $first = StockService::getSummary($this->tonerA1);
        $this->assertSame(1, $first['used']);
        $this->assertSame(0, $first['worn'], 'não havia vazio instalado para dar baixa');

        // 2ª troca: o toner da 1ª entrega (em uso) é devolvido vazio -> Gasto
        $r2 = $this->newRequest();
        $this->assertTrue(Request::deliver($r2['payload'], self::STOREKEEPER, false, true)['ok']);
        $s = StockService::getSummary($this->tonerA1);
        $this->assertSame(1, $s['used'], 'um em uso (o novo)');
        $this->assertSame(1, $s['worn'], 'o devolvido aguarda recarga');
        $this->assertSame($first['total'], $s['total'], 'total do modelo não muda');
    }

    // RN08
    public function testReadingTheSameQrAgainSaysAlreadyDeliveredAndDoesNotDecrementAgain(): void
    {
        $r = $this->newRequest();
        $this->assertTrue(Request::deliver($r['payload'], self::STOREKEEPER, false, true)['ok']);
        $stock = StockService::getPhysicalStock($this->tonerA1);

        $second = Request::deliver($r['payload'], self::STOREKEEPER, false, true);
        $this->assertFalse($second['ok']);
        $this->assertSame(Request::STATE_ALREADY_DELIVERED, $second['state']);
        $this->assertSame($stock, StockService::getPhysicalStock($this->tonerA1));

        $view = Request::inspectQr($r['payload'], self::STOREKEEPER, false);
        $this->assertSame(Request::STATE_ALREADY_DELIVERED, $view['state']);
        $this->assertSame(self::STOREKEEPER, (int) $view['row']['delivered_by'], 'a tela sabe quem entregou');
        $this->assertNotEmpty($view['row']['delivered_at'], 'e quando');
    }

    // RN06
    public function testRequesterCannotConfirmTheirOwnRequest(): void
    {
        $r = $this->newRequest();
        $stock = StockService::getPhysicalStock($this->tonerA1);

        $this->assertSame(Request::STATE_SAME_USER, $this->state($r['payload'], self::REQUESTER));
        $res = Request::deliver($r['payload'], self::REQUESTER, false, true);
        $this->assertFalse($res['ok']);
        $this->assertSame(Request::STATE_SAME_USER, $res['state']);
        $this->assertSame($stock, StockService::getPhysicalStock($this->tonerA1));
        $this->assertSame(Request::STATUS_PENDING, $this->fields($r['id'])['status']);
    }

    // RN06
    public function testUserWithoutDeliverRightIsRefused(): void
    {
        $r = $this->newRequest();
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_deliver']);
        $stock = StockService::getPhysicalStock($this->tonerA1);

        $res = Request::deliver($r['payload'], self::STOREKEEPER, true, true);
        $this->assertFalse($res['ok']);
        $this->assertSame(Request::STATE_NO_PERMISSION, $res['state']);
        $this->assertNull(Request::inspectQr($r['payload'], self::STOREKEEPER, true)['row'], 'sem direito não vaza dados');
        $this->assertSame($stock, StockService::getPhysicalStock($this->tonerA1));
    }

    public function testUserWithDeliverRightAndEntityAccessCanDeliver(): void
    {
        $r = $this->newRequest();
        $_SESSION['glpiactiveprofile']['plugin_tonerqr_deliver'] = READ;
        $_SESSION['glpiactiveentities'] = [0];
        $_SESSION['glpiparententities'] = [];

        $res = Request::deliver($r['payload'], self::STOREKEEPER, true, true);
        $this->assertTrue($res['ok'], $res['state']);
    }

    public function testExpiredQr(): void
    {
        global $DB;
        $r     = $this->newRequest();
        $token = TokenService::parsePayload($r['payload'])['token'];
        $past  = date('Y-m-d H:i:s', time() - 30);
        // reassina com a validade vencida para isolar o caso "QR expirado" (HMAC cobre a validade)
        $DB->update(Request::getTable(), ['token_expires_at' => $past], ['id' => $r['id']]);
        $payload = TokenService::buildPayload(Config::getHmacSecret(), $r['id'], $token, $past);

        $this->assertSame(Request::STATE_QR_EXPIRED, $this->state($payload));
        $this->assertFalse(Request::deliver($payload, self::STOREKEEPER, false, true)['ok']);
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1));
    }

    public function testTamperedQrIsInvalidAndAttemptIsLogged(): void
    {
        global $DB;
        $r = $this->newRequest();
        $bad = $r['payload'];
        $pos = strlen((string) $r['id']) + 5;
        $bad[$pos] = $bad[$pos] === 'a' ? 'b' : 'a';

        $before = count($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['action' => 'scan_failed']]));
        $this->assertSame(Request::STATE_INVALID, Request::scan($bad, self::STOREKEEPER, false)['state']);
        $after = count($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['action' => 'scan_failed']]));
        $this->assertSame($before + 1, $after);

        $this->assertFalse(Request::deliver($bad, self::STOREKEEPER, false, true)['ok']);
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1));
    }

    public function testCancelledQrIsRefusedAndLogged(): void
    {
        global $DB;
        $_SESSION['glpiactiveprofile']['plugin_tonerqr_manage'] = READ;
        $r = $this->newRequest();
        Request::cancelRequest($r['id'], self::REQUESTER);

        $this->assertSame(Request::STATE_CANCELLED, Request::scan($r['payload'], self::STOREKEEPER, false)['state']);
        $this->assertFalse(Request::deliver($r['payload'], self::STOREKEEPER, false, true)['ok']);

        $logs = iterator_to_array($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $r['id'], 'action' => 'scan_failed']]));
        $this->assertNotEmpty($logs);
        $this->assertStringNotContainsString(TokenService::parsePayload($r['payload'])['token'], json_encode($logs));
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_manage']);
    }

    public function testReissuedQrReplacesTheOldOne(): void
    {
        $r = $this->newRequest();
        $new = Request::issueQr($r['id'], self::REQUESTER);

        $this->assertSame(Request::STATE_INVALID, $this->state($r['payload']), 'QR antigo deixa de valer');
        $this->assertSame(Request::STATE_READY, $this->state($new['payload']));
    }

    public function testExpiredReservation(): void
    {
        global $DB;
        $r = $this->newRequest();
        $DB->update(Request::getTable(), ['reserved_until' => date('Y-m-d H:i:s', time() - 5)], ['id' => $r['id']]);
        $this->assertSame(Request::STATE_RESERVATION_EXPIRED, $this->state($r['payload']));
        $this->assertFalse(Request::deliver($r['payload'], self::STOREKEEPER, false, true)['ok']);
    }

    public function testNoPhysicalStockRefusesAndChangesNothing(): void
    {
        global $DB;
        $r = $this->newRequest();
        // acaba o estoque físico por fora do plugin (cartuchos usados)
        $DB->update('glpi_cartridges', ['date_use' => date('Y-m-d')], ['cartridgeitems_id' => $this->tonerA1]);

        $this->assertSame(Request::STATE_NO_STOCK, $this->state($r['payload']));
        $res = Request::deliver($r['payload'], self::STOREKEEPER, false, true);
        $this->assertFalse($res['ok']);
        $this->assertSame(Request::STATE_NO_STOCK, $res['state']);
        $this->assertSame(Request::STATUS_PENDING, $this->fields($r['id'])['status'], 'nada foi alterado');
    }

    public function testDeliveryLogIsWrittenWithoutToken(): void
    {
        global $DB;
        $r = $this->newRequest();
        Request::deliver($r['payload'], self::STOREKEEPER, false, true);

        $log = $DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $r['id'], 'action' => 'delivered']])->current();
        $this->assertNotNull($log);
        $this->assertSame(self::STOREKEEPER, (int) $log['users_id']);
        $this->assertStringNotContainsString(TokenService::parsePayload($r['payload'])['token'], (string) $log['details']);
    }

    public function testSecondDeliveryOfAnotherRequestConsumesAnotherCartridge(): void
    {
        $a = $this->newRequest();
        $res = Request::createFor(102, $this->printerA, $this->tonerA1, '', false);
        $b = ['id' => $res['id'], 'payload' => $res['qr']['payload']];

        $ra = Request::deliver($a['payload'], self::STOREKEEPER, false, true);
        $rb = Request::deliver($b['payload'], self::STOREKEEPER, false, true);
        $this->assertTrue($ra['ok'] && $rb['ok']);
        $this->assertNotSame($ra['cartridges_id'], $rb['cartridges_id']);
        $this->assertSame(0, StockService::getPhysicalStock($this->tonerA1));
    }
}
