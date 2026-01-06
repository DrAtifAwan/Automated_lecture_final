<?php
// public/admin/faculty_availability.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Admin only (optionally, you can later allow faculty users to edit their own availability)
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$errors = [];
$success = '';

// Create table if not exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS faculty_availability (
  id INT AUTO_INCREMENT PRIMARY KEY,
  faculty_id INT NOT NULL,
  timeslot_id INT NOT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fac_ts (faculty_id, timeslot_id),
  INDEX (faculty_id),
  INDEX (timeslot_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// Ensure timeslot and users table assumed present; create audit if missing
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

// Handle POST: add availability (single or bulk by timeslot), remove
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';
    if ($act === 'add_avail') {
        $faculty_id = (int)($_POST['faculty_id'] ?? 0);
        $timeslot_id = (int)($_POST['timeslot_id'] ?? 0);
        if (!$faculty_id || !$timeslot_id) $errors[] = 'Faculty and timeslot are required.';
        if (empty($errors)) {
            try {
                $ins = $pdo->prepare("INSERT INTO faculty_availability (faculty_id, timeslot_id) VALUES (:fid, :ts)");
                $ins->execute([':fid'=>$faculty_id, ':ts'=>$timeslot_id]);
                $success = 'Availability added.';
                audit($pdo, $adminId, 'faculty_availability_added', ['faculty_id'=>$faculty_id, 'timeslot_id'=>$timeslot_id]);
            } catch (Exception $ex) {
                $errors[] = 'DB: '.$ex->getMessage();
            }
        }
    } elseif ($act === 'delete_avail') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) $errors[] = 'Invalid id.';
        else {
            $stmt = $pdo->prepare("DELETE FROM faculty_availability WHERE id = :id");
            $stmt->execute([':id'=>$id]);
            $success = 'Availability removed.';
            audit($pdo, $adminId, 'faculty_availability_deleted', ['id'=>$id]);
        }
    } elseif ($act === 'bulk_add_for_timeslot') {
        $timeslot_id = (int)($_POST['timeslot_id'] ?? 0);
        $faculty_ids = $_POST['faculty_ids'] ?? [];
        if (!$timeslot_id || empty($faculty_ids) || !is_array($faculty_ids)) $errors[] = 'Timeslot and faculty selection required.';
        else {
            $cnt = 0;
            $ins = $pdo->prepare("INSERT IGNORE INTO faculty_availability (faculty_id, timeslot_id) VALUES (:fid, :ts)");
            foreach ($faculty_ids as $fid) {
                $ins->execute([':fid'=>(int)$fid, ':ts'=>$timeslot_id]);
                $cnt += $ins->rowCount();
            }
            $success = "Added availability for {$cnt} entries.";
            audit($pdo, $adminId, 'faculty_availability_bulk_added', ['timeslot_id'=>$timeslot_id, 'count'=>$cnt]);
        }
    }
}

// Load supporting data
$faculty = $pdo->query("SELECT id, name FROM users WHERE role = 'faculty' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$timeslots = $pdo->query("SELECT id, day, start_time, end_time, label FROM timeslot ORDER BY FIELD(day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), start_time")->fetchAll(PDO::FETCH_ASSOC);

// Filters & listing
$fidFilter = (int)($_GET['faculty_id'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 100;
$offset = ($page-1)*$perPage;

$where = '';
$params = [];
if ($fidFilter) { $where = "WHERE fa.faculty_id = :fid"; $params[':fid'] = $fidFilter; }

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM faculty_availability fa $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

$listSql = "SELECT fa.id, fa.faculty_id, fa.timeslot_id, fa.created_at, u.name AS faculty_name, t.day, t.start_time, t.end_time, t.label
            FROM faculty_availability fa
            LEFT JOIN users u ON u.id = fa.faculty_id
            LEFT JOIN timeslot t ON t.id = fa.timeslot_id
            $where ORDER BY fa.faculty_id, t.day, t.start_time LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($listSql);
if ($fidFilter) $stmt->bindValue(':fid', $fidFilter, PDO::PARAM_INT);
$stmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->execute();
$avails = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Faculty Availability — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>.mono{font-family:monospace}</style>
</head>
<body>
<nav class="navbar navbar-light bg-white shadow-sm mb-3">
  <div class="container">
    <a class="navbar-brand" href="index.php">Admin</a>
    <div>
      <a class="btn btn-outline-secondary btn-sm" href="index.php">Dashboard</a>
      <a class="btn btn-outline-secondary btn-sm" href="faculty_availability.php">Availability</a>
      <a class="btn btn-outline-secondary btn-sm" href="../logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container pb-4">
  <?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
  <?php if (!empty($errors)): ?><div class="alert alert-danger"><?php foreach($errors as $er) echo '<div>'.e($er).'</div>'; ?></div><?php endif; ?>

  <div class="card p-3 mb-3">
    <h5>Add Availability</h5>
    <form method="post" class="row g-2 align-items-end">
      <input type="hidden" name="act" value="add_avail">
      <div class="col-md-4">
        <label class="form-label small mb-1">Faculty</label>
        <select name="faculty_id" class="form-select form-select-sm" required>
          <option value="">Select faculty</option>
          <?php foreach ($faculty as $f): ?><option value="<?php echo e($f['id']); ?>"><?php echo e($f['name']); ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-5">
        <label class="form-label small mb-1">Timeslot</label>
        <select name="timeslot_id" class="form-select form-select-sm" required>
          <option value="">Select timeslot</option>
          <?php foreach ($timeslots as $ts): ?>
            <option value="<?php echo e($ts['id']); ?>"><?php echo e($ts['day'].' '.substr($ts['start_time'],0,5).' - '.substr($ts['end_time'],0,5).($ts['label'] ? ' ('.$ts['label'].')' : '')); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3 text-end">
        <button class="btn btn-sm btn-primary" type="submit">Add</button>
      </div>
    </form>

    <hr>
    <h6>Bulk add availability: mark multiple faculty available for a timeslot</h6>
    <form method="post" class="row g-2">
      <input type="hidden" name="act" value="bulk_add_for_timeslot">
      <div class="col-md-5">
        <label class="form-label small mb-1">Timeslot</label>
        <select name="timeslot_id" class="form-select form-select-sm" required>
          <option value="">Select timeslot</option>
          <?php foreach ($timeslots as $ts): ?>
            <option value="<?php echo e($ts['id']); ?>"><?php echo e($ts['day'].' '.substr($ts['start_time'],0,5).' - '.substr($ts['end_time'],0,5)); ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-5">
        <label class="form-label small mb-1">Faculty (multi-select)</label>
        <select name="faculty_ids[]" class="form-select form-select-sm" multiple size="6" required>
          <?php foreach ($faculty as $f): ?><option value="<?php echo e($f['id']); ?>"><?php echo e($f['name']); ?></option><?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2 text-end">
        <button class="btn btn-sm btn-outline-primary" type="submit">Bulk add</button>
      </div>
    </form>
  </div>

  <div class="card p-3 mb-3">
    <div class="d-flex mb-2">
      <form method="get" class="d-flex gap-2">
        <label class="form-label small mb-1 me-2">Filter by faculty</label>
        <select name="faculty_id" class="form-select form-select-sm">
          <option value="">All faculty</option>
          <?php foreach ($faculty as $f): ?><option value="<?php echo e($f['id']); ?>" <?php if($fidFilter==$f['id']) echo 'selected'; ?>><?php echo e($f['name']); ?></option><?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-primary ms-2" type="submit">Filter</button>
      </form>
      <div class="ms-auto small-muted">Total availability entries: <?php echo $total; ?></div>
    </div>

    <div style="max-height:420px; overflow:auto;">
      <table class="table table-sm">
        <thead><tr><th>ID</th><th>Faculty</th><th>Timeslot</th><th>Added</th><th></th></tr></thead>
        <tbody>
          <?php if (empty($avails)): ?><tr><td colspan="5" class="small-muted">No availability entries.</td></tr><?php else: foreach ($avails as $a): ?>
            <tr>
              <td class="mono"><?php echo e($a['id']); ?></td>
              <td><?php echo e($a['faculty_name'] ?? 'User '.$a['faculty_id']); ?></td>
              <td><?php echo e($a['day'].' '.substr($a['start_time'],0,5).' - '.substr($a['end_time'],0,5).($a['label'] ? ' ('.$a['label'].')' : '')); ?></td>
              <td><?php echo e($a['created_at']); ?></td>
              <td>
                <form method="post" style="display:inline;">
                  <input type="hidden" name="act" value="delete_avail">
                  <input type="hidden" name="id" value="<?php echo e($a['id']); ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit" onclick="return confirm('Remove availability?')">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>

    <nav class="mt-2">
      <ul class="pagination">
        <?php for ($p=1;$p<=$pages;$p++): ?>
          <li class="page-item <?php if($p==$page) echo 'active'; ?>"><a class="page-link" href="?page=<?php echo $p; ?>&faculty_id=<?php echo e($fidFilter); ?>"><?php echo $p; ?></a></li>
        <?php endfor; ?>
      </ul>
    </nav>
  </div>
</div>
</body>
</html>
