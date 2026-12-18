<?php

/** Cria uma reserva, com as checagens que o formulário nativo não faz: justificativa obrigatória e reconferência de disponibilidade no servidor. */

use GlpiPlugin\Pellissariplus\Service\ReservationService;

Session::checkLoginUser();

$result = ReservationService::create($_POST);

if ($result['message'] !== '') {
    Session::addMessageAfterRedirect(htmlescape($result['message']), false, $result['msgtype']);
}
Html::back();
return;
