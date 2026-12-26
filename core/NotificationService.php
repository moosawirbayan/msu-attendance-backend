<?php

class NotificationService {
    private $apiKey;
    private $fromEmail;
    private $fromName;

    public function __construct() {
        $this->apiKey    = getenv('BREVO_API_KEY');
        $this->fromEmail = getenv('NOTIFY_FROM_EMAIL') ?: 'mosawirbayan47@gmail.com';
        $this->fromName  = getenv('NOTIFY_FROM_NAME')  ?: 'Automated Classroom Attendance';
    }

    private function sendEmail($toEmail, $toName, $subject, $htmlBody, $textBody) {
        $payload = json_encode([
            'sender'     => [
                'email' => $this->fromEmail,
                'name'  => $this->fromName,
            ],
            'to' => [
                [
                    'email' => $toEmail,
                    'name'  => $toName ?: 'Parent/Guardian',
                ]
            ],
            'subject'     => $subject,
            'htmlContent' => $htmlBody,
            'textContent' => $textBody,
        ]);

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'accept: application/json',
                'api-key: ' . $this->apiKey,
                'content-type: application/json',
            ],
        ]);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            error_log('[BREVO] cURL error: ' . $curlError);
            return false;
        }

        error_log('[BREVO] HTTP ' . $httpCode . ' — ' . $response);
        return $httpCode >= 200 && $httpCode < 300;
    }

    public function sendAttendanceEmail($toEmail, $parentName, $studentName, $className, $status, $checkInTime) {
        if (empty($toEmail)) return false;

        $safeParentName  = htmlspecialchars($parentName  ?: 'Parent/Guardian', ENT_QUOTES, 'UTF-8');
        $safeStudentName = htmlspecialchars($studentName,                       ENT_QUOTES, 'UTF-8');
        $safeClassName   = htmlspecialchars($className,                         ENT_QUOTES, 'UTF-8');
        $safeStatus      = htmlspecialchars(ucfirst($status),                   ENT_QUOTES, 'UTF-8');
        $safeTime        = htmlspecialchars($checkInTime,                       ENT_QUOTES, 'UTF-8');

        $subject  = 'Attendance Update: ' . $safeStudentName;
        $htmlBody = "
            <p>Dear {$safeParentName},</p>
            <p>This is to inform you that <strong>{$safeStudentName}</strong> has been marked <strong>{$safeStatus}</strong>.</p>
            <p>
                <strong>Class:</strong> {$safeClassName}<br>
                <strong>Time:</strong> {$safeTime}
            </p>
            <p>Thank you.</p>
            <p>Automated Classroom Attendance</p>
        ";
        $textBody = "Dear {$parentName}, {$studentName} has been marked {$status} in {$className} at {$checkInTime}.";

        return $this->sendEmail($toEmail, $parentName, $subject, $htmlBody, $textBody);
    }

    // ═══════════ BAGONG DAGDAG — Consecutive Absence Alert ═══════════
    /**
     * Ipinapadala kapag ang student ay absent ng sunod-sunod (default 3) na class sessions.
     * Tinatawag mula sa mark_auto_absent.php.
     */
    public function sendConsecutiveAbsenceEmail($toEmail, $parentName, $studentName, $className, $absentCount, $dateTime) {
        if (empty($toEmail)) return false;

        $count = (int)$absentCount;

        $safeParentName  = htmlspecialchars($parentName ?: 'Parent/Guardian', ENT_QUOTES, 'UTF-8');
        $safeStudentName = htmlspecialchars($studentName,                      ENT_QUOTES, 'UTF-8');
        $safeClassName   = htmlspecialchars($className,                        ENT_QUOTES, 'UTF-8');

        $ts = strtotime($dateTime);
        $displayDate = $ts ? date('F j, Y', $ts) : $dateTime;
        $safeDate = htmlspecialchars($displayDate, ENT_QUOTES, 'UTF-8');

        // Plain subject (walang htmlspecialchars para hindi lumabas ang &amp; sa subject line)
        $subject  = "Attendance Alert: {$studentName} has been absent {$count} times in a row";
        $htmlBody = "
            <p>Dear {$safeParentName},</p>
            <p>We would like to bring to your attention that <strong>{$safeStudentName}</strong>
            has been marked <strong>absent for {$count} consecutive class sessions</strong>
            in <strong>{$safeClassName}</strong>. The most recent absence was on {$safeDate}.</p>
            <p>Regular attendance is important for your child's progress. If there is a concern
            or a valid reason for the absences, please get in touch with the instructor so
            we can help.</p>
            <p>Thank you.</p>
            <p>Automated Classroom Attendance</p>
        ";
        $textBody = "Dear {$parentName}, {$studentName} has been absent for {$count} consecutive class sessions in {$className}. "
                  . "The most recent absence was on {$displayDate}. If there is a concern or a valid reason, please contact the instructor. Thank you.";

        return $this->sendEmail($toEmail, $parentName, $subject, $htmlBody, $textBody);
    }
    // ═══════════ END BAGONG DAGDAG ═══════════

    public function sendPasswordResetEmail($toEmail, $name, $temporaryPassword) {
        if (empty($toEmail)) return false;

        $safeName     = htmlspecialchars($name             ?: 'User', ENT_QUOTES, 'UTF-8');
        $safePassword = htmlspecialchars($temporaryPassword,           ENT_QUOTES, 'UTF-8');

        $subject  = 'Automated Classroom Attendance - Temporary Password';
        $htmlBody = "
            <p>Hello {$safeName},</p>
            <p>Your temporary password is:</p>
            <p><strong>{$safePassword}</strong></p>
            <p>Please log in and change your password immediately.</p>
            <p>Automated Classroom Attendance</p>
        ";
        $textBody = "Hello {$name}, your temporary password is {$temporaryPassword}. Please log in and change your password immediately.";

        return $this->sendEmail($toEmail, $name, $subject, $htmlBody, $textBody);
    }

    // ═══════════ BAGONG DAGDAG — QR Email Feature ═══════════
    public function sendQrCodeEmail($toEmail, $studentName, $studentIdNumber, $className, $qrValue) {
        if (empty($toEmail)) return false;

        $qrApiUrl = 'https://api.qrserver.com/v1/create-qr-code/?size=300x300&data=' . urlencode($qrValue);
        $ch = curl_init($qrApiUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
        ]);
        $qrImageData = curl_exec($ch);
        $qrError = curl_error($ch);
        curl_close($ch);

        if ($qrError || !$qrImageData) {
            error_log('[QR API] Failed to generate QR: ' . $qrError);
            return false;
        }

        $qrBase64 = base64_encode($qrImageData);

        $safeName      = htmlspecialchars($studentName,     ENT_QUOTES, 'UTF-8');
        $safeClassName = htmlspecialchars($className,       ENT_QUOTES, 'UTF-8');
        $safeStudentId = htmlspecialchars($studentIdNumber,  ENT_QUOTES, 'UTF-8');

        $subject  = "Your Attendance QR Code – {$safeClassName}";
        $htmlBody = "
            <p>Hi {$safeName},</p>
            <p>Attached is your QR code for <strong>{$safeClassName}</strong>. 
            Show this to your instructor to mark your attendance.</p>
            <p><strong>Student ID:</strong> {$safeStudentId}</p>
            <p>Automated Classroom Attendance</p>
        ";
        $textBody = "Hi {$studentName}, attached is your QR code for {$className}. Student ID: {$studentIdNumber}.";

        return $this->sendEmailWithAttachment($toEmail, $studentName, $subject, $htmlBody, $textBody, $qrBase64, 'qrcode.png');
    }

    private function sendEmailWithAttachment($toEmail, $toName, $subject, $htmlBody, $textBody, $attachmentBase64, $attachmentName) {
        $payload = json_encode([
            'sender' => [
                'email' => $this->fromEmail,
                'name'  => $this->fromName,
            ],
            'to' => [
                [
                    'email' => $toEmail,
                    'name'  => $toName ?: 'Student',
                ]
            ],
            'subject'     => $subject,
            'htmlContent' => $htmlBody,
            'textContent' => $textBody,
            'attachment'  => [
                [
                    'content' => $attachmentBase64,
                    'name'    => $attachmentName,
                ]
            ],
        ]);

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_HTTPHEADER     => [
                'accept: application/json',
                'api-key: ' . $this->apiKey,
                'content-type: application/json',
            ],
        ]);

        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            error_log('[BREVO] cURL error: ' . $curlError);
            return false;
        }

        error_log('[BREVO] HTTP ' . $httpCode . ' — ' . $response);
        return $httpCode >= 200 && $httpCode < 300;
    }
    // ═══════════ END BAGONG DAGDAG ═══════════
}
?>