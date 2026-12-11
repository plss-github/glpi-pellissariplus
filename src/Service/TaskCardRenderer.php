<?php

/** Apresentação do card de tarefa no timeline (barra de ações + modais). */

namespace GlpiPlugin\Pellissariplus\Service;

use GlpiPlugin\Pellissariplus\TaskManager;
use Glpi\Application\View\TemplateRenderer;
use PendingReason;
use Session;

final class TaskCardRenderer
{
    /**
     * Renderiza a barra de ações `.rt-task-actions` de uma tarefa.
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $item
     * @param array{
     */
    public function renderActionBar($item, array $vm): void
    {
        $state      = $vm['state'];
        $items_id   = $vm['items_id'];
        $it_attr    = $vm['it_attr'];
        $can_act    = $vm['can_act'];
        $is_pending = $vm['is_pending'];

        $state_label    = htmlescape(TaskManager::getStateLabel($state));
        $state_class    = htmlescape(TaskManager::getStateClass($state));
        $state_icon     = TaskManager::getStateIcon($state);
        $conclude_label = htmlescape(__('Conclude', 'pellissariplus'));
        $reopen_label   = htmlescape(__('Reopen', 'pellissariplus'));
        $edit_label     = htmlescape(__('Edit', 'pellissariplus'));
        $delete_label   = htmlescape(__('Delete', 'pellissariplus'));

        echo '<div class="rt-task-actions"'
            . ' data-rt-req-note="' . $vm['req_note'] . '"'
            . ' data-rt-req-attachment="' . $vm['req_attachment'] . '"'
            . ' data-rt-req-time="' . $vm['req_time'] . '"'
            . ' data-rt-state="' . $state . '"'
            . ' data-rt-csrf="' . $vm['card_csrf'] . '">';

        echo '<span class="badge ' . $state_class . ' rt-task-badge">' . $state_icon . $state_label . '</span>';

        // Chip curto ("Pendente" + ícone do escopo) para não quebrar a barra; o
        // escopo completo fica no title. Cor sólida: o card pendente já é amarelo.
        $task_only          = !empty($vm['pending_task_only']);
        $pending_chip_title = htmlescape($task_only
            ? __('Pending (task only)', 'pellissariplus')
            : __('Pending (task and ticket)', 'pellissariplus'));
        $pending_scope_icon = $task_only ? 'ti-checkbox' : 'ti-ticket';
        echo '<span class="badge bg-orange text-orange-fg rt-task-pending-chip"'
            . ' title="' . $pending_chip_title . '"' . ($is_pending ? '' : ' hidden') . '>'
            . '<i class="ti ti-player-pause me-1"></i>' . htmlescape(__('Pending', 'pellissariplus'))
            . '<i class="ti ' . $pending_scope_icon . ' ms-1"></i></span>';

        if ($can_act) {
            $delete_confirm = htmlescape(__('Delete this task? This cannot be undone.', 'pellissariplus'));
            $pend_label     = htmlescape(__('Mark as pending', 'pellissariplus'));
            $resume_label   = htmlescape(__('Resume task', 'pellissariplus'));

            $is_private  = (int) ($item->fields['is_private'] ?? 0) === 1;
            $priv_label  = htmlescape(
                $is_private
                    ? __('Private task (click to make public)', 'pellissariplus')
                    : __('Public task (click to make private)', 'pellissariplus')
            );
            $private_btn = '<button type="button"'
                . ' class="btn btn-sm btn-ghost-secondary rt-task-private-btn' . ($is_private ? ' text-yellow' : '') . '"'
                . ' data-itemtype="' . $it_attr . '"'
                . ' data-items-id="' . $items_id . '"'
                . ' data-private="' . ($is_private ? '1' : '0') . '"'
                . ' aria-pressed="' . ($is_private ? 'true' : 'false') . '"'
                . ' title="' . $priv_label . '">'
                . '<i class="ti ' . ($is_private ? 'ti-eye-off' : 'ti-eye') . '"></i>'
                . '</button>';

            $edit_btn = '<button type="button"'
                . ' class="btn btn-sm btn-ghost-secondary rt-task-edit-btn"'
                . ' title="' . $edit_label . '">'
                . '<i class="ti ti-pencil"></i>'
                . '</button>';
            $delete_btn = '<button type="button"'
                . ' class="btn btn-sm btn-ghost-danger rt-task-delete-btn"'
                . ' data-itemtype="' . $it_attr . '"'
                . ' data-items-id="' . $items_id . '"'
                . ' data-confirm="' . $delete_confirm . '"'
                . ' title="' . $delete_label . '">'
                . '<i class="ti ti-trash"></i>'
                . '</button>';

            if ($state === TaskManager::STATE_DONE) {

                echo '<button type="button"'
                    . ' class="btn btn-sm btn-ghost-warning rt-task-reopen-btn"'
                    . ' data-itemtype="' . $it_attr . '"'
                    . ' data-items-id="' . $items_id . '">'
                    . '<i class="ti ti-refresh me-1"></i>'
                    . $reopen_label
                    . '</button>';
                echo '<span class="rt-task-sep"></span>';
                echo $private_btn;
                echo $edit_btn;
                echo $delete_btn;
            } elseif ($state === TaskManager::STATE_INFO) {

                echo '<span class="rt-task-sep"></span>';
                echo $private_btn;
                echo $edit_btn;
                echo $delete_btn;
            } else {

                // Concluir fica OCULTO enquanto a tarefa está pendente: não se
                // conclui uma tarefa em pausa; primeiro é preciso Retomar.
                echo '<button type="button"'
                    . ' class="btn btn-sm btn-success rt-task-complete-btn"'
                    . ' onclick="RtTaskActions.openModal(' . $this->completeOnclickArgs($item, $vm) . ')"'
                    . ($is_pending ? ' hidden' : '') . '>'
                    . '<i class="ti ti-circle-check me-1"></i>'
                    . $conclude_label
                    . '</button>';

                echo '<button type="button"'
                    . ' class="btn btn-sm btn-ghost-warning rt-task-pending-btn"'
                    . ' data-itemtype="' . $it_attr . '"'
                    . ' data-items-id="' . $items_id . '"'
                    . ' title="' . $pend_label . '"' . ($is_pending ? ' hidden' : '') . '>'
                    . '<i class="ti ti-player-pause me-1"></i>'
                    . htmlescape(__('Pending', 'pellissariplus'))
                    . '</button>';

                echo '<button type="button"'
                    . ' class="btn btn-sm btn-primary rt-task-resume-btn"'
                    . ' data-itemtype="' . $it_attr . '"'
                    . ' data-items-id="' . $items_id . '"'
                    . ' title="' . $resume_label . '"' . ($is_pending ? '' : ' hidden') . '>'
                    . '<i class="ti ti-player-play me-1"></i>'
                    . htmlescape(__('Resume', 'pellissariplus'))
                    . '</button>';

                echo '<span class="rt-task-sep"></span>';

                $plan_label  = htmlescape(__('Plan this task', 'pellissariplus'));
                $begin_value = htmlescape((string) ($item->fields['begin'] ?? ''));
                $end_value   = htmlescape((string) ($item->fields['end']   ?? ''));
                echo '<button type="button"'
                    . ' class="btn btn-sm btn-ghost-secondary rt-task-plan-btn"'
                    . ' data-itemtype="' . $it_attr . '"'
                    . ' data-items-id="' . $items_id . '"'
                    . ' data-begin="' . $begin_value . '"'
                    . ' data-end="' . $end_value . '"'
                    . ' title="' . $plan_label . '"' . ($is_pending ? ' hidden' : '') . '>'
                    . '<i class="ti ti-calendar-event"></i>'
                    . '</button>';

                echo $private_btn;
                echo $edit_btn;
                echo $delete_btn;
            }
        }

        echo '</div>';
    }

    /**
     * Argumentos do onclick do botão Concluir: (itemtype, items_id, req_note, req_attachment, req_time).
     *
     * @param \TicketTask|\ChangeTask|\ProblemTask $item
     * @param array<string, mixed> $vm
     */
    private function completeOnclickArgs($item, array $vm): string
    {
        return htmlescape(json_encode(get_class($item)))
            . ', ' . $vm['items_id']
            . ', ' . $vm['req_note']
            . ', ' . $vm['req_attachment']
            . ', ' . $vm['req_time'];
    }

    /** Renderiza, uma única vez por página, o modal de conclusão e os popovers (planejar e pendência). Guard estático interno. */
    public function renderSharedModalsOnce(): void
    {
        static $rendered = false;
        if ($rendered) {
            return;
        }
        $rendered = true;

        TemplateRenderer::getInstance()->display('@pellissariplus/task_complete_modal.html.twig', []);

        $lbl_begin  = htmlescape(__('Begin', 'pellissariplus'));
        $lbl_end    = htmlescape(__('End', 'pellissariplus'));
        $lbl_save   = htmlescape(__('Save', 'pellissariplus'));
        $lbl_cancel = htmlescape(__('Cancel', 'pellissariplus'));
        $lbl_title  = htmlescape(__('Plan this task', 'pellissariplus'));
        echo '<div id="rt-plan-popover" class="rt-plan-popover" style="display:none;" role="dialog">'
            . '<div class="rt-plan-popover-inner card shadow">'
            . '<div class="card-header py-2 d-flex align-items-center gap-2">'
            . '<i class="ti ti-calendar-event text-primary"></i>'
            . '<span class="fw-semibold">' . $lbl_title . '</span>'
            . '<button type="button" class="btn-close ms-auto rt-plan-cancel" aria-label="' . $lbl_cancel . '"></button>'
            . '</div>'
            . '<div class="card-body py-2">'
            . '<div class="mb-2">'
            . '<label class="form-label mb-1 small">' . $lbl_begin . '</label>'
            . '<input type="datetime-local" id="rt-plan-begin" class="form-control form-control-sm">'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label mb-1 small">' . $lbl_end . '</label>'
            . '<input type="datetime-local" id="rt-plan-end" class="form-control form-control-sm">'
            . '</div>'
            . '<div id="rt-plan-error" class="alert alert-danger py-1 small d-none mb-2"></div>'
            . '<div class="d-flex gap-2 justify-content-end">'
            . '<button type="button" class="btn btn-sm btn-ghost-secondary rt-plan-cancel">' . $lbl_cancel . '</button>'
            . '<button type="button" class="btn btn-sm btn-primary" id="rt-plan-save">'
            . '<span id="rt-plan-spinner" class="spinner-border spinner-border-sm d-none me-1"></span>'
            . '<i id="rt-plan-icon" class="ti ti-check me-1"></i>'
            . $lbl_save
            . '</button>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';

        $lbl_pend_title = htmlescape(__('Mark as pending', 'pellissariplus'));
        $lbl_reason     = htmlescape(__('Pending reason', 'pellissariplus'));
        echo '<div id="rt-pending-popover" class="rt-plan-popover" style="display:none;" role="dialog">'
            . '<div class="rt-plan-popover-inner card shadow">'
            . '<div class="card-header py-2 d-flex align-items-center gap-2">'
            . '<i class="ti ti-player-pause text-warning"></i>'
            . '<span class="fw-semibold">' . $lbl_pend_title . '</span>'
            . '<button type="button" class="btn-close ms-auto rt-pending-cancel" aria-label="' . $lbl_cancel . '"></button>'
            . '</div>'
            . '<div class="card-body py-2">'
            . '<div class="mb-3">'
            . '<label class="form-label mb-1 small">' . $lbl_reason . '</label>'
            . '<div id="rt-pending-reason-wrap">';
        PendingReason::dropdown([
            'name'    => 'rt_pending_reason',
            'width'   => '100%',
            'display' => true,
            'entity'  => $_SESSION['glpiactiveentities'] ?? 0,
        ]);
        $lbl_scope       = htmlescape(__('What should be pending?', 'pellissariplus'));
        $lbl_scope_task  = htmlescape(__('Task only', 'pellissariplus'));
        $lbl_scope_both  = htmlescape(__('Task and ticket', 'pellissariplus'));
        $hint_scope_task = htmlescape(__('Only the task is paused; the ticket status does not change.', 'pellissariplus'));
        $hint_scope_both = htmlescape(__('The task is paused and the ticket goes to Pending.', 'pellissariplus'));
        echo '</div>'
            . '</div>'
            . '<div class="mb-3">'
            . '<label class="form-label mb-1 small">' . $lbl_scope . '</label>'
            . '<div class="btn-group w-100" role="group">'
            . '<input type="radio" class="btn-check" name="rt_pending_scope" id="rt-pending-scope-task" value="task" checked>'
            . '<label class="btn btn-sm" for="rt-pending-scope-task" title="' . $hint_scope_task . '">'
            . '<i class="ti ti-checkbox me-1"></i>' . $lbl_scope_task . '</label>'
            . '<input type="radio" class="btn-check" name="rt_pending_scope" id="rt-pending-scope-both" value="both">'
            . '<label class="btn btn-sm" for="rt-pending-scope-both" title="' . $hint_scope_both . '">'
            . '<i class="ti ti-ticket me-1"></i>' . $lbl_scope_both . '</label>'
            . '</div>'
            . '<div class="form-hint mt-1" id="rt-pending-scope-hint"'
            . ' data-hint-task="' . $hint_scope_task . '" data-hint-both="' . $hint_scope_both . '">'
            . $hint_scope_task . '</div>'
            . '</div>'
            . '<div id="rt-pending-error" class="alert alert-danger py-1 small d-none mb-2"></div>'
            . '<div class="d-flex gap-2 justify-content-end">'
            . '<button type="button" class="btn btn-sm btn-ghost-secondary rt-pending-cancel">' . $lbl_cancel . '</button>'
            . '<button type="button" class="btn btn-sm btn-warning" id="rt-pending-confirm">'
            . '<span id="rt-pending-spinner" class="spinner-border spinner-border-sm d-none me-1"></span>'
            . '<i class="ti ti-player-pause me-1"></i>'
            . $lbl_pend_title
            . '</button>'
            . '</div>'
            . '</div>'
            . '</div>'
            . '</div>';
    }
}
