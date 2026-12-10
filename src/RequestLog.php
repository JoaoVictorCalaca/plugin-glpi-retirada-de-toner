<?php

namespace GlpiPlugin\Tonerqr;

use CommonDBTM;
use Session;

/**
 * Auditoria (RN10): toda ação é gravada com usuário, IP e horário.
 * O token NUNCA é gravado: log() descarta qualquer chave sensível de $details.
 */
class RequestLog extends CommonDBTM
{
    public static $rightname = 'plugin_tonerqr_deliver';

    public $dohistory = false;

    public const ACTION_CREATED     = 'created';
    public const ACTION_QR_ISSUED   = 'qr_issued';
    public const ACTION_SCAN_FAILED = 'scan_failed';
    public const ACTION_DELIVERED   = 'delivered';
    public const ACTION_CANCELLED   = 'cancelled';
    public const ACTION_EXPIRED     = 'expired';
    public const ACTION_BLOCKED     = 'blocked';

    /** Chaves que nunca podem ir para o log. */
    private const FORBIDDEN_KEYS = ['token', 't', 'hmac', 'token_hash', 'secret', 'hmac_secret'];

    /** O nome da tabela não segue a convenção automática do GLPI (requestlogs). */
    public static function getTable($classname = null)
    {
        return 'glpi_plugin_tonerqr_logs';
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Log de requisição', 'Logs de requisição', $nb, 'tonerqr');
    }

    /** @return string[] */
    public static function getActions(): array
    {
        return [
            self::ACTION_CREATED,
            self::ACTION_QR_ISSUED,
            self::ACTION_SCAN_FAILED,
            self::ACTION_DELIVERED,
            self::ACTION_CANCELLED,
            self::ACTION_EXPIRED,
            self::ACTION_BLOCKED,
        ];
    }

    /**
     * Grava uma entrada de log.
     *
     * @param int         $requests_id requisição (0 se a leitura não identificou nenhuma)
     * @param string      $action      uma das ACTION_*
     * @param array       $details     dados extras (motivo de falha etc.), sem token
     * @param int|null    $users_id    null = usuário da sessão; 0 = ação do sistema
     * @param string|null $ip          null = IP da requisição atual
     *
     * @return int|false id gravado
     */
    public static function log(int $requests_id, string $action, array $details = [], ?int $users_id = null, ?string $ip = null)
    {
        if (!in_array($action, self::getActions(), true)) {
            throw new \InvalidArgumentException('Ação de log inválida: ' . $action);
        }

        $entry = new self();

        return $entry->add([
            'requests_id'   => $requests_id,
            'action'        => $action,
            'users_id'      => $users_id ?? (int) Session::getLoginUserID(),
            'ip'            => $ip ?? self::getClientIp(),
            'details'       => $details === [] ? null : json_encode(
                self::sanitizeDetails($details),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
            'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
        ]);
    }

    public static function sanitizeDetails(array $details): array
    {
        foreach ($details as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_KEYS, true)) {
                unset($details[$key]);
            } elseif (is_array($value)) {
                $details[$key] = self::sanitizeDetails($value);
            }
        }
        return $details;
    }

    /** IP do cliente; em CLI ou testes não há REMOTE_ADDR. */
    public static function getClientIp(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        return ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) ? $ip : null;
    }
}
