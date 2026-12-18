<?php

/** Serviço de domínio das RESERVAS: disponibilidade de itens, eventos da tela de reservas e a criação de uma reserva (com as checagens que o formulário nativo não faz: justificativa obrigatória e reconferência de disponibilidade). */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\EventTypes;
use GlpiPlugin\Pellissariplus\ReservationBehalf;
use GlpiPlugin\Pellissariplus\ReservationEventProvider;
use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\VisitLink;
use PlanningExternalEvent;
use Profile_User;
use Reservation;
use Session;
use User;

final class ReservationService
{
    /** Normaliza uma data de requisição para o formato do core, ou null se inválida. */
    private static function parseDate(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $date = date_create($value);

        return $date === false ? null : $date->format('Y-m-d H:i:s');
    }

    /**
     * Tipos e itens reserváveis LIVRES num intervalo, para o formulário de nova reserva.
     *
     * @param array<string, mixed> $get
     * @return array{types: array, items: array}
     */
    public static function availability(array $get): array
    {
        $begin = self::parseDate($get['begin'] ?? null);
        $end   = self::parseDate($get['end'] ?? null);

        if ($begin === null || $end === null || $begin >= $end) {
            return ['types' => [], 'items' => []];
        }

        return [
            'types' => ReservationView::getAvailableTypes($begin, $end),
            'items' => ReservationView::getAvailableItems($begin, $end),
        ];
    }

    /**
     * Reservas dos itens pedidos, para a tela de Reservas.
     *
     * @param array<string, mixed> $get
     * @return array{events: array, stats: array, resources?: array}
     */
    public static function calendar(array $get): array
    {
        $begin = self::parseDate($get['start'] ?? null);
        $end   = self::parseDate($get['end'] ?? null);

        if ($begin === null || $end === null || $begin >= $end) {
            return ['events' => [], 'stats' => []];
        }

        $requested = $get['itemtypes'] ?? [];
        if (!is_array($requested)) {
            $requested = [$requested];
        }
        $requested = array_values(array_unique(array_filter(array_map('strval', $requested))));

        $only_mine = ($get['only_mine'] ?? '0') === '1';

        $events = ReservationEventProvider::getEvents($requested, $begin, $end, $only_mine);

        return [
            'events'    => $events,
            'stats'     => ReservationEventProvider::getStats($events),
            'resources' => ReservationEventProvider::getResources($requested),
        ];
    }

    /**
     * Cria uma reserva.
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string, msgtype: int}
     */
    public static function create(array $post): array
    {
        if (!ReservationView::canReserve()) {
            ReservationBehalf::clearPending();
            return self::fail(__('You are not allowed to create reservations.', 'pellissariplus'));
        }

        $behalf_users_id = (int) ($post['behalf_users_id'] ?? 0);
        if ($behalf_users_id > 0 && $behalf_users_id !== (int) Session::getLoginUserID()) {
            if (!Right::has(Right::READ_ALL)) {
                ReservationBehalf::clearPending();
                return self::fail(__('You are not allowed to create reservations on behalf of other users.', 'pellissariplus'));
            }
            $behalf_user = new User();
            if (!$behalf_user->getFromDB($behalf_users_id)) {
                $behalf_users_id = 0;
            } elseif (!in_array(Session::getActiveEntity(), Profile_User::getUserEntities($behalf_users_id, true), true)) {
                ReservationBehalf::clearPending();
                return self::fail(__('The selected user does not belong to the current entity.', 'pellissariplus'));
            }
        }
        if ($behalf_users_id > 0) {
            ReservationBehalf::setPending($behalf_users_id);
        }

        $comment = trim((string) ($post['comment'] ?? ''));
        if ($comment === '') {
            ReservationBehalf::clearPending();
            return self::fail(__('The reservation justification is required.', 'pellissariplus'));
        }

        $items = $post['items'] ?? [];
        if (!is_array($items)) {
            $items = [$items];
        }
        $items = array_values(array_unique(array_filter(array_map('intval', $items))));

        $begin = (string) ($post['resa']['begin'] ?? '');
        $end   = (string) ($post['resa']['end'] ?? '');

        $date_re = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
        if (
            $items === [] || $begin === '' || $end === '' || $begin >= $end
            || !preg_match($date_re, $begin) || !preg_match($date_re, $end)
        ) {
            ReservationBehalf::clearPending();
            return self::fail(__('Fill in the item and the period before reserving.', 'pellissariplus'));
        }

        $available_ids = array_column(ReservationView::getAvailableItems($begin, $end), 'id');
        $items = array_values(array_intersect($items, $available_ids));

        if ($items === []) {
            ReservationBehalf::clearPending();
            return self::fail(__('The selected item is no longer available for this period.', 'pellissariplus'));
        }

        $input = [
            'users_id' => Session::getLoginUserID(),
            'items'    => $items,
            'comment'  => $comment,
            'resa'     => ['begin' => $begin, 'end' => $end],
        ];

        if (isset($post['periodicity']) && is_array($post['periodicity']) && !empty($post['periodicity']['type'])) {
            $allowed_periodicity = ['type' => 1, 'end' => 1, 'subtype' => 1, 'days' => 1];
            $input['periodicity'] = array_intersect_key($post['periodicity'], $allowed_periodicity);
        }

        Reservation::handleAddForm($input);

        ReservationBehalf::clearPending();

        $linked_kind = (string) ($post['linked_kind'] ?? '');
        if (
            $linked_kind !== ''
            && in_array($linked_kind, EventTypes::LINKABLE_WITH_RESERVATION, true)
            && count($items) === 1
            && empty($input['periodicity'])
        ) {
            self::linkVisit($linked_kind, $behalf_users_id, $items[0], $begin, $end, $comment);
        }

        return ['ok' => true, 'message' => '', 'msgtype' => INFO];
    }

    /** Encontra a reserva recém-gravada pelos mesmos campos (dono/item/horário) e cria o compromisso de Visita/Viagem ligado a ela. `handleAddForm()` não devolve o id criado, por isso a reserva é relida. */
    private static function linkVisit(
        string $linked_kind,
        int $behalf_users_id,
        int $item_id,
        string $begin,
        string $end,
        string $comment
    ): void {
        global $DB;

        $owner = $behalf_users_id > 0 ? $behalf_users_id : (int) Session::getLoginUserID();

        $created = $DB->request([
            'FROM'  => Reservation::getTable(),
            'WHERE' => [
                'users_id'            => $owner,
                'reservationitems_id' => $item_id,
                'begin'               => $begin,
                'end'                 => $end,
            ],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();

        if (!$created) {
            return;
        }

        $event_input = [
            'name'     => $comment,
            'text'     => $comment,
            'plan'     => ['begin' => $begin, 'end' => $end],
            'users_id' => $owner,
        ];

        $category_id = Settings::getCategoryId($linked_kind);
        if ($category_id > 0) {
            $event_input['planningeventcategories_id'] = $category_id;
        }

        $event        = new PlanningExternalEvent();
        $new_event_id = $event->add($event_input);

        if ($new_event_id) {
            VisitLink::link((int) $new_event_id, (int) $created['id'], $behalf_users_id);
        }
    }

    /**
     * Resposta de falha padronizada para `create()`.
     *
     * @return array{ok: bool, message: string, msgtype: int}
     */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'msgtype' => ERROR];
    }
}
