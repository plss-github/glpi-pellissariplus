<?php

/** Muda a situação (A fazer / Concluído) de UM compromisso — o que o arrastar entre colunas do Kanban por situação grava. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    Ajax::requirePost();
    Ajax::respond(EventService::changeState(Ajax::input()));
} catch (\Throwable $e) {
    \Toolbox::logError($e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
