<?php

namespace GlpiPlugin\Tonerqr;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Gera a imagem do QR localmente (biblioteca chillerlan/php-qrcode, sem serviço externo).
 */
class QrService
{
    /** @return string data URI "data:image/svg+xml;base64,..." pronta para <img src> */
    public static function renderDataUri(string $data): string
    {
        $options = new QROptions([
            'version'      => QRCode::VERSION_AUTO,
            'eccLevel'     => QRCode::ECC_M,
            'outputType'   => QRCode::OUTPUT_MARKUP_SVG,
            'imageBase64'  => true,
            'addQuietzone' => true,
            'svgViewBox'   => true,
        ]);

        return (new QRCode($options))->render($data);
    }

    /** URL que vai dentro do QR (a leitura é GET e nunca baixa estoque). */
    public static function buildDeliverUrl(string $payload): string
    {
        global $CFG_GLPI;

        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        if ($base === '') {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base   = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        }

        return $base . '/plugins/tonerqr/front/deliver.php?t=' . $payload;
    }
}
