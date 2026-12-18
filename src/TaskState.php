<?php

/** Lista fixa de ESTADOS de tarefa usada como critério "Status da tarefa" nos módulos de regras de negócios. */

namespace GlpiPlugin\Pellissariplus;

use CommonDropdown;
use GlpiPlugin\Pellissariplus\Support\Compat;

// GLPI 12 tipou as propriedades de CommonDBTM; o 11 não. O corpo fica em TaskStateTrait.
if (Compat::typedItemProperties()) {
    class TaskState extends CommonDropdown
    {
        use TaskStateTrait;

        public static string $rightname = 'config';
    }
} else {
    /** @psalm-suppress DuplicateClass -- declaração alternativa por versão do GLPI (ver Compat) */
    class TaskState extends CommonDropdown // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- uma declaração por versão do GLPI
    {
        use TaskStateTrait;

        public static $rightname = 'config';
    }
}
