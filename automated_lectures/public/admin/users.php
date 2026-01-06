<?php
// public/admin/users.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control: only admin
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int) $_SESSION['user_id'];
$errors = [];
$success = '';

// Ensure audit_log exists (no-op if exists)
$pdo->exec("
CREATE TABLE IF NOT EXISTS audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(128) NOT NULL,
  context JSON NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// Helpers
function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
function audit($pdo, $actorId, $action, $context = []) {
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
    $ins->execute([
        ':uid' => $actorId,
        ':action' => $action,
        ':context' => json_encode($context, JSON_UNESCAPED_UNICODE),
        ':ip' => $_SERVER['REMOTE_ADDR'] ?? null
    ]);
}

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Create or update user (save_user)
    if ($action === 'save_user') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        $name = trim($_POST['name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $faculty_code = trim($_POST['faculty_code'] ?? '') ?: null;
        $department = trim($_POST['department'] ?? '') ?: null;
        $designation = trim($_POST['designation'] ?? '') ?: null;
        $role = $_POST['role'] ?? 'student';
        // Only admin can set admin role (current session is admin, but keep check for clarity)
        if ($role === 'admin' && ($_SESSION['role'] ?? '') !== 'admin') {
            $role = 'student';
        }
        $newPassword = trim($_POST['new_password'] ?? '');

        // Validation
        if ($name === '') $errors[] = 'Name is required.';
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'A valid email is required.';
        if ($faculty_code === '') $faculty_code = null;

        // Unique checks
        if (empty($errors)) {
            $sql = "SELECT id FROM users WHERE email = :email";
            $params = [':email' => $email];
            if ($id) { $sql .= " AND id <> :id"; $params[':id'] = $id; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'Email is already used by another account.';
        }
        if (empty($errors) && $faculty_code) {
            $sql = "SELECT id FROM users WHERE faculty_code = :fcode";
            $params = [':fcode' => $faculty_code];
            if ($id) { $sql .= " AND id <> :id"; $params[':id'] = $id; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'Faculty code is already used by another account.';
        }

        if (empty($errors)) {
            if ($id) {
                // Update existing user
                $updSql = "UPDATE users SET name = :name, email = :email, faculty_code = :faculty_code, department = :department, designation = :designation, role = :role, updated_at = NOW() WHERE id = :id";
                $upd = $pdo->prepare($updSql);
                $upd->execute([
                    ':name' => $name,
                    ':email' => $email,
                    ':faculty_code' => $faculty_code,
                    ':department' => $department,
                    ':designation' => $designation,
                    ':role' => $role,
                    ':id' => $id
                ]);

                // Change password if provided
                if ($newPassword !== '') {
                    if (strlen($newPassword) < 8) {
                        $errors[] = 'New password must be at least 8 characters.';
                    } else {
                        $hash = password_hash($newPassword, PASSWORD_BCRYPT);
                        $pstmt = $pdo->prepare("UPDATE users SET password = :p, updated_at = NOW() WHERE id = :id");
                        $pstmt->execute([':p' => $hash, ':id' => $id]);
                        audit($pdo, $adminId, 'user_password_changed', ['target_id' => $id]);
                    }
                }

                $success = 'User updated successfully.';
                audit($pdo, $adminId, 'user_updated', ['target_id' => $id, 'role' => $role]);
            } else {
                // Create user with temporary password
                $tempPassword = bin2hex(random_bytes(6)); // 12 hex chars
                $hash = password_hash($tempPassword, PASSWORD_BCRYPT);
                $insSql = "INSERT INTO users (name, email, password, faculty_code, department, designation, role, is_active, created_at) VALUES (:name, :email, :password, :faculty_code, :department, :designation, :role, 1, NOW())";
                $ins = $pdo->prepare($insSql);
                $ins->execute([
                    ':name' => $name,
                    ':email' => $email,
                    ':password' => $hash,
                    ':faculty_code' => $faculty_code,
                    ':department' => $department,
                    ':designation' => $designation,
                    ':role' => $role
                ]);
                $newId = (int)$pdo->lastInsertId();
                $success = 'User created successfully. Temporary password: ' . $tempPassword;
                audit($pdo, $adminId, 'user_created', ['target_id' => $newId, 'role' => $role]);
                // In production: email invite rather than echoing temp password
            }
        }
    }

    // Toggle active/inactive
    if ($action === 'toggle_active' && !empty($_POST['uid'])) {
        $uid = (int)$_POST['uid'];
        if ($uid === $adminId) {
            $errors[] = 'You cannot disable your own admin account.';
        } else {
            // Toggle
            $stmt = $pdo->prepare("SELECT is_active FROM users WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $uid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $new = $row['is_active'] ? 0 : 1;
                $upd = $pdo->prepare("UPDATE users SET is_active = :v, updated_at = NOW() WHERE id = :id");
                $upd->execute([':v' => $new, ':id' => $uid]);
                $success = $new ? 'Account enabled.' : 'Account disabled.';
                audit($pdo, $adminId, 'user_toggled_active', ['target_id' => $uid, 'new' => $new]);
            } else {
                $errors[] = 'User not found.';
            }
        }
    }

    // Reset password: sets a new random password and returns it (show to admin)
    if ($action === 'reset_password' && !empty($_POST['uid'])) {
        $uid = (int)$_POST['uid'];
        if ($uid === $adminId) {
            $errors[] = 'You cannot reset your own password from here. Use profile change-password while logged in.';
        } else {
            $tempPassword = bin2hex(random_bytes(6));
            $hash = password_hash($tempPassword, PASSWORD_BCRYPT);
            $stmt = $pdo->prepare("UPDATE users SET password = :p, updated_at = NOW() WHERE id = :id");
            $stmt->execute([':p' => $hash, ':id' => $uid]);
            $success = 'Password reset. Temporary password: ' . $tempPassword;
            audit($pdo, $adminId, 'user_password_reset', ['target_id' => $uid]);
            // In production, send via secure channel
        }
    }

    // Delete user
    if ($action === 'delete_user' && !empty($_POST['uid'])) {
        $uid = (int)$_POST['uid'];
        if ($uid === $adminId) {
            $errors[] = 'You cannot delete your own admin account.';
        } else {
            // Optionally archive related data before delete
            $stmt = $pdo->prepare("DELETE FROM users WHERE id = :id");
            $stmt->execute([':id' => $uid]);
            $success = 'User deleted.';
            audit($pdo, $adminId, 'user_deleted', ['target_id' => $uid]);
        }
    }
}

// Pagination + search for listing
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;
$search = trim($_GET['q'] ?? '');

// Build where clause
$where = 'WHERE 1=1';
$params = [];
if ($search !== '') {
    $where .= " AND (name LIKE :q OR email LIKE :q OR faculty_code LIKE :q)";
    $params[':q'] = '%' . $search . '%';
}

// Count total
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM users $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

// Fetch users
$listSql = "SELECT id, name, email, role, faculty_code, department, designation, is_active, created_at FROM users $where ORDER BY created_at DESC LIMIT :limit OFFSET :offset";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) $listStmt->bindValue($k, $v);
$listStmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$listStmt->execute();
$users = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// If editing a user, load their data
$editUser = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT id, name, email, role, faculty_code, department, designation, is_active FROM users WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $eid]);
    $editUser = $stmt->fetch(PDO::FETCH_ASSOC);
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Manage Users — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f6f8fb; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .card { border-radius:10px; }
    .small-muted { color:#6c757d; }
    .mono { font-family:monospace; font-size:.9rem; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm mb-3">
    <div class="container">
      <a class="navbar-brand" href="index.php"><i class="fas fa-cog me-2"></i>Admin Console</a>
      <div>
        <a href="index.php" class="btn btn-outline-secondary btn-sm me-2">Dashboard</a>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm">Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-3">
    <?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
    <?php if (!empty($errors)): ?><div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $er) echo '<li>'.e($er).'</li>'; ?></ul></div><?php endif; ?>

    <div class="row g-3">
      <div class="col-lg-8">
        <div class="card p-3 mb-3">
          <div class="d-flex justify-content-between align-items-center mb-2">
            <h5 class="mb-0">Users</h5>
            <form method="get" class="d-flex" style="gap:8px;">
              <input type="text" name="q" class="form-control form-control-sm" placeholder="Search name, email, faculty code" value="<?php echo e($search); ?>">
              <button class="btn btn-sm btn-outline-primary" type="submit">Search</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th></th>
                  <th>Name</th>
                  <th>Email</th>
                  <th>Role</th>
                  <th>Faculty code</th>
                  <th>Dept</th>
                  <th>Active</th>
                  <th>Created</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($users)): ?>
                  <tr><td colspan="9" class="small-muted">No users found.</td></tr>
                <?php else: foreach ($users as $u): ?>
                  <tr>
                    <td class="mono"><?php echo e($u['id']); ?></td>
                    <td><?php echo e($u['name']); ?></td>
                    <td><?php echo e($u['email']); ?></td>
                    <td><?php echo e($u['role']); ?></td>
                    <td><?php echo e($u['faculty_code']); ?></td>
                    <td><?php echo e($u['department']); ?></td>
                    <td><?php echo $u['is_active'] ? '<span class="badge bg-success">active</span>' : '<span class="badge bg-secondary">inactive</span>'; ?></td>
                    <td><?php echo e(date('d M Y', strtotime($u['created_at']))); ?></td>
                    <td class="text-end">
                      <a href="?edit=<?php echo (int)$u['id']; ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                      <form method="post" style="display:inline;">
                        <input type="hidden" name="action" value="toggle_active">
                        <input type="hidden" name="uid" value="<?php echo (int)$u['id']; ?>">
                        <button class="btn btn-sm btn-outline-warning" type="submit"><?php echo $u['is_active'] ? 'Disable' : 'Enable'; ?></button>
                      </form>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Reset password for this user? A temporary password will be shown to you.');">
                        <input type="hidden" name="action" value="reset_password">
                        <input type="hidden" name="uid" value="<?php echo (int)$u['id']; ?>">
                        <button class="btn btn-sm btn-outline-info" type="submit">Reset PW</button>
                      </form>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Delete this user? This action cannot be undone.');">
                        <input type="hidden" name="action" value="delete_user">
                        <input type="hidden" name="uid" value="<?php echo (int)$u['id']; ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <div class="mt-2 small-muted">
            Page <?php echo $page; ?> of <?php echo $pages; ?>.
            <?php if ($page > 1): ?><a href="?page=<?php echo $page-1; ?>&q=<?php echo urlencode($search); ?>">Prev</a><?php endif; ?>
            <?php if ($page < $pages): ?><a href="?page=<?php echo $page+1; ?>&q=<?php echo urlencode($search); ?>">Next</a><?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-4">
        <div class="card p-3 mb-3">
          <h5 class="mb-2"><?php echo $editUser ? 'Edit user' : 'Create user'; ?></h5>
          <form method="post">
            <input type="hidden" name="action" value="save_user">
            <?php if ($editUser): ?>
              <input type="hidden" name="id" value="<?php echo (int)$editUser['id']; ?>">
            <?php endif; ?>

            <div class="mb-2">
              <label class="form-label">Full name</label>
              <input type="text" name="name" class="form-control form-control-sm" required value="<?php echo e($editUser['name'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Email</label>
              <input type="email" name="email" class="form-control form-control-sm" required value="<?php echo e($editUser['email'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Faculty Code</label>
              <input type="text" name="faculty_code" class="form-control form-control-sm" value="<?php echo e($editUser['faculty_code'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Department</label>
              <input type="text" name="department" class="form-control form-control-sm" value="<?php echo e($editUser['department'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Designation</label>
              <input type="text" name="designation" class="form-control form-control-sm" value="<?php echo e($editUser['designation'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Role</label>
              <select name="role" class="form-select form-select-sm">
                <option value="student"<?php if (($editUser['role'] ?? '') === 'student') echo ' selected'; ?>>Student</option>
                <option value="faculty"<?php if (($editUser['role'] ?? '') === 'faculty') echo ' selected'; ?>>Faculty</option>
                <option value="coordinator"<?php if (($editUser['role'] ?? '') === 'coordinator') echo ' selected'; ?>>Class Coordinator</option>
                <option value="admin"<?php if (($editUser['role'] ?? '') === 'admin') echo ' selected'; ?>>Admin</option>
              </select>
              <div class="small-muted mt-1">Only signed-in admins can assign the Admin role. Be careful when granting admin rights.</div>
            </div>

            <div class="mb-2">
              <label class="form-label">Change password (optional)</label>
              <input type="password" name="new_password" class="form-control form-control-sm" placeholder="Leave blank to keep current password">
              <div class="small-muted mt-1">Minimum 8 characters. If set, this updates user password immediately.</div>
            </div>

            <div class="text-end">
              <button class="btn btn-sm btn-primary" type="submit"><?php echo $editUser ? 'Save changes' : 'Create user'; ?></button>
              <?php if ($editUser): ?><a href="users.php" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
            </div>
          </form>
        </div>

        <div class="card p-3">
          <h6>Notes</h6>
          <ul class="small-muted mb-0">
            <li>When creating a user a temporary password is generated. Communicate it to the user securely or send an invite link in production.</li>
            <li>Admins cannot disable or delete their own account from this UI.</li>
            <li>Passwords are hashed using bcrypt before storing in the database.</li>
            <li>All create/update/reset/delete actions are recorded in audit_log for traceability.</li>
          </ul>
        </div>

      </div>
    </div>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>