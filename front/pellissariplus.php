<?php

/** Tela principal: a agenda remodelada. */

use GlpiPlugin\Pellissariplus\Menu;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\View;

Session::checkRight(Right::NAME, Right::USE_PELLISSARIPLUS);

Html::header(
    Menu::getScreenTitle(),
    $_SERVER['PHP_SELF'],
    'helpdesk',
    Menu::getMenuItemKey(),
    'pellissariplus_agenda'
);

View::showRefactory();

Html::footer();
