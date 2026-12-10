<?php

namespace GlpiPlugin\Tonerqr;

/**
 * Token do QR: gera, assina (HMAC) e valida. Sem dependência do GLPI para ser testável.
 *
 * Conteúdo do QR: "<id>.<token>.<hmac>" onde
 *   token = 32 bytes de random_bytes em hexadecimal (64 caracteres)
 *   hmac  = HMAC-SHA256(segredo, "<id>|<token>|<token_expires_at>")
 * No banco fica apenas SHA-256(token); o token em claro nunca é gravado.
 *
 * Ordem de validação (SPEC): primeiro o HMAC, depois o hash do token (hash_equals),
 * depois a validade. O estado da requisição (entregue, cancelada) é checado por quem chama.
 */
class TokenService
{
    public const OK            = 'ok';
    public const MALFORMED     = 'malformed';
    public const UNKNOWN       = 'unknown';
    public const BAD_SIGNATURE = 'bad_signature';
    public const BAD_TOKEN     = 'bad_token';
    public const EXPIRED       = 'expired';

    private const PAYLOAD_PATTERN = '/^(\d{1,10})\.([0-9a-f]{64})\.([0-9a-f]{64})$/';

    public static function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function sign(string $secret, int $id, string $token, string $expiresAt): string
    {
        if ($secret === '') {
            throw new \InvalidArgumentException('Segredo HMAC vazio.');
        }
        return hash_hmac('sha256', $id . '|' . $token . '|' . $expiresAt, $secret);
    }

    public static function buildPayload(string $secret, int $id, string $token, string $expiresAt): string
    {
        return $id . '.' . $token . '.' . self::sign($secret, $id, $token, $expiresAt);
    }

    /** @return array{id:int,token:string,hmac:string}|null */
    public static function parsePayload(string $payload): ?array
    {
        if (!preg_match(self::PAYLOAD_PATTERN, $payload, $m)) {
            return null;
        }
        return ['id' => (int) $m[1], 'token' => $m[2], 'hmac' => $m[3]];
    }

    /**
     * Valida o conteúdo do QR contra a linha da requisição.
     *
     * @param string     $secret  segredo HMAC da configuração
     * @param string     $payload "<id>.<token>.<hmac>"
     * @param array|null $row     linha de glpi_plugin_tonerqr_requests (id, token_hash, token_expires_at)
     * @param int|null   $now     timestamp atual (injetável em testes)
     *
     * @return string uma das constantes (OK, MALFORMED, UNKNOWN, BAD_SIGNATURE, BAD_TOKEN, EXPIRED)
     */
    public static function verify(string $secret, string $payload, ?array $row, ?int $now = null): string
    {
        $parts = self::parsePayload($payload);
        if ($parts === null) {
            return self::MALFORMED;
        }
        if ($row === null || (int) ($row['id'] ?? 0) !== $parts['id']) {
            return self::UNKNOWN;
        }

        $expiresAt = (string) ($row['token_expires_at'] ?? '');
        $tokenHash = (string) ($row['token_hash'] ?? '');
        if ($secret === '' || $expiresAt === '' || $tokenHash === '') {
            return self::BAD_SIGNATURE;
        }

        // 1) HMAC
        $expected = self::sign($secret, $parts['id'], $parts['token'], $expiresAt);
        if (!hash_equals($expected, $parts['hmac'])) {
            return self::BAD_SIGNATURE;
        }
        // 2) hash do token
        if (!hash_equals($tokenHash, self::hashToken($parts['token']))) {
            return self::BAD_TOKEN;
        }
        // 3) validade
        $limit = strtotime($expiresAt);
        if ($limit === false || ($now ?? time()) > $limit) {
            return self::EXPIRED;
        }

        return self::OK;
    }
}
