<?php

/** Serviço de domínio da AGENDA (compromissos): leitura do calendário e as ações sobre um compromisso — criar, trocar situação, cancelar, anotar e responder a convite de reunião. */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\AccessPolicy;
use GlpiPlugin\Pellissariplus\EventNotes;
use GlpiPlugin\Pellissariplus\EventProvider;
use GlpiPlugin\Pellissariplus\EventTypes;
use GlpiPlugin\Pellissariplus\MeetingGuest;
use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\TechnicianStats;
use GlpiPlugin\Pellissariplus\VisitLink;
use Planning;
use PlanningExternalEvent;
use Profile_User;
use Reservation;
use Session;

final class EventService
{
    /** Itemtypes cujo estado pode ser trocado (arrastar no Kanban por situação). */
    private const STATE_ITEMTYPES = [
        'TicketTask', 'ChangeTask', 'ProblemTask', 'ProjectTask',
        'Reminder', 'PlanningExternalEvent',
    ];

    /** Itemtypes que o atalho "Cancelar" do popover pode enviar à lixeira. */
    private const CANCELABLE_ITEMTYPES = [
        'Reminder', 'PlanningExternalEvent', 'Reservation',
    ];

    /** Itemtypes que aceitam nota de gestor, com o campo que guarda o DONO em cada um — é dali, não do POST, que o dono usado na checagem de permissão vem. */
    private const NOTE_ITEMTYPES = [
        'TicketTask'            => 'users_id_tech',
        'ChangeTask'            => 'users_id_tech',
        'ProblemTask'           => 'users_id_tech',
        'ProjectTask'           => 'users_id_tech',
        'Reminder'              => 'users_id',
        'PlanningExternalEvent' => 'users_id',
        'Reservation'           => 'users_id',
    ];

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
     * Eventos da agenda para o FullCalendar.
     *
     * @param array<string, mixed> $get
     * @return array{events: array, stats: array, technician?: array}
     */
    public static function calendar(array $get): array
    {
        $begin = self::parseDate($get['start'] ?? null);
        $end   = self::parseDate($get['end'] ?? null);

        if ($begin === null || $end === null || $begin >= $end) {
            return ['events' => [], 'stats' => []];
        }

        $requested = $get['users_ids'] ?? [];
        if (!is_array($requested)) {
            $requested = [$requested];
        }

        $types = null;
        if (($get['types_defined'] ?? '') === '1') {
            $raw_types = $get['types'] ?? [];
            if (!is_array($raw_types)) {
                $raw_types = [$raw_types];
            }
            $types = array_values(array_filter(array_map('strval', $raw_types)));
        }

        $include_done = ($get['include_done'] ?? '1') !== '0';

        $group_id = (int) ($get['group_id'] ?? 0);
        if ($group_id <= 0) {
            $group_id = null;
        }

        $allowed = AccessPolicy::filterRequested($requested, null, $group_id);
        $events  = EventProvider::getEvents($allowed, $begin, $end, $types, $include_done);

        return [
            'events'     => $events,
            'stats'      => EventProvider::getStats($events),
            'technician' => TechnicianStats::getPanelForUser((int) Session::getLoginUserID(), $begin, $end),
        ];
    }

    /**
     * Troca a situação (A fazer / Concluído / Informação) de UM compromisso.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool}
     */
    public static function changeState(array $post): array
    {
        $itemtype = (string) ($post['itemtype'] ?? '');
        $items_id = (int) ($post['items_id'] ?? 0);
        $state    = (int) ($post['state'] ?? -1);

        if (
            !in_array($itemtype, self::STATE_ITEMTYPES, true)
            || $items_id <= 0
            || !in_array($state, [Planning::INFO, Planning::TODO, Planning::DONE], true)
        ) {
            return ['success' => false];
        }

        $item = getItemForItemtype($itemtype);
        if ($item === false || !$item->getFromDB($items_id) || !$item->canUpdateItem()) {
            return ['success' => false];
        }

        $update = ['id' => $items_id, 'state' => $state];

        if (is_subclass_of($item, 'CommonITILTask')) {
            $parent = getItemForItemtype($item::getItilObjectItemType());
            if ($parent !== false) {
                $fk_field = $parent->getForeignKeyField();
                $update[$fk_field] = $item->fields[$fk_field];
            }
        }

        return ['success' => (bool) $item->update($update)];
    }

    /**
     * Cancela (envia à lixeira) UM compromisso.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool}
     */
    public static function cancelItem(array $post): array
    {
        $itemtype        = (string) ($post['itemtype'] ?? '');
        $items_id        = (int) ($post['items_id'] ?? 0);
        $occurrence_date = (string) ($post['occurrence_date'] ?? '');

        if (!in_array($itemtype, self::CANCELABLE_ITEMTYPES, true) || $items_id <= 0) {
            return ['success' => false];
        }

        $item = new $itemtype();
        if (!$item->getFromDB($items_id)) {
            return ['success' => false];
        }

        $bypass_owner = $itemtype === 'Reservation' && Settings::canEditAnyReservation();
        $allowed      = $bypass_owner ? Reservation::canView() : $item->can($items_id, PURGE);
        if (!$allowed) {
            return ['success' => false];
        }

        $is_recurring = $itemtype !== 'Reservation'
            && method_exists($item, 'deleteInstance')
            && ($item->fields['rrule'] ?? '') !== '';

        if ($is_recurring && $occurrence_date !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $occurrence_date)) {
            $ok = (bool) $item->deleteInstance($items_id, $occurrence_date);
        } else {
            $ok = (bool) $item->delete(['id' => $items_id], 1);
        }

        return ['success' => $ok];
    }

    /**
     * Grava (ou apaga, se vazia) a nota de gestor de UM compromisso.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool, note: ?string}
     */
    public static function saveNote(array $post): array
    {
        $itemtype = (string) ($post['itemtype'] ?? '');
        $items_id = (int) ($post['items_id'] ?? 0);
        $note_id  = (int) ($post['note_id'] ?? 0);

        $note = mb_substr((string) ($post['note'] ?? ''), 0, 2000);

        if (!array_key_exists($itemtype, self::NOTE_ITEMTYPES) || $items_id <= 0) {
            return ['success' => false, 'note' => null];
        }

        $item = getItemForItemtype($itemtype);
        if ($item === false || !$item->getFromDB($items_id)) {
            return ['success' => false, 'note' => null];
        }

        $owner_field    = self::NOTE_ITEMTYPES[$itemtype];
        $users_id_owner = (int) ($item->fields[$owner_field] ?? 0);

        if ($users_id_owner <= 0 || !AccessPolicy::canManageNoteFor($users_id_owner)) {
            return ['success' => false, 'note' => null];
        }

        $ok = EventNotes::save(
            $itemtype,
            $items_id,
            $users_id_owner,
            (int) Session::getLoginUserID(),
            $note,
            $note_id
        );

        return ['success' => (bool) $ok, 'note' => $ok ? trim($note) : null];
    }

    /**
     * Resposta de UM convidado a uma Reunião.
     *
     * @param array<string, mixed> $post
     * @return array{success: bool}
     */
    public static function respondMeeting(array $post): array
    {
        $items_id = (int) ($post['items_id'] ?? 0);
        $status   = (string) ($post['status'] ?? '');

        $ok = $items_id > 0 && MeetingGuest::respond($items_id, $status);

        return ['success' => (bool) $ok];
    }

    /**
     * Cria um novo compromisso na agenda ("+ Novo compromisso").
     *
     * @param array<string, mixed> $post
     * @return array{ok: bool, message: string, msgtype: int}
     */
    public static function createEvent(array $post): array
    {
        $creatable  = EventTypes::getCreatable();
        $kind_index = array_search((string) ($post['kind'] ?? ''), $creatable, true);
        if ($kind_index === false) {
            return self::fail(__('Unknown event type.', 'pellissariplus'));
        }
        $kind = $creatable[$kind_index];

        $name  = trim((string) ($post['name'] ?? ''));
        $text  = trim((string) ($post['text'] ?? ''));
        $begin = (string) ($post['begin'] ?? '');
        $end   = (string) ($post['end'] ?? '');

        $date_re = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
        if (
            $begin === '' || $end === '' || $begin >= $end
            || !preg_match($date_re, $begin) || !preg_match($date_re, $end)
        ) {
            return self::fail(__('Error in entering dates. The starting date is later than the ending date', 'pellissariplus'));
        }

        if ($text === '') {
            return self::fail(__('Description is required.', 'pellissariplus'));
        }

        $itemtype = EventTypes::realItemtype($kind);
        $item     = new $itemtype();

        if (!$item::canCreate()) {
            return self::fail(__('You are not allowed to create this type of event.', 'pellissariplus'));
        }

        $input = [
            'name' => $name,
            'text' => $text,
            'plan' => ['begin' => $begin, 'end' => $end],
        ];

        if ($itemtype === PlanningExternalEvent::class) {
            $category_id = Settings::getCategoryId($kind);
            if ($category_id > 0) {
                $input['planningeventcategories_id'] = $category_id;
            }

            if (isset($post['rrule']) && is_array($post['rrule']) && !empty($post['rrule']['freq'])) {
                $allowed_rrule_keys = ['freq', 'interval', 'until', 'byday', 'bymonth', 'bymonthday', 'count'];
                $input['rrule'] = array_intersect_key($post['rrule'], array_flip($allowed_rrule_keys));
                if (empty($input['rrule'])) {
                    unset($input['rrule']);
                }
            }
        }

        $guests_mandatory = [];
        $guests_optional  = [];
        if (in_array($kind, EventTypes::SHAREABLE, true)) {
            $guests_mandatory = array_map('intval', (array) ($post['guests_mandatory'] ?? []));
            $guests_optional  = array_map('intval', (array) ($post['guests_optional'] ?? []));
            $all_guests       = array_values(array_unique(array_filter(
                array_merge($guests_mandatory, $guests_optional),
                static fn($id) => $id > 0
            )));

            if ($all_guests !== []) {
                $active_entity = Session::getActiveEntity();
                $valid_guests  = array_values(array_filter(
                    $all_guests,
                    static fn($uid) => in_array($active_entity, Profile_User::getUserEntities($uid, true), true)
                ));
                if ($valid_guests !== []) {
                    $input['users_id_guests'] = $valid_guests;
                }
                $valid_set        = array_flip($valid_guests);
                $guests_mandatory = array_values(array_filter($guests_mandatory, static fn($id) => isset($valid_set[$id])));
                $guests_optional  = array_values(array_filter($guests_optional, static fn($id) => isset($valid_set[$id])));
            }
        }

        $new_id = $item->add($input);

        if ($new_id && in_array($kind, EventTypes::SHAREABLE, true)) {
            MeetingGuest::setGuests((int) $new_id, $guests_mandatory, $guests_optional);
        }

        if ($new_id && in_array($kind, EventTypes::LINKABLE_WITH_RESERVATION, true)) {
            self::linkReservation((int) $new_id, $post, $begin, $end, $text);
        }

        if (!$new_id) {
            return self::fail(__('Could not create the event.', 'pellissariplus'));
        }

        return [
            'ok'      => true,
            'message' => sprintf(
                __('"%s" was added to the schedule.', 'pellissariplus'),
                $name !== '' ? $name : __('Without title', 'pellissariplus')
            ),
            'msgtype' => INFO,
        ];
    }

    /**
     * Liga o compromisso recém-criado a uma reserva.
     *
     * @param array<string, mixed> $post
     */
    private static function linkReservation(int $new_id, array $post, string $begin, string $end, string $text): void
    {
        $new_reservation_item_id = (int) ($post['new_reservation_item_id'] ?? 0);

        if ($new_reservation_item_id > 0) {
            $available_ids = array_column(ReservationView::getAvailableItems($begin, $end), 'id');
            if (in_array($new_reservation_item_id, $available_ids, true)) {
                $reservation = new Reservation();
                $reservations_id = $reservation->add([
                    'begin'               => $begin,
                    'end'                 => $end,
                    'reservationitems_id' => $new_reservation_item_id,
                    'comment'             => $text,
                    'users_id'            => (int) Session::getLoginUserID(),
                ]);
                if ($reservations_id) {
                    VisitLink::link($new_id, (int) $reservations_id);
                }
            }
            return;
        }

        $reservations_id = (int) ($post['reservations_id'] ?? 0);
        if ($reservations_id > 0) {
            VisitLink::link($new_id, $reservations_id);
        }
    }

    /**
     * Resposta de falha padronizada para os métodos de formulário.
     *
     * @return array{ok: bool, message: string, msgtype: int}
     */
    private static function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'msgtype' => ERROR];
    }
}
