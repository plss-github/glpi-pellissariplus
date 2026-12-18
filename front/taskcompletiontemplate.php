<?php

/** Lista de modelos de conclusão de tarefa. */

use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;

Session::checkLoginUser();

/** @var array $CFG_GLPI */
global $CFG_GLPI;

if (!TaskCompletionTemplate::canView()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

Html::header(
    TaskCompletionTemplate::getTypeName(Session::getPluralNumber()),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins',
    'pellissariplus'
);

if (TaskCompletionTemplate::canCreate()) {
    $add_url = $CFG_GLPI['root_doc']
        . '/plugins/pellissariplus/front/taskcompletiontemplate.form.php';
    echo '<div class="mb-3">';
    echo '<a class="btn btn-primary" href="' . htmlescape($add_url) . '">';
    echo '<i class="ti ti-plus me-1"></i>' . __s('Add');
    echo '</a>';
    echo '</div>';
}

Search::show(TaskCompletionTemplate::class);

Html::footer();
