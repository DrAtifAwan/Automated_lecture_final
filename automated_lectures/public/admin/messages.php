<?php
// public/admin/messages.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$errors = [];
$success = '';

// Ensure messages table exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  type VARCHAR(64) DEFAULT 'notice',
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status ENUM('pending','sent','draft') DEFAULT 'pending',
  created_by INT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  sent_at DATETIME DEFAULT NULL,
  INDEX (user_id),
  INDEX (status),
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// Ensure audit_log exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(128) NOT NULL,
  context JSON NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
function audit($pdo, $actorId, $action, $context = []) {
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
    $ins->execute([':uid'=>$actorId, ':action'=>$action, ':context'=>json_encode($context, JSON_UNESCAPED_UNICODE), ':ip'=>$_SERVER['REMOTE_ADDR'] ?? null]);
}

// Handle sending
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $mode = $_POST['mode'] ?? 'single'; // single, role, broadcast
    $user_id = !empty($_POST['user_id']) ? (int)$_POST['user_id'] : null;
    $role = $_POST['role'] ?? '';
    $type = $_POST['type'] ?? 'notice';
    $title = trim($_POST['title'] ?? '');
    $body = trim($_POST['body'] ?? '');

    if ($title === '' || $body === '') $errors[] = 'Title and body are required.';

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            $insertStmt = $pdo->prepare("INSERT INTO messages (user_id, type, title, body, status, created_by, created_at) VALUES (:uid, :type, :title, :body, :status, :cb, NOW())");

            if ($mode === 'single' && $user_id) {
                $insertStmt->execute([':uid'=>$user_id, ':type'=>$type, ':title'=>$title, ':body'=>$body, ':status'=>'sent', ':cb'=>$adminId]);
                audit($pdo, $adminId, 'message_sent_single', ['to'=>$user_id, 'title'=>$title]);
                $success = 'Message sent to user '.$user_id;
            } elseif ($mode === 'role' && $role) {
                $stmt = $pdo->prepare("SELECT id FROM users WHERE role = :role");
                $stmt->execute([':role'=>$role]);
                $count = 0;
                while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $insertStmt->execute([':uid'=>$u['id'], ':type'=>$type, ':title'=>$title, ':body'=>$body, ':status'=>'sent', ':cb'=>$adminId]);
                    $count++;
                }
                audit($pdo, $adminId, 'message_sent_role', ['role'=>$role, 'count'=>$count, 'title'=>$title]);
                $success = "Message sent to {$count} user(s) in role {$role}.";
            } elseif ($mode === 'broadcast') {
                $stmt = $pdo->query("SELECT id FROM users");
                $count = 0;
                while ($u = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $insertStmt->execute([':uid'=>$u['id'], ':type'=>$type, ':title'=>$title, ':body'=>$body, ':status'=>'sent', ':cb'=>$adminId]);
                    $count++;
                }
                audit($pdo, $adminId, 'message_broadcast', ['count'=>$count, 'title'=>$title]);
                $success = "Broadcast sent to {$count} users.";
            } else {
                $errors[] = 'Invalid send mode or missing parameters.';
            }
            $pdo->commit();
        } catch (Exception $ex) {
            $pdo->rollBack();
            $errors[] = 'DB error: '.$ex->getMessage();
        }
    }
}

// fetch recent messages
$msgStmt = $pdo->prepare("SELECT m.*, u.name AS recipient_name, u.email AS recipient_email, cb.name AS creator_name
                          FROM messages m
                          LEFT JOIN users u ON u.id = m.user_id
                          LEFT JOIN users cb ON cb.id = m.created_by
                          ORDER BY m.created_at DESC LIMIT 200");
$msgStmt->execute();
$messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);

// fetch roles for role send
$roles = ['admin','coordinator','faculty','student'];
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Messages — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>.mono{font-family:monospace}</style>
</head>
<body>
<nav class="navbar navbar-light bg-white shadow-sm mb-3">
  <div class="container">
    <a class="navbar-brand" href="index.php">Admin Console</a>
    <div>
      <a class="btn btn-outline-secondary btn-sm" href="index.php">Dashboard</a>
      <a class="btn btn-outline-secondary btn-sm" href="messages.php">Messages</a>
      <a class="btn btn-outline-secondary btn-sm" href="../logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container">
  <?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
  <?php if (!empty($errors)): ?><div class="alert alert-danger"><?php foreach($errors as $er) echo '<div>'.e($er).'</div>'; ?></div><?php endif; ?>

  <div class="card p-3 mb-3">
    <h5>Compose Message</h5>
    <form method="post" class="row g-2">
      <div class="col-12">
        <label class="form-label small mb-1">Mode</label>
        <select id="mode" name="mode" class="form-select form-select-sm" onchange="toggleMode()">
          <option value="single">Single user</option>
          <option value="role">By role</option>
          <option value="broadcast">Broadcast</option>
        </select>
      </div>

      <div class="col-4" id="singleUserBlock">
        <label class="form-label small mb-1">User id</label>
        <input type="number" name="user_id" class="form-control form-control-sm" placeholder="User id">
      </div>

      <div class="col-4 d-none" id="roleBlock">
        <label class="form-label small mb-1">Role</label>
        <select name="role" class="form-select form-select-sm">
          <?php foreach ($roles as $r): ?><option value="<?php echo e($r); ?>"><?php echo e(ucfirst($r)); ?></option><?php endforeach; ?>
        </select>
      </div>

      <div class="col-12">
        <label class="form-label small mb-1">Type</label>
        <input name="type" class="form-control form-control-sm" value="notice">
      </div>

      <div class="col-12">
        <label class="form-label small mb-1">Title</label>
        <input name="title" class="form-control form-control-sm" required>
      </div>

      <div class="col-12">
        <label class="form-label small mb-1">Body</label>
        <textarea name="body" class="form-control form-control-sm" rows="6" required></textarea>
      </div>

      <div class="col-12 text-end">
        <button class="btn btn-sm btn-primary" type="submit">Send</button>
      </div>
    </form>
  </div>

  <div class="card p-3 mb-3">
    <h5>Recent messages (latest 200)</h5>
    <div style="max-height:420px; overflow:auto;">
      <table class="table table-sm">
        <thead><tr><th>ID</th><th>To</th><th>Type</th><th>Title</th><th>Status</th><th>Created</th><th>By</th></tr></thead>
        <tbody>
          <?php if (empty($messages)): ?><tr><td colspan="7" class="small-muted">No messages</td></tr><?php else: foreach ($messages as $m): ?>
            <tr>
              <td class="mono"><?php echo e($m['id']); ?></td>
              <td><?php echo e($m['recipient_name'] ?? 'User '.$m['user_id']); ?><div class="mono small"><?php echo e($m['recipient_email'] ?? ''); ?></div></td>
              <td><?php echo e($m['type']); ?></td>
              <td><?php echo e($m['title']); ?></td>
              <td><?php echo e($m['status']); ?></td>
              <td><?php echo e($m['created_at']); ?></td>
              <td><?php echo e($m['creator_name'] ?? $m['created_by']); ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<script>
function toggleMode(){
  var mode = document.getElementById('mode').value;
  document.getElementById('singleUserBlock').classList.toggle('d-none', mode !== 'single');
  document.getElementById('roleBlock').classList.toggle('d-none', mode !== 'role');
}
toggleMode();
</script>
</body>
</html>
