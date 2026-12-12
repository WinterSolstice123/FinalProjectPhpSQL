<?php
/* ==========================================================================
   1. SESSION, DATABASE CONNECTION & REDIRECT HELPER
   ========================================================================== */
session_start();
require __DIR__ . '/../db.php';

/**
 * Stores an error message in session and redirects back to the Mark Attendance view.
 */
function redirectWithError(string $message, int $classId = 0): never {
    $_SESSION['attendance_error'] = $message;
    $query = 'view=mark' . ($classId > 0 ? '&form_class_id=' . $classId : '');
    header('Location: index.php?' . $query);
    exit;
}

/* ==========================================================================
   2. REQUEST METHOD & INPUT PARSING
   ========================================================================== */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php?view=mark');
    exit;
}

$rawDate  = trim((string) ($_POST['attendance_date'] ?? ''));
$classId  = isset($_POST['class_id']) ? (int) $_POST['class_id'] : 0;
$statuses = $_POST['status'] ?? [];
$remarks  = $_POST['remarks'] ?? [];

/* ==========================================================================
   3. INPUT VALIDATION (DATE, WEEKDAY, CLASS & STATUSES)
   ========================================================================== */
$errors = [];

if ($rawDate === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate)) {
    $errors[] = 'Please select a valid attendance date (YYYY-MM-DD).';
} else {
    $parts = explode('-', $rawDate);
    if (!checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0])) {
        $errors[] = 'The selected attendance date is not a valid calendar date.';
    } else {
        $ts = strtotime($rawDate);
        $dayOfWeek = (int) date('N', $ts); // 1 = Mon ... 5 = Fri, 6 = Sat, 7 = Sun
        if ($dayOfWeek > 5) {
            $errors[] = 'Attendance can only be recorded on weekdays (Monday–Friday).';
        }
    }
}

if ($classId <= 0) {
    $errors[] = 'Missing or invalid class selection (class_id must be greater than 0).';
}

if (!is_array($statuses) || empty($statuses)) {
    $errors[] = 'No student attendance statuses were submitted.';
}

if (!empty($errors)) {
    redirectWithError(implode(' ', $errors), $classId);
}

/* ==========================================================================
   4. DATABASE & SCHEMA VERIFICATION
   ========================================================================== */

// Verify class exists before inserting
$classCheck = $pdo->prepare("SELECT id FROM classes WHERE id = :id");
$classCheck->execute([':id' => $classId]);
if (!$classCheck->fetch()) {
    redirectWithError("Selected class ID ({$classId}) does not exist in the classes table.", $classId);
}

// Check current attendance columns so 'Excused' or missing column mismatches are caught clearly
$requiredColumns = ['student_id', 'class_id', 'attendance_date', 'status', 'remarks'];
$columnsStmt = $pdo->query("SHOW COLUMNS FROM attendance");
$existingColumns = [];
$statusColumnType = '';

foreach ($columnsStmt->fetchAll() as $col) {
    $field = (string) ($col['Field'] ?? '');
    if ($field !== '') {
        $existingColumns[] = $field;
        if ($field === 'status') {
            $statusColumnType = (string) ($col['Type'] ?? '');
        }
    }
}

$missingColumns = array_diff($requiredColumns, $existingColumns);
if (!empty($missingColumns)) {
    redirectWithError(
        'Attendance table is missing required column(s): ' . implode(', ', $missingColumns) . '.',
        $classId
    );
}

$allowedStatuses = ['Present', 'Absent', 'Late', 'Excused'];
$hasExcusedInSubmitted = in_array('Excused', $statuses, true);
if ($hasExcusedInSubmitted && stripos($statusColumnType, 'enum(') === 0 && stripos($statusColumnType, "'Excused'") === false) {
    redirectWithError(
        "Your attendance.status column ({$statusColumnType}) does not allow 'Excused' yet. Run ALTER TABLE attendance MODIFY COLUMN status ENUM('Present','Absent','Late','Excused') NOT NULL DEFAULT 'Present';",
        $classId
    );
}

/* ==========================================================================
   5. STUDENT OWNERSHIP CHECK
   ========================================================================== */
$submittedStudentIds = [];
foreach (array_keys($statuses) as $sidKey) {
    $sid = (int) $sidKey;
    if ($sid > 0) {
        $submittedStudentIds[] = $sid;
    }
}
$submittedStudentIds = array_values(array_unique($submittedStudentIds));

if (empty($submittedStudentIds)) {
    redirectWithError('Submitted student IDs were invalid.', $classId);
}

$placeholders = implode(',', array_fill(0, count($submittedStudentIds), '?'));
$validStudentsStmt = $pdo->prepare(
    "SELECT id FROM students WHERE class_id = ? AND id IN ($placeholders)"
);
$validStudentsStmt->execute(array_merge([$classId], $submittedStudentIds));
$validStudentIds = array_map('intval', $validStudentsStmt->fetchAll(PDO::FETCH_COLUMN));

$invalidStudents = array_diff($submittedStudentIds, $validStudentIds);
if (!empty($invalidStudents)) {
    redirectWithError(
        'Some submitted student IDs do not belong to class ' . $classId . ': ' . implode(', ', $invalidStudents) . '.',
        $classId
    );
}

/* ==========================================================================
   6. TRANSACTIONAL BATCH SAVE (INSERT / UPDATE)
   ========================================================================== */
$sql = "INSERT INTO attendance (student_id, class_id, attendance_date, status, remarks)
        VALUES (:student_id, :class_id, :attendance_date, :status, :remarks)
        ON DUPLICATE KEY UPDATE
          class_id = VALUES(class_id),
          status = VALUES(status),
          remarks = VALUES(remarks)";

$stmt = $pdo->prepare($sql);

$pdo->beginTransaction();
try {
    $savedCount = 0;

    foreach ($statuses as $studentIdRaw => $status) {
        $studentId = (int) $studentIdRaw;
        if ($studentId <= 0 || !in_array($status, $allowedStatuses, true)) {
            throw new InvalidArgumentException(
                "Invalid status value '" . (string) $status . "' for student ID {$studentId}."
            );
        }

        $note = trim((string) ($remarks[$studentIdRaw] ?? $remarks[$studentId] ?? ''));
        $note = $note !== '' ? $note : null;

        $stmt->execute([
            ':student_id'      => $studentId,
            ':class_id'        => $classId,
            ':attendance_date' => $rawDate,
            ':status'          => $status,
            ':remarks'         => $note,
        ]);
        $savedCount++;
    }

    if ($savedCount === 0) {
        throw new RuntimeException('No valid student rows were processed.');
    }

    $pdo->commit();
    $_SESSION['attendance_saved_count'] = $savedCount;
    header('Location: index.php?view=mark&form_class_id=' . $classId . '&saved=1');
    exit;
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $sqlState = $e instanceof PDOException ? ' [SQLSTATE ' . $e->getCode() . ']' : '';
    redirectWithError('Database save failed' . $sqlState . ': ' . $e->getMessage(), $classId);
}