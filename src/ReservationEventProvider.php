<?php

/** Reservas no formato do FullCalendar, para a tela de Reservas. */

namespace GlpiPlugin\Pellissariplus;

use Glpi\RichText\RichText;
use Reservation;
use Session;

final class ReservationEventProvider
{
    /**
     * Faixas (uma por aparelho) dos tipos pedidos.
     *
     * @param array<int, string> $itemtypes
     * @return array<int, array<string, mixed>>
     */
    public static function getResources(array $itemtypes): array
    {
        $out = [];

        foreach (ReservationView::getItemsForTypes($itemtypes) as $item) {
            $out[] = [
                'id'    => ReservationView::RESOURCE_PREFIX . $item['id'],
                'title' => $item['name'],
                'color' => $item['color'],
            ];
        }

        return $out;
    }

    /**
     * Reservas dos itens dos tipos pedidos, no intervalo.
     *
     * @param array<int, string> $itemtypes itemtypes marcados na barra lateral
     * @return array<int, array<string, mixed>>
     */
    public static function getEvents(array $itemtypes, string $begin, string $end, bool $only_mine = false): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!ReservationProvider::canView()) {
            return [];
        }

        $begin_ts = strtotime($begin);
        $end_ts   = strtotime($end);
        if ($begin_ts !== false && $end_ts !== false) {
            $max_ts = $begin_ts + (31 * 86400);
            if ($end_ts > $max_ts) {
                $end = date('Y-m-d H:i:s', $max_ts);
            }
        }

        $items = ReservationView::getItemsForTypes($itemtypes);
        if ($items === []) {
            return [];
        }

        $items_by_resid = [];
        foreach ($items as $item) {
            $items_by_resid[(int) $item['id']] = $item;
        }
        $items_ids = array_keys($items_by_resid);

        $res_table = Reservation::getTable();
        $me        = (int) Session::getLoginUserID();

        $where = [
            'reservationitems_id' => $items_ids,
            'begin'               => ['<=', $end],
            'end'                 => ['>=', $begin],
        ];

        if ($only_mine) {
            $where['users_id'] = $me;
        }

        $rows = $DB->request([
            'SELECT' => ['id', 'begin', 'end', 'comment', 'users_id', 'reservationitems_id'],
            'FROM'   => $res_table,
            'WHERE'  => $where,
            'ORDER'  => 'begin',
        ]);

        $now    = date('Y-m-d H:i:s');
        $events = [];

        $type_colors = Settings::getReservationTypeColors();
        $item_colors = Settings::getReservationItemColors();
        $edit_all    = Settings::canEditAnyReservation();

        foreach ($rows as $row) {
            $res_item_id = (int) $row['reservationitems_id'];
            $users_id    = (int) $row['users_id'];
            $begin_at    = (string) $row['begin'];
            $end_at      = (string) $row['end'];

            $state = self::getState($begin_at, $end_at, $now);

            $mine = $users_id === $me || $edit_all;

            $item_info  = $items_by_resid[$res_item_id] ?? null;
            $itemtype   = $item_info['itemtype'] ?? null;

            $color      = $item_colors[$res_item_id]
                ?? ($itemtype !== null ? ($type_colors[$itemtype] ?? null) : null)
                ?? EventProvider::getActorColor(crc32($itemtype ?? Reservation::class));
            $item_name  = $item_info['name'] ?? sprintf(__('Reserved item #%d', 'pellissariplus'), $res_item_id);
            $item_label = $item_info !== null
                ? sprintf('%s - %s', $item_info['type_name'], $item_info['name'])
                : $item_name;

            $events[] = [
                'id'              => 'reservation_' . $row['id'],
                'title'           => EventProvider::getUserName($users_id),
                'start'           => str_replace(' ', 'T', $begin_at),
                'end'             => str_replace(' ', 'T', $end_at),
                'resourceId'      => ReservationView::RESOURCE_PREFIX . $res_item_id,
                'backgroundColor' => $color,
                'borderColor'     => $color,

                'editable'        => false,
                'extendedProps'   => [
                    'itemtype'   => Reservation::class,
                    'items_id'   => (int) $row['id'],
                    'users_id'   => $res_item_id,
                    'typeLabel'  => (string) ($row['comment'] ?? ''),
                    'typeColor'  => $color,
                    'actorColor' => $color,
                    'actorName'  => $item_label,

                    'actorInitials' => ReservationView::getItemInitials($item_name),
                    'content'    => RichText::getSafeHtml((string) ($row['comment'] ?? '')),
                    'url'        => Reservation::getFormURLWithID((int) $row['id']),
                    'state'      => $state,
                    'stateLabel' => ReservationView::getStateLabel($state),
                    'priority'   => null,
                    'level'      => Settings::LEVEL_DETAILS,
                    'mine'       => $mine,
                ],
            ];
        }

        return $events;
    }

    /**
     * Indicador único: quantas reservas o período exibido contém.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<string, mixed>
     */
    public static function getStats(array $events): array
    {
        return ['events_count' => count($events)];
    }

    /** Uma reserva não tem estado no banco — ele vem do relógio. */
    private static function getState(string $begin, string $end, string $now): int
    {
        if ($end < $now) {
            return ReservationView::STATE_FINISHED;
        }
        if ($begin <= $now) {
            return ReservationView::STATE_ONGOING;
        }

        return ReservationView::STATE_UPCOMING;
    }
}
