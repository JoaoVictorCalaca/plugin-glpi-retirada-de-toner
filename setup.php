<?php

/**
 * Plugin tonerqr: retirada de toner com QR code.
 */

use GlpiPlugin\Tonerqr\Config as TonerqrConfig;
use GlpiPlugin\Tonerqr\Profile as TonerqrProfile;
use GlpiPlugin\Tonerqr\Request as TonerqrRequest;

define('PLUGIN_TONERQR_VERSION', '1.0.0');
define('PLUGIN_TONERQR_MIN_GLPI', '10.0.0');
define('PLUGIN_TONERQR_MAX_GLPI', '10.1.0');

// Dependências do Composer (biblioteca de QR code)
if (file_exists(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
}

/**
 * Inicialização do plugin.
 */
function plugin_init_tonerqr()
{
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['tonerqr'] = true;

    if (!Plugin::isPluginActive('tonerqr')) {
        return;
    }

    // Aba "Retirada de toner" em Administração > Perfis
    Plugin::registerClass(TonerqrProfile::class, ['addtabon' => ['Profile']]);

    // Menu "Retirada de toner" em Ativos (o núcleo só o mostra se canView() for verdadeiro)
    $PLUGIN_HOOKS['menu_toadd']['tonerqr'] = ['assets' => TonerqrRequest::class];

    // O núcleo descarta, no login, todo direito fora de Profile::$helpdesk_rights para perfis
    // da interface simplificada. Só "requisitar" faz sentido para quem usa essa interface.
    if (!in_array(TonerqrProfile::RIGHT_REQUEST, Profile::$helpdesk_rights, true)) {
        Profile::$helpdesk_rights[] = TonerqrProfile::RIGHT_REQUEST;
    }

    // Interface simplificada (Self-Service): solicitantes comuns costumam usar esse perfil
    // O núcleo não checa direitos nessa entrada, então só a registramos para quem tem algum direito.
    if (TonerqrProfile::hasAnyRight()) {
        $PLUGIN_HOOKS['helpdesk_menu_entry']['tonerqr']      = '/front/request.php';
        $PLUGIN_HOOKS['helpdesk_menu_entry_icon']['tonerqr'] = 'ti ti-droplet';
    }

    // Engrenagem em Configurar > Plugins
    $PLUGIN_HOOKS['config_page']['tonerqr'] = 'front/config.form.php';
}

/**
 * Nome, versão e requisitos exibidos em Configurar > Plugins.
 */
function plugin_version_tonerqr()
{
    return [
        'name'         => __('Retirada de toner', 'tonerqr'),
        'version'      => PLUGIN_TONERQR_VERSION,
        'author'       => 'Equipe de TI',
        'license'      => 'GPLv2+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TONERQR_MIN_GLPI,
                'max' => PLUGIN_TONERQR_MAX_GLPI,
            ],
            'php'  => [
                'min' => '7.4',
            ],
        ],
    ];
}

function plugin_tonerqr_check_prerequisites()
{
    return true;
}

function plugin_tonerqr_check_config($verbose = false)
{
    return true;
}
