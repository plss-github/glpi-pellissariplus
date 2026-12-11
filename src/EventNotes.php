<?php

/** Nota do gestor sobre UM compromisso do calendário, independente do itemtype real por trás dele (Chamado, Reserva, Lembrete...). */

namespace GlpiPlugin\Pellissariplus;

use DBConnection;
use Migration;
use NotificationEvent;

final class EventNotes
{
    public static function getTable(): string
    {
        return 'glpi_plugin_pellissariplus_notes';
    }

    public static function install(Migration $migration): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();

        $old_table = 'glpi_plugin_planner_notes';
        if (!$DB->tableExists($table) && $DB->tableExists($old_table)) {
            $DB->doQuery("RENAME TABLE `{$old_table}` TO `{$table}`");
        }

        $charset   = DBConnection::getDefaultCharset();
        $collation = DBConnection::getDefaultCollation();

        if (!$DB->tableExists($table)) {
            $DB->doQuery("
                CREATE TABLE `{$table}` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `itemtype` VARCHAR(100) NOT NULL,
                    `items_id` INT UNSIGNED NOT NULL,
                    `users_id_owner` INT UNSIGNED NOT NULL,
                    `users_id_author` INT UNSIGNED NOT NULL,
                    `note` TEXT NOT NULL,
                    `date_mod` TIMESTAMP NULL DEFAULT NULL,
                    PRIMARY KEY (`id`),
                    KEY `pair` (`itemtype`, `items_id`),
                    KEY `users_id_owner` (`users_id_owner`)
                ) ENGINE=InnoDB DEFAULT CHARSET={$charset} COLLATE={$collation}
            ");

            return;
        }

        if ($DB->fieldExists($table, 'itemtype') && self::hasUniqueIndex($table, 'unicity')) {
            $DB->doQuery("ALTER TABLE `{$table}` DROP INDEX `unicity`");
            $DB->doQuery("ALTER TABLE `{$table}` ADD INDEX `pair` (`itemtype`, `items_id`)");
        }
    }

    private static function hasUniqueIndex(string $table, string $index_name): bool
    {
        /** @var \DBmysql $DB */
        global $DB;

        $result = $DB->doQuery('SHOW INDEX FROM `' . $table . '` WHERE Key_name = ' . $DB->quoteValue($index_name));

        return $result !== false && $DB->numrows($result) > 0;
    }

    public static function uninstall(): void
    {
        /** @var \DBmysql $DB */
        global $DB;

        $table = self::getTable();
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `{$table}`");
        }
    }

    /**
     * Uma consulta só, pelos pares (itemtype, items_id) já presentes na resposta.
     *
     * @param array<int, array{0: string, 1: int}> $pairs  lista de [itemtype, items_id]
     * @return array<string, array<int, array{id: int, note: string, author_name: string, users_id_owner: int, date_mod: string}>> chave "itemtype|items_id", notas mais recentes primeiro
     */
    public static function getForPairs(array $pairs): array
    {
        /** @var \DBmysql $DB */
        global $DB;

        if ($pairs === []) {
            return [];
        }

        $or = [];
        foreach ($pairs as [$type, $id]) {
            $or[] = ['itemtype' => (string) $type, 'items_id' => (int) $id];
        }

        $rows = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['OR' => $or],
            'ORDER' => 'date_mod DESC',
        ]);

        $out = [];
        foreach ($rows as $row) {
            if ((string) $row['note'] === '') {
                continue;
            }
            $key = $row['itemtype'] . '|' . $row['items_id'];
            $out[$key][] = [
                'id'             => (int) $row['id'],
                'note'           => (string) $row['note'],
                'author_name'    => EventProvider::getUserName((int) $row['users_id_author']),
                'users_id_owner' => (int) $row['users_id_owner'],
                'date_mod'       => (string) $row['date_mod'],
            ];
        }

        return $out;
    }

    /** Grava uma nota de um compromisso. Sem `$note_id`, sempre acrescenta uma linha nova ao histórico — não sobrescreve a anterior, é assim que várias notas convivem no mesmo compromisso. Com `$note_id`, edita aquela nota específica no lugar (o chamador já confirmou que ela pertence a este par itemtype/items_id antes de chegar aqui). Nota vazia só é aceita em conjunto com `$note_id`, e apaga a linha em vez de gravar texto vazio. */
    public static function save(
        string $itemtype,
        int $items_id,
        int $users_id_owner,
        int $users_id_author,
        string $note,
        int $note_id = 0
    ): bool {
        /** @var \DBmysql $DB */
        global $DB;

        $note = trim($note);

        if ($note === '') {
            if ($note_id <= 0) {
                return false;
            }

            return $DB->delete(self::getTable(), [
                'id'              => $note_id,
                'itemtype'        => $itemtype,
                'items_id'        => $items_id,

                'users_id_author' => $users_id_author,
            ]);
        }

        $fields = [
            'itemtype'        => $itemtype,
            'items_id'        => $items_id,
            'users_id_owner'  => $users_id_owner,
            'users_id_author' => $users_id_author,
            'note'            => $note,
            'date_mod'        => date('Y-m-d H:i:s'),
        ];

        if ($note_id > 0) {
            $ok = (bool) $DB->update(self::getTable(), $fields, [
                'id'              => $note_id,
                'itemtype'        => $itemtype,
                'items_id'        => $items_id,

                'users_id_author' => $users_id_author,
            ]);
        } else {
            $ok      = (bool) $DB->insert(self::getTable(), $fields);
            $note_id = (int) $DB->insertId();
        }

        if ($ok && $note_id > 0 && $users_id_owner !== $users_id_author) {
            self::notify($note_id, $fields);
        }

        return $ok;
    }

    /**
     * Dispara a notificação (ver `NotificationTargetEventNoteItem`), num `EventNoteItem` montado à mão com os campos já gravados.
     *
     * @param array<string, mixed> $fields
     */
    private static function notify(int $note_id, array $fields): void
    {
        $item = new EventNoteItem();
        $item->fields = ['id' => $note_id] + $fields;

        NotificationEvent::raiseEvent('new_note', $item);
    }
}
