<?php

/**
 * View-model e render do painel "Prazos: SLA e OLA" no topo do painel lateral do chamado:
 * o SLA do cliente e, abaixo, a trilha de atendimento (cada grupo com os seus OLAs).
 */

namespace GlpiPlugin\Pellissariplus\Application;

use CommonITILObject;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use Html;
use SLA;
use SLM;
use Ticket;

final class SlaPanelController
{
    /** Gravidade de cada estado, para o resumo no cabeçalho (o pior vence). */
    private const SEVERITY = ['met' => 0, 'held' => 0, 'ok' => 1, 'paused' => 2, 'warning' => 3, 'met_late' => 4, 'late' => 5];

    public static function canShow(Ticket $ticket): bool
    {
        return SlaService::isEnabled()
            && !$ticket->isNewItem()
            && \Session::getCurrentInterface() === 'central'
            && $ticket->canViewItem();
    }

    /** Seção completa (acordeão) — hook PRE_ITIL_INFO_SECTION e atualização periódica (ajax/sla_panel.php). */
    public static function render(Ticket $ticket): void
    {
        if (!self::canShow($ticket)) {
            return;
        }
        TemplateRenderer::getInstance()->display('@pellissariplus/sla_panel.html.twig', self::viewModel($ticket));
    }

    /** @return array<string, mixed> */
    public static function viewModel(Ticket $ticket): array
    {
        global $CFG_GLPI;

        $record = SlaService::getRecord((int) $ticket->getID());
        $rows   = [];
        foreach ([SLM::TTO, SLM::TTR] as $type) {
            $row = self::buildRow($ticket, $type, $record);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        $flow = SlaFlowBuilder::build($ticket, $record);

        // Resumo do cabeçalho: o pior entre o SLA e os OLAs ainda em aberto.
        $summary    = null;
        $candidates = $rows;
        foreach ($flow['rows'] as $ola) {
            if (!in_array($ola['state'], ['met', 'met_late', 'restarted', 'held'], true)) {
                $candidates[] = $ola;
            }
        }
        foreach ($candidates as $row) {
            if ($summary === null || self::SEVERITY[$row['state']] > self::SEVERITY[$summary['state']]) {
                $summary = ['state' => $row['state'], 'label' => $row['state_label'], 'color' => $row['color']];
            }
        }

        return [
            'tickets_id'  => (int) $ticket->getID(),
            'rows'        => $rows,
            'stints'      => $flow['stints'],
            'counters'    => $flow['counters'],
            'summary'     => $summary,
            // Somatória ligada: a trilha vem aberta; sem ela, recolhida.
            'flow_open'   => SlaService::isSumEnabled(),
            'refresh_url' => $CFG_GLPI['root_doc'] . '/plugins/pellissariplus/ajax/sla_panel.php?tickets_id=' . (int) $ticket->getID(),
        ];
    }

    /**
     * @param array{groups_id: int, tto_begin: ?string, ttr_begin: ?string, ttr_offset: int}|null $record
     * @return array<string, mixed>|null
     */
    private static function buildRow(Ticket $ticket, int $type, ?array $record): ?array
    {
        [$date_field, $sla_field] = SLA::getFieldNames($type);
        $deadline = (string) ($ticket->fields[$date_field] ?? '');
        if ($deadline === '') {
            return null;
        }

        $is_tto = $type === SLM::TTO;
        $sla    = SlaService::loadSla($ticket, (int) ($ticket->fields[$sla_field] ?? 0));
        $now    = (string) $_SESSION['glpi_currenttime'];
        $begin  = (string) (($is_tto ? $record['tto_begin'] ?? null : $record['ttr_begin'] ?? null) ?: $ticket->fields['date']);
        $status = (int) $ticket->fields['status'];

        // Quando o prazo foi cumprido (ou não).
        $done_at = '';
        if ($is_tto) {
            if ($ticket->isAlreadyTakenIntoAccount()) {
                $done_at = (string) ($ticket->fields['takeintoaccountdate'] ?? '');
                if ($done_at === '') {
                    $done_at = date('Y-m-d H:i:s', strtotime((string) $ticket->fields['date']) + (int) $ticket->fields['takeintoaccount_delay_stat']);
                }
            }
        } elseif (in_array($status, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), false)) {
            $done_at = (string) ($ticket->fields['solvedate'] ?: $ticket->fields['closedate'] ?: $now);
        }

        $waiting = $is_tto ? 0 : max(0, (int) $ticket->fields['sla_waiting_duration'] - (int) ($record['ttr_offset'] ?? 0));
        $paused  = $done_at === '' && !$is_tto && $status === CommonITILObject::WAITING
            ? (string) ($ticket->fields['begin_waiting_date'] ?? $now)
            : '';
        $m = SlaFlowBuilder::measure(SlaFlowBuilder::activeFn($sla), $begin, $deadline, $done_at, $waiting, $paused, $now);

        // Compacto: da pendência fica só "+X".
        $sla_name = $sla !== null ? (string) $sla->fields['name'] : '';
        $extended = (!$is_tto && $waiting > 0) ? '+' . SlaFlowBuilder::duration($waiting) : '';

        return [
            'type'        => $is_tto ? 'tto' : 'ttr',
            'title'       => $is_tto ? __('Time to own', 'pellissariplus') : __('Time to resolve', 'pellissariplus'),
            'kind'        => $sla_name,
            'icon'        => $is_tto ? 'ti ti-user-check' : 'ti ti-flag-check',
            'state'       => $m['state'],
            'state_label' => SlaFlowBuilder::stateLabel($m['state']),
            'color'       => SlaFlowBuilder::stateColor($m['state']),
            'pct'         => max(0, min(100, $m['pct'])),
            'detail'      => $m['detail'],
            'deadline'    => Html::convDateTime($deadline),
            'sla_name'    => $sla_name,
            'extended'    => $extended,
            'extended_title' => $extended !== '' ? sprintf(__('extended by %s of pending', 'pellissariplus'), SlaFlowBuilder::duration($waiting)) : '',
        ];
    }
}
