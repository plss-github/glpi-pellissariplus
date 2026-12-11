<?php

/** Reservas de itens como compromissos da agenda. */

namespace GlpiPlugin\Pellissariplus;

use Glpi\DBAL\QueryFunction;
use Planning;
use Reservation;
use ReservationItem;
use Session;

final class ReservationProvider
{
    /** Itemtype usado pelo plugin para representar reservas na lista de tipos. É o nome real da classe do core, então o rótulo e o ícone saem traduzidos de graça. */
    public const ITEMTYPE = Reservation::class;

    public static function canView(): bool
    {
        return Session::haveRightsOr(
            Reservation::$rightname,
            [READ, ReservationItem::RESERVEANITEM]
        );
    }

    /**
     * Reservas de um usuário no intervalo, no formato de `populatePlanning()`.
     *
     * @param array<string, mixed> $options who, begin, end, color, event_type_color
     * @return array<string, array<string, mixed>>
     */
    public static function populatePlanning(array $options = []): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if (!self::canView()) {
            return [];
        }

        $who   = (int) ($options['who'] ?? 0);
        $begin = (string) ($options['begin'] ?? '');
        $end   = (string) ($options['end'] ?? '');

        if ($who <= 0 || $begin === '' || $end === '') {
            return [];
        }

        $res_table  = Reservation::getTable();
        $item_table = ReservationItem::getTable();

        $where = [
            $res_table . '.users_id' => $who,

            $res_table . '.begin'    => ['<=', $end],
            $res_table . '.end'      => ['>=', $begin],
        ] + getEntitiesRestrictCriteria($item_table, '', '', true);

        if (($options['state_done'] ?? true) === false) {
            $where[] = [$res_table . '.end' => ['>=', QueryFunction::now()]];
        }

        $rows = iterator_to_array($DB->request([
            'SELECT' => [
                $res_table . '.id',
                $res_table . '.begin',
                $res_table . '.end',
                $res_table . '.comment',
                $item_table . '.itemtype AS reserved_itemtype',
                $item_table . '.items_id AS reserved_items_id',
            ],
            'FROM'       => $res_table,
            'INNER JOIN' => [
                $item_table => [
                    'ON' => [
                        $item_table => 'id',
                        $res_table  => 'reservationitems_id',
                    ],
                ],
            ],
            'WHERE' => $where,
            'ORDER' => $res_table . '.begin',
        ]));

        $names = self::describeReservedItems($rows);

        $events = [];
        $now    = date('Y-m-d H:i:s');

        foreach ($rows as $row) {

            $state = ((string) $row['end'] < $now) ? Planning::DONE : Planning::TODO;

            $name_key = $row['reserved_itemtype'] . '|' . $row['reserved_items_id'];

            $events[self::ITEMTYPE . '$$' . $row['id']] = [
                'state'            => $state,
                'itemtype'         => self::ITEMTYPE,
                'id'               => (int) $row['id'],
                'name'             => $names[$name_key]
                    ?? sprintf(__('Reserved item #%d', 'pellissariplus'), (int) $row['reserved_items_id']),
                'content'          => (string) ($row['comment'] ?? ''),
                'begin'            => (string) $row['begin'],
                'end'              => (string) $row['end'],
                'url'              => Reservation::getFormURLWithID((int) $row['id']),
                'users_id'         => $who,
                'color'            => $options['color'] ?? '',
                'event_type_color' => $options['event_type_color'] ?? '',

                'editable'         => false,
            ];
        }

        return $events;
    }

    /**
     * Título de cada linha: o nome do item reservado, com o tipo na frente ("Computador - NOTE-014").
     *
     * @param array<int, array<string, mixed>> $rows linhas com `reserved_itemtype`/`reserved_items_id`
     * @return array<string, string> chave "itemtype|items_id" => nome já formatado
     */
    private static function describeReservedItems(array $rows): array
    {
        $names = [];
        foreach (ReservationView::getReservableItems() as $item) {
            $names[$item['itemtype'] . '|' . $item['items_id']] = sprintf('%s - %s', $item['type_name'], $item['name']);
        }

        $missing_ids_by_itemtype = [];
        foreach ($rows as $row) {
            $key = $row['reserved_itemtype'] . '|' . $row['reserved_items_id'];
            if (!isset($names[$key])) {
                $missing_ids_by_itemtype[(string) $row['reserved_itemtype']][(int) $row['reserved_items_id']] = true;
            }
        }

        foreach ($missing_ids_by_itemtype as $itemtype => $ids) {
            $item = getItemForItemtype($itemtype);
            if ($item === false) {
                continue;
            }

            foreach ($ids as $items_id => $_) {
                if ($item->getFromDB($items_id)) {
                    $names[$itemtype . '|' . $items_id] = sprintf('%s - %s', $item::getTypeName(1), $item->getName());
                }
            }
        }

        return $names;
    }
}
