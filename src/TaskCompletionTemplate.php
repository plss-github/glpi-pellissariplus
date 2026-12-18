<?php

/** Modelo de conclusão de tarefa: define quais campos são obrigatórios ao concluir uma tarefa via o modal do plugin. */

namespace GlpiPlugin\Pellissariplus;

use CommonDropdown;
use GlpiPlugin\Pellissariplus\Support\Compat;

// GLPI 12 tipou as propriedades de CommonDBTM; o 11 não. O corpo fica em TaskCompletionTemplateTrait.
if (Compat::typedItemProperties()) {
    class TaskCompletionTemplate extends CommonDropdown
    {
        use TaskCompletionTemplateTrait;

        public static string $rightname = 'config';
    }
} else {
    /** @psalm-suppress DuplicateClass -- declaração alternativa por versão do GLPI (ver Compat) */
    class TaskCompletionTemplate extends CommonDropdown // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- uma declaração por versão do GLPI
    {
        use TaskCompletionTemplateTrait;

        public static $rightname = 'config';
    }
}
