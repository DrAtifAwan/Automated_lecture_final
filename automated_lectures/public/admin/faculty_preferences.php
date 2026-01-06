<?php
// public/admin/faculty_preferences.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Admin only
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int)$_SESSION['user_id'];
$errors = [];
$success = '';

// Create tables if not exist
$pdo->exec("
CREATE TABLE IF NOT EXISTS faculty_preference (
  id INT AUTO_INCREMENT PRIMARY KEY,
  faculty_id INT NOT NULL,
  attribute VARCHAR(64) NOT NULL,
  value VARCHAR(255) NOT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_fac_attr_val (faculty_id, attribute, value),
  INDEX (faculty_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

$pdo->exec("
CREATE TABLE IF NOT EXISTS audit_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  action VARCHAR(128) NOT NULL,
  context JSON NULL,
  ip VARCHAR(45) NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id), INDEX (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }
function audit($pdo, $actorId, $action, $context = []) {
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
    $ins->execute([':uid'=>$actorId, ':action'=>$action, ':context'=>json_encode($context, JSON_UNESCAPED_UNICODE), ':ip'=>$_SERVER['REMOTE_ADDR'] ?? null]);
}

// Handle actions: add, delete
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';
    if ($act === 'add_pref') {
        $faculty_id = (int)($_POST['faculty_id'] ?? 0);
        $attribute = trim($_POST['attribute'] ?? '');
        $value = trim($_POST['value'] ?? '');
        if (!$faculty_id) $errors[] = 'Faculty is required.';
        if ($attribute === '') $errors[] = 'Attribute is required.';
        if ($value === '') $errors[] = 'Value is required.';
        if (empty($errors)) {
            try {
                $ins = $pdo->prepare("INSERT INTO faculty_preference (faculty_id, attribute, value) VALUES (:fid, :attr, :val)");
                $ins->execute([':fid'=>$faculty_id, ':attr'=>$attribute, ':val'=>$value]);
                $success = 'Preference added.';
                audit($pdo, $adminId, 'faculty_pref_added', ['faculty_id'=>$faculty_id, 'attribute'=>$attribute, 'value'=>$value]);
            } catch (Exception $ex) {
                $errors[] = 'DB: '.$ex->getMessage();
            }
        }
    } elseif ($act === 'delete_pref') {
        $id = (int)($_POST['id'] ?? 0);
        if (!$id) $errors[] = 'Invalid id.';
        else {
            $stmt = $pdo->prepare("DELETE FROM faculty_preference WHERE id = :id");
            $stmt->execute([':id'=>$id]);
            $success = 'Preference removed.';
            audit($pdo, $adminId, 'faculty_pref_deleted', ['id'=>$id]);
        }
    }
}

// Load faculty list
$faculty = $pdo->query("SELECT id, name, email FROM users WHERE role = 'faculty' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);

// Pagination / filter
$fidFilter = (int)($_GET['faculty_id'] ?? 0);
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$offset = ($page-1)*$perPage;

$where = '';
$params = [];
if ($fidFilter) { $where = "WHERE faculty_id = :fid"; $params[':fid'] = $fidFilter; }

$countStmt = $pdo->prepare("SELECT COUNT(*) FROM faculty_preference $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

$listSql = "SELECT fp.id, fp.faculty_id, fp.attribute, fp.value, fp.created_at, u.name AS faculty_name
            FROM faculty_preference fp
            LEFT JOIN users u ON u.id = fp.faculty_id
            $where ORDER BY fp.faculty_id, fp.attribute, fp.value LIMIT :limit OFFSET :offset";
$stmt = $pdo->prepare($listSql);
if ($fidFilter) $stmt->bindValue(':fid', $fidFilter, PDO::PARAM_INT);
$stmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$stmt->execute();
$prefs = $stmt->fetchAll(PDO::FETCH_ASSOC);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Faculty Preferences — Admin</title>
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
      <a class="btn btn-outline-secondary btn-sm" href="faculty_preferences.php">Preferences</a>
      <a class="btn btn-outline-secondary btn-sm" href="../logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container pb-4">
  <?php if ($success): ?><div class="alert alert-success"><?php echo e($success); ?></div><?php endif; ?>
  <?php if (!empty($errors)): ?><div class="alert alert-danger"><?php foreach($errors as $er) echo '<div>'.e($er).'</div>'; ?></div><?php endif; ?>

  <div class="card p-3 mb-3">
    <h5>Add Preference</h5>
    <form method="post" class="row g-2">
      <input type="hidden" name="act" value="add_pref">
      <div class="col-md-4">
        <label class="form-label small mb-1">Faculty</label>
        <select name="faculty_id" class="form-select form-select-sm" required>
          <option value="">Select faculty</option>
          <?php foreach ($faculty as $f): ?>
            <option value="<?php echo e($f['id']); ?>" <?php if($fidFilter==$f['id']) echo 'selected'; ?>><?php echo e($f['name']); ?> (<?php echo e($f['id']); ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-md-3">
        <label class="form-label small mb-1">Attribute</label>
        <select name="attribute" class="form-select form-select-sm" required>
          <option value="course_code">course_code</option>
          <option value="department">department</option>
        </select>
      </div>

      <div class="col-md-4">
        <label class="form-label small mb-1">Value</label>
        <input name="value" class="form-control form-control-sm" placeholder="e.g., CS101 or Computer Science" required>
      </div>

      <div class="col-md-1 align-self-end text-end">
        <button class="btn btn-sm btn-primary" type="submit">Add</button>
      </div>
    </form>
    <div class="small-muted mt-2">Add multiple preferences to express faculty preference for courses or departments. Preferences influence scheduler matching.</div>
  </div>

  <div class="card p-3 mb-3">
    <div class="d-flex mb-2">
      <form method="get" class="d-flex gap-2">
        <label class="form-label small mb-1 me-2">Filter by faculty</label>
        <select name="faculty_id" class="form-select form-select-sm">
          <option value="">All faculty</option>
          <?php foreach ($faculty as $f): ?>
            <option value="<?php echo e($f['id']); ?>" <?php if($fidFilter==$f['id']) echo 'selected'; ?>><?php echo e($f['name']); ?></option>
          <?php endforeach; ?>
        </select>
        <button class="btn btn-sm btn-primary ms-2" type="submit">Filter</button>
      </form>
      <div class="ms-auto small-muted">Total preferences: <?php echo $total; ?></div>
    </div>

    <div style="max-height:420px; overflow:auto;">
      <table class="table table-sm">
        <thead><tr><th>ID</th><th>Faculty</th><th>Attribute</th><th>Value</th><th>Added</th><th></th></tr></thead>
        <tbody>
          <?php if (empty($prefs)): ?><tr><td colspan="6" class="small-muted">No preferences set.</td></tr><?php else: foreach ($prefs as $p): ?>
            <tr>
              <td class="mono"><?php echo e($p['id']); ?></td>
              <td><?php echo e($p['faculty_name'] ?? 'User '.$p['faculty_id']); ?></td>
              <td><?php echo e($p['attribute']); ?></td>
              <td><?php echo e($p['value']); ?></td>
              <td><?php echo e($p['created_at']); ?></td>
              <td>
                <form method="post" style="display:inline;">
                  <input type="hidden" name="act" value="delete_pref">
                  <input type="hidden" name="id" value="<?php echo e($p['id']); ?>">
                  <button class="btn btn-sm btn-outline-danger" type="submit" onclick="return confirm('Remove preference?')">Remove</button>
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
