<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Modelo de conclusão de tarefa: define quais campos são obrigatórios
 * ao concluir uma tarefa via o modal do plugin.
 *
 * Funciona como um CommonDropdown — pode ser listado em Configuração e
 * atribuído por entidade via EntityConfig.
 */

namespace GlpiPlugin\Refactorytools;

use CommonDropdown;
use Migration;

class TaskCompletionTemplate extends CommonDropdown
{
    public static $rightname = 'config';

    // Q5: GLPI deriva o nome da tabela como glpi_plugin_{plugin}_{lcclassname}s.
    // Para GlpiPlugin\Refactorytools\TaskCompletionTemplate isso seria
    // glpi_plugin_refactorytools_taskcompletiontemplates — igual a TABLE abaixo.
    public const TABLE = 'glpi_plugin_refactorytools_taskcompletiontemplates';

    public static function getTypeName($nb = 0)
    {
        return _n('Task completion template', 'Task completion templates', $nb, 'refactorytools');
    }

    public static function getIcon()
    {
        return 'ti ti-clipboard-check';
    }

    public function getAdditionalFields()
    {
        return [
            [
                'name'  => 'require_note',
                'label' => __('Note required', 'refactorytools'),
                'type'  => 'bool',
            ],
            [
                'name'  => 'require_attachment',
                'label' => __('Attachment required', 'refactorytools'),
                'type'  => 'bool',
            ],
            [
                'name'  => 'require_time',
                'label' => __('Time spent required', 'refactorytools'),
                'type'  => 'bool',
            ],
        ];
    }

    public function rawSearchOptions()
    {
        $tab   = parent::rawSearchOptions();
        $tab[] = [
            'id'       => 10,
            'table'    => self::TABLE,
            'field'    => 'require_note',
            'name'     => __('Note required', 'refactorytools'),
            'datatype' => 'bool',
        ];
        $tab[] = [
            'id'       => 11,
            'table'    => self::TABLE,
            'field'    => 'require_attachment',
            'name'     => __('Attachment required', 'refactorytools'),
            'datatype' => 'bool',
        ];
        $tab[] = [
            'id'       => 12,
            'table'    => self::TABLE,
            'field'    => 'require_time',
            'name'     => __('Time spent required', 'refactorytools'),
            'datatype' => 'bool',
        ];
        return $tab;
    }

    /**
     * Retorna as flags de obrigatoriedade para uma entidade.
     * Busca o template definido no EntityConfig da entidade (com herança).
     *
     * @return array{require_note: bool, require_attachment: bool, require_time: bool}
     */
    public static function getForEntity(int $entities_id): array
    {
        global $DB;

        $defaults = [
            'require_note'       => false,
            'require_attachment' => false,
            'require_time'       => false,
        ];

        if (!$DB->tableExists(EntityConfig::TABLE)) {
            return $defaults;
        }

        // B4: coluna pode não existir se a migration ainda não rodou
        if (!$DB->fieldExists(EntityConfig::TABLE, 'task_completion_templates_id')) {
            return $defaults;
        }

        // Busca com herança de entidade pai
        $current_id = $entities_id;
        $visited    = [];
        while (true) {
            if (in_array($current_id, $visited, true)) {
                break;
            }
            $visited[] = $current_id;

            $row = $DB->request([
                'SELECT' => ['task_completion_templates_id'],
                'FROM'   => EntityConfig::TABLE,
                'WHERE'  => ['entities_id' => $current_id],
                'LIMIT'  => 1,
            ])->current();

            $template_id = (int) ($row['task_completion_templates_id'] ?? 0);
            if ($template_id > 0) {
                $template = new self();
                if ($template->getFromDB($template_id)) {
                    return [
                        'require_note'       => (bool) $template->fields['require_note'],
                        'require_attachment' => (bool) $template->fields['require_attachment'],
                        'require_time'       => (bool) $template->fields['require_time'],
                    ];
                }
            }

            if ($current_id === 0) {
                break;
            }
            $entity = new \Entity();
            if (!$entity->getFromDB($current_id)) {
                break;
            }
            $current_id = (int) $entity->fields['entities_id'];
        }

        return $defaults;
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
                `require_note` tinyint(1) NOT NULL DEFAULT 0,
                `require_attachment` tinyint(1) NOT NULL DEFAULT 0,
                `require_time` tinyint(1) NOT NULL DEFAULT 0,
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

        // Adiciona coluna task_completion_templates_id na EntityConfig se não existe
        $migration->addField(
            EntityConfig::TABLE,
            'task_completion_templates_id',
            "int {$sign} NOT NULL DEFAULT 0"
        );
        $migration->addKey(EntityConfig::TABLE, 'task_completion_templates_id');
    }

    public static function uninstall(): void
    {
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            $DB->dropTable(self::TABLE);
        }
    }
}
