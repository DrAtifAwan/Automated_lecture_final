<?php
// public/admin/classrooms.php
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

// Ensure classroom table exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS classroom (
  id INT AUTO_INCREMENT PRIMARY KEY,
  room_code VARCHAR(64) NOT NULL UNIQUE,
  building VARCHAR(128) DEFAULT NULL,
  capacity INT NOT NULL DEFAULT 0,
  multimedia_available TINYINT(1) NOT NULL DEFAULT 0,
  notes TEXT DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT NULL,
  INDEX (building)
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

// Handle POST actions: save_classroom (create/update), delete_classroom, import_preview, import_commit, import_clear
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Create or update classroom
    if ($action === 'save_classroom') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        $room_code = strtoupper(trim($_POST['room_code'] ?? ''));
        $building = trim($_POST['building'] ?? '') ?: null;
        $capacity = (int)($_POST['capacity'] ?? 0);
        $multimedia = !empty($_POST['multimedia_available']) ? 1 : 0;
        $notes = trim($_POST['notes'] ?? '') ?: null;

        // Validation
        if ($room_code === '') $errors[] = 'Room code is required.';
        if ($capacity < 0) $errors[] = 'Capacity must be zero or positive.';

        // Unique room_code check
        if (empty($errors)) {
            $sql = "SELECT id FROM classroom WHERE room_code = :code";
            $params = [':code' => $room_code];
            if ($id) { $sql .= " AND id <> :id"; $params[':id'] = $id; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'Room code already exists.';
        }

        if (empty($errors)) {
            if ($id) {
                $upd = $pdo->prepare("UPDATE classroom SET room_code = :code, building = :building, capacity = :capacity, multimedia_available = :mm, notes = :notes, updated_at = NOW() WHERE id = :id");
                $upd->execute([
                    ':code' => $room_code,
                    ':building' => $building,
                    ':capacity' => $capacity,
                    ':mm' => $multimedia,
                    ':notes' => $notes,
                    ':id' => $id
                ]);
                $success = 'Classroom updated successfully.';
                audit($pdo, $adminId, 'classroom_updated', ['id' => $id, 'room_code' => $room_code]);
            } else {
                $ins = $pdo->prepare("INSERT INTO classroom (room_code, building, capacity, multimedia_available, notes, created_at) VALUES (:code, :building, :capacity, :mm, :notes, NOW())");
                $ins->execute([
                    ':code' => $room_code,
                    ':building' => $building,
                    ':capacity' => $capacity,
                    ':mm' => $multimedia,
                    ':notes' => $notes
                ]);
                $newId = (int)$pdo->lastInsertId();
                $success = 'Classroom created successfully.';
                audit($pdo, $adminId, 'classroom_created', ['id' => $newId, 'room_code' => $room_code]);
            }
        }
    }

    // Delete classroom
    if ($action === 'delete_classroom' && !empty($_POST['cid'])) {
        $cid = (int)$_POST['cid'];
        // Optionally check foreign key constraints (lecture_schedule) before deleting
        // Example: check if any lecture_schedule references this classroom
        $chk = $pdo->prepare("SELECT COUNT(*) FROM lecture_schedule WHERE classroom_id = :cid");
        try {
            $chk->execute([':cid' => $cid]);
            $cnt = (int)$chk->fetchColumn();
            if ($cnt > 0) {
                $errors[] = "Cannot delete classroom; it is referenced in {$cnt} scheduled slot(s). Reassign or delete those slots first.";
            } else {
                $stmt = $pdo->prepare("DELETE FROM classroom WHERE id = :id");
                $stmt->execute([':id' => $cid]);
                $success = 'Classroom deleted.';
                audit($pdo, $adminId, 'classroom_deleted', ['id' => $cid]);
            }
        } catch (Exception $ex) {
            // If lecture_schedule table doesn't exist, allow delete
            $stmt = $pdo->prepare("DELETE FROM classroom WHERE id = :id");
            $stmt->execute([':id' => $cid]);
            $success = 'Classroom deleted (no schedule check).';
            audit($pdo, $adminId, 'classroom_deleted', ['id' => $cid, 'note' => 'schedule_check_failed']);
        }
    }

    // CSV import - preview
    if ($action === 'import_preview' && !empty($_FILES['csv_file']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $file = $_FILES['csv_file']['tmp_name'];
        $fh = fopen($file, 'r');
        if ($fh === false) {
            $errors[] = 'Failed to open uploaded CSV.';
        } else {
            $rows = [];
            $header = fgetcsv($fh);
            if ($header === false) $errors[] = 'CSV appears empty.';
            else {
                $map = [];
                foreach ($header as $i => $h) {
                    $k = strtolower(trim($h));
                    $map[$k] = $i;
                }
                $lineNo = 1;
                while (($data = fgetcsv($fh)) !== false) {
                    $lineNo++;
                    $code = isset($map['room_code']) ? ($data[$map['room_code']] ?? '') : ($data[0] ?? '');
                    $building = isset($map['building']) ? ($data[$map['building']] ?? '') : ($data[1] ?? '');
                    $capacity = isset($map['capacity']) ? ($data[$map['capacity']] ?? 0) : ($data[2] ?? 0);
                    $mm = isset($map['multimedia_available']) ? ($data[$map['multimedia_available']] ?? '0') : ($data[3] ?? '0');
                    $notes = isset($map['notes']) ? ($data[$map['notes']] ?? '') : ($data[4] ?? '');
                    $code = strtoupper(trim($code));
                    $building = trim($building) ?: null;
                    $capacity = (int)$capacity;
                    $mm = in_array(strtolower(trim($mm)), ['1','yes','y','true']) ? 1 : 0;
                    $notes = trim($notes) ?: null;

                    $row = [
                        'line' => $lineNo,
                        'room_code' => $code,
                        'building' => $building,
                        'capacity' => $capacity,
                        'multimedia_available' => $mm,
                        'notes' => $notes,
                        'errors' => []
                    ];

                    if ($code === '') $row['errors'][] = 'Missing room_code';
                    if ($capacity < 0) $row['errors'][] = 'Capacity negative';

                    if ($code !== '') {
                        $chk = $pdo->prepare("SELECT id FROM classroom WHERE room_code = :code LIMIT 1");
                        $chk->execute([':code' => $code]);
                        if ($chk->fetch()) $row['errors'][] = 'Room code already exists in DB';
                    }

                    $rows[] = $row;
                }
            }
            fclose($fh);
            $_SESSION['classroom_import_preview'] = $rows;
            $success = 'CSV parsed. Review preview before committing.';
        }
    }

    // CSV import commit
    if ($action === 'import_commit' && !empty($_SESSION['classroom_import_preview']) && is_array($_SESSION['classroom_import_preview'])) {
        $preview = $_SESSION['classroom_import_preview'];
        $inserted = 0;
        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("INSERT INTO classroom (room_code, building, capacity, multimedia_available, notes, created_at) VALUES (:code, :building, :capacity, :mm, :notes, NOW())");
            foreach ($preview as $r) {
                if (!empty($r['errors'])) continue;
                $ins->execute([
                    ':code' => $r['room_code'],
                    ':building' => $r['building'],
                    ':capacity' => $r['capacity'],
                    ':mm' => $r['multimedia_available'],
                    ':notes' => $r['notes']
                ]);
                $inserted++;
            }
            $pdo->commit();
            audit($pdo, $adminId, 'classroom_import_committed', ['inserted' => $inserted, 'rows' => count($preview)]);
            unset($_SESSION['classroom_import_preview']);
            $success = "Import committed. Inserted {$inserted} classrooms.";
        } catch (Exception $ex) {
            $pdo->rollBack();
            $errors[] = 'Import failed: ' . $ex->getMessage();
        }
    }

    // Clear preview
    if ($action === 'import_clear') {
        unset($_SESSION['classroom_import_preview']);
        $success = 'Import preview cleared.';
    }
}

// Pagination & search listing
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$offset = ($page - 1) * $perPage;
$search = trim($_GET['q'] ?? '');

// Build where clause
$where = 'WHERE 1=1';
$params = [];
if ($search !== '') {
    $where .= " AND (room_code LIKE :q OR building LIKE :q OR notes LIKE :q)";
    $params[':q'] = '%' . $search . '%';
}

// Count total
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM classroom $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

// Fetch classrooms
$listSql = "SELECT id, room_code, building, capacity, multimedia_available, notes, created_at, updated_at FROM classroom $where ORDER BY room_code ASC LIMIT :limit OFFSET :offset";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) $listStmt->bindValue($k, $v);
$listStmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$listStmt->execute();
$classrooms = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// If editing a classroom, load its data
$editRoom = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT id, room_code, building, capacity, multimedia_available, notes FROM classroom WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $eid]);
    $editRoom = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Import preview from session (if any)
$importPreview = $_SESSION['classroom_import_preview'] ?? null;
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Classrooms — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f6f8fb; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .card { border-radius:10px; }
    .small-muted { color:#6c757d; }
    .mono { font-family:monospace; font-size:.9rem; }
    .err { color:#c00; font-weight:600; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm mb-3">
    <div class="container">
      <a class="navbar-brand" href="index.php"><i class="fas fa-door-open me-2"></i>Admin Console</a>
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
            <h5 class="mb-0">Classrooms</h5>
            <form method="get" class="d-flex" style="gap:8px;">
              <input type="text" name="q" class="form-control form-control-sm" placeholder="Search room, building, notes" value="<?php echo e($search); ?>">
              <button class="btn btn-sm btn-outline-primary" type="submit">Search</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th class="mono">ID</th>
                  <th>Room</th>
                  <th>Building</th>
                  <th>Capacity</th>
                  <th>Multimedia</th>
                  <th>Notes</th>
                  <th>Created</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($classrooms)): ?>
                  <tr><td colspan="8" class="small-muted">No classrooms found.</td></tr>
                <?php else: foreach ($classrooms as $r): ?>
                  <tr>
                    <td class="mono"><?php echo e($r['id']); ?></td>
                    <td><?php echo e($r['room_code']); ?></td>
                    <td><?php echo e($r['building']); ?></td>
                    <td><?php echo e($r['capacity']); ?></td>
                    <td><?php echo $r['multimedia_available'] ? '<span class="badge bg-info">Yes</span>' : 'No'; ?></td>
                    <td><?php echo e($r['notes']); ?></td>
                    <td><?php echo e(date('d M Y', strtotime($r['created_at']))); ?></td>
                    <td class="text-end">
                      <a href="?edit=<?php echo (int)$r['id']; ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Delete this classroom? This may affect scheduled slots.');">
                        <input type="hidden" name="action" value="delete_classroom">
                        <input type="hidden" name="cid" value="<?php echo (int)$r['id']; ?>">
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
          <h5 class="mb-2"><?php echo $editRoom ? 'Edit classroom' : 'Add classroom'; ?></h5>
          <form method="post">
            <input type="hidden" name="action" value="save_classroom">
            <?php if ($editRoom): ?><input type="hidden" name="id" value="<?php echo (int)$editRoom['id']; ?>"><?php endif; ?>

            <div class="mb-2">
              <label class="form-label">Room code</label>
              <input type="text" name="room_code" class="form-control form-control-sm" required value="<?php echo e($editRoom['room_code'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Building</label>
              <input type="text" name="building" class="form-control form-control-sm" value="<?php echo e($editRoom['building'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Capacity</label>
              <input type="number" name="capacity" class="form-control form-control-sm" min="0" value="<?php echo e($editRoom['capacity'] ?? 0); ?>" required>
            </div>

            <div class="mb-2 form-check">
              <input type="checkbox" name="multimedia_available" id="mm" class="form-check-input" <?php if(!empty($editRoom) && $editRoom['multimedia_available']) echo 'checked'; ?>>
              <label class="form-check-label" for="mm">Multimedia available</label>
            </div>

            <div class="mb-2">
              <label class="form-label">Notes</label>
              <textarea name="notes" class="form-control form-control-sm" rows="3"><?php echo e($editRoom['notes'] ?? ''); ?></textarea>
            </div>

            <div class="text-end">
              <button class="btn btn-sm btn-primary" type="submit"><?php echo $editRoom ? 'Save changes' : 'Add classroom'; ?></button>
              <?php if ($editRoom): ?><a href="classrooms.php" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
            </div>
          </form>
        </div>

        <div class="card p-3 mb-3">
          <h6>Import classrooms (CSV)</h6>
          <div class="small-muted mb-2">CSV header: room_code,building,capacity,multimedia_available,notes (order flexible if headers present).</div>
          <form method="post" enctype="multipart/form-data" class="mb-2">
            <input type="hidden" name="action" value="import_preview">
            <input type="file" name="csv_file" accept=".csv" class="form-control form-control-sm" required>
            <div class="mt-2 d-grid">
              <button class="btn btn-sm btn-outline-primary" type="submit">Upload & Preview</button>
            </div>
          </form>

          <?php if ($importPreview !== null): ?>
            <div class="mt-2">
              <h6>Import preview (<?php echo count($importPreview); ?> rows)</h6>
              <div style="max-height:220px; overflow:auto;">
                <table class="table table-sm">
                  <thead><tr><th>Line</th><th>Room</th><th>Building</th><th>Capacity</th><th>MM</th><th>Notes</th><th>Errors</th></tr></thead>
                  <tbody>
                  <?php foreach ($importPreview as $r): ?>
                    <tr>
                      <td class="mono"><?php echo e($r['line']); ?></td>
                      <td><?php echo e($r['room_code']); ?></td>
                      <td><?php echo e($r['building']); ?></td>
                      <td><?php echo e($r['capacity']); ?></td>
                      <td><?php echo $r['multimedia_available'] ? 'Yes' : 'No'; ?></td>
                      <td><?php echo e($r['notes']); ?></td>
                      <td><?php if (!empty($r['errors'])) { foreach($r['errors'] as $er) echo '<div class="err">'.e($er).'</div>'; } else { echo '<span class="text-success">OK</span>'; } ?></td>
                    </tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </div>

              <form method="post" class="mt-2 d-flex" onsubmit="return confirm('Commit import? This will insert valid rows into the database.');">
                <input type="hidden" name="action" value="import_commit">
                <button class="btn btn-sm btn-primary me-2" type="submit">Commit import</button>
              </form>

              <form method="post" class="mt-1">
                <input type="hidden" name="action" value="import_clear">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Clear preview</button>
              </form>
            </div>
          <?php endif; ?>

        </div>

        <div class="card p-3">
          <h6>Notes</h6>
          <ul class="small-muted mb-0">
            <li>Room codes must be unique; validation prevents duplicates.</li>
            <li>Capacity must be a non-negative integer.</li>
            <li>Deleting a classroom will check for scheduled references and block deletion if referenced.</li>
          </ul>
        </div>
      </div>
    </div>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
