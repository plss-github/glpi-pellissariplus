<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Configuração do plugin.
 *
 * Guardada no `glpi_configs` do core sob o contexto "plugin:refactorytools", via
 * `Config::getConfigurationValues()` / `setConfigurationValues()` — em vez de
 * uma tabela própria. São meia dúzia de chaves globais (não por entidade, não
 * por usuário); uma tabela só para isso seria peso morto, e o contexto do core
 * já entra de graça no backup/restore e no export de configuração.
 */

namespace GlpiPlugin\Refactorytools;

use Config;
use Session;

final class Settings
{
    public const CONTEXT = 'plugin:refactorytools';

    /** Nível de detalhe: vê título, descrição e link do item. */
    public const LEVEL_DETAILS = 'details';

    /** Nível de detalhe: vê apenas que o horário está ocupado. */
    public const LEVEL_BUSY = 'busy';

    /**
     * Defaults. Escolhas:
     *  - `team_recursive` = 0: "minha equipe" são os liderados diretos. Ligar
     *    isto faz um diretor enxergar a agenda da empresa inteira, o que quase
     *    nunca é o que se quer por padrão.
     *  - `team_level` / `group_level` = details: quem tem o direito no perfil
     *    já foi autorizado pelo administrador; o nível "busy" existe para
     *    compartilhamentos individuais, onde o dono decide.
     *  - `allow_self_request` = 1: pedir acesso é inofensivo — nada é revelado
     *    até o dono aceitar.
     *  - `override_native_planning` = 1: o plugin existe para SER o
     *    planejamento, não para conviver com dois itens de menu parecidos.
     *    Desligar devolve o item nativo e move o RefactoryTools para uma entrada
     *    própria, o que serve para comparar as duas telas durante a adoção.
     *
     * @return array<string, string>
     */
    public static function getDefaults(): array
    {
        return [
            // Feature flags — habilitam/desabilitam módulos inteiros do plugin.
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
            // Mapa tipo virtual => cor, em JSON. Vazio = usar a paleta
            // embutida (ver EventTypes::getDefaultColor()). Guardar só o que
            // foi alterado deixa os tipos não customizados acompanharem uma
            // eventual mudança de paleta numa versão futura do plugin.
            'type_colors'        => '',
            // Mapa itemtype de ativo reservável => cor, em JSON. Vazio =
            // cada aparelho mantém sua cor calculada (ver `getActorColor()`).
            'reservation_type_colors' => '',
            // IDs das 3 categorias (PlanningEventCategory) semeadas na
            // instalação, que distinguem Evento Interno / Viagem / Reunião de
            // um Evento Externo genérico. Guardados por ID, nunca pelo nome —
            // o administrador pode renomear a categoria livremente sem
            // quebrar o filtro, porque nada aqui compara nomes.
            'category_internal_id' => '',
            'category_travel_id'   => '',
            'category_meeting_id'  => '',
            'category_visit_id'    => '',
            // Ids de usuário, separados por vírgula, autorizados a ver a aba
            // de Relatório de Reservas (ver `canViewReservationReport()`).
            // Vazio por padrão: até o administrador escolher alguém, a aba
            // não aparece pra ninguém além de quem já tem READ_ALL.
            'reservation_report_users' => '',
            // Chaves virtuais (`EventTypes`), separadas por vírgula, que o
            // administrador desligou — somem do filtro/legenda da barra
            // lateral e da lista de tipos criáveis em "+ Novo compromisso".
            // Vazio por padrão: nenhum tipo desligado.
            'disabled_types' => '',
            // Desliga o painel "Meus chamados como técnico" inteiro (horas
            // + link "Ver todos os meus chamados") na barra lateral do
            // Planejamento.
            'technician_panel_enabled' => '1',
            // Mapa id de ReservationItem => cor hexadecimal, em JSON. Mais
            // específico que `reservation_type_colors`: pinta UM aparelho
            // (ex: "Carro ONIX 1"), não o tipo inteiro. Vazio = cada
            // aparelho mantém a cor do tipo (se houver) ou a calculada por
            // hash — a mesma ordem de precedência de sempre.
            'reservation_item_colors' => '',
            // Desliga a checagem de dono nativa do GLPI para editar/cancelar
            // uma reserva pelo popover: com isto ligado, qualquer pessoa com
            // acesso à tela de Reservas pode editar/cancelar QUALQUER
            // reserva, não só a própria. Depende da cultura da empresa —
            // por isso configurável, não fixo num sentido ou outro.
            'reservation_allow_edit_all' => '0',
            // Histórico de reservas (quem criou/editou/cancelou o quê):
            // visível só para quem tem "Ver todas as agendas" por padrão.
            // Ligar isto libera a aba para qualquer pessoa com acesso à
            // tela de Reservas.
            'reservation_history_visible_to_all' => '1',
            'reservation_report_groups' => '',
        ];
    }

    /**
     * ID da categoria (`PlanningEventCategory`) associada a uma variante de
     * evento externo, ou 0 se a instalação não a semeou (ou ela foi apagada
     * manualmente depois).
     */
    public static function getCategoryId(string $virtual_key): int
    {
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

        Config::setConfigurationValues(self::CONTEXT, [$config_key => (string) $category_id]);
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
     *                                      inválido remove a customização
     *                                      daquele tipo
     */
    public static function saveTypeColors(array $colors): void
    {
        $clean = [];
        foreach ($colors as $itemtype => $color) {
            $color = trim((string) $color);
            // Um valor inválido volta ao padrão em vez de ser gravado: a cor
            // vai direto para um atributo `style` no HTML, e gravar texto
            // arbitrário aqui seria deixar o administrador injetar CSS.
            if ($color !== '' && self::isHexColor($color)) {
                $clean[(string) $itemtype] = strtolower($color);
            }
        }

        Config::setConfigurationValues(self::CONTEXT, [
            'type_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    private static function isHexColor(string $value): bool
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
    }

    /**
     * Cores por TIPO DE ATIVO reservável, definidas pelo administrador —
     * "se Computador é verde, toda reserva de computador aparece verde".
     * Sem entrada aqui, o item continua com a cor calculada por aparelho
     * (ver `EventProvider::getActorColor()`), o comportamento de sempre.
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
     *                                      inválido remove a customização
     *                                      daquele tipo (volta à cor por
     *                                      aparelho)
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

        Config::setConfigurationValues(self::CONTEXT, [
            'reservation_type_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    /**
     * Cores por APARELHO reservável — mais específica que
     * `getReservationTypeColors()`.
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
     *                                          cor; valor vazio ou inválido
     *                                          remove a customização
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

        Config::setConfigurationValues(self::CONTEXT, [
            'reservation_item_colors' => $clean === [] ? '' : json_encode($clean),
        ]);
    }

    /**
     * Se qualquer pessoa com acesso à tela de Reservas pode editar/cancelar
     * QUALQUER reserva pelo popover, não só a própria.
     */
    public static function canEditAnyReservation(): bool
    {
        return self::isTrue('reservation_allow_edit_all');
    }

    /**
     * Quem pode ver o histórico de reservas.
     *
     * Com `reservation_history_visible_to_all = '1'` (padrão): qualquer pessoa
     * com READ, CREATE ou RESERVEANITEM. Com '0': apenas quem tem READ_ALL
     * (administradores do plugin).
     */
    public static function canViewReservationHistory(): bool
    {
        if (!(int) Session::getLoginUserID()) {
            return false;
        }

        if (Right::has(Right::READ_ALL)) {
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
            self::MODE_CALENDAR => __('Calendar', 'refactorytools'),
            self::MODE_LIST     => __('List', 'refactorytools'),
            self::MODE_KANBAN   => __('Kanban', 'refactorytools'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function getAll(): array
    {
        $defaults = self::getDefaults();
        $stored   = Config::getConfigurationValues(self::CONTEXT, array_keys($defaults));

        // Config::getConfigurationValues() devolve só as chaves existentes na
        // tabela — uma chave adicionada numa versão nova do plugin ficaria
        // ausente até alguém salvar a configuração. O merge com os defaults
        // evita ter que tratar "ausente" em cada ponto de leitura.
        return array_merge($defaults, $stored);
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
            'feature_planning'            => __('Planning module', 'refactorytools'),
            'feature_team_view'           => __('Team schedule view', 'refactorytools'),
            'feature_kanban'              => __('Kanban mode', 'refactorytools'),
            'feature_reservations'        => __('Reservations module', 'refactorytools'),
            'feature_reservation_history' => __('Reservation history', 'refactorytools'),
            'feature_reservation_report'  => __('Reservation report', 'refactorytools'),
            'feature_shares'              => __('Schedule sharing', 'refactorytools'),
        ];
    }

    /**
     * Chaves de configuração que podem ser sobrepostas por entidade.
     *
     * @return array<int, string>
     */
    public static function getEntityKeys(): array
    {
        return [
            'team_recursive',
            'team_level',
            'group_level',
            'default_share_level',
            'allow_self_request',
            'auto_load_team',
            'default_mode',
            'technician_panel_enabled',
            'reservation_allow_edit_all',
            'reservation_history_visible_to_all',
        ];
    }

    /**
     * Lê o valor efetivo de uma chave, respeitando a configuração da entidade
     * ativa (com herança do pai) para chaves entity-level.
     */
    public static function getEffective(string $key, ?int $entities_id = null): string
    {
        if ($entities_id === null) {
            $uid = (int) Session::getLoginUserID();
            $entities_id = $uid > 0 ? (int) ($_SESSION['glpiactive_entity'] ?? 0) : 0;
        }

        if (in_array($key, self::getEntityKeys(), true)) {
            return \GlpiPlugin\Refactorytools\EntityConfig::getForEntity($key, $entities_id);
        }

        return self::get($key);
    }

    /**
     * @param array<string, string> $values
     */
    public static function save(array $values): void
    {
        // Só grava chaves conhecidas: o formulário de configuração é um POST
        // como qualquer outro, e aceitar chaves arbitrárias deixaria qualquer
        // administrador escrever lixo no contexto do plugin.
        $allowed = array_intersect_key($values, self::getDefaults());
        if ($allowed === []) {
            return;
        }

        // Valores de lista fechada são conferidos contra as opções reais. Sem
        // isto, um `default_mode` inválido (POST montado à mão, chave editada
        // no banco) faz a tela abrir num modo que não existe: os três painéis
        // ficam escondidos e o usuário vê uma página em branco, sem erro.
        // `team_level`/`group_level` não precisam disso — AccessPolicy já cai
        // para o nível mais restritivo quando não reconhece o valor.
        if (isset($allowed['default_mode']) && !isset(self::getModeLabels()[$allowed['default_mode']])) {
            $allowed['default_mode'] = self::MODE_CALENDAR;
        }
        foreach (['team_level', 'group_level', 'default_share_level'] as $key) {
            if (isset($allowed[$key]) && !in_array($allowed[$key], [self::LEVEL_DETAILS, self::LEVEL_BUSY], true)) {
                $allowed[$key] = self::LEVEL_BUSY;
            }
        }

        $previous = self::getAll();

        Config::setConfigurationValues(self::CONTEXT, $allowed);

        // O GLPI guarda o menu montado em `$_SESSION['glpimenu']` e só o
        // reconstrói quando essa chave some. Ligar ou desligar a substituição
        // do planejamento nativo muda o menu, então sem isto o administrador
        // salvaria a configuração e continuaria vendo o menu antigo até
        // trocar de perfil ou sair e entrar de novo.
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
        // Flags de migração pontual — não estão em getDefaults() para não
        // aparecerem como configuração editável, mas precisam ser limpas no
        // uninstall junto com o restante do contexto do plugin.
        Config::deleteConfigurationValues(self::CONTEXT, ['migration_history_visible_1_0_7_done']);
    }

    /**
     * Ids dos usuários autorizados, pelo administrador, a ver a aba de
     * Relatório de Reservas.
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

        Config::setConfigurationValues(self::CONTEXT, [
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

        Config::setConfigurationValues(self::CONTEXT, [
            'reservation_report_groups' => implode(',', $clean),
        ]);
    }

    /**
     * Quem tem READ_ALL do plugin já vê tudo mesmo, então também vê o
     * relatório sem precisar estar na lista — a lista é para dar acesso a
     * QUEM NÃO TEM esse direito administrativo, não uma segunda barreira
     * para quem já tem. Além da lista de usuários, grupos também podem ser
     * autorizados (ver `getReservationReportGroupIds()`).
     */
    public static function canViewReservationReport(?int $user_id = null): bool
    {
        $user_id ??= (int) Session::getLoginUserID();
        if ($user_id <= 0) {
            return false;
        }

        if (Right::has(Right::READ_ALL)) {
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
        // Só chaves REAIS (`EventTypes::getAll()`) são gravadas — um valor
        // inventado no POST não vira uma entrada nova na lista, que o resto
        // do plugin nunca reconheceria de qualquer forma.
        $known = EventTypes::getAll();
        $clean = array_values(array_intersect(array_map('strval', $keys), $known));

        Config::setConfigurationValues(self::CONTEXT, [
            'disabled_types' => implode(',', $clean),
        ]);
    }
}
