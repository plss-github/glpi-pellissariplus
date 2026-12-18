<?php

/** Fluxo de validação de Bases de Conhecimento: aprovadores por base e propostas de alteração pendentes. */

namespace GlpiPlugin\Pellissariplus;

use CommonGLPI;
use Group_User;
use KnowbaseItem;
use Session;
use GlpiPlugin\Pellissariplus\Application\KbApprovalController;

class KbApproval extends CommonGLPI
{
    public const TABLE_APPROVERS = 'glpi_plugin_pellissariplus_kbapprovers';
    public const TABLE_PROPOSALS = 'glpi_plugin_pellissariplus_kbproposals';

    public const STATUS_PENDING  = 1;
    public const STATUS_APPROVED = 2;
    public const STATUS_REJECTED = 3;

    /** Tipo de proposta: alteração de conteúdo (título/descrição) ou de alvo (público-alvo da base). */
    public const KIND_CONTENT = 'content';
    public const KIND_TARGET  = 'target';

    public const TARGET_ADD    = 'add';
    public const TARGET_REMOVE = 'remove';

    /** Enquanto true, o guard de alvos não retém nada: usado ao reaplicar uma proposta aprovada. */
    public static bool $suspendTargetGuard = false;

    /**
     * Classes de "alvo"/visibilidade de uma base e sua chave estrangeira do alvo.
     *
     * @return array<class-string, string>
     */
    public static function targetTypes(): array
    {
        return [
            \KnowbaseItem_User::class    => 'users_id',
            \Group_KnowbaseItem::class   => 'groups_id',
            \KnowbaseItem_Profile::class => 'profiles_id',
            \Entity_KnowbaseItem::class  => 'entities_id',
        ];
    }

    public static function getTypeName($nb = 0)
    {
        return __('Approval', 'pellissariplus');
    }

    public static function getIcon()
    {
        return 'ti ti-checkup-list';
    }

    /** O fluxo de aprovação de bases está ligado na configuração do plugin. */
    public static function isEnabled(): bool
    {
        return Settings::isTrue('kb_approval_enabled');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof KnowbaseItem && self::isEnabled() && !$item->isNewItem()) {
            $kb_id = (int) $item->getID();
            $count = (self::hasPendingProposal($kb_id) ? 1 : 0) + count(self::getPendingTargets($kb_id));
            return self::createTabEntry(self::getTypeName(), $count);
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if (!($item instanceof KnowbaseItem)) {
            return false;
        }
        KbApprovalController::renderTab((int) $item->getID());
        return true;
    }

    /**
     * Aprovadores de uma base.
     *
     * @return array{users: array<int, int>, groups: array<int, int>}
     */
    /** Cache por request dos aprovadores por base (evita N queries em `isApprover`/guards). */
    private static array $approversCache = [];

    /** Zera o cache de aprovadores (chamar após alterar a lista). */
    public static function clearApproversCache(): void
    {
        self::$approversCache = [];
    }

    public static function getApprovers(int $knowbaseitems_id): array
    {
        global $DB;

        if (isset(self::$approversCache[$knowbaseitems_id])) {
            return self::$approversCache[$knowbaseitems_id];
        }

        $out = ['users' => [], 'groups' => []];
        if ($knowbaseitems_id <= 0 || !$DB->tableExists(self::TABLE_APPROVERS)) {
            return $out;
        }

        foreach (
            $DB->request([
            'FROM'  => self::TABLE_APPROVERS,
            'WHERE' => ['knowbaseitems_id' => $knowbaseitems_id],
            ]) as $row
        ) {
            $uid = (int) ($row['users_id'] ?? 0);
            $gid = (int) ($row['groups_id'] ?? 0);
            if ($uid > 0) {
                $out['users'][] = $uid;
            }
            if ($gid > 0) {
                $out['groups'][] = $gid;
            }
        }

        $out['users']  = array_values(array_unique($out['users']));
        $out['groups'] = array_values(array_unique($out['groups']));
        self::$approversCache[$knowbaseitems_id] = $out;
        return $out;
    }

    public static function hasApprovers(int $knowbaseitems_id): bool
    {
        $a = self::getApprovers($knowbaseitems_id);
        return $a['users'] !== [] || $a['groups'] !== [];
    }

    /** Ids dos usuários que devem ser notificados: aprovadores diretos + membros dos grupos aprovadores. */
    public static function getApproverUserIds(int $knowbaseitems_id): array
    {
        $a   = self::getApprovers($knowbaseitems_id);
        $ids = $a['users'];

        foreach ($a['groups'] as $gid) {
            foreach (Group_User::getGroupUsers($gid) as $member) {
                $mid = (int) ($member['id'] ?? 0);
                if ($mid > 0) {
                    $ids[] = $mid;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    public static function isApprover(int $knowbaseitems_id, int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        $a = self::getApprovers($knowbaseitems_id);
        if (in_array($user_id, $a['users'], true)) {
            return true;
        }

        if ($a['groups'] !== []) {
            $user_group_ids = array_map('intval', array_column(Group_User::getUserGroups($user_id), 'id'));
            if (array_intersect($user_group_ids, $a['groups']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * Proposta pendente de uma base (no máximo uma por vez), ou null.
     *
     * @return array<string, mixed>|null
     */
    public static function getPendingProposal(int $knowbaseitems_id): ?array
    {
        global $DB;

        if ($knowbaseitems_id <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return null;
        }

        $row = $DB->request([
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => [
                'knowbaseitems_id' => $knowbaseitems_id,
                'status'           => self::STATUS_PENDING,
                'kind'             => self::KIND_CONTENT,
            ],
            'ORDER' => 'id DESC',
            'LIMIT' => 1,
        ])->current();

        return $row ?: null;
    }

    public static function hasPendingProposal(int $knowbaseitems_id): bool
    {
        return self::getPendingProposal($knowbaseitems_id) !== null;
    }

    /**
     * Propostas pendentes de alteração de ALVO (público-alvo) de uma base.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getPendingTargets(int $knowbaseitems_id): array
    {
        global $DB;

        if ($knowbaseitems_id <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return [];
        }

        $out = [];
        foreach (
            $DB->request([
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => [
                'knowbaseitems_id' => $knowbaseitems_id,
                'status'           => self::STATUS_PENDING,
                'kind'             => self::KIND_TARGET,
            ],
            'ORDER' => 'id ASC',
            ]) as $row
        ) {
            $out[] = $row;
        }
        return $out;
    }

    /** Já existe uma proposta de alvo pendente idêntica (mesmo alvo e ação)? Evita duplicatas. */
    public static function hasPendingTarget(int $knowbaseitems_id, string $itemtype, int $items_id, string $action): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE_PROPOSALS)) {
            return false;
        }

        return (int) $DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => [
                'knowbaseitems_id' => $knowbaseitems_id,
                'status'           => self::STATUS_PENDING,
                'kind'             => self::KIND_TARGET,
                'target_itemtype'  => $itemtype,
                'target_items_id'  => $items_id,
                'target_action'    => $action,
            ],
        ])->current()['cpt'] > 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function getProposal(int $id): ?array
    {
        global $DB;

        if ($id <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return null;
        }

        $row = $DB->request([
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => ['id' => $id],
            'LIMIT' => 1,
        ])->current();

        return $row ?: null;
    }

    /**
     * Histórico de propostas já decididas de uma base.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getHistory(int $knowbaseitems_id, int $start = 0, int $limit = 50): array
    {
        global $DB;

        if ($knowbaseitems_id <= 0 || $limit <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return [];
        }

        $out = [];
        foreach (
            $DB->request([
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => ['knowbaseitems_id' => $knowbaseitems_id, 'status' => ['<>', self::STATUS_PENDING]],
            'ORDER' => 'id DESC',
            'START' => max(0, $start),
            'LIMIT' => $limit,
            ]) as $row
        ) {
            $out[] = $row;
        }
        return $out;
    }

    /** Total de decisões (aprovadas/rejeitadas) de uma base — para a paginação do histórico. */
    public static function countHistory(int $knowbaseitems_id): int
    {
        global $DB;

        if ($knowbaseitems_id <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return 0;
        }

        return (int) ($DB->request([
            'COUNT' => 'cpt',
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => ['knowbaseitems_id' => $knowbaseitems_id, 'status' => ['<>', self::STATUS_PENDING]],
        ])->current()['cpt'] ?? 0);
    }

    /**
     * Propostas pendentes das bases em que o usuário é aprovador (direto ou via grupo).
     * Usado no indicador da visão pessoal da home.
     *
     * @return array<int, array{knowbaseitems_id: int, kb_name: string, count: int}>
     */
    public static function getPendingForApprover(int $user_id): array
    {
        global $DB;

        if ($user_id <= 0 || !$DB->tableExists(self::TABLE_PROPOSALS)) {
            return [];
        }

        // Bases que ESTE usuário aprova (direto ou por grupo) — resolvido primeiro,
        // em poucas queries, para não varrer todas as propostas do sistema nem
        // chamar isApprover por base (ver Q1/Q2 da auditoria).
        if (!$DB->tableExists(self::TABLE_APPROVERS)) {
            return [];
        }
        $group_ids = array_map('intval', array_column(Group_User::getUserGroups($user_id), 'id'));

        $or = [['users_id' => $user_id]];
        if ($group_ids !== []) {
            $or[] = ['groups_id' => $group_ids];
        }
        $my_kb_ids = [];
        foreach (
            $DB->request([
            'SELECT' => 'knowbaseitems_id',
            'FROM'   => self::TABLE_APPROVERS,
            'WHERE'  => ['OR' => $or],
            ]) as $row
        ) {
            $my_kb_ids[(int) $row['knowbaseitems_id']] = true;
        }
        if ($my_kb_ids === []) {
            return [];
        }

        // Conta as propostas pendentes só dessas bases (mais recentes primeiro),
        // guardando quem propôs e a data da última proposta de cada base.
        $counts  = [];
        $authors = [];
        $last    = [];
        foreach (
            $DB->request([
            'FROM'  => self::TABLE_PROPOSALS,
            'WHERE' => [
                'status'           => self::STATUS_PENDING,
                'knowbaseitems_id' => array_keys($my_kb_ids),
            ],
            'ORDER' => ['date_creation DESC', 'id DESC'],
            ]) as $row
        ) {
            $kb_id = (int) $row['knowbaseitems_id'];
            $counts[$kb_id] = ($counts[$kb_id] ?? 0) + 1;
            $last[$kb_id] ??= (string) ($row['date_creation'] ?? '');
            $uid = (int) $row['users_id'];
            if ($uid > 0) {
                $authors[$kb_id][$uid] = true;
            }
        }

        $out = [];
        foreach ($counts as $kb_id => $count) {
            $kb = new KnowbaseItem();
            $name = $kb->getFromDB($kb_id) ? (string) $kb->fields['name'] : ('#' . $kb_id);
            $out[] = [
                'knowbaseitems_id' => $kb_id,
                'kb_name'          => $name,
                'count'            => $count,
                'users_ids'        => array_keys($authors[$kb_id] ?? []),
                'last_date'        => $last[$kb_id],
            ];
        }

        return $out;
    }

    /** Quem pode gerir aprovadores: direito próprio do plugin ou quem edita a base de conhecimento. */
    public static function canManage(): bool
    {
        return Right::canManageKbApprovers();
    }

    public static function install(\Migration $migration): void
    {
        global $DB;

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();

        $t_appr = self::TABLE_APPROVERS;
        if (!$DB->tableExists($t_appr)) {
            $DB->doQuery("CREATE TABLE `$t_appr` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `knowbaseitems_id` int {$sign} NOT NULL,
                `users_id` int {$sign} NOT NULL DEFAULT 0,
                `groups_id` int {$sign} NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `unicity` (`knowbaseitems_id`, `users_id`, `groups_id`),
                KEY `knowbaseitems_id` (`knowbaseitems_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }

        $t_prop = self::TABLE_PROPOSALS;
        if (!$DB->tableExists($t_prop)) {
            $DB->doQuery("CREATE TABLE `$t_prop` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `knowbaseitems_id` int {$sign} NOT NULL,
                `users_id` int {$sign} NOT NULL DEFAULT 0,
                `status` int NOT NULL DEFAULT 1,
                `kind` varchar(20) NOT NULL DEFAULT 'content',
                `prev_name` text,
                `prev_answer` longtext,
                `proposed_name` text,
                `proposed_answer` longtext,
                `target_itemtype` varchar(255) DEFAULT NULL,
                `target_items_id` int {$sign} NOT NULL DEFAULT 0,
                `target_action` varchar(20) DEFAULT NULL,
                `target_label` varchar(255) DEFAULT NULL,
                `target_extra` text,
                `decision_comment` text,
                `users_id_decision` int {$sign} NOT NULL DEFAULT 0,
                `date_creation` timestamp NULL DEFAULT NULL,
                `date_decision` timestamp NULL DEFAULT NULL,
                PRIMARY KEY (`id`),
                KEY `knowbaseitems_id` (`knowbaseitems_id`),
                KEY `status` (`status`),
                KEY `kind` (`kind`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        } else {
            // Upgrade: colunas de proposta de alvo (público-alvo) adicionadas depois da tabela.
            $cols = [
                'kind'            => "varchar(20) NOT NULL DEFAULT 'content'",
                'target_itemtype' => "varchar(255) DEFAULT NULL",
                'target_items_id' => "int {$sign} NOT NULL DEFAULT 0",
                'target_action'   => "varchar(20) DEFAULT NULL",
                'target_label'    => "varchar(255) DEFAULT NULL",
                'target_extra'    => "text",
            ];
            foreach ($cols as $name => $def) {
                if (!$DB->fieldExists($t_prop, $name)) {
                    $DB->doQuery("ALTER TABLE `$t_prop` ADD COLUMN `$name` $def");
                }
            }
        }
    }

    public static function uninstall(): void
    {
        global $DB;
        foreach ([self::TABLE_APPROVERS, self::TABLE_PROPOSALS] as $table) {
            if ($DB->tableExists($table)) {
                $DB->dropTable($table);
            }
        }
    }
}
