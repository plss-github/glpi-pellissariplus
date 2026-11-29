<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Configuração do plugin por entidade, com herança do pai.
 */

namespace GlpiPlugin\Refactorytools;

use CommonGLPI;
use Entity;
use Html;
use Session;
use Glpi\Application\View\TemplateRenderer;

class EntityConfig extends CommonGLPI
{
    public const TABLE = 'glpi_plugin_refactorytools_entityconfigs';

    public static function getTypeName($nb = 0)
    {
        return __('RefactoryTools', 'refactorytools');
    }

    public static function getIcon()
    {
        return 'ti ti-calendar-week';
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof Entity) {
            return self::createTabEntry(self::getTypeName());
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof Entity)) {
            return false;
        }
        self::showForEntity((int) $item->getID());
        return true;
    }

    public static function showForEntity(int $entities_id): void
    {
        if (isset($_POST['_refactorytools_entity_update'])) {
            self::saveForEntity($entities_id, $_POST);
            Session::addMessageAfterRedirect(
                htmlescape(__('Configuration saved.', 'refactorytools')),
                false,
                INFO
            );
            Html::back();
            return;
        }

        $current       = self::loadForEntity($entities_id);
        $parent_values = self::resolveParentValues($entities_id);

        TemplateRenderer::getInstance()->display('@refactorytools/entity_config.html.twig', [
            'entities_id'   => $entities_id,
            'current'       => $current,
            'parent_values' => $parent_values,
            'level_labels'  => Share::getLevelLabels(),
            'mode_labels'   => Settings::getModeLabels(),
            'csrf'          => Session::getNewCSRFToken(),
        ]);
    }

    /**
     * Carrega a linha de config desta entidade (apenas esta, sem herança).
     *
     * @return array<string, string|null>  chave => valor ou null (herdar)
     */
    public static function loadForEntity(int $entities_id): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }

        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['entities_id' => $entities_id],
            'LIMIT' => 1,
        ])->current();

        if (!$row) {
            return [];
        }

        $result = [];
        foreach (Settings::getEntityKeys() as $key) {
            $result[$key] = isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null
                ? (string) $row[$key]
                : null;
        }
        return $result;
    }

    /**
     * Resolve o valor herdado do pai para cada chave (sem contar esta entidade).
     *
     * @return array<string, string>
     */
    public static function resolveParentValues(int $entities_id): array
    {
        $entity = new Entity();
        if (!$entity->getFromDB($entities_id)) {
            return self::getGlobalDefaults();
        }
        $parent_id = (int) $entity->fields['entities_id'];
        return self::resolveEffectiveValues($parent_id);
    }

    /**
     * Resolve o valor efetivo (com herança) para uma entidade.
     *
     * @return array<string, string>
     */
    public static function resolveEffectiveValues(int $entities_id): array
    {
        global $DB;

        $keys    = Settings::getEntityKeys();
        $result  = [];
        $visited = [];

        $current_id = $entities_id;
        while (count($result) < count($keys)) {
            if (in_array($current_id, $visited, true)) {
                break;
            }
            $visited[] = $current_id;

            if ($DB->tableExists(self::TABLE)) {
                $row = $DB->request([
                    'FROM'  => self::TABLE,
                    'WHERE' => ['entities_id' => $current_id],
                    'LIMIT' => 1,
                ])->current();

                if ($row) {
                    foreach ($keys as $key) {
                        if (!isset($result[$key]) && isset($row[$key]) && $row[$key] !== '' && $row[$key] !== null) {
                            $result[$key] = (string) $row[$key];
                        }
                    }
                }
            }

            if (count($result) >= count($keys)) {
                break;
            }

            if ($current_id === 0) {
                break;
            }

            $entity = new Entity();
            if (!$entity->getFromDB($current_id)) {
                break;
            }
            $current_id = (int) $entity->fields['entities_id'];
        }

        $global = self::getGlobalDefaults();
        foreach ($keys as $key) {
            if (!isset($result[$key])) {
                $result[$key] = $global[$key] ?? '';
            }
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private static function getGlobalDefaults(): array
    {
        $all    = Settings::getAll();
        $result = [];
        foreach (Settings::getEntityKeys() as $key) {
            $result[$key] = $all[$key] ?? '';
        }
        return $result;
    }

    public static function getForEntity(string $key, int $entities_id): string
    {
        $values = self::resolveEffectiveValues($entities_id);
        return $values[$key] ?? Settings::get($key);
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function saveForEntity(int $entities_id, array $input): void
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return;
        }

        $keys = Settings::getEntityKeys();
        $row  = ['entities_id' => $entities_id];

        foreach ($keys as $key) {
            if (isset($input["_inherit_{$key}"]) && $input["_inherit_{$key}"] === '1') {
                $row[$key] = null;
                continue;
            }
            if (array_key_exists($key, $input)) {
                $row[$key] = (string) $input[$key];
            } elseif (isset($input["_defined_{$key}"])) {
                $row[$key] = '0';
            } else {
                $row[$key] = null;
            }
        }

        $exists = $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE,
            'WHERE' => ['entities_id' => $entities_id],
        ])->current();

        if ((int) ($exists['cpt'] ?? 0) > 0) {
            $DB->update(self::TABLE, $row, ['entities_id' => $entities_id]);
        } else {
            $DB->insert(self::TABLE, $row);
        }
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
                `entities_id` int {$sign} NOT NULL,
                `team_recursive` tinyint(1) NULL DEFAULT NULL,
                `team_level` varchar(20) COLLATE {$collation} NULL DEFAULT NULL,
                `group_level` varchar(20) COLLATE {$collation} NULL DEFAULT NULL,
                `default_share_level` varchar(20) COLLATE {$collation} NULL DEFAULT NULL,
                `allow_self_request` tinyint(1) NULL DEFAULT NULL,
                `auto_load_team` tinyint(1) NULL DEFAULT NULL,
                `default_mode` varchar(20) COLLATE {$collation} NULL DEFAULT NULL,
                `technician_panel_enabled` tinyint(1) NULL DEFAULT NULL,
                `reservation_allow_edit_all` tinyint(1) NULL DEFAULT NULL,
                `reservation_history_visible_to_all` tinyint(1) NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entities_id` (`entities_id`)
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
