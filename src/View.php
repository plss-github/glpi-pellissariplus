<?php

/**
 * Fachada fina das telas.
 *
 * @see \GlpiPlugin\Pellissariplus\Application\AgendaController
 * @see \GlpiPlugin\Pellissariplus\Application\ShareController
 */

namespace GlpiPlugin\Pellissariplus;

use GlpiPlugin\Pellissariplus\Application\AgendaController;
use GlpiPlugin\Pellissariplus\Application\ShareController;

final class View
{
    /** Tela principal: a agenda. */
    public static function showRefactory(): void
    {
        AgendaController::render();
    }

    /** Tela de compartilhamentos. */
    public static function showShares(): void
    {
        ShareController::render();
    }
}
