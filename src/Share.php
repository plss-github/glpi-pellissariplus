<?php

/** Compartilhamento de agenda entre dois usuários. Tabela: glpi_plugin_pellissariplus_shares */

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;
use GlpiPlugin\Pellissariplus\Support\Compat;

// GLPI 12 tipou as propriedades de CommonDBTM; o 11 não. O corpo fica em ShareTrait.
if (Compat::typedItemProperties()) {
    class Share extends CommonDBTM
    {
        use ShareTrait;

        public static string $rightname = Right::NAME;

        /** Histórico na aba "Histórico" do item. */
        public bool $dohistory = true;
    }
} else {
    /** @psalm-suppress DuplicateClass -- declaração alternativa por versão do GLPI (ver Compat) */
    class Share extends CommonDBTM // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- uma declaração por versão do GLPI
    {
        use ShareTrait;

        public static $rightname = Right::NAME;

        /** Histórico na aba "Histórico" do item. */
        public $dohistory = true;
    }
}
