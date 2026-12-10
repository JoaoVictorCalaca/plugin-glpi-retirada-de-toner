<?php

use GlpiPlugin\Tonerqr\Config;
use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\RequestLog;
use GlpiPlugin\Tonerqr\StockService;
use GlpiPlugin\Tonerqr\TokenService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

/** RN01 a RN05, RN09 e RN10 de ponta a ponta (sem telas). */
class RequestFlowTest extends TestCase
{
    use TonerFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $_SESSION['plugin_tonerqr_qr'] = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_manage'], $_SESSION['glpiactiveprofile']['plugin_tonerqr_request']);
        $this->tearDownFixtures();
    }

    private function row(int $id): array
    {
        $r = new Request();
        $r->getFromDB($id);
        return $r->fields;
    }

    public function testCreateReservesAndIssuesAQrThatVerifies(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, 'obs', false);
        $this->assertTrue($res['ok'], implode(' ', $res['errors']));

        $row = $this->row($res['id']);
        $this->assertSame(Request::STATUS_PENDING, $row['status']);
        $this->assertSame(101, (int) $row['users_id']);
        $this->assertGreaterThan(time(), strtotime($row['reserved_until']));

        $verdict = TokenService::verify(Config::getHmacSecret(), $res['qr']['payload'], $row);
        $this->assertSame(TokenService::OK, $verdict);
        $this->assertStringContainsString('/plugins/tonerqr/front/deliver.php?t=' . $res['qr']['payload'], $res['qr']['url']);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $res['qr']['qr']);
    }

    public function testTokenInClearIsNeverStored(): void
    {
        global $DB;
        $res   = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $token = TokenService::parsePayload($res['qr']['payload'])['token'];

        $row = $this->row($res['id']);
        $this->assertNotContains($token, array_map('strval', $row));
        $this->assertSame(TokenService::hashToken($token), $row['token_hash']);

        foreach ($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $res['id']]]) as $log) {
            $this->assertStringNotContainsString($token, (string) $log['details']);
        }
    }

    public function testQrValidityNeverExceedsReservation(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $row = $this->row($res['id']);
        $this->assertLessThanOrEqual(strtotime($row['reserved_until']), strtotime($row['token_expires_at']));
        $this->assertEqualsWithDelta(time() + Config::getTokenTtlMinutes() * 60, strtotime($row['token_expires_at']), 5);
    }

    // RN01
    public function testIncompatibleTonerIsRefused(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerB1, '', false);
        $this->assertFalse($res['ok']);
        $this->assertSame(0, StockService::getReservedCount($this->tonerB1));
    }

    // RN02
    public function testNoBalanceIsRefused(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerA2, '', false);
        $this->assertFalse($res['ok']);
    }

    // RN02: dois pedidos tiram duas unidades e o terceiro é recusado
    public function testThirdRequestIsRefusedWhenBalanceRunsOut(): void
    {
        $this->assertTrue(Request::createFor(101, $this->printerA, $this->tonerA1, '', false)['ok']);
        $this->assertTrue(Request::createFor(102, $this->printerA, $this->tonerA1, '', false)['ok']);
        $third = Request::createFor(103, $this->printerA, $this->tonerA1, '', false);
        $this->assertFalse($third['ok']);
        $this->assertSame(0, StockService::getAvailable($this->tonerA1));
    }

    // RN03
    public function testSameUserPrinterAndTonerIsRefused(): void
    {
        $this->assertTrue(Request::createFor(101, $this->printerA, $this->tonerA1, '', false)['ok']);
        $dup = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertFalse($dup['ok']);
        $this->assertSame(1, StockService::getReservedCount($this->tonerA1), 'a duplicada não reserva');
    }

    public function testInvalidPrinterIsRefused(): void
    {
        $this->assertFalse(Request::createFor(101, 999999999, $this->tonerA1, '', false)['ok']);
        $this->assertFalse(Request::createFor(101, 0, $this->tonerA1, '', false)['ok']);
    }

    // RN04
    public function testReissueInvalidatesThePreviousQrAndKeepsTheReservation(): void
    {
        $res   = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $first = $res['qr']['payload'];

        $_SESSION['glpiactiveprofile']['plugin_tonerqr_request'] = READ; // dono com direito "requisitar"
        $again = Request::reissueQr($res['id'], 101);
        $this->assertTrue($again['ok'], implode(' ', $again['errors']));
        $row = $this->row($res['id']);
        $this->assertNotSame(TokenService::OK, TokenService::verify(Config::getHmacSecret(), $first, $row));
        $this->assertSame(TokenService::OK, TokenService::verify(Config::getHmacSecret(), $again['qr']['payload'], $row));
        $this->assertSame(1, StockService::getReservedCount($this->tonerA1));
    }

    public function testIssueQrDirectlyReplacesTheToken(): void
    {
        $res    = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $first  = $res['qr']['payload'];
        $second = Request::issueQr($res['id'], 101);

        $row = $this->row($res['id']);
        $this->assertNotSame($first, $second['payload']);
        $this->assertNotSame(TokenService::OK, TokenService::verify(Config::getHmacSecret(), $first, $row));
        $this->assertSame(TokenService::OK, TokenService::verify(Config::getHmacSecret(), $second['payload'], $row));
    }

    // RN09 + saldo volta
    public function testCancelReleasesTheBalanceAndKillsTheQr(): void
    {
        $this->grantManageInSession();
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertSame(1, StockService::getAvailable($this->tonerA1));

        $c = Request::cancelRequest($res['id'], 101);
        $this->assertTrue($c['ok'], implode(' ', $c['errors']));

        $row = $this->row($res['id']);
        $this->assertSame(Request::STATUS_CANCELLED, $row['status']);
        $this->assertSame(2, StockService::getAvailable($this->tonerA1));
        // o token permanece, mas o estado bloqueia a entrega e a tela diz "cancelada"
        $this->assertSame(
            Request::STATE_CANCELLED,
            Request::inspectQr($res['qr']['payload'], 555, false)['state']
        );

        // não cancela de novo
        $this->assertFalse(Request::cancelRequest($res['id'], 101)['ok']);
        // não gera QR para requisição cancelada
        $this->assertFalse(Request::reissueQr($res['id'], 101)['ok']);
    }

    // RN10
    public function testActionsAreLogged(): void
    {
        global $DB;
        $this->grantManageInSession();
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        Request::cancelRequest($res['id'], 101);

        $actions = [];
        foreach ($DB->request(['FROM' => RequestLog::getTable(), 'WHERE' => ['requests_id' => $res['id']], 'ORDER' => 'id']) as $l) {
            $actions[] = $l['action'];
            $this->assertSame(101, (int) $l['users_id']);
            $this->assertNotEmpty($l['date_creation']);
        }
        $this->assertSame(['created', 'qr_issued', 'cancelled'], $actions);
    }

    public function testLogRefusesUnknownActionAndStripsSecrets(): void
    {
        $this->expectException(InvalidArgumentException::class);
        RequestLog::log(1, 'hackeado');
    }

    public function testLogSanitizesSensitiveKeys(): void
    {
        $clean = RequestLog::sanitizeDetails(['reason' => 'x', 'token' => 'T', 'nested' => ['hmac' => 'H', 'ok' => 1], 'T' => 'z']);
        // a comparação de chaves ignora maiúsculas: "T" também é descartada
        $this->assertSame(['reason' => 'x', 'nested' => ['ok' => 1]], $clean);
    }

    /** Em CLI não há perfil ativo; simula um gestor para as ações que checam direito. */
    private function grantManageInSession(): void
    {
        $_SESSION['glpiactiveprofile']['plugin_tonerqr_manage'] = READ;
    }
}
