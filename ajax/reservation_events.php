<?php

/** Reservas dos itens pedidos, em JSON, para a tela de Reservas. */

use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Service\ReservationService;

Session::checkLoginUser();

if (!ReservationView::canView()) {
    http_response_code(403);
    return;
}

header('Content-Type: application/json; charset=UTF-8');
echo json_encode(ReservationService::calendar($_GET));
