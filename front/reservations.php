<?php

/** Refactory */

use Glpi\Exception\Http\AccessDeniedHttpException;
use GlpiPlugin\Pellissariplus\ReservationMenu;
use GlpiPlugin\Pellissariplus\ReservationView;

Session::checkLoginUser();

if (!ReservationView::canView()) {

    throw new AccessDeniedHttpException();
}

Html::header(
    Reservation::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'tools',
    ReservationMenu::getMenuItemKey(),

    ''
);

ReservationView::show();

Html::footer();
