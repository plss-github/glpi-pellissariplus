<?php

/** View-model e render da aba "Níveis de serviço" (linha do tempo de SLA do chamado). */

namespace GlpiPlugin\Pellissariplus\Application;

use CommonITILObject;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use Group;
use Html;
use SLA;
use SLM;
use Ticket;
use User;

final class SlaTimelineController
{
    public static function render(Ticket $ticket): void
    {
        TemplateRenderer::getInstance()->display('@pellissariplus/sla_timeline.html.twig', self::viewModel($ticket));
    }

    /** @return array<string, mixed> */
    public static function viewModel(Ticket $ticket): array
    {
        $tickets_id = (int) $ticket->getID();
        $start      = max(0, (int) ($_GET['start'] ?? 0));
        $limit      = max(1, (int) ($_SESSION['glpilist_limit'] ?? 15));

        // Estouro em andamento (prazo vencido e ainda não cumprido): linha "agora" no topo.
        $live = self::liveBreaches($ticket);
        $nb_live = count($live);

        $page_live = array_slice($live, $start, $limit);
        $db_start  = max(0, $start - $nb_live);
        $db_limit  = $limit - count($page_live);
        $events    = SlaService::getEvents($tickets_id, $db_start, $db_limit);

        $entries = [];
        foreach ($page_live as $row) {
            $entries[] = self::entry($ticket, $row);
        }
        foreach ($events['rows'] as $row) {
            $entries[] = self::entry($ticket, $row);
        }

        $total = $events['count'] + $nb_live;

        return [
            'is_tab'          => true,
            'nofilter'        => true,
            'nosort'          => true,
            'start'           => $start,
            'limit'           => $limit,
            'total_number'    => $total,
            'filtered_number' => $total,
            'href'            => Ticket::getFormURLWithID($tickets_id),
            'columns'         => [
                'date'     => __('Date', 'pellissariplus'),
                'type'     => __('Deadline type', 'pellissariplus'),
                'event'    => __('Event', 'pellissariplus'),
                'sla'      => __('SLA', 'pellissariplus'),
                'group'    => __('Group', 'pellissariplus'),
                'deadline' => __('Deadline', 'pellissariplus'),
                'detail'   => __('Detail', 'pellissariplus'),
                'user'     => __('By', 'pellissariplus'),
            ],
            'formatters'      => ['event' => 'raw_html', 'group' => 'raw_html'],
            'entries'         => $entries,
        ];
    }

    /**
     * Prazos vencidos e ainda não cumpridos (não gravados: mudam a cada minuto).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function liveBreaches(Ticket $ticket): array
    {
        $now    = (string) $_SESSION['glpi_currenttime'];
        $status = (int) $ticket->fields['status'];
        $closed = in_array($status, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), false);
        $record = SlaService::getRecord((int) $ticket->getID());

        $out = [];
        foreach ([SLM::TTR, SLM::TTO] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            $deadline = (string) ($ticket->fields[$date_field] ?? '');
            $done     = $type === SLM::TTO ? $ticket->isAlreadyTakenIntoAccount() : $closed;
            $paused   = $type === SLM::TTR && $status === CommonITILObject::WAITING;
            if ($deadline === '' || $done || $paused || $deadline >= $now) {
                continue;
            }
            $out[] = [
                'event'     => 'late_now',
                'sla_type'  => $type,
                'slas_id'   => (int) $ticket->fields[$sla_field],
                'groups_id' => (int) ($record['groups_id'] ?? 0),
                'deadline'  => $deadline,
                'duration'  => SlaService::activeBetween($ticket, $type, $deadline, $now),
                'users_id'  => 0,
                'date'      => $now,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string>
     */
    private static function entry(Ticket $ticket, array $row): array
    {
        $event = (string) $row['event'];
        [$label, $color, $icon] = self::eventStyle($event);

        $origin = match ((string) ($row['origin'] ?? '')) {
            SlaService::ORIGIN_RULE    => __('Defined by a business rule', 'pellissariplus'),
            SlaService::ORIGIN_GROUP   => __('Group SLA', 'pellissariplus'),
            SlaService::ORIGIN_RESTART => __('Same SLA, deadline restarted', 'pellissariplus'),
            default                    => '',
        };
        $previous = (int) ($row['old_slas_id'] ?? 0) > 0
            ? sprintf(__('Previous SLA: %s', 'pellissariplus'), self::slaName((int) $row['old_slas_id']))
            : '';

        $detail = match ($event) {
            SlaService::EV_ESCALATED => implode(' · ', array_filter([
                $origin,
                (string) ($row['origin'] ?? '') === SlaService::ORIGIN_RESTART ? '' : $previous,
            ])),
            SlaService::EV_CHANGED   => $previous,
            SlaService::EV_APPLIED   => $origin,
            SlaService::EV_RESUMED  => (int) $row['duration'] > 0
                ? sprintf(__('Deadline extended by %s', 'pellissariplus'), self::duration((int) $row['duration']))
                : '',
            SlaService::EV_MET_LATE => sprintf(__('%s late', 'pellissariplus'), self::duration((int) $row['duration'])),
            'late_now'              => sprintf(__('Late for %s', 'pellissariplus'), self::duration((int) $row['duration'])),
            SlaService::EV_GROUP_IN => match ((string) ($row['origin'] ?? '')) {
                SlaService::KIND_OPENING    => __('Opening', 'pellissariplus'),
                SlaService::KIND_ESCALATION => __('Escalation', 'pellissariplus'),
                SlaService::KIND_SUPPORT    => __('Called for support (the customer SLA keeps counting)', 'pellissariplus'),
                default                     => '',
            },
            SlaService::EV_OLA_END  => (int) $row['duration'] > 0
                ? sprintf(__('Lasted %s', 'pellissariplus'), self::duration((int) $row['duration']))
                : '',
            SlaService::EV_SLA_PAUSED => sprintf(__('The group used %s of the deadline', 'pellissariplus'), self::duration((int) $row['duration'])),
            default                 => '',
        };
        // Somatória: o prazo continuou de onde o grupo tinha parado.
        if (in_array($event, [SlaService::EV_ESCALATED, SlaService::EV_OLA_START, SlaService::EV_OLA_CARRY], true) && (int) $row['duration'] > 0) {
            $detail = implode(' · ', array_filter([
                $detail,
                sprintf(__('Continued where it stopped: %s already used', 'pellissariplus'), self::duration((int) $row['duration'])),
            ]));
        }

        $is_group = in_array($event, [SlaService::EV_GROUP_IN, SlaService::EV_GROUP_OUT], true);
        $is_ola   = in_array($event, [SlaService::EV_OLA_START, SlaService::EV_OLA_END, SlaService::EV_OLA_MET, SlaService::EV_OLA_CARRY], true);
        $type     = (int) $row['sla_type'] === SLM::TTO ? __('Time to own', 'pellissariplus') : __('Time to resolve', 'pellissariplus');
        if ($is_group) {
            $type = __('Group', 'pellissariplus');
        } elseif ($is_ola) {
            $type = 'OLA · ' . $type;
        }

        $group = '';
        if ((int) $row['groups_id'] > 0) {
            $g = new Group();
            if ($g->getFromDB((int) $row['groups_id'])) {
                $group = '<span class="badge bg-azure-lt text-azure"><i class="ti ti-users-group me-1"></i>'
                    . htmlescape((string) $g->fields['completename']) . '</span>';
            }
        }

        return [
            'date'     => Html::convDateTime((string) $row['date']),
            'type'     => $type,
            'event'    => '<span class="badge bg-' . $color . '-lt text-' . $color . '"><i class="' . $icon . ' me-1"></i>'
                . htmlescape($label) . '</span>',
            'sla'      => $is_group ? '' : ($is_ola ? self::olaName((int) $row['slas_id']) : self::slaName((int) $row['slas_id'])),
            'group'    => $group,
            'deadline' => !empty($row['deadline']) ? Html::convDateTime((string) $row['deadline']) : '',
            'detail'   => $detail,
            'user'     => (int) $row['users_id'] > 0 ? getUserName((int) $row['users_id']) : __('Automatic', 'pellissariplus'),
        ];
    }

    /** @return array{0: string, 1: string, 2: string} rótulo, cor Tabler, ícone */
    private static function eventStyle(string $event): array
    {
        return match ($event) {
            SlaService::EV_APPLIED   => [__('SLA applied', 'pellissariplus'), 'blue', 'ti ti-stopwatch'],
            SlaService::EV_ESCALATED => [__('Escalated: SLA of the new group', 'pellissariplus'), 'azure', 'ti ti-arrow-big-up-lines'],
            SlaService::EV_CHANGED   => [__('SLA changed', 'pellissariplus'), 'azure', 'ti ti-switch-horizontal'],
            SlaService::EV_PAUSED    => [__('Paused (pending)', 'pellissariplus'), 'secondary', 'ti ti-player-pause'],
            SlaService::EV_RESUMED   => [__('Resumed', 'pellissariplus'), 'blue', 'ti ti-player-play'],
            SlaService::EV_REOPENED  => [__('Reopened', 'pellissariplus'), 'orange', 'ti ti-rotate'],
            SlaService::EV_MET       => [__('Met', 'pellissariplus'), 'green', 'ti ti-check'],
            SlaService::EV_MET_LATE  => [__('Met late', 'pellissariplus'), 'orange', 'ti ti-check'],
            SlaService::EV_BREACHED  => [__('Deadline breached', 'pellissariplus'), 'red', 'ti ti-alarm'],
            'late_now'               => [__('Late now', 'pellissariplus'), 'red', 'ti ti-alarm'],
            SlaService::EV_GROUP_IN  => [__('Group joined', 'pellissariplus'), 'azure', 'ti ti-login'],
            SlaService::EV_GROUP_OUT => [__('Group left', 'pellissariplus'), 'secondary', 'ti ti-logout'],
            SlaService::EV_OLA_START => [__('OLA started', 'pellissariplus'), 'purple', 'ti ti-stopwatch'],
            SlaService::EV_OLA_END   => [__('OLA ended', 'pellissariplus'), 'secondary', 'ti ti-flag'],
            SlaService::EV_OLA_MET   => [__('OLA met (group acted)', 'pellissariplus'), 'green', 'ti ti-check'],
            SlaService::EV_SLA_PAUSED => [__('SLA paused (group left)', 'pellissariplus'), 'cyan', 'ti ti-player-pause'],
            SlaService::EV_OLA_CARRY  => [__('OLA continued', 'pellissariplus'), 'cyan', 'ti ti-sum'],
            default                  => [$event, 'secondary', 'ti ti-point'],
        };
    }

    private static function slaName(int $slas_id): string
    {
        if ($slas_id <= 0) {
            return '';
        }
        $sla = new SLA();
        return $sla->getFromDB($slas_id) ? (string) $sla->fields['name'] : '#' . $slas_id;
    }

    private static function olaName(int $olas_id): string
    {
        if ($olas_id <= 0) {
            return '';
        }
        $ola = new \OLA();
        return $ola->getFromDB($olas_id) ? (string) $ola->fields['name'] : '#' . $olas_id;
    }

    private static function duration(int $seconds): string
    {
        return Html::timestampToString(max(60, $seconds), false);
    }
}
