<?php

/** Refactory */

use GlpiPlugin\Pellissariplus\EntityConfig;
use GlpiPlugin\Pellissariplus\Right;

Session::checkLoginUser();

header('Content-Type: application/json');

if (!Right::canManageTaskSettings()) {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit;
}

$action      = (string) ($_POST['action'] ?? $_GET['action'] ?? '');
$entities_id = (int)   ($_POST['entities_id'] ?? $_GET['entities_id'] ?? 0);

switch ($action) {
    case 'save':
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            http_response_code(405);
            echo json_encode(['success' => false]);
            exit;
        }

        if (!Session::haveAccessToEntity($entities_id)) {
            http_response_code(403);
            echo json_encode(['success' => false, 'message' => 'Access denied.']);
            exit;
        }
        $template_id = (int) ($_POST['task_completion_templates_id'] ?? 0);
        $ok = EntityConfig::saveTaskTemplate($entities_id, $template_id);

        echo json_encode(['success' => $ok]);
        break;

    default:
        http_response_code(400);
        echo json_encode(['success' => false, 'message' => 'Unknown action.']);
}
