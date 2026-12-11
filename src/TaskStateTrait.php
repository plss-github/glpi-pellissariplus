<?php

/** Lista fixa de ESTADOS de tarefa usada como critério "Status da tarefa" nos módulos de regras de negócios. */

namespace GlpiPlugin\Pellissariplus;

use CommonDropdown;
use Migration;

/**
 * Corpo de TaskState. A classe é declarada em TaskState.php conforme a versão do GLPI
 * (ver Support\Compat): só as propriedades tipadas mudam entre 11 e 12.
 */
trait TaskStateTrait
{
    public const TABLE = 'glpi_plugin_pellissariplus_taskstates';

    public static function getTypeName($nb = 0)
    {
        return _n('Task status', 'Task statuses', $nb, 'pellissariplus');
    }

    public static function getIcon()
    {
        return 'ti ti-flag';
    }

    /** Esta lista é fixa (A fazer / Concluída): nunca exibir o botão "+" de criação dentro do seletor de critério da regra. */
    public static function canCreate(): bool
    {
        return false;
    }

    public static function canView(): bool
    {
        return Right::canManageTaskSettings();
    }

    public static function canUpdate(): bool
    {
        return Right::canManageTaskSettings();
    }

    public static function canPurge(): bool
    {
        return Right::canManageTaskSettings();
    }

    public static function install(Migration $migration): void
    {
        global $DB;

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();
        $table     = self::TABLE;

        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `name` varchar(255) NOT NULL DEFAULT '',
                `comment` text,
                `entities_id` int {$sign} NOT NULL DEFAULT 0,
                `is_recursive` tinyint(1) NOT NULL DEFAULT 1,
                `date_mod` timestamp NULL DEFAULT NULL,
                `date_creation` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `name` (`name`),
                KEY `entities_id` (`entities_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        $seed = [
            TaskManager::STATE_TODO => TaskManager::getStateLabel(TaskManager::STATE_TODO),
            TaskManager::STATE_DONE => TaskManager::getStateLabel(TaskManager::STATE_DONE),
        ];
        foreach ($seed as $id => $name) {
            $exists = (int) $DB->request([
                'COUNT' => 'cpt',
                'FROM'  => $table,
                'WHERE' => ['id' => $id],
            ])->current()['cpt'];
            if ($exists === 0) {
                $DB->insert($table, [
                    'id'            => $id,
                    'name'          => $name,
                    'entities_id'   => 0,
                    'is_recursive'  => 1,
                    'date_mod'      => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
                    'date_creation' => $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s'),
                ]);
            }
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
