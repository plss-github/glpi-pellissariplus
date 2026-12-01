<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * AJAX — ações de tarefa (concluir, etc.).
 *
 * ?action=complete   POST  conclui a tarefa com tempo + nota
 * ?action=get_info   GET   retorna JSON com state e permissões
 */

use GlpiPlugin\Refactorytools\TaskManager;

Session::checkLoginUser();

// CSRF validado pelo CheckCsrfListener do kernel antes deste arquivo ser incluído.

header('Content-Type: application/json');

$action   = (string) ($_POST['action']   ?? $_GET['action']   ?? '');
$itemtype = (string) ($_POST['itemtype'] ?? $_GET['itemtype'] ?? '');
$items_id = (int)   ($_POST['items_id']  ?? $_GET['items_id']  ?? 0);

if (!in_array($itemtype, TaskManager::getTaskTypes(), true) || $items_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid params.']);
    exit;
}

/** @var \TicketTask|\ChangeTask|\ProblemTask $task */
$task = new $itemtype();
if (!$task->getFromDB($items_id)) {
    http_response_code(404);
    echo json_encode(['success' => false, 'message' => 'Task not found.']);
    exit;
}

switch ($action) {

    case 'complete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST required.']);
            exit;
        }
        $result = TaskManager::completeTask($itemtype, $items_id, $_POST, $_FILES);
        echo json_encode($result);
        break;

    case 'reopen':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST required.']);
            exit;
        }
        if (!TaskManager::canUserComplete($task)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied.']);
            exit;
        }
        $ok = $task->update(['id' => $items_id, 'state' => TaskManager::STATE_TODO]);
        if (!$ok) {
            echo json_encode(['success' => false, 'message' => __('Could not update the task.', 'refactorytools')]);
            break;
        }
        $new_state = TaskManager::STATE_TODO;
        echo json_encode([
            'success'        => true,
            'state'          => $new_state,
            'state_label'    => TaskManager::getStateLabel($new_state),
            'state_class'    => TaskManager::getStateClass($new_state),
            'conclude_label' => __('Conclude', 'refactorytools'),
        ]);
        break;

    case 'delete':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false, 'message' => 'POST required.']);
            exit;
        }
        if (!$task->canDelete()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied.']);
            exit;
        }
        $ok = $task->delete(['id' => $items_id]);
        echo json_encode(['success' => (bool) $ok]);
        break;

    case 'get_info':
        // S1: verifica permissão de leitura antes de expor dados da tarefa
        if (!$task->canView()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied.']);
            exit;
        }
        echo json_encode([
            'id'           => $items_id,
            'itemtype'     => $itemtype,
            'state'        => (int) $task->fields['state'],
            'can_complete' => TaskManager::canUserComplete($task),
            'state_label'  => TaskManager::getStateLabel((int) $task->fields['state']),
            'state_class'  => TaskManager::getStateClass((int) $task->fields['state']),
        ]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action.']);
}
