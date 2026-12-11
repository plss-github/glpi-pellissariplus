<?php

/** Cancela (envia para a lixeira) UM compromisso — a ação "Cancelar" do popover. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    Ajax::requirePost();
    Ajax::respond(EventService::cancelItem(Ajax::input()));
} catch (\Throwable $e) {
    \Toolbox::logError($e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
