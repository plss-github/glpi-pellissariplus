<?php

/** READ: painel "Prazos de SLA" para a atualização periódica no chamado (HTML; o JS troca corpo e resumo). */

use GlpiPlugin\Pellissariplus\Application\SlaPanelController;

Session::checkLoginUser();

header('Content-Type: text/html; charset=UTF-8');

$ticket = new Ticket();
if (!$ticket->getFromDB((int) ($_GET['tickets_id'] ?? 0)) || !SlaPanelController::canShow($ticket)) {
    http_response_code(404);
    return;
}

SlaPanelController::render($ticket);
