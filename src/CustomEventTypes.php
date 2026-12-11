<?php

/** Tipos de compromisso CUSTOMIZADOS, criados pelo administrador na tela de Configuração (aba Planejamento). */

namespace GlpiPlugin\Pellissariplus;

use PlanningEventCategory;
use PlanningExternalEvent;

final class CustomEventTypes
{
    public const TABLE = 'glpi_plugin_pellissariplus_eventtypes';

    /** Prefixo da chave virtual de um tipo customizado. */
    public const KEY_PREFIX = PlanningExternalEvent::class . ':cat:';

    /**
     * Ícones oferecidos no seletor.
     *
     * @var array<int, string>
     */
    public const ICON_CHOICES = [
        'ti ti-calendar-event',
        'ti ti-calendar-time',
        'ti ti-briefcase',
        'ti ti-users',
        'ti ti-user',
        'ti ti-plane',
        'ti ti-car',
        'ti ti-door-enter',
        'ti ti-building',
        'ti ti-map-pin',
        'ti ti-tool',
        'ti ti-note',
        'ti ti-flag',
        'ti ti-star',
        'ti ti-coffee',
        'ti ti-heart',
        'ti ti-school',
        'ti ti-presentation',
        'ti ti-phone',
        'ti ti-video',
    ];

    public const DEFAULT_ICON  = 'ti ti-calendar-event';
    public const DEFAULT_COLOR = '#6366f1';

    /**
     * Cache por requisição.
     *
     * @var array<int, array<string, mixed>>|null
     */
    private static ?array $cache = null;

    /**
     * Todos os tipos customizados, ativos e inativos.
     *
     * @return array<int, array{id:int, category_id:int, key:string, label:string, icon:string, color:string, is_active:bool}>
     */
    public static function getAll(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }

        /** @var \DBmysql $DB */
        global $DB;

        $out = [];
        if ($DB->tableExists(self::TABLE)) {
            foreach ($DB->request(['FROM' => self::TABLE, 'ORDER' => 'name', 'LIMIT' => 200]) as $row) {
                $category_id = (int) $row['planningeventcategories_id'];
                $out[] = [
                    'id'          => (int) $row['id'],
                    'category_id' => $category_id,
                    'key'         => self::keyFor($category_id),
                    'label'       => (string) $row['name'],
                    'icon'        => self::sanitizeIcon((string) ($row['icon'] ?? '')),
                    'color'       => self::sanitizeColor((string) ($row['color'] ?? '')),
                    'is_active'   => (int) $row['is_active'] === 1,
                ];
            }
        }

        self::$cache = $out;
        return $out;
    }

    /** Esvazia o cache por requisição (após uma gravação). */
    public static function flushCache(): void
    {
        self::$cache = null;
    }

    /**
     * Só os tipos ativos.
     *
     * @return array<int, array{id:int, category_id:int, key:string, label:string, icon:string, color:string, is_active:bool}>
     */
    public static function getActive(): array
    {
        return array_values(array_filter(self::getAll(), static fn($t) => $t['is_active']));
    }

    /** @return array<int, string> chaves virtuais dos tipos ativos */
    public static function getActiveKeys(): array
    {
        return array_map(static fn($t) => $t['key'], self::getActive());
    }

    public static function keyFor(int $category_id): string
    {
        return self::KEY_PREFIX . $category_id;
    }

    public static function isCustomKey(string $key): bool
    {
        return str_starts_with($key, self::KEY_PREFIX);
    }

    public static function categoryIdFromKey(string $key): int
    {
        if (!self::isCustomKey($key)) {
            return 0;
        }
        return (int) substr($key, strlen(self::KEY_PREFIX));
    }

    /**
     * @return array{id:int, category_id:int, key:string, label:string, icon:string, color:string, is_active:bool}|null
     */
    public static function findByKey(string $key): ?array
    {
        $category_id = self::categoryIdFromKey($key);
        if ($category_id <= 0) {
            return null;
        }
        return self::findByCategoryId($category_id);
    }

    /**
     * Busca pelo id da categoria.
     *
     * @return array{id:int, category_id:int, key:string, label:string, icon:string, color:string, is_active:bool}|null
     */
    public static function findByCategoryId(int $category_id): ?array
    {
        foreach (self::getActive() as $type) {
            if ($type['category_id'] === $category_id) {
                return $type;
            }
        }
        return null;
    }

    /** Cria um tipo: uma `PlanningEventCategory` nova + a linha nesta tabela. Devolve o id da linha, ou 0 em falha/entrada inválida. */
    public static function create(string $name, string $icon, string $color): int
    {
        /** @var \DBmysql $DB */
        global $DB;

        $name = self::sanitizeName($name);
        if ($name === '' || !$DB->tableExists(self::TABLE)) {
            return 0;
        }

        $category = new PlanningEventCategory();
        $category_id = (int) $category->add([
            'name'    => $name,
            'comment' => __('Created by the Pellissari Plus plugin as a custom commitment type.', 'pellissariplus'),
        ]);
        if ($category_id <= 0) {
            return 0;
        }

        $DB->insert(self::TABLE, [
            'planningeventcategories_id' => $category_id,
            'name'      => $name,
            'icon'      => self::sanitizeIcon($icon),
            'color'     => self::sanitizeColor($color),
            'is_active' => 1,
        ]);

        self::flushCache();
        return (int) $DB->insertId();
    }

    /** Atualiza nome/ícone/cor/ativo de um tipo. O nome também é propagado para a `PlanningEventCategory` associada, para que o compromisso apareça com o nome certo também no formulário nativo de evento externo. */
    public static function update(int $id, string $name, string $icon, string $color, bool $is_active): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $name = self::sanitizeName($name);
        if ($id <= 0 || $name === '' || !$DB->tableExists(self::TABLE)) {
            return false;
        }

        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        if (!$row) {
            return false;
        }

        $DB->update(self::TABLE, [
            'name'      => $name,
            'icon'      => self::sanitizeIcon($icon),
            'color'     => self::sanitizeColor($color),
            'is_active' => $is_active ? 1 : 0,
        ], ['id' => $id]);

        $category_id = (int) $row['planningeventcategories_id'];
        if ($category_id > 0) {
            $category = new PlanningEventCategory();
            if ($category->getFromDB($category_id)) {
                $category->update(['id' => $category_id, 'name' => $name]);
            }
        }

        self::flushCache();
        return true;
    }

    /** Remove o tipo. A `PlanningEventCategory` NÃO é apagada: eventos já criados continuam apontando para ela (e passam a aparecer como Evento Externo genérico). Apagar a categoria órfanaria esses eventos. */
    public static function delete(int $id): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($id <= 0 || !$DB->tableExists(self::TABLE)) {
            return false;
        }

        $DB->delete(self::TABLE, ['id' => $id]);
        self::flushCache();
        return true;
    }

    private static function sanitizeName(string $name): string
    {
        return mb_substr(trim($name), 0, 150);
    }

    public static function sanitizeIcon(string $icon): string
    {
        $icon = trim($icon);
        return in_array($icon, self::ICON_CHOICES, true) ? $icon : self::DEFAULT_ICON;
    }

    public static function sanitizeColor(string $color): string
    {
        $color = trim($color);
        return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1
            ? strtolower($color)
            : self::DEFAULT_COLOR;
    }

    public static function install(\Migration $migration): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $charset   = \DBConnection::getDefaultCharset();
        $collation = \DBConnection::getDefaultCollation();
        $sign      = \DBConnection::getDefaultPrimaryKeySignOption();
        $table     = self::TABLE;

        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` (
                `id` int {$sign} NOT NULL AUTO_INCREMENT,
                `planningeventcategories_id` int {$sign} NOT NULL,
                `name` varchar(255) NOT NULL,
                `icon` varchar(100) NOT NULL DEFAULT '',
                `color` varchar(7) NOT NULL DEFAULT '',
                `is_active` tinyint(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (`id`),
                UNIQUE KEY `planningeventcategories_id` (`planningeventcategories_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation} ROW_FORMAT=DYNAMIC");
        }
    }

    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;
        if ($DB->tableExists(self::TABLE)) {
            $DB->dropTable(self::TABLE);
        }
    }
}
