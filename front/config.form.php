<?php

/** Configuração do plugin. */

use GlpiPlugin\Pellissariplus\Application\ConfigController;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Service\ConfigService;

Session::checkRight(Right::NAME, Right::READ_ALL);

if (isset($_POST['update'])) {
    ConfigService::saveSettings($_POST);
    Session::addMessageAfterRedirect(
        htmlescape(__('Configuration saved.', 'pellissariplus')),
        false,
        INFO
    );
    Html::back();
    return;
}

if (isset($_POST['_pl_customtype_create'])) {
    if (ConfigService::createCustomType($_POST)) {
        Session::addMessageAfterRedirect(htmlescape(__('Commitment type created.', 'pellissariplus')), false, INFO);
    }
    Html::back();
    return;
}
if (isset($_POST['_pl_customtype_update'])) {
    if (ConfigService::updateCustomType($_POST)) {
        Session::addMessageAfterRedirect(htmlescape(__('Commitment type updated.', 'pellissariplus')), false, INFO);
    }
    Html::back();
    return;
}
if (isset($_POST['_pl_customtype_delete'])) {
    if (ConfigService::deleteCustomType($_POST)) {
        Session::addMessageAfterRedirect(htmlescape(__('Commitment type removed.', 'pellissariplus')), false, INFO);
    }
    Html::back();
    return;
}

$section = ConfigController::resolveSection($_GET);

Html::header(
    __('Plugin configuration', 'pellissariplus'),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins',
    'pellissariplus'
);

ConfigController::render($section);

Html::footer();
