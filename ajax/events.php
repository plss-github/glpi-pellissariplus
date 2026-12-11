<?php

/** Eventos da agenda, em JSON, para o FullCalendar. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

header('Content-Type: application/json; charset=UTF-8');
echo json_encode(EventService::calendar($_GET));
