<?php

/** Histórico de reservas — quem criou/editou/cancelou cada uma. Qualquer pessoa com acesso à tela de Reservas pode ver o histórico. */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Pellissariplus\ReservationAuditSearch;
use GlpiPlugin\Pellissariplus\ReservationMenu;
use GlpiPlugin\Pellissariplus\Settings;

/** @var array $CFG_GLPI */
global $CFG_GLPI;

Session::checkLoginUser();

if (!Settings::canViewReservationHistory()) {
    throw new AccessDeniedHttpException();
}

Html::header(
    __('Reservation history', 'pellissariplus'),
    $_SERVER['PHP_SELF'],
    'tools',
    ReservationMenu::getMenuItemKey(),
    'refactory_reservation_history'
);

$can_report = Settings::canViewReservationReport();
echo '<ul class="nav nav-tabs mb-0 px-3 pt-2">';
echo '<li class="nav-item"><a class="nav-link" href="' . htmlescape($CFG_GLPI['root_doc']) . '/plugins/pellissariplus/front/reservations.php"><i class="ti ti-calendar me-1"></i>' . htmlescape(__('Reservations', 'pellissariplus')) . '</a></li>';
echo '<li class="nav-item"><a class="nav-link active" href="#"><i class="ti ti-history me-1"></i>' . htmlescape(__('History', 'pellissariplus')) . '</a></li>';
if ($can_report) {
    echo '<li class="nav-item"><a class="nav-link" href="' . htmlescape($CFG_GLPI['root_doc']) . '/plugins/pellissariplus/front/reservation_report.php"><i class="ti ti-chart-bar me-1"></i>' . htmlescape(__('Reports', 'pellissariplus')) . '</a></li>';
}
echo '</ul>';

Search::show(ReservationAuditSearch::class);

Html::footer();
