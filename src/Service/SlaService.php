<?php

/**
 * SLA por grupo e recálculo de prazos do chamado.
 *
 * O GLPI calcula prazo e níveis de escalonamento do SLA SEMPRE a partir da data de
 * abertura do chamado, e não troca o SLA quando o chamado muda de grupo. Aqui:
 *  - ao atribuir um grupo que tem SLA (GroupSla), o chamado passa a usar esse SLA,
 *    contado a partir do momento da atribuição (na abertura = data do chamado);
 *  - o início de cada SLA fica registrado em TABLE, e todo recálculo nativo
 *    (retomada após Pendente, reabertura após Solucionado) e todo nível de
 *    escalonamento agendado é corrigido para partir desse início.
 *
 * As gravações no chamado são feitas direto no banco ($DB->update) para não
 * redisparar regras, notificações nem os próprios hooks.
 */

namespace GlpiPlugin\Pellissariplus\Service;

use CommonITILActor;
use CommonITILObject;
use Entity;
use GlpiPlugin\Pellissariplus\GroupSla;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Support\Compat;
use Group;
use Group_Ticket;
use Log;
use SLA;
use SlaLevel;
use SlaLevel_Ticket;
use SLM;
use Ticket;

final class SlaService
{
    public const TABLE = 'glpi_plugin_pellissariplus_ticketslas';

    /** Linha do tempo de SLA de cada chamado (aba "Níveis de serviço"). */
    public const TABLE_EVENTS = 'glpi_plugin_pellissariplus_slaevents';

    public const EV_APPLIED   = 'applied';
    public const EV_ESCALATED = 'escalated';
    public const EV_CHANGED   = 'changed';
    public const EV_PAUSED    = 'paused';
    public const EV_RESUMED   = 'resumed';
    public const EV_REOPENED  = 'reopened';
    public const EV_MET       = 'met';
    public const EV_MET_LATE  = 'met_late';
    public const EV_BREACHED  = 'breached';

    /** Participação dos grupos técnicos (sla_type sem significado: gravado como TTR). */
    public const EV_GROUP_IN  = 'group_in';
    public const EV_GROUP_OUT = 'group_out';

    /** Histórico de OLA do GLPI 11 (um OLA por prazo no chamado; o core sobrescreve o anterior). */
    public const EV_OLA_START = 'ola_start';
    public const EV_OLA_END   = 'ola_end';
    public const EV_OLA_MET   = 'ola_met';

    /**
     * Somatória de SLA: o grupo responsável saiu com o prazo do cliente em aberto
     * (`duration` = tempo útil que ele já usou, somando as passagens anteriores).
     */
    public const EV_SLA_PAUSED = 'sla_paused';

    /**
     * Somatória de SLA (GLPI 12): OLA de um grupo que voltou continuou de onde parou.
     * `old_slas_id` = id do Item_Ola, `duration` = tempo já usado, `date` = início real.
     */
    public const EV_OLA_CARRY = 'ola_carry';

    /** Eventos que dizem qual SLA o prazo tem. */
    private const SLA_EVENTS = [self::EV_APPLIED, self::EV_ESCALATED, self::EV_CHANGED];

    /** Origem do SLA aplicado num escalonamento (coluna `origin` da linha do tempo). */
    public const ORIGIN_RULE    = 'rule';
    public const ORIGIN_GROUP   = 'group';
    public const ORIGIN_RESTART = 'restart';

    /**
     * Como um grupo entrou no chamado (coluna `origin` do evento group_in).
     * Escalonamento: o grupo responsável saiu e o novo assume (o prazo do SLA reinicia).
     * Apoio: o responsável continua no chamado; o SLA do cliente segue contando.
     */
    public const KIND_OPENING    = 'opening';
    public const KIND_ESCALATION = 'escalation';
    public const KIND_SUPPORT    = 'support';

    /**
     * Mudança de grupos em andamento na requisição atual, detectada no PRE_ITEM_UPDATE
     * do chamado (dispara sempre, mesmo quando nenhuma coluna do chamado muda — o
     * ITEM_UPDATE não). Ordem do core: PRE_ITEM_UPDATE → regras (prepareInputForUpdate)
     * → grava → ITEM_UPDATE (só se mudou coluna) → atores → ITEM_ADD do Group_Ticket.
     * `previous` guarda o SLA de cada prazo ANTES das regras, para saber se elas o trocaram.
     *
     * @var array<int, array{kind: string, groups: array<int, int>, previous: array<int, array{slas_id: int, deadline: string}>, time: string, done: bool}>
     */
    private static array $pendingChange = [];

    /**
     * Vínculo direto de grupo (sem atualização do chamado): hora em que o escalonamento
     * já foi aplicado, para que outros grupos da mesma requisição entrem como apoio.
     *
     * @var array<int, string>
     */
    private static array $escalationDone = [];

    public static function isEnabled(): bool
    {
        return Settings::isTrue('sla_enabled');
    }

    /**
     * Somatória de SLA: cada grupo guarda o tempo que usou do prazo (SLA do cliente e
     * OLAs) e, quando o chamado volta para ele, continua de onde parou em vez de
     * recomeçar. Depende do SLA por grupo.
     */
    public static function isSumEnabled(): bool
    {
        return self::isEnabled() && Settings::isTrue('sla_sum_enabled');
    }

    /** Tolerância (s) ao casar o fim de um OLA com a saída do grupo. */
    public const EXIT_TOLERANCE = 5;

    /**
     * Início "virtual" de um prazo que continua: a data X tal que o tempo útil entre X e
     * $now (no calendário do acordo) seja $used. Contar o prazo a partir de X dá o
     * restante certo e mantém coerentes os recálculos do core (pendência, níveis), que
     * sempre partem do início gravado.
     */
    public static function virtualStart(?\LevelAgreement $la, string $now, int $used): string
    {
        $end = strtotime($now);
        if ($used <= 0 || $end === false) {
            return $now;
        }
        $active = static function (int $from) use ($la, $now, $end): int {
            $start = date('Y-m-d H:i:s', $from);
            return $la !== null ? (int) $la->getActiveTimeBetween($start, $now) : $end - $from;
        };

        // Recua até cobrir o tempo usado (noites e fins de semana não contam)...
        $lo   = $end - $used;
        $step = $used;
        $guard = 0;
        while ($active($lo) < $used && $guard++ < 20) {
            $step *= 2;
            $lo = $end - $used - $step;
        }
        if ($active($lo) < $used) {
            return date('Y-m-d H:i:s', $lo);
        }
        // ...e acha o ponto exato por bisseção (precisão de 1 s).
        $hi = $end - $used;
        if ($active($hi) >= $used) {
            return date('Y-m-d H:i:s', $hi); // sem calendário: recuo direto
        }
        while ($hi - $lo > 1) {
            $mid = intdiv($lo + $hi, 2);
            if ($active($mid) >= $used) {
                $lo = $mid;
            } else {
                $hi = $mid;
            }
        }
        return date('Y-m-d H:i:s', $lo);
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** ITEM_ADD de Group_Ticket: um grupo técnico foi atribuído ao chamado. */
    public static function onGroupLinked(Group_Ticket $link): void
    {
        if (!self::isEnabled() || (int) ($link->fields['type'] ?? 0) !== CommonITILActor::ASSIGN) {
            return;
        }

        self::handleAssignment((int) $link->fields['tickets_id'], (int) $link->fields['groups_id']);
    }

    /** ITEM_PURGE de Group_Ticket: um grupo técnico saiu do chamado. */
    public static function onGroupUnlinked(Group_Ticket $link): void
    {
        if (!self::isEnabled() || (int) ($link->fields['type'] ?? 0) !== CommonITILActor::ASSIGN) {
            return;
        }

        $tickets_id = (int) $link->fields['tickets_id'];
        $groups_id  = (int) $link->fields['groups_id'];
        self::logEvent($tickets_id, SLM::TTR, self::EV_GROUP_OUT, ['groups_id' => $groups_id]);

        // O responsável saiu e ficou só o apoio: o grupo que entrou por último assume
        // (o SLA não reinicia — ninguém novo entrou).
        $record = self::getRecord($tickets_id);
        if ($record === null || $record['groups_id'] !== $groups_id) {
            return;
        }
        if (self::isSumEnabled()) {
            $ticket = new Ticket();
            if ($ticket->getFromDB($tickets_id)) {
                $change = self::pendingChange($tickets_id);
                self::pauseResponsible($ticket, $record, (int) ($change['previous'][SLM::TTR]['slas_id'] ?? $ticket->fields['slas_id_ttr']));
            }
        }
        $remaining = self::assignedGroups($tickets_id);
        if ($remaining === []) {
            return;
        }
        $joined = self::groupJoinDates($tickets_id);
        usort($remaining, static fn (int $a, int $b) => strcmp($joined[$b] ?? '', $joined[$a] ?? ''));
        self::saveRecord($tickets_id, ['groups_id' => $remaining[0]] + $record);
    }

    /**
     * PRE_ITEM_UPDATE de Ticket: a atualização traz grupo técnico novo? Classifica em
     * escalonamento (o responsável sai) ou apoio (o responsável fica) e guarda o SLA
     * de antes das regras. Roda antes de prepareInputForUpdate: $ticket->fields ainda
     * tem os valores antigos.
     */
    public static function onTicketPreUpdate(Ticket $ticket): void
    {
        if (!self::isEnabled() || !is_array($ticket->input ?? null)) {
            return;
        }

        $tickets_id = (int) $ticket->getID();
        $input      = $ticket->input;
        $full_list  = isset($input['_actors']['assign']) && is_array($input['_actors']['assign']);

        $wanted = [];
        foreach ($full_list ? $input['_actors']['assign'] : [] as $actor) {
            if (is_array($actor) && ($actor['itemtype'] ?? '') === Group::class && (int) ($actor['items_id'] ?? 0) > 0) {
                $wanted[] = (int) $actor['items_id'];
            }
        }
        foreach ((array) ($input['_groups_id_assign'] ?? []) as $gid) {
            if ((int) $gid > 0) {
                $wanted[] = (int) $gid;
            }
        }
        if ($wanted === []) {
            return;
        }

        // Nova troca de grupos começa limpa: em processo longo (cron, CLI) duas trocas do mesmo
        // chamado no mesmo segundo não podem herdar a classificação da anterior. Atualizações
        // internas sem grupos (ex.: status "atribuído") não passam daqui e não apagam a troca em curso.
        unset(self::$pendingChange[$tickets_id], self::$escalationDone[$tickets_id]);

        $current = self::assignedGroups($tickets_id);
        $new     = array_values(array_unique(array_diff($wanted, $current)));
        $closed  = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        if ($new === [] || in_array((int) ($ticket->fields['status'] ?? 0), $closed, false)) {
            return;
        }

        $record      = self::getRecord($tickets_id);
        $responsible = (int) ($record['groups_id'] ?? 0);
        if ($current === []) {
            $kind = self::KIND_ESCALATION;
        } elseif (!$full_list) {
            // _groups_id_assign só acrescenta: quem estava continua.
            $kind = self::KIND_SUPPORT;
        } elseif ($responsible > 0 && in_array($responsible, $current, true)) {
            $kind = in_array($responsible, $wanted, true) ? self::KIND_SUPPORT : self::KIND_ESCALATION;
        } else {
            $kind = array_intersect($current, $wanted) === [] ? self::KIND_ESCALATION : self::KIND_SUPPORT;
        }

        $previous = [];
        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            $previous[$type] = [
                'slas_id'  => (int) ($ticket->fields[$sla_field] ?? 0),
                'deadline' => (string) ($ticket->fields[$date_field] ?? ''),
            ];
        }

        self::$pendingChange[$tickets_id] = [
            'kind'     => $kind,
            'groups'   => $new,
            'previous' => $previous,
            'time'     => (string) $_SESSION['glpi_currenttime'],
            'done'     => false,
        ];
    }

    /** Mudança de grupos desta requisição (null se não houver ou se for de outra requisição). */
    private static function pendingChange(int $tickets_id): ?array
    {
        $change = self::$pendingChange[$tickets_id] ?? null;
        return $change !== null && $change['time'] === (string) $_SESSION['glpi_currenttime'] ? $change : null;
    }

    /** ITEM_UPDATE de Ticket: corrige recálculos nativos que partem da data de abertura. */
    public static function onTicketUpdated(Ticket $ticket): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $tickets_id = (int) $ticket->getID();
        $updates    = is_array($ticket->updates ?? null) ? $ticket->updates : [];
        $old        = is_array($ticket->oldvalues ?? null) ? $ticket->oldvalues : [];
        $record     = self::getRecord($tickets_id);

        // Escalonamento em curso: a troca de SLA feita pelas regras é tratada em
        // handleAssignment(), quando o grupo novo for vinculado.
        $change    = self::pendingChange($tickets_id);
        $escalated = $change !== null && $change['kind'] === self::KIND_ESCALATION && !$change['done'];

        if (!Compat::multipleOlas()) {
            self::trackSingleOlas($ticket, $updates, $old, $change);
        }

        if ($record !== null && !$escalated) {
            // SLA trocado à mão: volta o comportamento nativo (conta da abertura).
            if (in_array('slas_id_ttr', $updates, true) || in_array('slas_id_tto', $updates, true)) {
                self::deleteRecord($tickets_id);
            } elseif (in_array('time_to_resolve', $updates, true) && (int) $ticket->fields['slas_id_ttr'] > 0) {
                // Retomada após Pendente / reabertura: o core recalculou o prazo a partir da abertura.
                self::recomputeTtr($tickets_id);
            }
        }

        self::logUpdateEvents($tickets_id, $updates, $old, $escalated);
    }

    /** ITEM_ADD de Ticket: registra na linha do tempo os SLAs com que o chamado nasceu. */
    public static function onTicketAdded(Ticket $ticket): void
    {
        if (!self::isEnabled()) {
            return;
        }

        $fresh = new Ticket();
        if (!$fresh->getFromDB((int) $ticket->getID())) {
            return;
        }

        $tickets_id = (int) $fresh->getID();
        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            if ((string) ($fresh->fields[$date_field] ?? '') === '' || self::hasEvents($tickets_id, $type)) {
                continue;
            }
            self::logEvent($tickets_id, $type, self::EV_APPLIED, [
                'slas_id'  => (int) $fresh->fields[$sla_field],
                'deadline' => (string) $fresh->fields[$date_field],
                'date'     => (string) $fresh->fields['date'],
            ]);
        }

        // Nasceu atendido (aberto por técnico, ou atribuído na abertura): o "cumprido"
        // vem depois do "aplicado" e uma vez só (o ITEM_UPDATE da abertura não registra).
        if ($fresh->isAlreadyTakenIntoAccount() && !self::hasEvents($tickets_id, SLM::TTO, [self::EV_MET, self::EV_MET_LATE])) {
            self::logMet($fresh, SLM::TTO);
        }

        // GLPI 11: OLAs com que o chamado nasceu, do grupo que o recebeu.
        if (!Compat::multipleOlas()) {
            $record = self::getRecord($tickets_id);
            $groups = self::assignedGroups($tickets_id);
            $gid    = (int) ($record['groups_id'] ?? 0) ?: ($groups[0] ?? 0);
            foreach ([SLM::TTO, SLM::TTR] as $type) {
                [$date_field, $ola_field, $begin_field] = self::olaFields($type);
                if ((int) ($fresh->fields[$ola_field] ?? 0) > 0) {
                    self::logEvent($tickets_id, $type, self::EV_OLA_START, [
                        'slas_id'   => (int) $fresh->fields[$ola_field],
                        'deadline'  => (string) ($fresh->fields[$date_field] ?? ''),
                        'groups_id' => $gid,
                        'date'      => (string) ($fresh->fields[$begin_field] ?: $fresh->fields['date']),
                    ]);
                }
            }
        }
    }

    /** PRE_ITEM_ADD de SlaLevel_Ticket: nível de escalonamento agendado a partir do início registrado, não da abertura. */
    public static function onLevelPreAdd(SlaLevel_Ticket $level_ticket): void
    {
        if (!self::isEnabled() || !is_array($level_ticket->input)) {
            return;
        }

        $tickets_id = (int) ($level_ticket->input['tickets_id'] ?? 0);
        $levels_id  = (int) ($level_ticket->input['slalevels_id'] ?? 0);
        $record     = self::getRecord($tickets_id);
        if ($record === null || empty($record['ttr_begin']) || $levels_id <= 0) {
            return;
        }

        $ticket = new Ticket();
        $level  = new SlaLevel();
        if (!$ticket->getFromDB($tickets_id) || !$level->getFromDB($levels_id)) {
            return;
        }

        $sla = self::loadSla($ticket, (int) $level->fields['slas_id']);
        if ($sla === null) {
            return;
        }

        $waiting = max(0, (int) $ticket->fields['sla_waiting_duration'] - (int) $record['ttr_offset']);
        $date    = $sla->computeExecutionDate($record['ttr_begin'], $levels_id, $waiting);
        if ($date !== null) {
            $level_ticket->input['date'] = $date;
        }
    }

    public static function onTicketPurged(Ticket $ticket): void
    {
        self::deleteRecord((int) $ticket->getID());
        self::deleteEvents((int) $ticket->getID());
    }

    // ------------------------------------------------------------------
    // Domínio
    // ------------------------------------------------------------------

    /**
     * Grupo técnico atribuído ao chamado.
     *
     * - Na ABERTURA: o SLA vem das regras de negócio (ou de quem abriu); o SLA fixo
     *   do grupo só preenche um prazo que ficou sem SLA. Conta da data do chamado.
     * - No ESCALONAMENTO (grupo atribuído a um chamado existente): o prazo SEMPRE
     *   reinicia a partir de agora (decisão do usuário). O SLA usado é, nesta ordem:
     *   o que as regras de negócio acabaram de definir; senão o SLA fixo do grupo;
     *   senão o mesmo SLA que já estava. As regras rodam no prepareInputForUpdate,
     *   ANTES deste hook: o SLA delas já está no banco, e a comparação com o último
     *   SLA da linha do tempo diz se ele mudou nesta atualização.
     */
    public static function handleAssignment(int $tickets_id, int $groups_id): bool
    {
        global $DB;

        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return false;
        }
        $status = (int) $ticket->fields['status'];
        $now    = (string) $_SESSION['glpi_currenttime'];
        $is_new = (string) ($ticket->fields['date_creation'] ?? '') === $now;
        $record = self::getRecord($tickets_id) ?? [];
        $change = self::pendingChange($tickets_id);

        // Como o grupo entrou: abertura, escalonamento (o responsável saiu) ou apoio.
        if ($is_new) {
            $kind = self::KIND_OPENING;
        } elseif ($change !== null && in_array($groups_id, $change['groups'], true)) {
            // Vários grupos na mesma atualização: só o primeiro escalona, os demais apoiam.
            $kind = $change['done'] ? self::KIND_SUPPORT : $change['kind'];
        } else {
            // Vínculo direto do grupo, sem atualização do chamado.
            $responsible = (int) ($record['groups_id'] ?? 0);
            $others      = array_values(array_diff(self::assignedGroups($tickets_id), [$groups_id]));
            if ((self::$escalationDone[$tickets_id] ?? '') === $now) {
                $kind = self::KIND_SUPPORT;
            } elseif ($responsible > 0 ? in_array($responsible, $others, true) : $others !== []) {
                $kind = self::KIND_SUPPORT;
            } else {
                $kind = self::KIND_ESCALATION;
            }
        }

        self::logEvent($tickets_id, SLM::TTR, self::EV_GROUP_IN, [
            'groups_id' => $groups_id,
            'origin'    => $kind,
            'date'      => $is_new ? (string) $ticket->fields['date'] : $now,
        ]);

        if (in_array($status, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), false)) {
            return false;
        }
        // Somatória (GLPI 12): o grupo voltou — retoma os OLAs dele que a saída interrompeu.
        if (!$is_new && self::isSumEnabled() && Compat::multipleOlas()) {
            self::resumeGroupOlas($ticket, $groups_id);
        }
        if ($kind === self::KIND_SUPPORT) {
            // Apoio: o SLA do cliente segue contando e o responsável não muda.
            return false;
        }
        if ($kind === self::KIND_ESCALATION) {
            if ($change !== null) {
                self::$pendingChange[$tickets_id]['done'] = true;
            }
            self::$escalationDone[$tickets_id] = $now;

            // Somatória: o responsável que sai guarda o tempo que usou do prazo do cliente.
            $leaving = (int) ($record['groups_id'] ?? 0);
            if (self::isSumEnabled() && $leaving > 0 && $leaving !== $groups_id) {
                self::pauseResponsible($ticket, $record, (int) ($change['previous'][SLM::TTR]['slas_id'] ?? $ticket->fields['slas_id_ttr']));
            }
        }

        $config  = GroupSla::getForGroup($groups_id);
        $fields  = [];
        $applied = [];
        $logs    = [];
        $tto_begin = $record['tto_begin'] ?? null;
        $ttr_begin = $record['ttr_begin'] ?? null;
        $offset    = (int) ($record['ttr_offset'] ?? 0);
        $ttr_sla   = null;

        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            $current = (int) ($ticket->fields[$sla_field] ?? 0);
            $config_id = $type === SLM::TTO ? $config['slas_id_tto'] : $config['slas_id_ttr'];
            if ($config_id > 0 && !self::isSlaVisibleFor($ticket, $config_id)) {
                $config_id = 0;
            }

            if ($is_new) {
                // Regra/quem abriu já definiu: prevalece (o core conta da abertura).
                if ($current > 0 || $config_id <= 0) {
                    continue;
                }
                $target = $config_id;
                $origin = self::ORIGIN_GROUP;
                $base   = (string) $ticket->fields['date'];
            } else {
                if ($type === SLM::TTO && $ticket->isAlreadyTakenIntoAccount()) {
                    $tto_pending = $change['previous'][$type] ?? null;
                    if ($tto_pending !== null && $current !== (int) $tto_pending['slas_id']) {
                        self::logEvent($tickets_id, $type, self::EV_CHANGED, [
                            'slas_id'     => $current,
                            'old_slas_id' => (int) $tto_pending['slas_id'],
                            'deadline'    => (string) ($ticket->fields[$date_field] ?? ''),
                        ]);
                    }
                    continue;
                }
                // SLA anterior: o de antes das regras desta atualização (PRE_ITEM_UPDATE),
                // senão o último da linha do tempo (vínculo de grupo direto).
                $pending = $change['previous'][$type] ?? null;
                $last    = $pending ?? self::lastSlaEvent($tickets_id, $type);
                $rule_changed = $current > 0 && $last !== null && $current !== (int) $last['slas_id'];
                if ($rule_changed) {
                    $target = $current;
                    $origin = self::ORIGIN_RULE;
                } elseif ($config_id > 0) {
                    $target = $config_id;
                    $origin = self::ORIGIN_GROUP;
                } elseif ($current > 0) {
                    $target = $current;
                    $origin = self::ORIGIN_RESTART;
                } else {
                    continue;
                }
                $base = $now;

                // O prazo anterior já tinha estourado? Fica na linha do tempo.
                // Prazo vigente antes do escalonamento: o que a regra acabou de substituir
                // (guardado no PRE_ITEM_UPDATE) ou, sem troca por regra, o do próprio chamado
                // (já inclui extensões por pendência, que não geram evento de "aplicado").
                $previous = clone $ticket;
                if ($pending !== null) {
                    $previous->fields[$sla_field]  = (int) $pending['slas_id'];
                    $previous->fields[$date_field] = (string) $pending['deadline'];
                }
                self::logBreachIfOverdue($previous, $type);
            }

            $sla = self::loadSla($ticket, $target);
            if ($sla === null) {
                continue;
            }

            // Somatória: o grupo já foi responsável antes? Continua de onde parou (o prazo
            // conta a partir de um início recuado pelo tempo útil que ele já tinha usado).
            $carried = 0;
            if (!$is_new && $type === SLM::TTR && self::isSumEnabled()) {
                $carried = self::slaUsedBy($tickets_id, $groups_id);
                if ($carried > 0) {
                    $base = self::virtualStart($sla, $now, $carried);
                }
            }

            $deadline = $sla->computeDate($base, 0);
            $fields[$sla_field]  = $target;
            $fields[$date_field] = $deadline;
            if ($type === SLM::TTO) {
                $tto_begin = $base;
                $applied[] = sprintf(__('time to own "%s"', 'pellissariplus'), $sla->fields['name']);
            } else {
                $ttr_sla = $sla;
                $fields['sla_waiting_duration'] = 0;
                $fields['slalevels_id_ttr']     = (int) SlaLevel::getFirstSlaLevel($target);
                $ttr_begin = $base;
                // Escalonado durante Pendente: na retomada o core somará a pausa
                // inteira; a parte anterior ao escalonamento não conta para o novo prazo.
                $offset = ($status === CommonITILObject::WAITING && !empty($ticket->fields['begin_waiting_date']))
                    ? (int) $sla->getActiveTimeBetween($ticket->fields['begin_waiting_date'], $is_new ? $base : $now)
                    : 0;
                $applied[] = sprintf(__('time to resolve "%s"', 'pellissariplus'), $sla->fields['name'])
                    . ($carried > 0 ? ' ' . sprintf(__('(continuing: %s already used)', 'pellissariplus'), \Html::timestampToString($carried, false)) : '');
            }

            $logs[] = [$type, $is_new ? self::EV_APPLIED : self::EV_ESCALATED, [
                'slas_id'     => $target,
                'old_slas_id' => $is_new ? 0 : (int) ($last['slas_id'] ?? $current),
                'groups_id'   => $groups_id,
                'deadline'    => (string) $deadline,
                'date'        => $is_new ? $base : $now,
                'origin'      => $is_new ? self::ORIGIN_GROUP : $origin,
                'duration'    => $carried,
            ]];
        }

        // Mesmo sem SLA para aplicar, o painel mostra o grupo responsável.
        if ($fields === []) {
            if ($is_new || $record !== []) {
                // Vários grupos na abertura: o primeiro é o responsável.
                $responsible = $is_new && (int) ($record['groups_id'] ?? 0) > 0 ? (int) $record['groups_id'] : $groups_id;
                self::saveRecord($tickets_id, ['groups_id' => $responsible] + $record + ['ttr_offset' => $offset]);
            }
            return false;
        }

        $DB->update(Ticket::getTable(), $fields, ['id' => $tickets_id]);
        foreach ($logs as [$type, $event, $extra]) {
            self::logEvent($tickets_id, $type, $event, $extra);
        }

        self::saveRecord($tickets_id, [
            'groups_id'  => $groups_id,
            'tto_begin'  => $tto_begin,
            'ttr_begin'  => $ttr_begin,
            'ttr_offset' => $offset,
        ]);

        if ($ttr_sla !== null) {
            self::replanLevels($tickets_id);
        }

        $group = new Group();
        $group_name = $group->getFromDB($groups_id) ? (string) $group->fields['name'] : '#' . $groups_id;
        Log::history($tickets_id, Ticket::class, [0, '', sprintf(
            __('SLA of group %1$s applied: %2$s, counted from %3$s', 'pellissariplus'),
            $group_name,
            implode(', ', $applied),
            \Html::convDateTime($is_new ? (string) $ticket->fields['date'] : $now)
        )], 0, Log::HISTORY_LOG_SIMPLE_MESSAGE);

        return true;
    }

    /** @return array<int, int> grupos técnicos atribuídos ao chamado agora */
    public static function assignedGroups(int $tickets_id): array
    {
        global $DB;

        $groups = [];
        foreach (
            $DB->request([
                'SELECT' => ['groups_id'],
                'FROM'   => Group_Ticket::getTable(),
                'WHERE'  => ['tickets_id' => $tickets_id, 'type' => CommonITILActor::ASSIGN],
                'ORDER'  => 'id',
            ]) as $row
        ) {
            $groups[] = (int) $row['groups_id'];
        }
        return $groups;
    }

    /** @return array<int, string> groups_id => data da última entrada no chamado */
    private static function groupJoinDates(int $tickets_id): array
    {
        global $DB;

        $dates = [];
        foreach (
            $DB->request([
                'SELECT' => ['groups_id', 'date'],
                'FROM'   => self::TABLE_EVENTS,
                'WHERE'  => ['tickets_id' => $tickets_id, 'event' => self::EV_GROUP_IN],
                'ORDER'  => ['date', 'id'],
            ]) as $row
        ) {
            $dates[(int) $row['groups_id']] = (string) $row['date'];
        }
        return $dates;
    }

    // ------------------------------------------------------------------
    // Somatória de SLA
    // ------------------------------------------------------------------

    /**
     * O grupo responsável deixou de ser (escalonamento ou saída): grava quanto do prazo
     * de solução do cliente ele usou. Como o início do prazo dele já é recuado pelo que
     * usou em passagens anteriores, o valor gravado é o total acumulado.
     *
     * @param array{groups_id?: int, ttr_begin?: ?string, ttr_offset?: int} $record
     */
    private static function pauseResponsible(Ticket $ticket, array $record, int $slas_id): void
    {
        $tickets_id = (int) $ticket->getID();
        $gid        = (int) ($record['groups_id'] ?? 0);
        $begin      = (string) ($record['ttr_begin'] ?? '');
        $closed     = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        if (
            $gid <= 0 || $begin === '' || $slas_id <= 0
            || in_array((int) $ticket->fields['status'], $closed, false)
            || self::slaPausedSinceJoin($tickets_id, $gid)
        ) {
            return;
        }

        // Em Pendente, a pausa em curso não é tempo do grupo.
        $end = (string) $_SESSION['glpi_currenttime'];
        if ((int) $ticket->fields['status'] === CommonITILObject::WAITING && !empty($ticket->fields['begin_waiting_date'])) {
            $end = max((string) $ticket->fields['begin_waiting_date'], $begin);
        }
        $sla    = self::loadSla($ticket, $slas_id);
        $active = $end > $begin
            ? ($sla !== null ? (int) $sla->getActiveTimeBetween($begin, $end) : strtotime($end) - strtotime($begin))
            : 0;
        $paused = max(0, (int) $ticket->fields['sla_waiting_duration'] - (int) ($record['ttr_offset'] ?? 0));

        self::logEvent($tickets_id, SLM::TTR, self::EV_SLA_PAUSED, [
            'slas_id'   => $slas_id,
            'groups_id' => $gid,
            'duration'  => max(0, $active - $paused),
            'deadline'  => (string) ($ticket->fields['time_to_resolve'] ?? ''),
        ]);
    }

    /** A pausa do grupo já foi gravada desde a última entrada dele? (evita duplicar na mesma troca) */
    private static function slaPausedSinceJoin(int $tickets_id, int $groups_id): bool
    {
        global $DB;

        $last = static fn (string $event): int => (int) ($DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => ['tickets_id' => $tickets_id, 'groups_id' => $groups_id, 'event' => $event],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current()['id'] ?? 0);

        $paused = $last(self::EV_SLA_PAUSED);
        return $paused > 0 && $paused > $last(self::EV_GROUP_IN);
    }

    /** Tempo útil do prazo do cliente que o grupo já usou (acumulado), 0 se nunca foi responsável. */
    public static function slaUsedBy(int $tickets_id, int $groups_id): int
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['duration'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => ['tickets_id' => $tickets_id, 'groups_id' => $groups_id, 'event' => self::EV_SLA_PAUSED],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        return (int) ($row['duration'] ?? 0);
    }

    /** O grupo saiu do chamado nesse instante (± tolerância)? */
    public static function groupLeftAt(int $tickets_id, int $groups_id, string $date): bool
    {
        global $DB;

        $t = strtotime($date);
        if ($t === false) {
            return false;
        }
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => [
                'tickets_id' => $tickets_id,
                'groups_id'  => $groups_id,
                'event'      => self::EV_GROUP_OUT,
                ['date' => ['>=', date('Y-m-d H:i:s', $t - self::EXIT_TOLERANCE)]],
                ['date' => ['<=', date('Y-m-d H:i:s', $t + self::EXIT_TOLERANCE)]],
            ],
        ])->current();
        return (int) ($row['cpt'] ?? 0) > 0;
    }

    /** OLA carregado com o calendário que o core usaria para este chamado. */
    public static function loadOla(Ticket $ticket, int $olas_id): ?\OLA
    {
        $ola = new \OLA();
        if ($olas_id <= 0 || !$ola->getFromDB($olas_id)) {
            return null;
        }
        $ola->setTicketCalendar(Entity::getUsedConfig('calendars_strategy', (int) $ticket->fields['entities_id'], 'calendars_id', 0));
        return $ola;
    }

    /**
     * ITEM_ADD de Item_Ola (GLPI 12): OLA novo de um grupo que volta ao chamado. Se o
     * OLA anterior do grupo (mesmo prazo) terminou porque o grupo saiu, o novo continua
     * de onde aquele parou. O core recalcula o prazo sempre a partir de start_time, então
     * o início é recuado pelo tempo já usado.
     */
    public static function onOlaAdded(\CommonDBTM $item): void
    {
        global $DB;

        if (!self::isSumEnabled() || !Compat::multipleOlas() || (string) ($item->fields['itemtype'] ?? '') !== Ticket::class) {
            return;
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB((int) $item->fields['items_id'])) {
            return;
        }
        $ola = self::loadOla($ticket, (int) $item->fields['olas_id']);
        $gid = (int) ($ola?->fields['groups_id'] ?? 0);
        if ($ola === null || $gid <= 0) {
            return;
        }

        $type = (int) $item->fields['ola_type'];
        $used = self::olaUsedByMulti($ticket, $gid, $type, (int) $item->getID(), (int) $item->fields['olas_id']);
        if ($used <= 0) {
            return;
        }

        $start  = (string) $item->fields['start_time'];
        $vstart = self::virtualStart($ola, $start, $used);
        $due    = (string) $ola->computeDate($vstart, (int) ($item->fields['waiting_time'] ?? 0));
        $DB->update('glpi_items_olas', ['start_time' => $vstart, 'due_time' => $due], ['id' => (int) $item->getID()]);
        $item->fields['start_time'] = $vstart;
        $item->fields['due_time']   = $due;

        self::logEvent((int) $ticket->getID(), $type, self::EV_OLA_CARRY, [
            'slas_id'     => (int) $item->fields['olas_id'],
            'old_slas_id' => (int) $item->getID(),
            'groups_id'   => $gid,
            'duration'    => $used,
            'deadline'    => $due,
            'date'        => $start,
        ]);
    }

    /**
     * GLPI 12: o grupo voltou ao chamado. O core não associa de novo um OLA que o chamado
     * já teve (mesmo encerrado), então o OLA que foi interrompido pela saída do grupo
     * ganha uma nova contagem aqui; onOlaAdded() a faz continuar de onde parou.
     */
    private static function resumeGroupOlas(Ticket $ticket, int $groups_id): void
    {
        global $DB;

        $tickets_id = (int) $ticket->getID();
        // Última contagem de cada OLA do grupo (um grupo pode ter vários: o do grupo, o da categoria...).
        $last = [];
        foreach (
            $DB->request([
                'SELECT'     => ['io.id', 'io.olas_id', 'io.ola_type', 'io.end_time'],
                'FROM'       => 'glpi_items_olas AS io',
                'INNER JOIN' => ['glpi_olas AS o' => ['ON' => ['io' => 'olas_id', 'o' => 'id']]],
                'WHERE'      => ['io.itemtype' => Ticket::class, 'io.items_id' => $tickets_id, 'o.groups_id' => $groups_id],
                'ORDER'      => ['io.id ASC'],
            ]) as $row
        ) {
            $last[(int) $row['olas_id']] = $row;
        }

        $now = (string) $_SESSION['glpi_currenttime'];
        foreach ($last as $olas_id => $row) {
            // Ainda aberto, ou cumprido (não interrompido pela saída): nada a retomar.
            if ($row['end_time'] === null || !self::groupLeftAt($tickets_id, $groups_id, (string) $row['end_time'])) {
                continue;
            }
            (new \Item_Ola())->add([
                'items_id'      => $tickets_id,
                'itemtype'      => Ticket::class,
                'olas_id'       => $olas_id,
                'ola_type'      => (int) $row['ola_type'],
                'start_time'    => $now,
                'waiting_start' => (int) $ticket->fields['status'] === CommonITILObject::WAITING ? $now : null,
            ]);
        }
    }

    /** GLPI 12: tempo que o grupo já usou do prazo (último OLA dele encerrado pela saída do grupo). */
    private static function olaUsedByMulti(Ticket $ticket, int $groups_id, int $type, int $exclude, int $olas_id = 0): int
    {
        global $DB;

        // A contagem anterior do mesmo OLA; sem ela (a regra trocou o OLA do grupo), a do mesmo prazo.
        $find = static fn (array $extra) => $DB->request([
            'SELECT'     => ['io.*'],
            'FROM'       => 'glpi_items_olas AS io',
            'INNER JOIN' => ['glpi_olas AS o' => ['ON' => ['io' => 'olas_id', 'o' => 'id']]],
            'WHERE'      => [
                'io.itemtype'  => Ticket::class,
                'io.items_id'  => (int) $ticket->getID(),
                'io.ola_type'  => $type,
                'o.groups_id'  => $groups_id,
                'NOT'          => ['io.end_time' => null],
                'io.id'        => ['<>', $exclude],
            ] + $extra,
            'ORDER'      => ['io.end_time DESC', 'io.id DESC'],
            'LIMIT'      => 1,
        ])->current();
        $row = ($olas_id > 0 ? $find(['io.olas_id' => $olas_id]) : null) ?: $find([]);

        // Cumprido (o grupo agiu) não continua: só o OLA interrompido pela saída do grupo.
        if (!$row || !self::groupLeftAt((int) $ticket->getID(), $groups_id, (string) $row['end_time'])) {
            return 0;
        }
        $ola    = self::loadOla($ticket, (int) $row['olas_id']);
        $start  = (string) $row['start_time'];
        $end    = (string) $row['end_time'];
        $active = static fn (string $a, string $b): int => $b > $a
            ? ($ola !== null ? (int) $ola->getActiveTimeBetween($a, $b) : strtotime($b) - strtotime($a))
            : 0;
        $waiting = (int) $row['waiting_time'] + (!empty($row['waiting_start']) ? $active((string) $row['waiting_start'], $end) : 0);
        return max(0, $active($start, $end) - $waiting);
    }

    /**
     * GLPI 11: tempo que o grupo já usou do prazo, pelo histórico de OLAs do plugin. A
     * última passagem do OLA do grupo conta até ele sair (ou até o OLA ser trocado).
     * OLA de atendimento cumprido não continua.
     */
    private static function olaUsedBySingle(Ticket $ticket, int $groups_id, int $type): int
    {
        $tickets_id = (int) $ticket->getID();
        $outs       = [];
        $last       = null;
        $cur        = null;
        $events     = self::getEventsOf($tickets_id, [self::EV_OLA_START, self::EV_OLA_END, self::EV_OLA_MET, self::EV_GROUP_OUT]);
        foreach ($events as $ev) {
            if ($ev['event'] === self::EV_GROUP_OUT) {
                if ((int) $ev['groups_id'] === $groups_id) {
                    $outs[] = (string) $ev['date'];
                }
                continue;
            }
            if ((int) $ev['sla_type'] !== $type) {
                continue;
            }
            if ($ev['event'] === self::EV_OLA_START) {
                $cur = ['gid' => (int) $ev['groups_id'], 'olas_id' => (int) $ev['slas_id'], 'start' => (string) $ev['date'], 'carried' => (int) $ev['duration'], 'met' => false];
            } elseif ($cur !== null && $ev['event'] === self::EV_OLA_MET) {
                $cur['met'] = true;
            } elseif ($cur !== null && $ev['event'] === self::EV_OLA_END && (int) $ev['slas_id'] === $cur['olas_id']) {
                if ($cur['gid'] === $groups_id) {
                    $last = $cur + ['end' => (string) $ev['date']];
                }
                $cur = null;
            }
        }
        if ($last === null || $last['met']) {
            return 0;
        }

        $end = $last['end'];
        foreach ($outs as $out) {
            if ($out >= $last['start'] && $out < $end) {
                $end = $out;
                break;
            }
        }
        $ola    = self::loadOla($ticket, $last['olas_id']);
        $active = $end > $last['start']
            ? ($ola !== null ? (int) $ola->getActiveTimeBetween($last['start'], $end) : strtotime($end) - strtotime($last['start']))
            : 0;
        return $last['carried'] + $active;
    }

    /**
     * Campos do OLA de um prazo no chamado do GLPI 11.
     *
     * @return array{0: string, 1: string, 2: string} prazo, OLA, início
     */
    public static function olaFields(int $type): array
    {
        return $type === SLM::TTO
            ? ['internal_time_to_own', 'olas_id_tto', 'ola_tto_begin_date']
            : ['internal_time_to_resolve', 'olas_id_ttr', 'ola_ttr_begin_date'];
    }

    /**
     * GLPI 11 guarda um OLA por prazo no chamado e o sobrescreve quando a regra do
     * grupo novo define outro. Aqui fica o histórico: início/fim de cada OLA, o grupo
     * dono, e o "atendimento" do OLA quando alguém do grupo mexe no chamado (mesma
     * regra do GLPI 12 para o fim do OLA de atendimento).
     *
     * @param array<int, string>   $updates
     * @param array<string, mixed> $old
     * @param array<string, mixed>|null $change
     */
    private static function trackSingleOlas(Ticket $ticket, array $updates, array $old, ?array $change): void
    {
        global $DB;

        $tickets_id = (int) $ticket->getID();
        $now        = (string) $_SESSION['glpi_currenttime'];
        $record     = self::getRecord($tickets_id);

        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $ola_field, $begin_field] = self::olaFields($type);
            $changed   = in_array($ola_field, $updates, true);
            // Mesmo OLA reaplicado por regra: o core reinicia a contagem (novo início).
            $restarted = !$changed && in_array($begin_field, $updates, true) && !empty($old[$begin_field]);
            if (!$changed && !$restarted) {
                continue;
            }
            $new_id = (int) ($ticket->fields[$ola_field] ?? 0);
            $old_id = $changed ? (int) ($old[$ola_field] ?? 0) : $new_id;
            $start  = self::lastOlaStart($tickets_id, $type);
            $owner  = (int) ($start['groups_id'] ?? $record['groups_id'] ?? 0);
            if ($old_id > 0) {
                $begin = (string) ($old[$begin_field] ?? $start['date'] ?? '');
                self::logEvent($tickets_id, $type, self::EV_OLA_END, [
                    'slas_id'     => $old_id,
                    'old_slas_id' => $new_id,
                    'groups_id'   => $owner,
                    'deadline'    => (string) ($old[$date_field] ?? ''),
                    'duration'    => $begin !== '' ? max(0, strtotime($now) - strtotime($begin)) : 0,
                    'origin'      => $restarted ? 'restarted' : 'replaced',
                ]);
            }
            if ($new_id > 0) {
                // Reinício: o dono continua o mesmo; OLA novo: é do grupo que acabou de entrar.
                $new_owner = $restarted ? $owner : (int) ($change['groups'][0] ?? $record['groups_id'] ?? 0);
                $begin     = (string) ($ticket->fields[$begin_field] ?: $now);
                $deadline  = (string) ($ticket->fields[$date_field] ?? '');

                // Somatória: o grupo já tinha usado parte desse prazo? Continua de onde parou.
                $carried = $new_owner > 0 && self::isSumEnabled() ? self::olaUsedBySingle($ticket, $new_owner, $type) : 0;
                $ola     = $carried > 0 ? self::loadOla($ticket, $new_id) : null;
                if ($ola !== null) {
                    $vstart   = self::virtualStart($ola, $begin, $carried);
                    $deadline = (string) $ola->computeDate($vstart, (int) ($ticket->fields['ola_waiting_duration'] ?? 0));
                    $DB->update(Ticket::getTable(), [$begin_field => $vstart, $date_field => $deadline], ['id' => $tickets_id]);
                    $ticket->fields[$begin_field] = $vstart;
                    $ticket->fields[$date_field]  = $deadline;
                } else {
                    $carried = 0;
                }

                self::logEvent($tickets_id, $type, self::EV_OLA_START, [
                    'slas_id'   => $new_id,
                    'groups_id' => $new_owner,
                    'deadline'  => $deadline,
                    'date'      => $begin,
                    'origin'    => $restarted ? 'restarted' : '',
                    'duration'  => $carried,
                ]);
            }
        }

        self::checkSingleOlaOwned($ticket);
    }

    /**
     * ITEM_ADD de acompanhamento/tarefa do chamado (GLPI 11): o core grava a data de
     * modificação direto no banco (sem ITEM_UPDATE), então a ação do grupo é vista aqui.
     */
    public static function onTicketActivity(\CommonDBTM $item): void
    {
        if (!self::isEnabled() || Compat::multipleOlas()) {
            return;
        }
        $tickets_id = $item instanceof \ITILFollowup
            ? ((string) ($item->fields['itemtype'] ?? '') === Ticket::class ? (int) $item->fields['items_id'] : 0)
            : (int) ($item->fields['tickets_id'] ?? 0);
        $ticket = new Ticket();
        if ($tickets_id > 0 && $ticket->getFromDB($tickets_id)) {
            self::checkSingleOlaOwned($ticket);
        }
    }

    /** GLPI 11: OLA de atendimento cumprido quando alguém do grupo dono mexe no chamado. */
    private static function checkSingleOlaOwned(Ticket $ticket): void
    {
        $tickets_id = (int) $ticket->getID();
        $tto = (int) ($ticket->fields['olas_id_tto'] ?? 0);
        if ($tto <= 0) {
            return;
        }
        $start = self::lastOlaStart($tickets_id, SLM::TTO);
        if (
            $start === null || (int) $start['slas_id'] !== $tto || (int) $start['groups_id'] <= 0
            || !in_array((int) $start['groups_id'], array_map('intval', (array) ($_SESSION['glpigroups'] ?? [])), true)
            || self::olaMetSince($tickets_id, $tto, (string) $start['date'])
        ) {
            return;
        }
        self::logEvent($tickets_id, SLM::TTO, self::EV_OLA_MET, [
            'slas_id'   => $tto,
            'groups_id' => (int) $start['groups_id'],
            'deadline'  => (string) ($ticket->fields['internal_time_to_own'] ?? ''),
        ]);
    }

    /** O OLA de atendimento já foi cumprido desde o início dele? */
    private static function olaMetSince(int $tickets_id, int $olas_id, string $since): bool
    {
        global $DB;

        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => [
                'tickets_id' => $tickets_id,
                'sla_type'   => SLM::TTO,
                'event'      => self::EV_OLA_MET,
                'slas_id'    => $olas_id,
                'date'       => ['>=', $since],
                // o "cumprido" da instância anterior pode ter o mesmo segundo do novo início
                'id'         => ['>', self::lastOlaStartId($tickets_id)],
            ],
        ])->current();
        return (int) ($row['cpt'] ?? 0) > 0;
    }

    private static function lastOlaStartId(int $tickets_id): int
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => ['tickets_id' => $tickets_id, 'sla_type' => SLM::TTO, 'event' => self::EV_OLA_START],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        return (int) ($row['id'] ?? 0);
    }

    /** @return array{slas_id: int, groups_id: int, date: string}|null */
    private static function lastOlaStart(int $tickets_id, int $type): ?array
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['slas_id', 'groups_id', 'date'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => ['tickets_id' => $tickets_id, 'sla_type' => $type, 'event' => self::EV_OLA_START],
            'ORDER'  => ['date DESC', 'id DESC'],
            'LIMIT'  => 1,
        ])->current();
        return $row ? ['slas_id' => (int) $row['slas_id'], 'groups_id' => (int) $row['groups_id'], 'date' => (string) $row['date']] : null;
    }

    /**
     * Eventos de grupo/OLA do chamado em ordem cronológica (painel de atendimento).
     *
     * @param array<int, string> $events
     * @return array<int, array<string, mixed>>
     */
    public static function getEventsOf(int $tickets_id, array $events): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_EVENTS)) {
            return [];
        }
        $rows = [];
        foreach (
            $DB->request([
                'FROM'  => self::TABLE_EVENTS,
                'WHERE' => ['tickets_id' => $tickets_id, 'event' => $events],
                'ORDER' => ['date', 'id'],
            ]) as $row
        ) {
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Último SLA conhecido de um prazo na linha do tempo (aplicado/escalonado/alterado).
     *
     * @return array{slas_id: int, deadline: string}|null
     */
    private static function lastSlaEvent(int $tickets_id, int $type): ?array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_EVENTS)) {
            return null;
        }
        $row = $DB->request([
            'SELECT' => ['slas_id', 'deadline'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => [
                'tickets_id' => $tickets_id,
                'sla_type'   => $type,
                'event'      => [self::EV_APPLIED, self::EV_ESCALATED, self::EV_CHANGED],
            ],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();

        return $row ? ['slas_id' => (int) $row['slas_id'], 'deadline' => (string) ($row['deadline'] ?? '')] : null;
    }

    /** Recalcula o prazo de solução a partir do início registrado + pausas posteriores a ele. */
    public static function recomputeTtr(int $tickets_id): void
    {
        global $DB;

        $record = self::getRecord($tickets_id);
        $ticket = new Ticket();
        if ($record === null || empty($record['ttr_begin']) || !$ticket->getFromDB($tickets_id)) {
            return;
        }

        $sla = self::loadSla($ticket, (int) $ticket->fields['slas_id_ttr']);
        if ($sla === null) {
            return;
        }

        $waiting = max(0, (int) $ticket->fields['sla_waiting_duration'] - (int) $record['ttr_offset']);
        $DB->update(Ticket::getTable(), [
            'time_to_resolve'      => $sla->computeDate($record['ttr_begin'], $waiting),
            'sla_waiting_duration' => $waiting,
        ], ['id' => $tickets_id]);

        if ((int) $record['ttr_offset'] !== 0) {
            self::saveRecord($tickets_id, ['ttr_offset' => 0] + $record);
        }

        self::replanLevels($tickets_id);
    }

    /** Refaz o agendamento do nível de escalonamento atual (a data é corrigida em onLevelPreAdd). */
    private static function replanLevels(int $tickets_id): void
    {
        global $DB;

        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return;
        }

        $DB->delete(SlaLevel_Ticket::getTable(), ['tickets_id' => $tickets_id]);

        $levels_id = (int) $ticket->fields['slalevels_id_ttr'];
        $status    = (int) $ticket->fields['status'];
        if ($levels_id <= 0 || in_array($status, Ticket::getReopenableStatusArray(), false) || $status === CommonITILObject::WAITING) {
            return;
        }

        (new SlaLevel_Ticket())->add([
            'tickets_id'   => $tickets_id,
            'slalevels_id' => $levels_id,
        ]);
    }

    /** O SLA é visível na entidade do chamado (mesma entidade, ou recursivo de uma entidade ascendente)? */
    private static function isSlaVisibleFor(Ticket $ticket, int $slas_id): bool
    {
        $sla = new SLA();
        if (!$sla->getFromDB($slas_id)) {
            return false;
        }
        $entity     = (int) $ticket->fields['entities_id'];
        $sla_entity = (int) $sla->fields['entities_id'];

        return $sla_entity === $entity
            || ((int) $sla->fields['is_recursive'] === 1 && in_array($entity, getSonsOf(Entity::getTable(), $sla_entity), false));
    }

    /** SLA carregado com o calendário que o core usaria para este chamado. */
    public static function loadSla(Ticket $ticket, int $slas_id): ?SLA
    {
        if ($slas_id <= 0) {
            return null;
        }
        $sla = new SLA();
        if (!$sla->getFromDB($slas_id)) {
            return null;
        }
        $sla->setTicketCalendar(Entity::getUsedConfig(
            'calendars_strategy',
            (int) $ticket->fields['entities_id'],
            'calendars_id',
            0
        ));
        return $sla;
    }

    // ------------------------------------------------------------------
    // Linha do tempo de SLA
    // ------------------------------------------------------------------

    /**
     * Eventos de SLA gerados por uma atualização do chamado.
     *
     * @param array<int, string>   $updates
     * @param array<string, mixed> $old
     */
    private static function logUpdateEvents(int $tickets_id, array $updates, array $old, bool $escalated = false): void
    {
        $ticket = new Ticket();
        if (!$ticket->getFromDB($tickets_id)) {
            return;
        }

        // SLA trocado à mão ou por regra.
        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            if (!in_array($sla_field, $updates, true) || $escalated) {
                continue;
            }
            $old_id = (int) ($old[$sla_field] ?? 0);
            if ($old_id > 0 && !empty($old[$date_field])) {
                $previous = clone $ticket;
                $previous->fields[$sla_field]  = $old_id;
                $previous->fields[$date_field] = $old[$date_field];
                self::logBreachIfOverdue($previous, $type);
            }
            self::logEvent($tickets_id, $type, $old_id > 0 ? self::EV_CHANGED : self::EV_APPLIED, [
                'slas_id'     => (int) $ticket->fields[$sla_field],
                'old_slas_id' => $old_id,
                'deadline'    => (string) ($ticket->fields[$date_field] ?? ''),
            ]);
        }

        // Atendimento (TTO) registrado. Na abertura (ainda sem "aplicado") quem registra
        // é o onTicketAdded, na ordem certa.
        if (
            in_array('takeintoaccount_delay_stat', $updates, true) && (int) ($old['takeintoaccount_delay_stat'] ?? 0) === 0
            && self::hasEvents($tickets_id, SLM::TTO)
        ) {
            self::logMet($ticket, SLM::TTO);
        }

        if (!in_array('status', $updates, true) || (string) ($ticket->fields['time_to_resolve'] ?? '') === '') {
            return;
        }

        $closed     = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        $old_status = (int) ($old['status'] ?? 0);
        $status     = (int) $ticket->fields['status'];
        $was_closed = in_array($old_status, $closed, false);
        $is_closed  = in_array($status, $closed, false);
        $ttr_extra  = ['slas_id' => (int) $ticket->fields['slas_id_ttr'], 'deadline' => (string) $ticket->fields['time_to_resolve']];

        if ($status === CommonITILObject::WAITING && $old_status !== CommonITILObject::WAITING) {
            self::logEvent($tickets_id, SLM::TTR, self::EV_PAUSED, $ttr_extra);
        } elseif ($old_status === CommonITILObject::WAITING && !$is_closed) {
            // O core não guarda o begin_waiting_date antigo em oldvalues (não vem no
            // input): a pausa é medida a partir do evento "pausado" registrado.
            $since = self::lastEventDate($tickets_id, SLM::TTR, self::EV_PAUSED);
            $ttr_extra['duration'] = $since !== '' ? self::activeBetween($ticket, SLM::TTR, $since, (string) $_SESSION['glpi_currenttime']) : 0;
            self::logEvent($tickets_id, SLM::TTR, self::EV_RESUMED, $ttr_extra);
        }

        if ($is_closed && !$was_closed) {
            self::logMet($ticket, SLM::TTR);
        } elseif ($was_closed && !$is_closed) {
            self::logEvent($tickets_id, SLM::TTR, self::EV_REOPENED, $ttr_extra);
        }
    }

    /** Cumprimento do prazo (no prazo, ou estouro + cumprimento com atraso). */
    private static function logMet(Ticket $ticket, int $type): void
    {
        [$date_field, $sla_field] = SLA::getFieldNames($type);
        $deadline = (string) ($ticket->fields[$date_field] ?? '');
        if ($deadline === '') {
            return;
        }

        $done_at = $type === SLM::TTO
            ? (string) ($ticket->fields['takeintoaccountdate'] ?: $_SESSION['glpi_currenttime'])
            : (string) ($ticket->fields['solvedate'] ?: $ticket->fields['closedate'] ?: $_SESSION['glpi_currenttime']);

        $extra = ['slas_id' => (int) $ticket->fields[$sla_field], 'deadline' => $deadline, 'date' => $done_at];
        if ($done_at > $deadline) {
            self::logBreachIfOverdue($ticket, $type);
            $extra['duration'] = self::activeBetween($ticket, $type, $deadline, $done_at);
            self::logEvent((int) $ticket->getID(), $type, self::EV_MET_LATE, $extra);
        } else {
            self::logEvent((int) $ticket->getID(), $type, self::EV_MET, $extra);
        }
    }

    /** Registra o estouro do prazo atual (na data do prazo), uma única vez por prazo. */
    private static function logBreachIfOverdue(Ticket $ticket, int $type): void
    {
        global $DB;

        [$date_field, $sla_field] = SLA::getFieldNames($type);
        $deadline = (string) ($ticket->fields[$date_field] ?? '');
        if ($deadline === '' || $deadline >= (string) $_SESSION['glpi_currenttime']) {
            return;
        }

        $already = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => ['tickets_id' => (int) $ticket->getID(), 'sla_type' => $type, 'event' => self::EV_BREACHED, 'deadline' => $deadline],
        ])->current();
        if ((int) ($already['cpt'] ?? 0) > 0) {
            return;
        }

        self::logEvent((int) $ticket->getID(), $type, self::EV_BREACHED, [
            'slas_id'  => (int) ($ticket->fields[$sla_field] ?? 0),
            'deadline' => $deadline,
            'date'     => $deadline,
            'users_id' => 0,
        ]);
    }

    /**
     * @param array{slas_id?: int, old_slas_id?: int, groups_id?: int, deadline?: string, date?: string, duration?: int, users_id?: int, origin?: string} $extra
     */
    public static function logEvent(int $tickets_id, int $type, string $event, array $extra = []): void
    {
        global $DB;

        if ($tickets_id <= 0 || !$DB->tableExists(self::TABLE_EVENTS)) {
            return;
        }

        $DB->insert(self::TABLE_EVENTS, [
            'tickets_id'  => $tickets_id,
            'sla_type'    => $type,
            'event'       => $event,
            'slas_id'     => (int) ($extra['slas_id'] ?? 0),
            'old_slas_id' => (int) ($extra['old_slas_id'] ?? 0),
            'groups_id'   => (int) ($extra['groups_id'] ?? 0),
            'deadline'    => ($extra['deadline'] ?? '') !== '' ? $extra['deadline'] : null,
            'duration'    => max(0, (int) ($extra['duration'] ?? 0)),
            'origin'      => substr((string) ($extra['origin'] ?? ''), 0, 16),
            'users_id'    => (int) ($extra['users_id'] ?? \Session::getLoginUserID()),
            'date'        => $extra['date'] ?? $_SESSION['glpi_currenttime'],
        ]);
    }

    private static function lastEventDate(int $tickets_id, int $type, string $event): string
    {
        global $DB;

        $row = $DB->request([
            'SELECT' => ['date'],
            'FROM'   => self::TABLE_EVENTS,
            'WHERE'  => ['tickets_id' => $tickets_id, 'sla_type' => $type, 'event' => $event],
            'ORDER'  => ['date DESC', 'id DESC'],
            'LIMIT'  => 1,
        ])->current();
        return (string) ($row['date'] ?? '');
    }

    /** @param array<int, string> $events padrão: eventos que definem o SLA do prazo */
    private static function hasEvents(int $tickets_id, int $type, array $events = self::SLA_EVENTS): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_EVENTS)) {
            return false;
        }
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => ['tickets_id' => $tickets_id, 'sla_type' => $type, 'event' => $events],
        ])->current();
        return (int) ($row['cpt'] ?? 0) > 0;
    }

    /** Tempo ativo (calendário do SLA) entre duas datas. */
    public static function activeBetween(Ticket $ticket, int $type, string $from, string $to): int
    {
        if ($from === '' || $to === '' || $to <= $from) {
            return 0;
        }
        [, $sla_field] = SLA::getFieldNames($type);
        $sla = self::loadSla($ticket, (int) ($ticket->fields[$sla_field] ?? 0));
        return $sla !== null ? (int) $sla->getActiveTimeBetween($from, $to) : max(0, strtotime($to) - strtotime($from));
    }

    /** @return array{count: int, rows: array<int, array<string, mixed>>} */
    public static function getEvents(int $tickets_id, int $start, int $limit): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_EVENTS)) {
            return ['count' => 0, 'rows' => []];
        }

        $count = (int) ($DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => ['tickets_id' => $tickets_id],
        ])->current()['cpt'] ?? 0);

        $rows = [];
        if ($limit > 0) {
            foreach (
                $DB->request([
                'FROM'  => self::TABLE_EVENTS,
                'WHERE' => ['tickets_id' => $tickets_id],
                'ORDER' => ['date DESC', 'id DESC'],
                'START' => max(0, $start),
                'LIMIT' => $limit,
                ]) as $row
            ) {
                $rows[] = $row;
            }
        }

        return ['count' => $count, 'rows' => $rows];
    }

    public static function deleteEvents(int $tickets_id): void
    {
        global $DB;

        if ($tickets_id > 0 && $DB->tableExists(self::TABLE_EVENTS)) {
            $DB->delete(self::TABLE_EVENTS, ['tickets_id' => $tickets_id]);
        }
    }

    // ------------------------------------------------------------------
    // Registro do início de cada SLA por chamado
    // ------------------------------------------------------------------

    /** @return array{groups_id: int, tto_begin: ?string, ttr_begin: ?string, ttr_offset: int}|null */
    public static function getRecord(int $tickets_id): ?array
    {
        global $DB;

        if ($tickets_id <= 0 || !$DB->tableExists(self::TABLE)) {
            return null;
        }

        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['tickets_id' => $tickets_id],
            'LIMIT' => 1,
        ])->current();

        if (!$row) {
            return null;
        }

        return [
            'groups_id'  => (int) $row['groups_id'],
            'tto_begin'  => $row['tto_begin'] !== null ? (string) $row['tto_begin'] : null,
            'ttr_begin'  => $row['ttr_begin'] !== null ? (string) $row['ttr_begin'] : null,
            'ttr_offset' => (int) $row['ttr_offset'],
        ];
    }

    /** @param array{groups_id?: int, tto_begin?: ?string, ttr_begin?: ?string, ttr_offset?: int} $data */
    private static function saveRecord(int $tickets_id, array $data): void
    {
        global $DB;

        $values = [
            'groups_id'  => (int) ($data['groups_id'] ?? 0),
            'tto_begin'  => $data['tto_begin'] ?? null,
            'ttr_begin'  => $data['ttr_begin'] ?? null,
            'ttr_offset' => (int) ($data['ttr_offset'] ?? 0),
            'date_mod'   => $_SESSION['glpi_currenttime'],
        ];

        if (self::getRecord($tickets_id) === null) {
            $DB->insert(self::TABLE, ['tickets_id' => $tickets_id] + $values);
        } else {
            $DB->update(self::TABLE, $values, ['tickets_id' => $tickets_id]);
        }
    }

    private static function deleteRecord(int $tickets_id): void
    {
        global $DB;

        if ($tickets_id > 0 && $DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['tickets_id' => $tickets_id]);
        }
    }
}
