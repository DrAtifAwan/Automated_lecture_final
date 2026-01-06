<?php
// public/faculty/profile.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control: only logged-in faculty
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'faculty') {
    header('Location: ../login.php');
    exit;
}

$uid = (int) $_SESSION['user_id'];
$errors = [];
$success = '';

// Fetch current user
$stmt = $pdo->prepare("SELECT id, name, faculty_code, student_id, email, department, designation FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $uid]);
$user = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    die('User not found.');
}

// Handle POST (profile update)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_profile'])) {
    $name = trim($_POST['name'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $faculty_code = trim($_POST['faculty_code'] ?? '');
    $department = trim($_POST['department'] ?? '');
    $designation = trim($_POST['designation'] ?? '');
    $newPass = $_POST['new_password'] ?? '';
    $confirmPass = $_POST['confirm_password'] ?? '';

    // Basic validation
    if ($name === '') $errors[] = 'Full name is required.';
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
    // faculty_code can be required for faculty; enforce if needed:
    if ($faculty_code === '') $errors[] = 'Faculty code is required.';

    // Password validation if provided
    $doPassword = false;
    if ($newPass !== '' || $confirmPass !== '') {
        if (strlen($newPass) < 8) $errors[] = 'New password must be at least 8 characters.';
        if ($newPass !== $confirmPass) $errors[] = 'New password and confirmation do not match.';
        $doPassword = empty($errors);
    }

if (empty($errors)) {
    if (!empty($faculty_code)) {
        $chk = $pdo->prepare("
            SELECT id 
            FROM users 
            WHERE (email = :email OR faculty_code = :fcode) 
              AND id <> :id 
            LIMIT 1
        ");
        $chk->execute([
            ':email' => $email,
            ':fcode' => $faculty_code,
            ':id'    => $uid
        ]);
    } else {
        $chk = $pdo->prepare("
            SELECT id 
            FROM users 
            WHERE email = :email 
              AND id <> :id 
            LIMIT 1
        ");
        $chk->execute([
            ':email' => $email,
            ':id'    => $uid
        ]);
    }

    if ($chk->fetch()) {
        $errors[] = 'Email or Faculty Code already used by another account.';
    }
}


    if (empty($errors)) {
        try {
            $pdo->beginTransaction();

            // Build update query dynamically to avoid overwriting password unless requested
            $fields = [
                'name' => $name,
                'email' => $email,
                'faculty_code' => $faculty_code !== '' ? $faculty_code : null,
                'department' => $department !== '' ? $department : null,
                'designation' => $designation !== '' ? $designation : null,
                'updated_at' => date('Y-m-d H:i:s')
            ];

            $setParts = [];
            $params = [];
            foreach ($fields as $k => $v) {
                $setParts[] = "`$k` = :$k";
                $params[":$k"] = $v;
            }

            // Password handling
            if ($doPassword) {
                $hash = password_hash($newPass, PASSWORD_BCRYPT);
                $setParts[] = "password = :password";
                $params[':password'] = $hash;
            }

            $params[':id'] = $uid;
            $sql = "UPDATE users SET " . implode(', ', $setParts) . " WHERE id = :id";
            $upd = $pdo->prepare($sql);
            $upd->execute($params);

            $pdo->commit();
            $success = 'Profile updated successfully.';

            // Refresh $user for display
            $stmt = $pdo->prepare("SELECT id, name, faculty_code, student_id, email, department, designation FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $uid]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $pdo->rollBack();
            $errors[] = 'Update failed: ' . $e->getMessage();
        }
    }
}

// Escape helper
function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Edit Profile — Faculty</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f7f9fc; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .small-muted { color:#6c757d; }
    .card { border-radius:10px; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <span class="me-3"><?php echo e($user['name']); ?></span>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4>Edit Profile</h4>
      <div>
        <a href="index.php" class="btn btn-secondary btn-sm me-2"><i class="fas fa-arrow-left me-1"></i> Dashboard</a>
      </div>
    </div>

    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo e($success); ?></div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger">
        <ul class="mb-0">
          <?php foreach ($errors as $err) echo '<li>'.e($err).'</li>'; ?>
        </ul>
      </div>
    <?php endif; ?>

    <form method="post" class="card p-4">
      <div class="row g-3">
        <div class="col-md-6">
          <label class="form-label">Full name</label>
          <input type="text" name="name" class="form-control" required value="<?php echo e($user['name']); ?>">
        </div>

        <div class="col-md-6">
          <label class="form-label">Email</label>
          <input type="email" name="email" class="form-control" required value="<?php echo e($user['email']); ?>">
        </div>

        <div class="col-md-6">
          <label class="form-label">Faculty Code</label>
          <input type="text" name="faculty_code" class="form-control" required value="<?php echo e($user['faculty_code']); ?>">
          <div class="small-muted mt-1">Institutional identifier (unique).</div>
        </div>

        <div class="col-md-6">
          <label class="form-label">Department</label>
          <input type="text" name="department" class="form-control" value="<?php echo e($user['department']); ?>">
        </div>

        <div class="col-md-6">
          <label class="form-label">Designation</label>
          <input type="text" name="designation" class="form-control" value="<?php echo e($user['designation']); ?>">
        </div>

        <div class="col-12">
          <hr>
          <h6>Change password (optional)</h6>
        </div>

        <div class="col-md-6">
          <label class="form-label">New password</label>
          <input type="password" name="new_password" class="form-control" placeholder="Leave blank to keep current password">
          <div class="small-muted mt-1">Minimum 8 characters.</div>
        </div>

        <div class="col-md-6">
          <label class="form-label">Confirm new password</label>
          <input type="password" name="confirm_password" class="form-control" placeholder="Repeat new password">
        </div>

        <div class="col-12 text-end">
          <button type="submit" name="save_profile" class="btn btn-primary">Save changes</button>
        </div>
      </div>
    </form>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
