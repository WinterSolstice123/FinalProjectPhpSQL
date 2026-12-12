<?php
/**
 * manage.php
 * Handles adding, editing, and deleting classes and students using server-side
 */
require 'db.php';

$errors  = [];
$message = '';

// -----------------------------------------------------------------------------
// 1. Process POST Actions (Classes & Students CRUD)
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    try {
        // --- Classes CRUD ---
        if ($action === 'add_class') {
            $className = trim($_POST['class_name'] ?? '');

            if ($className === '') {
                $errors[] = 'Class name is required.';
            } else {
                $stmt = $pdo->prepare("INSERT INTO classes (class_name) VALUES (:class_name)");
                $stmt->execute([':class_name' => $className]);
                header('Location: manage.php?msg=class_added');
                exit;
            }
        } elseif ($action === 'edit_class') {
            $classId   = (int) ($_POST['class_id'] ?? 0);
            $className = trim($_POST['class_name'] ?? '');

            if ($classId <= 0 || $className === '') {
                $errors[] = 'Valid class ID and class name are required to update.';
            } else {
                $stmt = $pdo->prepare("UPDATE classes SET class_name = :class_name WHERE id = :id");
                $stmt->execute([
                    ':class_name' => $className,
                    ':id'         => $classId,
                ]);
                header('Location: manage.php?msg=class_updated');
                exit;
            }
        } elseif ($action === 'delete_class') {
            $classId = (int) ($_POST['class_id'] ?? 0);

            if ($classId <= 0) {
                $errors[] = 'Invalid class ID.';
            } else {
                $stmt = $pdo->prepare("DELETE FROM classes WHERE id = :id");
                $stmt->execute([':id' => $classId]);
                header('Location: manage.php?msg=class_deleted');
                exit;
            }
        }

        // --- Students CRUD ---
        elseif ($action === 'add_student') {
            $studentCode = trim($_POST['student_code'] ?? '');
            $fullName    = trim($_POST['full_name'] ?? '');
            $classId     = (int) ($_POST['class_id'] ?? 0);

            if ($studentCode === '') {
                $errors[] = 'Student ID / code is required.';
            }
            if ($fullName === '') {
                $errors[] = 'Student full name is required.';
            }
            if ($classId <= 0) {
                $errors[] = 'Please select a valid class.';
            }

            if (empty($errors)) {
                $stmt = $pdo->prepare(
                    "INSERT INTO students (student_code, full_name, class_id)
                     VALUES (:student_code, :full_name, :class_id)"
                );
                $stmt->execute([
                    ':student_code' => $studentCode,
                    ':full_name'    => $fullName,
                    ':class_id'     => $classId,
                ]);
                header('Location: manage.php?msg=student_added');
                exit;
            }
        } elseif ($action === 'edit_student') {
            $studentId   = (int) ($_POST['student_id'] ?? 0);
            $studentCode = trim($_POST['student_code'] ?? '');
            $fullName    = trim($_POST['full_name'] ?? '');
            $classId     = (int) ($_POST['class_id'] ?? 0);

            if ($studentId <= 0) {
                $errors[] = 'Invalid student ID.';
            }
            if ($studentCode === '') {
                $errors[] = 'Student ID / code is required.';
            }
            if ($fullName === '') {
                $errors[] = 'Student full name is required.';
            }
            if ($classId <= 0) {
                $errors[] = 'Please select a valid class.';
            }

            if (empty($errors)) {
                $stmt = $pdo->prepare(
                    "UPDATE students
                     SET student_code = :student_code, full_name = :full_name, class_id = :class_id
                     WHERE id = :id"
                );
                $stmt->execute([
                    ':student_code' => $studentCode,
                    ':full_name'    => $fullName,
                    ':class_id'     => $classId,
                    ':id'           => $studentId,
                ]);
                header('Location: manage.php?msg=student_updated');
                exit;
            }
        } elseif ($action === 'delete_student') {
            $studentId = (int) ($_POST['student_id'] ?? 0);

            if ($studentId <= 0) {
                $errors[] = 'Invalid student ID.';
            } else {
                $stmt = $pdo->prepare("DELETE FROM students WHERE id = :id");
                $stmt->execute([':id' => $studentId]);
                header('Location: manage.php?msg=student_deleted');
                exit;
            }
        }
    } catch (PDOException $e) {
        $errors[] = 'Database error: ' . $e->getMessage();
    }
}

// -----------------------------------------------------------------------------
// 2. Status Notices & Data Retrieval
// -----------------------------------------------------------------------------
$notices = [
    'class_added'     => 'Class added successfully.',
    'class_updated'   => 'Class updated successfully.',
    'class_deleted'   => 'Class deleted successfully.',
    'student_added'   => 'Student enrolled successfully.',
    'student_updated' => 'Student record updated successfully.',
    'student_deleted' => 'Student removed successfully.',
];

if (isset($_GET['msg'], $notices[$_GET['msg']])) {
    $message = $notices[$_GET['msg']];
}

$editClassId   = isset($_GET['edit_class']) ? (int) $_GET['edit_class'] : 0;
$editStudentId = isset($_GET['edit_student']) ? (int) $_GET['edit_student'] : 0;

$classes = $pdo->query("SELECT id, class_name FROM classes ORDER BY class_name ASC")->fetchAll();

$studentsStmt = $pdo->query(
    "SELECT s.id, s.student_code, s.full_name, s.class_id, c.class_name
     FROM students s
     INNER JOIN classes c ON s.class_id = c.id
     ORDER BY c.class_name ASC, s.student_code ASC, s.full_name ASC"
);
$students = $studentsStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>Manage Classes &amp; Students - Student Attendance System</title>
  <link rel="stylesheet" href="css/style.css" />
</head>
<body>
  <header>
    <h1>Manage Classes &amp; Students</h1>
    <p><a href="index.php">&larr; Back to Attendance Marker &amp; Records</a></p>

    <?php if ($message !== ''): ?>
      <p role="status"><strong><?= htmlspecialchars($message) ?></strong></p>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
      <div role="alert">
        <strong>Please fix the following:</strong>
        <ul>
          <?php foreach ($errors as $err): ?>
            <li><?= htmlspecialchars($err) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    <?php endif; ?>
  </header>

  <main>
    <!-- Section 1: Classes Management -->
    <section aria-labelledby="classes-heading">
      <h2 id="classes-heading">Classes</h2>

      <form action="manage.php" method="POST" class="filters">
        <input type="hidden" name="action" value="add_class" />
        <div>
          <label for="class_name">New Class Name</label>
          <input type="text" id="class_name" name="class_name" placeholder="e.g. BSIT 201 A" required />
        </div>
        <div>
          <button type="submit">Add Class</button>
        </div>
      </form>

      <table>
        <thead>
          <tr>
            <th>ID</th>
            <th>Class Name</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($classes)): ?>
            <tr>
              <td colspan="3">No classes added yet.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($classes as $class): ?>
              <?php $classId = (int) $class['id']; ?>
              <tr>
                <td><?= $classId ?></td>
                <td>
                  <?php if ($editClassId === $classId): ?>
                    <form action="manage.php" method="POST" style="display:inline;">
                      <input type="hidden" name="action" value="edit_class" />
                      <input type="hidden" name="class_id" value="<?= $classId ?>" />
                      <input type="text" name="class_name" value="<?= htmlspecialchars($class['class_name']) ?>" required />
                      <button type="submit">Save</button>
                      <a href="manage.php">Cancel</a>
                    </form>
                  <?php else: ?>
                    <?= htmlspecialchars($class['class_name']) ?>
                  <?php endif; ?>
                </td>
                <td>
                  <a href="manage.php?edit_class=<?= $classId ?>">Edit</a>
                  <form action="manage.php" method="POST" style="display:inline;" onsubmit="return confirm('Delete this class and any linked students/attendance?');">
                    <input type="hidden" name="action" value="delete_class" />
                    <input type="hidden" name="class_id" value="<?= $classId ?>" />
                    <button type="submit">Delete</button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </section>

    <hr />

    <!-- Section 2: Students Management -->
    <section aria-labelledby="students-heading">
      <h2 id="students-heading">Students</h2>

      <form action="manage.php" method="POST" class="filters">
        <input type="hidden" name="action" value="add_student" />
        <div>
          <label for="student_code">Student ID</label>
          <input type="text" id="student_code" name="student_code" placeholder="e.g. 202510912" required />
        </div>
        <div>
          <label for="full_name">Full Name</label>
          <input type="text" id="full_name" name="full_name" placeholder="e.g. Sophia Reyes" required />
        </div>
        <div>
          <label for="student_class_id">Class</label>
          <select id="student_class_id" name="class_id" required>
            <option value="">-- Select Class --</option>
            <?php foreach ($classes as $class): ?>
              <option value="<?= (int) $class['id'] ?>"><?= htmlspecialchars($class['class_name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div>
          <button type="submit" <?= empty($classes) ? 'disabled' : '' ?>>Add Student</button>
        </div>
      </form>

      <table>
        <thead>
          <tr>
            <th>Student ID</th>
            <th>Full Name</th>
            <th>Class</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($students)): ?>
            <tr>
              <td colspan="4">No students enrolled yet.</td>
            </tr>
          <?php else: ?>
            <?php foreach ($students as $student): ?>
              <?php $studentId = (int) $student['id']; ?>
              <tr>
                <?php if ($editStudentId === $studentId): ?>
                  <td colspan="4">
                    <form action="manage.php" method="POST" class="filters">
                      <input type="hidden" name="action" value="edit_student" />
                      <input type="hidden" name="student_id" value="<?= $studentId ?>" />
                      <input type="text" name="student_code" value="<?= htmlspecialchars($student['student_code']) ?>" required />
                      <input type="text" name="full_name" value="<?= htmlspecialchars($student['full_name']) ?>" required />
                      <select name="class_id" required>
                        <?php foreach ($classes as $class): ?>
                          <option
                            value="<?= (int) $class['id'] ?>"
                            <?= (int) $student['class_id'] === (int) $class['id'] ? 'selected' : '' ?>
                          >
                            <?= htmlspecialchars($class['class_name']) ?>
                          </option>
                        <?php endforeach; ?>
                      </select>
                      <button type="submit">Save</button>
                      <a href="manage.php">Cancel</a>
                    </form>
                  </td>
                <?php else: ?>
                  <td><?= htmlspecialchars($student['student_code']) ?></td>
                  <td><?= htmlspecialchars($student['full_name']) ?></td>
                  <td><?= htmlspecialchars($student['class_name']) ?></td>
                  <td>
                    <a href="manage.php?edit_student=<?= $studentId ?>">Edit</a>
                    <form action="manage.php" method="POST" style="display:inline;" onsubmit="return confirm('Delete this student record?');">
                      <input type="hidden" name="action" value="delete_student" />
                      <input type="hidden" name="student_id" value="<?= $studentId ?>" />
                      <button type="submit">Delete</button>
                    </form>
                  </td>
                <?php endif; ?>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </section>
  </main>
</body>
</html>