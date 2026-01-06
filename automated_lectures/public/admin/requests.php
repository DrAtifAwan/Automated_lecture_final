<?php
// public/admin/requests.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$errors = [];
$success = '';

// Ensure requests table exists minimally (no-op if already present)
$pdo->exec("
CREATE TABLE IF NOT EXISTS requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  type VARCHAR(64) NOT NULL,
  payload JSON NULL,
  status ENUM('pending','approved','rejected') DEFAULT 'pending',
  reviewer_comment TEXT DEFAULT NULL,
  reviewed_by INT DEFAULT NULL,
  reviewed_at DATETIME DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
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
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
function audit($pdo, $actorId, $action, $context = []) {
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
    $ins->execute([':uid'=>$actorId, ':action'=>$action, ':context'=>json_encode($context, JSON_UNESCAPED_UNICODE), ':ip'=>$_SERVER['REMOTE_ADDR'] ?? null]);
}

// Handle actions: approve / reject / bulk actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';
    $reqId = !empty($_POST['request_id']) ? (int)$_POST['request_id'] : 0;
    $comment = trim($_POST['reviewer_comment'] ?? '');

    if (!in_array($act, ['approve','reject','bulk_approve','bulk_reject'])) {
        $errors[] = 'Invalid action.';
    } else {
        if (in_array($act, ['approve','reject']) && !$reqId) $errors[] = 'Missing request id.';
        if (empty($errors)) {
            if ($act === 'approve' || $act === 'reject') {
                $newStatus = $act === 'approve' ? 'approved' : 'rejected';
                $upd = $pdo->prepare("UPDATE requests SET status = :st, reviewer_comment = :c, reviewed_by = :rb, reviewed_at = NOW() WHERE id = :id");
                $upd->execute([':st'=>$newStatus, ':c'=>$comment ?: null, ':rb'=>$adminId, ':id'=>$reqId]);
                $success = "Request {$reqId} marked {$newStatus}.";
                audit($pdo, $adminId, 'request_reviewed', ['request_id'=>$reqId, 'status'=>$newStatus, 'comment'=>$comment]);
            } elseif ($act === 'bulk_approve' || $act === 'bulk_reject') {
                $ids = $_POST['ids'] ?? [];
                if (!is_array($ids) || empty($ids)) $errors[] = 'No requests selected for bulk action.';
                else {
                    $newStatus = $act === 'bulk_approve' ? 'approved' : 'rejected';
                    $in = implode(',', array_map('intval', $ids));
                    $upd = $pdo->prepare("UPDATE requests SET status = :st, reviewer_comment = :c, reviewed_by = :rb, reviewed_at = NOW() WHERE id IN ($in)");
                    $upd->execute([':st'=>$newStatus, ':c'=>$comment ?: null, ':rb'=>$adminId]);
                    $success = "Bulk updated " . count($ids) . " request(s) to {$newStatus}.";
                    audit($pdo, $adminId, 'requests_bulk_reviewed', ['ids'=>$ids, 'status'=>$newStatus, 'comment'=>$comment]);
                }
            }
        }
    }
}

// Pagination & filters
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page-1)*$perPage;
$qStatus = $_GET['status'] ?? '';
$qType = trim($_GET['type'] ?? '');
$qUser = trim($_GET['user'] ?? '');

$where = 'WHERE 1=1';
$params = [];
if ($qStatus) { $where .= " AND status = :status"; $params[':status'] = $qStatus; }
if ($qType) { $where .= " AND type LIKE :type"; $params[':type'] = '%'.$qType.'%'; }
if ($qUser) { $where .= " AND user_id = :uid"; $params[':uid'] = (ctype_digit($qUser) ? (int)$qUser : 0); }

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM requests $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total/$perPage));

$listSql = "SELECT r.*, u.name AS user_name, u.email AS user_email 
            FROM requests r LEFT JOIN users u ON u.id = r.user_id
            $where ORDER BY r.created_at DESC LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($listSql);
foreach ($params as $k=>$v) $stmt->bindValue($k,$v);
$stmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->execute();
$requests = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Requests — Admin</title>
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
      <a class="btn btn-outline-secondary btn-sm" href="requests.php">Requests</a>
      <a class="btn btn-outline-secondary btn-sm" href="../logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container">
  <?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
  <?php if (!empty($errors)): ?><div class="alert alert-danger"><?php foreach($errors as $er) echo '<div>'.e($er).'</div>'; ?></div><?php endif; ?>

  <div class="card mb-3 p-3">
    <form method="get" class="row g-2">
      <div class="col-auto">
        <select name="status" class="form-select form-select-sm">
          <option value="">Any status</option>
          <option value="pending"<?php if($qStatus==='pending') echo ' selected'; ?>>Pending</option>
          <option value="approved"<?php if($qStatus==='approved') echo ' selected'; ?>>Approved</option>
          <option value="rejected"<?php if($qStatus==='rejected') echo ' selected'; ?>>Rejected</option>
        </select>
      </div>
      <div class="col-auto"><input name="type" class="form-control form-control-sm" placeholder="Type" value="<?php echo e($qType); ?>"></div>
      <div class="col-auto"><input name="user" class="form-control form-control-sm" placeholder="User id" value="<?php echo e($qUser); ?>"></div>
      <div class="col-auto"><button class="btn btn-sm btn-primary" type="submit">Filter</button></div>
      <div class="col-auto ms-auto"><a class="btn btn-sm btn-outline-secondary" href="requests.php">Reset</a></div>
    </form>
  </div>

  <form method="post" onsubmit="return confirm('Proceed with bulk action?');">
    <input type="hidden" name="act" value="">
    <div class="card p-2 mb-3">
      <div class="d-flex mb-2">
        <div><button type="button" class="btn btn-sm btn-outline-success me-2" onclick="bulkAction('bulk_approve')">Bulk Approve</button></div>
        <div><button type="button" class="btn btn-sm btn-outline-danger me-2" onclick="bulkAction('bulk_reject')">Bulk Reject</button></div>
        <div class="ms-auto small-muted">Total requests: <?php echo $total; ?> — Page <?php echo $page; ?> / <?php echo $pages; ?></div>
      </div>

      <table class="table table-sm">
        <thead>
          <tr><th style="width:40px"><input id="chkAll" type="checkbox" onclick="toggleAll(this)"></th>
          <th>ID</th><th>Type</th><th>User</th><th>Payload</th><th>Status</th><th>Created</th><th>Reviewed</th><th></th></tr>
        </thead>
        <tbody>
          <?php if (empty($requests)): ?>
            <tr><td colspan="9" class="small-muted">No requests found.</td></tr>
          <?php else: foreach ($requests as $r): ?>
            <tr>
              <td><input type="checkbox" name="ids[]" value="<?php echo (int)$r['id']; ?>"></td>
              <td class="mono"><?php echo (int)$r['id']; ?></td>
              <td><?php echo e($r['type']); ?></td>
              <td><?php echo e($r['user_name'] ?? 'User '.$r['user_id']); ?> <div class="mono"><?php echo e($r['user_email'] ?? ''); ?></div></td>
              <td style="max-width:320px">
                <div class="small pre" style="white-space:nowrap; overflow:auto;"><?php echo e(json_encode(json_decode($r['payload'] ?? '{}'), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)); ?></div>
              </td>
              <td><strong><?php echo e($r['status']); ?></strong></td>
              <td><?php echo e($r['created_at']); ?></td>
              <td><?php echo $r['reviewed_at'] ? e($r['reviewed_at'].' by '.$r['reviewed_by']) : '-'; ?></td>
              <td>
                <?php if ($r['status'] === 'pending'): ?>
                  <button type="button" class="btn btn-sm btn-success" onclick="openReview(<?php echo (int)$r['id']; ?>,'approve')">Approve</button>
                  <button type="button" class="btn btn-sm btn-danger" onclick="openReview(<?php echo (int)$r['id']; ?>,'reject')">Reject</button>
                <?php else: ?>
                  <span class="small-muted">Reviewed</span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>

      <div class="d-flex align-items-center">
        <div class="me-2">
          <select id="bulkCommentMode" class="form-select form-select-sm" style="width:220px;">
            <option value="">Optional reviewer comment (applies to bulk action)</option>
            <option value="ok">Approved automatically</option>
          </select>
        </div>
        <textarea id="bulkComment" class="form-control form-control-sm" placeholder="Reviewer comment (optional)" style="min-height:40px;"></textarea>
        <input type="hidden" name="reviewer_comment" id="hiddenBulkComment" value="">
      </div>

    </div>
  </form>

  <nav>
    <ul class="pagination">
      <?php for ($p=1;$p<=$pages;$p++): ?>
        <li class="page-item <?php if($p==$page) echo 'active'; ?>"><a class="page-link" href="?page=<?php echo $p; ?>&status=<?php echo e($qStatus); ?>&type=<?php echo urlencode($qType); ?>&user=<?php echo e($qUser); ?>"><?php echo $p; ?></a></li>
      <?php endfor; ?>
    </ul>
  </nav>
</div>

<!-- Review modal -->
<div class="modal" tabindex="-1" id="reviewModal">
  <div class="modal-dialog">
    <form method="post" id="reviewForm" class="modal-content">
      <input type="hidden" name="act" id="reviewAct" value="">
      <input type="hidden" name="request_id" id="reviewRequestId" value="">
      <div class="modal-header"><h5 class="modal-title">Review request</h5></div>
      <div class="modal-body">
        <div class="mb-2"><label class="form-label">Reviewer comment</label><textarea name="reviewer_comment" id="reviewComment" class="form-control form-control-sm" rows="4"></textarea></div>
        <div class="small-muted">Approving will set status to approved; rejecting will set status to rejected.</div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary btn-sm" onclick="closeModal()">Cancel</button>
        <button type="submit" class="btn btn-primary btn-sm" id="reviewSubmit">Submit</button>
      </div>
    </form>
  </div>
</div>

<script>
// helpers
function e(s){ return s; }
function openReview(id, act){
  document.getElementById('reviewAct').value = act;
  document.getElementById('reviewRequestId').value = id;
  document.getElementById('reviewComment').value = '';
  document.getElementById('reviewModal').style.display = 'block';
}
function closeModal(){ document.getElementById('reviewModal').style.display = 'none'; }
function bulkAction(act){
  var f = document.forms[0];
  var ids = Array.from(document.querySelectorAll('input[name="ids[]"]:checked')).map(x=>x.value);
  if (ids.length === 0){ alert('Select requests first'); return; }
  if (!confirm('Proceed with bulk action on '+ids.length+' request(s)?')) return;
  document.querySelector('input[name="act"]').value = act;
  document.getElementById('hiddenBulkComment').value = document.getElementById('bulkComment').value;
  f.submit();
}
function toggleAll(chk){
  document.querySelectorAll('input[name="ids[]"]').forEach(function(cb){ cb.checked = chk.checked; });
}
</script>
</body>
</html>
