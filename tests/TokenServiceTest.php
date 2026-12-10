<?php

use GlpiPlugin\Tonerqr\TokenService;
use PHPUnit\Framework\TestCase;

class TokenServiceTest extends TestCase
{
    private const SECRET = 'segredo-de-teste-0123456789abcdef';

    private function row(string $token, int $id = 7, string $expires = '2030-01-01 12:00:00'): array
    {
        return [
            'id'               => $id,
            'token_hash'       => TokenService::hashToken($token),
            'token_expires_at' => $expires,
        ];
    }

    public function testGenerateTokenHas32BytesAsHexAndIsRandom(): void
    {
        $a = TokenService::generateToken();
        $b = TokenService::generateToken();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $a);
        $this->assertNotSame($a, $b);
    }

    public function testHashIsSha256NotTheToken(): void
    {
        $token = TokenService::generateToken();
        $hash  = TokenService::hashToken($token);
        $this->assertSame(hash('sha256', $token), $hash);
        $this->assertNotSame($token, $hash);
        $this->assertSame(64, strlen($hash));
    }

    public function testSignDependsOnEveryField(): void
    {
        $t = TokenService::generateToken();
        $base = TokenService::sign(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        $this->assertSame($base, TokenService::sign(self::SECRET, 7, $t, '2030-01-01 12:00:00'));
        $this->assertNotSame($base, TokenService::sign(self::SECRET, 8, $t, '2030-01-01 12:00:00'));
        $this->assertNotSame($base, TokenService::sign(self::SECRET, 7, TokenService::generateToken(), '2030-01-01 12:00:00'));
        $this->assertNotSame($base, TokenService::sign(self::SECRET, 7, $t, '2030-01-01 12:00:01'));
        $this->assertNotSame($base, TokenService::sign('outro-segredo', 7, $t, '2030-01-01 12:00:00'));
    }

    public function testSignRejectsEmptySecret(): void
    {
        $this->expectException(InvalidArgumentException::class);
        TokenService::sign('', 1, 'x', 'y');
    }

    public function testPayloadRoundTrip(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload(self::SECRET, 42, $t, '2030-01-01 12:00:00');
        $parsed = TokenService::parsePayload($p);
        $this->assertSame(42, $parsed['id']);
        $this->assertSame($t, $parsed['token']);
        $this->assertSame(64, strlen($parsed['hmac']));
    }

    /** @dataProvider malformedProvider */
    public function testMalformedPayloads(string $payload): void
    {
        $this->assertNull(TokenService::parsePayload($payload));
        $this->assertSame(TokenService::MALFORMED, TokenService::verify(self::SECRET, $payload, $this->row('x')));
    }

    public static function malformedProvider(): array
    {
        $h = str_repeat('a', 64);
        return [
            'vazio'            => [''],
            'sem partes'       => ['abc'],
            'id não numérico'  => ["x.$h.$h"],
            'token curto'      => ["7.abc.$h"],
            'hex maiúsculo'    => ['7.' . strtoupper($h) . ".$h"],
            'parte extra'      => ["7.$h.$h.$h"],
            'injeção de SQL'   => ["7' OR '1'='1.$h.$h"],
        ];
    }

    public function testValidPayloadIsAccepted(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        $this->assertSame(TokenService::OK, TokenService::verify(self::SECRET, $p, $this->row($t)));
    }

    public function testExpiredToken(): void
    {
        $t = TokenService::generateToken();
        $exp = '2030-01-01 12:00:00';
        $p = TokenService::buildPayload(self::SECRET, 7, $t, $exp);
        $after = strtotime($exp) + 1;
        $this->assertSame(TokenService::EXPIRED, TokenService::verify(self::SECRET, $p, $this->row($t, 7, $exp), $after));
        // exatamente no limite ainda vale
        $this->assertSame(TokenService::OK, TokenService::verify(self::SECRET, $p, $this->row($t, 7, $exp), strtotime($exp)));
    }

    public function testChangingAnyCharacterIsRejected(): void
    {
        $t   = TokenService::generateToken();
        $row = $this->row($t);
        $p   = TokenService::buildPayload(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        // Troca cada caractere do token e do hmac (um por vez) e exige recusa
        $offset = strlen('7.');
        for ($i = 0; $i < 64 * 2 + 1; $i++) {
            $pos = $offset + $i;
            if ($p[$pos] === '.') {
                continue;
            }
            $tampered = $p;
            $tampered[$pos] = $p[$pos] === 'a' ? 'b' : 'a';
            $this->assertNotSame(TokenService::OK, TokenService::verify(self::SECRET, $tampered, $row), "posição $pos");
        }
    }

    public function testWrongSecretFailsOnSignature(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload('segredo-do-atacante', 7, $t, '2030-01-01 12:00:00');
        $this->assertSame(TokenService::BAD_SIGNATURE, TokenService::verify(self::SECRET, $p, $this->row($t)));
    }

    public function testNewTokenInvalidatesTheOldOne(): void
    {
        $old = TokenService::generateToken();
        $oldPayload = TokenService::buildPayload(self::SECRET, 7, $old, '2030-01-01 12:00:00');
        $new = TokenService::generateToken();
        $rowAfterReissue = $this->row($new); // hash do token novo substitui o antigo
        $this->assertNotSame(TokenService::OK, TokenService::verify(self::SECRET, $oldPayload, $rowAfterReissue));
    }

    public function testValidSignatureButWrongHashIsBadToken(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        $row = $this->row(TokenService::generateToken()); // hash de outro token
        $this->assertSame(TokenService::BAD_TOKEN, TokenService::verify(self::SECRET, $p, $row));
    }

    public function testUnknownRequestOrIdMismatch(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        $this->assertSame(TokenService::UNKNOWN, TokenService::verify(self::SECRET, $p, null));
        $this->assertSame(TokenService::UNKNOWN, TokenService::verify(self::SECRET, $p, $this->row($t, 8)));
    }

    public function testRequestWithoutActiveTokenIsRejected(): void
    {
        $t = TokenService::generateToken();
        $p = TokenService::buildPayload(self::SECRET, 7, $t, '2030-01-01 12:00:00');
        $row = ['id' => 7, 'token_hash' => null, 'token_expires_at' => null]; // ex.: cancelada
        $this->assertSame(TokenService::BAD_SIGNATURE, TokenService::verify(self::SECRET, $p, $row));
    }
}
