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

    $task_types = TaskManager::getTaskTypes();
    $type_index = array_search($itemtype, $task_types, true);
    if ($type_index === false || $items_id <= 0) {
        Ajax::json(false, ['message' => 'Invalid params.'], 400);
    }

    /** @var \TicketTask|\ChangeTask|\ProblemTask $task */
    $task = new $task_types[$type_index]();
    if (!$task->getFromDB($items_id)) {
        Ajax::json(false, ['message' => 'Task not found.'], 404);
    }

    $service = new TaskActionService();

    if (in_array($action, ['complete', 'reopen', 'plan', 'delete', 'pend', 'unpend', 'toggle_private'], true)) {
        Ajax::requirePost();
    }

    Ajax::respond(match ($action) {
        'complete'       => $service->complete($task, $input, $_FILES),
        'reopen'         => $service->reopen($task),
        'plan'           => $service->plan($task, $input),
        'delete'         => $service->delete($task),
        'pend'           => $service->pend($task, $input),
        'unpend'         => $service->unpend($task),
        'toggle_private' => $service->togglePrivate($task),
        'get_info'       => $service->getInfo($task),
        default          => Ajax::json(false, ['error' => 'Unknown action.'], 400),
    });
} catch (\Throwable $e) {
    \Toolbox::logError('[Pellissari Plus] task_actions: ' . $e->getMessage());
    Ajax::json(false, ['message' => 'Internal error.'], 500);
}
