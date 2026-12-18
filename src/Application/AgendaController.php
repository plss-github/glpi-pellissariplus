<?php

/** Controller da tela principal (a agenda remodelada). */

namespace GlpiPlugin\Pellissariplus\Application;

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Pellissariplus\AccessPolicy;
use GlpiPlugin\Pellissariplus\EventProvider;
use GlpiPlugin\Pellissariplus\EventTypes;
use GlpiPlugin\Pellissariplus\KanbanPrefs;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;
use GlpiPlugin\Pellissariplus\Share;
use GlpiPlugin\Pellissariplus\TechnicianStats;
use GlpiPlugin\Pellissariplus\VisitLink;
use Session;
use User;

final class AgendaController
{
    /** Renderiza a agenda: pega o view-model e delega ao Twig. */
    public static function render(): void
    {
        TemplateRenderer::getInstance()->display(
            '@pellissariplus/pellissariplus.html.twig',
            self::viewModel()
        );
    }

    /**
     * View-model da agenda.
     *
     * @return array<string, mixed>
     */
    public static function viewModel(): array
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $me = (int) Session::getLoginUserID();

        $group_choices = AccessPolicy::getGroupChoices($me);
        $group_id      = (int) ($_GET['group_id'] ?? 0);
        if ($group_id <= 0 || !isset($group_choices[$group_id])) {
            $group_id = null;
        }

        return [
            'root_doc'       => $CFG_GLPI['root_doc'],
            'actor_groups'   => self::getActorGroups($me, $group_id),
            'types'          => EventProvider::getAvailableTypes($me),
            'can_pick_any'   => Right::has(Right::READ_ALL),

            'reads_all'      => Right::has(Right::READ_ALL),
            'can_share'      => Right::has(Right::SHARE_OWN),
            'can_request'    => Right::has(Right::REQUEST_ACCESS),
            'default_mode'   => Settings::get('default_mode'),
            'pending_count'  => self::countPendingForOwner($me),
            'auto_load_team' => Settings::isTrue('auto_load_team'),
            'group_choices'  => $group_choices,
            'selected_group_id' => $group_id,

            'can_group_manager_mode' => Right::has(Right::READ_GROUP)
                && AccessPolicy::getGroupColleagues($me, $group_id) !== [],
            'technician_panel' => Settings::isTrue('technician_panel_enabled')
                ? TechnicianStats::getPanelForUser($me)
                : null,
            'kanban_state_order' => KanbanPrefs::getStateOrder($me),
            'me'             => $me,
            'today'          => date('Y-m-d'),
            'level_busy'     => Settings::LEVEL_BUSY,
            'creatable_kinds'    => self::getCreatableKinds(),

            'my_reservation_choices' => VisitLink::getMyReservationChoices(),
            'csrf'           => Session::getNewCSRFToken(),
        ];
    }

    /**
     * Agendas visíveis, agrupadas pela origem do acesso, para a barra lateral.
     *
     * @return array<int, array{reason: string, label: string, actors: array<int, array<string, mixed>>}>
     */
    public static function getActorGroups(int $users_id, ?int $group_id = null): array
    {
        $visible = AccessPolicy::getVisibleUsers($users_id, $group_id);

        $order = [
            AccessPolicy::REASON_SELF,
            AccessPolicy::REASON_TEAM,
            AccessPolicy::REASON_GROUP,
            AccessPolicy::REASON_SHARE,
        ];

        $buckets = array_fill_keys($order, []);

        $rows_by_id = self::getUserRows(array_map('intval', array_keys($visible)));

        foreach ($visible as $actor_id => $access) {
            $reason = $access['reason'];
            if (!isset($buckets[$reason])) {
                $buckets[$reason] = [];
            }
            $buckets[$reason][] = self::describeActor(
                (int) $actor_id,
                $access['level'],
                $reason,
                EventProvider::getActorColor((int) $actor_id),
                $rows_by_id[(int) $actor_id] ?? null
            );
        }

        $out = [];
        foreach ($order as $reason) {
            if ($buckets[$reason] === []) {
                continue;
            }

            usort(
                $buckets[$reason],
                static fn(array $a, array $b) => strcasecmp((string) $a['name'], (string) $b['name'])
            );

            $out[] = [
                'reason' => $reason,
                'label'  => AccessPolicy::getReasonLabel($reason),
                'actors' => $buckets[$reason],
            ];
        }

        return $out;
    }

    /**
     * Linhas de `glpi_users` para uma lista de ids, numa consulta só.
     *
     * @param array<int, int> $users_ids
     * @return array<int, array<string, mixed>>
     */
    private static function getUserRows(array $users_ids): array
    {
        $users_ids = array_values(array_unique(array_filter($users_ids, static fn($id) => $id > 0)));
        if ($users_ids === []) {
            return [];
        }

        /** @var \DBmysql $DB */
        global $DB;

        $out = [];
        foreach (
            $DB->request([
            'FROM'  => User::getTable(),
            'WHERE' => ['id' => $users_ids],
            ]) as $row
        ) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $row linha já buscada de `glpi_users`,
     * @return array<string, mixed>
     */
    private static function describeActor(int $users_id, string $level, string $reason, string $color, ?array $row): array
    {
        $name    = sprintf(__('User #%d', 'pellissariplus'), $users_id);
        $picture = null;

        if ($row !== null) {
            $user         = new User();
            $user->fields = $row;
            $name         = $user->getFriendlyName();
            $picture      = $row['picture'] ?? null;
        }

        return [
            'id'       => $users_id,
            'name'     => $name,
            'initials' => self::getInitials($name),
            'picture'  => !empty($picture) ? User::getThumbnailURLForPicture($picture) : null,
            'level'    => $level,
            'reason'   => $reason,
            'color'    => $color,
        ];
    }

    /**
     * Tipos que o "+ Novo compromisso" oferece de verdade para ESTE usuário.
     *
     * @return array<int, array{key: string, label: string, icon: string}>
     */
    private static function getCreatableKinds(): array
    {
        $out = [];

        foreach (EventTypes::getCreatable() as $key) {
            if (!Settings::isTypeEnabled($key)) {
                continue;
            }

            $itemtype = EventTypes::realItemtype($key);

            if ($itemtype::canCreate()) {
                $out[] = [
                    'key'   => $key,
                    'label' => EventTypes::getLabel($key),
                    'icon'  => EventTypes::getIcon($key),
                ];
            }
        }

        return $out;
    }

    private static function countPendingForOwner(int $users_id): int
    {
        return count(array_filter(
            Share::getForOwner($users_id),
            static fn(array $r) => $r['status'] === Share::STATUS_PENDING
        ));
    }

    /** Iniciais para o avatar de quem não tem foto. Duas letras no máximo: "Ana Maria Souza" vira "AS", não "AMS". */
    private static function getInitials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));

        if ($parts === []) {
            return '?';
        }
        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 2));
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[count($parts) - 1], 0, 1));
    }
}
