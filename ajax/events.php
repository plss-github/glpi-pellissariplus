<?php

/** Eventos da agenda, em JSON, para o FullCalendar. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Support\Ajax;
use GlpiPlugin\Pellissariplus\Service\EventService;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

try {
    $events = EventService::calendar($_GET);
} catch (Throwable $e) {
    \Toolbox::logInFile('pellissariplus', $e->getMessage() . "\n");
    Ajax::json(false, ['message' => 'Could not load events.'], 500);
}

header('Content-Type: application/json; charset=UTF-8');
echo json_encode($events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
