<?php

/** Configuração de regras de conclusão por categoria de tarefa. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;

class TaskCategoryConfig extends CommonGLPI
{
    public const TABLE = 'glpi_plugin_pellissariplus_taskcategoryconfigs';

    /**
     * Configuração de uma categoria (ou defaults se não houver registro).
     *
     * @return array{require_attachment_on_complete: bool}
     */
    public static function getForCategory(int $taskcategories_id): array
    {
        global $DB;

        $defaults = ['require_attachment_on_complete' => false];

        if (!$DB->tableExists(self::TABLE)) {
            return $defaults;
        }

        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['taskcategories_id' => $taskcategories_id],
            'LIMIT' => 1,
        ])->current();

        if (!$row) {
            return $defaults;
        }

        return [
            'require_attachment_on_complete' => (bool) $row['require_attachment_on_complete'],
        ];
    }

    /**
     * Salva a configuração de uma categoria.
     *
     * @param array{require_attachment_on_complete?: bool|int} $config
     */
    public static function saveForCategory(int $taskcategories_id, array $config): void
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return;
        }

        $val = (int) ($config['require_attachment_on_complete'] ?? 0);

        $DB->doQuery(
            'INSERT INTO `' . self::TABLE . '`
                (`taskcategories_id`, `require_attachment_on_complete`)
             VALUES (' . (int) $taskcategories_id . ', ' . $val . ')
             ON DUPLICATE KEY UPDATE `require_attachment_on_complete` = VALUES(`require_attachment_on_complete`)'
        );
    }

    /**
     * Todas as configurações em vigor (somente categorias com config não-padrão).
     *
     * @return array<int, array{require_attachment_on_complete: bool}>
     */
    public static function getAllConfigs(): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }

        $result = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'LIMIT' => 500]) as $row) {
            $result[(int) $row['taskcategories_id']] = [
                'require_attachment_on_complete' => (bool) $row['require_attachment_on_complete'],
            ];
        }
        return $result;
    }

    public static function getTypeName($nb = 0)
    {
        return __('Task rules', 'pellissariplus');
    }

    public static function getIcon(): string
    {
        return 'ti ti-checklist';
    }

    /** Renderiza o campo "exigir anexo" injetado no formulário nativo da categoria de tarefa (hook post_item_form). */
    public static function showFormField(int $taskcategories_id): void
    {
        TemplateRenderer::getInstance()->display('@pellissariplus/task_category_field.html.twig', [
            'required' => $taskcategories_id > 0
                ? self::getForCategory($taskcategories_id)['require_attachment_on_complete']
                : false,
        ]);
    }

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
                `taskcategories_id` int {$sign} NOT NULL,
                `require_attachment_on_complete` tinyint(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `taskcategories_id` (`taskcategories_id`)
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
