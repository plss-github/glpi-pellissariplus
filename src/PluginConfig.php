<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Aba de features do plugin em Configurar > Configuração geral.
 *
 * Registrada com `['addtabon' => Config::class]` em setup.php.
 * O formulário faz POST para front/plugin_config.form.php, que salva
 * e redireciona de volta para a aba.
 */

namespace GlpiPlugin\Refactorytools;

use CommonGLPI;
use Config;
use Glpi\Application\View\TemplateRenderer;
use Session;

class PluginConfig extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Pellissari RefactoryTools';
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-week';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Config) {
            return self::createTabEntry(self::getTypeName(), 0, get_class($item), self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Config)) {
            return false;
        }

        TemplateRenderer::getInstance()->display('@refactorytools/plugin_config.html.twig', [
            'settings' => Settings::getAll(),
            'features' => self::getFeatureCards(),
            'csrf'     => Session::getNewCSRFToken(),
        ]);

        return true;
    }

    /**
     * @return array<string, array{icon: string, title: string, description: string}>
     */
    public static function getFeatureCards(): array
    {
        return [
            'feature_planning' => [
                'icon'        => 'ti ti-calendar-week',
                'title'       => __('Planning module', 'refactorytools'),
                'description' => __('Replaces the native Planning with the RefactoryTools calendar, list and Kanban view.', 'refactorytools'),
            ],
            'feature_reservations' => [
                'icon'        => 'ti ti-bookmark',
                'title'       => __('Reservations module', 'refactorytools'),
                'description' => __('Replaces the native Reservations view with an interactive calendar.', 'refactorytools'),
            ],
        ];
    }

    /**
     * URL de retorno para a aba após salvar.
     */
    public static function getReturnUrl(): string
    {
        return Config::getFormURL() . '?forcetab=' . urlencode(self::class . '$1');
    }
}
