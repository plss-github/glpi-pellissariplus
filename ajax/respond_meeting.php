<?php

/** Resposta de UM convidado a uma Reunião ("Aceitar" / "Não posso participar"). */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    Ajax::requirePost();
    Ajax::respond(EventService::respondMeeting(Ajax::input()));
} catch (\Throwable $e) {
    \Toolbox::logError($e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
