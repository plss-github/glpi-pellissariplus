<?php

/** Casca mínima de `CommonDBTM` só para o sistema de notificação do GLPI ter um item de verdade para apontar (`NotificationEvent::raiseEvent()` espera um `CommonDBTM`, e o nome da classe de destino é resolvido a partir de `$item::class` — ver `NotificationTargetEventNoteItem`). */

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;

final class EventNoteItem extends CommonDBTM
{
    public static function getTable($classname = null): string
    {
        return EventNotes::getTable();
    }

    public static function getTypeName($nb = 0)
    {
        return __('Note', 'pellissariplus');
    }
}
