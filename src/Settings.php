<?php

/** Configuração do plugin. */

namespace GlpiPlugin\Pellissariplus;

use Config;
use Session;

final class Settings
{
    public const CONTEXT = 'plugin:pellissariplus';

    /** Cache por requisição do mapa completo de configuração. */
    private const CACHE_KEY = 'pellissariplus_settings';

    private static ?array $cache = null;

    /** Nível de detalhe: vê título, descrição e link do item. */
    public const LEVEL_DETAILS = 'details';

    /** Nível de detalhe: vê apenas que o horário está ocupado. */
    public const LEVEL_BUSY = 'busy';

    /**
     * Valores padrão da configuração.
     *
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        return [

            'feature_planning'            => '1',
            'feature_reservations'        => '1',
            'feature_shares'              => '1',
            'feature_team_view'           => '1',
            'feature_kanban'              => '1',
            'feature_reservation_history' => '1',
            'feature_reservation_report'  => '1',
            'team_recursive'     => '0',
            'team_level'         => self::LEVEL_DETAILS,
            'group_level'        => self::LEVEL_DETAILS,
            'default_share_level' => self::LEVEL_DETAILS,
            'allow_self_request' => '1',
            'auto_load_team'     => '1',
            'override_native_planning' => '1',
            'override_native_reservation' => '1',
            'default_mode'       => self::MODE_CALENDAR,

            'type_colors'        => '',

            'reservation_type_colors' => '',

            'category_internal_id' => '',
            'category_travel_id'   => '',
            'category_meeting_id'  => '',
            'category_visit_id'    => '',

            'reservation_report_users' => '',

            'disabled_types' => '',

            'technician_panel_enabled' => '1',

            'reservation_item_colors' => '',

            'reservation_allow_edit_all' => '0',

            'reservation_history_visible_to_all' => '1',
            'reservation_report_groups' => '',

            'kb_approval_enabled' => '0',

            'sla_enabled' => '0',

            'sla_sum_enabled' => '0',
        ];
    }

    /** ID da categoria (`PlanningEventCategory`) associada a uma variante de evento externo, ou 0 se a instalação não a semeou (ou ela foi apagada manualmente depois). */
    public static function getCategoryId(string $virtual_key): int
    {

        if (CustomEventTypes::isCustomKey($virtual_key)) {
            return CustomEventTypes::categoryIdFromKey($virtual_key);
        }

        $config_key = EventTypes::categorySettingKey($virtual_key);
        if ($config_key === null) {
            return 0;
        }

        return (int) self::get($config_key);
    }

    public static function setCategoryId(string $virtual_key, int $category_id): void
    {
        $config_key = EventTypes::categorySettingKey($virtual_key);
        if ($config_key === null) {
            return;
        }

        self::writeConfig([$config_key => (string) $category_id]);
    }

    /**
     * Cores por tipo de compromisso definidas pelo administrador.
     *
     * @return array<string, string> itemtype => cor hexadecimal
     */
    public static function getTypeColors(): array
    {
        $raw = self::get('type_colors');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $itemtype => $color) {
            if (is_string($itemtype) && self::isHexColor((string) $color)) {
                $out[$itemtype] = strtolower((string) $color);
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $colors itemtype => cor; valor vazio ou
     */
    public static function saveTypeColors(array $colors): void
    {
        $clean = [];
        foreach ($colors as $itemtype => $color) {
            $color = trim((string) $color);

            if ($color !== '' && self::isHexColor($color)) {
                $clean[(string) $itemtype] = strtolower($color);
            }
        }

        self::writeConfig([
            'type_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    private static function isHexColor(string $value): bool
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
    }

    /**
     * Cores por TIPO DE ATIVO reservável, definidas pelo administrador.
     *
     * @return array<string, string> itemtype => cor hexadecimal
     */
    public static function getReservationTypeColors(): array
    {
        $raw = self::get('reservation_type_colors');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $itemtype => $color) {
            if (is_string($itemtype) && self::isHexColor((string) $color)) {
                $out[$itemtype] = strtolower((string) $color);
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $colors itemtype => cor; valor vazio ou
     */
    public static function saveReservationTypeColors(array $colors): void
    {
        $clean = [];
        foreach ($colors as $itemtype => $color) {
            $color = trim((string) $color);
            if ($color !== '' && self::isHexColor($color)) {
                $clean[(string) $itemtype] = strtolower($color);
            }
        }

        self::writeConfig([
            'reservation_type_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    /**
     * Cores por APARELHO reservável — mais específica que `getReservationTypeColors()`.
     *
     * @return array<int, string> id de ReservationItem => cor hexadecimal
     */
    public static function getReservationItemColors(): array
    {
        $raw = self::get('reservation_item_colors');
        if ($raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        $out = [];
        foreach ($decoded as $id => $color) {
            if (self::isHexColor((string) $color)) {
                $out[(int) $id] = strtolower((string) $color);
            }
        }

        return $out;
    }

    /**
     * @param array<int|string, string> $colors id de ReservationItem =>
     */
    public static function saveReservationItemColors(array $colors): void
    {
        $clean = [];
        foreach ($colors as $id => $color) {
            $color = trim((string) $color);
            $id    = (int) $id;
            if ($id > 0 && $color !== '' && self::isHexColor($color)) {
                $clean[$id] = strtolower($color);
            }
        }

        self::writeConfig([
            'reservation_item_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    /** Se qualquer pessoa com acesso à tela de Reservas pode editar/cancelar QUALQUER reserva pelo popover, não só a própria. */
    public static function canEditAnyReservation(): bool
    {
        return self::isTrue('reservation_allow_edit_all');
    }

    /** Quem pode ver o histórico de reservas. */
    public static function canViewReservationHistory(): bool
    {
        if (!(int) Session::getLoginUserID()) {
            return false;
        }

        if (Right::has(Right::READ_ALL) || Right::has(Right::SEE_RESERVATION_REPORTS)) {
            return true;
        }

        if (self::isTrue('reservation_history_visible_to_all')) {
            return Session::haveRightsOr(
                \Reservation::$rightname,
                [READ, CREATE, \ReservationItem::RESERVEANITEM]
            );
        }

        return false;
    }

    /** Modos de visualização da tela principal. */
    public const MODE_CALENDAR = 'calendar';
    public const MODE_LIST     = 'list';
    public const MODE_KANBAN   = 'kanban';

    /**
     * @return array<string, string>
     */
    public static function getModeLabels(): array
    {
        return [
            self::MODE_CALENDAR => __('Calendar', 'pellissariplus'),
            self::MODE_LIST     => __('List', 'pellissariplus'),
            self::MODE_KANBAN   => __('Kanban', 'pellissariplus'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getAll(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        /** @var \Psr\SimpleCache\CacheInterface|null $GLPI_CACHE */
        global $GLPI_CACHE;

        try {
            $cached = $GLPI_CACHE?->get(self::CACHE_KEY);
            if (is_array($cached)) {
                return self::$cache = $cached;
            }
        } catch (\Throwable $e) {
            // cache indisponível: segue para o banco
        }

        $defaults = self::getDefaults();
        $stored   = Config::getConfigurationValues(self::CONTEXT, array_keys($defaults));
        $all      = array_merge($defaults, $stored);

        try {
            $GLPI_CACHE?->set(self::CACHE_KEY, $all);
        } catch (\Throwable $e) {
            // sem cache persistente: vale só nesta requisição
        }

        return self::$cache = $all;
    }

    /** Descarta o cache da configuração (por requisição e persistente). */
    public static function flushCache(): void
    {
        /** @var \Psr\SimpleCache\CacheInterface|null $GLPI_CACHE */
        global $GLPI_CACHE;

        self::$cache = null;
        try {
            $GLPI_CACHE?->delete(self::CACHE_KEY);
        } catch (\Throwable $e) {
            // ignora
        }
    }

    /**
     * Único ponto de escrita da configuração (grava e invalida o cache por requisição).
     *
     * @param array<string, string> $values
     */
    private static function writeConfig(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, $values);
        self::flushCache();
    }

    public static function get(string $key): string
    {
        return self::getAll()[$key] ?? '';
    }

    public static function isTrue(string $key): bool
    {
        return self::get($key) === '1';
    }

    public static function isFeatureEnabled(string $feature): bool
    {
        return self::isTrue($feature);
    }

    /**
     * @return array<string, string>  feature_key => rótulo
     */
    public static function getFeatureFlags(): array
    {
        return [
            'feature_planning'     => __('Planning module', 'pellissariplus'),
            'feature_reservations' => __('Reservations module', 'pellissariplus'),
        ];
    }

    /**
     * Chaves de configuração que podem ser sobrepostas por entidade.
     *
     * @return array<int, string>
     */
    public static function getEntityKeys(): array
    {
        return array_keys(self::getFeatureFlags());
    }

    /** Lê o valor efetivo de uma chave, respeitando a configuração da entidade ativa (com herança do pai) para chaves entity-level. */
    public static function getEffective(string $key, ?int $entities_id = null): string
    {
        if ($entities_id === null) {
            $uid = (int) Session::getLoginUserID();
            $entities_id = $uid > 0 ? (int) ($_SESSION['glpiactive_entity'] ?? 0) : 0;
        }

        if (in_array($key, self::getEntityKeys(), true)) {
            return \GlpiPlugin\Pellissariplus\EntityConfig::getForEntity($key, $entities_id);
        }

        return self::get($key);
    }

    /**
     * @param array<string, string> $values
     */
    public static function save(array $values): void
    {

        $allowed = array_intersect_key($values, self::getDefaults());
        if ($allowed === []) {
            return;
        }

        if (isset($allowed['default_mode']) && !isset(self::getModeLabels()[$allowed['default_mode']])) {
            $allowed['default_mode'] = self::MODE_CALENDAR;
        }
        foreach (['team_level', 'group_level', 'default_share_level'] as $key) {
            if (isset($allowed[$key]) && !in_array($allowed[$key], [self::LEVEL_DETAILS, self::LEVEL_BUSY], true)) {
                $allowed[$key] = self::LEVEL_BUSY;
            }
        }

        $previous = self::getAll();

        self::writeConfig($allowed);

        $override_changed = false;
        foreach (['override_native_planning', 'override_native_reservation'] as $key) {
            if (isset($allowed[$key]) && $allowed[$key] !== ($previous[$key] ?? null)) {
                $override_changed = true;
            }
        }

        if ($override_changed && isset($_SESSION['glpimenu'])) {
            unset($_SESSION['glpimenu']);
        }
    }

    public static function purge(): void
    {
        Config::deleteConfigurationValues(self::CONTEXT, array_keys(self::getDefaults()));

        Config::deleteConfigurationValues(self::CONTEXT, ['migration_history_visible_1_0_7_done']);
        self::flushCache();
    }

    /**
     * Ids dos usuários autorizados, pelo administrador, a ver a aba de Relatório de Reservas.
     *
     * @return array<int, int>
     */
    public static function getReservationReportUserIds(): array
    {
        $raw = trim(self::get('reservation_report_users'));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw)), static fn($id) => $id > 0));
    }

    /**
     * @param array<int, int|string> $user_ids
     */
    public static function saveReservationReportUserIds(array $user_ids): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $user_ids), static fn($id) => $id > 0)));

        self::writeConfig([
            'reservation_report_users' => implode(',', $clean),
        ]);
    }

    /**
     * @return array<int, int>
     */
    public static function getReservationReportGroupIds(): array
    {
        $raw = trim(self::get('reservation_report_groups'));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('intval', explode(',', $raw)), static fn($id) => $id > 0));
    }

    /**
     * @param array<int, int|string> $group_ids
     */
    public static function saveReservationReportGroupIds(array $group_ids): void
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $group_ids), static fn($id) => $id > 0)));

        self::writeConfig([
            'reservation_report_groups' => implode(',', $clean),
        ]);
    }

    /** Quem tem READ_ALL do plugin já vê tudo mesmo, então também vê o relatório sem precisar estar na lista — a lista é para dar acesso a QUEM NÃO TEM esse direito administrativo, não uma segunda barreira para quem já tem. Além da lista de usuários, grupos também podem ser autorizados (ver `getReservationReportGroupIds()`). */
    public static function canViewReservationReport(?int $user_id = null): bool
    {
        $user_id ??= (int) Session::getLoginUserID();
        if ($user_id <= 0) {
            return false;
        }

        if (Right::has(Right::READ_ALL) || Right::has(Right::SEE_RESERVATION_REPORTS)) {
            return true;
        }

        if (in_array($user_id, self::getReservationReportUserIds(), true)) {
            return true;
        }

        $allowed_groups = self::getReservationReportGroupIds();
        if (!empty($allowed_groups)) {
            $user_groups = \Group_User::getUserGroups($user_id);
            $user_group_ids = array_map('intval', array_column($user_groups, 'id'));
            if (!empty(array_intersect($user_group_ids, $allowed_groups))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Chaves virtuais (`EventTypes`) que o administrador desligou.
     *
     * @return array<int, string>
     */
    public static function getDisabledTypes(): array
    {
        $raw = trim(self::get('disabled_types'));
        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn($key) => $key !== ''));
    }

    public static function isTypeEnabled(string $key): bool
    {
        return !in_array($key, self::getDisabledTypes(), true);
    }

    /**
     * @param array<int, string> $keys
     */
    public static function saveDisabledTypes(array $keys): void
    {

        $known = EventTypes::getBuiltin();
        $clean = array_values(array_intersect(array_map('strval', $keys), $known));

        self::writeConfig([
            'disabled_types' => implode(',', $clean),
        ]);
    }
}
