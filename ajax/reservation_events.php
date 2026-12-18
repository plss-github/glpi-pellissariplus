<?php

/** Reservas dos itens pedidos, em JSON, para a tela de Reservas. */

use GlpiPlugin\Pellissariplus\ReservationView;
use GlpiPlugin\Pellissariplus\Service\ReservationService;
use GlpiPlugin\Pellissariplus\Support\Ajax;

Session::checkLoginUser();

if (!ReservationView::canView()) {
    http_response_code(403);
    return;
}

try {
    $events = ReservationService::calendar($_GET);
} catch (Throwable $e) {
    \Toolbox::logInFile('pellissariplus', $e->getMessage() . "\n");
    Ajax::json(false, ['message' => 'Could not load reservations.'], 500);
}

header('Content-Type: application/json; charset=UTF-8');
echo json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
