<?php

/** Domínio das ações de tarefa acionadas via AJAX (concluir, reabrir, planejar, excluir, pendência/retomar, privado, info). */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\TaskManager;
use PendingReason;
use Session;

final class TaskActionService
{
    /**
     * Conclui a tarefa (delega ao fluxo completo com validação de template e anexo).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @param array<string, mixed> $input
     * @param array<string, mixed> $files
     * @return array<string, mixed>
     */
    public function complete($task, array $input, array $files): array
    {
        $itemtype = get_class($task);
        $items_id = (int) $task->fields['id'];
        return TaskManager::completeTask($itemtype, $items_id, $input, $files, $task);
    }

    /**
     * Reabre a tarefa (Concluída → A fazer).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @return array<string, mixed>
     */
    public function reopen($task): array
    {
        if (!TaskManager::canUserComplete($task)) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $items_id = (int) $task->fields['id'];
        if (!$task->update(['id' => $items_id, 'state' => TaskManager::STATE_TODO])) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }
        $new_state = TaskManager::STATE_TODO;
        return [
            'success'        => true,
            'state'          => $new_state,
            'state_label'    => TaskManager::getStateLabel($new_state),
            'state_class'    => TaskManager::getStateClass($new_state),
            'state_icon'     => TaskManager::getStateIcon($new_state),
            'conclude_label' => __('Conclude', 'pellissariplus'),
            'csrf_token'     => Session::getNewCSRFToken(),
        ];
    }

    /**
     * Planeja a tarefa (datas begin/end).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function plan($task, array $input): array
    {
        if (!TaskManager::canUserComplete($task)) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $items_id = (int) $task->fields['id'];
        $begin = trim((string) ($input['begin'] ?? ''));
        $end   = trim((string) ($input['end']   ?? ''));

        $to_sql = static function (string $v): string {
            if ($v === '') {
                return '';
            }
            return str_replace('T', ' ', $v) . (strlen($v) === 16 ? ':00' : '');
        };
        $begin_sql = $to_sql($begin);
        $end_sql   = $to_sql($end);
        if ($begin_sql !== '' && $end_sql !== '' && $begin_sql >= $end_sql) {
            return ['success' => false, 'message' => __('End must be after begin.', 'pellissariplus')];
        }
        $plan_input = ['id' => $items_id];
        if ($begin_sql !== '') {
            $plan_input['begin'] = $begin_sql;
        }
        if ($end_sql !== '') {
            $plan_input['end'] = $end_sql;
        }
        if (!$task->update($plan_input)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }
        return ['success' => true, 'csrf_token' => Session::getNewCSRFToken()];
    }

    /**
     * Exclui a tarefa.
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @return array<string, mixed>
     */
    public function delete($task): array
    {
        // canDeleteItem() de tarefa ITIL só reflete o direito de editar o chamado pai; o direito de excluir é o PURGE.
        if (!$task->canPurgeItem()) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $ok = $task->delete(['id' => (int) $task->fields['id']]);
        return ['success' => (bool) $ok, 'csrf_token' => Session::getNewCSRFToken()];
    }

    /**
     * Marca a tarefa como PENDENTE com um motivo (fluxo nativo de pendência).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function pend($task, array $input): array
    {
        if (!TaskManager::canUserComplete($task)) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $parent_fk    = TaskManager::getParentForeignKey(get_class($task));
        $parent_class = self::parentItemtype(get_class($task));
        if ($parent_fk === null || $parent_class === null) {
            return ['success' => false, 'http' => 400, 'message' => 'Invalid item type.'];
        }

        $reason_id = (int) ($input['pendingreasons_id'] ?? 0);
        if ($reason_id <= 0) {
            return ['success' => false, 'message' => __('Please choose a pending reason.', 'pellissariplus')];
        }

        $parent_id = (int) $task->fields[$parent_fk];
        $parent    = new $parent_class();
        if (!$parent->getFromDB($parent_id)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }

        $reason_name = '';
        $freq        = 0;
        $before      = 0;
        $pr = new PendingReason();
        if ($pr->getFromDB($reason_id)) {
            $reason_name = (string) $pr->fields['name'];
            $freq        = (int) ($pr->fields['followup_frequency'] ?? 0);
            $before      = (int) ($pr->fields['followups_before_resolution'] ?? 0);
        }

        // Somente a tarefa: registra a pendência apenas no item da timeline, sem tocar
        // no chamado. previous_status guarda o status do pai e marca o modo (o core só o
        // preenche no registro do pai) — ver TaskManager::isPendingTaskOnly().
        if (TaskManager::isPending($task)) {
            return ['success' => false, 'message' => __('The task is already pending.', 'pellissariplus')];
        }
        $scope = (string) ($input['scope'] ?? 'task');
        if ($scope !== 'both') {
            $ok = \PendingReason_Item::createForItem($task, [
                'pendingreasons_id'           => $reason_id,
                'followup_frequency'          => $freq,
                'followups_before_resolution' => $before,
                'previous_status'             => (int) $parent->fields['status'],
            ]);
            if (!$ok) {
                return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
            }
            return [
                'success'       => true,
                'pending'       => true,
                'scope'         => 'task',
                'reason_name'   => $reason_name,
                'pending_label' => __('Pending (task only)', 'pellissariplus'),
                'csrf_token'    => Session::getNewCSRFToken(),
            ];
        }

        // Tarefa e chamado — reproduz o fluxo nativo de CommonITILTask::post_updateItem: um $task->update()
        // só com campos de pendência faz no-op (nenhuma coluna real da tarefa muda), então
        // post_updateItem/updateParentStatus nunca rodam e o chamado não vai a Pendente.
        // Chamamos a mesma dupla do core manualmente.
        $task->input = [
            'id'                          => (int) $task->fields['id'],
            $parent_fk                    => $parent_id,
            '_job'                        => $parent,
            'pending'                     => 1,
            'pendingreasons_id'           => $reason_id,
            'followup_frequency'          => $freq,
            'followups_before_resolution' => $before,
        ];
        $task->input = \PendingReason_Item::handleTimelineEdits($task);
        $task->updateParentStatus($parent, $task->input);

        return [
            'success'       => true,
            'pending'       => true,
            'scope'         => 'both',
            'reason_name'   => $reason_name,
            'pending_label' => __('Pending (task and ticket)', 'pellissariplus'),
            'csrf_token'    => Session::getNewCSRFToken(),
        ];
    }

    /** Tipo do item pai (chamado/mudança/problema) para um tipo de tarefa. */
    private static function parentItemtype(string $task_class): ?string
    {
        return match ($task_class) {
            \TicketTask::class  => \Ticket::class,
            \ChangeTask::class  => \Change::class,
            \ProblemTask::class => \Problem::class,
            default             => null,
        };
    }

    /**
     * Retoma a tarefa: remove a pendência.
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @return array<string, mixed>
     */
    public function unpend($task): array
    {
        if (!TaskManager::canUserComplete($task)) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $parent_fk    = TaskManager::getParentForeignKey(get_class($task));
        $parent_class = self::parentItemtype(get_class($task));
        if ($parent_fk === null || $parent_class === null) {
            return ['success' => false, 'http' => 400, 'message' => 'Invalid item type.'];
        }
        $parent_id = (int) $task->fields[$parent_fk];
        $parent    = new $parent_class();
        if (!$parent->getFromDB($parent_id)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }

        // Pendência somente da tarefa: remove só o registro da tarefa; o chamado não muda.
        if (TaskManager::isPendingTaskOnly($task)) {
            \PendingReason_Item::deleteForItem($task);
            return ['success' => true, 'pending' => false, 'csrf_token' => Session::getNewCSRFToken()];
        }

        // Mesmo motivo do pend(): reproduzimos o fluxo nativo. handleTimelineEdits remove os
        // dados de pendência (tarefa e pai) e define _status para o status anterior; em
        // seguida updateParentStatus reabre/reajusta o chamado.
        $task->input = [
            'id'       => (int) $task->fields['id'],
            $parent_fk => $parent_id,
            '_job'     => $parent,
            'pending'  => 0,
        ];
        $task->input = \PendingReason_Item::handleTimelineEdits($task);
        $task->updateParentStatus($parent, $task->input);

        return ['success' => true, 'pending' => false, 'csrf_token' => Session::getNewCSRFToken()];
    }

    /**
     * Alterna o campo "Privado" (is_private).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @return array<string, mixed>
     */
    public function togglePrivate($task): array
    {
        if (!$task->canUpdateItem()) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $new_private = ((int) ($task->fields['is_private'] ?? 0) === 1) ? 0 : 1;
        $priv_input  = ['id' => (int) $task->fields['id'], 'is_private' => $new_private];
        $parent_fk   = TaskManager::getParentForeignKey(get_class($task));
        if ($parent_fk !== null) {
            $priv_input[$parent_fk] = (int) $task->fields[$parent_fk];
        }
        if (!$task->update($priv_input)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }
        return ['success' => true, 'is_private' => $new_private, 'csrf_token' => Session::getNewCSRFToken()];
    }

    /**
     * Informações da tarefa (estado e permissões).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $task
     * @return array<string, mixed>
     */
    public function getInfo($task): array
    {
        if (!$task->canViewItem()) {
            return ['success' => false, 'http' => 403, 'message' => 'Access denied.'];
        }
        $state = (int) $task->fields['state'];
        return [
            'success'      => true,
            'id'           => (int) $task->fields['id'],
            'itemtype'     => get_class($task),
            'state'        => $state,
            'can_complete' => TaskManager::canUserComplete($task),
            'state_label'  => TaskManager::getStateLabel($state),
            'state_class'  => TaskManager::getStateClass($state),
        ];
    }
}
