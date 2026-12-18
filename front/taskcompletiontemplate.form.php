<?php

/** Formulário de criação / edição de modelo de conclusão de tarefa. */

use GlpiPlugin\Pellissariplus\TaskCompletionTemplate;

Session::checkLoginUser();

/** @var array $CFG_GLPI */
global $CFG_GLPI;

$template = new TaskCompletionTemplate();

if (isset($_POST['add'])) {
    $template->check(-1, CREATE);
    $newid = $template->add($_POST);
    Html::redirect($CFG_GLPI['root_doc']
        . '/plugins/pellissariplus/front/taskcompletiontemplate.form.php?id=' . $newid);
    return;
}

if (isset($_POST['update'])) {
    $template->check($_POST['id'], UPDATE);
    $template->update($_POST);
    Html::back();
    return;
}

if (isset($_POST['delete'])) {
    $template->check($_POST['id'], DELETE);
    $template->delete($_POST);
    $template->redirectToList();
    return;
}

if (isset($_POST['purge'])) {
    $template->check($_POST['id'], PURGE);
    $template->delete($_POST, 1);
    $template->redirectToList();
    return;
}

$id = isset($_GET['id']) ? (int) $_GET['id'] : -1;

if ($id > 0) {
    $template->check($id, READ);
} else {
    $template->check(-1, READ);
}

Html::header(
    TaskCompletionTemplate::getTypeName(1),
    $_SERVER['PHP_SELF'],
    'config',
    'plugins',
    'pellissariplus'
);

$template->display(['id' => $id]);

Html::footer();
