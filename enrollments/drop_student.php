<?php
/**
 * Drop / Undrop Student
 * Endpoint: POST /enrollments/drop_student.php
 * Body: { "class_id": 1, "student_id": 2, "action": "drop" | "undrop" }
 */

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit();
}

require_once '../core/Database.php';

$database = new Database();
$db = $database->getConnection();

// Get user ID from token
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
$token = str_replace('Bearer ', '', $authHeader);

if (empty($token)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'No token provided']);
    exit();
}

$decoded = explode(':', base64_decode($token));
$userId = $decoded[0] ?? null;

if (!$userId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid token']);
    exit();
}

$input     = json_decode(file_get_contents('php://input'), true) ?? [];
$classId   = $input['class_id'] ?? null;
$studentId = $input['student_id'] ?? null;
$action    = $input['action'] ?? null;

if (!$classId || !$studentId || !in_array($action, ['drop', 'undrop'], true)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'class_id, student_id and a valid action are required']);
    exit();
}

try {
    // Verify the class belongs to this instructor
    $verifyStmt = $db->prepare("SELECT id FROM classes WHERE id = ? AND instructor_id = ?");
    $verifyStmt->execute([$classId, $userId]);

    if (!$verifyStmt->fetch()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'You do not have access to this class']);
        exit();
    }

    // Verify the student is enrolled in this class
    $checkStmt = $db->prepare("SELECT 1 FROM enrollments WHERE class_id = ? AND student_id = ? AND status = 'active'");
    $checkStmt->execute([$classId, $studentId]);

    if (!$checkStmt->fetch()) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Student is not enrolled in this class']);
        exit();
    }

    $isDropped = $action === 'drop' ? 1 : 0;

    $stmt = $db->prepare("
        UPDATE enrollments
        SET is_dropped = ?, dropped_at = IF(? = 1, NOW(), NULL)
        WHERE class_id = ? AND student_id = ? AND status = 'active'
    ");
    $stmt->execute([$isDropped, $isDropped, $classId, $studentId]);

    echo json_encode([
        'success' => true,
        'message' => $action === 'drop' ? 'Student dropped' : 'Student restored',
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>