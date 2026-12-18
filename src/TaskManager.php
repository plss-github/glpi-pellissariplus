<?php

/** Gestão de tarefas: validação de conclusão, hook de tarefas sequenciais e endpoint AJAX para o modal de conclusão. */

namespace GlpiPlugin\Pellissariplus;

use CommonITILTask;
use GlpiPlugin\Pellissariplus\Service\TaskCardRenderer;
use TicketTask;
use ChangeTask;
use ProblemTask;
use Ticket;
use Change;
use Problem;
use Document_Item;
use Session;
use RuleTicketCollection;
use RuleChangeCollection;
use RuleProblemCollection;
use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;

final class TaskManager
{
    /** Tamanho máximo do anexo de conclusão (bytes). */
    private const MAX_ATTACHMENT_BYTES = 20 * 1024 * 1024;

    /** Estado "Informação" (Planning::INFO). */
    public const STATE_INFO = 0;

    /** Estado "A fazer" (Planning::TODO). */
    public const STATE_TODO = 1;

    /** Estado "Concluída" (Planning::DONE). */
    public const STATE_DONE = 2;

    /** Nº de tarefas que a última execução de regra de sequência criou. Serve para o fluxo de conclusão informar ao front se deve recarregar a timeline (a nova tarefa só aparece após recarregar). Resetado antes de cada update que pode disparar a sequência. */
    public static int $lastSequenceCreated = 0;

    public static function getTaskTypes(): array
    {
        return [TicketTask::class, ChangeTask::class, ProblemTask::class];
    }

    /** Chave estrangeira do item pai (chamado/mudança/problema) para um tipo de tarefa. */
    public static function getParentForeignKey(string $itemtype): ?string
    {
        return match ($itemtype) {
            TicketTask::class  => 'tickets_id',
            ChangeTask::class  => 'changes_id',
            ProblemTask::class => 'problems_id',
            default            => null,
        };
    }

    /**
     * A tarefa está marcada como PENDENTE (motivo de pendência registrado)?
     *
     * @param TicketTask|ChangeTask|ProblemTask $task
     */
    public static function isPending($task): bool
    {
        return \PendingReason_Item::getForItem($task) !== false;
    }

    /**
     * Pendência "somente a tarefa": o chamado não foi alterado. O core nunca preenche
     * previous_status no registro de pendência de um item da timeline (só no do pai);
     * o plugin grava ali o status do pai no momento da pendência para marcar este modo.
     */
    public static function isPendingTaskOnly($task): bool
    {
        $pending = \PendingReason_Item::getForItem($task);
        return $pending !== false && $pending->fields['previous_status'] !== null;
    }

    /**
     * Disparado em PRE_ITEM_UPDATE para cada tipo de tarefa.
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

        if (!empty($item->input['_filename'])) {
            return;
        }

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
            htmlescape(__('This task category requires a file attachment to be concluded.', 'pellissariplus')),
            false,
            ERROR
        );
        $item->input = false;
    }

    /**
     * Disparado em ITEM_UPDATE para cada tipo de tarefa.
     *
     * @param TicketTask|ChangeTask|ProblemTask $item
     */
    public static function itemUpdated($item): void
    {
        $oldvalues = $item->oldvalues ?? [];
        if (!array_key_exists('state', $oldvalues)) {
            return;
        }

        $new_state = (int) ($item->fields['state'] ?? self::STATE_TODO);
        $old_state = (int) $oldvalues['state'];

        if (
            $new_state === $old_state
            || !in_array($new_state, [self::STATE_TODO, self::STATE_DONE], true)
        ) {
            return;
        }

        $parent_itemtype = match (get_class($item)) {
            TicketTask::class  => 'Ticket',
            ChangeTask::class  => 'Change',
            ProblemTask::class => 'Problem',
            default            => '',
        };

        if ($parent_itemtype === '') {
            return;
        }

        self::processTaskSequenceRules($item, $parent_itemtype);
    }

    /**
     * Processa as regras de negócios do tipo pai (Ticket/Change/Problem) passando somente os campos pellissariplus_task_* como input, para que apenas regras com nossos critérios disparem.
     *
     * @param TicketTask|ChangeTask|ProblemTask $item
     */
    private static function processTaskSequenceRules($item, string $parent_itemtype): void
    {
        $collection = match ($parent_itemtype) {
            'Ticket'  => new RuleTicketCollection(),
            'Change'  => new RuleChangeCollection(),
            'Problem' => new RuleProblemCollection(),
            default   => null,
        };

        if ($collection === null) {
            return;
        }

        $output = $collection->processAllRules(
            [
                'pellissariplus_task_status'   => (int) ($item->fields['state'] ?? self::STATE_TODO),
                'pellissariplus_task_template' => (int) ($item->fields['tasktemplates_id'] ?? 0),
                'pellissariplus_task_category' => (int) ($item->fields['taskcategories_id'] ?? 0),
            ],
            [],
            ['task' => $item]
        );

        $templates = $output['_tasktemplates_id'] ?? [];
        if (!is_array($templates)) {
            $templates = [$templates];
        }
        foreach ($templates as $template_id) {
            $template_id = (int) $template_id;
            if ($template_id > 0) {
                self::createNextTaskFromTemplate($item, $template_id);
            }
        }
    }

    /**
     * Cria a próxima tarefa a partir de um Modelo de tarefa (TaskTemplate) nativo, aplicando conteúdo, categoria e duração definidos no modelo.
     *
     * @param TicketTask|ChangeTask|ProblemTask $source_task
     */
    public static function createNextTaskFromTemplate($source_task, int $template_id): void
    {
        $source_fk = match (get_class($source_task)) {
            TicketTask::class  => 'tickets_id',
            ChangeTask::class  => 'changes_id',
            ProblemTask::class => 'problems_id',
            default            => null,
        };

        if ($source_fk === null) {
            return;
        }

        $parent_id = (int) ($source_task->fields[$source_fk] ?? 0);
        if ($parent_id <= 0) {
            return;
        }

        $template = new \TaskTemplate();
        if (!$template->getFromDB($template_id)) {
            return;
        }

        $content = (string) ($template->fields['content'] ?? '');
        if (trim(strip_tags($content)) === '') {
            $tpl_name = (string) ($template->fields['name'] ?? '');
            $content  = $tpl_name !== ''
                ? $tpl_name
                : __('Task created automatically by a business rule', 'pellissariplus');
        }

        $input = [
            $source_fk          => $parent_id,
            'tasktemplates_id'  => $template_id,
            'taskcategories_id' => (int) ($template->fields['taskcategories_id'] ?? 0),
            'content'           => $content,
            'actiontime'        => (int) ($template->fields['actiontime'] ?? 0),
            'is_private'        => (int) ($template->fields['is_private'] ?? 0),
            'state'             => self::STATE_TODO,
            '_no_reopen'        => true,
        ];

        $target_itemtype = get_class($source_task);
        $task   = new $target_itemtype();
        $new_id = $task->add($input);

        if ($new_id) {
            self::$lastSequenceCreated++;
        }

        if (!$new_id) {
            \Toolbox::logInFile(
                'pellissariplus',
                sprintf(
                    "TaskManager: failed to create next task from template (source=%s id=%d, template=%d).\n",
                    get_class($source_task),
                    (int) ($source_task->fields['id'] ?? 0),
                    $template_id
                )
            );
        }
    }

    /**
     * Conclui uma tarefa via AJAX: altera state → Done, registra actiontime e atualiza o conteúdo se uma nota foi fornecida.
     *
     * @param TicketTask|ChangeTask|ProblemTask|null $preloaded_task Tarefa já carregada pelo caller (evita query dupla).
     * @return array{success: bool, message: string, state?: int}
     */
    public static function completeTask(string $itemtype, int $items_id, array $input, array $files = [], $preloaded_task = null): array
    {
        if (!in_array($itemtype, self::getTaskTypes(), true)) {
            return ['success' => false, 'message' => 'Invalid item type.'];
        }

        if ($preloaded_task !== null && $preloaded_task instanceof $itemtype) {
            $task = $preloaded_task;
        } else {
            /** @var TicketTask $task */
            $task = new $itemtype();
            if (!$task->getFromDB($items_id)) {
                return ['success' => false, 'message' => __('Task not found.', 'pellissariplus')];
            }
        }

        if (!self::canUserComplete($task)) {
            return ['success' => false, 'message' => __('Access denied.', 'pellissariplus')];
        }

        $hours      = max(0, (int) ($input['hours']   ?? 0));
        $minutes    = max(0, (int) ($input['minutes'] ?? 0));
        $seconds    = $hours * 3600 + $minutes * 60;
        $note       = trim((string) ($input['content'] ?? ''));
        $attachment = $files['attachment'] ?? [];

        $tpl_flags = self::resolveTemplateFlags($itemtype, $task);
        if ($tpl_flags['require_note'] && $note === '') {
            return ['success' => false, 'message' => __('The completion note is required.', 'pellissariplus')];
        }
        if ($tpl_flags['require_time'] && $seconds === 0) {
            return ['success' => false, 'message' => __('Time spent is required.', 'pellissariplus')];
        }
        if ($tpl_flags['require_attachment'] && empty($attachment['tmp_name'])) {
            global $DB;
            $existing = (int) $DB->request([
                'COUNT' => 'cpt',
                'FROM'  => \Document_Item::getTable(),
                'WHERE' => ['itemtype' => $itemtype, 'items_id' => $items_id],
            ])->current()['cpt'];
            if ($existing === 0) {
                return ['success' => false, 'message' => __('An attachment is required.', 'pellissariplus')];
            }
        }

        $update = ['id' => $items_id, 'state' => self::STATE_DONE];
        if ($seconds > 0) {
            $update['actiontime'] = $seconds;
        }
        if ($note !== '') {
            // Mantém a descrição original e acrescenta a descrição da conclusão abaixo.
            $original = (string) ($task->fields['content'] ?? '');
            $block    = '<p><strong>' . htmlescape(__('Completion description', 'pellissariplus')) . ':</strong></p>'
                . '<p>' . nl2br(htmlescape(mb_substr($note, 0, 10000))) . '</p>';
            $update['content'] = trim($original) === '' ? $block : $original . '<hr>' . $block;
        }

        $has_attachment = !empty($attachment['tmp_name']);
        if ($has_attachment) {
            if (!\Document::canCreate() || !\Document_Item::canCreate()) {
                return ['success' => false, 'message' => __('Access denied.', 'pellissariplus')];
            }
            if ((int) ($attachment['size'] ?? 0) > self::MAX_ATTACHMENT_BYTES) {
                return ['success' => false, 'message' => __('The attachment is too large.', 'pellissariplus')];
            }
        }

        self::$lastSequenceCreated = 0;

        if (!$task->update($update)) {
            return ['success' => false, 'message' => __('Could not update the task.', 'pellissariplus')];
        }

        // O anexo só é gravado depois do update bem-sucedido (evita documento órfão).
        if ($has_attachment) {
            self::attachFile($itemtype, $items_id, $attachment, $tpl_flags['_entities_id'] ?? 0);
        }

        $new_state = self::STATE_DONE;
        return [
            'success'       => true,
            'message'       => __('Task completed.', 'pellissariplus'),
            'state'         => $new_state,
            'state_label'   => self::getStateLabel($new_state),
            'state_class'   => self::getStateClass($new_state),
            'state_icon'    => self::getStateIcon($new_state),
            'reopen_label'  => __('Reopen', 'pellissariplus'),

            'created_next'  => self::$lastSequenceCreated > 0,
            'csrf_token'    => Session::getNewCSRFToken(),
        ];
    }

    /**
     * Retorna os flags do template de conclusão para a entidade do item pai da tarefa.
     *
     * @param TicketTask|ChangeTask|ProblemTask $task
     * @return array{require_note: bool, require_attachment: bool, require_time: bool, _entities_id: int}
     */
    private static function resolveTemplateFlags(string $itemtype, $task): array
    {
        static $cache = [];

        $parent_map = [
            TicketTask::class   => ['Ticket',  'tickets_id'],
            ChangeTask::class   => ['Change',  'changes_id'],
            ProblemTask::class  => ['Problem', 'problems_id'],
        ];
        $entities_id = 0;
        $p = $parent_map[$itemtype] ?? null;
        if ($p !== null) {
            [$parent_class, $parent_fk] = $p;
            $parent_id = (int) ($task->fields[$parent_fk] ?? 0);
            $cache_key = $parent_class . ':' . $parent_id;
            if (!isset($cache[$cache_key])) {
                $parent_obj = new $parent_class();
                $cache[$cache_key] = $parent_obj->getFromDB($parent_id)
                    ? (int) $parent_obj->fields['entities_id']
                    : 0;
            }
            $entities_id = $cache[$cache_key];
        }

        $flags = TaskCompletionTemplate::getForEntity($entities_id);
        $flags['_entities_id'] = $entities_id;
        return $flags;
    }

    /**
     * Nome do arquivo enviado sem diretórios nem caracteres de controle, para montar o caminho em GLPI_TMP_DIR.
     *
     * @psalm-taint-escape file
     */
    private static function uploadFileName(string $name): string
    {
        $name = substr(basename((string) preg_replace('/[\x00-\x1F\x7F]/', '', $name)), 0, 255);
        return ($name === '' || $name === '.' || $name === '..') ? 'attachment' : $name;
    }

    /**
     * Vincula um arquivo enviado via upload à tarefa usando o sistema de documentos do GLPI.
     *
     * @param int $entities_id Entidade do ticket/chamado pai (não a da sessão ativa).
     */
    private static function attachFile(string $itemtype, int $items_id, array $file, int $entities_id): void
    {
        if (empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            return;
        }

        $safe_name = self::uploadFileName((string) ($file['name'] ?? ''));

        $prefix   = bin2hex(random_bytes(8));
        $tmp_dest = GLPI_TMP_DIR . '/' . $prefix . '_' . $safe_name;

        if (!move_uploaded_file($file['tmp_name'], $tmp_dest)) {
            return;
        }

        $doc = new \Document();
        $doc_id = $doc->add([
            'name'               => $safe_name,
            '_filename'          => [$prefix . '_' . $safe_name],
            '_prefix_filename'   => [$prefix . '_'],
            'entities_id'        => $entities_id,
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
            'entities_id'  => $entities_id,
        ]);
    }

    /**
     * O usuário atual pode concluir / editar / excluir esta tarefa? Delega ao método canUpdate() nativo do GLPI.
     *
     * @param TicketTask|ChangeTask|ProblemTask $task
     */
    public static function canUserComplete($task): bool
    {
        if (Session::isCron()) {
            return false;
        }

        return $task->canUpdateItem() || (method_exists($task, 'canChangeState') && $task->canChangeState());
    }

    /**
     * Disparado pelo hook POST_SHOW_ITEM para cada item da timeline.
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

        static $parent_entity_cache = [];
        static $entity_flags_cache  = [];

        $parent_map = [
            TicketTask::class   => ['Ticket',  'tickets_id'],
            ChangeTask::class   => ['Change',  'changes_id'],
            ProblemTask::class  => ['Problem', 'problems_id'],
        ];
        $entities_id = 0;
        $p = $parent_map[get_class($item)] ?? null;
        if ($p !== null) {
            [$parent_class, $parent_fk] = $p;
            $parent_id  = (int) ($item->fields[$parent_fk] ?? 0);
            $cache_key  = $parent_class . ':' . $parent_id;
            if (!isset($parent_entity_cache[$cache_key])) {
                $parent_obj = new $parent_class();
                $parent_entity_cache[$cache_key] = ($parent_id > 0 && $parent_obj->getFromDB($parent_id))
                    ? (int) $parent_obj->fields['entities_id']
                    : 0;
            }
            $entities_id = $parent_entity_cache[$cache_key];
        }
        if ($entities_id === 0) {
            $entities_id = (int) ($_SESSION['glpiactive_entity'] ?? 0);
        }

        if (!isset($entity_flags_cache[$entities_id])) {
            $entity_flags_cache[$entities_id] = TaskCompletionTemplate::getForEntity($entities_id);
        }
        $tpl_flags = $entity_flags_cache[$entities_id];
        $req_note       = $tpl_flags['require_note']       ? 1 : 0;
        $req_attachment = $tpl_flags['require_attachment']  ? 1 : 0;
        $req_time       = $tpl_flags['require_time']        ? 1 : 0;

        $renderer = new TaskCardRenderer();
        $renderer->renderActionBar($item, [
            'state'          => $state,
            'items_id'       => $items_id,
            'it_attr'        => htmlescape($itemtype),
            'can_act'        => $can_act,
            'is_pending'     => self::isPending($item),
            'pending_task_only' => self::isPendingTaskOnly($item),
            'req_note'       => $req_note,
            'req_attachment' => $req_attachment,
            'req_time'       => $req_time,
            'card_csrf'      => htmlescape(Session::getNewCSRFToken()),
        ]);
        $renderer->renderSharedModalsOnce();
    }

    /** Rótulo de estado para exibição no badge. */
    public static function getStateLabel(int $state): string
    {
        return match ($state) {
            self::STATE_DONE => __('Done', 'pellissariplus'),
            self::STATE_INFO => __('Information', 'pellissariplus'),
            default          => __('To do', 'pellissariplus'),
        };
    }

    public static function getStateClass(int $state): string
    {
        return match ($state) {
            self::STATE_DONE => 'bg-success-lt text-success',
            self::STATE_INFO => 'bg-azure-lt text-azure',
            default          => 'bg-orange-lt text-orange',
        };
    }

    /** Ícone Tabler (HTML seguro, gerado pelo plugin) para o badge de estado. */
    public static function getStateIcon(int $state): string
    {
        return match ($state) {
            self::STATE_DONE => '<i class="ti ti-circle-check"></i> ',
            self::STATE_INFO => '<i class="ti ti-info-circle"></i> ',
            default          => '<i class="ti ti-clock"></i> ',
        };
    }
}
