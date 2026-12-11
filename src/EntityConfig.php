<?php

/** Feature flags por entidade, com herança do pai. NULL = herdar do pai (ou do global se raiz). */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Entity;
use Html;
use Session;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\PluginConfig;
use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;

class EntityConfig extends CommonGLPI
{
    public const TABLE = 'glpi_plugin_pellissariplus_entityconfigs';

    public static function getTypeName($nb = 0)
    {
        return __('Pellissari Plus', 'pellissariplus');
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
        if (isset($_POST['_refactory_entity_update'])) {
            self::saveForEntity($entities_id, $_POST);
            Session::addMessageAfterRedirect(
                htmlescape(__('Configuration saved.', 'pellissariplus')),
                false,
                INFO
            );
            Html::back();
            return;
        }

        $current       = self::loadForEntity($entities_id);
        $parent_values = self::resolveParentValues($entities_id);
        $template_id   = self::getTaskCompletionTemplateId($entities_id);

        $template_dropdown = TaskCompletionTemplate::dropdown([
            'name'       => 'task_completion_templates_id',
            'value'      => $template_id,
            'display'    => false,
            'emptylabel' => __('No template (all fields optional)', 'pellissariplus'),
        ]);

        TemplateRenderer::getInstance()->display('@pellissariplus/entity_config.html.twig', [
            'entities_id'       => $entities_id,
            'csrf'              => Session::getNewCSRFToken(),
            'template_id'       => $template_id,
            'template_dropdown' => $template_dropdown,
        ]);
    }

    /**
     * Carrega os flags desta entidade (sem herança). NULL = herdar.
     *
     * @return array<string, string|null>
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
        foreach (array_keys(Settings::getFeatureFlags()) as $key) {
            $result[$key] = ($row[$key] !== null && $row[$key] !== '')
                ? (string) $row[$key]
                : null;
        }
        return $result;
    }

    /**
     * Valor herdado do pai para cada feature (sem contar esta entidade).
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
     * Valor efetivo (com herança completa) para cada feature.
     *
     * @return array<string, string>
     */
    public static function resolveEffectiveValues(int $entities_id): array
    {
        global $DB;

        static $cache = [];
        if (isset($cache[$entities_id])) {
            return $cache[$entities_id];
        }

        $keys     = array_keys(Settings::getFeatureFlags());
        $table_ok = $DB->tableExists(self::TABLE);
        $result   = [];

        if ($table_ok) {

            $ancestor_ids = array_keys(getAncestorsOf('glpi_entities', $entities_id));
            $check_ids    = array_merge([$entities_id], $ancestor_ids);

            $rows_by_entity = [];
            foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['entities_id' => $check_ids]]) as $row) {
                $rows_by_entity[(int) $row['entities_id']] = $row;
            }

            foreach ($check_ids as $eid) {
                $row = $rows_by_entity[$eid] ?? null;
                if ($row !== null) {
                    foreach ($keys as $key) {
                        if (!isset($result[$key]) && isset($row[$key]) && $row[$key] !== null && $row[$key] !== '') {
                            $result[$key] = (string) $row[$key];
                        }
                    }
                }
                if (count($result) >= count($keys)) {
                    break;
                }
            }
        }

        $global = self::getGlobalDefaults();
        foreach ($keys as $key) {
            $result[$key] ??= $global[$key] ?? '1';
        }

        $cache[$entities_id] = $result;
        return $result;
    }

    /**
     * @return array<string, string>
     */
    private static function getGlobalDefaults(): array
    {
        $all    = Settings::getAll();
        $result = [];
        foreach (array_keys(Settings::getFeatureFlags()) as $key) {
            $result[$key] = $all[$key] ?? '1';
        }
        return $result;
    }

    /** Salva apenas o task_completion_templates_id para uma entidade. */
    public static function saveTaskTemplate(int $entities_id, int $template_id): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return false;
        }

        $DB->doQuery(
            'INSERT INTO `' . self::TABLE . '`
                (`entities_id`, `task_completion_templates_id`)
             VALUES (' . $entities_id . ', ' . $template_id . ')
             ON DUPLICATE KEY UPDATE `task_completion_templates_id` = VALUES(`task_completion_templates_id`)'
        );

        return $DB->errno() === 0;
    }

    /** Retorna o task_completion_templates_id definido para uma entidade (sem herança). */
    public static function getTaskCompletionTemplateId(int $entities_id): int
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return 0;
        }

        if (!$DB->fieldExists(self::TABLE, 'task_completion_templates_id')) {
            return 0;
        }

        $row = $DB->request([
            'SELECT' => ['task_completion_templates_id'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['entities_id' => $entities_id],
            'LIMIT'  => 1,
        ])->current();

        return (int) ($row['task_completion_templates_id'] ?? 0);
    }

    /** Valor efetivo de uma única feature para uma entidade. */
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

        $keys = array_keys(Settings::getFeatureFlags());
        $row  = ['entities_id' => $entities_id];

        foreach ($keys as $key) {
            if (isset($input["_inherit_{$key}"]) && $input["_inherit_{$key}"] === '1') {
                $row[$key] = null;
            } elseif (isset($input[$key])) {
                $row[$key] = '1';
            } elseif (isset($input["_defined_{$key}"])) {
                $row[$key] = '0';
            } else {
                $row[$key] = null;
            }
        }

        if ($DB->fieldExists(self::TABLE, 'task_completion_templates_id')) {
            $row['task_completion_templates_id'] = (int) ($input['task_completion_templates_id'] ?? 0);
        }

        $cols    = implode(', ', array_map(static fn($k) => "`$k`", array_keys($row)));
        $vals    = implode(', ', array_map(static fn($v) => $v === null ? 'NULL' : (int) $v, $row));
        $updates = implode(', ', array_map(
            static fn($k) => "`$k` = VALUES(`$k`)",
            array_filter(array_keys($row), static fn($k) => $k !== 'entities_id')
        ));
        $DB->doQuery("INSERT INTO `" . self::TABLE . "` ($cols) VALUES ($vals) ON DUPLICATE KEY UPDATE $updates");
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
                `feature_planning` tinyint(1) NULL DEFAULT NULL,
                `feature_reservations` tinyint(1) NULL DEFAULT NULL,
                `task_completion_templates_id` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entities_id` (`entities_id`),
                KEY `task_completion_templates_id` (`task_completion_templates_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        foreach (['feature_planning', 'feature_reservations'] as $col) {
            if (!$DB->fieldExists($table, $col)) {
                $DB->doQuery("ALTER TABLE `$table` ADD COLUMN `$col` tinyint(1) NULL DEFAULT NULL");
            }
        }
        if (!$DB->fieldExists($table, 'task_completion_templates_id')) {
            $DB->doQuery("ALTER TABLE `$table` ADD COLUMN `task_completion_templates_id` int {$sign} NOT NULL DEFAULT 0");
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
