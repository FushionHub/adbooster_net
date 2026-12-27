<?php declare(strict_types=1);
require_once __DIR__ . '/../config/site_setting_and_config.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit;
}

$userId = current_user_id();

// Marking a notification read is a STATE CHANGE: it must only happen on POST
// (a cross-site GET link/img could otherwise trigger it silently — CSRF).
// The id may ride in the query string of the POST request (fetch() calls in
// app_footer.php), but the METHOD decides.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'POST required']);
    exit;
}

if (!csrf_verify()) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid security token.']);
    exit;
}

if (isset($_GET['id']) || isset($_POST['id'])) {
    $id = (int)($_POST['id'] ?? $_GET['id']);
    db()->update('notifications', ['is_read' => 1, 'read_at' => date('Y-m-d H:i:s')], 'id = ? AND user_id = ?', [$id, $userId]);
    echo json_encode(['success' => true]);
} else {
    db()->update('notifications', ['is_read' => 1, 'read_at' => date('Y-m-d H:i:s')], 'user_id = ? AND is_read = 0', [$userId]);
    echo json_encode(['success' => true]);
}
