<?php

use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\RequestLog;
use GlpiPlugin\Tonerqr\StockService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

/** Expiração automática (RN05) e bloqueio por leituras inválidas. */
class ExpirationAndLockoutTest extends TestCase
{
    use TonerFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $_SESSION['plugin_tonerqr_qr'] = [];
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtures();
    }

    private function newRequest(int $user = 101): array
    {
        $res = Request::createFor($user, $this->printerA, $this->tonerA1, '', false);
        $this->assertTrue($res['ok'], implode(' ', $res['errors']));
        return ['id' => $res['id'], 'payload' => $res['qr']['payload']];
    }

    private function status(int $id): string
    {
        $r = new Request();
        $r->getFromDB($id);
        return $r->fields['status'];
    }

    private function makeDue(int $id): void
    {
        global $DB;
        $DB->update(Request::getTable(), ['reserved_until' => date('Y-m-d H:i:s', time() - 60)], ['id' => $id]);
    }

    public function testExpireDueExpiresOnlyOverduePendingAndReleasesTheReservation(): void
    {
        global $DB;
        $due   = $this->newRequest(101);
        $fresh = $this->newRequest(102);
        $this->assertSame(0, StockService::getAvailable($this->tonerA1));

        $this->makeDue($due['id']);
        $this->assertSame(1, Request::expireDue());

        $this->assertSame(Request::STATUS_EXPIRED, $this->status($due['id']));
        $this->assertSame(Request::STATUS_PENDING, $this->status($fresh['id']));
        $this->assertSame(1, StockService::getAvailable($this->tonerA1), 'a unidade voltou ao saldo');
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1), 'o físico não mudou');

        $log = $DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $due['id'], 'action' => 'expired']])->current();
        $this->assertNotNull($log);
        $this->assertSame(0, (int) $log['users_id'], 'ação do sistema');

        $this->assertSame(0, Request::expireDue(), 'idempotente');
    }

    public function testExpireDueLeavesDeliveredAndCancelledAlone(): void
    {
        $a = $this->newRequest(101);
        $b = $this->newRequest(102);
        $this->assertTrue(Request::deliver($a['payload'], 303, false, true)['ok']);
        $_SESSION['glpiactiveprofile']['plugin_tonerqr_manage'] = READ;
        $this->assertTrue(Request::cancelRequest($b['id'], 102)['ok']);
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_manage']);
        $this->makeDue($a['id']);
        $this->makeDue($b['id']);

        $this->assertSame(0, Request::expireDue());
        $this->assertSame(Request::STATUS_DELIVERED, $this->status($a['id']));
        $this->assertSame(Request::STATUS_CANCELLED, $this->status($b['id']));
    }

    public function testExpiredRequestQrIsRefusedAsReservationExpired(): void
    {
        $r = $this->newRequest();
        $this->makeDue($r['id']);
        Request::expireDue();
        $this->assertSame(Request::STATE_RESERVATION_EXPIRED, Request::inspectQr($r['payload'], 303, false)['state']);
    }

    // ---- bloqueio ----------------------------------------------------------

    private function invalidScan(int $user): string
    {
        return Request::scan(str_repeat('x', 10), $user, false)['state'];
    }

    public function testFiveInvalidReadsBlockTheUserAndLogIt(): void
    {
        global $DB;
        for ($i = 0; $i < 4; $i++) {
            $this->assertSame(Request::STATE_INVALID, $this->invalidScan(303));
        }
        $this->assertFalse(Request::isBlocked(303), 'ainda não');
        $this->assertSame(Request::STATE_INVALID, $this->invalidScan(303)); // quinta
        $this->assertTrue(Request::isBlocked(303));

        $this->assertSame(Request::STATE_BLOCKED, $this->invalidScan(303));
        $this->assertSame(Request::STATE_BLOCKED, Request::scan('qualquer', 303, false)['state']);

        $n = count($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['action' => 'blocked', 'users_id' => 303]]));
        $this->assertSame(1, $n, 'um registro de bloqueio, sem repetir a cada tentativa bloqueada');
    }

    public function testBlockedUserCannotDeliverEvenWithAValidQr(): void
    {
        $r = $this->newRequest();
        for ($i = 0; $i < 5; $i++) {
            $this->invalidScan(303);
        }
        $res = Request::deliver($r['payload'], 303, false, true);
        $this->assertFalse($res['ok']);
        $this->assertSame(Request::STATE_BLOCKED, $res['state']);
        $this->assertSame(Request::STATUS_PENDING, $this->status($r['id']));
        $this->assertSame(2, StockService::getPhysicalStock($this->tonerA1));
    }

    public function testBlockOnlyAffectsThatUser(): void
    {
        $r = $this->newRequest();
        for ($i = 0; $i < 5; $i++) {
            $this->invalidScan(303);
        }
        $this->assertFalse(Request::isBlocked(404));
        $this->assertSame(Request::STATE_READY, Request::scan($r['payload'], 404, false)['state']);
    }

    public function testNonInvalidFailuresDoNotCountTowardsTheBlock(): void
    {
        $r = $this->newRequest(101);
        for ($i = 0; $i < 8; $i++) {
            // solicitante lendo o próprio QR: recusado, mas não é leitura "inválida"
            $this->assertSame(Request::STATE_SAME_USER, Request::scan($r['payload'], 101, false)['state']);
        }
        $this->assertFalse(Request::isBlocked(101));
    }

    public function testBlockExpiresAndCountStartsOverAfterwards(): void
    {
        global $DB;
        for ($i = 0; $i < 5; $i++) {
            $this->invalidScan(303);
        }
        $this->assertTrue(Request::isBlocked(303));

        // recua o registro de bloqueio para além da duração
        $DB->update(
            RequestLog::getTable(),
            ['date_creation' => date('Y-m-d H:i:s', time() - Request::LOCK_DURATION - 5)],
            ['action' => 'blocked', 'users_id' => 303]
        );
        $this->assertFalse(Request::isBlocked(303));

        // as 5 antigas não contam de novo: uma nova leitura inválida não rebloqueia
        $this->assertSame(Request::STATE_INVALID, $this->invalidScan(303));
        $this->assertFalse(Request::isBlocked(303));
    }

    public function testOldInvalidReadsOutsideTheWindowDoNotCount(): void
    {
        global $DB;
        for ($i = 0; $i < 4; $i++) {
            $this->invalidScan(303);
        }
        $DB->update(
            RequestLog::getTable(),
            ['date_creation' => date('Y-m-d H:i:s', time() - Request::LOCK_WINDOW - 30)],
            ['action' => 'scan_failed', 'users_id' => 303]
        );
        $this->invalidScan(303);
        $this->assertFalse(Request::isBlocked(303));
    }
}
