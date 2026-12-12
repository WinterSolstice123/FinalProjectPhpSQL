<?php
session_start();
require 'db.php';

function redirectHomeWithMsg(string $type, string $message, string $tab = 'classes', string $returnView = 'manage'): void {
    $_SESSION['crud_notice'] = ['type' => $type, 'text' => $message];
    $allowedTabs = ['classes', 'students', 'attendance'];
    $safeTab = in_array($tab, $allowedTabs, true) ? $tab : 'classes';
    $safeView = in_array($returnView, ['home', 'manage'], true) ? $returnView : 'manage';
    header('Location: index.php?view=' . $safeView . '&manage_tab=' . $safeTab . '#manage-data-card');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php?view=home');
    exit;
}

$entity = $_POST['entity'] ?? '';
$action = $_POST['action'] ?? '';

try {
    // ===========================
    // 1. CLASSES CRUD
    // ===========================
    if ($entity === 'classes') {
        if ($action === 'create') {
            $className = trim((string) ($_POST['class_name'] ?? ''));
            if ($className === '') {
                redirectHomeWithMsg('error', 'Class name is required.', 'classes');
            }
            $stmt = $pdo->prepare("INSERT INTO classes (class_name) VALUES (:class_name)");
            $stmt->execute([':class_name' => $className]);
            redirectHomeWithMsg('success', 'Class "' . $className . '" created.', 'classes');
        }

        if ($action === 'update') {
            $id = (int) ($_POST['id'] ?? 0);
            $className = trim((string) ($_POST['class_name'] ?? ''));
            if ($id <= 0 || $className === '') {
                redirectHomeWithMsg('error', 'Valid class ID and class name are required.', 'classes');
            }
            $stmt = $pdo->prepare("UPDATE classes SET class_name = :class_name WHERE id = :id");
            $stmt->execute([':class_name' => $className, ':id' => $id]);
            redirectHomeWithMsg('success', 'Class updated to "' . $className . '".', 'classes');
        }

        if ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                redirectHomeWithMsg('error', 'Invalid class ID.', 'classes');
            }
            $stmt = $pdo->prepare("DELETE FROM classes WHERE id = :id");
            $stmt->execute([':id' => $id]);
            redirectHomeWithMsg('success', 'Class deleted.', 'classes');
        }
    }

    // ===========================
    // 2. STUDENTS CRUD
    // ===========================
    if ($entity === 'students') {
        if ($action === 'create') {
            $classId = (int) ($_POST['class_id'] ?? 0);
            $studentCode = trim((string) ($_POST['student_code'] ?? ''));
            $fullName = trim((string) ($_POST['full_name'] ?? ''));

            if ($classId <= 0 || $studentCode === '' || $fullName === '') {
                redirectHomeWithMsg('error', 'Class, Student ID, and Full Name are required.', 'students');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO students (class_id, student_code, full_name)
                 VALUES (:class_id, :student_code, :full_name)"
            );
            $stmt->execute([
                ':class_id'     => $classId,
                ':student_code' => $studentCode,
                ':full_name'    => $fullName,
            ]);
            redirectHomeWithMsg('success', 'Student "' . $fullName . '" added.', 'students');
        }

        if ($action === 'update') {
            $id = (int) ($_POST['id'] ?? 0);
            $classId = (int) ($_POST['class_id'] ?? 0);
            $studentCode = trim((string) ($_POST['student_code'] ?? ''));
            $fullName = trim((string) ($_POST['full_name'] ?? ''));

            if ($id <= 0 || $classId <= 0 || $studentCode === '' || $fullName === '') {
                redirectHomeWithMsg('error', 'All student fields are required for update.', 'students');
            }

            $stmt = $pdo->prepare(
                "UPDATE students
                 SET class_id = :class_id, student_code = :student_code, full_name = :full_name
                 WHERE id = :id"
            );
            $stmt->execute([
                ':class_id'     => $classId,
                ':student_code' => $studentCode,
                ':full_name'    => $fullName,
                ':id'           => $id,
            ]);
            redirectHomeWithMsg('success', 'Student "' . $fullName . '" updated.', 'students');
        }

        if ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                redirectHomeWithMsg('error', 'Invalid student ID.', 'students');
            }
            $stmt = $pdo->prepare("DELETE FROM students WHERE id = :id");
            $stmt->execute([':id' => $id]);
            redirectHomeWithMsg('success', 'Student deleted.', 'students');
        }
    }

    // ===========================
    // 3. ATTENDANCE CRUD
    // ===========================
    if ($entity === 'attendance') {
        $allowedStatuses = ['Present', 'Absent', 'Late', 'Excused'];

        if ($action === 'create') {
            $studentId = (int) ($_POST['student_id'] ?? 0);
            $attendanceDate = trim((string) ($_POST['attendance_date'] ?? ''));
            $status = (string) ($_POST['status'] ?? '');
            $remarks = trim((string) ($_POST['remarks'] ?? ''));

            if ($studentId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate) || !in_array($status, $allowedStatuses, true)) {
                redirectHomeWithMsg('error', 'Select a valid student, date, and status.', 'attendance');
            }

            $dayOfWeek = (int) date('N', strtotime($attendanceDate));
            if ($dayOfWeek > 5) {
                redirectHomeWithMsg('error', 'Attendance date must be a weekday (Monday–Friday).', 'attendance');
            }

            // Look up the student's class_id automatically
            $stuStmt = $pdo->prepare("SELECT class_id FROM students WHERE id = :id");
            $stuStmt->execute([':id' => $studentId]);
            $stuRow = $stuStmt->fetch();
            if (!$stuRow) {
                redirectHomeWithMsg('error', 'Selected student does not exist.', 'attendance');
            }

            $stmt = $pdo->prepare(
                "INSERT INTO attendance (student_id, class_id, attendance_date, status, remarks)
                 VALUES (:student_id, :class_id, :attendance_date, :status, :remarks)
                 ON DUPLICATE KEY UPDATE
                   class_id = VALUES(class_id),
                   status = VALUES(status),
                   remarks = VALUES(remarks)"
            );
            $stmt->execute([
                ':student_id'      => $studentId,
                ':class_id'        => (int) $stuRow['class_id'],
                ':attendance_date' => $attendanceDate,
                ':status'          => $status,
                ':remarks'         => $remarks !== '' ? $remarks : null,
            ]);
            redirectHomeWithMsg('success', 'Attendance log saved.', 'attendance');
        }

        if ($action === 'update') {
            $id = (int) ($_POST['id'] ?? 0);
            $attendanceDate = trim((string) ($_POST['attendance_date'] ?? ''));
            $status = (string) ($_POST['status'] ?? '');
            $remarks = trim((string) ($_POST['remarks'] ?? ''));

            if ($id <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $attendanceDate) || !in_array($status, $allowedStatuses, true)) {
                redirectHomeWithMsg('error', 'Invalid attendance record update values.', 'attendance');
            }

            $dayOfWeek = (int) date('N', strtotime($attendanceDate));
            if ($dayOfWeek > 5) {
                redirectHomeWithMsg('error', 'Attendance date must be a weekday (Monday–Friday).', 'attendance');
            }

            $stmt = $pdo->prepare(
                "UPDATE attendance
                 SET attendance_date = :attendance_date, status = :status, remarks = :remarks
                 WHERE id = :id"
            );
            $stmt->execute([
                ':attendance_date' => $attendanceDate,
                ':status'          => $status,
                ':remarks'         => $remarks !== '' ? $remarks : null,
                ':id'              => $id,
            ]);
            redirectHomeWithMsg('success', 'Attendance record updated.', 'attendance');
        }

        if ($action === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            if ($id <= 0) {
                redirectHomeWithMsg('error', 'Invalid attendance ID.', 'attendance');
            }
            $stmt = $pdo->prepare("DELETE FROM attendance WHERE id = :id");
            $stmt->execute([':id' => $id]);
            redirectHomeWithMsg('success', 'Attendance record deleted.', 'attendance');
        }
    }

    redirectHomeWithMsg('error', 'Unsupported CRUD request.', 'classes');
} catch (Throwable $e) {
    redirectHomeWithMsg('error', 'Database error: ' . $e->getMessage(), $entity ?: 'classes');
}