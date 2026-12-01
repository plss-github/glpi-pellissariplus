<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Tarefas sequenciais: ao concluir uma tarefa de categoria X, cria
 * automaticamente uma nova tarefa de categoria Y no mesmo chamado/mudança.
 *
 * A sequência é: (tipo_origem, categoria_origem) → (tipo_destino, categoria_destino).
 * Se o item pai for um Ticket, a próxima tarefa é criada como TicketTask, etc.
 */

namespace GlpiPlugin\Refactorytools;

use TicketTask;
use ChangeTask;
use ProblemTask;
use Session;

class TaskSequence
{
    public const TABLE = 'glpi_plugin_refactorytools_tasksequences';

    // -----------------------------------------------------------------
    // Trigger
    // -----------------------------------------------------------------

    /**
     * Verifica se há sequências configuradas para esta tarefa concluída
     * e cria as próximas tarefas no mesmo item pai.
     *
     * @param TicketTask|ChangeTask|ProblemTask $item
     */
    public static function triggerNext($item): void
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return;
        }

        $itemtype    = get_class($item);
        $category_id = (int) ($item->fields['taskcategories_id'] ?? 0);

        $rows = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => [
                'source_itemtype'           => $itemtype,
                'source_taskcategories_id'  => $category_id,
                'is_active'                 => 1,
            ],
        ]);

        foreach ($rows as $seq) {
            self::createNextTask($item, $seq);
        }
    }

    /**
     * Cria a próxima tarefa no mesmo item pai (Ticket / Change / Problem).
     *
     * @param TicketTask|ChangeTask|ProblemTask $source_task
     * @param array<string, mixed>              $sequence
     */
    private static function createNextTask($source_task, array $sequence): void
    {
        $target_itemtype = $sequence['target_itemtype'] ?? get_class($source_task);

        if (!in_array($target_itemtype, TaskManager::getTaskTypes(), true)) {
            return;
        }

        // A FK para encontrar o parent_id deve vir do tipo-FONTE, não do
        // tipo-destino. Para sequências cross-type (TicketTask → ChangeTask) o
        // parent_id do source não é transferível; logamos e abortamos.
        $source_fk = self::getParentFk(get_class($source_task));
        $parent_fk = self::getParentFk($target_itemtype);
        if ($source_fk === null || $parent_fk === null) {
            return;
        }
        if ($source_fk !== $parent_fk) {
            \Toolbox::logInFile(
                'refactorytools',
                sprintf(
                    "TaskSequence: cross-type sequence (%s → %s) is not supported — parent item types differ.\n",
                    get_class($source_task),
                    $target_itemtype
                )
            );
            return;
        }

        // ID do item pai (Ticket, Change, Problem)
        $parent_id = (int) ($source_task->fields[$source_fk] ?? 0);
        if ($parent_id <= 0) {
            return;
        }

        $delay_minutes = max(0, (int) ($sequence['delay_minutes'] ?? 0));
        $begin = date('Y-m-d H:i:s', time() + $delay_minutes * 60);

        $input = [
            $parent_fk                   => $parent_id,
            'taskcategories_id'          => (int) ($sequence['target_taskcategories_id'] ?? 0),
            'content'                    => $sequence['target_content'] ?? '',
            'users_id_tech'              => (int) ($sequence['target_users_id_tech'] ?? 0),
            'groups_id_tech'             => (int) ($sequence['target_groups_id_tech'] ?? 0),
            'state'                      => TaskManager::STATE_TODO,
            'begin'                      => $begin,
            'is_private'                 => (int) ($sequence['is_private'] ?? 0),
            '_no_reopen'                 => true, // não reabre o chamado
        ];

        $task   = new $target_itemtype();
        $new_id = $task->add($input);
        if (!$new_id) {
            \Toolbox::logInFile(
                'refactorytools',
                sprintf(
                    "TaskSequence: failed to create next task (sequence id=%d, %s parent=%d).\n",
                    (int) ($sequence['id'] ?? 0),
                    $target_itemtype,
                    $parent_id
                )
            );
        }
    }

    /**
     * @return string|null  nome da FK para o item pai
     */
    private static function getParentFk(string $itemtype): ?string
    {
        return match ($itemtype) {
            TicketTask::class  => 'tickets_id',
            ChangeTask::class  => 'changes_id',
            ProblemTask::class => 'problems_id',
            default            => null,
        };
    }

    // -----------------------------------------------------------------
    // Data access
    // -----------------------------------------------------------------

    /**
     * @return list<array<string, mixed>>
     */
    public static function getAll(int $entities_id = 0): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }

        $where = $entities_id > 0 ? ['entities_id' => $entities_id] : [];

        return iterator_to_array($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => $where,
            'ORDER' => 'name',
            'LIMIT' => 500,
        ]));
    }

    public static function save(array $input): int|false
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return false;
        }

        $allowed = [
            'entities_id', 'name', 'is_active',
            'source_itemtype', 'source_taskcategories_id',
            'target_itemtype', 'target_taskcategories_id',
            'target_content', 'target_users_id_tech', 'target_groups_id_tech',
            'delay_minutes', 'is_private',
        ];

        $data = [];
        foreach ($allowed as $k) {
            if (array_key_exists($k, $input)) {
                $data[$k] = $input[$k];
            }
        }

        if (isset($input['id']) && (int) $input['id'] > 0) {
            $DB->update(self::TABLE, $data, ['id' => (int) $input['id']]);
            return (int) $input['id'];
        }

        $DB->insert(self::TABLE, $data);
        return $DB->insertId();
    }

    public static function delete(int $id): void
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['id' => $id]);
        }
    }

    // -----------------------------------------------------------------
    // Install / uninstall
    // -----------------------------------------------------------------

    public static function install(\Migration $migration): void
    {
        global $DB;

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();
        $table     = self::TABLE;

        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `is_recursive` tinyint(1) NOT NULL DEFAULT 0,
                `name` varchar(255) COLLATE {$collation} DEFAULT NULL,
                `is_active` tinyint(1) NOT NULL DEFAULT 1,
                `source_itemtype` varchar(100) COLLATE {$collation} NOT NULL,
                `source_taskcategories_id` int {$sign} NOT NULL DEFAULT 0,
                `target_itemtype` varchar(100) COLLATE {$collation} NOT NULL,
                `target_taskcategories_id` int {$sign} NOT NULL DEFAULT 0,
                `target_content` text COLLATE {$collation},
                `target_users_id_tech` int {$sign} NOT NULL DEFAULT 0,
                `target_groups_id_tech` int {$sign} NOT NULL DEFAULT 0,
                `delay_minutes` int NOT NULL DEFAULT 0,
                `is_private` tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `source` (`source_itemtype`, `source_taskcategories_id`),
                KEY `entities_id` (`entities_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
    }

    public static function uninstall(): void
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            $DB->dropTable(self::TABLE);
        }
    }
}
