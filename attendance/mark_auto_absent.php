<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Content-Type: application/json");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

require_once '../core/Database.php';

$notificationServiceAvailable =
    file_exists(__DIR__ . '/../core/NotificationService.php') &&
    file_exists(__DIR__ . '/../vendor/autoload.php');
if ($notificationServiceAvailable) {
    require_once '../core/NotificationService.php';
}

// Ilan na sunod-sunod na absent bago mag-alert sa parent
const CONSECUTIVE_ABSENT_THRESHOLD = 3;

$database = new Database();
$db       = $database->getConnection();

// ✅ PH time — UTC + 8 hours (Render server is UTC)
$phNow   = new DateTime('now', new DateTimeZone('UTC'));
$phNow->modify('+8 hours');
$phTime  = $phNow->format('Y-m-d H:i:s');
$today   = $phNow->format('Y-m-d');
$nowTime = $phNow->format('H:i:s');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit();
}

$data     = json_decode(file_get_contents("php://input"));
$class_id = isset($data->class_id) ? intval($data->class_id) : 0;

if (!$class_id) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'class_id is required']);
    exit();
}

/**
 * Hanapin kung sinong students ang may 3 sunod na absent (kasama ang ngayon).
 *
 * - "Session" = petsa na may attendance record ang class (hindi kasama ang cancelled days).
 * - Kailangang absent ang student sa huling (THRESHOLD - 1) na session bago ngayon.
 * - Kung absent din siya sa session bago pa ang mga iyon, ibig sabihin na-alert na siya
 *   dati (streak > 3), kaya hindi na uulitin ang email.
 *
 * @return array [student_id => streak_count]
 */
function findConsecutiveAbsentStudents(PDO $db, int $classId, string $today, array $candidateIds): array
{
    $priorNeeded = CONSECUTIVE_ABSENT_THRESHOLD - 1;   // 2
    if (empty($candidateIds)) return [];

    // Huling (priorNeeded + 1) na session dates bago ngayon; ang sobra ay panlinaw kung streak > 3
    $limit = $priorNeeded + 1;
    $datesStmt = $db->prepare(
        "SELECT DISTINCT DATE(check_in_time) AS d
         FROM attendance
         WHERE class_id = ?
           AND DATE(check_in_time) < ?
           AND DATE(check_in_time) NOT IN (
               SELECT date FROM cancelled_classes WHERE class_id = ?
           )
         ORDER BY d DESC
         LIMIT $limit"
    );
    $datesStmt->execute([$classId, $today, $classId]);
    $dates = $datesStmt->fetchAll(PDO::FETCH_COLUMN);

    // Kulang pa ang mga session para magkaroon ng 3 sunod
    if (count($dates) < $priorNeeded) return [];

    $datePh = implode(',', array_fill(0, count($dates), '?'));
    $idPh   = implode(',', array_fill(0, count($candidateIds), '?'));

    $recStmt = $db->prepare(
        "SELECT student_id, DATE(check_in_time) AS d, status
         FROM attendance
         WHERE class_id = ?
           AND DATE(check_in_time) IN ($datePh)
           AND student_id IN ($idPh)"
    );
    $recStmt->execute(array_merge([$classId], $dates, $candidateIds));

    // map[student][date] = [statuses...]
    $map = [];
    foreach ($recStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $map[$r['student_id']][$r['d']][] = strtolower($r['status']);
    }

    // Absent ang araw kung may record at LAHAT ng record ay 'absent'
    $isAbsent = function ($sid, $date) use ($map) {
        $list = $map[$sid][$date] ?? [];
        return !empty($list) && count(array_unique($list)) === 1 && $list[0] === 'absent';
    };

    $result = [];
    foreach ($candidateIds as $sid) {
        $streakOk = true;
        for ($i = 0; $i < $priorNeeded; $i++) {
            if (!$isAbsent($sid, $dates[$i])) { $streakOk = false; break; }
        }
        if (!$streakOk) continue;

        // Absent din sa session bago ang mga iyon? Na-alert na dati, huwag ulitin.
        if (isset($dates[$priorNeeded]) && $isAbsent($sid, $dates[$priorNeeded])) continue;

        $result[$sid] = CONSECUTIVE_ABSENT_THRESHOLD;
    }
    return $result;
}

try {
    // ── Check if today is cancelled for this class ────────────────────────────
    $cancelCheck = $db->prepare("
        SELECT id FROM cancelled_classes
        WHERE class_id = ? AND date = ?
        LIMIT 1
    ");
    $cancelCheck->execute([$class_id, $today]);
    if ($cancelCheck->fetch()) {
        echo json_encode([
            'success' => true,
            'marked'  => 0,
            'message' => 'Class session is cancelled for today. No absences marked.',
        ]);
        exit();
    }

    // Get class info
    $classStmt = $db->prepare("SELECT id, class_name, end_time, notify_parents FROM classes WHERE id = ? LIMIT 1");
    $classStmt->execute([$class_id]);
    $class = $classStmt->fetch(PDO::FETCH_ASSOC);

    if (!$class) {
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Class not found']);
        exit();
    }

    $end_time = $class['end_time'];

    if ($nowTime < $end_time) {
        echo json_encode([
            'success' => false,
            'marked'  => 0,
            'message' => 'Class has not ended yet.',
        ]);
        exit();
    }

    // Get all active enrolled students
    $enrolledStmt = $db->prepare(
        "SELECT e.student_id, s.first_name, s.middle_initial, s.last_name,
                s.parent_email, s.parent_name
         FROM enrollments e
         JOIN students s ON s.id = e.student_id
         WHERE e.class_id = ? AND e.status = 'active'
           AND (e.is_dropped = 0 OR e.is_dropped IS NULL)"
    );
    $enrolledStmt->execute([$class_id]);
    $enrolled = $enrolledStmt->fetchAll(PDO::FETCH_ASSOC);

    if (empty($enrolled)) {
        echo json_encode(['success' => true, 'marked' => 0, 'message' => 'No enrolled students']);
        exit();
    }

    // Find students who already have a record today
    $studentIds   = array_column($enrolled, 'student_id');
    $placeholders = implode(',', array_fill(0, count($studentIds), '?'));

    $existingStmt = $db->prepare(
        "SELECT DISTINCT student_id FROM attendance
         WHERE class_id = ?
           AND DATE(check_in_time) = ?
           AND student_id IN ($placeholders)"
    );
    $existingStmt->execute(array_merge([$class_id, $today], $studentIds));
    $alreadyRecorded = $existingStmt->fetchAll(PDO::FETCH_COLUMN);

    // Students na ma-mamarkahang absent ngayon (wala pang record)
    $toMarkIds = array_values(array_diff($studentIds, $alreadyRecorded));

    // ✅ 3 consecutive absent check (kasama ang absent ngayon)
    $consecutive = findConsecutiveAbsentStudents($db, $class_id, $today, $toMarkIds);

    // Insert absent with PH time
    $insertStmt = $db->prepare(
        "INSERT INTO attendance (student_id, class_id, check_in_time, status)
         VALUES (?, ?, ?, 'absent')"
    );

    $notifier = null;
    if ($notificationServiceAvailable && class_exists('NotificationService') && (int)$class['notify_parents'] === 1) {
        $notifier = new NotificationService();
    }

    $markedCount      = 0;
    $consecutiveCount = 0;
    foreach ($enrolled as $row) {
        $sid = $row['student_id'];

        if (in_array($sid, $alreadyRecorded)) continue;

        $insertStmt->execute([$sid, $class_id, $phTime]);
        $markedCount++;

        if ($notifier && !empty($row['parent_email'])) {
            $nameParts = array_filter([
                $row['first_name'],
                $row['middle_initial'] ? $row['middle_initial'] . '.' : null,
                $row['last_name'],
            ]);
            $fullName = implode(' ', $nameParts);

            try {
                if (isset($consecutive[$sid]) && method_exists($notifier, 'sendConsecutiveAbsenceEmail')) {
                    // 3 sunod na absent: ito ang ipapadala IMBES na regular na absent email
                    $notifier->sendConsecutiveAbsenceEmail(
                        $row['parent_email'],
                        $row['parent_name'] ?? '',
                        $fullName,
                        $class['class_name'] ?? 'Class',
                        $consecutive[$sid],
                        $phTime
                    );
                    $consecutiveCount++;
                } else {
                    $notifier->sendAttendanceEmail(
                        $row['parent_email'],
                        $row['parent_name'] ?? '',
                        $fullName,
                        $class['class_name'] ?? 'Class',
                        'absent',
                        $phTime
                    );
                }
            } catch (Exception $notifErr) {
                error_log("Auto-absent email error for student $sid: " . $notifErr->getMessage());
            }
        }
    }

    echo json_encode([
        'success'           => true,
        'marked'            => $markedCount,
        'consecutive_alerts'=> $consecutiveCount,
        'message' => $markedCount > 0
            ? "{$markedCount} student(s) automatically marked absent"
            : 'All students already have attendance records for today',
    ]);

} catch (Exception $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => $e->getMessage()]);
}
?>
