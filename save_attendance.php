<?php
/**
 * save_attendance.php
 * Validates submitted attendance payloads and upserts student attendance rows
 */
require 'db.php';

// Only allow POST requests from the attendance form
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

// Read and normalize incoming form inputs
$attendanceDate = trim($_POST['attendance_date'] ?? '');
$classId        = (int) ($_POST['class_id'] ?? 0);
$statuses       = $_POST['status'] ?? [];
$remarks        = $_POST['remarks'] ?? [];

// Server-side validation of required fields and date format
if (
    $attendanceDate === '' ||
    !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate) ||
    $classId <= 0 ||
    !is_array($statuses) ||
    empty($statuses)
) {
    exit('Missing or invalid attendance fields.');
}

$allowedStatuses = ['Present', 'Absent', 'Late'];

// Prepared upsert statement relies on UNIQUE(student_id, attendance_date)
$upsertSql = "INSERT INTO attendance (student_id, class_id, attendance_date, status, remarks)
              VALUES (:student_id, :class_id, :attendance_date, :status, :remarks)
              ON DUPLICATE KEY UPDATE
                class_id = VALUES(class_id),
                status   = VALUES(status),
                remarks  = VALUES(remarks)";

$stmt = $pdo->prepare($upsertSql);

$pdo->beginTransaction();
try {
    foreach ($statuses as $rawStudentId => $status) {
        $studentId = (int) $rawStudentId;

        // Skip invalid student IDs or unexpected status values
        if ($studentId <= 0 || !is_string($status) || !in_array($status, $allowedStatuses, true)) {
            continue;
        }

        $note = trim((string) ($remarks[$rawStudentId] ?? ''));
        $note = $note !== '' ? $note : null;

        $stmt->execute([
            ':student_id'      => $studentId,
            ':class_id'        => $classId,
            ':attendance_date' => $attendanceDate,
            ':status'          => $status,
            ':remarks'         => $note,
        ]);
    }

    $pdo->commit();
    header('Location: index.php?saved=1');
    exit;
} catch (Throwable $e) {
    $pdo->rollBack();
    exit('Failed to save attendance: ' . htmlspecialchars($e->getMessage()));
}