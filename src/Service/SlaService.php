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

    /** Origem do SLA aplicado num escalonamento (coluna `origin` da linha do tempo). */
    public const ORIGIN_RULE    = 'rule';
    public const ORIGIN_GROUP   = 'group';
    public const ORIGIN_RESTART = 'restart';

    /**
     * Escalonamento em andamento na requisição atual. Ordem do core numa atualização
     * do chamado com troca de grupo: regras (prepareInputForUpdate) → grava o chamado
     * → ITEM_UPDATE do Ticket → atores (post_updateItem) → ITEM_ADD do Group_Ticket.
     * O ITEM_UPDATE guarda aqui o SLA anterior de cada prazo que as regras trocaram,
     * e handleAssignment() usa isso quando o grupo novo é vinculado.
     *
     * @var array<int, array<int, array{slas_id: int, deadline: string}>>
     */
    private static array $pendingEscalation = [];

    /**
     * Chamados cujo escalonamento desta atualização já foi aplicado: com vários grupos
     * atribuídos de uma vez, só o primeiro vínculo reinicia o prazo.
     *
     * @var array<int, true>
     */
    private static array $escalationDone = [];

    public static function isEnabled(): bool
    {
        return Settings::isTrue('sla_enabled');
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

        // Esta atualização atribui um grupo técnico novo (escalonamento): a troca de SLA
        // feita pelas regras é tratada em handleAssignment(), quando o grupo for vinculado.
        $closed    = array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray());
        $escalated = !in_array((int) $ticket->fields['status'], $closed, false) && self::assignsNewGroup($ticket);
        if ($escalated) {
            unset(self::$escalationDone[$tickets_id]);
            $previous = [];
            foreach ([SLM::TTO, SLM::TTR] as $type) {
                [$date_field, $sla_field] = SLA::getFieldNames($type);
                if (in_array($sla_field, $updates, true)) {
                    $previous[$type] = [
                        'slas_id'  => (int) ($old[$sla_field] ?? 0),
                        'deadline' => (string) ($old[$date_field] ?? ''),
                    ];
                }
            }
            self::$pendingEscalation[$tickets_id] = $previous;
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

        foreach ([SLM::TTO, SLM::TTR] as $type) {
            [$date_field, $sla_field] = SLA::getFieldNames($type);
            if ((string) ($fresh->fields[$date_field] ?? '') === '' || self::hasEvents((int) $fresh->getID(), $type)) {
                continue;
            }
            self::logEvent((int) $fresh->getID(), $type, self::EV_APPLIED, [
                'slas_id'  => (int) $fresh->fields[$sla_field],
                'deadline' => (string) $fresh->fields[$date_field],
                'date'     => (string) $fresh->fields['date'],
            ]);
        }

        if ($fresh->isAlreadyTakenIntoAccount()) {
            self::logMet($fresh, SLM::TTO);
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
        if (in_array($status, array_merge(Ticket::getSolvedStatusArray(), Ticket::getClosedStatusArray()), false)) {
            return false;
        }

        $config  = GroupSla::getForGroup($groups_id);
        $now     = (string) $_SESSION['glpi_currenttime'];
        $is_new  = (string) ($ticket->fields['date_creation'] ?? '') === $now;
        if (!$is_new && isset(self::$escalationDone[$tickets_id])) {
            return false;
        }
        $from_update = !$is_new && isset(self::$pendingEscalation[$tickets_id]);
        $record  = self::getRecord($tickets_id) ?? [];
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
                    $tto_pending = self::$pendingEscalation[$tickets_id][$type] ?? null;
                    if ($tto_pending !== null && $current !== (int) $tto_pending['slas_id']) {
                        self::logEvent($tickets_id, $type, self::EV_CHANGED, [
                            'slas_id'     => $current,
                            'old_slas_id' => (int) $tto_pending['slas_id'],
                            'deadline'    => (string) ($ticket->fields[$date_field] ?? ''),
                        ]);
                    }
                    continue;
                }
                // SLA anterior: o que o ITEM_UPDATE desta requisição guardou (regra trocou
                // o SLA), senão o último da linha do tempo (vínculo de grupo direto).
                $pending = self::$pendingEscalation[$tickets_id][$type] ?? null;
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
                // (guardado no ITEM_UPDATE) ou, sem troca por regra, o do próprio chamado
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
                    ? (int) $sla->getActiveTimeBetween($ticket->fields['begin_waiting_date'], $base)
                    : 0;
                $applied[] = sprintf(__('time to resolve "%s"', 'pellissariplus'), $sla->fields['name']);
            }

            $logs[] = [$type, $is_new ? self::EV_APPLIED : self::EV_ESCALATED, [
                'slas_id'     => $target,
                'old_slas_id' => $is_new ? 0 : (int) ($last['slas_id'] ?? $current),
                'groups_id'   => $groups_id,
                'deadline'    => (string) $deadline,
                'date'        => $base,
                'origin'      => $is_new ? self::ORIGIN_GROUP : $origin,
            ]];
        }

        unset(self::$pendingEscalation[$tickets_id]);
        if ($from_update) {
            self::$escalationDone[$tickets_id] = true;
        }

        // Mesmo sem SLA para aplicar, o painel mostra o grupo responsável.
        if ($fields === []) {
            if ($is_new || $record !== []) {
                self::saveRecord($tickets_id, ['groups_id' => $groups_id] + $record + ['ttr_offset' => $offset]);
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

    /**
     * A atualização em curso atribui um grupo técnico que o chamado ainda não tem?
     * Lida no ITEM_UPDATE, antes de o core gravar os atores (post_updateItem).
     */
    private static function assignsNewGroup(Ticket $ticket): bool
    {
        global $DB;

        $input  = is_array($ticket->input ?? null) ? $ticket->input : [];
        $wanted = [];
        foreach ((array) ($input['_actors']['assign'] ?? []) as $actor) {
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
            return false;
        }

        $current = [];
        foreach (
            $DB->request([
            'SELECT' => ['groups_id'],
            'FROM'   => Group_Ticket::getTable(),
            'WHERE'  => ['tickets_id' => (int) $ticket->getID(), 'type' => CommonITILActor::ASSIGN],
            ]) as $row
        ) {
            $current[] = (int) $row['groups_id'];
        }

        return array_diff($wanted, $current) !== [];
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

        // Atendimento (TTO) registrado.
        if (in_array('takeintoaccount_delay_stat', $updates, true) && (int) ($old['takeintoaccount_delay_stat'] ?? 0) === 0) {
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

    private static function hasEvents(int $tickets_id, int $type): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_EVENTS)) {
            return false;
        }
        $row = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_EVENTS,
            'WHERE' => ['tickets_id' => $tickets_id, 'sla_type' => $type],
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
