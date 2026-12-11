<?php

/** Ações sobre compartilhamentos de agenda. Recebe POST do formulário da tela de compartilhamentos e volta para ela. */

use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\ShareService;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

$result = ShareService::handle($_POST, (int) Session::getLoginUserID());

Session::addMessageAfterRedirect(htmlescape($result['message']), false, $result['ok'] ? INFO : ERROR);
Html::back();
return;
