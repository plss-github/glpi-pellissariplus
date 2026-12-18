<?php

/** Aba de features do plugin em Configurar > Configuração geral. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Config;
use Glpi\Application\View\TemplateRenderer;
use Session;

class PluginConfig extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Pellissari Plus';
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

        global $CFG_GLPI;

        TemplateRenderer::getInstance()->display('@pellissariplus/plugin_config.html.twig', [
            'root_doc' => $CFG_GLPI['root_doc'] ?? '',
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
                'title'       => __('Planning module', 'pellissariplus'),
                'description' => __('Replaces the native Planning with the Pellissari Plus calendar, list and Kanban view.', 'pellissariplus'),
            ],
            'feature_reservations' => [
                'icon'        => 'ti ti-bookmark',
                'title'       => __('Reservations module', 'pellissariplus'),
                'description' => __('Replaces the native Reservations view with an interactive calendar.', 'pellissariplus'),
            ],
            'kb_approval_enabled' => [
                'icon'        => 'ti ti-book',
                'title'       => __('Knowledge base approval', 'pellissariplus'),
                'description' => __('Lets each knowledge base have approvers (on its "Approval" tab): changes by non-approvers are held for review before becoming the new version.', 'pellissariplus'),
            ],
            'sla_enabled' => [
                'icon'        => 'ti ti-stopwatch',
                'title'       => __('SLA by group', 'pellissariplus'),
                'description' => __('Shows the ticket SLA deadlines visually (on time, attention, breached, paused, met) with a timeline tab. When a ticket is escalated to another group, the SLA defined by the business rules (or the group SLA) restarts from the escalation.', 'pellissariplus'),
            ],
            'sla_sum_enabled' => [
                'icon'        => 'ti ti-sum',
                'title'       => __('SLA sum', 'pellissariplus'),
                'description' => __('Each group keeps the time it used from the SLA and OLA deadlines: when the ticket comes back to it, the count continues where it stopped instead of starting over. A group that leaves is shown as paused, the time in each group counts only business hours and the service path opens expanded. Requires "SLA by group".', 'pellissariplus'),
            ],
        ];
    }

    /** URL de retorno para a aba após salvar. */
    public static function getReturnUrl(): string
    {
        return Config::getFormURL() . '?forcetab=' . urlencode(self::class . '$1');
    }
}
