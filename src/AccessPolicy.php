<?php

/** Quem pode ver a agenda de quem. Ponto único de decisão do plugin. */

namespace GlpiPlugin\Pellissariplus;

use Group;
use Group_User;
use Session;
use User;

final class AccessPolicy
{
    public const REASON_SELF  = 'self';
    public const REASON_ALL   = 'all';
    public const REASON_TEAM  = 'team';
    public const REASON_GROUP = 'group';
    public const REASON_SHARE = 'share';

    /** Teto de profundidade ao subir a árvore de liderança com `team_recursive` ligado. Guarda contra ciclos em dados ruins (A chefe de B, B chefe de A) e contra hierarquias absurdamente profundas — o conjunto `$seen` já quebra o ciclo, este limite evita o custo. */
    private const MAX_TEAM_DEPTH = 10;

    /**
     * Agendas que o observador pode abrir, prontas para a barra lateral.
     *
     * @param int|null $group_id grupo escolhido no seletor da barra lateral
     * @return array<int, array{level: string, reason: string}> users_id => acesso
     */
    public static function getVisibleUsers(?int $viewer_id = null, ?int $group_id = null): array
    {
        $viewer_id ??= (int) Session::getLoginUserID();
        if ($viewer_id <= 0) {
            return [];
        }

        $found = [];

        $found[$viewer_id] = ['level' => Settings::LEVEL_DETAILS, 'reason' => self::REASON_SELF];

        if (Right::has(Right::READ_TEAM)) {
            $level = self::normalizeLevel(Settings::get('team_level'));
            foreach (self::getTeamMembers($viewer_id) as $users_id) {
                self::keepBest($found, $users_id, $level, self::REASON_TEAM);
            }
        }

        if (Right::has(Right::READ_GROUP)) {
            $level = self::normalizeLevel(Settings::get('group_level'));
            foreach (self::getGroupColleagues($viewer_id, $group_id) as $users_id) {
                self::keepBest($found, $users_id, $level, self::REASON_GROUP);
            }
        }

        foreach (Share::getAccessibleOwners($viewer_id) as $users_id => $level) {
            self::keepBest($found, (int) $users_id, self::normalizeLevel($level), self::REASON_SHARE);
        }

        unset($found[0]);

        return $found;
    }

    /** Nível de acesso do observador à agenda de $target, ou null se nenhum. */
    public static function getLevelFor(int $target, ?int $viewer_id = null): ?string
    {
        $viewer_id ??= (int) Session::getLoginUserID();

        if ($target <= 0 || $viewer_id <= 0) {
            return null;
        }
        if (!Right::canUse()) {
            return null;
        }
        if ($target === $viewer_id) {
            return Settings::LEVEL_DETAILS;
        }
        if (Right::has(Right::READ_ALL)) {
            return Settings::LEVEL_DETAILS;
        }

        $visible = self::getVisibleUsers($viewer_id);

        return $visible[$target]['level'] ?? null;
    }

    public static function canView(int $target, ?int $viewer_id = null): bool
    {
        return self::getLevelFor($target, $viewer_id) !== null;
    }

    /** Se o observador pode escrever a nota num compromisso de $owner_id (dono da agenda onde o compromisso aparece). */
    public static function canManageNoteFor(int $owner_id, ?int $viewer_id = null): bool
    {
        $viewer_id ??= (int) Session::getLoginUserID();

        if ($owner_id <= 0 || $viewer_id <= 0) {
            return false;
        }
        if (!Right::canUse()) {
            return false;
        }
        if ($owner_id === $viewer_id) {
            return true;
        }
        if (Right::has(Right::READ_ALL)) {
            return true;
        }

        $reason = self::getVisibleUsers($viewer_id)[$owner_id]['reason'] ?? null;

        return $reason === self::REASON_TEAM;
    }

    /**
     * Filtra uma lista de ids vinda do cliente, devolvendo só os autorizados com o nível de cada um.
     *
     * @param array<int, int|string> $requested
     * @param int|null $group_id grupo escolhido no seletor da barra lateral
     * @return array<int, string> users_id => nível
     */
    public static function filterRequested(array $requested, ?int $viewer_id = null, ?int $group_id = null): array
    {
        $viewer_id ??= (int) Session::getLoginUserID();

        if ($viewer_id <= 0 || !Right::canUse()) {
            return [];
        }

        $visible   = self::getVisibleUsers($viewer_id, $group_id);
        $reads_all = Right::has(Right::READ_ALL);

        $out = [];
        foreach (array_unique(array_map('intval', $requested)) as $users_id) {
            if ($users_id <= 0) {
                continue;
            }

            if ($users_id === $viewer_id || $reads_all) {
                $out[$users_id] = Settings::LEVEL_DETAILS;
                continue;
            }

            if (isset($visible[$users_id])) {
                $out[$users_id] = $visible[$users_id]['level'];
            }
        }

        return $out;
    }

    /**
     * Membros ativos da equipe do supervisor informado.
     *
     * @return array<int, int>
     */
    public static function getTeamMembers(int $supervisor_id): array
    {
        if (!self::supervisorFieldExists()) {
            return [];
        }

        $recursive = Settings::isTrue('team_recursive');

        $seen    = [$supervisor_id => true];
        $result  = [];
        $current = [$supervisor_id];
        $depth   = 0;

        do {
            $children = self::getDirectReports($current);
            $children = array_values(array_filter($children, static fn($id) => !isset($seen[$id])));

            foreach ($children as $id) {
                $seen[$id] = true;
                $result[]  = $id;
            }

            $current = $children;
            $depth++;
        } while ($recursive && $children !== [] && $depth < self::MAX_TEAM_DEPTH);

        return $result;
    }

    /**
     * @param array<int, int> $supervisor_ids
     * @return array<int, int>
     */
    private static function getDirectReports(array $supervisor_ids): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($supervisor_ids === []) {
            return [];
        }

        $rows = $DB->request([
            'SELECT' => 'id',
            'FROM'   => User::getTable(),
            'WHERE'  => [
                'users_id_supervisor' => $supervisor_ids,
                'is_active'           => 1,
                'is_deleted'          => 0,
            ],
        ]);

        $out = [];
        foreach ($rows as $row) {
            $out[] = (int) $row['id'];
        }

        return $out;
    }

    /**
     * Ids dos grupos do observador.
     *
     * @return array<int, int>
     */
    private static function getViewerGroupIds(int $users_id): array
    {
        $is_current = $users_id === (int) Session::getLoginUserID();

        if ($is_current && isset($_SESSION['glpigroups']) && is_array($_SESSION['glpigroups'])) {
            return array_map('intval', $_SESSION['glpigroups']);
        }

        return array_map(
            static fn(array $g) => (int) $g['id'],
            Group_User::getUserGroups($users_id)
        );
    }

    /**
     * Grupos do observador, para o seletor da barra lateral.
     *
     * @return array<int, string> group_id => nome
     */
    public static function getGroupChoices(int $users_id): array
    {
        $ids = self::getViewerGroupIds($users_id);
        if (count($ids) < 2) {
            return [];
        }

        /** @var \DBmysql $DB */
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Group::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $out[(int) $row['id']] = (string) $row['name'];
        }

        return $out;
    }

    /**
     * Colegas do grupo do observador.
     *
     * @return array<int, int>
     */
    public static function getGroupColleagues(int $users_id, ?int $selected_group_id = null): array
    {
        $groups = self::getViewerGroupIds($users_id);

        if ($groups === []) {
            return [];
        }

        if (count($groups) > 1) {
            if ($selected_group_id === null || !in_array($selected_group_id, $groups, true)) {
                return [];
            }
            $groups = [$selected_group_id];
        }

        /** @var \DBmysql $DB */
        global $DB;

        $rows = $DB->request([
            'SELECT'    => 'glpi_users.id',
            'DISTINCT'  => true,
            'FROM'      => Group_User::getTable(),
            'INNER JOIN' => [
                'glpi_users' => [
                    'ON' => [
                        'glpi_users'            => 'id',
                        Group_User::getTable()  => 'users_id',
                    ],
                ],
            ],
            'WHERE' => [
                Group_User::getTable() . '.groups_id' => $groups,
                'glpi_users.is_active'                => 1,
                'glpi_users.is_deleted'               => 0,
            ],
        ]);

        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            if ($id !== $users_id) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /** Checado na ativação do plugin (ver plugin_pellissariplus_check_config): sem este campo, o direito "ver a agenda da minha equipe" não tem de onde derivar a equipe. */
    public static function supervisorFieldExists(): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        return $DB->fieldExists(User::getTable(), 'users_id_supervisor');
    }

    /** Um valor de nível desconhecido (config editada à mão, linha de uma versão futura) cai para o mais restritivo, nunca para o mais permissivo. */
    private static function normalizeLevel(string $level): string
    {
        return $level === Settings::LEVEL_DETAILS ? Settings::LEVEL_DETAILS : Settings::LEVEL_BUSY;
    }

    /**
     * @param array<int, array{level: string, reason: string}> $found
     */
    private static function keepBest(array &$found, int $users_id, string $level, string $reason): void
    {
        if ($users_id <= 0) {
            return;
        }

        $existing = $found[$users_id] ?? null;

        if ($existing === null) {
            $found[$users_id] = ['level' => $level, 'reason' => $reason];
            return;
        }

        if ($existing['level'] === Settings::LEVEL_BUSY && $level === Settings::LEVEL_DETAILS) {
            $found[$users_id] = ['level' => $level, 'reason' => $reason];
        }
    }

    /** Rótulo da origem do acesso, exibido junto do nome na barra lateral para o observador entender por que enxerga aquela agenda. */
    public static function getReasonLabel(string $reason): string
    {
        return match ($reason) {
            self::REASON_SELF  => __('My schedule', 'pellissariplus'),
            self::REASON_ALL   => __('Administrative access', 'pellissariplus'),
            self::REASON_TEAM  => __('My team', 'pellissariplus'),
            self::REASON_GROUP => __('My group', 'pellissariplus'),
            self::REASON_SHARE => __('Shared with me', 'pellissariplus'),
            default            => '',
        };
    }
}
