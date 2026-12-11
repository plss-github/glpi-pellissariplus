<?php

/** Cria um novo compromisso na agenda ("+ Novo compromisso"). */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\EventService;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

$result = EventService::createEvent($_POST);

Session::addMessageAfterRedirect(htmlescape($result['message']), false, $result['msgtype']);
Html::back();
return;
