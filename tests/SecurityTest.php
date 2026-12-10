<?php

use GlpiPlugin\Tonerqr\Config;
use GlpiPlugin\Tonerqr\Request;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/TonerFixtureTrait.php';

/** Controles da seção "Segurança e permissões" que não pertencem a outra fase. */
class SecurityTest extends TestCase
{
    use TonerFixtureTrait;

    protected function setUp(): void
    {
        $this->setUpFixtures();
        $_SESSION['plugin_tonerqr_qr'] = [];
    }

    protected function tearDown(): void
    {
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_manage']);
        $this->tearDownFixtures();
    }

    public function testHmacSecretIsStoredEncryptedButReadsBackAsPlainHex(): void
    {
        $raw = \Config::getConfigurationValues(Config::CONTEXT, ['hmac_secret'])['hmac_secret'] ?? '';
        $this->assertStringStartsWith('enc:', $raw);
        $this->assertDoesNotMatchRegularExpression('/^[0-9a-f]{64}$/', $raw, 'o banco não guarda o segredo em claro');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', Config::getHmacSecret());
    }

    public function testManagerOfAnotherEntityCannotCancelOrReissue(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $this->assertTrue($res['ok']);

        $_SESSION['glpiactiveprofile']['plugin_tonerqr_manage'] = READ;
        $_SESSION['glpiactiveentities'] = [987654]; // outra entidade

        $this->assertFalse(Request::cancelRequest($res['id'], 555)['ok']);
        $this->assertFalse(Request::reissueQr($res['id'], 555)['ok']);

        $_SESSION['glpiactiveentities'] = [0];
        $this->assertTrue(Request::cancelRequest($res['id'], 555)['ok']);
    }

    public function testUserWithoutRequestRightCannotActOnEvenOwnRequest(): void
    {
        $res = Request::createFor(101, $this->printerA, $this->tonerA1, '', false);
        $row = ['users_id' => 101, 'entities_id' => 0];
        unset($_SESSION['glpiactiveprofile']['plugin_tonerqr_request'], $_SESSION['glpiactiveprofile']['plugin_tonerqr_manage']);
        $this->assertFalse(Request::canActOn($row, 101));
    }
}
