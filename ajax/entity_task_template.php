<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * AJAX — modelo de conclusão de tarefa por entidade.
 *
 * POST  ?action=save   entities_id + task_completion_templates_id
 */

use GlpiPlugin\Refactorytools\EntityConfig;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

// CSRF validado pelo CheckCsrfListener do kernel antes deste arquivo ser incluído.

header('Content-Type: application/json');

$action      = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
$entities_id = (int)   ($_POST['entities_id'] ?? $_GET['entities_id'] ?? 0);

switch ($action) {
    case 'save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false]);
            exit;
        }
        // S1: verifica se o usuário tem acesso à entidade antes de salvar
        if (!Session::haveAccessToEntity($entities_id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied.']);
            exit;
        }
        $template_id = (int) ($_POST['task_completion_templates_id'] ?? 0);
        $ok = EntityConfig::saveTaskTemplate($entities_id, $template_id);
        // B4: propaga falha real de DB em vez de reportar sucesso sempre
        echo json_encode(['success' => $ok]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
}
