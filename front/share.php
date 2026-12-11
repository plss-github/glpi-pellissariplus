<?php

/** Compartilhamentos de agenda: conceder, pedir, aceitar, recusar, revogar. */

use GlpiPlugin\Pellissariplus\Menu;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Share;
use GlpiPlugin\Pellissariplus\View;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

Html::header(
    Share::getTypeName(2),
    $_SERVER['PHP_SELF'],
    'helpdesk',
    Menu::getMenuItemKey(),
    'refactory_share'
);

View::showShares();

Html::footer();
