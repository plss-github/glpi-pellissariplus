<?php

/** Busca os compromissos e os traduz para o formato do FullCalendar. */

namespace GlpiPlugin\Pellissariplus;

use Glpi\RichText\RichText;
use Planning;
use PlanningExternalEvent;
use Session;
use User;

final class EventProvider
{
    /**
     * Tons de pessoa.
     *
     * @var array<int, string>
     */
    private const ACTOR_COLORS = [
        '#2f6df6', '#12a594', '#e8833a', '#8b5cf6',
        '#0ea5e9', '#d6336c', '#65a30d', '#f59e0b',
        '#0891b2', '#7c3aed', '#c2410c', '#059669',
    ];

    /**
     * Compromissos das agendas pedidas, no intervalo pedido.
     *
     * @param array<int, string>      $users_levels users_id => nível, já filtrado
     * @param array<int, string>|null $only_types   chaves virtuais a incluir
     * @return array<int, array<string, mixed>> eventos no formato FullCalendar
     */
    public static function getEvents(
        array $users_levels,
        string $begin,
        string $end,
        ?array $only_types = null,
        bool $include_done = true,
        ?int $viewer_id = null
    ): array {
        if ($only_types === []) {
            return [];
        }

        $end = self::clampRange($begin, $end);

        $events = [];

        foreach ($users_levels as $users_id => $level) {
            $actor_color = self::getActorColor((int) $users_id);

            foreach (self::getProviderTypes() as $itemtype) {
                if ($itemtype === PlanningExternalEvent::class) {
                    if ($only_types !== null && array_intersect($only_types, self::externalEventKeys()) === []) {
                        continue;
                    }
                } elseif ($only_types !== null && !in_array($itemtype, $only_types, true)) {
                    continue;
                }

                $raw = self::fetchRows($itemtype, [
                    'who'              => (int) $users_id,
                    'whogroup'         => 0,
                    'begin'            => $begin,
                    'end'              => $end,
                    'color'            => $actor_color,
                    'event_type_color' => '',
                    'state_done'       => $include_done,
                    'display'          => true,
                    'genical'          => false,
                ]);

                if (!is_array($raw)) {
                    continue;
                }

                foreach ($raw as $row) {
                    $virtual_key = self::getVirtualKey($itemtype, $row);

                    if ($only_types !== null && !in_array($virtual_key, $only_types, true)) {
                        continue;
                    }

                    $event = self::normalize($row, $virtual_key, (int) $users_id, $level, $actor_color, $viewer_id);
                    if ($event !== null) {
                        $events[] = $event;
                    }
                }
            }
        }

        self::attachNotes($events, $viewer_id);
        self::attachTicketDurations($events);
        self::attachVisitReservations($events);
        self::attachMeetingGuests($events, $viewer_id);

        return $events;
    }

    /** Anexa, em lote, a reserva ligada a cada Visita/Viagem (ver `VisitLink`, `EventTypes::LINKABLE_WITH_RESERVATION`) — o que o popover mostra como "Reserva vinculada". */
    private static function attachVisitReservations(array &$events): void
    {
        $items_ids = [];
        foreach ($events as $event) {
            if (in_array($event['extendedProps']['virtualType'] ?? '', EventTypes::LINKABLE_WITH_RESERVATION, true)) {
                $items_ids[] = (int) $event['extendedProps']['items_id'];
            }
        }

        if ($items_ids === []) {
            return;
        }

        $links = VisitLink::getForItems(array_values(array_unique($items_ids)));
        if ($links === []) {
            return;
        }

        foreach ($events as $key => $event) {
            $items_id = (int) $event['extendedProps']['items_id'];
            if (isset($links[$items_id])) {
                $events[$key]['extendedProps']['visitReservation'] = $links[$items_id]['label'];
            }
        }
    }

    /** Anexa, em lote, a lista de convidados de cada Reunião/Viagem/Visita (ver `MeetingGuest`, `EventTypes::SHAREABLE`) — quem o popover mostra com o selo de obrigatório/opcional e a resposta (aceito/recusado/pendente). `canRespond` marca se QUEM ESTÁ OLHANDO é um dos convidados ainda sem resposta — só nesse caso o popover oferece os botões de responder. */
    private static function attachMeetingGuests(array &$events, ?int $viewer_id): void
    {
        $items_ids = [];
        foreach ($events as $event) {
            if (in_array($event['extendedProps']['virtualType'] ?? '', EventTypes::SHAREABLE, true)) {
                $items_ids[] = (int) $event['extendedProps']['items_id'];
            }
        }

        if ($items_ids === []) {
            return;
        }

        $guests_by_item = MeetingGuest::getForItems(array_values(array_unique($items_ids)));
        if ($guests_by_item === []) {
            return;
        }

        $viewer_id ??= (int) Session::getLoginUserID();

        foreach ($events as $key => $event) {
            $items_id = (int) $event['extendedProps']['items_id'];
            $guests   = $guests_by_item[$items_id] ?? [];
            if ($guests === []) {
                continue;
            }

            $can_respond = false;
            $begin       = (string) $event['start'];
            $end         = (string) $event['end'];
            foreach ($guests as &$guest) {
                if ($guest['users_id'] === $viewer_id && $guest['status'] === MeetingGuest::STATUS_PENDING) {
                    $can_respond = true;
                }

                $guest['conflict'] = $guest['status'] === MeetingGuest::STATUS_PENDING
                    && self::hasConflict($guest['users_id'], $begin, $end, $items_id);
            }
            unset($guest);

            $events[$key]['extendedProps']['guests']     = $guests;
            $events[$key]['extendedProps']['canRespond']  = $can_respond;
        }
    }

    /** Se `$users_id` tem outro compromisso (Evento/Lembrete/tarefa de Chamado/Projeto) sobrepondo `$begin`/`$end` — o aviso automático de indisponibilidade do convidado que ainda não respondeu. Consulta direta nas tabelas, não o pipeline completo de `getEvents()`: aqui só interessa "tem ou não tem", não o conteúdo de cada compromisso, e evita chamar `attachMeetingGuests()` de novo por baixo (mesmo método que está chamando este aqui). */
    private static function hasConflict(int $users_id, string $begin, string $end, int $exclude_event_id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $overlap = ['begin' => ['<', $end], 'end' => ['>', $begin]];

        $checks = [
            ['table' => 'glpi_tickettasks',   'user_field' => 'users_id_tech'],
            ['table' => 'glpi_changetasks',   'user_field' => 'users_id_tech'],
            ['table' => 'glpi_problemtasks',  'user_field' => 'users_id_tech'],
            ['table' => 'glpi_projecttasks',  'user_field' => 'users_id'],
            ['table' => 'glpi_reminders',     'user_field' => 'users_id'],
        ];

        foreach ($checks as $check) {
            if (!$DB->fieldExists($check['table'], 'begin')) {
                continue;
            }
            $count = (int) $DB->request([
                'COUNT' => 'c',
                'FROM'  => $check['table'],
                'WHERE' => [$check['user_field'] => $users_id] + $overlap,
            ])->current()['c'];
            if ($count > 0) {
                return true;
            }
        }

        $count = (int) $DB->request([
            'COUNT' => 'c',
            'FROM'  => 'glpi_planningexternalevents',
            'WHERE' => ['users_id' => $users_id, 'id' => ['<>', $exclude_event_id]] + $overlap,
        ])->current()['c'];

        return $count > 0;
    }

    /**
     * Duração total já registrada no CHAMADO por trás de um compromisso de tipo Chamado.
     *
     * @param array<int, array<string, mixed>> $events
     */
    private static function attachTicketDurations(array &$events): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $task_ids = [];
        foreach ($events as $event) {
            if ($event['extendedProps']['itemtype'] === EventTypes::TICKET_TASK) {
                $task_ids[(int) $event['extendedProps']['items_id']] = true;
            }
        }

        if ($task_ids === []) {
            return;
        }

        $tickets_by_task = [];
        foreach (
            $DB->request([
            'SELECT' => ['id', 'tickets_id'],
            'FROM'   => 'glpi_tickettasks',
            'WHERE'  => ['id' => array_keys($task_ids)],
            ]) as $row
        ) {
            $tickets_by_task[(int) $row['id']] = (int) $row['tickets_id'];
        }

        if ($tickets_by_task === []) {
            return;
        }

        $duration_by_ticket = [];
        foreach (
            $DB->request([
            'SELECT' => ['id', 'actiontime'],
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['id' => array_values(array_unique($tickets_by_task))],
            ]) as $row
        ) {
            $duration_by_ticket[(int) $row['id']] = (int) $row['actiontime'];
        }

        foreach ($events as $key => $event) {
            if ($event['extendedProps']['itemtype'] !== EventTypes::TICKET_TASK) {
                continue;
            }

            $tickets_id = $tickets_by_task[(int) $event['extendedProps']['items_id']] ?? null;
            if ($tickets_id === null || !isset($duration_by_ticket[$tickets_id])) {
                continue;
            }

            $events[$key]['extendedProps']['ticketDuration'] = self::formatHoursMinutes($duration_by_ticket[$tickets_id]);
        }
    }

    /** "3h05min" — mesmo formato usado por `TechnicianStats::formatDuration()`. */
    private static function formatHoursMinutes(int $seconds): string
    {
        return sprintf(
            __('%1$dh%2$02dmin', 'pellissariplus'),
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60)
        );
    }

    /**
     * Anexa a nota de gestor de cada compromisso, numa consulta só (ver `EventNotes::getForPairs()`) em vez de uma consulta por evento.
     *
     * @param array<int, array<string, mixed>> $events
     */
    private static function attachNotes(array &$events, ?int $viewer_id): void
    {
        if ($events === []) {
            return;
        }

        $viewer_id ??= (int) Session::getLoginUserID();

        $pairs = [];
        foreach ($events as $event) {
            $props = $event['extendedProps'];
            if ($props['itemtype'] === '' || $props['items_id'] <= 0) {
                continue;
            }
            $pairs[$props['itemtype'] . '|' . $props['items_id']] = [$props['itemtype'], (int) $props['items_id']];
        }
        $pairs = array_values($pairs);

        if ($pairs === []) {
            return;
        }

        $notes = EventNotes::getForPairs($pairs);
        if ($notes === []) {
            return;
        }

        foreach ($events as $key => $event) {
            $props = $event['extendedProps'];
            if ($props['itemtype'] === '' || $props['items_id'] <= 0) {
                continue;
            }

            $note_key = $props['itemtype'] . '|' . $props['items_id'];
            $item_notes = $notes[$note_key] ?? null;
            if ($item_notes === null) {
                continue;
            }

            $owner_id   = (int) $props['users_id'];
            $can_manage = AccessPolicy::canManageNoteFor($owner_id, $viewer_id);
            $can_see    = $can_manage || $owner_id === $viewer_id;

            if (!$can_see) {
                continue;
            }

            $events[$key]['extendedProps']['notes'] = array_map(
                static fn (array $n): array => [
                    'id'     => $n['id'],
                    'note'   => $n['note'],
                    'author' => $n['author_name'],
                ],
                $item_notes
            );
        }
    }

    /** Nunca deixa a consulta varrer mais que 31 dias, mesmo que o cliente peça mais. Uma margem de 3 dias sobre 4 semanas cobre a visão de mês (que pode mostrar até 6 semanas na grade) sem abrir espaço para um intervalo de ano. */
    private static function clampRange(string $begin, string $end): string
    {
        $begin_ts = strtotime($begin);
        $end_ts   = strtotime($end);

        if ($begin_ts === false || $end_ts === false) {
            return $end;
        }

        $max_ts = $begin_ts + (31 * 86400);

        return $end_ts > $max_ts ? date('Y-m-d H:i:s', $max_ts) : $end;
    }

    /** Qual chave virtual (ver `EventTypes`) uma linha do banco representa. Só `PlanningExternalEvent` tem mais de uma possibilidade — as outras linhas usam o próprio itemtype como chave. */
    private static function getVirtualKey(string $itemtype, array $row): string
    {
        if ($itemtype !== PlanningExternalEvent::class) {
            return $itemtype;
        }

        $category_id = (int) ($row['planningeventcategories_id'] ?? 0);
        if ($category_id <= 0) {
            return EventTypes::EVENT_EXTERNAL;
        }

        foreach ([EventTypes::EVENT_INTERNAL, EventTypes::EVENT_TRAVEL, EventTypes::EVENT_MEETING, EventTypes::EVENT_VISIT] as $variant) {
            if (Settings::getCategoryId($variant) === $category_id) {
                return $variant;
            }
        }

        $custom = CustomEventTypes::findByCategoryId($category_id);
        if ($custom !== null) {
            return $custom['key'];
        }

        return EventTypes::EVENT_EXTERNAL;
    }

    /** @return array<int, string> */
    private static function externalEventKeys(): array
    {
        return [
            EventTypes::EVENT_EXTERNAL,
            EventTypes::EVENT_INTERNAL,
            EventTypes::EVENT_TRAVEL,
            EventTypes::EVENT_MEETING,
            EventTypes::EVENT_VISIT,
        ];
    }

    /**
     * Converte uma linha do core para um evento do FullCalendar v4 (a versão embarcada no GLPI 11).
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    /** Hora de início do expediente (inclusive). */
    private const BUSINESS_HOUR_START = 8;
    /** Hora de corte do expediente (exclusive — 19 = até 18:59). */
    private const BUSINESS_HOUR_END   = 19;

    /** Dia útil (segunda a sexta) e horário entre 8h e 19h, pelo INÍCIO do compromisso — sábado, domingo e qualquer coisa começando antes das 8h ou às/depois das 19h contam como fora. */
    public static function isBusinessHours(string $begin): bool
    {
        $ts = strtotime($begin);
        if ($ts === false) {
            return false;
        }

        $weekday = (int) date('N', $ts);
        $hour    = (int) date('H', $ts);

        return $weekday <= 5 && $hour >= self::BUSINESS_HOUR_START && $hour < self::BUSINESS_HOUR_END;
    }

    private static function normalize(
        array $row,
        string $virtual_key,
        int $users_id,
        string $level,
        string $actor_color,
        ?int $viewer_id
    ): ?array {
        $begin = (string) ($row['begin'] ?? '');
        $end   = (string) ($row['end'] ?? '');
        if ($begin === '' || $end === '') {
            return null;
        }

        $effective_viewer = $viewer_id ?? (int) Session::getLoginUserID();
        if ($users_id !== $effective_viewer && !self::isBusinessHours($begin)) {
            return null;
        }

        $end_ts   = strtotime($end);
        $begin_ts = strtotime($begin);
        if ($end_ts !== false && $begin_ts !== false && $end_ts <= $begin_ts) {
            $end = date('Y-m-d H:i:s', $begin_ts + 15 * 60);
        }

        $real_itemtype = EventTypes::realItemtype($virtual_key);
        $items_id      = (int) ($row['id'] ?? 0);
        $is_details    = $level === Settings::LEVEL_DETAILS;

        $title   = (string) ($row['name'] ?? '');

        $content = RichText::getSafeHtml((string) ($row['content'] ?? $row['text'] ?? ''));

        $type_color  = self::getTypeColor($virtual_key);
        $type_label  = EventTypes::getLabel($virtual_key);
        $type_icon   = EventTypes::getIcon($virtual_key);
        $state       = isset($row['state']) ? (int) $row['state'] : null;
        $state_label = $state !== null ? self::getStateLabel($state) : '';
        $priority    = $row['priority'] ?? null;
        $url         = $row['url'] ?? null;
        $itemtype    = $real_itemtype;

        if (!$is_details) {
            $title       = __('Busy', 'pellissariplus');
            $content     = '';
            $itemtype    = '';
            $items_id    = 0;
            $type_color  = EventTypes::getDefaultColor('');
            $type_label  = '';
            $type_icon   = '';
            $state       = null;
            $state_label = '';
            $priority    = null;
            $url         = null;
        }

        $event = [
            'id'              => sprintf('%s_%d_%d_%s', $itemtype !== '' ? $itemtype : 'busy', $items_id, $users_id, $begin),
            'title'           => $title,
            'start'           => str_replace(' ', 'T', $begin),
            'end'             => str_replace(' ', 'T', $end),
            'resourceId'      => 'user_' . $users_id,
            'backgroundColor' => $is_details ? $type_color : '#94a3b8',
            'borderColor'     => $actor_color,

            'editable'        => $is_details
                                 && (bool) ($row['editable'] ?? false)
                                 && empty($row['rrule']),
            'extendedProps'   => [
                'itemtype'    => $itemtype,
                'virtualType' => $is_details ? $virtual_key : '',
                'items_id'    => $items_id,
                'users_id'    => $users_id,
                'typeLabel'   => $type_label,
                'typeColor'   => $type_color,
                'typeIcon'    => $type_icon,
                'actorColor'  => $actor_color,
                'actorName'   => self::getUserName($users_id),
                'content'     => $content,
                'url'         => $url,
                'state'       => $state,
                'stateLabel'  => $state_label,
                'priority'    => $priority,
                'level'       => $level,

                'notes'          => [],
                'ticketDuration' => '',
                'visitReservation' => '',
                'guests'         => [],
                'canRespond'     => false,
                'canManageNote' => $is_details && $itemtype !== ''
                                   ? AccessPolicy::canManageNoteFor($users_id, $viewer_id)
                                   : false,
                'recurring'     => !empty($row['rrule']) && is_array($row['rrule']),

                'canManage'     => $is_details && (bool) ($row['editable'] ?? false),
            ],
        ];

        if ($is_details && !empty($row['rrule']) && is_array($row['rrule'])) {
            $rrule = $row['rrule'];

            if (!empty($rrule['exceptions']) && is_array($rrule['exceptions'])) {
                $time = substr($event['start'], 11);
                $rrule['exdate'] = array_map(
                    static fn($day) => $day . 'T' . $time,
                    $rrule['exceptions']
                );
                unset($rrule['exceptions']);
            }

            $event['rrule'] = array_merge($rrule, ['dtstart' => $event['start']]);
            $event['duration'] = self::getDuration($begin, $end);
            unset($event['start'], $event['end']);
        }

        return $event;
    }

    /**
     * Indicadores do topo da tela, calculados sobre os mesmos eventos já carregados.
     *
     * @param array<int, array<string, mixed>> $events
     * @return array<string, mixed>
     */
    public static function getStats(array $events): array
    {
        $seconds_by_user = [];
        $total_seconds   = 0;
        $todo_seconds    = 0;
        $done_seconds    = 0;
        $done            = 0;
        $todo            = 0;

        foreach ($events as $event) {
            if (!isset($event['start'], $event['end'])) {
                continue;
            }

            $end_ts   = strtotime((string) $event['end']);
            $start_ts = strtotime((string) $event['start']);
            if ($end_ts === false || $start_ts === false) {
                continue;
            }
            $duration = $end_ts - $start_ts;
            if ($duration <= 0) {
                continue;
            }

            $users_id = (int) ($event['extendedProps']['users_id'] ?? 0);
            $seconds_by_user[$users_id] = ($seconds_by_user[$users_id] ?? 0) + $duration;
            $total_seconds += $duration;

            $state = $event['extendedProps']['state'] ?? null;
            if ($state === Planning::DONE) {
                $done++;
                $done_seconds += $duration;
            } elseif ($state === Planning::TODO) {
                $todo++;
                $todo_seconds += $duration;
            }
        }

        return [
            'events_count'  => count($events),
            'total_hours'   => round($total_seconds / 3600, 1),

            'planned_hours' => round($todo_seconds / 3600, 1),
            'realised_hours' => round($done_seconds / 3600, 1),
            'done'          => $done,
            'todo'          => $todo,
            'people'        => count($seconds_by_user),
            'hours_by_user' => array_map(
                static fn(int $s) => round($s / 3600, 1),
                $seconds_by_user
            ),
        ];
    }

    /**
     * Itemtypes REAIS que alimentam a agenda: os do core mais as reservas.
     *
     * @return array<int, string>
     */
    private static function getProviderTypes(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $types = [];

        foreach ($CFG_GLPI['planning_types'] as $itemtype) {
            if (
                is_a($itemtype, \CommonGLPI::class, true)
                && method_exists($itemtype, 'populatePlanning')
                && $itemtype::canView()
            ) {
                $types[] = $itemtype;
            }
        }

        if (ReservationProvider::canView()) {
            $types[] = ReservationProvider::ITEMTYPE;
        }

        return $types;
    }

    /**
     * Busca as linhas de um tipo.
     *
     * @param array<string, mixed> $params
     * @return array<string, array<string, mixed>>
     */
    private static function fetchRows(string $itemtype, array $params): array
    {
        $raw = $itemtype === ReservationProvider::ITEMTYPE
            ? ReservationProvider::populatePlanning($params)
            : $itemtype::populatePlanning($params);

        $raw = is_array($raw) ? $raw : [];

        if ($itemtype === PlanningExternalEvent::class && $raw !== []) {
            $raw = self::attachCategoryIds($raw);
        }

        return $raw;
    }

    /**
     * `PlanningExternalEvent::populatePlanning()` (na verdade a implementação compartilhada em `Glpi\Features\PlanningEvent`) monta o array de retorno com uma lista FIXA de chaves.
     *
     * @param array<string, array<string, mixed>> $raw
     * @return array<string, array<string, mixed>>
     */
    private static function attachCategoryIds(array $raw): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $ids = [];
        foreach ($raw as $row) {
            if (isset($row['id'])) {
                $ids[(int) $row['id']] = true;
            }
        }

        if ($ids === []) {
            return $raw;
        }

        $categories = [];
        foreach (
            $DB->request([
            'SELECT' => ['id', 'planningeventcategories_id'],
            'FROM'   => PlanningExternalEvent::getTable(),
            'WHERE'  => ['id' => array_keys($ids)],
            ]) as $db_row
        ) {
            $categories[(int) $db_row['id']] = (int) $db_row['planningeventcategories_id'];
        }

        foreach ($raw as $key => $row) {
            $raw[$key]['planningeventcategories_id'] = $categories[(int) ($row['id'] ?? 0)] ?? 0;
        }

        return $raw;
    }

    /** Cor de um tipo de compromisso — a mesma para todo mundo. */
    public static function getTypeColor(string $key): string
    {
        $admin = Settings::getTypeColors();

        return $admin[$key] ?? EventTypes::getDefaultColor($key);
    }

    public static function getActorColor(int $users_id): string
    {
        return self::ACTOR_COLORS[abs($users_id) % count(self::ACTOR_COLORS)];
    }

    /**
     * Tipos disponíveis para a legenda e para os filtros da barra lateral, já com a cor deste observador.
     *
     * @return array<int, array{itemtype: string, label: string, icon: string, color: string, default: string}>
     */
    public static function getAvailableTypes(?int $viewer_id = null): array
    {
        $provider_types = self::getProviderTypes();
        $has_external    = in_array(PlanningExternalEvent::class, $provider_types, true);

        $out = [];
        foreach (EventTypes::getAll() as $key) {
            if (!Settings::isTypeEnabled($key)) {
                continue;
            }

            $real = EventTypes::realItemtype($key);

            if ($real === PlanningExternalEvent::class) {
                if (!$has_external) {
                    continue;
                }
            } elseif (!in_array($real, $provider_types, true)) {
                continue;
            }

            $out[] = [
                'itemtype' => $key,
                'label'    => EventTypes::getLabel($key),
                'icon'     => EventTypes::getIcon($key),
                'color'    => self::getTypeColor($key),
                'default'  => EventTypes::getDefaultColor($key),
            ];
        }

        return $out;
    }

    /**
     * Tipos para a tela de CONFIGURAÇÃO do administrador.
     *
     * @return array<int, array{itemtype: string, label: string, icon: string, color: string, default: string}>
     */
    public static function getAvailableTypesForAdmin(): array
    {
        $admin_colors = Settings::getTypeColors();
        $provider_types = self::getProviderTypes();
        $has_external   = in_array(PlanningExternalEvent::class, $provider_types, true);

        $out = [];

        foreach (EventTypes::getBuiltin() as $key) {
            $real = EventTypes::realItemtype($key);

            if ($real === PlanningExternalEvent::class) {
                if (!$has_external) {
                    continue;
                }
            } elseif (!in_array($real, $provider_types, true)) {
                continue;
            }

            $out[] = [
                'itemtype' => $key,
                'label'    => EventTypes::getLabel($key),
                'icon'     => EventTypes::getIcon($key),
                'color'    => $admin_colors[$key] ?? EventTypes::getDefaultColor($key),
                'default'  => EventTypes::getDefaultColor($key),
                'enabled'  => Settings::isTypeEnabled($key),
            ];
        }

        return $out;
    }

    private static function getStateLabel(int $state): string
    {
        return match ($state) {
            Planning::TODO => __('To do', 'pellissariplus'),
            Planning::DONE => __('Done', 'pellissariplus'),
            default        => __('Information', 'pellissariplus'),
        };
    }

    /** Duração no formato HH:MM:SS aceito pelo FullCalendar para eventos com regra de recorrência. */
    private static function getDuration(string $begin, string $end): string
    {
        $end_ts   = strtotime($end);
        $begin_ts = strtotime($begin);
        $seconds  = ($end_ts !== false && $begin_ts !== false) ? max(0, $end_ts - $begin_ts) : 0;

        return sprintf(
            '%02d:%02d:%02d',
            intdiv($seconds, 3600),
            intdiv($seconds % 3600, 60),
            $seconds % 60
        );
    }

    /** @var array<int, string> */
    private static array $name_cache = [];

    public static function getUserName(int $users_id): string
    {
        if (isset(self::$name_cache[$users_id])) {
            return self::$name_cache[$users_id];
        }

        $user = new User();
        $name = $user->getFromDB($users_id) ? $user->getFriendlyName() : '';

        return self::$name_cache[$users_id] = $name;
    }
}
