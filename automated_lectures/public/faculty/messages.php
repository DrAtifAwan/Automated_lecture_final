<?php
// public/faculty/messages.php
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

// Ensure messages table exists (helpful on fresh DBs). This is a safe, no-op if table exists.
$pdo->exec("
CREATE TABLE IF NOT EXISTS messages (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT DEFAULT NULL,
  type VARCHAR(64) DEFAULT 'info',
  title VARCHAR(255) NOT NULL,
  body TEXT NOT NULL,
  status ENUM('unread','read') NOT NULL DEFAULT 'unread',
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  read_at DATETIME DEFAULT NULL,
  meta JSON DEFAULT NULL,
  INDEX (user_id),
  INDEX (status),
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// Actions: mark read/unread, delete, view
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // CSRF simple token could be added later
    if (isset($_POST['action']) && isset($_POST['ids']) && is_array($_POST['ids'])) {
        $ids = array_map('intval', $_POST['ids']);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        if ($_POST['action'] === 'mark_read') {
            $sql = "UPDATE messages SET status = 'read', read_at = NOW() WHERE id IN ($placeholders) AND user_id = ?";
            $params = array_merge($ids, [$uid]);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $success = 'Selected messages marked as read.';
        } elseif ($_POST['action'] === 'mark_unread') {
            $sql = "UPDATE messages SET status = 'unread', read_at = NULL WHERE id IN ($placeholders) AND user_id = ?";
            $params = array_merge($ids, [$uid]);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $success = 'Selected messages marked as unread.';
        } elseif ($_POST['action'] === 'delete') {
            $sql = "DELETE FROM messages WHERE id IN ($placeholders) AND user_id = ?";
            $params = array_merge($ids, [$uid]);
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $success = 'Selected messages deleted.';
        }
    }

    // Single-message view mark (AJAX or form). Treat as read on view.
    if (isset($_POST['view_id'])) {
        $viewId = (int) $_POST['view_id'];
        $upd = $pdo->prepare("UPDATE messages SET status = 'read', read_at = NOW() WHERE id = :id AND user_id = :uid");
        $upd->execute([':id' => $viewId, ':uid' => $uid]);
        // redirect to GET view to show content
        header('Location: messages.php?show=' . $viewId);
        exit;
    }
}

// Pagination / filter
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 15;
$offset = ($page - 1) * $perPage;
$filter = $_GET['filter'] ?? 'all'; // all, unread, read, system
$where = "WHERE user_id = :uid";
$params = [':uid' => $uid];
if ($filter === 'unread') {
    $where .= " AND status = 'unread'";
} elseif ($filter === 'read') {
    $where .= " AND status = 'read'";
} elseif ($filter === 'system') {
    $where .= " AND user_id IS NULL"; // system-wide messages (if used)
    unset($params[':uid']);
}

// Count total
$countSql = "SELECT COUNT(*) FROM messages $where";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

// Fetch messages
$listSql = "SELECT id, type, title, LEFT(body, 400) AS snippet, status, created_at, read_at
            FROM messages
            $where
            ORDER BY status = 'unread' DESC, created_at DESC
            LIMIT :limit OFFSET :offset";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) $listStmt->bindValue($k, $v);
$listStmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$listStmt->execute();
$messages = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// Unread count
$cntStmt = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE user_id = :uid AND status = 'unread'");
$cntStmt->execute([':uid' => $uid]);
$unreadCount = (int)$cntStmt->fetchColumn();

// Show single message content if requested
$show = isset($_GET['show']) ? (int)$_GET['show'] : 0;
$fullMessage = null;
if ($show > 0) {
    $mStmt = $pdo->prepare("SELECT id, type, title, body, status, created_at, read_at, meta FROM messages WHERE id = :id AND user_id = :uid LIMIT 1");
    $mStmt->execute([':id' => $show, ':uid' => $uid]);
    $fullMessage = $mStmt->fetch(PDO::FETCH_ASSOC);
    if ($fullMessage && $fullMessage['status'] === 'unread') {
        $u = $pdo->prepare("UPDATE messages SET status = 'read', read_at = NOW() WHERE id = :id AND user_id = :uid");
        $u->execute([':id' => $show, ':uid' => $uid]);
        // refresh unread count
        $cntStmt->execute([':uid' => $uid]);
        $unreadCount = (int)$cntStmt->fetchColumn();
    }
}

// Helper escape
function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Messages — Faculty</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f7f9fc; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .unread { background:#eef5ff; }
    .small-muted { color:#6c757d; font-size:.9rem; }
    .msg-list { max-height:520px; overflow:auto; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <a href="index.php" class="btn btn-outline-secondary btn-sm me-2">Dashboard</a>
        <span class="badge bg-danger me-2"><?php echo $unreadCount; ?> unread</span>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm">Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="row g-3">
      <div class="col-lg-4">
        <div class="card p-3 mb-3">
          <h5 class="mb-2">Inbox</h5>
          <div class="d-flex gap-2 mb-2">
            <form method="get" class="d-flex w-100" style="gap:8px;">
              <select name="filter" class="form-select form-select-sm" onchange="this.form.submit()">
                <option value="all"<?php if($filter==='all') echo ' selected'; ?>>All</option>
                <option value="unread"<?php if($filter==='unread') echo ' selected'; ?>>Unread</option>
                <option value="read"<?php if($filter==='read') echo ' selected'; ?>>Read</option>
              </select>
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="selectAll()">Select</button>
            </form>
          </div>

          <form id="bulkForm" method="post">
            <input type="hidden" name="action" value="">
            <div class="msg-list">
              <?php if (empty($messages)): ?>
                <div class="small-muted">No messages found.</div>
              <?php else: foreach ($messages as $m): ?>
                <div class="card mb-2 <?php echo $m['status'] === 'unread' ? 'unread' : ''; ?>">
                  <div class="card-body p-2">
                    <div class="d-flex align-items-start">
                      <div class="form-check me-2">
                        <input class="form-check-input msg-checkbox" type="checkbox" name="ids[]" value="<?php echo (int)$m['id']; ?>">
                      </div>
                      <div class="flex-grow-1">
                        <div class="d-flex justify-content-between">
                          <div>
                            <a href="messages.php?show=<?php echo (int)$m['id']; ?>" class="stretched-link text-decoration-none">
                              <strong><?php echo e($m['title']); ?></strong>
                            </a>
                            <div class="small-muted"><?php echo e($m['snippet']); ?><?php if (strlen($m['snippet'])>=400) echo '...'; ?></div>
                          </div>
                          <div class="text-end small-muted">
                            <?php echo date('d M H:i', strtotime($m['created_at'])); ?><br>
                            <?php if ($m['status'] === 'unread'): ?><span class="badge bg-primary">unread</span><?php else: ?><span class="badge bg-secondary">read</span><?php endif; ?>
                          </div>
                        </div>
                      </div>
                    </div>
                  </div>
                </div>
              <?php endforeach; endif; ?>
            </div>

            <div class="d-flex gap-2 mt-2">
              <button type="button" class="btn btn-sm btn-outline-primary" onclick="submitBulk('mark_read')">Mark read</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" onclick="submitBulk('mark_unread')">Mark unread</button>
              <button type="button" class="btn btn-sm btn-outline-danger" onclick="if(confirm('Delete selected messages?')) submitBulk('delete')">Delete</button>
            </div>
          </form>

          <div class="mt-3 small-muted">
            Page <?php echo $page; ?> of <?php echo $pages; ?>
            <?php if ($page > 1): ?><a href="?page=<?php echo $page-1; ?>&filter=<?php echo e($filter); ?>">Prev</a><?php endif; ?>
            <?php if ($page < $pages): ?><a href="?page=<?php echo $page+1; ?>&filter=<?php echo e($filter); ?>">Next</a><?php endif; ?>
          </div>
        </div>
      </div>

      <div class="col-lg-8">
        <div class="card p-3">
          <?php if ($fullMessage): ?>
            <h5><?php echo e($fullMessage['title']); ?></h5>
            <div class="small-muted mb-2"><?php echo date('d M Y H:i', strtotime($fullMessage['created_at'])); ?><?php if ($fullMessage['status'] === 'unread') echo ' · <span class="badge bg-primary">unread</span>'; ?></div>
            <div class="mb-3"><?php echo nl2br(e($fullMessage['body'])); ?></div>
            <div class="d-flex gap-2">
              <form method="post" style="display:inline;">
                <input type="hidden" name="view_id" value="<?php echo (int)$fullMessage['id']; ?>">
                <button type="submit" class="btn btn-sm btn-outline-primary">Mark read</button>
              </form>
              <a href="messages.php" class="btn btn-sm btn-outline-secondary">Back to inbox</a>
            </div>
          <?php else: ?>
            <h5>Welcome to Messages</h5>
            <div class="small-muted">Select a message from the left to read its full content. System messages, scheduler run results, and admin notices appear here.</div>
          <?php endif; ?>
        </div>

        <?php if ($success): ?><div class="alert alert-success mt-3"><?php echo e($success); ?></div><?php endif; ?>
        <?php if (!empty($errors)): ?><div class="alert alert-danger mt-3"><ul class="mb-0"><?php foreach($errors as $er) echo '<li>'.e($er).'</li>'; ?></ul></div><?php endif; ?>
      </div>
    </div>
  </div>

<script>
  function submitBulk(action) {
    const form = document.getElementById('bulkForm');
    const actionInput = form.querySelector('input[name="action"]');
    // ensure at least one checkbox selected
    const checked = document.querySelectorAll('.msg-checkbox:checked');
    if (checked.length === 0) { alert('Select at least one message.'); return; }
    actionInput.value = action;
    form.submit();
  }

  function selectAll() {
    document.querySelectorAll('.msg-checkbox').forEach(cb => cb.checked = true);
  }
</script>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
