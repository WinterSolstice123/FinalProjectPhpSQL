<?php
require 'db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php');
    exit;
}

$attendanceDate = $_POST['attendance_date'] ?? '';
$classId = (int) ($_POST['class_id'] ?? 0);
$statuses = $_POST['status'] ?? [];
$remarks = $_POST['remarks'] ?? [];

if (!$attendanceDate || $classId <= 0 || empty($statuses)) {
    exit('Missing required attendance fields.');
}

$allowedStatuses = ['Present', 'Absent', 'Late'];

$sql = "INSERT INTO attendance (student_id, class_id, attendance_date, status, remarks)
        VALUES (:student_id, :class_id, :attendance_date, :status, :remarks)
        ON DUPLICATE KEY UPDATE
          status = VALUES(status),
          remarks = VALUES(remarks)";

$stmt = $pdo->prepare($sql);

$pdo->beginTransaction();
try {
    foreach ($statuses as $studentId => $status) {
        $studentId = (int) $studentId;
        if ($studentId <= 0 || !in_array($status, $allowedStatuses, true)) {
            continue;
        }
        $note = trim($remarks[$studentId] ?? '');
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
    header('Location: index.php?view=mark&form_class_id=' . $classId . '&saved=1');
    ;
} catch (Throwable $e) {
    $pdo->rollBack();
    exit('Failed to save attendance: ' . htmlspecialchars($e->getMessage()));
}
