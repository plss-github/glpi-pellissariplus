<?php

/** Substituição do item "Reservas" em Ferramentas. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Reservation;
use ReservationItem;

class ReservationMenu extends CommonGLPI
{
    private const NATIVE_KEY = 'reservationitem';

    public static function getTypeName($nb = 0)
    {
        return Reservation::getTypeName($nb);
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-time';
    }

    public static function getPage(): string
    {
        return '/plugins/pellissariplus/front/reservations.php';
    }

    /** Chave usada como `$item` em `Html::header()`. Precisa casar com a chave do item de menu, senão o GLPI não resolve `$CFG_GLPI['javascript'][setor][item]` e a tela carrega sem FullCalendar. */
    public static function getMenuItemKey(): string
    {
        return self::NATIVE_KEY;
    }

    /**
     * @param array<string, mixed> $menu
     * @return array<string, mixed>
     */
    public static function redefineMenus(array $menu): array
    {
        if (!Settings::isTrue('override_native_reservation')) {
            return $menu;
        }

        if (!ReservationView::canView()) {
            return $menu;
        }

        if (!isset($menu['tools']['content'][self::NATIVE_KEY])) {
            return $menu;
        }

        $native = $menu['tools']['content'][self::NATIVE_KEY];

        $options = $native['options'] ?? [];
        if (ReservationReport::canView()) {
            $options['refactory_reservation_report'] = [
                'title' => __('Reservation report', 'pellissariplus'),
                'page'  => '/plugins/pellissariplus/front/reservation_report.php',
                'icon'  => 'ti ti-chart-bar',
                'links' => [
                    'search' => '/plugins/pellissariplus/front/reservation_report.php',
                ],
            ];
        }
        if (Settings::canViewReservationHistory()) {
            $options['refactory_reservation_history'] = [
                'title' => __('Reservation history', 'pellissariplus'),
                'page'  => '/plugins/pellissariplus/front/reservation_history.php',
                'icon'  => 'ti ti-history',
                'links' => [
                    'search' => '/plugins/pellissariplus/front/reservation_history.php',
                ],
            ];
        }

        $menu['tools']['content'][self::NATIVE_KEY] = array_merge($native, [
            'page'    => self::getPage(),
            'options' => $options,
        ]);

        return $menu;
    }
}
