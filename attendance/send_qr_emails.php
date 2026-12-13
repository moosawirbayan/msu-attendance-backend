<?php
/**
 * Send QR Codes to All Enrolled Students' Emails
 * Endpoint: POST /attendance/send_qr_emails.php
 * Body: { "class_id": 123 }
 */

// ✅ FIX 1: Bigyan ng mahabang oras ang script (maraming email = matagal)
set_time_limit(300);
// ✅ FIX 2: Tuloy ang pag-send kahit maputol ang connection ng app
ignore_user_abort(true);
// ✅ FIX 3: Huwag i-print ang warnings/notices — sinisira nito ang JSON response
ini_set('display_errors', 0);
error_reporting(E_ALL);

// ✅ FIX 4: I-buffer ang output para kung may nag-echo sa NotificationService, hindi masama sa JSON
ob_start();

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

// Helper: laging malinis na JSON ang ibabalik
function sendJson($payload, $code = 200) {
    if (ob_get_length() !== false) {
        ob_clean(); // itapon ang anumang stray output
    }
    http_response_code($code);
    echo json_encode($payload);
    exit();
}

require_once '../core/Database.php';
require_once '../core/NotificationService.php';

$database = new Database();
$db = $database->getConnection();

// ── Auth: same token pattern as get_students.php ──
$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
$token = str_replace('Bearer ', '', $authHeader);

if (empty($token)) {
    sendJson(['success' => false, 'message' => 'No token provided'], 401);
}

$decoded = explode(':', base64_decode($token));
$userId = $decoded[0] ?? null;

if (!$userId) {
    sendJson(['success' => false, 'message' => 'Invalid token'], 401);
}

// ── Get class_id from request body ──
$data = json_decode(file_get_contents('php://input'), true);
$classId = $data['class_id'] ?? null;

if (!$classId) {
    sendJson(['success' => false, 'message' => 'class_id is required'], 400);
}

try {
    // ── Verify the class belongs to the instructor (same as get_students.php) ──
    $verifyStmt = $db->prepare("SELECT id, class_name, class_code FROM classes WHERE id = ? AND instructor_id = ?");
    $verifyStmt->execute([$classId, $userId]);
    $classInfo = $verifyStmt->fetch(PDO::FETCH_ASSOC);

    if (!$classInfo) {
        sendJson(['success' => false, 'message' => 'You do not have access to this class'], 403);
    }

    // ── Get enrolled + active students ──
    $stmt = $db->prepare("
        SELECT s.id, s.student_id, s.first_name, s.middle_initial, s.last_name, s.email
        FROM students s
        INNER JOIN enrollments e ON s.id = e.student_id
        WHERE e.class_id = ? AND e.status = 'active'
        ORDER BY s.last_name, s.first_name
    ");
    $stmt->execute([$classId]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $notifier = new NotificationService();
    $sentCount = 0;
    $skipped = [];

    foreach ($students as $student) {
        $fullName = trim($student['first_name'] . ' ' .
            ($student['middle_initial'] ? $student['middle_initial'] . '. ' : '') .
            $student['last_name']);

        $email = trim($student['email'] ?? '');

        if (empty($email)) {
            $skipped[] = $fullName . ' (no email on file)';
            continue;
        }

        // ✅ FIX 5: i-validate ang email para hindi pumalya ang mailer sa maling format
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $skipped[] = $fullName . ' (invalid email)';
            continue;
        }

        // ── SAME QR format gaya ng app: id|student_id|fullName ──
        $qrValue = $student['id'] . '|' . $student['student_id'] . '|' . $fullName;

        // ✅ FIX 6: try/catch PER STUDENT — kapag may pumalya, tuloy pa rin ang iba
        try {
            $sent = $notifier->sendQrCodeEmail(
                $email,
                $fullName,
                $student['student_id'],
                $classInfo['class_name'],
                $qrValue
            );

            if ($sent) {
                $sentCount++;
            } else {
                $skipped[] = $fullName . ' (send failed)';
            }
        } catch (Throwable $e) {
            error_log('send_qr_emails error for ' . $email . ': ' . $e->getMessage());
            $skipped[] = $fullName . ' (error: ' . $e->getMessage() . ')';
        }
    }

    sendJson([
        'success'    => true,
        'sent_count' => $sentCount,
        'total'      => count($students),
        'skipped'    => $skipped,
    ]);

} catch (Throwable $e) {
    error_log('send_qr_emails fatal: ' . $e->getMessage());
    sendJson(['success' => false, 'message' => $e->getMessage()], 500);
}
?>