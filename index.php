<?php
/**
 * index.php
 * Main page for marking daily student attendance, viewing summary counts,
 * and filtering recorded attendance logs.
 */
require 'db.php';

// -----------------------------------------------------------------------------
// 1. Load Classes & Active Class Student Roster
// -----------------------------------------------------------------------------
$classesStmt = $pdo->query("SELECT id, class_name FROM classes ORDER BY class_name ASC");
$classes = $classesStmt->fetchAll();

// Use requested form_class_id if valid; otherwise default to the first available class
$selectedFormClassId = isset($_GET['form_class_id'])
    ? (int) $_GET['form_class_id']
    : (!empty($classes) ? (int) $classes[0]['id'] : 0);

// Fetch students belonging to the selected class using a prepared statement
$students = [];
if ($selectedFormClassId > 0) {
    $studentsStmt = $pdo->prepare(
        "SELECT id, student_code, full_name
         FROM students
         WHERE class_id = :class_id
         ORDER BY student_code ASC, full_name ASC"
    );
    $studentsStmt->execute([':class_id' => $selectedFormClassId]);
    $students = $studentsStmt->fetchAll();
}

// -----------------------------------------------------------------------------
// 2. Filter & Query Attendance Records (with INNER JOINs)
// -----------------------------------------------------------------------------
$filterDate = isset($_GET['date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'])
    ? $_GET['date']
    : '';
$filterClassId = isset($_GET['class_id']) && $_GET['class_id'] !== ''
    ? (int) $_GET['class_id']
    : 0;

// Combine attendance, students, and classes so readable names/codes appear in logs
$recordsSql = "SELECT
                 a.attendance_date,
                 c.class_name,
                 s.student_code,
                 s.full_name,
                 a.status,
                 a.remarks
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

$recordsSql .= " ORDER BY a.attendance_date DESC, c.class_name ASC, s.full_name ASC";

$recordsStmt = $pdo->prepare($recordsSql);
$recordsStmt->execute($params);
$records = $recordsStmt->fetchAll();

// -----------------------------------------------------------------------------
// 3. Compute Summary Counters & View Helpers
// -----------------------------------------------------------------------------
$summary = [
    'total'   => count($records),
    'present' => 0,
    'late'    => 0,
    'absent'  => 0,
];

foreach ($records as $record) {
    if ($record['status'] === 'Present') {
        $summary['present']++;
    } elseif ($record['status'] === 'Late') {
        $summary['late']++;
    } elseif ($record['status'] === 'Absent') {
        $summary['absent']++;
    }
}

$savedNotice = isset($_GET['saved']) && $_GET['saved'] === '1';

/**
 * Map attendance status to its corresponding CSS badge class.
 */
function statusBadgeClass(string $status): string {
    return match ($status) {
        'Absent' => 'badge-absent',
        'Late'   => 'badge-late',
        default  => 'badge-present',
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Student Attendance System</title>
  <link rel="stylesheet" href="css/style.css" />
</head>
<body>
  <header>
    <h1>Student Attendance System</h1>
    <p>
      Mark daily attendance and review recorded logs.
      | <a href="manage.php">Manage Classes &amp; Students</a>
    </p>
    <?php if ($savedNotice): ?>
      <p role="status"><strong>Attendance saved to database.</strong></p>
    <?php endif; ?>
  </header>

  <main>
    <!-- Section 1: Mark Attendance Form -->
    <section aria-labelledby="mark-attendance-heading">
      <h2 id="mark-attendance-heading">Mark Attendance</h2>

      <!-- GET form to switch classes and load that class's enrolled students -->
      <form id="class-switch-form" action="index.php" method="GET" class="filters">
        <div>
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

        <div class="bulk-actions" aria-label="Bulk status actions">
          <button type="button" id="mark-all-present">Mark All Present</button>
          <button type="button" id="mark-all-absent">Mark All Absent</button>
        </div>
      </form>

      <!-- POST form to submit daily attendance to save_attendance.php -->
      <form id="attendance-form" action="save_attendance.php" method="POST">
        <input type="hidden" name="class_id" value="<?= (int) $selectedFormClassId ?>" />

        <div class="filters">
          <div>
            <label for="attendance_date">Date</label>
            <input type="date" id="attendance_date" name="attendance_date" required />
          </div>
        </div>

        <table>
          <thead>
            <tr>
              <th>Student ID</th>
              <th>Student Name</th>
              <th>Status</th>
              <th>Remarks</th>
            </tr>
          </thead>
          <tbody id="student-rows">
            <?php if (empty($students)): ?>
              <tr>
                <td colspan="4">No students found for this class.</td>
              </tr>
            <?php else: ?>
              <?php foreach ($students as $student): ?>
                <?php $studentId = (int) $student['id']; ?>
                <tr data-student-id="<?= $studentId ?>">
                  <td><?= htmlspecialchars($student['student_code']) ?></td>
                  <td><?= htmlspecialchars($student['full_name']) ?></td>
                  <td class="radio-group">
                    <label><input type="radio" name="status[<?= $studentId ?>]" value="Present" checked required /> Present</label>
                    <label><input type="radio" name="status[<?= $studentId ?>]" value="Absent" /> Absent</label>
                    <label><input type="radio" name="status[<?= $studentId ?>]" value="Late" /> Late</label>
                  </td>
                  <td>
                    <input type="text" name="remarks[<?= $studentId ?>]" placeholder="Optional note" />
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>

        <p class="form-submit">
          <button type="submit" <?= empty($students) ? 'disabled' : '' ?>>Save Attendance</button>
        </p>
      </form>
    </section>

    <hr />

    <!-- Section 2: Attendance Records & Summary -->
    <section aria-labelledby="records-heading">
      <h2 id="records-heading">Attendance Records</h2>

      <form id="filter-form" action="index.php" method="GET" class="filters">
        <?php if ($selectedFormClassId > 0): ?>
          <input type="hidden" name="form_class_id" value="<?= (int) $selectedFormClassId ?>" />
        <?php endif; ?>

        <div>
          <label for="filter_date">Filter by Date</label>
          <input
            type="date"
            id="filter_date"
            name="date"
            value="<?= htmlspecialchars($filterDate) ?>"
          />
        </div>

        <div>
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

        <div class="bulk-actions">
          <button type="submit">Filter</button>
          <a href="index.php<?= $selectedFormClassId > 0 ? '?form_class_id=' . (int) $selectedFormClassId : '' ?>">
            <button type="button" id="reset-filter">Reset</button>
          </a>
        </div>
      </form>

      <div class="summary-grid" aria-label="Attendance summary counts">
        <div class="summary-card">
          <span class="summary-label">Total Logs</span>
          <strong class="summary-value"><?= (int) $summary['total'] ?></strong>
        </div>
        <div class="summary-card summary-present">
          <span class="summary-label">Present</span>
          <strong class="summary-value"><?= (int) $summary['present'] ?></strong>
        </div>
        <div class="summary-card summary-late">
          <span class="summary-label">Late</span>
          <strong class="summary-value"><?= (int) $summary['late'] ?></strong>
        </div>
        <div class="summary-card summary-absent">
          <span class="summary-label">Absent</span>
          <strong class="summary-value"><?= (int) $summary['absent'] ?></strong>
        </div>
      </div>

      <table>
        <thead>
          <tr>
            <th>Date</th>
            <th>Class</th>
            <th>Student Name</th>
            <th>Status</th>
            <th>Remarks</th>
          </tr>
        </thead>
        <tbody id="records-tbody">
          <?php if (empty($records)): ?>
            <tr>
              <td colspan="5">No attendance records found.</td>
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
              >
                <td><?= htmlspecialchars($row['attendance_date']) ?></td>
                <td><?= htmlspecialchars($row['class_name']) ?></td>
                <td><?= htmlspecialchars($row['full_name']) ?></td>
                <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($row['status']) ?></span></td>
                <td><?= $remarksText ?></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </section>
  </main>

  <script src="js/app.js" defer></script>
</body>
</html>