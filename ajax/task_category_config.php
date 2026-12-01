<?php

/**
 * RefactoryTools
 * -----------------------------------------------------------------------------
 * AJAX — salva configuração de regra de conclusão por categoria de tarefa.
 *
 * POST  taskcategories_id + require_attachment_on_complete (0|1)
 */

use GlpiPlugin\Refactorytools\TaskCategoryConfig;

Session::checkLoginUser();
Session::checkRight('config', UPDATE);

// CSRF validado pelo CheckCsrfListener do kernel antes deste arquivo ser incluído.

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false]);
    exit;
}

$categories_id = (int) ($_POST['taskcategories_id'] ?? 0);

if ($categories_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid category id.']);
    exit;
}

TaskCategoryConfig::saveForCategory($categories_id, [
    'require_attachment_on_complete' => (int) ($_POST['require_attachment_on_complete'] ?? 0),
]);

echo json_encode(['success' => true]);
