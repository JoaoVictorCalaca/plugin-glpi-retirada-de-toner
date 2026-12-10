<?php

/**
 * Instalação e remoção do plugin tonerqr (Fase 1).
 * Idempotente: reinstalar não duplica tabelas nem regenera o hmac_secret.
 */

use GlpiPlugin\Tonerqr\Config as TonerqrConfig;
use GlpiPlugin\Tonerqr\CronTask as TonerqrCronTask;
use GlpiPlugin\Tonerqr\Profile as TonerqrProfile;
use GlpiPlugin\Tonerqr\Request;
use GlpiPlugin\Tonerqr\RequestLog;

function plugin_tonerqr_install()
{
    /** @var \DBmysql $DB */
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();

    $requests = Request::getTable();
    if (!$DB->tableExists($requests)) {
        $DB->doQueryOrDie(
            "CREATE TABLE `$requests` (
                `id` int $sign NOT NULL AUTO_INCREMENT,
                `entities_id` int $sign NOT NULL DEFAULT '0',
                `users_id` int $sign NOT NULL DEFAULT '0',
                `printers_id` int $sign NOT NULL DEFAULT '0',
                `cartridgeitems_id` int $sign NOT NULL DEFAULT '0',
                `status` varchar(20) NOT NULL DEFAULT 'pending',
                `token_hash` char(64) DEFAULT NULL,
                `token_expires_at` timestamp NULL DEFAULT NULL,
                `reserved_until` timestamp NULL DEFAULT NULL,
                `delivered_by` int $sign NOT NULL DEFAULT '0',
                `delivered_at` timestamp NULL DEFAULT NULL,
                `cartridges_id` int $sign NOT NULL DEFAULT '0',
                `comment` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `entities_id` (`entities_id`),
                KEY `users_id` (`users_id`),
                KEY `printers_id` (`printers_id`),
                KEY `cartridgeitems_id` (`cartridgeitems_id`),
                KEY `status` (`status`),
                KEY `token_hash` (`token_hash`),
                KEY `reserved_until` (`reserved_until`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC",
            'Erro ao criar a tabela ' . $requests
        );
    }

    $logs = RequestLog::getTable();
    if (!$DB->tableExists($logs)) {
        $DB->doQueryOrDie(
            "CREATE TABLE `$logs` (
                `id` int $sign NOT NULL AUTO_INCREMENT,
                `requests_id` int $sign NOT NULL DEFAULT '0',
                `action` varchar(20) NOT NULL DEFAULT '',
                `users_id` int $sign NOT NULL DEFAULT '0',
                `ip` varchar(45) DEFAULT NULL,
                `details` text,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `requests_id` (`requests_id`),
                KEY `action` (`action`),
                KEY `users_id` (`users_id`),
                KEY `date_creation` (`date_creation`)
            ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC",
            'Erro ao criar a tabela ' . $logs
        );
    }

    TonerqrConfig::installDefaults();
    TonerqrProfile::installRights();
    Request::installDisplayPreferences();
    TonerqrCronTask::register();

    return true;
}

function plugin_tonerqr_uninstall()
{
    /** @var \DBmysql $DB */
    global $DB;

    foreach ([Request::getTable(), RequestLog::getTable()] as $table) {
        $DB->doQueryOrDie("DROP TABLE IF EXISTS `$table`", 'Erro ao remover a tabela ' . $table);
    }

    TonerqrConfig::removeAll();
    TonerqrProfile::uninstallRights();
    Request::uninstallDisplayPreferences();
    TonerqrCronTask::unregister();

    return true;
}

/**
 * Restringe a lista de requisições: quem não tem direito de entrega nem de gestão
 * só enxerga as próprias. Aplicado pelo mecanismo de busca do núcleo no servidor,
 * então alterar os parâmetros da URL não amplia o resultado.
 */
function plugin_tonerqr_addDefaultWhere($itemtype)
{
    if ($itemtype !== Request::class) {
        return '';
    }
    if (TonerqrProfile::hasRight(TonerqrProfile::RIGHT_DELIVER) || TonerqrProfile::hasRight(TonerqrProfile::RIGHT_MANAGE)) {
        return '';
    }
    return '(`' . Request::getTable() . '`.`users_id` = ' . (int) Session::getLoginUserID() . ')';
}
