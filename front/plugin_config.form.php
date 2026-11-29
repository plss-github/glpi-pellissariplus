<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * Handler POST da aba "Pellissari RefactoryTools" em Configurar > Geral.
 */

use GlpiPlugin\Refactorytools\PluginConfig;
use GlpiPlugin\Refactorytools\Right;
use GlpiPlugin\Refactorytools\Settings;

Session::checkRight(Right::NAME, Right::READ_ALL);

if (isset($_POST['update_features'])) {
    // Cada feature_* chega como '1' se marcado, ausente se desmarcado.
    // O hidden _features_defined garante que "todos desmarcados" seja
    // interpretado como "todas desligadas" e não como "POST incompleto".
    $features = Settings::getFeatureFlags();
    $values   = [];
    foreach (array_keys($features) as $key) {
        $values[$key] = isset($_POST[$key]) ? '1' : '0';
    }
    Settings::save($values);

    Session::addMessageAfterRedirect(
        htmlescape(__('Configuration saved.', 'refactorytools')),
        false,
        INFO
    );
}

Html::redirect(PluginConfig::getReturnUrl());
