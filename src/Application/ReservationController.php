<?php

/** Controller da tela de Reservas (Ferramentas > Reservas). */

namespace GlpiPlugin\Pellissariplus\Application;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use Session;

final class ReservationController
{
    /** Renderiza a tela de reservas: pega o view-model e delega ao Twig. */
    public static function render(): void
    {
        TemplateRenderer::getInstance()->display(
            '@pellissariplus/reservations.html.twig',
            self::viewModel()
        );
    }

    /**
     * View-model da tela de reservas.
     *
     * @return array<string, mixed>
     */
    public static function viewModel(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $items = ReservationView::getReservableItems();

        return [
            'root_doc'     => $CFG_GLPI['root_doc'],

            'types'        => ReservationView::getReservableTypes(),
            'items'        => $items,
            'items_count'  => count($items),
            'can_reserve'  => ReservationView::canReserve(),
            'can_manage'   => ReservationView::canManageItems(),

            'reads_all'    => Right::has(Right::READ_ALL),
            'can_view_history' => Settings::canViewReservationHistory(),
            'can_view_report'  => Settings::canViewReservationReport(),
            'me'           => (int) Session::getLoginUserID(),
            'today'        => date('Y-m-d'),

            'default_mode' => in_array(
                Settings::get('default_mode'),
                [Settings::MODE_CALENDAR, Settings::MODE_LIST],
                true
            ) ? Settings::get('default_mode') : Settings::MODE_CALENDAR,
            'csrf'         => Session::getNewCSRFToken(),
        ];
    }
}
