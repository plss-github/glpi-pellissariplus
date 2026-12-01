<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Configuração de regras de conclusão por categoria de tarefa.
 *
 * Exemplo de uso: exigir anexo antes de concluir tarefas da categoria "Relatório
 * de visita". Administrado na aba "Tarefas" da configuração do plugin.
 */

namespace GlpiPlugin\Refactorytools;

use CommonGLPI;
use Config;
use Session;
use Glpi\Application\View\TemplateRenderer;

class TaskCategoryConfig extends CommonGLPI
{
    public const TABLE = 'glpi_plugin_refactorytools_taskcategoryconfigs';

    // -----------------------------------------------------------------
    // Data access
    // -----------------------------------------------------------------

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

        $data = [
            'taskcategories_id'            => $taskcategories_id,
            'require_attachment_on_complete' => (int) ($config['require_attachment_on_complete'] ?? 0),
        ];

        $exists = (int) $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE,
            'WHERE' => ['taskcategories_id' => $taskcategories_id],
        ])->current()['cpt'];

        if ($exists > 0) {
            $DB->update(self::TABLE, $data, ['taskcategories_id' => $taskcategories_id]);
        } else {
            $DB->insert(self::TABLE, $data);
        }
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

    // -----------------------------------------------------------------
    // Admin UI: tab na configuração do plugin
    // -----------------------------------------------------------------

    public static function getTypeName($nb = 0)
    {
        return __('Task rules', 'refactorytools');
    }

    public static function getIcon(): string
    {
        return 'ti ti-checklist';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Config || $item instanceof \TaskCategory) {
            return self::createTabEntry(self::getTypeName(), 0, get_class($item), self::getIcon());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof \TaskCategory) {
            $cat_id     = (int) $item->getID();
            $categories = [$cat_id => $item->getName()];
            $configs    = self::getAllConfigs();

            TemplateRenderer::getInstance()->display('@refactorytools/task_category_config.html.twig', [
                'categories' => $categories,
                'configs'    => $configs,
                'csrf'       => Session::getNewCSRFToken(),
            ]);
            return true;
        }

        if (!($item instanceof Config)) {
            return false;
        }

        if (isset($_POST['_rt_task_category_save'])) {
            $category_id = (int) ($_POST['taskcategories_id'] ?? 0);
            if ($category_id > 0) {
                self::saveForCategory($category_id, [
                    'require_attachment_on_complete' => isset($_POST['require_attachment_on_complete']) ? 1 : 0,
                ]);
                Session::addMessageAfterRedirect(
                    htmlescape(__('Configuration saved.', 'refactorytools')),
                    false,
                    INFO
                );
            }
        }

        // Carrega categorias para o dropdown
        $categories = [];
        global $DB;
        foreach ($DB->request([
            'FROM'  => 'glpi_taskcategories',
            'WHERE' => getEntitiesRestrictCriteria('glpi_taskcategories', '', '', true),
            'ORDER' => 'name',
        ]) as $row) {
            $categories[(int) $row['id']] = $row['name'];
        }

        $configs = self::getAllConfigs();

        TemplateRenderer::getInstance()->display('@refactorytools/task_category_config.html.twig', [
            'categories' => $categories,
            'configs'    => $configs,
            'csrf'       => Session::getNewCSRFToken(),
        ]);

        return true;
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
