<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Feature flags por entidade, com herança do pai.
 * NULL = herdar do pai (ou do global se raiz).
 */

namespace GlpiPlugin\Refactorytools;

use CommonGLPI;
use Entity;
use Html;
use Session;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Refactorytools\PluginConfig;
use GlpiPlugin\Refactorytools\TaskCompletionTemplate;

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
        $template_id   = self::getTaskCompletionTemplateId($entities_id);

        // 'display' => false retorna a string em vez de fazer echo
        $template_dropdown = TaskCompletionTemplate::dropdown([
            'name'       => 'task_completion_templates_id',
            'value'      => $template_id,
            'display'    => false,
            'emptylabel' => __('No template (all fields optional)', 'refactorytools'),
        ]);

        TemplateRenderer::getInstance()->display('@refactorytools/entity_config.html.twig', [
            'entities_id'        => $entities_id,
            'current'            => $current,
            'parent_values'      => $parent_values,
            'features'           => PluginConfig::getFeatureCards(),
            'csrf'               => Session::getNewCSRFToken(),
            'template_id'        => $template_id,
            'template_dropdown'  => $template_dropdown,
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

        $keys    = array_keys(Settings::getFeatureFlags());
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
                        if (!isset($result[$key]) && $row[$key] !== null && $row[$key] !== '') {
                            $result[$key] = (string) $row[$key];
                        }
                    }
                }
            }

            if (count($result) >= count($keys) || $current_id === 0) {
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
                $result[$key] = $global[$key] ?? '1';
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
        foreach (array_keys(Settings::getFeatureFlags()) as $key) {
            $result[$key] = $all[$key] ?? '1';
        }
        return $result;
    }

    /**
     * Disparado pelo hook POST_SHOW_ITEM para a entidade.
     * Injeta um bloco oculto com o dropdown de modelo de tarefa; o JS o move
     * para dentro da seção "Configuração dos padrões" da aba Assistência.
     *
     * @param array{item: object, options: array} $params
     */
    public static function postShowItem(array $params): void
    {
        $item = $params['item'] ?? null;
        if (!($item instanceof \Entity)) {
            return;
        }
        if (!Session::haveRight('config', \UPDATE)) {
            return;
        }

        $entities_id = (int) $item->getID();
        $template_id = self::getTaskCompletionTemplateId($entities_id);
        $label       = htmlescape(__('Default task template', 'refactorytools'));
        $ajax_url    = htmlescape(
            ($GLOBALS['CFG_GLPI']['root_doc'] ?? '') . '/plugins/refactorytools/ajax/entity_task_template.php'
        );

        echo '<div id="rt-entity-tpl-data"'
            . ' data-entities-id="' . $entities_id . '"'
            . ' data-label="' . $label . '"'
            . ' data-ajax-url="' . $ajax_url . '"'
            . ' style="display:none">';
        // 'display' => false retorna a string em vez de fazer echo
        echo TaskCompletionTemplate::dropdown([
            'name'       => 'rt_task_completion_templates_id',
            'value'      => $template_id,
            'display'    => false,
            'emptylabel' => htmlescape(__('No template (all fields optional)', 'refactorytools')),
        ]);
        echo '</div>';
    }

    /**
     * Salva apenas o task_completion_templates_id para uma entidade.
     */
    public static function saveTaskTemplate(int $entities_id, int $template_id): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return false;
        }

        $exists = (int) $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE,
            'WHERE' => ['entities_id' => $entities_id],
        ])->current()['cpt'];

        if ($exists > 0) {
            $ok = $DB->update(self::TABLE, ['task_completion_templates_id' => $template_id], ['entities_id' => $entities_id]);
        } else {
            $ok = $DB->insert(self::TABLE, ['entities_id' => $entities_id, 'task_completion_templates_id' => $template_id]);
        }

        return (bool) $ok;
    }

    /**
     * Retorna o task_completion_templates_id definido para uma entidade (sem herança).
     */
    public static function getTaskCompletionTemplateId(int $entities_id): int
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return 0;
        }

        // coluna pode não existir se a migration ainda não rodou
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

    /**
     * Valor efetivo de uma única feature para uma entidade.
     */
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
                `feature_planning` tinyint(1) NULL DEFAULT NULL,
                `feature_reservations` tinyint(1) NULL DEFAULT NULL,
                `task_completion_templates_id` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `entities_id` (`entities_id`),
                KEY `task_completion_templates_id` (`task_completion_templates_id`)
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
