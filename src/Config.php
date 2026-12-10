<?php

namespace GlpiPlugin\Tonerqr;

use Config as GlpiConfig;

/**
 * Acesso às configurações do plugin (tabela glpi_configs, contexto plugin:tonerqr).
 * Não é um CommonDBTM: apenas um wrapper estático. A tela entra na Fase 2.
 */
class Config
{
    private const SECRET_PREFIX = 'enc:';

    public const CONTEXT = 'plugin:tonerqr';

    /** Valores padrão (hmac_secret é gerado na instalação). */
    public static function getDefaults(): array
    {
        return [
            'token_ttl_minutes'        => 15,
            'reservation_hours'        => 24,
            'max_quantity_per_request' => 1,
        ];
    }

    /**
     * Grava os padrões só onde ainda não há valor e gera o hmac_secret uma única vez,
     * para que reinstalar não invalide QRs já emitidos.
     */
    public static function installDefaults(): void
    {
        $current = GlpiConfig::getConfigurationValues(self::CONTEXT);
        $new     = [];

        foreach (self::getDefaults() as $name => $value) {
            if (!array_key_exists($name, $current)) {
                $new[$name] = $value;
            }
        }
        if (empty($current['hmac_secret'])) {
            $new['hmac_secret'] = self::encryptSecret(bin2hex(random_bytes(32)));
        } elseif (strpos((string) $current['hmac_secret'], self::SECRET_PREFIX) !== 0) {
            // segredo gravado em texto puro por versão anterior: passa a ser guardado cifrado
            $new['hmac_secret'] = self::encryptSecret((string) $current['hmac_secret']);
        }

        if ($new !== []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $new);
        }
    }

    public static function removeAll(): void
    {
        $names = array_keys(GlpiConfig::getConfigurationValues(self::CONTEXT));
        if ($names !== []) {
            GlpiConfig::deleteConfigurationValues(self::CONTEXT, $names);
        }
    }

    /** URL da página de configuração (relativa à raiz do GLPI quando $full = false). */
    public static function getFormUrl(bool $full = true): string
    {
        global $CFG_GLPI;
        $path = '/plugins/tonerqr/front/config.form.php';
        return $full ? $CFG_GLPI['root_doc'] . $path : $path;
    }

    /**
     * Valida e grava as configurações editáveis. O segredo HMAC e a quantidade máxima
     * (fixa em 1 na versão 1) não são alteráveis por aqui.
     *
     * @return string[] mensagens de erro; vazio quando gravou
     */
    public static function save(array $input): array
    {
        $limits = [
            'token_ttl_minutes' => [1, 1440, __('Validade do QR (minutos)', 'tonerqr')],
            'reservation_hours' => [1, 720, __('Validade da reserva (horas)', 'tonerqr')],
        ];
        $errors = [];
        $values = [];
        foreach ($limits as $name => [$min, $max, $label]) {
            $raw = $input[$name] ?? null;
            if (!is_string($raw) && !is_int($raw) || !preg_match('/^\d+$/', (string) $raw)
                || (int) $raw < $min || (int) $raw > $max
            ) {
                $errors[] = sprintf(__('%1$s deve ser um número inteiro entre %2$d e %3$d.', 'tonerqr'), $label, $min, $max);
                continue;
            }
            $values[$name] = (int) $raw;
        }
        if ($errors === []) {
            GlpiConfig::setConfigurationValues(self::CONTEXT, $values);
        }
        return $errors;
    }

    public static function get(string $name, $default = null)
    {
        $values = GlpiConfig::getConfigurationValues(self::CONTEXT, [$name]);
        if (array_key_exists($name, $values)) {
            return $values[$name];
        }
        return $default ?? (self::getDefaults()[$name] ?? null);
    }

    public static function getTokenTtlMinutes(): int
    {
        return max(1, (int) self::get('token_ttl_minutes'));
    }

    public static function getReservationHours(): int
    {
        return max(1, (int) self::get('reservation_hours'));
    }

    public static function getMaxQuantityPerRequest(): int
    {
        return max(1, (int) self::get('max_quantity_per_request'));
    }

    /** Segredo do HMAC. Nunca exibir nem registrar em log. */
    public static function getHmacSecret(): string
    {
        $stored = (string) self::get('hmac_secret', '');
        if (strpos($stored, self::SECRET_PREFIX) === 0) {
            return (string) (new \GLPIKey())->decrypt(substr($stored, strlen(self::SECRET_PREFIX)));
        }
        return $stored; // legado em texto puro, até o próximo install/atualização
    }

    /** O segredo fica cifrado com a chave do GLPI (config/glpicrypt.key): um dump do banco não o revela. */
    private static function encryptSecret(string $plain): string
    {
        return self::SECRET_PREFIX . (new \GLPIKey())->encrypt($plain);
    }
}
