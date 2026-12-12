<?php
session_start();
require 'db.php';

/**
 * Verifies key columns, status enum options, and unique index on `attendance`.
 * Returns ['ok' => bool, 'issues' => string[], 'warnings' => string[]]
 */
function verifyAttendanceSchema(PDO $pdo): array {
    $issues = [];
    $warnings = [];

    try {
        $columns = $pdo->query("SHOW COLUMNS FROM attendance")->fetchAll();
    } catch (Throwable $e) {
        return [
            'ok'       => false,
            'issues'   => ["Could not read `attendance` table: " . $e->getMessage()],
            'warnings' => [],
        ];
    }

    if (empty($columns)) {
        return [
            'ok'       => false,
            'issues'   => ["`attendance` table has no columns."],
            'warnings' => [],
        ];
    }

    $byField = [];
    foreach ($columns as $col) {
        $byField[$col['Field']] = $col;
    }

    $required = ['id', 'student_id', 'class_id', 'attendance_date', 'status', 'remarks'];
    foreach ($required as $reqCol) {
        if (!isset($byField[$reqCol])) {
            $issues[] = "Missing required column `attendance.{$reqCol}`.";
        }
    }

    if (!isset($byField['proof_file'])) {
        $warnings[] = "Optional column `attendance.proof_file` is not added yet (needed for uploading excuse proof files).";
    }

    if (isset($byField['status'])) {
        $statusType = (string) $byField['status']['Type'];
        if (stripos($statusType, 'enum(') === 0 && stripos($statusType, "'Excused'") === false) {
            $warnings[] = "`attendance.status` is `{$statusType}` and does not yet include `'Excused'`.";
        }
    }

    try {
        $indexes = $pdo->query("SHOW INDEX FROM attendance")->fetchAll();
        $uniqueSets = [];
        foreach ($indexes as $idx) {
            if ((int) ($idx['Non_unique'] ?? 1) === 0) {
                $keyName = $idx['Key_name'];
                $uniqueSets[$keyName][(int) $idx['Seq_in_index']] = $idx['Column_name'];
            }
        }

        $hasAttendanceUnique = false;
        foreach ($uniqueSets as $cols) {
            ksort($cols);
            $colList = array_values($cols);
            if (
                $colList === ['student_id', 'attendance_date'] ||
                $colList === ['student_id', 'class_id', 'attendance_date']
            ) {
                $hasAttendanceUnique = true;
                break;
            }
        }

        if (!$hasAttendanceUnique) {
            $warnings[] = "No unique key found on `(student_id, attendance_date)` — `ON DUPLICATE KEY UPDATE` may insert duplicates instead of updating.";
        }
    } catch (Throwable $e) {
        $warnings[] = "Could not inspect indexes on `attendance`: " . $e->getMessage();
    }

    return [
        'ok'       => empty($issues),
        'issues'   => $issues,
        'warnings' => $warnings,
    ];
}
function findThreeWeekAbsenceWarnings(PDO $pdo, string $filterDate = '', int $filterClassId = 0): array {
    $sql = "SELECT
              a.id,
              a.student_id,
              a.class_id,
              a.attendance_date,
              a.status,
              s.student_code,
              s.full_name,
              c.class_name
            FROM attendance a
            INNER JOIN students s ON a.student_id = s.id
            INNER JOIN classes c ON a.class_id = c.id
            WHERE 1=1";
    $params = [];

    if ($filterClassId > 0) {
        $sql .= " AND a.class_id = :class_id";
        $params[':class_id'] = $filterClassId;
    }

    if ($filterDate !== '') {
        $sql .= " AND a.attendance_date BETWEEN DATE_SUB(:ref_date_start, INTERVAL 21 DAY) AND :ref_date_end";
        $params[':ref_date_start'] = $filterDate;
        $params[':ref_date_end']   = $filterDate;
    } else {
        // Last 21 days up to the latest recorded date (or today, whichever is later)
        $sql .= " AND a.attendance_date >= DATE_SUB(GREATEST(CURDATE(), COALESCE((SELECT MAX(attendance_date) FROM attendance), CURDATE())), INTERVAL 21 DAY)";
    }

    $sql .= " ORDER BY a.student_id ASC, a.attendance_date ASC, a.id ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $byStudent = [];
    foreach ($rows as $row) {
        $sid = (int) $row['student_id'];
        $byStudent[$sid]['student_code'] = $row['student_code'];
        $byStudent[$sid]['full_name']    = $row['full_name'];
        $byStudent[$sid]['class_name']   = $row['class_name'];
        $byStudent[$sid]['logs'][]       = $row;
    }

    $warnings = [];

    foreach ($byStudent as $sid => $info) {
        $streakDates = [];
        $streakStartTs = null;

        foreach ($info['logs'] as $log) {
            $status = strtolower(trim((string) $log['status']));
            $logTs = strtotime($log['attendance_date']);

            if ($status === 'absent') {
                if (empty($streakDates)) {
                    $streakDates = [$log['attendance_date']];
                    $streakStartTs = $logTs;
                } else {
                    $daysSpan = ($logTs - $streakStartTs) / 86400;
                    if ($daysSpan <= 21) {
                        $streakDates[] = $log['attendance_date'];
                    } else {
                        $streakDates = [$log['attendance_date']];
                        $streakStartTs = $logTs;
                    }
                }
            } else {
                // Any non-absent record (Present, Late, Excused) resets the consecutive absence streak
                $streakDates = [];
                $streakStartTs = null;
            }
        }

        $streakCount = count($streakDates);
        if ($streakCount >= 2) {
            $warnings[] = [
                'student_id'   => $sid,
                'student_code' => $info['student_code'],
                'full_name'    => $info['full_name'],
                'class_name'   => $info['class_name'],
                'count'        => $streakCount,
                'level'        => $streakCount >= 3 ? 'Reached (3+)' : 'Near Limit (2)',
                'dates'        => $streakDates,
            ];
        }
    }

    usort($warnings, fn($a, $b) => $b['count'] <=> $a['count']);
    return $warnings;
}
$schemaCheck = verifyAttendanceSchema($pdo);

$errorNotice = $_SESSION['attendance_error'] ?? '';
unset($_SESSION['attendance_error']);

$savedCount = (int) ($_SESSION['attendance_saved_count'] ?? 0);
unset($_SESSION['attendance_saved_count']);

$allowedViews = ['home', 'mark', 'excused', 'records', 'warnings', 'manage'];
$view = isset($_GET['view']) && in_array($_GET['view'], $allowedViews, true)
    ? $_GET['view']
    : 'home';

// Fetch all classes for dropdowns
$classesStmt = $pdo->query("SELECT id, class_name FROM classes ORDER BY class_name ASC");
$classes = $classesStmt->fetchAll();

// Selected class for the "Mark Attendance" form
$selectedFormClassId = isset($_GET['form_class_id'])
    ? (int) $_GET['form_class_id']
    : (!empty($classes) ? (int) $classes[0]['id'] : 0);

// Fetch students only when on the Mark Attendance screen
$students = [];
if ($view === 'mark' && $selectedFormClassId > 0) {
    $studentsStmt = $pdo->prepare(
        "SELECT id, student_code, full_name
         FROM students
         WHERE class_id = :class_id
         ORDER BY student_code ASC, full_name ASC"
    );
    $studentsStmt->execute([':class_id' => $selectedFormClassId]);
    $students = $studentsStmt->fetchAll();
}

// Filters and records only when on the Attendance Records screen
$filterDate = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])
    ? $_GET['date']
    : '';
$filterClassId = isset($_GET['class_id']) && $_GET['class_id'] !== ''
    ? (int) $_GET['class_id']
    : 0;

$allowedStatusFilters = ['', 'absents_lates', 'Absent', 'Late', 'Excused', 'Present'];
$filterStatus = isset($_GET['status']) && in_array($_GET['status'], $allowedStatusFilters, true)
    ? $_GET['status']
    : '';

$hasProofColumn = !in_array(
    "Optional column `attendance.proof_file` is not added yet (needed for uploading excuse proof files).",
    $schemaCheck['warnings'],
    true
);
$proofSelect = $hasProofColumn ? "a.proof_file" : "NULL AS proof_file";

$records = [];
$counts = ['total' => 0, 'Present' => 0, 'Late' => 0, 'Absent' => 0, 'Excused' => 0];

if ($view === 'records' && $schemaCheck['ok']) {
    $recordsSql = "SELECT
                     a.id,
                     a.attendance_date,
                     c.class_name,
                     s.student_code,
                     s.full_name,
                     a.status,
                     a.remarks,
                     {$proofSelect}
                   FROM attendance a
                   INNER JOIN students s ON a.student_id = s.id
                   INNER JOIN classes c ON a.class_id = c.id
                   WHERE 1=1";
    $params = [];

    if ($filterDate !== '') {
        $recordsSql .= " AND a.attendance_date = :attendance_date";
        $params[':attendance_date'] = $filterDate;
    }

    if ($filterClassId > 0) {
        $recordsSql .= " AND a.class_id = :class_id";
        $params[':class_id'] = $filterClassId;
    }

    if ($filterStatus === 'absents_lates') {
        $recordsSql .= " AND a.status IN ('Absent', 'Late', 'Excused')";
    } elseif ($filterStatus !== '') {
        $recordsSql .= " AND a.status = :status";
        $params[':status'] = $filterStatus;
    }

    $recordsSql .= " ORDER BY a.attendance_date DESC, c.class_name ASC, s.full_name ASC";

    $recordsStmt = $pdo->prepare($recordsSql);
    $recordsStmt->execute($params);
    $records = $recordsStmt->fetchAll();

    $counts['total'] = count($records);
    foreach ($records as $r) {
        if (isset($counts[$r['status']])) {
            $counts[$r['status']]++;
        }
    }
}

$excusedRecords = [];
if ($view === 'excused' && $schemaCheck['ok']) {
    $excusedSql = "SELECT
                     a.id,
                     a.attendance_date,
                     c.class_name,
                     s.student_code,
                     s.full_name,
                     a.remarks,
                     {$proofSelect}
                   FROM attendance a
                   INNER JOIN students s ON a.student_id = s.id
                   INNER JOIN classes c ON a.class_id = c.id
                   WHERE a.status = 'Excused'";
    $excusedParams = [];

    if ($filterDate !== '') {
        $excusedSql .= " AND a.attendance_date = :attendance_date";
        $excusedParams[':attendance_date'] = $filterDate;
    }

    if ($filterClassId > 0) {
        $excusedSql .= " AND a.class_id = :class_id";
        $excusedParams[':class_id'] = $filterClassId;
    }

    $excusedSql .= " ORDER BY a.attendance_date DESC, c.class_name ASC, s.full_name ASC";

    $excusedStmt = $pdo->prepare($excusedSql);
    $excusedStmt->execute($excusedParams);
    $excusedRecords = $excusedStmt->fetchAll();
}

$summary = ['classes' => count($classes), 'students' => 0, 'today_logs' => 0, 'excused_total' => 0];
$crudNotice = $_SESSION['crud_notice'] ?? null;
unset($_SESSION['crud_notice']);

$manageTab = isset($_GET['manage_tab']) && in_array($_GET['manage_tab'], ['classes', 'students', 'attendance'], true)
    ? $_GET['manage_tab']
    : 'classes';

$homeStudents = [];
$homeAttendance = [];
$summary = ['classes' => count($classes), 'students' => 0, 'today_logs' => 0, 'excused_total' => 0];

if (($view === 'home' || $view === 'manage') && $schemaCheck['ok']) {
    if ($view === 'home') {
        $summary['students'] = (int) $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
        $summary['today_logs'] = (int) $pdo->query("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE()")->fetchColumn();
        $summary['excused_total'] = (int) $pdo->query("SELECT COUNT(*) FROM attendance WHERE status = 'Excused'")->fetchColumn();
    }

    if ($view === 'manage') {
        $homeStudents = $pdo->query(
            "SELECT s.id, s.class_id, s.student_code, s.full_name, c.class_name
             FROM students s
             INNER JOIN classes c ON s.class_id = c.id
             ORDER BY c.class_name ASC, s.full_name ASC"
        )->fetchAll();

        $homeAttendance = $pdo->query(
            "SELECT a.id, a.student_id, a.class_id, a.attendance_date, a.status, a.remarks,
                    s.student_code, s.full_name, c.class_name
             FROM attendance a
             INNER JOIN students s ON a.student_id = s.id
             INNER JOIN classes c ON a.class_id = c.id
             ORDER BY a.attendance_date DESC, a.id DESC
             LIMIT 30"
        )->fetchAll();
    }
}

$savedNotice = isset($_GET['saved']) && $_GET['saved'] === '1';
$uploadedNotice = isset($_GET['uploaded']) && $_GET['uploaded'] === '1';

function statusBadgeClass(string $status): string {
    return match ($status) {
        'Absent'  => 'badge-absent',
        'Late'    => 'badge-late',
        'Excused' => 'badge-excused',
        default   => 'badge-present',
    };
}
$absenceWarnings = [];
if ($view === 'warnings' && $schemaCheck['ok']) {
    $absenceWarnings = findThreeWeekAbsenceWarnings($pdo, $filterDate, $filterClassId);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Student Attendance System</title>
  <link rel="stylesheet" href="css/style.css?v=4" />
</head>
<body>
  <header class="top-header">
    <div class="header-inner">
      <div class="brand">
        <h1>Student Attendance System</h1>
        <p>Attendance Management Portal</p>
      </div>

      <nav class="header-nav" aria-label="Primary Navigation">
        <a
          href="index.php?view=home"
          class="nav-btn <?= $view === 'home' ? 'active' : '' ?>"
        >Home</a>
        <a
          href="index.php?view=manage"
          class="nav-btn <?= $view === 'manage' ? 'active' : '' ?>"
        >Manage Data</a>
        <a
          href="index.php?view=mark<?= $selectedFormClassId > 0 ? '&form_class_id=' . $selectedFormClassId : '' ?>"
          class="nav-btn <?= $view === 'mark' ? 'active' : '' ?>"
        >Mark Attendance</a>
        <a
          href="index.php?view=excused"
          class="nav-btn <?= $view === 'excused' ? 'active' : '' ?>"
        >Excused Absences</a>
        <a
          href="index.php?view=warnings"
          class="nav-btn <?= $view === 'warnings' ? 'active' : '' ?>"
          >Warnings</a>
        <a
          href="index.php?view=records"
          class="nav-btn <?= $view === 'records' ? 'active' : '' ?>"
        >Attendance Records</a>
      </nav>
    </div>
  </header>

  <main class="content <?= $view === 'home' ? 'home-screen' : '' ?>">
    <?php if ($savedNotice): ?>
      <p class="notice" role="status"><strong>Attendance saved to database.</strong></p>
    <?php endif; ?>

    <?php if ($uploadedNotice): ?>
      <p class="notice" role="status"><strong>Excuse proof file attached successfully.</strong></p>
    <?php endif; ?>
    
    <?php if ($view === 'home'): ?>
      <section aria-labelledby="home-heading" class="panel-card home-hero">
        <h2 id="home-heading">Home Overview</h2>
        <p class="home-lead">
          Welcome! Select an option in the header or below to mark daily attendance, manage excused absences with proof, or review saved records.
        </p>

        <div class="stats-grid">
          <a class="stat-card stat-link" href="index.php?view=manage&manage_tab=classes">
            <span class="stat-label">CLASSES</span>
            <strong class="stat-value"><?= $summary['classes'] ?></strong>
          </a>
          <a class="stat-card stat-link" href="index.php?view=manage&manage_tab=students">
            <span class="stat-label">TOTAL STUDENTS</span>
            <strong class="stat-value"><?= $summary['students'] ?></strong>
          </a>
          <a class="stat-card stat-link" href="index.php?view=records">
            <span class="stat-label">LOGS MARKED TODAY</span>
            <strong class="stat-value"><?= $summary['today_logs'] ?></strong>
          </a>
          <a class="stat-card stat-link" href="index.php?view=excused">
            <span class="stat-label">EXCUSED ABSENCES</span>
            <strong class="stat-value"><?= $summary['excused_total'] ?></strong>
          </a>
        </div>

        <div class="bulk-actions home-actions">
          <a class="btn-link btn-primary btn-lg" href="index.php?view=mark">Mark Attendance</a>
          <a class="btn-link btn-lg" href="index.php?view=manage&manage_tab=classes">Manage Classes</a>
          <a class="btn-link btn-lg" href="index.php?view=manage&manage_tab=students">Manage Students</a>
          <a class="btn-link btn-lg" href="index.php?view=manage&manage_tab=attendance">Manage Attendance</a>
        </div>
      </section>

     <section id="manage-data-card" aria-labelledby="manage-data-heading" class="panel-card" style="margin-top: 1.5rem;">
        <div class="manage-header">
          <div>
            <h2 id="manage-data-heading" class="section-title">Quick Data Management (Create, Update, Delete)</h2>
            <p class="section-subtitle">Select a category below to open the Manage Data tab.</p>
          </div>

          <div class="manage-tabs" role="tablist" aria-label="Manage Data Tabs">
            <a href="index.php?view=manage&manage_tab=classes" class="nav-btn">Classes</a>
            <a href="index.php?view=manage&manage_tab=students" class="nav-btn">Students</a>
            <a href="index.php?view=manage&manage_tab=attendance" class="nav-btn">Attendance</a>
          </div>
        </div>
      </section>

        <?php elseif ($view === 'manage'): ?>
      <section id="manage-data-card" aria-labelledby="manage-data-heading" class="panel-card">
        <div class="manage-header">
          <div>
            <h2 id="manage-data-heading" class="section-title">Manage Classes, Students &amp; Attendance</h2>
            <p class="section-subtitle">Create, update, or delete records across classes, students, and attendance logs.</p>
          </div>

          <div class="manage-tabs" role="tablist" aria-label="Manage Data Tabs">
            <a href="index.php?view=manage&manage_tab=classes" class="nav-btn <?= ($view === 'manage' && $manageTab === 'classes') ? 'active' : '' ?>">Classes</a>
            <a href="index.php?view=manage&manage_tab=students" class="nav-btn <?= ($view === 'manage' && $manageTab === 'students') ? 'active' : '' ?>">Students</a>
            <a href="index.php?view=manage&manage_tab=attendance" class="nav-btn <?= ($view === 'manage' && $manageTab === 'attendance') ? 'active' : '' ?>">Attendance</a>
          </div>
        </div>

        <?php if (!empty($crudNotice)): ?>
          <p class="notice <?= $crudNotice['type'] === 'error' ? 'notice-error' : '' ?>" role="status">
            <strong><?= htmlspecialchars($crudNotice['text']) ?></strong>
          </p>
        <?php endif; ?>

        <?php if ($manageTab === 'classes'): ?>
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="classes" />
            <input type="hidden" name="action" value="create" />
            <input type="hidden" name="return_view" value="manage" />
            <div class="field-group" style="flex: 1;">
              <label for="new_class_name">New Class Name</label>
              <input type="text" id="new_class_name" name="class_name" placeholder="e.g., BSCOS 301 B" required />
            </div>
            <button type="submit">Add Class</button>
          </form>

          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>CLASS NAME</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($classes)): ?>
                  <tr><td colspan="3">No classes found.</td></tr>
                <?php else: ?>
                  <?php foreach ($classes as $c): ?>
                    <?php $cid = (int) $c['id']; ?>
                    <tr>
                      <td><?= $cid ?></td>
                      <td>
                        <form id="update-class-<?= $cid ?>" action="manage_crud.php" method="POST" class="crud-inline-form">
                          <input type="hidden" name="entity" value="classes" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $cid ?>" />
                          <input type="text" name="class_name" value="<?= htmlspecialchars($c['class_name']) ?>" required />
                        </form>
                      </td>
                      <td class="crud-actions-cell">
                        <button type="submit" form="update-class-<?= $cid ?>">Update</button>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this class?');">
                          <input type="hidden" name="entity" value="classes" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $cid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

        <?php elseif ($manageTab === 'students'): ?>
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="students" />
            <input type="hidden" name="action" value="create" />
            <input type="hidden" name="return_view" value="manage" />

            <div class="field-group">
              <label for="new_student_class">Class</label>
              <select id="new_student_class" name="class_id" required>
                <?php foreach ($classes as $c): ?>
                  <option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars($c['class_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field-group">
              <label for="new_student_code">Student ID</label>
              <input type="text" id="new_student_code" name="student_code" placeholder="202410450" required />
            </div>

            <div class="field-group" style="flex: 1;">
              <label for="new_student_name">Full Name</label>
              <input type="text" id="new_student_name" name="full_name" placeholder="DELA CRUZ, Juan Santos" required />
            </div>

            <button type="submit">Add Student</button>
          </form>

          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>CLASS</th>
                  <th>STUDENT ID</th>
                  <th>FULL NAME</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($homeStudents)): ?>
                  <tr><td colspan="4">No students found.</td></tr>
                <?php else: ?>
                  <?php foreach ($homeStudents as $s): ?>
                    <?php $sid = (int) $s['id']; ?>
                    <tr>
                      <td>
                        <select form="update-student-<?= $sid ?>" name="class_id" required>
                          <?php foreach ($classes as $c): ?>
                            <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) $s['class_id'] ? 'selected' : '' ?>>
                              <?= htmlspecialchars($c['class_name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </td>
                      <td>
                        <input form="update-student-<?= $sid ?>" type="text" name="student_code" value="<?= htmlspecialchars($s['student_code']) ?>" required />
                      </td>
                      <td>
                        <input form="update-student-<?= $sid ?>" type="text" name="full_name" value="<?= htmlspecialchars($s['full_name']) ?>" required />
                      </td>
                      <td class="crud-actions-cell">
                        <form id="update-student-<?= $sid ?>" action="manage_crud.php" method="POST" style="display:inline;">
                          <input type="hidden" name="entity" value="students" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $sid ?>" />
                          <button type="submit">Update</button>
                        </form>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this student?');">
                          <input type="hidden" name="entity" value="students" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $sid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

        <?php elseif ($manageTab === 'attendance'): ?>
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="attendance" />
            <input type="hidden" name="action" value="create" />
            <input type="hidden" name="return_view" value="manage" />

            <div class="field-group" style="flex: 1;">
              <label for="new_att_student">Student</label>
              <select id="new_att_student" name="student_id" required>
                <?php foreach ($homeStudents as $s): ?>
                  <option value="<?= (int) $s['id'] ?>">
                    <?= htmlspecialchars($s['full_name'] . ' (' . $s['class_name'] . ')') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field-group">
              <label for="new_att_date">Date (Weekday)</label>
              <input type="date" id="new_att_date" name="attendance_date" required />
            </div>

            <div class="field-group">
              <label for="new_att_status">Status</label>
              <select id="new_att_status" name="status" required>
                <option value="Present">Present</option>
                <option value="Absent">Absent</option>
                <option value="Late">Late</option>
                <option value="Excused">Excused</option>
              </select>
            </div>

            <div class="field-group">
              <label for="new_att_remarks">Remarks</label>
              <input type="text" id="new_att_remarks" name="remarks" placeholder="Optional note" />
            </div>

            <button type="submit">Add Log</button>
          </form>

          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>STUDENT</th>
                  <th>DATE</th>
                  <th>STATUS</th>
                  <th>REMARKS</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($homeAttendance)): ?>
                  <tr><td colspan="5">No attendance logs found.</td></tr>
                <?php else: ?>
                  <?php foreach ($homeAttendance as $a): ?>
                    <?php $aid = (int) $a['id']; ?>
                    <tr>
                      <td>
                        <strong><?= htmlspecialchars($a['full_name']) ?></strong><br />
                        <span class="muted-code"><?= htmlspecialchars($a['class_name']) ?></span>
                      </td>
                      <td>
                        <input form="update-att-<?= $aid ?>" type="date" name="attendance_date" value="<?= htmlspecialchars($a['attendance_date']) ?>" required />
                      </td>
                      <td>
                        <select form="update-att-<?= $aid ?>" name="status" required>
                          <?php foreach (['Present', 'Absent', 'Late', 'Excused'] as $st): ?>
                            <option value="<?= $st ?>" <?= $a['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                          <?php endforeach; ?>
                        </select>
                      </td>
                      <td>
                        <input form="update-att-<?= $aid ?>" type="text" name="remarks" value="<?= htmlspecialchars((string) ($a['remarks'] ?? '')) ?>" placeholder="—" />
                      </td>
                      <td class="crud-actions-cell">
                        <form id="update-att-<?= $aid ?>" action="manage_crud.php" method="POST" style="display:inline;">
                          <input type="hidden" name="entity" value="attendance" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $aid ?>" />
                          <button type="submit">Update</button>
                        </form>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this attendance record?');">
                          <input type="hidden" name="entity" value="attendance" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="return_view" value="manage" />
                          <input type="hidden" name="id" value="<?= $aid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

        <?php if (!empty($crudNotice)): ?>
          <p class="notice <?= $crudNotice['type'] === 'error' ? 'notice-error' : '' ?>" role="status">
            <strong><?= htmlspecialchars($crudNotice['text']) ?></strong>
          </p>
        <?php endif; ?>

        <?php if ($manageTab === 'classes'): ?>
          <!-- CREATE CLASS -->
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="classes" />
            <input type="hidden" name="action" value="create" />
            <div class="field-group" style="flex: 1;">
              <label for="new_class_name">New Class Name</label>
              <input type="text" id="new_class_name" name="class_name" placeholder="e.g., BSCOS 301 B" required />
            </div>
            <button type="submit">Add Class</button>
          </form>

          <!-- LIST / UPDATE / DELETE CLASSES -->
          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>ID</th>
                  <th>CLASS NAME</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($classes)): ?>
                  <tr><td colspan="3">No classes found.</td></tr>
                <?php else: ?>
                  <?php foreach ($classes as $c): ?>
                    <?php $cid = (int) $c['id']; ?>
                    <tr>
                      <td><?= $cid ?></td>
                      <td>
                        <form id="update-class-<?= $cid ?>" action="manage_crud.php" method="POST" class="crud-inline-form">
                          <input type="hidden" name="entity" value="classes" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="id" value="<?= $cid ?>" />
                          <input type="text" name="class_name" value="<?= htmlspecialchars($c['class_name']) ?>" required />
                        </form>
                      </td>
                      <td class="crud-actions-cell">
                        <button type="submit" form="update-class-<?= $cid ?>">Update</button>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this class and all its students/attendance?');">
                          <input type="hidden" name="entity" value="classes" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="id" value="<?= $cid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

        <?php elseif ($manageTab === 'students'): ?>
          <!-- CREATE STUDENT -->
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="students" />
            <input type="hidden" name="action" value="create" />

            <div class="field-group">
              <label for="new_student_class">Class</label>
              <select id="new_student_class" name="class_id" required>
                <?php foreach ($classes as $c): ?>
                  <option value="<?= (int) $c['id'] ?>"><?= htmlspecialchars($c['class_name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field-group">
              <label for="new_student_code">Student ID</label>
              <input type="text" id="new_student_code" name="student_code" placeholder="202410450" required />
            </div>

            <div class="field-group" style="flex: 1;">
              <label for="new_student_name">Full Name</label>
              <input type="text" id="new_student_name" name="full_name" placeholder="DELA CRUZ, Juan Santos" required />
            </div>

            <button type="submit">Add Student</button>
          </form>

          <!-- LIST / UPDATE / DELETE STUDENTS -->
          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>CLASS</th>
                  <th>STUDENT ID</th>
                  <th>FULL NAME</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($homeStudents)): ?>
                  <tr><td colspan="4">No students found.</td></tr>
                <?php else: ?>
                  <?php foreach ($homeStudents as $s): ?>
                    <?php $sid = (int) $s['id']; ?>
                    <tr>
                      <td>
                        <select form="update-student-<?= $sid ?>" name="class_id" required>
                          <?php foreach ($classes as $c): ?>
                            <option value="<?= (int) $c['id'] ?>" <?= (int) $c['id'] === (int) $s['class_id'] ? 'selected' : '' ?>>
                              <?= htmlspecialchars($c['class_name']) ?>
                            </option>
                          <?php endforeach; ?>
                        </select>
                      </td>
                      <td>
                        <input form="update-student-<?= $sid ?>" type="text" name="student_code" value="<?= htmlspecialchars($s['student_code']) ?>" required />
                      </td>
                      <td>
                        <input form="update-student-<?= $sid ?>" type="text" name="full_name" value="<?= htmlspecialchars($s['full_name']) ?>" required />
                      </td>
                      <td class="crud-actions-cell">
                        <form id="update-student-<?= $sid ?>" action="manage_crud.php" method="POST" style="display:inline;">
                          <input type="hidden" name="entity" value="students" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="id" value="<?= $sid ?>" />
                          <button type="submit">Update</button>
                        </form>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this student?');">
                          <input type="hidden" name="entity" value="students" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="id" value="<?= $sid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

        <?php elseif ($manageTab === 'attendance'): ?>
          <!-- CREATE ATTENDANCE LOG -->
          <form action="manage_crud.php" method="POST" class="sub-card crud-create-bar">
            <input type="hidden" name="entity" value="attendance" />
            <input type="hidden" name="action" value="create" />

            <div class="field-group" style="flex: 1;">
              <label for="new_att_student">Student</label>
              <select id="new_att_student" name="student_id" required>
                <?php foreach ($homeStudents as $s): ?>
                  <option value="<?= (int) $s['id'] ?>">
                    <?= htmlspecialchars($s['full_name'] . ' (' . $s['class_name'] . ')') ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field-group">
              <label for="new_att_date">Date (Weekday)</label>
              <input type="date" id="new_att_date" name="attendance_date" required />
            </div>

            <div class="field-group">
              <label for="new_att_status">Status</label>
              <select id="new_att_status" name="status" required>
                <option value="Present">Present</option>
                <option value="Absent">Absent</option>
                <option value="Late">Late</option>
                <option value="Excused">Excused</option>
              </select>
            </div>

            <div class="field-group">
              <label for="new_att_remarks">Remarks</label>
              <input type="text" id="new_att_remarks" name="remarks" placeholder="Optional note" />
            </div>

            <button type="submit">Add Log</button>
          </form>

          <!-- LIST / UPDATE / DELETE ATTENDANCE LOGS -->
          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>STUDENT</th>
                  <th>DATE</th>
                  <th>STATUS</th>
                  <th>REMARKS</th>
                  <th>ACTIONS</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($homeAttendance)): ?>
                  <tr><td colspan="5">No attendance logs found.</td></tr>
                <?php else: ?>
                  <?php foreach ($homeAttendance as $a): ?>
                    <?php $aid = (int) $a['id']; ?>
                    <tr>
                      <td>
                        <strong><?= htmlspecialchars($a['full_name']) ?></strong><br />
                        <span class="muted-code"><?= htmlspecialchars($a['class_name']) ?></span>
                      </td>
                      <td>
                        <input form="update-att-<?= $aid ?>" type="date" name="attendance_date" value="<?= htmlspecialchars($a['attendance_date']) ?>" required />
                      </td>
                      <td>
                        <select form="update-att-<?= $aid ?>" name="status" required>
                          <?php foreach (['Present', 'Absent', 'Late', 'Excused'] as $st): ?>
                            <option value="<?= $st ?>" <?= $a['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                          <?php endforeach; ?>
                        </select>
                      </td>
                      <td>
                        <input form="update-att-<?= $aid ?>" type="text" name="remarks" value="<?= htmlspecialchars((string) ($a['remarks'] ?? '')) ?>" placeholder="—" />
                      </td>
                      <td class="crud-actions-cell">
                        <form id="update-att-<?= $aid ?>" action="manage_crud.php" method="POST" style="display:inline;">
                          <input type="hidden" name="entity" value="attendance" />
                          <input type="hidden" name="action" value="update" />
                          <input type="hidden" name="id" value="<?= $aid ?>" />
                          <button type="submit">Update</button>
                        </form>
                        <form action="manage_crud.php" method="POST" onsubmit="return confirm('Delete this attendance record?');">
                          <input type="hidden" name="entity" value="attendance" />
                          <input type="hidden" name="action" value="delete" />
                          <input type="hidden" name="id" value="<?= $aid ?>" />
                          <button type="submit" class="btn-danger">Delete</button>
                        </form>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>
        <?php endif; ?>
      </section>

    <?php elseif ($view === 'mark'): ?>
      <section aria-labelledby="mark-attendance-heading" class="panel-card">
        <h2 id="mark-attendance-heading" class="section-title">Mark Attendance</h2>

        <form id="class-switch-form" action="index.php" method="GET" class="sub-card class-toolbar">
          <input type="hidden" name="view" value="mark" />
          <div class="field-group">
            <label for="form_class_id">Select Class to Load Students</label>
            <select id="form_class_id" name="form_class_id" onchange="this.form.submit()">
              <?php if (empty($classes)): ?>
                <option value="">No classes found</option>
              <?php else: ?>
                <?php foreach ($classes as $class): ?>
                  <option
                    value="<?= (int) $class['id'] ?>"
                    <?= (int) $class['id'] === $selectedFormClassId ? 'selected' : '' ?>
                  >
                    <?= htmlspecialchars($class['class_name']) ?>
                  </option>
                <?php endforeach; ?>
              <?php endif; ?>
            </select>
          </div>

          <div class="stack-buttons" aria-label="Bulk status actions">
            <button type="button" id="mark-all-present">Mark All Present</button>
            <button type="button" id="mark-all-absent">Mark All Absent</button>
          </div>
        </form>

        <form id="attendance-form" action="save_attendance.php" method="POST">
          <input type="hidden" name="class_id" value="<?= (int) $selectedFormClassId ?>" />

          <div class="sub-card">
            <div class="field-group">
              <label for="attendance_date">Date</label>
              <input type="date" id="attendance_date" name="attendance_date" required />
            </div>
          </div>

          <div class="table-card">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>STUDENT ID</th>
                  <th>STUDENT NAME</th>
                  <th>STATUS</th>
                  <th>REMARKS</th>
                </tr>
              </thead>
              <tbody id="student-rows">
                <?php if (empty($students)): ?>
                  <tr>
                    <td colspan="4">No students found for this class.</td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($students as $student): ?>
                    <?php $sid = (int) $student['id']; ?>
                    <tr data-student-id="<?= $sid ?>">
                      <td><?= htmlspecialchars($student['student_code']) ?></td>
                      <td><?= htmlspecialchars($student['full_name']) ?></td>
                      <td class="radio-group">
                        <label><input type="radio" name="status[<?= $sid ?>]" value="Present" checked required /> Present</label>
                        <label><input type="radio" name="status[<?= $sid ?>]" value="Absent" /> Absent</label>
                        <label><input type="radio" name="status[<?= $sid ?>]" value="Late" /> Late</label>
                        <label><input type="radio" name="status[<?= $sid ?>]" value="Excused" /> Excused</label>
                      </td>
                      <td>
                        <input type="text" name="remarks[<?= $sid ?>]" placeholder="Optional note" />
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <div class="form-submit-right">
            <button type="submit" <?= empty($students) ? 'disabled' : '' ?>>Save Attendance</button>
          </div>
        </form>
      </section>

    <?php elseif ($view === 'excused'): ?>
      <section aria-labelledby="excused-heading" class="panel-card">
        <h2 id="excused-heading" class="section-title">Excused Absences &amp; Proof Attachments</h2>
        <p class="section-subtitle">
          Students marked as <strong>Excused</strong> appear below. Attach a medical note, parent letter, or other proof (PDF, JPG, PNG, WEBP up to 5 MB).
        </p>

        <form action="index.php" method="GET" class="sub-card filter-toolbar">
          <input type="hidden" name="view" value="excused" />

          <div class="filter-inputs">
            <div class="field-group">
              <label for="excused_date">Filter by Date</label>
              <input
                type="date"
                id="excused_date"
                name="date"
                value="<?= htmlspecialchars($filterDate) ?>"
              />
            </div>

            <div class="field-group">
              <label for="excused_class">Filter by Class</label>
              <select id="excused_class" name="class_id">
                <option value="">All Classes</option>
                <?php foreach ($classes as $class): ?>
                  <option
                    value="<?= (int) $class['id'] ?>"
                    <?= (int) $class['id'] === $filterClassId ? 'selected' : '' ?>
                  >
                    <?= htmlspecialchars($class['class_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="stack-buttons">
            <button type="submit">Filter</button>
            <a class="btn-link" href="index.php?view=excused">Reset</a>
          </div>
        </form>

        <div class="table-card">
          <table class="clean-table">
            <thead>
              <tr>
                <th>DATE</th>
                <th>CLASS</th>
                <th>STUDENT</th>
                <th>REMARKS</th>
                <th>PROOF DOCUMENT</th>
                <th>ATTACH / REPLACE PROOF</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($excusedRecords)): ?>
                <tr>
                  <td colspan="6">No excused absences found. Mark a student as "Excused" on the Mark Attendance page first.</td>
                </tr>
              <?php else: ?>
                <?php foreach ($excusedRecords as $row): ?>
                  <?php
                    $remarksText = ($row['remarks'] !== null && $row['remarks'] !== '')
                        ? htmlspecialchars($row['remarks'])
                        : '—';
                    $hasProof = !empty($row['proof_file']);
                  ?>
                  <tr>
                    <td><?= htmlspecialchars($row['attendance_date']) ?></td>
                    <td><?= htmlspecialchars($row['class_name']) ?></td>
                    <td>
                      <strong><?= htmlspecialchars($row['full_name']) ?></strong><br />
                      <span class="muted-code"><?= htmlspecialchars($row['student_code']) ?></span>
                    </td>
                    <td><?= $remarksText ?></td>
                    <td>
                      <?php if ($hasProof): ?>
                        <a
                          class="proof-link"
                          href="uploads/<?= rawurlencode($row['proof_file']) ?>"
                          target="_blank"
                          rel="noopener"
                        >View Proof</a>
                      <?php else: ?>
                        <span class="badge badge-excused">Missing Proof</span>
                      <?php endif; ?>
                    </td>
                    <td>
                      <form
                        action="upload_excuse.php"
                        method="POST"
                        enctype="multipart/form-data"
                        class="upload-inline-form"
                      >
                        <input type="hidden" name="attendance_id" value="<?= (int) $row['id'] ?>" />
                        <input
                          type="file"
                          name="proof_file"
                          accept=".pdf,.jpg,.jpeg,.png,.webp"
                          required
                        />
                        <button type="submit"><?= $hasProof ? 'Replace' : 'Upload' ?></button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>

    <?php elseif ($view === 'records'): ?>
      <?php
        $totalForPie = max(0, (int) $counts['total']);
        $presentCount = (int) $counts['Present'];
        $lateCount    = (int) $counts['Late'];
        $absentCount  = (int) $counts['Absent'];
        $excusedCount = (int) $counts['Excused'];

        if ($totalForPie > 0) {
            $pPresent = ($presentCount / $totalForPie) * 100;
            $pLate    = ($lateCount / $totalForPie) * 100;
            $pAbsent  = ($absentCount / $totalForPie) * 100;
            $pExcused = ($excusedCount / $totalForPie) * 100;

            $stop1 = round($pPresent, 2);
            $stop2 = round($stop1 + $pLate, 2);
            $stop3 = round($stop2 + $pAbsent, 2);

            $pieGradient = sprintf(
                'conic-gradient(#22c55e 0%% %s%%, #eab308 %s%% %s%%, #ef4444 %s%% %s%%, #3b82f6 %s%% 100%%)',
                $stop1,
                $stop1,
                $stop2,
                $stop2,
                $stop3,
                $stop3
            );
        } else {
            $pieGradient = 'conic-gradient(#e2e8f0 0% 100%)';
        }
      ?>
      <section aria-labelledby="records-heading" class="panel-card">
        <h2 id="records-heading" class="section-title">Attendance Records</h2>

        <form id="filter-form" action="index.php" method="GET" class="sub-card filter-toolbar">
          <input type="hidden" name="view" value="records" />

          <div class="filter-inputs">
            <div class="field-group">
              <label for="filter_date">Filter by Date</label>
              <input
                type="date"
                id="filter_date"
                name="date"
                value="<?= htmlspecialchars($filterDate) ?>"
              />
            </div>

            <div class="field-group">
              <label for="filter_class">Filter by Class</label>
              <select id="filter_class" name="class_id">
                <option value="">All Classes</option>
                <?php foreach ($classes as $class): ?>
                  <option
                    value="<?= (int) $class['id'] ?>"
                    data-class-label="<?= htmlspecialchars($class['class_name']) ?>"
                    <?= (int) $class['id'] === $filterClassId ? 'selected' : '' ?>
                  >
                    <?= htmlspecialchars($class['class_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="field-group">
              <label for="filter_status">Status Filter</label>
              <select id="filter_status" name="status">
                <option value="" <?= $filterStatus === '' ? 'selected' : '' ?>>All Statuses</option>
                <option value="absents_lates" <?= $filterStatus === 'absents_lates' ? 'selected' : '' ?>>All Absents, Lates &amp; Excused</option>
                <option value="Absent" <?= $filterStatus === 'Absent' ? 'selected' : '' ?>>Absent Only</option>
                <option value="Late" <?= $filterStatus === 'Late' ? 'selected' : '' ?>>Late Only</option>
                <option value="Excused" <?= $filterStatus === 'Excused' ? 'selected' : '' ?>>Excused Only</option>
                <option value="Present" <?= $filterStatus === 'Present' ? 'selected' : '' ?>>Present Only</option>
              </select>
            </div>
          </div>

          <div class="stack-buttons">
            <button type="submit">Filter</button>
            <a class="btn-link" href="index.php?view=records">Reset</a>
          </div>
        </form>

        <div class="records-workspace">
          <div class="table-card records-table-pane">
            <table class="clean-table">
              <thead>
                <tr>
                  <th>DATE</th>
                  <th>CLASS</th>
                  <th>STUDENT NAME</th>
                  <th>STATUS</th>
                  <th>REMARKS</th>
                  <th>PROOF</th>
                </tr>
              </thead>
              <tbody id="records-tbody">
                <?php if (empty($records)): ?>
                  <tr>
                    <td colspan="6">No attendance records found.</td>
                  </tr>
                <?php else: ?>
                  <?php foreach ($records as $row): ?>
                    <?php
                      $badgeClass = statusBadgeClass($row['status']);
                      $remarksText = ($row['remarks'] !== null && $row['remarks'] !== '')
                          ? htmlspecialchars($row['remarks'])
                          : '—';
                    ?>
                    <tr
                      data-date="<?= htmlspecialchars($row['attendance_date']) ?>"
                      data-class="<?= htmlspecialchars($row['class_name']) ?>"
                      data-status="<?= htmlspecialchars($row['status']) ?>"
                    >
                      <td><?= htmlspecialchars($row['attendance_date']) ?></td>
                      <td><?= htmlspecialchars($row['class_name']) ?></td>
                      <td><?= htmlspecialchars($row['full_name']) ?></td>
                      <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                      <td><?= $remarksText ?></td>
                      <td>
                        <?php if (!empty($row['proof_file'])): ?>
                          <a
                            class="proof-link"
                            href="uploads/<?= rawurlencode($row['proof_file']) ?>"
                            target="_blank"
                            rel="noopener"
                          >View</a>
                        <?php elseif ($row['status'] === 'Excused'): ?>
                          <a class="proof-link" href="index.php?view=excused">Attach</a>
                        <?php else: ?>
                          —
                        <?php endif; ?>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              </tbody>
            </table>
          </div>

          <aside class="sidebar-summary-card" aria-label="Attendance Summary and Chart">
            <h3 class="sidebar-summary-title">Summary</h3>

            <div class="vertical-stats">
              <div class="vertical-stat-row row-neutral">
                <span class="vertical-stat-label">TOTAL LOGS</span>
                <strong class="vertical-stat-value"><?= $totalForPie ?></strong>
              </div>
              <div class="vertical-stat-row row-present">
                <span class="vertical-stat-label">PRESENT</span>
                <strong class="vertical-stat-value"><?= $presentCount ?></strong>
              </div>
              <div class="vertical-stat-row row-late">
                <span class="vertical-stat-label">LATE</span>
                <strong class="vertical-stat-value"><?= $lateCount ?></strong>
              </div>
              <div class="vertical-stat-row row-absent">
                <span class="vertical-stat-label">ABSENT</span>
                <strong class="vertical-stat-value"><?= $absentCount ?></strong>
              </div>
              <div class="vertical-stat-row row-excused">
                <span class="vertical-stat-label">EXCUSED</span>
                <strong class="vertical-stat-value"><?= $excusedCount ?></strong>
              </div>
            </div>

            <div class="pie-section">
              <h4 class="pie-heading">Status Breakdown</h4>
              <div class="pie-chart-wrap">
                <div
                  class="pie-chart"
                  style="background: <?= htmlspecialchars($pieGradient) ?>;"
                  role="img"
                  aria-label="Pie graph showing <?= $presentCount ?> Present, <?= $lateCount ?> Late, <?= $absentCount ?> Absent, and <?= $excusedCount ?> Excused"
                ></div>
              </div>

              <ul class="pie-legend">
                <li><span class="legend-dot dot-present"></span> Present (<?= $presentCount ?>)</li>
                <li><span class="legend-dot dot-late"></span> Late (<?= $lateCount ?>)</li>
                <li><span class="legend-dot dot-absent"></span> Absent (<?= $absentCount ?>)</li>
                <li><span class="legend-dot dot-excused"></span> Excused (<?= $excusedCount ?>)</li>
              </ul>
            </div>
          </aside>
        </div>
      </section>

    <?php elseif ($view === 'warnings'): ?>
      <section aria-labelledby="warnings-heading" class="panel-card">
        <h2 id="warnings-heading" class="section-title">Absence Warnings (3-Week Window)</h2>
        <p class="section-subtitle">
          Highlights students with <strong>2 consecutive absences</strong> (near limit) or <strong>3+ consecutive absences</strong> (at limit) within a 3-week (21-day) period.
        </p>

        <form action="index.php" method="GET" class="sub-card filter-toolbar">
          <input type="hidden" name="view" value="warnings" />

          <div class="filter-inputs">
            <div class="field-group">
              <label for="warnings_date">3-Week Window Ending Date</label>
              <input
                type="date"
                id="warnings_date"
                name="date"
                value="<?= htmlspecialchars($filterDate) ?>"
              />
            </div>

            <div class="field-group">
              <label for="warnings_class">Filter by Class</label>
              <select id="warnings_class" name="class_id">
                <option value="">All Classes</option>
                <?php foreach ($classes as $class): ?>
                  <option
                    value="<?= (int) $class['id'] ?>"
                    <?= (int) $class['id'] === $filterClassId ? 'selected' : '' ?>
                  >
                    <?= htmlspecialchars($class['class_name']) ?>
                  </option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="stack-buttons">
            <button type="submit">Filter</button>
            <a class="btn-link" href="index.php?view=warnings">Reset</a>
          </div>
        </form>

        <div class="table-card">
          <table class="clean-table">
            <thead>
              <tr>
                <th>STUDENT ID</th>
                <th>STUDENT NAME</th>
                <th>CLASS</th>
                <th>CONSECUTIVE ABSENCES</th>
                <th>ABSENT DATES (3 WKS)</th>
                <th>STATUS</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($absenceWarnings)): ?>
                <tr>
                  <td colspan="6">No students are currently near or at 3 consecutive absences within the 3-week window.</td>
                </tr>
              <?php else: ?>
                <?php foreach ($absenceWarnings as $w): ?>
                  <?php $isCritical = $w['count'] >= 3; ?>
                  <tr>
                    <td><?= htmlspecialchars($w['student_code']) ?></td>
                    <td><strong><?= htmlspecialchars($w['full_name']) ?></strong></td>
                    <td><?= htmlspecialchars($w['class_name']) ?></td>
                    <td><strong><?= (int) $w['count'] ?></strong> / 3</td>
                    <td><?= htmlspecialchars(implode(', ', $w['dates'])) ?></td>
                    <td>
                      <span class="badge <?= $isCritical ? 'badge-absent' : 'badge-late' ?>">
                        <?= htmlspecialchars($w['level']) ?>
                      </span>
                    </td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </section>  
    <?php endif; ?>

    
  </main>

  <script src="js/app.js?v=4" defer></script>
</body>
</html>