<?php

/** AJAX — ações de tarefa. Roteador FINO (padrão Project Flow): valida entrada, método e carrega a tarefa; toda a lógica vive em TaskActionService. */

use GlpiPlugin\Pellissariplus\Service\TaskActionService;
use GlpiPlugin\Pellissariplus\Support\Ajax;
use GlpiPlugin\Pellissariplus\TaskManager;

Session::checkLoginUser();

try {
    $input    = Ajax::input();
    $action   = (string) ($input['action']   ?? $_GET['action']   ?? '');
    $itemtype = (string) ($input['itemtype']  ?? $_GET['itemtype'] ?? '');
    $items_id = (int)     ($input['items_id'] ?? $_GET['items_id'] ?? 0);

    if (!in_array($itemtype, TaskManager::getTaskTypes(), true) || $items_id <= 0) {
        Ajax::json(false, ['message' => 'Invalid params.'], 400);
    }

    /** @var \TicketTask|\ChangeTask|\ProblemTask $task */
    $task = new $itemtype();
    if (!$task->getFromDB($items_id)) {
        Ajax::json(false, ['message' => 'Task not found.'], 404);
    }

    $service = new TaskActionService();

    switch ($action) {
        case 'complete':
            Ajax::requirePost();
            Ajax::respond($service->complete($task, $input, $_FILES));

        case 'reopen':
            Ajax::requirePost();
            Ajax::respond($service->reopen($task));

        case 'plan':
            Ajax::requirePost();
            Ajax::respond($service->plan($task, $input));

        case 'delete':
            Ajax::requirePost();
            Ajax::respond($service->delete($task));

        case 'pend':
            Ajax::requirePost();
            Ajax::respond($service->pend($task, $input));

        case 'unpend':
            Ajax::requirePost();
            Ajax::respond($service->unpend($task));

        case 'toggle_private':
            Ajax::requirePost();
            Ajax::respond($service->togglePrivate($task));

        case 'get_info':
            Ajax::respond($service->getInfo($task));

        default:
            Ajax::json(false, ['error' => 'Unknown action.'], 400);
    }
} catch (\Throwable $e) {
    \Toolbox::logError('[Pellissari Plus] task_actions: ' . $e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
