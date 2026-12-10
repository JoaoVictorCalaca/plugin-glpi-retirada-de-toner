<?php

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use GlpiPlugin\Tonerqr\QrService;
use GlpiPlugin\Tonerqr\TokenService;
use PHPUnit\Framework\TestCase;

class QrServiceTest extends TestCase
{
    private function realisticUrl(): string
    {
        $payload = TokenService::buildPayload('segredo-de-teste', 123456, TokenService::generateToken(), '2030-01-01 12:00:00');
        return 'https://glpi.example.org/plugins/tonerqr/front/deliver.php?t=' . $payload;
    }

    public function testSvgDataUriIsGeneratedLocally(): void
    {
        $uri = QrService::renderDataUri($this->realisticUrl());
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $uri);
        $svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);
        $this->assertStringContainsString('<svg', $svg);
        $this->assertStringNotContainsString('http', str_replace('http://www.w3.org', '', $svg), 'sem recurso externo no SVG');
    }

    /**
     * A URL real (~190 caracteres) precisa caber num QR de tamanho legível por câmera de celular.
     * (A biblioteca 4.x não tem decodificador: a leitura de ponta a ponta é feita com um celular.)
     */
    public function testRealisticUrlFitsInAReadableQrVersion(): void
    {
        $url = $this->realisticUrl();
        $this->assertGreaterThan(150, strlen($url));

        $options = new QROptions([
            'version'  => QRCode::VERSION_AUTO,
            'eccLevel' => QRCode::ECC_M,
        ]);
        $matrix  = (new QRCode($options))->getMatrix($url);
        $modules = $matrix->size();

        // versão = (módulos - 17) / 4; até a versão 14 (73 módulos) é confortável de ler
        $this->assertLessThanOrEqual(73, $modules, "QR de {$modules} módulos é denso demais");
        $this->assertSame(QRCode::ECC_M, $matrix->eccLevel());
    }

    public function testDeliverUrlUsesTheDeliverPageAndKeepsThePayload(): void
    {
        $url = QrService::buildDeliverUrl('7.abc.def');
        $this->assertStringEndsWith('/plugins/tonerqr/front/deliver.php?t=7.abc.def', $url);
    }
}
