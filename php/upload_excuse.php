<?php
/* ==========================================================================
   1. DATABASE CONNECTION & REQUEST VALIDATION
   ========================================================================== */
require __DIR__ . '/../db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: index.php?view=excused');
    exit;
}

$attendanceId = (int) ($_POST['attendance_id'] ?? 0);
if ($attendanceId <= 0 || !isset($_FILES['proof_file'])) {
    exit('Invalid request or missing file.');
}

/* ==========================================================================
   2. UPLOAD ERROR, SIZE & FILE TYPE VALIDATION
   ========================================================================== */
$file = $_FILES['proof_file'];
if ($file['error'] !== UPLOAD_ERR_OK) {
    exit('File upload failed with error code: ' . (int) $file['error']);
}

// Limit file size to 5 MB
if ($file['size'] > 5 * 1024 * 1024) {
    exit('File exceeds the 5 MB limit.');
}

// Validate MIME type & extension
$allowedExtensions = [
    'pdf'  => 'application/pdf',
    'jpg'  => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'png'  => 'image/png',
    'webp' => 'image/webp',
];

$ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = $finfo->file($file['tmp_name']);

if (!isset($allowedExtensions[$ext]) || !in_array($mime, $allowedExtensions, true)) {
    exit('Only PDF, JPG, PNG, or WEBP files are allowed.');
}

/* ==========================================================================
   3. RECORD VERIFICATION & FILE STORAGE
   ========================================================================== */
$uploadDir = __DIR__ . '/../uploads';
if (!is_dir($uploadDir)) {
    mkdir($uploadDir, 0755, true);
}

// Fetch existing file (if any) so we can replace it cleanly
$oldStmt = $pdo->prepare("SELECT proof_file FROM attendance WHERE id = :id AND status = 'Excused'");
$oldStmt->execute([':id' => $attendanceId]);
$existing = $oldStmt->fetch();

if (!$existing) {
    exit('Excused attendance record not found.');
}

$newFileName = 'excuse_' . $attendanceId . '_' . bin2hex(random_bytes(6)) . '.' . $ext;
$destination = $uploadDir . '/' . $newFileName;

if (!move_uploaded_file($file['tmp_name'], $destination)) {
    exit('Could not save uploaded file.');
}

// Remove old file if replacing
if (!empty($existing['proof_file'])) {
    $oldPath = $uploadDir . '/' . basename($existing['proof_file']);
    if (is_file($oldPath)) {
        unlink($oldPath);
    }
}

/* ==========================================================================
   4. DATABASE UPDATE & REDIRECT
   ========================================================================== */
$updateStmt = $pdo->prepare("UPDATE attendance SET proof_file = :proof_file WHERE id = :id");
$updateStmt->execute([
    ':proof_file' => $newFileName,
    ':id'         => $attendanceId,
]);

header('Location: index.php?view=excused&uploaded=1');
exit;