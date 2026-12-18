<?php

/**
 * Trilha de atendimento do chamado para o painel de prazos: por onde o chamado passou
 * (N1 → N2 → apoio), quanto tempo ficou em cada grupo e os OLAs de cada grupo.
 *
 * - GLPI 12: vários OLAs por chamado (`glpi_items_olas`), cada OLA ligado a um grupo;
 *   início, prazo e fim vêm do core.
 * - GLPI 11: um OLA por prazo no próprio chamado; o histórico (OLAs substituídos e o
 *   grupo dono de cada um) vem da linha do tempo do plugin (SlaService::trackSingleOlas).
 *
 * Entrada e saída dos grupos vêm dos eventos group_in/group_out da linha do tempo.
 */

namespace GlpiPlugin\Pellissariplus\Application;

use CommonITILObject;
use Entity;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use GlpiPlugin\Pellissariplus\Support\Compat;
use Group;
use Html;
use LevelAgreement;
use OLA;
use SLM;
use Ticket;

final class SlaFlowBuilder
{
    /** Consumo do prazo a partir do qual fica em "atenção" (mesmo valor do SLA). */
    public const WARNING_PCT = 70;

    /** Tolerância (s) ao casar o início de um OLA com a entrada do grupo. */
    private const MATCH_TOLERANCE = 5;

    /** @var array<string, OLA|null> entidade:OLA (o calendário depende da entidade) */
    private static array $olas = [];

    /**
     * @param array{groups_id: int, tto_begin: ?string, ttr_begin: ?string, ttr_offset: int}|null $record
     * @return array{stints: array<int, array<string, mixed>>, counters: array<string, int>, rows: array<int, array<string, mixed>>}
     */
    public static function build(Ticket $ticket, ?array $record): array
    {
        $tickets_id = (int) $ticket->getID();
        $now        = (string) $_SESSION['glpi_currenttime'];
        $assigned   = SlaService::assignedGroups($tickets_id);

        // Passagens de cada grupo pelo chamado (um grupo que volta ganha outra passagem).
        $stints = [];
        $open   = [];
        foreach (SlaService::getEventsOf($tickets_id, [SlaService::EV_GROUP_IN, SlaService::EV_GROUP_OUT]) as $ev) {
            $gid = (int) $ev['groups_id'];
            if ($ev['event'] === SlaService::EV_GROUP_IN) {
                if (isset($open[$gid])) {
                    continue;
                }
                $open[$gid] = count($stints);
                $stints[]   = ['gid' => $gid, 'in' => (string) $ev['date'], 'out' => null, 'origin' => (string) $ev['origin'], 'pseudo' => false, 'olas' => []];
            } elseif (isset($open[$gid])) {
                $stints[$open[$gid]]['out'] = (string) $ev['date'];
                unset($open[$gid]);
            }
        }
        // Chamados de antes da trilha: grupo atribuído sem evento de entrada.
        foreach ($assigned as $gid) {
            if (!isset($open[$gid])) {
                $open[$gid] = count($stints);
                $stints[]   = ['gid' => $gid, 'in' => (string) $ticket->fields['date'], 'out' => null, 'origin' => '', 'pseudo' => false, 'olas' => []];
            }
        }

        // OLAs, cada um na passagem do grupo dono.
        $olas = Compat::multipleOlas() ? self::olasMulti($ticket) : self::olasSingle($ticket, $record, $assigned);
        foreach ($olas as $ola) {
            $idx = self::stintFor($stints, (int) $ola['groups_id'], (string) $ola['start']);
            if ($idx === null) {
                // Grupo dono do OLA ainda não está no chamado (ex.: OLA da categoria).
                $idx      = count($stints);
                $stints[] = ['gid' => (int) $ola['groups_id'], 'in' => (string) $ola['start'], 'out' => null, 'origin' => '', 'pseudo' => true, 'olas' => []];
            }
            $stints[$idx]['olas'][] = $ola['row'];
        }

        usort($stints, static fn (array $a, array $b) => [$a['pseudo'], $a['in']] <=> [$b['pseudo'], $b['in']]);

        // Papéis: responsável (dono do SLA do cliente), apoio, já saiu, não atribuído.
        $responsible = (int) ($record['groups_id'] ?? 0);
        if (!in_array($responsible, $assigned, true)) {
            $responsible = 0;
            foreach ($stints as $s) {
                if (!$s['pseudo'] && $s['out'] === null && in_array($s['gid'], $assigned, true)) {
                    $responsible = $s['gid'];
                    break;
                }
            }
        }

        $out      = [];
        $counters = ['groups' => 0, 'olas' => 0, 'running' => 0, 'late' => 0, 'met' => 0, 'met_late' => 0];
        $seen     = [];
        $all_rows = [];
        foreach ($stints as $s) {
            $active = !$s['pseudo'] && $s['out'] === null && in_array($s['gid'], $assigned, true);
            $role   = match (true) {
                $s['pseudo']                   => 'waiting',
                !$active                       => 'left',
                $s['gid'] === $responsible     => 'responsible',
                default                        => 'support',
            };
            if (!$s['pseudo'] && !isset($seen[$s['gid']])) {
                $seen[$s['gid']] = true;
                $counters['groups']++;
            }
            foreach ($s['olas'] as $row) {
                $counters['olas']++;
                $all_rows[] = $row;
                match ($row['state']) {
                    'late'     => $counters['late']++,
                    'met'      => $counters['met']++,
                    'met_late' => $counters['met_late']++,
                    'restarted' => null,
                    default    => $counters['running']++,
                };
            }
            $out[] = self::stintView($s, $role, $active, $now);
        }

        return ['stints' => $out, 'counters' => $counters, 'rows' => $all_rows];
    }

    /**
     * Mede um prazo (SLA ou OLA): estado, consumo e texto.
     *
     * @param callable(string, string): int $active tempo útil entre duas datas
     * @return array{state: string, pct: int, detail: string}
     */
    public static function measure(callable $active, string $begin, string $deadline, string $done_at, int $waiting, string $paused_since, string $now, bool $is_ola = false): array
    {
        $nominal = max(1, $active($begin, $deadline) - $waiting);

        if ($done_at !== '') {
            $late = $active($deadline, $done_at);
            if ($is_ola) {
                $took   = self::duration(max(0, $active($begin, $done_at) - $waiting));
                $detail = $late > 0
                    ? sprintf(__('Done in %1$s, %2$s late', 'pellissariplus'), $took, self::duration($late))
                    : sprintf(__('Done in %s', 'pellissariplus'), $took);
            } else {
                $detail = $late > 0
                    ? sprintf(__('Met %1$s late (%2$s)', 'pellissariplus'), self::duration($late), Html::convDateTime($done_at))
                    : sprintf(__('Met on %s', 'pellissariplus'), Html::convDateTime($done_at));
            }
            return ['state' => $late > 0 ? 'met_late' : 'met', 'pct' => 100, 'detail' => $detail];
        }

        if ($paused_since !== '') {
            $remaining = $active($paused_since, $deadline);
            return [
                'state'  => 'paused',
                'pct'    => (int) round(100 * ($nominal - min($nominal, $remaining)) / $nominal),
                'detail' => $remaining > 0
                    ? sprintf(__('Paused: %s left, the deadline will be extended on resume', 'pellissariplus'), self::duration($remaining))
                    : __('Paused after the deadline', 'pellissariplus'),
            ];
        }

        if ($now > $deadline) {
            return ['state' => 'late', 'pct' => 100, 'detail' => sprintf(__('Breached %s ago', 'pellissariplus'), self::duration($active($deadline, $now)))];
        }

        $remaining = $active($now, $deadline);
        $pct       = (int) round(100 * ($nominal - min($nominal, $remaining)) / $nominal);
        return [
            'state'  => $pct >= self::WARNING_PCT ? 'warning' : 'ok',
            'pct'    => $pct,
            'detail' => sprintf(__('%s left', 'pellissariplus'), self::duration($remaining)),
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            'ok'       => __('On time', 'pellissariplus'),
            'warning'  => __('Attention', 'pellissariplus'),
            'late'     => __('Breached', 'pellissariplus'),
            'paused'   => __('Paused', 'pellissariplus'),
            'met'      => __('Met', 'pellissariplus'),
            'met_late' => __('Met late', 'pellissariplus'),
            'restarted' => __('Restarted', 'pellissariplus'),
            default    => '',
        };
    }

    /** Cores do Tabler (bg-<cor> / bg-<cor>-lt / text-<cor>). */
    public static function stateColor(string $state): string
    {
        return match ($state) {
            'ok', 'met'        => 'green',
            'warning'          => 'yellow',
            'late', 'met_late' => 'red',
            default            => 'secondary',
        };
    }

    public static function duration(int $seconds): string
    {
        return Html::timestampToString(max(60, $seconds), false);
    }

    /** Tempo útil entre duas datas pelo calendário do acordo (ou corrido, sem acordo). */
    public static function activeFn(?LevelAgreement $la): callable
    {
        return static function (string $from, string $to) use ($la): int {
            if ($from === '' || $to === '' || $to <= $from) {
                return 0;
            }
            return $la !== null ? (int) $la->getActiveTimeBetween($from, $to) : max(0, strtotime($to) - strtotime($from));
        };
    }

    // ------------------------------------------------------------------

    /**
     * @param array<int, array<string, mixed>> $stints
     */
    private static function stintFor(array $stints, int $gid, string $start): ?int
    {
        $t = strtotime($start);
        $first_after = null;
        $last        = null;
        foreach ($stints as $i => $s) {
            if ($s['gid'] !== $gid) {
                continue;
            }
            $in  = strtotime($s['in']);
            $out = $s['out'] !== null ? strtotime($s['out']) : PHP_INT_MAX;
            if ($in <= $t + self::MATCH_TOLERANCE && $out >= $t - self::MATCH_TOLERANCE) {
                return $i;
            }
            if ($first_after === null && $in > $t) {
                $first_after = $i;
            }
            $last = $i;
        }
        return $first_after ?? $last;
    }

    /**
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    private static function stintView(array $s, string $role, bool $active, string $now): array
    {
        $name = __('No group', 'pellissariplus');
        $full = $name;
        if ($s['gid'] > 0) {
            $g = new Group();
            if ($g->getFromDB($s['gid'])) {
                $name = (string) $g->fields['name'];
                $full = (string) $g->fields['completename'];
            }
        }

        [$role_label, $role_color, $role_icon] = match ($role) {
            'responsible' => [__('Responsible', 'pellissariplus'), 'blue', 'ti ti-user-star'],
            'support'     => [__('Support', 'pellissariplus'), 'purple', 'ti ti-lifebuoy'],
            'waiting'     => [__('Not assigned', 'pellissariplus'), 'orange', 'ti ti-hourglass'],
            default       => [__('Left', 'pellissariplus'), 'secondary', 'ti ti-logout'],
        };
        $origin = match ($s['origin']) {
            SlaService::KIND_OPENING    => __('Opening', 'pellissariplus'),
            SlaService::KIND_ESCALATION => __('Escalation', 'pellissariplus'),
            SlaService::KIND_SUPPORT    => __('Called for support', 'pellissariplus'),
            default                     => '',
        };

        $end     = $s['out'] ?? $now;
        $elapsed = max(0, strtotime($end) - strtotime($s['in']));
        $when    = match (true) {
            $s['pseudo'] => sprintf(__('OLA running since %s', 'pellissariplus'), Html::convDateTime($s['in'])),
            $active      => sprintf(__('Since %s', 'pellissariplus'), Html::convDateTime($s['in'])),
            default      => Html::convDateTime($s['in']) . ' → ' . ($s['out'] !== null ? Html::convDateTime($s['out']) : '?'),
        };

        return [
            'name'       => $name,
            'full_name'  => $full,
            'role'       => $role,
            'role_label' => $role_label,
            'role_color' => $role_color,
            'role_icon'  => $role_icon,
            'origin'     => $origin,
            'active'     => $active,
            'when'       => $when,
            'elapsed'    => $s['pseudo'] ? '' : self::duration($elapsed),
            'elapsed_title' => $active ? __('Time in this group so far', 'pellissariplus') : __('Time spent in this group', 'pellissariplus'),
            'olas'       => $s['olas'],
        ];
    }

    /**
     * GLPI 12: OLAs do chamado (glpi_items_olas).
     *
     * @return array<int, array{groups_id: int, start: string, row: array<string, mixed>}>
     */
    private static function olasMulti(Ticket $ticket): array
    {
        global $DB;

        $now     = (string) $_SESSION['glpi_currenttime'];
        $waiting = (int) $ticket->fields['status'] === CommonITILObject::WAITING;
        $out     = [];
        foreach (
            $DB->request([
                'SELECT'     => ['io.*', 'o.groups_id', 'o.name'],
                'FROM'       => 'glpi_items_olas AS io',
                'INNER JOIN' => ['glpi_olas AS o' => ['ON' => ['io' => 'olas_id', 'o' => 'id']]],
                'WHERE'      => ['io.itemtype' => Ticket::class, 'io.items_id' => (int) $ticket->getID()],
                'ORDER'      => ['io.start_time', 'io.id'],
            ]) as $r
        ) {
            if (empty($r['start_time']) || empty($r['due_time'])) {
                continue;
            }
            $ola    = self::loadOla($ticket, (int) $r['olas_id']);
            $paused = $waiting && empty($r['end_time']) && !empty($r['waiting_start']) ? (string) $r['waiting_start'] : '';
            $m      = self::measure(self::activeFn($ola), (string) $r['start_time'], (string) $r['due_time'], (string) ($r['end_time'] ?? ''), (int) $r['waiting_time'], $paused, $now, true);
            $out[]  = [
                'groups_id' => (int) $r['groups_id'],
                'start'     => (string) $r['start_time'],
                'row'       => self::olaRow((string) $r['name'], (int) $r['ola_type'], $m, (string) $r['due_time'], (int) $r['waiting_time']),
            ];
        }
        return $out;
    }

    /**
     * GLPI 11: OLAs já substituídos (linha do tempo do plugin) + os atuais do chamado.
     *
     * @param array{groups_id: int, tto_begin: ?string, ttr_begin: ?string, ttr_offset: int}|null $record
     * @param array<int, int> $assigned
     * @return array<int, array{groups_id: int, start: string, row: array<string, mixed>}>
     */
    private static function olasSingle(Ticket $ticket, ?array $record, array $assigned): array
    {
        $now     = (string) $_SESSION['glpi_currenttime'];
        $status  = (int) $ticket->fields['status'];
        $solved  = in_array($status, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), false);
        $out     = [];
        $current = [SLM::TTO => null, SLM::TTR => null];

        $events = SlaService::getEventsOf((int) $ticket->getID(), [SlaService::EV_OLA_START, SlaService::EV_OLA_END, SlaService::EV_OLA_MET]);
        foreach ($events as $ev) {
            $type = (int) $ev['sla_type'];
            $cur  = $current[$type] ?? null;
            if ($ev['event'] === SlaService::EV_OLA_START) {
                $current[$type] = ['olas_id' => (int) $ev['slas_id'], 'gid' => (int) $ev['groups_id'], 'start' => (string) $ev['date'], 'deadline' => (string) ($ev['deadline'] ?? ''), 'met' => ''];
            } elseif ($ev['event'] === SlaService::EV_OLA_MET && $cur !== null && $cur['met'] === '') {
                $current[$type]['met'] = (string) $ev['date'];
            } elseif ($ev['event'] === SlaService::EV_OLA_END && $cur !== null && $cur['olas_id'] === (int) $ev['slas_id']) {
                $deadline = (string) ($ev['deadline'] ?: $cur['deadline']);
                $done     = $cur['met'] !== '' ? $cur['met'] : (string) $ev['date'];
                $ola      = self::loadOla($ticket, $cur['olas_id']);
                if ($deadline !== '') {
                    $m = self::measure(self::activeFn($ola), $cur['start'], $deadline, $done, 0, '', $now, true);
                    if ($cur['met'] === '' && ($ev['origin'] ?? '') === 'restarted') {
                        $fn = self::activeFn($ola);
                        $m  = [
                            'state'  => 'restarted',
                            'pct'    => (int) round(100 * min(1, $fn($cur['start'], (string) $ev['date']) / max(1, $fn($cur['start'], $deadline)))),
                            'detail' => sprintf(__('Restarted by GLPI after %s', 'pellissariplus'), self::duration(max(0, strtotime((string) $ev['date']) - strtotime($cur['start'])))),
                        ];
                    }
                    $out[] = ['groups_id' => $cur['gid'], 'start' => $cur['start'], 'row' => self::olaRow(self::olaName($ola, $cur['olas_id']), $type, $m, $deadline, 0)];
                }
                $current[$type] = null;
            }
        }

        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $ola_field, $begin_field] = SlaService::olaFields($type);
            $olas_id  = (int) ($ticket->fields[$ola_field] ?? 0);
            $deadline = (string) ($ticket->fields[$date_field] ?? '');
            if ($olas_id <= 0 || $deadline === '') {
                continue;
            }
            $cur = $current[$type] ?? null;
            if ($cur === null || $cur['olas_id'] !== $olas_id) {
                $cur = [
                    'olas_id' => $olas_id,
                    'gid'     => (int) ($record['groups_id'] ?? 0) ?: ($assigned[0] ?? 0),
                    'start'   => (string) ($ticket->fields[$begin_field] ?: $ticket->fields['date']),
                    'met'     => '',
                ];
            }
            $is_ttr  = $type === SLM::TTR;
            $done    = $is_ttr ? ($solved ? (string) ($ticket->fields['solvedate'] ?: $ticket->fields['closedate'] ?: $now) : '') : $cur['met'];
            $waiting = $is_ttr ? (int) $ticket->fields['ola_waiting_duration'] : 0;
            $paused  = $is_ttr && $done === '' && $status === CommonITILObject::WAITING ? (string) ($ticket->fields['begin_waiting_date'] ?? $now) : '';
            $ola     = self::loadOla($ticket, $olas_id);
            $m       = self::measure(self::activeFn($ola), $cur['start'], $deadline, $done, $waiting, $paused, $now, true);
            $out[]   = ['groups_id' => $cur['gid'], 'start' => $cur['start'], 'row' => self::olaRow(self::olaName($ola, $olas_id), $type, $m, $deadline, $waiting)];
        }

        return $out;
    }

    /**
     * @param array{state: string, pct: int, detail: string} $m
     * @return array<string, mixed>
     */
    private static function olaRow(string $name, int $type, array $m, string $deadline, int $waiting): array
    {
        $is_tto = $type === SLM::TTO;
        return [
            'type'        => $is_tto ? 'tto' : 'ttr',
            'title'       => $name,
            'kind'        => $is_tto ? __('OLA · own', 'pellissariplus') : __('OLA · resolve', 'pellissariplus'),
            'icon'        => $is_tto ? 'ti ti-user-check' : 'ti ti-flag-check',
            'state'       => $m['state'],
            'state_label' => self::stateLabel($m['state']),
            'color'       => self::stateColor($m['state']),
            'pct'         => max(0, min(100, $m['pct'])),
            'detail'      => $m['detail'],
            'deadline'    => Html::convDateTime($deadline),
            'sla_name'    => $name,
            'extended'    => $waiting > 0 && !in_array($m['state'], ['met', 'met_late'], true) ? '+' . self::duration($waiting) : '',
            'extended_title' => $waiting > 0 ? sprintf(__('extended by %s of pending', 'pellissariplus'), self::duration($waiting)) : '',
        ];
    }

    private static function loadOla(Ticket $ticket, int $olas_id): ?OLA
    {
        $key = (int) $ticket->fields['entities_id'] . ':' . $olas_id;
        if (!array_key_exists($key, self::$olas)) {
            $ola = new OLA();
            if ($ola->getFromDB($olas_id)) {
                $ola->setTicketCalendar(Entity::getUsedConfig('calendars_strategy', (int) $ticket->fields['entities_id'], 'calendars_id', 0));
                self::$olas[$key] = $ola;
            } else {
                self::$olas[$key] = null;
            }
        }
        return self::$olas[$key];
    }

    private static function olaName(?OLA $ola, int $olas_id): string
    {
        return $ola !== null ? (string) $ola->fields['name'] : 'OLA #' . $olas_id;
    }
}
