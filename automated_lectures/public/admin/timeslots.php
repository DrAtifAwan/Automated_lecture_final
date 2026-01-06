<?php
// public/admin/timeslots.php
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

// Ensure timeslot table exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS timeslot (
  id INT AUTO_INCREMENT PRIMARY KEY,
  day VARCHAR(16) NOT NULL,
  start_time TIME NOT NULL,
  end_time TIME NOT NULL,
  label VARCHAR(128) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT NULL,
  UNIQUE KEY uniq_day_time (day, start_time, end_time)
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

// Normalize time input (HH:MM or HH:MM:SS) to HH:MM:SS
function normalize_time($t) {
    $t = trim($t);
    if ($t === '') return null;
    // If only HH:MM given, append :00
    if (preg_match('/^\d{1,2}:\d{2}$/', $t)) return $t . ':00';
    if (preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $t)) {
        // zero-pad hour if needed
        return preg_replace_callback('/^(\d{1,2}:\d{2}:\d{2})$/', function($m){ return $m[1]; }, $t);
    }
    return null;
}

// Validate timeslot overlap/duplicate
function timeslot_conflict($pdo, $day, $start, $end, $excludeId = 0) {
    // Exact duplicate check (same day,start,end) handled by unique key; but return true if exists
    $sql = "SELECT id FROM timeslot WHERE day = :day AND start_time = :start AND end_time = :end";
    $params = [':day'=>$day, ':start'=>$start, ':end'=>$end];
    if ($excludeId) { $sql .= " AND id <> :id"; $params[':id'] = $excludeId; }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    if ($stmt->fetch()) return 'An identical timeslot already exists.';

    // Overlap check: any existing timeslot on same day where times overlap
    // Two intervals [A,B) and [C,D) overlap if A < D AND C < B
    $sql2 = "SELECT id, start_time, end_time FROM timeslot WHERE day = :day";
    $params2 = [':day'=>$day];
    if ($excludeId) { $sql2 .= " AND id <> :id"; $params2[':id'] = $excludeId; }
    $stmt2 = $pdo->prepare($sql2);
    $stmt2->execute($params2);
    while ($r = $stmt2->fetch(PDO::FETCH_ASSOC)) {
        if ($start < $r['end_time'] && $r['start_time'] < $end) {
            return "Overlaps existing slot ({$r['start_time']} - {$r['end_time']}).";
        }
    }
    return false;
}

// Handle POST actions: save_timeslot, delete_timeslot
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_timeslot') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        $day = trim($_POST['day'] ?? '');
        $start_raw = $_POST['start_time'] ?? '';
        $end_raw = $_POST['end_time'] ?? '';
        $label = trim($_POST['label'] ?? '') ?: null;

        $start = normalize_time($start_raw);
        $end = normalize_time($end_raw);

        if ($day === '') $errors[] = 'Day is required.';
        if (!$start) $errors[] = 'Valid start time is required (HH:MM or HH:MM:SS).';
        if (!$end) $errors[] = 'Valid end time is required (HH:MM or HH:MM:SS).';
        if (empty($errors) && strtotime($start) >= strtotime($end)) $errors[] = 'Start time must be before end time.';

        if (empty($errors)) {
            $conflict = timeslot_conflict($pdo, $day, $start, $end, $id);
            if ($conflict) $errors[] = $conflict;
        }

        if (empty($errors)) {
            if ($id) {
                $upd = $pdo->prepare("UPDATE timeslot SET day = :day, start_time = :start, end_time = :end, label = :label, updated_at = NOW() WHERE id = :id");
                $upd->execute([
                    ':day' => $day,
                    ':start' => $start,
                    ':end' => $end,
                    ':label' => $label,
                    ':id' => $id
                ]);
                $success = 'Timeslot updated.';
                audit($pdo, $adminId, 'timeslot_updated', ['id'=>$id, 'day'=>$day, 'start'=>$start, 'end'=>$end]);
            } else {
                $ins = $pdo->prepare("INSERT INTO timeslot (day, start_time, end_time, label, created_at) VALUES (:day, :start, :end, :label, NOW())");
                $ins->execute([
                    ':day' => $day,
                    ':start' => $start,
                    ':end' => $end,
                    ':label' => $label
                ]);
                $newId = (int)$pdo->lastInsertId();
                $success = 'Timeslot created.';
                audit($pdo, $adminId, 'timeslot_created', ['id'=>$newId, 'day'=>$day, 'start'=>$start, 'end'=>$end]);
            }
        }
    }

    if ($action === 'delete_timeslot' && !empty($_POST['tid'])) {
        $tid = (int)$_POST['tid'];
        // Check references (lecture_schedule) if exists
        try {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM lecture_schedule WHERE timeslot_id = :tid");
            $chk->execute([':tid'=>$tid]);
            $cnt = (int)$chk->fetchColumn();
            if ($cnt > 0) {
                $errors[] = "Cannot delete timeslot; referenced in {$cnt} scheduled slot(s). Reassign or remove those first.";
            } else {
                $stmt = $pdo->prepare("DELETE FROM timeslot WHERE id = :id");
                $stmt->execute([':id'=>$tid]);
                $success = 'Timeslot deleted.';
                audit($pdo, $adminId, 'timeslot_deleted', ['id'=>$tid]);
            }
        } catch (Exception $ex) {
            // If lecture_schedule doesn't exist, allow delete
            $stmt = $pdo->prepare("DELETE FROM timeslot WHERE id = :id");
            $stmt->execute([':id'=>$tid]);
            $success = 'Timeslot deleted.';
            audit($pdo, $adminId, 'timeslot_deleted', ['id'=>$tid, 'note'=>'no_schedule_check']);
        }
    }
}

// Pagination & search listing
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;
$search = trim($_GET['q'] ?? '');

// Build where clause
$where = 'WHERE 1=1';
$params = [];
if ($search !== '') {
    $where .= " AND (day LIKE :q OR label LIKE :q OR start_time LIKE :q OR end_time LIKE :q)";
    $params[':q'] = '%' . $search . '%';
}

// Count total
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM timeslot $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

// Fetch timeslots ordered by day then start_time
$listSql = "SELECT id, day, start_time, end_time, label, created_at, updated_at FROM timeslot $where ORDER BY FIELD(day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday') ASC, start_time ASC LIMIT :limit OFFSET :offset";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) $listStmt->bindValue($k, $v);
$listStmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$listStmt->execute();
$timeslots = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// If editing, load timeslot
$editSlot = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT id, day, start_time, end_time, label FROM timeslot WHERE id = :id LIMIT 1");
    $stmt->execute([':id'=>$eid]);
    $editSlot = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Day options
$days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Timeslots — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f6f8fb; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .card { border-radius:10px; }
    .small-muted { color:#6c757d; }
    .mono { font-family:monospace; font-size:.9rem; }
    .slot-row.unset { background:#fff; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm mb-3">
    <div class="container">
      <a class="navbar-brand" href="index.php"><i class="fas fa-clock me-2"></i>Admin Dashboard</a>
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
            <h5 class="mb-0">Timeslots</h5>
            <form method="get" class="d-flex" style="gap:8px;">
              <input type="text" name="q" class="form-control form-control-sm" placeholder="Search day, label, time" value="<?php echo e($search); ?>">
              <button class="btn btn-sm btn-outline-primary" type="submit">Search</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-hover align-middle">
              <thead>
                <tr>
                  <th class="mono">ID</th>
                  <th>Day</th>
                  <th>Start</th>
                  <th>End</th>
                  <th>Label</th>
                  <th>Created</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($timeslots)): ?>
                  <tr><td colspan="7" class="small-muted">No timeslots defined.</td></tr>
                <?php else: foreach ($timeslots as $t): ?>
                  <tr>
                    <td class="mono"><?php echo e($t['id']); ?></td>
                    <td><?php echo e($t['day']); ?></td>
                    <td><?php echo e(substr($t['start_time'],0,5)); ?></td>
                    <td><?php echo e(substr($t['end_time'],0,5)); ?></td>
                    <td><?php echo e($t['label']); ?></td>
                    <td><?php echo e(date('d M Y', strtotime($t['created_at']))); ?></td>
                    <td class="text-end">
                      <a href="?edit=<?php echo (int)$t['id']; ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Delete this timeslot?');">
                        <input type="hidden" name="action" value="delete_timeslot">
                        <input type="hidden" name="tid" value="<?php echo (int)$t['id']; ?>">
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
          <h5 class="mb-2"><?php echo $editSlot ? 'Edit timeslot' : 'Add timeslot'; ?></h5>
          <form method="post">
            <input type="hidden" name="action" value="save_timeslot">
            <?php if ($editSlot): ?><input type="hidden" name="id" value="<?php echo (int)$editSlot['id']; ?>"><?php endif; ?>

            <div class="mb-2">
              <label class="form-label">Day</label>
              <select name="day" class="form-select form-select-sm" required>
                <option value="">Select day</option>
                <?php foreach ($days as $d): ?>
                  <option value="<?php echo e($d); ?>"<?php if (($editSlot['day'] ?? '') === $d) echo ' selected'; ?>><?php echo e($d); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <label class="form-label">Start time</label>
              <input type="time" name="start_time" class="form-control form-control-sm" required value="<?php echo e($editSlot['start_time'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">End time</label>
              <input type="time" name="end_time" class="form-control form-control-sm" required value="<?php echo e($editSlot['end_time'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Label (optional)</label>
              <input type="text" name="label" class="form-control form-control-sm" value="<?php echo e($editSlot['label'] ?? ''); ?>" placeholder="e.g., 1st period / Lab slot">
            </div>

            <div class="text-end">
              <button class="btn btn-sm btn-primary" type="submit"><?php echo $editSlot ? 'Save changes' : 'Add timeslot'; ?></button>
              <?php if ($editSlot): ?><a href="timeslots.php" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
            </div>
          </form>
        </div>

        <div class="card p-3">
          <h6>Validation rules</h6>
          <ul class="small-muted mb-0">
            <li>Start time must be strictly before end time.</li>
            <li>Exact duplicate timeslots (same day + start + end) are prevented by unique key.</li>
            <li>Overlapping timeslots on the same day are disallowed to avoid ambiguous scheduling.</li>
            <li>Timeslot deletion will be blocked if referenced in scheduled lectures (if lecture_schedule exists).</li>
          </ul>
        </div>
      </div>
    </div>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
