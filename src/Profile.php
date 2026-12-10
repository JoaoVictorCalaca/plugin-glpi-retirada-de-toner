<?php

namespace GlpiPlugin\Tonerqr;

use CommonDBTM;
use CommonGLPI;
use Html;
use Profile as GlpiProfile;
use ProfileRight;
use Session;

/**
 * Direitos do plugin por perfil. Cada direito é uma chave liga/desliga (flag READ).
 *
 *  - plugin_tonerqr_request: criar, ver e cancelar as próprias requisições
 *  - plugin_tonerqr_deliver: ler QR, confirmar entrega, ver todas as requisições
 *  - plugin_tonerqr_manage:  relatórios, configuração, cancelar qualquer requisição
 */
class Profile extends CommonDBTM
{
    public const RIGHT_REQUEST = 'plugin_tonerqr_request';
    public const RIGHT_DELIVER = 'plugin_tonerqr_deliver';
    public const RIGHT_MANAGE  = 'plugin_tonerqr_manage';

    public static $rightname = 'profile';

    /** @return array<string,string> direito => rótulo */
    public static function getRightLabels(): array
    {
        return [
            self::RIGHT_REQUEST => __('Requisitar toner (criar, ver e cancelar as próprias requisições)', 'tonerqr'),
            self::RIGHT_DELIVER => __('Entregar toner (ler QR, confirmar entrega e ver todas as requisições)', 'tonerqr'),
            self::RIGHT_MANAGE  => __('Gerenciar (relatórios, configuração e cancelar qualquer requisição)', 'tonerqr'),
        ];
    }

    /** @return string[] */
    public static function getRightNames(): array
    {
        return array_keys(self::getRightLabels());
    }

    /**
     * Direitos aplicáveis a um perfil: a interface simplificada (helpdesk) só usa "requisitar".
     *
     * @return string[]
     */
    public static function getRightNamesForInterface(string $interface): array
    {
        return $interface === 'helpdesk' ? [self::RIGHT_REQUEST] : self::getRightNames();
    }

    public static function hasRight(string $right): bool
    {
        return (bool) Session::haveRight($right, READ);
    }

    public static function hasAnyRight(): bool
    {
        foreach (self::getRightNames() as $right) {
            if (self::hasRight($right)) {
                return true;
            }
        }
        return false;
    }

    public static function getTypeName($nb = 0)
    {
        return __('Retirada de toner', 'tonerqr');
    }

    // ---- Instalação -------------------------------------------------------

    /**
     * Cria as linhas de direitos para todos os perfis (sem nenhum direito) e concede os
     * três direitos aos perfis que já administram a configuração do GLPI (config UPDATE).
     * Os demais perfis (almoxarife, usuários) são configurados pelo administrador.
     */
    public static function installRights(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $existing = [];
        foreach ($DB->request(['SELECT' => 'name', 'DISTINCT' => true, 'FROM' => ProfileRight::getTable()]) as $row) {
            $existing[$row['name']] = true;
        }
        $missing = array_values(array_filter(
            self::getRightNames(),
            static fn ($name) => !isset($existing[$name])
        ));
        if ($missing !== []) {
            ProfileRight::addProfileRights($missing);
        }

        $admins = $DB->request([
            'SELECT' => ['profiles_id'],
            'FROM'   => ProfileRight::getTable(),
            'WHERE'  => ['name' => 'config', 'rights' => ['&', UPDATE]],
        ]);
        foreach ($admins as $row) {
            $rights = [];
            foreach ($missing as $name) {
                $rights[$name] = READ;
            }
            if ($rights !== []) {
                ProfileRight::updateProfileRights((int) $row['profiles_id'], $rights);
            }
        }
    }

    public static function uninstallRights(): void
    {
        ProfileRight::deleteProfileRights(self::getRightNames());
    }

    // ---- Aba em Administração > Perfis -------------------------------------

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (
            $item instanceof GlpiProfile
            && $item->getID() > 0
        ) {
            return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof GlpiProfile) {
            self::showForProfile((int) $item->getID(), (string) ($item->fields['interface'] ?? 'central'));
        }
        return true;
    }

    public static function showForProfile(int $profiles_id, string $interface = 'central'): void
    {
        if (!Session::haveRight('profile', READ)) {
            return;
        }
        $can_edit = (bool) Session::haveRight('profile', UPDATE);
        $current  = ProfileRight::getProfileRights($profiles_id, self::getRightNames());

        echo "<div class='spaced'>";
        if ($can_edit) {
            echo "<form method='post' action='" . self::getFormActionUrl() . "'>";
        }
        echo "<table class='tab_cadre_fixe'>";
        echo "<tr><th colspan='2'>" . htmlspecialchars(self::getTypeName()) . "</th></tr>";
        foreach (self::getRightLabels() as $right => $label) {
            if (!in_array($right, self::getRightNamesForInterface($interface), true)) {
                continue;
            }
            $checked = ((int) ($current[$right] ?? 0) & READ) ? 'checked' : '';
            $disabled = $can_edit ? '' : 'disabled';
            echo "<tr class='tab_bg_2'><td width='70%'>" . htmlspecialchars($label) . "</td><td>";
            echo "<input type='hidden' name='rights[" . htmlspecialchars($right) . "]' value='0'>";
            echo "<input type='checkbox' class='form-check-input' name='rights[" . htmlspecialchars($right) . "]' value='1' $checked $disabled>";
            echo "</td></tr>";
        }
        if ($can_edit) {
            echo "<tr class='tab_bg_2'><td colspan='2' class='center'>";
            echo Html::hidden('profiles_id', ['value' => $profiles_id]);
            echo Html::submit(_x('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo "</td></tr>";
        }
        echo "</table>";
        if ($can_edit) {
            Html::closeForm();
        }
        echo "</div>";
    }

    public static function getFormActionUrl(): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/tonerqr/front/profile.form.php';
    }

    /**
     * Grava os direitos vindos do formulário. Só aceita as chaves conhecidas.
     */
    public static function saveRights(int $profiles_id, array $posted): bool
    {
        $profile = new GlpiProfile();
        if (!$profile->getFromDB($profiles_id)) {
            return false;
        }
        $rights = [];
        foreach (self::getRightNamesForInterface((string) $profile->fields['interface']) as $name) {
            $rights[$name] = !empty($posted[$name]) ? READ : 0;
        }
        return (bool) ProfileRight::updateProfileRights($profiles_id, $rights);
    }
}
