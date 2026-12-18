<?php

/** View-model e render do painel "Prazos de SLA" no topo do painel lateral do chamado. */

namespace GlpiPlugin\Pellissariplus\Application;

use CommonITILObject;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\Service\SlaService;
use Group;
use Html;
use SLA;
use SLM;
use Ticket;

final class SlaPanelController
{
    /** Consumo do prazo a partir do qual o SLA fica em "atenção". */
    private const WARNING_PCT = 70;

    /** Gravidade de cada estado, para o resumo no cabeçalho (o pior vence). */
    private const SEVERITY = ['met' => 0, 'ok' => 1, 'paused' => 2, 'warning' => 3, 'met_late' => 4, 'late' => 5];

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

        $summary = null;
        foreach ($rows as $row) {
            if ($summary === null || self::SEVERITY[$row['state']] > self::SEVERITY[$summary['state']]) {
                $summary = ['state' => $row['state'], 'label' => $row['state_label'], 'color' => $row['color']];
            }
        }

        // Grupo responsável pelo SLA em vigor (o último que aplicou SLA ao chamado).
        $group = null;
        if ($record !== null && $record['groups_id'] > 0) {
            $g = new Group();
            if ($g->getFromDB($record['groups_id'])) {
                $since     = (string) ($record['ttr_begin'] ?? $record['tto_begin'] ?? '');
                $escalated = $since !== '' && $since !== (string) $ticket->fields['date'];
                $group = [
                    'name'      => (string) $g->fields['name'],
                    'full_name' => (string) $g->fields['completename'],
                    'escalated' => $escalated,
                    'since'     => $escalated
                        ? sprintf(__('Escalated on %s', 'pellissariplus'), Html::convDateTime($since))
                        : __('Since the ticket was opened', 'pellissariplus'),
                ];
            }
        }

        return [
            'tickets_id'  => (int) $ticket->getID(),
            'rows'        => $rows,
            'summary'     => $summary,
            'group'       => $group,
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
        $active = static function (string $from, string $to) use ($sla): int {
            if ($from === '' || $to === '' || $to <= $from) {
                return 0;
            }
            return $sla !== null ? (int) $sla->getActiveTimeBetween($from, $to) : max(0, strtotime($to) - strtotime($from));
        };

        $now   = (string) $_SESSION['glpi_currenttime'];
        $begin = (string) (($is_tto ? $record['tto_begin'] ?? null : $record['ttr_begin'] ?? null) ?: $ticket->fields['date']);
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
        $nominal = max(1, $active($begin, $deadline) - $waiting);

        $paused_since = '';
        if ($done_at !== '') {
            $late = $active($deadline, $done_at);
            $state = $late > 0 ? 'met_late' : 'met';
            $pct   = 100;
            $detail = $late > 0
                ? sprintf(__('Met %1$s late (%2$s)', 'pellissariplus'), self::duration($late), Html::convDateTime($done_at))
                : sprintf(__('Met on %s', 'pellissariplus'), Html::convDateTime($done_at));
        } elseif (!$is_tto && $status === CommonITILObject::WAITING) {
            $paused_since = (string) ($ticket->fields['begin_waiting_date'] ?? $now);
            $remaining    = $active($paused_since, $deadline);
            $state        = 'paused';
            $pct          = (int) round(100 * ($nominal - min($nominal, $remaining)) / $nominal);
            $detail       = $remaining > 0
                ? sprintf(__('Paused: %s left, the deadline will be extended on resume', 'pellissariplus'), self::duration($remaining))
                : __('Paused after the deadline', 'pellissariplus');
        } elseif ($now > $deadline) {
            $state  = 'late';
            $pct    = 100;
            $detail = sprintf(__('Breached %s ago', 'pellissariplus'), self::duration($active($deadline, $now)));
        } else {
            $remaining = $active($now, $deadline);
            $pct       = (int) round(100 * ($nominal - min($nominal, $remaining)) / $nominal);
            $state     = $pct >= self::WARNING_PCT ? 'warning' : 'ok';
            $detail    = sprintf(__('%s left', 'pellissariplus'), self::duration($remaining));
        }

        // Compacto: nome do SLA vai para a dica do título; da pendência fica só "+X".
        $sla_name = $sla !== null ? (string) $sla->fields['name'] : '';
        $extended = (!$is_tto && $waiting > 0) ? '+' . self::duration($waiting) : '';
        $extended_title = $extended !== '' ? sprintf(__('extended by %s of pending', 'pellissariplus'), self::duration($waiting)) : '';

        return [
            'type'        => $is_tto ? 'tto' : 'ttr',
            'title'       => $is_tto ? __('Time to own', 'pellissariplus') : __('Time to resolve', 'pellissariplus'),
            'icon'        => $is_tto ? 'ti ti-user-check' : 'ti ti-flag-check',
            'state'       => $state,
            'state_label' => self::stateLabel($state),
            'color'       => self::stateColor($state),
            'pct'         => max(0, min(100, $pct)),
            'detail'      => $detail,
            'deadline'    => Html::convDateTime($deadline),
            'sla_name'    => $sla_name,
            'extended'    => $extended,
            'extended_title' => $extended_title,
        ];
    }

    private static function stateLabel(string $state): string
    {
        return match ($state) {
            'ok'       => __('On time', 'pellissariplus'),
            'warning'  => __('Attention', 'pellissariplus'),
            'late'     => __('Breached', 'pellissariplus'),
            'paused'   => __('Paused', 'pellissariplus'),
            'met'      => __('Met', 'pellissariplus'),
            'met_late' => __('Met late', 'pellissariplus'),
            default    => '',
        };
    }

    /** Cores do Tabler (bg-<cor> / bg-<cor>-lt / text-<cor>). */
    private static function stateColor(string $state): string
    {
        return match ($state) {
            'ok', 'met'        => 'green',
            'warning'          => 'yellow',
            'late', 'met_late' => 'red',
            default            => 'secondary',
        };
    }

    private static function duration(int $seconds): string
    {
        return Html::timestampToString(max(60, $seconds), false);
    }
}
