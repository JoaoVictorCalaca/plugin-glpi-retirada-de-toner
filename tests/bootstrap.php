<?php

/**
 * Bootstrap dos testes: carrega o GLPI em CLI (banco de homologação) e ativa o plugin.
 * NUNCA aponte para o banco de produção: os testes de banco rodam dentro de transação com rollback,
 * mas ainda assim só devem rodar no ambiente de teste.
 */

define('GLPI_ROOT', dirname(__DIR__, 3));

// Silencia avisos de sessão do GLPI em CLI (headers already sent)
error_reporting(E_ALL & ~E_WARNING & ~E_NOTICE & ~E_DEPRECATED);
include GLPI_ROOT . '/inc/includes.php';
error_reporting(E_ALL);

require_once dirname(__DIR__) . '/vendor/autoload.php';

Plugin::load('tonerqr', true);

if (!class_exists(\GlpiPlugin\Tonerqr\Request::class)) {
    fwrite(STDERR, "Plugin tonerqr não carregou.\n");
    exit(1);
}
