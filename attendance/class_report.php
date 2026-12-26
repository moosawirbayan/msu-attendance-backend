<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') { http_response_code(200); exit(); }

if (isset($_GET['debug'])) {
    echo json_encode(['debug' => 'OK', 'time' => date('Y-m-d H:i:s'), 'file' => __FILE__]);
    exit();
}

require_once '../core/Database.php';

$database = new Database();
$db = $database->getConnection();

$authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? '') : '');
$token = str_replace('Bearer ', '', $authHeader);
if (empty($token)) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'No token provided']); exit();
}
$decoded = explode(':', base64_decode($token));
$userId  = $decoded[0] ?? null;
if (!$userId) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Invalid token']); exit();
}

$classId = $_GET['class_id'] ?? null;
if (!$classId) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'class_id is required']); exit();
}

try {
    // Verify ownership
    $chk = $db->prepare("
        SELECT id, class_name, class_code, section
        FROM classes
        WHERE id = ? AND instructor_id = ?
    ");
    $chk->execute([$classId, $userId]);
    $class = $chk->fetch(PDO::FETCH_ASSOC);
    if (!$class) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Access denied']); exit();
    }

    // ── NEW: Get cancelled dates for this class ───────────────────────────────
    $db->exec("
        CREATE TABLE IF NOT EXISTS cancelled_classes (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            class_id   INT  NOT NULL,
            date       DATE NOT NULL,
            reason     VARCHAR(255) DEFAULT NULL,
            created_at DATETIME DEFAULT NOW(),
            UNIQUE KEY uq_class_date (class_id, date)
        )
    ");

    $cancelStmt = $db->prepare("
        SELECT date, reason FROM cancelled_classes
        WHERE class_id = ?
        ORDER BY date ASC
    ");
    $cancelStmt->execute([$classId]);
    $cancelledRows  = $cancelStmt->fetchAll(PDO::FETCH_ASSOC);
    $cancelledDates = array_column($cancelledRows, 'date'); // ['2026-06-01', ...]

    // Get all active enrolled students (kasama ang dropped — may marka sa report)
    // ✅ BAGONG DAGDAG: e.is_dropped at e.status AS enrollment_status
    $stmtStudents = $db->prepare("
        SELECT
            s.id,
            s.student_id,
            s.first_name,
            s.middle_initial,
            s.last_name,
            COALESCE(s.gender, '')       AS gender,
            COALESCE(s.email, '')        AS email,
            COALESCE(s.parent_email, '') AS parent_email,
            COALESCE(s.parent_name, '')  AS parent_name,
            COALESCE(s.phone, '')        AS phone,
            COALESCE(s.program, '')      AS program,
            COALESCE(s.year_level, '')   AS year_level,
            COALESCE(e.is_dropped, 0)    AS is_dropped,
            e.status                     AS enrollment_status
        FROM students s
        INNER JOIN enrollments e ON e.student_id = s.id
        WHERE e.class_id = ? AND e.status = 'active'
        ORDER BY s.last_name, s.first_name
    ");
    $stmtStudents->execute([$classId]);
    $students = $stmtStudents->fetchAll(PDO::FETCH_ASSOC);

    // Get attendance records — EXCLUDING cancelled dates
    if (!empty($cancelledDates)) {
        $cancelPlaceholders = implode(',', array_fill(0, count($cancelledDates), '?'));
        $stmtAtt = $db->prepare("
            SELECT
                a.student_id,
                DATE(a.check_in_time) AS date,
                a.status
            FROM attendance a
            WHERE a.class_id = ?
              AND DATE(a.check_in_time) NOT IN ($cancelPlaceholders)
            ORDER BY a.check_in_time ASC
        ");
        $stmtAtt->execute(array_merge([$classId], $cancelledDates));
    } else {
        $stmtAtt = $db->prepare("
            SELECT
                a.student_id,
                DATE(a.check_in_time) AS date,
                a.status
            FROM attendance a
            WHERE a.class_id = ?
            ORDER BY a.check_in_time ASC
        ");
        $stmtAtt->execute([$classId]);
    }
    $allAttendance = $stmtAtt->fetchAll(PDO::FETCH_ASSOC);

    // Get unique session dates — EXCLUDING cancelled dates
    if (!empty($cancelledDates)) {
        $cancelPlaceholders = implode(',', array_fill(0, count($cancelledDates), '?'));
        $stmtDates = $db->prepare("
            SELECT DISTINCT DATE(check_in_time) AS date
            FROM attendance
            WHERE class_id = ?
              AND DATE(check_in_time) NOT IN ($cancelPlaceholders)
            ORDER BY date ASC
        ");
        $stmtDates->execute(array_merge([$classId], $cancelledDates));
    } else {
        $stmtDates = $db->prepare("
            SELECT DISTINCT DATE(check_in_time) AS date
            FROM attendance
            WHERE class_id = ?
            ORDER BY date ASC
        ");
        $stmtDates->execute([$classId]);
    }
    $sessionDates = array_column($stmtDates->fetchAll(PDO::FETCH_ASSOC), 'date');

    // Group attendance by student id => date => status
    $attByStudent = [];
    foreach ($allAttendance as $rec) {
        $attByStudent[$rec['student_id']][$rec['date']] = $rec['status'];
    }

    // Build student records
    $result       = [];
    $droppedTotal = 0;
    foreach ($students as $student) {
        $dayRecords   = [];
        $presentCount = 0;
        $absentCount  = 0;
        $lateCount    = 0;

        foreach ($sessionDates as $date) {
            $status = $attByStudent[$student['id']][$date] ?? 'absent';
            $dayRecords[] = ['date' => $date, 'status' => $status];
            if ($status === 'present') {
                $presentCount++;
            } elseif ($status === 'late') {
                $presentCount++;
                $lateCount++;
            } else {
                $absentCount++;
            }
        }

        $totalSessions  = count($sessionDates);
        $attendanceRate = $totalSessions > 0
            ? round(($presentCount / $totalSessions) * 100, 1)
            : 0;

        $isDropped = (int)($student['is_dropped'] ?? 0) === 1 ? 1 : 0;
        if ($isDropped) $droppedTotal++;

        $result[] = [
            'id'                => $student['id'],
            'student_id'        => $student['student_id'],
            'first_name'        => $student['first_name'],
            'middle_initial'    => $student['middle_initial'],
            'last_name'         => $student['last_name'],
            'gender'            => $student['gender'],
            'email'             => $student['email'],
            'parent_email'      => $student['parent_email'],
            'parent_name'       => $student['parent_name'],
            'phone'             => $student['phone'],
            'program'           => $student['program'],
            'year_level'        => $student['year_level'],
            'is_dropped'        => $isDropped,                    // ✅ BAGONG DAGDAG
            'enrollment_status' => $student['enrollment_status'], // ✅ BAGONG DAGDAG
            'day_records'       => $dayRecords,
            'present_count'     => $presentCount,
            'absent_count'      => $absentCount,
            'late_count'        => $lateCount,
            'total_sessions'    => $totalSessions,
            'attendance_rate'   => $attendanceRate,
        ];
    }

    echo json_encode([
        'success'      => true,
        'generated_at' => date('Y-m-d H:i:s'),
        'summary'      => [
            'total_enrolled'  => count($students) - $droppedTotal, // ✅ hindi kasama ang dropped
            'total_dropped'   => $droppedTotal,                    // ✅ BAGONG DAGDAG
            'total_sessions'  => count($sessionDates),
            'session_dates'   => $sessionDates,
            'cancelled_dates' => $cancelledRows,  // included so frontend can show them
        ],
        'students' => $result,
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>