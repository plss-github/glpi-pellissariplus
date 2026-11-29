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
            'feature_team_view' => [
                'icon'        => 'ti ti-users',
                'title'       => __('Team schedule view', 'refactorytools'),
                'description' => __('Allows viewing teammates\' schedules (requires the right in Profiles).', 'refactorytools'),
            ],
            'feature_kanban' => [
                'icon'        => 'ti ti-layout-kanban',
                'title'       => __('Kanban mode', 'refactorytools'),
                'description' => __('Adds a Kanban board view to organise events by status.', 'refactorytools'),
            ],
            'feature_shares' => [
                'icon'        => 'ti ti-share',
                'title'       => __('Schedule sharing', 'refactorytools'),
                'description' => __('Allows users to share their schedule and request access to others.', 'refactorytools'),
            ],
            'feature_reservations' => [
                'icon'        => 'ti ti-bookmark',
                'title'       => __('Reservations module', 'refactorytools'),
                'description' => __('Replaces the native Reservations view with an interactive calendar.', 'refactorytools'),
            ],
            'feature_reservation_history' => [
                'icon'        => 'ti ti-history',
                'title'       => __('Reservation history', 'refactorytools'),
                'description' => __('Tracks who created, edited or cancelled each reservation.', 'refactorytools'),
            ],
            'feature_reservation_report' => [
                'icon'        => 'ti ti-chart-bar',
                'title'       => __('Reservation report', 'refactorytools'),
                'description' => __('Usage report grouped by user, group and asset type.', 'refactorytools'),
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
