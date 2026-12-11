<?php

/** Handler POST da aba "Pellissari Plus" em Configurar > Geral. */

use GlpiPlugin\Pellissariplus\PluginConfig;
use GlpiPlugin\Pellissariplus\Right;
use GlpiPlugin\Pellissariplus\Settings;

Session::checkRight(Right::NAME, Right::READ_ALL);

if (isset($_POST['update_features'])) {

    $values = [];
    foreach (array_keys(PluginConfig::getFeatureCards()) as $key) {
        $values[$key] = isset($_POST[$key]) ? '1' : '0';
    }
    Settings::save($values);

    Session::addMessageAfterRedirect(
        htmlescape(__('Configuration saved.', 'pellissariplus')),
        false,
        INFO
    );
}

Html::redirect(PluginConfig::getReturnUrl());
