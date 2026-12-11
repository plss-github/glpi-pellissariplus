<?php

/** Grava a ordem das colunas de SITUAÇÃO do Kanban de Planejamento, DE QUEM ESTÁ LOGADO — sem `users_id` na requisição, ninguém reordena a tela de outra pessoa. */

use GlpiPlugin\Pellissariplus\KanbanPrefs;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    Ajax::requirePost();
    $input  = Ajax::input();
    $states = $input['states'] ?? [];
    if (!is_array($states)) {
        $states = [$states];
    }
    Ajax::json((bool) KanbanPrefs::saveStateOrder((int) Session::getLoginUserID(), $states));
} catch (\Throwable $e) {
    \Toolbox::logError($e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
