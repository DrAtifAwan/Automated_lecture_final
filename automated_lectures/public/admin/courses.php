<?php
// public/admin/courses.php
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

// Ensure course table exists (create minimal schema if absent)
$pdo->exec("
CREATE TABLE IF NOT EXISTS course (
  id INT AUTO_INCREMENT PRIMARY KEY,
  course_code VARCHAR(64) NOT NULL UNIQUE,
  title VARCHAR(255) NOT NULL,
  enrollment INT DEFAULT 0,
  multimedia_required TINYINT(1) DEFAULT 0,
  department VARCHAR(128) DEFAULT NULL,
  created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME DEFAULT NULL,
  INDEX (department)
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

// Handle POST actions: save_course (create/update), delete_course, import_preview, import_commit
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // Create or update course
    if ($action === 'save_course') {
        $id = !empty($_POST['id']) ? (int)$_POST['id'] : 0;
        $course_code = strtoupper(trim($_POST['course_code'] ?? ''));
        $title = trim($_POST['title'] ?? '');
        $enrollment = (int)($_POST['enrollment'] ?? 0);
        $multimedia_required = !empty($_POST['multimedia_required']) ? 1 : 0;
        $department = trim($_POST['department'] ?? '') ?: null;

        // Validation
        if ($course_code === '') $errors[] = 'Course code is required.';
        if ($title === '') $errors[] = 'Course title is required.';
        if ($enrollment < 0) $errors[] = 'Enrollment must be zero or positive.';

        // Unique course_code check
        if (empty($errors)) {
            $sql = "SELECT id FROM course WHERE course_code = :code";
            $params = [':code' => $course_code];
            if ($id) { $sql .= " AND id <> :id"; $params[':id'] = $id; }
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            if ($stmt->fetch()) $errors[] = 'Course code already exists.';
        }

        if (empty($errors)) {
            if ($id) {
                $upd = $pdo->prepare("UPDATE course SET course_code = :code, title = :title, enrollment = :enroll, multimedia_required = :mm, department = :dept, updated_at = NOW() WHERE id = :id");
                $upd->execute([
                    ':code' => $course_code,
                    ':title' => $title,
                    ':enroll' => $enrollment,
                    ':mm' => $multimedia_required,
                    ':dept' => $department,
                    ':id' => $id
                ]);
                $success = 'Course updated successfully.';
                audit($pdo, $adminId, 'course_updated', ['course_id' => $id, 'course_code' => $course_code]);
            } else {
                $ins = $pdo->prepare("INSERT INTO course (course_code, title, enrollment, multimedia_required, department, created_at) VALUES (:code, :title, :enroll, :mm, :dept, NOW())");
                $ins->execute([
                    ':code' => $course_code,
                    ':title' => $title,
                    ':enroll' => $enrollment,
                    ':mm' => $multimedia_required,
                    ':dept' => $department
                ]);
                $newId = (int)$pdo->lastInsertId();
                $success = 'Course created successfully.';
                audit($pdo, $adminId, 'course_created', ['course_id' => $newId, 'course_code' => $course_code]);
            }
        }
    }

    // Delete course
    if ($action === 'delete_course' && !empty($_POST['cid'])) {
        $cid = (int)$_POST['cid'];
        // Optionally check FK constraints (assignments, schedule) before deleting
        $stmt = $pdo->prepare("DELETE FROM course WHERE id = :id");
        $stmt->execute([':id' => $cid]);
        $success = 'Course deleted.';
        audit($pdo, $adminId, 'course_deleted', ['course_id' => $cid]);
    }

    // CSV import - preview
    if ($action === 'import_preview' && !empty($_FILES['csv_file']) && is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
        $file = $_FILES['csv_file']['tmp_name'];
        $fh = fopen($file, 'r');
        if ($fh === false) {
            $errors[] = 'Failed to open uploaded CSV.';
        } else {
            $rows = [];
            // Expect header: course_code,title,enrollment,multimedia_required,department (flexible)
            $header = fgetcsv($fh);
            if ($header === false) $errors[] = 'CSV appears empty.';
            else {
                // normalize header indices
                $map = [];
                foreach ($header as $i => $h) {
                    $k = strtolower(trim($h));
                    $map[$k] = $i;
                }
                $lineNo = 1;
                while (($data = fgetcsv($fh)) !== false) {
                    $lineNo++;
                    // read fields permissively
                    $code = isset($map['course_code']) ? ($data[$map['course_code']] ?? '') : ($data[0] ?? '');
                    $title = isset($map['title']) ? ($data[$map['title']] ?? '') : ($data[1] ?? '');
                    $enroll = isset($map['enrollment']) ? ($data[$map['enrollment']] ?? 0) : ($data[2] ?? 0);
                    $mm = isset($map['multimedia_required']) ? ($data[$map['multimedia_required']] ?? '0') : ($data[3] ?? '0');
                    $dept = isset($map['department']) ? ($data[$map['department']] ?? '') : ($data[4] ?? '');
                    $code = strtoupper(trim($code));
                    $title = trim($title);
                    $enroll = (int) $enroll;
                    $mm = in_array(strtolower(trim($mm)), ['1','yes','y','true','required']) ? 1 : 0;
                    $dept = trim($dept) ?: null;

                    $row = [
                        'line' => $lineNo,
                        'course_code' => $code,
                        'title' => $title,
                        'enrollment' => $enroll,
                        'multimedia_required' => $mm,
                        'department' => $dept,
                        'errors' => []
                    ];

                    // quick validation
                    if ($code === '') $row['errors'][] = 'Missing course_code';
                    if ($title === '') $row['errors'][] = 'Missing title';
                    if ($enroll < 0) $row['errors'][] = 'Enrollment negative';

                    // uniqueness check against DB
                    if ($code !== '') {
                        $chk = $pdo->prepare("SELECT id FROM course WHERE course_code = :code LIMIT 1");
                        $chk->execute([':code' => $code]);
                        if ($chk->fetch()) $row['errors'][] = 'Course code already exists in DB';
                    }

                    $rows[] = $row;
                }
            }
            fclose($fh);
            // store preview in session for commit step
            $_SESSION['course_import_preview'] = $rows;
            $success = 'CSV parsed. Review preview before committing.';
        }
    }

    // CSV import commit
    if ($action === 'import_commit' && !empty($_SESSION['course_import_preview']) && is_array($_SESSION['course_import_preview'])) {
        $preview = $_SESSION['course_import_preview'];
        $inserted = 0;
        $pdo->beginTransaction();
        try {
            $ins = $pdo->prepare("INSERT INTO course (course_code, title, enrollment, multimedia_required, department, created_at) VALUES (:code, :title, :enroll, :mm, :dept, NOW())");
            foreach ($preview as $r) {
                if (!empty($r['errors'])) continue; // skip bad rows
                $ins->execute([
                    ':code' => $r['course_code'],
                    ':title' => $r['title'],
                    ':enroll' => $r['enrollment'],
                    ':mm' => $r['multimedia_required'],
                    ':dept' => $r['department']
                ]);
                $inserted++;
            }
            $pdo->commit();
            audit($pdo, $adminId, 'course_import_committed', ['inserted' => $inserted, 'rows' => count($preview)]);
            unset($_SESSION['course_import_preview']);
            $success = "Import committed. Inserted {$inserted} courses.";
        } catch (Exception $ex) {
            $pdo->rollBack();
            $errors[] = 'Import failed: ' . $ex->getMessage();
        }
    }

    // Clear preview
    if ($action === 'import_clear') {
        unset($_SESSION['course_import_preview']);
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
    $where .= " AND (course_code LIKE :q OR title LIKE :q OR department LIKE :q)";
    $params[':q'] = '%' . $search . '%';
}

// Count total
$countStmt = $pdo->prepare("SELECT COUNT(*) FROM course $where");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$pages = max(1, ceil($total / $perPage));

// Fetch courses
$listSql = "SELECT id, course_code, title, enrollment, multimedia_required, department, created_at, updated_at FROM course $where ORDER BY course_code ASC LIMIT :limit OFFSET :offset";
$listStmt = $pdo->prepare($listSql);
foreach ($params as $k => $v) $listStmt->bindValue($k, $v);
$listStmt->bindValue(':limit', (int)$perPage, PDO::PARAM_INT);
$listStmt->bindValue(':offset', (int)$offset, PDO::PARAM_INT);
$listStmt->execute();
$courses = $listStmt->fetchAll(PDO::FETCH_ASSOC);

// If editing a course, load its data
$editCourse = null;
if (!empty($_GET['edit'])) {
    $eid = (int)$_GET['edit'];
    $stmt = $pdo->prepare("SELECT id, course_code, title, enrollment, multimedia_required, department FROM course WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $eid]);
    $editCourse = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Import preview from session (if any)
$importPreview = $_SESSION['course_import_preview'] ?? null;

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Courses — Admin</title>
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
      <a class="navbar-brand" href="index.php"><i class="fas fa-cubes me-2"></i>Admin Console</a>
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
            <h5 class="mb-0">Courses</h5>
            <form method="get" class="d-flex" style="gap:8px;">
              <input type="text" name="q" class="form-control form-control-sm" placeholder="Search code, title, department" value="<?php echo e($search); ?>">
              <button class="btn btn-sm btn-outline-primary" type="submit">Search</button>
            </form>
          </div>

          <div class="table-responsive">
            <table class="table table-hover">
              <thead>
                <tr>
                  <th class="mono">ID</th>
                  <th>Code</th>
                  <th>Title</th>
                  <th>Enroll</th>
                  <th>Multimedia</th>
                  <th>Dept</th>
                  <th>Created</th>
                  <th></th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($courses)): ?>
                  <tr><td colspan="8" class="small-muted">No courses found.</td></tr>
                <?php else: foreach ($courses as $c): ?>
                  <tr>
                    <td class="mono"><?php echo e($c['id']); ?></td>
                    <td><?php echo e($c['course_code']); ?></td>
                    <td><?php echo e($c['title']); ?></td>
                    <td><?php echo e($c['enrollment']); ?></td>
                    <td><?php echo $c['multimedia_required'] ? '<span class="badge bg-info">Yes</span>' : 'No'; ?></td>
                    <td><?php echo e($c['department']); ?></td>
                    <td><?php echo e(date('d M Y', strtotime($c['created_at']))); ?></td>
                    <td class="text-end">
                      <a href="?edit=<?php echo (int)$c['id']; ?>" class="btn btn-sm btn-outline-secondary">Edit</a>
                      <form method="post" style="display:inline;" onsubmit="return confirm('Delete this course? This may affect assignments/schedules.');">
                        <input type="hidden" name="action" value="delete_course">
                        <input type="hidden" name="cid" value="<?php echo (int)$c['id']; ?>">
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
          <h5 class="mb-2"><?php echo $editCourse ? 'Edit course' : 'Add course'; ?></h5>
          <form method="post">
            <input type="hidden" name="action" value="save_course">
            <?php if ($editCourse): ?><input type="hidden" name="id" value="<?php echo (int)$editCourse['id']; ?>"><?php endif; ?>

            <div class="mb-2">
              <label class="form-label">Course code</label>
              <input type="text" name="course_code" class="form-control form-control-sm" required value="<?php echo e($editCourse['course_code'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Title</label>
              <input type="text" name="title" class="form-control form-control-sm" required value="<?php echo e($editCourse['title'] ?? ''); ?>">
            </div>

            <div class="mb-2">
              <label class="form-label">Enrollment</label>
              <input type="number" name="enrollment" class="form-control form-control-sm" min="0" value="<?php echo e($editCourse['enrollment'] ?? 0); ?>">
            </div>

            <div class="mb-2 form-check">
              <input type="checkbox" name="multimedia_required" id="mm" class="form-check-input" <?php if(!empty($editCourse) && $editCourse['multimedia_required']) echo 'checked'; ?>>
              <label class="form-check-label" for="mm">Multimedia required</label>
            </div>

            <div class="mb-2">
              <label class="form-label">Department</label>
              <input type="text" name="department" class="form-control form-control-sm" value="<?php echo e($editCourse['department'] ?? ''); ?>">
            </div>

            <div class="text-end">
              <button class="btn btn-sm btn-primary" type="submit"><?php echo $editCourse ? 'Save changes' : 'Add course'; ?></button>
              <?php if ($editCourse): ?><a href="courses.php" class="btn btn-sm btn-outline-secondary">Cancel</a><?php endif; ?>
            </div>
          </form>
        </div>

        <div class="card p-3 mb-3">
          <h6>Import courses (CSV)</h6>
          <div class="small-muted mb-2">CSV header should include: course_code,title,enrollment,multimedia_required,department (order flexible if headers provided).</div>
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
                  <thead><tr><th>Line</th><th>Code</th><th>Title</th><th>Enroll</th><th>MM</th><th>Dept</th><th>Errors</th></tr></thead>
                  <tbody>
                  <?php foreach ($importPreview as $r): ?>
                    <tr>
                      <td class="mono"><?php echo e($r['line']); ?></td>
                      <td><?php echo e($r['course_code']); ?></td>
                      <td><?php echo e($r['title']); ?></td>
                      <td><?php echo e($r['enrollment']); ?></td>
                      <td><?php echo $r['multimedia_required'] ? 'Yes' : 'No'; ?></td>
                      <td><?php echo e($r['department']); ?></td>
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
            <li>Course code must be unique; validation prevents duplicates.</li>
            <li>Deleting a course will remove it from the course table; ensure no dependent assignments or schedules will be orphaned.</li>
            <li>Import preview shows rows and errors; only clean rows will be inserted on commit.</li>
          </ul>
        </div>

      </div>
    </div>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
