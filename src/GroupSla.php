<?php

/** SLA por grupo: qual SLA de atendimento (TTO) e de solução (TTR) cada grupo técnico assume ao receber um chamado. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\Service\SlaService;

class GroupSla extends CommonGLPI
{
    public const TABLE = 'glpi_plugin_pellissariplus_groupslas';

    /**
     * SLAs configurados para um grupo (0 = o grupo não define esse SLA).
     *
     * @return array{slas_id_tto: int, slas_id_ttr: int}
     */
    public static function getForGroup(int $groups_id): array
    {
        global $DB;

        $defaults = ['slas_id_tto' => 0, 'slas_id_ttr' => 0];
        if ($groups_id <= 0 || !$DB->tableExists(self::TABLE)) {
            return $defaults;
        }

        $row = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['groups_id' => $groups_id],
            'LIMIT' => 1,
        ])->current();

        if (!$row) {
            return $defaults;
        }

        return [
            'slas_id_tto' => (int) $row['slas_id_tto'],
            'slas_id_ttr' => (int) $row['slas_id_ttr'],
        ];
    }

    /** @param array{slas_id_tto?: int, slas_id_ttr?: int} $config */
    public static function saveForGroup(int $groups_id, array $config): void
    {
        global $DB;

        if ($groups_id <= 0 || !$DB->tableExists(self::TABLE)) {
            return;
        }

        $DB->updateOrInsert(self::TABLE, [
            'slas_id_tto' => self::validSla((int) ($config['slas_id_tto'] ?? 0), \SLM::TTO),
            'slas_id_ttr' => self::validSla((int) ($config['slas_id_ttr'] ?? 0), \SLM::TTR),
        ], ['groups_id' => $groups_id]);
    }

    /** SLA existente e do tipo do campo (TTO/TTR); senão 0. */
    private static function validSla(int $slas_id, int $type): int
    {
        $sla = new \SLA();
        return $slas_id > 0 && $sla->getFromDB($slas_id) && (int) $sla->fields['type'] === $type ? $slas_id : 0;
    }

    public static function deleteForGroup(int $groups_id): void
    {
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            $DB->delete(self::TABLE, ['groups_id' => $groups_id]);
        }
    }

    public static function getTypeName($nb = 0)
    {
        return __('Group SLA', 'pellissariplus');
    }

    public static function getIcon(): string
    {
        return 'ti ti-stopwatch';
    }

    /** Campos injetados no formulário nativo do Grupo (hook post_item_form). */
    public static function showFormField(\Group $group): void
    {
        $config = self::getForGroup((int) $group->getID());

        TemplateRenderer::getInstance()->display('@pellissariplus/group_sla_field.html.twig', [
            'slas_id_tto' => $config['slas_id_tto'],
            'slas_id_ttr' => $config['slas_id_ttr'],
            'tto_type'    => \SLM::TTO,
            'ttr_type'    => \SLM::TTR,
            'entity'      => (int) ($group->fields['entities_id'] ?? 0),
        ]);
    }

    public static function install(\Migration $migration): void
    {
        global $DB;

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();

        $table = self::TABLE;
        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `groups_id` int {$sign} NOT NULL DEFAULT 0,
                `slas_id_tto` int {$sign} NOT NULL DEFAULT 0,
                `slas_id_ttr` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `groups_id` (`groups_id`),
                KEY `slas_id_tto` (`slas_id_tto`),
                KEY `slas_id_ttr` (`slas_id_ttr`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        $table = SlaService::TABLE;
        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `tickets_id` int {$sign} NOT NULL DEFAULT 0,
                `groups_id` int {$sign} NOT NULL DEFAULT 0,
                `tto_begin` timestamp NULL DEFAULT NULL,
                `ttr_begin` timestamp NULL DEFAULT NULL,
                `ttr_offset` int NOT NULL DEFAULT 0,
                `date_mod` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `tickets_id` (`tickets_id`),
                KEY `groups_id` (`groups_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        self::installEvents();
    }

    /** Tabela da linha do tempo de SLA (separada: chamada também no upgrade de quem já tem as outras). */
    private static function installEvents(): void
    {
        global $DB;

        $table = SlaService::TABLE_EVENTS;
        if ($DB->tableExists($table)) {
            if (!$DB->fieldExists($table, 'origin')) {
                $DB->doQuery("ALTER TABLE `$table` ADD COLUMN `origin` varchar(16) NOT NULL DEFAULT '' AFTER `duration`");
            }
            return;
        }

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();

        $DB->doQuery("CREATE TABLE `$table` (
            `id` int {$sign} NOT NULL AUTO_INCREMENT,
            `tickets_id` int {$sign} NOT NULL DEFAULT 0,
            `sla_type` tinyint NOT NULL DEFAULT 0,
            `event` varchar(32) NOT NULL DEFAULT '',
            `slas_id` int {$sign} NOT NULL DEFAULT 0,
            `old_slas_id` int {$sign} NOT NULL DEFAULT 0,
            `groups_id` int {$sign} NOT NULL DEFAULT 0,
            `deadline` timestamp NULL DEFAULT NULL,
            `duration` int NOT NULL DEFAULT 0,
            `origin` varchar(16) NOT NULL DEFAULT '',
            `users_id` int {$sign} NOT NULL DEFAULT 0,
            `date` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `tickets_id` (`tickets_id`, `date`),
            KEY `event` (`event`)
        ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
    }

    public static function uninstall(): void
    {
        global $DB;

        foreach ([self::TABLE, SlaService::TABLE, SlaService::TABLE_EVENTS] as $table) {
            if ($DB->tableExists($table)) {
                $DB->dropTable($table);
            }
        }
    }
}
