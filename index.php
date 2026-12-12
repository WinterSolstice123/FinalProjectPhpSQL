<?php
require 'db.php';

$allowedViews = ['home', 'mark', 'records'];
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

$records = [];
if ($view === 'records') {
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
}

// Quick counts for Home screen
$summary = ['classes' => count($classes), 'students' => 0, 'today_logs' => 0];
if ($view === 'home') {
    $summary['students'] = (int) $pdo->query("SELECT COUNT(*) FROM students")->fetchColumn();
    $todayStmt = $pdo->prepare("SELECT COUNT(*) FROM attendance WHERE attendance_date = CURDATE()");
    $todayStmt->execute();
    $summary['today_logs'] = (int) $todayStmt->fetchColumn();
}

$savedNotice = isset($_GET['saved']) && $_GET['saved'] === '1';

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
  <link rel="stylesheet" href="css/style.css?v=2" />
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
          href="index.php?view=mark<?= $selectedFormClassId > 0 ? '&form_class_id=' . $selectedFormClassId : '' ?>"
          class="nav-btn <?= $view === 'mark' ? 'active' : '' ?>"
        >Mark Attendance</a>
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

    <?php if ($view === 'home'): ?>
      <section aria-labelledby="home-heading" class="home-hero">
        <h2 id="home-heading">Home Overview</h2>
        <p class="home-lead">
          Welcome! Select an option in the header or below to mark daily attendance or review saved records.
        </p>

        <div class="stats-grid">
          <div class="stat-card">
            <span class="stat-label">Classes</span>
            <strong class="stat-value"><?= $summary['classes'] ?></strong>
          </div>
          <div class="stat-card">
            <span class="stat-label">Total Students</span>
            <strong class="stat-value"><?= $summary['students'] ?></strong>
          </div>
          <div class="stat-card">
            <span class="stat-label">Logs Marked Today</span>
            <strong class="stat-value"><?= $summary['today_logs'] ?></strong>
          </div>
        </div>

        <div class="bulk-actions home-actions">
          <a class="btn-link btn-primary btn-lg" href="index.php?view=mark">Mark Attendance</a>
          <a class="btn-link btn-lg" href="index.php?view=records">Attendance Records</a>
        </div>
      </section>

    <?php elseif ($view === 'mark'): ?>
      <section aria-labelledby="mark-attendance-heading">
        <h2 id="mark-attendance-heading">Mark Attendance</h2>

        <form id="class-switch-form" action="index.php" method="GET" class="filters">
          <input type="hidden" name="view" value="mark" />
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
                  <?php $sid = (int) $student['id']; ?>
                  <tr data-student-id="<?= $sid ?>">
                    <td><?= htmlspecialchars($student['student_code']) ?></td>
                    <td><?= htmlspecialchars($student['full_name']) ?></td>
                    <td class="radio-group">
                      <label><input type="radio" name="status[<?= $sid ?>]" value="Present" checked required /> Present</label>
                      <label><input type="radio" name="status[<?= $sid ?>]" value="Absent" /> Absent</label>
                      <label><input type="radio" name="status[<?= $sid ?>]" value="Late" /> Late</label>
                    </td>
                    <td>
                      <input type="text" name="remarks[<?= $sid ?>]" placeholder="Optional note" />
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

    <?php elseif ($view === 'records'): ?>
      <section aria-labelledby="records-heading">
        <h2 id="records-heading">Attendance Records</h2>

        <form id="filter-form" action="index.php" method="GET" class="filters">
          <input type="hidden" name="view" value="records" />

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
            <a class="btn-link" href="index.php?view=records">Reset</a>
          </div>
        </form>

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
    <?php endif; ?>
  </main>

  <script src="js/app.js" defer></script>
</body>
</html>