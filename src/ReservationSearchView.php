<?php

namespace GlpiPlugin\Pellissariplus;

use CommonDBTM;
use GlpiPlugin\Pellissariplus\Support\Compat;

// GLPI 12 tipou as propriedades de CommonDBTM; o 11 não. O corpo fica em ReservationSearchViewTrait.
/** Itemtype read-only para usar com Search::show() no relatório de reservas. */
if (Compat::typedItemProperties()) {
    final class ReservationSearchView extends CommonDBTM
    {
        use ReservationSearchViewTrait;

        public static string $rightname = 'reservation';
    }
} else {
    /** @psalm-suppress DuplicateClass -- declaração alternativa por versão do GLPI (ver Compat) */
    final class ReservationSearchView extends CommonDBTM // phpcs:ignore PSR1.Classes.ClassDeclaration.MultipleClasses -- uma declaração por versão do GLPI
    {
        use ReservationSearchViewTrait;

        public static $rightname = 'reservation';
    }
}
