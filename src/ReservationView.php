<?php

/** A tela de Reservas remodelada (Ferramentas > Reservas). */

namespace GlpiPlugin\Pellissariplus;

use Profile;
use Reservation;
use ReservationItem;
use Session;

final class ReservationView
{
    /** Prefixo dos ids de faixa, casado com o `resourceId` dos eventos. */
    public const RESOURCE_PREFIX = 'resitem_';

    /** Situação de uma reserva, derivada do tempo — reserva não tem campo de estado no banco. Os valores reaproveitam os inteiros que o Kanban já usa para as colunas, para não existir um segundo vocabulário de estado no JavaScript. */
    public const STATE_UPCOMING = 0;
    public const STATE_ONGOING  = 1;
    public const STATE_FINISHED = 2;

    public static function canView(): bool
    {
        return ReservationProvider::canView();
    }

    /** Quem pode gerenciar quais ativos são reserváveis. */
    public static function canManageItems(): bool
    {
        $profile_id = (int) ($_SESSION['glpiactiveprofile']['id'] ?? 0);

        return $profile_id > 0
            && in_array($profile_id, Profile::getSuperAdminProfilesId(), true);
    }

    /** Pode criar reserva? É o direito do core, não do plugin. */
    public static function canReserve(): bool
    {
        return Session::haveRightsOr(
            Reservation::$rightname,
            [CREATE, ReservationItem::RESERVEANITEM]
        );
    }

    /**
     * Renderiza a tela.
     *
     * @see \GlpiPlugin\Pellissariplus\Application\ReservationController
     */
    public static function show(): void
    {
        Application\ReservationController::render();
    }

    /** Rótulo da situação de UMA reserva, exibido na coluna Situação da lista e no resumo do evento. */
    public static function getStateLabel(int $state): string
    {
        return match ($state) {
            self::STATE_ONGOING  => __('In progress', 'pellissariplus'),
            self::STATE_FINISHED => __('Finished reservation', 'pellissariplus'),
            default              => __('Upcoming reservation', 'pellissariplus'),
        };
    }

    /** Iniciais de um item reservável, usadas no marcador. */
    public static function getItemInitials(string $name): string
    {
        return self::getInitials($name);
    }

    /**
     * TIPOS de ativo que têm ao menos um item reservável nesta entidade.
     *
     * @return array<int, array{itemtype: string, label: string, count: int, color: string, icon: string}>
     */
    public static function getReservableTypes(): array
    {
        return self::reduceItemsToTypes(self::getReservableItems());
    }

    /**
     * Agrupa uma lista de itens (no formato de `getReservableItems()`) por TIPO.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array{itemtype: string, label: string, count: int, color: string, icon: string}>
     */
    private static function reduceItemsToTypes(array $items): array
    {
        $types = [];

        foreach ($items as $item) {
            $itemtype = $item['itemtype'];

            if (!isset($types[$itemtype])) {
                $types[$itemtype] = [
                    'itemtype' => $itemtype,
                    'label'    => $item['type_label'],
                    'count'    => 0,

                    'color'    => EventProvider::getActorColor(crc32($itemtype)),
                    'icon'     => is_a($itemtype, \CommonGLPI::class, true)
                        ? $itemtype::getIcon()
                        : 'ti ti-package',
                ];
            }

            $types[$itemtype]['count']++;
        }

        uasort($types, static fn(array $a, array $b) => strcasecmp($a['label'], $b['label']));

        return array_values($types);
    }

    /**
     * Mesma lista de `getReservableTypes()`, para a tela de CONFIGURAÇÃO do administrador definir a cor de cada tipo (ver `Settings::getReservationTypeColors()`).
     *
     * @return array<int, array{itemtype: string, label: string, color: string, default: string}>
     */
    public static function getReservableTypesForAdmin(): array
    {
        $admin_colors = Settings::getReservationTypeColors();

        return array_map(
            static function (array $type) use ($admin_colors): array {
                $default = EventProvider::getActorColor(crc32($type['itemtype']));

                return [
                    'itemtype' => $type['itemtype'],
                    'label'    => $type['label'],
                    'color'    => $admin_colors[$type['itemtype']] ?? $default,
                    'default'  => $default,
                ];
            },
            self::reduceItemsToTypes(self::queryReservableItems())
        );
    }

    /**
     * Itens reserváveis para a grade de cores POR APARELHO da tela de Configuração.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getReservableItemsForAdmin(): array
    {
        return self::queryReservableItems();
    }

    /**
     * Cache por requisição da lista de itens reserváveis.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private static ?array $items_cache = null;

    /**
     * Itens reserváveis visíveis, em lista única.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getReservableItems(): array
    {
        if (self::$items_cache !== null) {
            return self::$items_cache;
        }

        if (!self::canView()) {
            return self::$items_cache = [];
        }

        return self::$items_cache = self::queryReservableItems();
    }

    /**
     * O mesmo levantamento de `getReservableItems()`, sem o `canView()`.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function queryReservableItems(): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = ReservationItem::getTable();

        $rows = $DB->request([
            'SELECT' => ['id', 'itemtype', 'items_id'],
            'FROM'   => $table,
            'WHERE'  => [
                'is_active' => 1,
            ] + getEntitiesRestrictCriteria($table, '', '', true),
        ]);

        $item_colors = Settings::getReservationItemColors();
        $type_colors = Settings::getReservationTypeColors();

        $items = [];

        foreach ($rows as $row) {
            $itemtype = (string) $row['itemtype'];

            try {
                $item = getItemForItemtype($itemtype);

                if ($item === false || !$item->getFromDB((int) $row['items_id'])) {
                    continue;
                }

                $id   = (int) $row['id'];
                $name = $item->getName();

                $items[] = [
                    'id'         => $id,
                    'itemtype'   => $itemtype,

                    'items_id'   => (int) $row['items_id'],
                    'name'       => $name,
                    'type_name'  => $item::getTypeName(1),
                    'type_label' => $item::getTypeName(2),

                    'color'      => $item_colors[$id]
                        ?? $type_colors[$itemtype]
                        ?? EventProvider::getActorColor($id),

                    'default'    => EventProvider::getActorColor($id),
                    'initials'   => self::getInitials($name),
                ];
            } catch (\Throwable $e) {
                /** @var \Psr\Log\LoggerInterface $PHPLOGGER */
                global $PHPLOGGER;
                $PHPLOGGER->error(sprintf(
                    'Pellissari Plus: could not resolve reservable item #%d (itemtype "%s", asset id %d): %s',
                    (int) $row['id'],
                    $itemtype,
                    (int) $row['items_id'],
                    $e->getMessage()
                ), ['exception' => $e]);
                continue;
            }
        }

        usort($items, static function (array $a, array $b): int {
            return [$a['type_label'], $a['name']] <=> [$b['type_label'], $b['name']];
        });

        return $items;
    }

    /**
     * Itens reserváveis LIVRES num intervalo.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getAvailableItems(string $begin, string $end): array
    {
        if ($begin === '' || $end === '' || $begin >= $end) {
            return [];
        }

        $begin_ts = strtotime($begin);
        $end_ts   = strtotime($end);
        if ($begin_ts !== false && $end_ts !== false) {
            $max_ts = $begin_ts + (730 * 86400);
            if ($end_ts > $max_ts) {
                $end = date('Y-m-d H:i:s', $max_ts);
            }
        }

        /** @var \DBmysql $DB */
        global $DB;

        $busy_ids = [];
        foreach (
            $DB->request([
            'SELECT'   => 'reservationitems_id',
            'DISTINCT' => true,
            'FROM'     => Reservation::getTable(),
            'WHERE'    => [
                'begin' => ['<', $end],
                'end'   => ['>', $begin],
            ],
            ]) as $row
        ) {
            $busy_ids[] = (int) $row['reservationitems_id'];
        }

        return array_values(array_filter(
            self::getReservableItems(),
            static fn(array $item) => !in_array($item['id'], $busy_ids, true)
        ));
    }

    /**
     * Mesma ideia de `getReservableTypes()`, mas só com os tipos que têm ao menos um item LIVRE no intervalo.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getAvailableTypes(string $begin, string $end): array
    {
        $types = [];

        foreach (self::getAvailableItems($begin, $end) as $item) {
            $itemtype = $item['itemtype'];

            if (!isset($types[$itemtype])) {
                $types[$itemtype] = [
                    'itemtype' => $itemtype,
                    'label'    => $item['type_label'],
                    'count'    => 0,
                ];
            }

            $types[$itemtype]['count']++;
        }

        uasort($types, static fn(array $a, array $b) => strcasecmp($a['label'], $b['label']));

        return array_values($types);
    }

    /**
     * Itens reserváveis dos tipos pedidos, para montar as faixas e restringir a consulta de reservas.
     *
     * @param array<int, string> $itemtypes
     * @return array<int, array<string, mixed>>
     */
    public static function getItemsForTypes(array $itemtypes): array
    {
        if ($itemtypes === []) {
            return [];
        }

        return array_values(array_filter(
            self::getReservableItems(),
            static fn(array $item) => in_array($item['itemtype'], $itemtypes, true)
        ));
    }

    /** Iniciais para o marcador do item. */
    private static function getInitials(string $name): string
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', trim($name)) ?: [];
        $parts = array_values(array_filter($parts, static fn($p) => $p !== ''));

        if ($parts === []) {
            return '?';
        }

        if (count($parts) === 1) {
            return mb_strtoupper(mb_substr($parts[0], 0, 2));
        }

        return mb_strtoupper(mb_substr($parts[0], 0, 1) . mb_substr($parts[1], 0, 1));
    }
}
