<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Gestão de tarefas: validação de conclusão, hook de tarefas sequenciais e
 * endpoint AJAX para o modal de conclusão.
 *
 * Hook PRE_ITEM_UPDATE:  valida anexo obrigatório antes de concluir
 * Hook ITEM_UPDATE:      dispara criação de tarefa seguinte (sequência)
 */

namespace GlpiPlugin\Refactorytools;

use CommonITILTask;
use Glpi\Application\View\TemplateRenderer;
use TicketTask;
use ChangeTask;
use ProblemTask;
use Ticket;
use Change;
use Problem;
use Document_Item;
use Session;
use GlpiPlugin\Refactorytools\TaskCompletionTemplate;

final class TaskManager
{
    /** Estado "A fazer" (Planning::TODO). */
    public const STATE_TODO = 1;

    /** Estado "Concluída" (Planning::DONE). */
    public const STATE_DONE = 2;

    /** Estado "Informação". */
    public const STATE_INFO = 4;

    public static function getTaskTypes(): array
    {
        return [TicketTask::class, ChangeTask::class, ProblemTask::class];
    }

    // -----------------------------------------------------------------
    // Hooks
    // -----------------------------------------------------------------

    /**
     * Disparado em PRE_ITEM_UPDATE para cada tipo de tarefa.
     * Rejeita a transição para "Concluída" se a categoria exige anexo e
     * não há nenhum documento vinculado à tarefa.
     *
     * @param TicketTask|ChangeTask|ProblemTask $item
     */
    public static function preItemUpdate($item): void
    {
        if (!isset($item->input['state'])) {
            return;
        }

        $new_state = (int) $item->input['state'];
        $old_state = (int) ($item->fields['state'] ?? self::STATE_TODO);

        if ($new_state !== self::STATE_DONE || $old_state === self::STATE_DONE) {
            return;
        }

        $category_id = (int) ($item->input['taskcategories_id'] ?? $item->fields['taskcategories_id'] ?? 0);
        if ($category_id <= 0) {
            return;
        }

        $config = TaskCategoryConfig::getForCategory($category_id);
        if (!($config['require_attachment_on_complete'] ?? false)) {
            return;
        }

        // Aceita se há arquivo chegando neste request
        if (!empty($item->input['_filename'])) {
            return;
        }

        // Aceita se já há documento vinculado à tarefa
        global $DB;
        $count = (int) $DB->request([
            'COUNT'  => 'cpt',
            'FROM'   => Document_Item::getTable(),
            'WHERE'  => [
                'itemtype' => get_class($item),
                'items_id' => $item->fields['id'],
            ],
        ])->current()['cpt'];

        if ($count > 0) {
            return;
        }

        Session::addMessageAfterRedirect(
            htmlescape(__('This task category requires a file attachment to be concluded.', 'refactorytools')),
            false,
            ERROR
        );
        $item->input = false;
    }

    /**
     * Disparado em ITEM_UPDATE para cada tipo de tarefa.
     * Se a tarefa acabou de ser concluída, verifica se há tarefas sequenciais
     * configuradas e as cria automaticamente no mesmo item pai (Ticket/Change/Problem).
     *
     * @param TicketTask|ChangeTask|ProblemTask $item
     */
    public static function itemUpdated($item): void
    {
        if (!isset($item->input['state'])) {
            return;
        }

        $new_state = (int) $item->input['state'];
        $old_state = (int) ($item->fields['state'] ?? self::STATE_TODO);

        if ($new_state !== self::STATE_DONE || $old_state === self::STATE_DONE) {
            return;
        }

        TaskSequence::triggerNext($item);
    }

    // -----------------------------------------------------------------
    // Completion via AJAX
    // -----------------------------------------------------------------

    /**
     * Conclui uma tarefa via AJAX: altera state → Done, registra actiontime e
     * atualiza o conteúdo se uma nota foi fornecida.
     *
     * @return array{success: bool, message: string, state?: int}
     */
    public static function completeTask(string $itemtype, int $items_id, array $input, array $files = []): array
    {
        if (!in_array($itemtype, self::getTaskTypes(), true)) {
            return ['success' => false, 'message' => 'Invalid item type.'];
        }

        /** @var TicketTask $task */
        $task = new $itemtype();
        if (!$task->getFromDB($items_id)) {
            return ['success' => false, 'message' => __('Task not found.', 'refactorytools')];
        }

        if (!self::canUserComplete($task)) {
            return ['success' => false, 'message' => __('Access denied.', 'refactorytools')];
        }

        $update = ['id' => $items_id, 'state' => self::STATE_DONE];

        $hours   = max(0, (int) ($input['hours']   ?? 0));
        $minutes = max(0, (int) ($input['minutes'] ?? 0));
        $seconds = $hours * 3600 + $minutes * 60;
        if ($seconds > 0) {
            $update['actiontime'] = $seconds;
        }

        $note = trim((string) ($input['content'] ?? ''));
        if ($note !== '') {
            $update['content'] = substr($note, 0, 10000);
        }

        // Campo `date` em tasks é a data de criação — não sobrescrever.
        // Data de conclusão é registrada na nota ou futuramente em campo próprio.

        if (!$task->update($update)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'refactorytools')];
        }

        // Anexo opcional — $files vem do chamador, sem acoplamento ao superglobal
        $attachment = $files['attachment'] ?? [];
        if (!empty($attachment['tmp_name'])) {
            self::attachFile($itemtype, $items_id, $attachment);
        }

        $new_state = self::STATE_DONE;
        return [
            'success'       => true,
            'message'       => __('Task completed.', 'refactorytools'),
            'state'         => $new_state,
            'state_label'   => self::getStateLabel($new_state),
            'state_class'   => self::getStateClass($new_state),
            'reopen_label'  => __('Reopen', 'refactorytools'),
        ];
    }

    /**
     * Vincula um arquivo enviado via upload à tarefa usando o sistema de documentos do GLPI.
     * Move o arquivo para GLPI_TMP_DIR antes de criar o Document, conforme a API do GLPI 11.
     */
    private static function attachFile(string $itemtype, int $items_id, array $file): void
    {
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return;
        }

        $safe_name = substr(basename((string) ($file['name'] ?? 'attachment')), 0, 255);
        if ($safe_name === '') {
            $safe_name = 'attachment';
        }

        // Document::add() exige que o arquivo já esteja em GLPI_TMP_DIR
        $prefix   = uniqid('rt_', true);
        $tmp_dest = GLPI_TMP_DIR . '/' . $prefix . '_' . $safe_name;

        if (!move_uploaded_file($file['tmp_name'], $tmp_dest)) {
            return;
        }

        $doc = new \Document();
        $doc_id = $doc->add([
            'name'               => htmlescape($safe_name),
            '_filename'          => [$prefix . '_' . $safe_name],
            '_prefix_filename'   => [$prefix . '_'],
            'entities_id'        => $_SESSION['glpiactive_entity'] ?? 0,
            'is_recursive'       => 0,
        ]);

        if (!$doc_id) {
            @unlink($tmp_dest);
            return;
        }

        $doc_item = new \Document_Item();
        $doc_item->add([
            'documents_id' => $doc_id,
            'itemtype'     => $itemtype,
            'items_id'     => $items_id,
            'entities_id'  => $_SESSION['glpiactive_entity'] ?? 0,
        ]);
    }

    /**
     * O usuário atual pode concluir / editar / excluir esta tarefa?
     * Delega ao método canUpdate() nativo do GLPI — cobre técnico atribuído,
     * responsável pelo item pai e perfis com permissão de edição de tarefas.
     *
     * @param TicketTask|ChangeTask|ProblemTask $task
     */
    public static function canUserComplete($task): bool
    {
        if (Session::isCron()) {
            return false;
        }

        return (bool) $task->canUpdate();
    }

    // -----------------------------------------------------------------
    // POST_SHOW_ITEM — injeção server-side de botões no card de tarefa
    // -----------------------------------------------------------------

    /**
     * Disparado pelo hook POST_SHOW_ITEM para cada item da timeline.
     * Renderiza os botões de ação (badge de estado + botão Concluir) diretamente
     * no HTML gerado pelo GLPI, eliminando a necessidade de MutationObserver.
     *
     * @param array{item: object, options: array} $params
     */
    public static function postShowItem(array $params): void
    {
        $item = $params['item'] ?? null;
        if ($item === null || !is_object($item)) {
            return;
        }

        if (!in_array(get_class($item), self::getTaskTypes(), true)) {
            return;
        }

        if (empty($item->fields)) {
            return;
        }

        $state        = (int) ($item->fields['state'] ?? self::STATE_TODO);
        $items_id     = (int) $item->fields['id'];
        $itemtype     = get_class($item);
        $can_act      = self::canUserComplete($item);

        // Tasks (TicketTask/ChangeTask/ProblemTask) não têm entities_id próprio.
        // A entidade vem do item pai; fallback para sessão apenas se não encontrar.
        $parent_map = [
            TicketTask::class   => ['Ticket',  'tickets_id'],
            ChangeTask::class   => ['Change',  'changes_id'],
            ProblemTask::class  => ['Problem', 'problems_id'],
        ];
        $entities_id = 0;
        $p = $parent_map[get_class($item)] ?? null;
        if ($p !== null) {
            [$parent_class, $parent_fk] = $p;
            $parent_id = (int) ($item->fields[$parent_fk] ?? 0);
            if ($parent_id > 0) {
                $parent_obj = new $parent_class();
                if ($parent_obj->getFromDB($parent_id)) {
                    $entities_id = (int) $parent_obj->fields['entities_id'];
                }
            }
        }
        if ($entities_id === 0) {
            $entities_id = (int) ($_SESSION['glpiactive_entity'] ?? 0);
        }

        $tpl_flags      = TaskCompletionTemplate::getForEntity($entities_id);
        $req_note       = $tpl_flags['require_note']       ? 1 : 0;
        $req_attachment = $tpl_flags['require_attachment']  ? 1 : 0;
        $req_time       = $tpl_flags['require_time']        ? 1 : 0;

        $state_label    = htmlescape(self::getStateLabel($state));
        $state_class    = htmlescape(self::getStateClass($state));
        $conclude_label = htmlescape(__('Conclude', 'refactorytools'));
        $reopen_label   = htmlescape(__('Reopen', 'refactorytools'));
        $edit_label     = htmlescape(__('Edit', 'refactorytools'));
        $delete_label   = htmlescape(__('Delete', 'refactorytools'));

        // Flags gravadas na div para o JS recriar o botão Concluir ao Reabrir
        echo '<div class="rt-task-actions"'
            . ' data-rt-req-note="' . $req_note . '"'
            . ' data-rt-req-attachment="' . $req_attachment . '"'
            . ' data-rt-req-time="' . $req_time . '">';

        // 1. Badge de estado
        echo '<span class="badge ' . $state_class . ' rt-task-badge">' . $state_label . '</span>';

        if ($can_act) {
            // 2. Concluir / Reabrir
            if ($state !== self::STATE_DONE) {
                echo '<button type="button"'
                    . ' class="btn btn-sm btn-success rt-task-complete-btn"'
                    . ' onclick="RtTaskActions.openModal(' . htmlescape(json_encode($itemtype)) . ', ' . $items_id . ', ' . $req_note . ', ' . $req_attachment . ', ' . $req_time . ')">'
                    . '<i class="ti ti-circle-check me-1"></i>'
                    . $conclude_label
                    . '</button>';
            } else {
                echo '<button type="button"'
                    . ' class="btn btn-sm btn-ghost-warning rt-task-reopen-btn"'
                    . ' data-itemtype="' . htmlescape($itemtype) . '"'
                    . ' data-items-id="' . $items_id . '">'
                    . '<i class="ti ti-refresh me-1"></i>'
                    . $reopen_label
                    . '</button>';
            }

            // Separador
            echo '<span class="rt-task-sep"></span>';

            // 3. Lápis — JS injeta o botão Promover antes deste
            echo '<button type="button"'
                . ' class="btn btn-sm btn-ghost-secondary rt-task-edit-btn"'
                . ' title="' . $edit_label . '">'
                . '<i class="ti ti-pencil"></i>'
                . '</button>';

            // 4. Lixeira
            $delete_confirm = htmlescape(__('Delete this task? This cannot be undone.', 'refactorytools'));
            echo '<button type="button"'
                . ' class="btn btn-sm btn-ghost-danger rt-task-delete-btn"'
                . ' data-itemtype="' . htmlescape($itemtype) . '"'
                . ' data-items-id="' . $items_id . '"'
                . ' data-confirm="' . $delete_confirm . '"'
                . ' title="' . $delete_label . '">'
                . '<i class="ti ti-trash"></i>'
                . '</button>';
        }

        echo '</div>';

        // Renderiza o modal de conclusão uma única vez por página.
        // Usa static para garantir que apenas a primeira tarefa o injeta.
        static $modal_rendered = false;
        if (!$modal_rendered) {
            $modal_rendered = true;
            TemplateRenderer::getInstance()->display('@refactorytools/task_complete_modal.html.twig', []);
        }
    }

    /**
     * Rótulo de estado para exibição no badge.
     */
    public static function getStateLabel(int $state): string
    {
        return match ($state) {
            self::STATE_DONE => __('Done', 'refactorytools'),
            self::STATE_INFO => __('Information', 'refactorytools'),
            default          => __('To do', 'refactorytools'),
        };
    }

    public static function getStateClass(int $state): string
    {
        return match ($state) {
            self::STATE_DONE => 'bg-success-lt text-success',
            self::STATE_INFO => 'bg-info-lt text-info',
            default          => 'bg-warning-lt text-warning',
        };
    }
}
