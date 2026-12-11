<?php

/** Grava (ou apaga, se vazia) a nota de gestor de UM compromisso do calendário. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    Ajax::requirePost();
    Ajax::respond(EventService::saveNote(Ajax::input()));
} catch (\Throwable $e) {
    \Toolbox::logError($e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
