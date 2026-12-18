<?php

/** Refactory */

use GlpiPlugin\Pellissariplus\TaskCategoryConfig;
use GlpiPlugin\Pellissariplus\Right;

Session::checkLoginUser();

header('Content-Type: application/json');

if (!Right::canManageTaskSettings()) {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit;
}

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

$category = new TaskCategory();
if (!$category->getFromDB($categories_id) || !$category->canUpdateItem()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Access denied.']);
    exit;
}

TaskCategoryConfig::saveForCategory($categories_id, [
    'require_attachment_on_complete' => (int) ($_POST['require_attachment_on_complete'] ?? 0),
]);

echo json_encode(['success' => true]);
