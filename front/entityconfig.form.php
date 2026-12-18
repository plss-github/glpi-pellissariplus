<?php

/** Handler POST da aba "Pellissari Plus" em Administração > Entidades. */

use GlpiPlugin\Pellissariplus\EntityConfig;

Session::checkLoginUser();

$entities_id = (int) ($_POST['entities_id'] ?? 0);
$entity      = new Entity();

if (isset($_POST['_refactory_entity_update']) && $entities_id >= 0 && $entity->getFromDB($entities_id)) {
    $entity->check($entities_id, UPDATE);
    EntityConfig::saveForEntity($entities_id, $_POST);
    Session::addMessageAfterRedirect(
        htmlescape(__('Configuration saved.', 'pellissariplus')),
        false,
        INFO
    );
}

Html::back();
