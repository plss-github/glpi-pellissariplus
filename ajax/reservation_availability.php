<?php

/** Tipos e itens reserváveis LIVRES num intervalo, para o formulário de nova reserva. */

use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Service\ReservationService;

Session::checkLoginUser();

if (!ReservationView::canReserve()) {
    http_response_code(403);
    return;
}

header('Content-Type: application/json; charset=UTF-8');
echo json_encode(ReservationService::availability($_GET));
