<?php
// public/admin/imports.php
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

// Supported import types and expected headers (flexible)
$supported = [
    'courses' => ['course_code','title','enrollment','multimedia_required','department'],
    'classrooms' => ['room_code','building','capacity','multimedia_available','notes'],
    'users' => ['name','email','role','faculty_code','department','designation','is_active'],
    'timeslots' => ['day','start_time','end_time','label']
];

// Helpers
function normalize_bool($v) {
    $v = strtolower(trim((string)$v));
    return in_array($v, ['1','yes','y','true','t']) ? 1 : 0;
}
function normalize_time($t) {
    $t = trim($t);
    if ($t === '') return null;
    if (preg_match('/^\d{1,2}:\d{2}$/', $t)) return $t . ':00';
    if (preg_match('/^\d{1,2}:\d{2}:\d{2}$/', $t)) return $t;
    return null;
}

// Clear preview
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'clear_preview') {
    unset($_SESSION['import_preview']);
    $success = 'Import preview cleared.';
}

// Upload & preview
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'upload_preview') {
    $type = $_POST['import_type'] ?? '';
    if (!isset($supported[$type])) $errors[] = 'Unsupported import type selected.';
    if (empty($_FILES['csv_file']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) $errors[] = 'CSV file is required.';
    if (empty($errors)) {
        $file = $_FILES['csv_file']['tmp_name'];
        $fh = fopen($file, 'r');
        if ($fh === false) { $errors[] = 'Failed to open uploaded CSV.'; }
        else {
            $header = fgetcsv($fh);
            if ($header === false) { $errors[] = 'CSV appears empty.'; fclose($fh); }
            else {
                // map header (lowercased) to index
                $map = [];
                foreach ($header as $i => $h) $map[strtolower(trim($h))] = $i;
                $rows = [];
                $line = 1;
                while (($data = fgetcsv($fh)) !== false) {
                    $line++;
                    // Build record depending on type
                    $row = ['line' => $line, 'raw' => $data, 'errors' => []];

                    if ($type === 'courses') {
                        $code = strtoupper(trim($data[$map['course_code']] ?? ($data[0] ?? '')));
                        $title = trim($data[$map['title']] ?? ($data[1] ?? ''));
                        $enroll = (int)($data[$map['enrollment']] ?? ($data[2] ?? 0));
                        $mm = normalize_bool($data[$map['multimedia_required']] ?? ($data[3] ?? '0'));
                        $dept = trim($data[$map['department']] ?? ($data[4] ?? '')) ?: null;
                        $row += compact('code','title','enroll','mm','dept');
                        if ($code === '') $row['errors'][] = 'Missing course_code';
                        if ($title === '') $row['errors'][] = 'Missing title';
                        if ($enroll < 0) $row['errors'][] = 'Enrollment negative';
                        // uniqueness check
                        if ($code !== '') {
                            $chk = $pdo->prepare("SELECT id FROM course WHERE course_code = :code LIMIT 1");
                            $chk->execute([':code'=>$code]);
                            if ($chk->fetch()) $row['errors'][] = 'Course code exists in DB';
                        }
                    }

                    if ($type === 'classrooms') {
                        $room = strtoupper(trim($data[$map['room_code']] ?? ($data[0] ?? '')));
                        $building = trim($data[$map['building']] ?? ($data[1] ?? '')) ?: null;
                        $capacity = (int)($data[$map['capacity']] ?? ($data[2] ?? 0));
                        $mm = normalize_bool($data[$map['multimedia_available']] ?? ($data[3] ?? '0'));
                        $notes = trim($data[$map['notes']] ?? ($data[4] ?? '')) ?: null;
                        $row += compact('room','building','capacity','mm','notes');
                        if ($room === '') $row['errors'][] = 'Missing room_code';
                        if ($capacity < 0) $row['errors'][] = 'Capacity negative';
                        if ($room !== '') {
                            $chk = $pdo->prepare("SELECT id FROM classroom WHERE room_code = :code LIMIT 1");
                            $chk->execute([':code'=>$room]);
                            if ($chk->fetch()) $row['errors'][] = 'Room code exists in DB';
                        }
                    }

                    if ($type === 'users') {
                        $name = trim($data[$map['name']] ?? ($data[0] ?? ''));
                        $email = strtolower(trim($data[$map['email']] ?? ($data[1] ?? '')));
                        $role = strtolower(trim($data[$map['role']] ?? ($data[2] ?? 'student')));
                        $faculty_code = trim($data[$map['faculty_code']] ?? ($data[3] ?? '')) ?: null;
                        $department = trim($data[$map['department']] ?? ($data[4] ?? '')) ?: null;
                        $designation = trim($data[$map['designation']] ?? ($data[5] ?? '')) ?: null;
                        $is_active = normalize_bool($data[$map['is_active']] ?? ($data[6] ?? '1'));
                        $row += compact('name','email','role','faculty_code','department','designation','is_active');
                        if ($name === '') $row['errors'][] = 'Missing name';
                        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) $row['errors'][] = 'Invalid email';
                        if (!in_array($role, ['admin','coordinator','faculty','student'])) $row['errors'][] = 'Invalid role';
                        // uniqueness
                        if ($email !== '') {
                            $chk = $pdo->prepare("SELECT id FROM users WHERE email = :email LIMIT 1");
                            $chk->execute([':email'=>$email]);
                            if ($chk->fetch()) $row['errors'][] = 'Email exists in DB';
                        }
                        if ($faculty_code) {
                            $chk = $pdo->prepare("SELECT id FROM users WHERE faculty_code = :f LIMIT 1");
                            $chk->execute([':f'=>$faculty_code]);
                            if ($chk->fetch()) $row['errors'][] = 'Faculty code exists in DB';
                        }
                    }

                    if ($type === 'timeslots') {
                        $day = trim($data[$map['day']] ?? ($data[0] ?? ''));
                        $start = normalize_time($data[$map['start_time']] ?? ($data[1] ?? ''));
                        $end = normalize_time($data[$map['end_time']] ?? ($data[2] ?? ''));
                        $label = trim($data[$map['label']] ?? ($data[3] ?? '')) ?: null;
                        $row += compact('day','start','end','label');
                        if ($day === '') $row['errors'][] = 'Missing day';
                        if (!$start) $row['errors'][] = 'Invalid start_time';
                        if (!$end) $row['errors'][] = 'Invalid end_time';
                        if ($start && $end && strtotime($start) >= strtotime($end)) $row['errors'][] = 'start_time must be before end_time';
                        // check identical exists
                        if ($day && $start && $end) {
                            $chk = $pdo->prepare("SELECT id FROM timeslot WHERE day = :day AND start_time = :s AND end_time = :e LIMIT 1");
                            $chk->execute([':day'=>$day, ':s'=>$start, ':e'=>$end]);
                            if ($chk->fetch()) $row['errors'][] = 'Identical timeslot exists in DB';
                            // overlap check (simple)
                            $chk2 = $pdo->prepare("SELECT id, start_time, end_time FROM timeslot WHERE day = :day");
                            $chk2->execute([':day'=>$day]);
                            while ($r2 = $chk2->fetch(PDO::FETCH_ASSOC)) {
                                if ($start < $r2['end_time'] && $r2['start_time'] < $end) {
                                    $row['errors'][] = "Overlaps existing slot ({$r2['start_time']}-{$r2['end_time']})";
                                    break;
                                }
                            }
                        }
                    }

                    $rows[] = $row;
                }
                fclose($fh);
                // store preview in session under type
                $_SESSION['import_preview'] = ['type'=>$type, 'rows'=>$rows, 'uploaded_name'=>$_FILES['csv_file']['name']];
                $success = 'CSV uploaded and preview generated. Review rows below.';
            }
        }
    }
}

// Commit preview
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'commit_import') {
    if (empty($_SESSION['import_preview'])) {
        $errors[] = 'No import preview to commit.';
    } else {
        $preview = $_SESSION['import_preview'];
        $type = $preview['type'];
        $rows = $preview['rows'] ?? [];
        $inserted = 0;
        try {
            $pdo->beginTransaction();
            if ($type === 'courses') {
                $ins = $pdo->prepare("INSERT INTO course (course_code, title, enrollment, multimedia_required, department, created_at) VALUES (:code, :title, :enroll, :mm, :dept, NOW())");
                foreach ($rows as $r) {
                    if (!empty($r['errors'])) continue;
                    $ins->execute([
                        ':code' => $r['code'],
                        ':title' => $r['title'],
                        ':enroll' => $r['enroll'],
                        ':mm' => $r['mm'],
                        ':dept' => $r['dept']
                    ]);
                    $inserted++;
                }
            } elseif ($type === 'classrooms') {
                $ins = $pdo->prepare("INSERT INTO classroom (room_code, building, capacity, multimedia_available, notes, created_at) VALUES (:code, :building, :capacity, :mm, :notes, NOW())");
                foreach ($rows as $r) {
                    if (!empty($r['errors'])) continue;
                    $ins->execute([
                        ':code' => $r['room'],
                        ':building' => $r['building'],
                        ':capacity' => $r['capacity'],
                        ':mm' => $r['mm'],
                        ':notes' => $r['notes']
                    ]);
                    $inserted++;
                }
            } elseif ($type === 'users') {
                // create users with a temporary random password
                $ins = $pdo->prepare("INSERT INTO users (name, email, password, role, faculty_code, department, designation, is_active, created_at) VALUES (:name, :email, :pass, :role, :fcode, :dept, :desig, :active, NOW())");
                foreach ($rows as $r) {
                    if (!empty($r['errors'])) continue;
                    $temp = bin2hex(random_bytes(6));
                    $hash = password_hash($temp, PASSWORD_BCRYPT);
                    $ins->execute([
                        ':name' => $r['name'],
                        ':email' => $r['email'],
                        ':pass' => $hash,
                        ':role' => $r['role'],
                        ':fcode' => $r['faculty_code'],
                        ':dept' => $r['department'],
                        ':desig' => $r['designation'],
                        ':active' => $r['is_active']
                    ]);
                    $inserted++;
                }
            } elseif ($type === 'timeslots') {
                $ins = $pdo->prepare("INSERT INTO timeslot (day, start_time, end_time, label, created_at) VALUES (:day, :start, :end, :label, NOW())");
                foreach ($rows as $r) {
                    if (!empty($r['errors'])) continue;
                    $ins->execute([
                        ':day' => $r['day'],
                        ':start' => $r['start'],
                        ':end' => $r['end'],
                        ':label' => $r['label']
                    ]);
                    $inserted++;
                }
            }
            $pdo->commit();
            audit($pdo, $adminId, 'import_committed', ['type'=>$type, 'inserted'=>$inserted, 'file'=>$_SESSION['import_preview']['uploaded_name'] ?? null]);
            unset($_SESSION['import_preview']);
            $success = "Import committed. Inserted {$inserted} rows.";
        } catch (Exception $ex) {
            $pdo->rollBack();
            $errors[] = 'Import failed: ' . $ex->getMessage();
        }
    }
}

// Load preview if exists
$preview = $_SESSION['import_preview'] ?? null;

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Imports — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f6f8fb; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .card { border-radius:10px; }
    .err { color:#c00; font-weight:600; }
    .mono { font-family:monospace; font-size:.9rem; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm mb-3">
    <div class="container">
      <a class="navbar-brand" href="index.php"><i class="fas fa-upload me-2"></i>Admin Imports</a>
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
      <div class="col-lg-6">
        <div class="card p-3 mb-3">
          <h5>Upload CSV for import</h5>
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="action" value="upload_preview">
            <div class="mb-2">
              <label class="form-label">Import type</label>
              <select name="import_type" class="form-select form-select-sm" required>
                <option value="">Select type</option>
                <?php foreach ($supported as $key => $hdr): ?>
                  <option value="<?php echo e($key); ?>" <?php if (($preview['type'] ?? '') === $key) echo 'selected'; ?>><?php echo ucfirst($key); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <label class="form-label">CSV file</label>
              <input type="file" name="csv_file" accept=".csv" class="form-control form-control-sm" required>
            </div>

            <div class="text-end">
              <button class="btn btn-sm btn-primary" type="submit">Upload & Preview</button>
            </div>
          </form>

          <div class="mt-3 small-muted">
            CSV files may include a header row. The page will attempt to map header names to expected columns. For users, role must be one of admin,coordinator,faculty,student.
          </div>
        </div>

        <?php if ($preview): ?>
          <div class="card p-3 mb-3">
            <h6>Preview from file: <?php echo e($preview['uploaded_name'] ?? 'uploaded.csv'); ?></h6>
            <div class="mb-2 small-muted">Type: <strong><?php echo e($preview['type']); ?></strong>. Rows: <?php echo count($preview['rows']); ?></div>

            <div style="max-height:360px; overflow:auto;">
              <table class="table table-sm table-striped">
                <thead>
                  <tr>
                    <th class="mono">Line</th>
                    <?php if ($preview['type'] === 'courses'): ?>
                      <th>Code</th><th>Title</th><th>Enroll</th><th>MM</th><th>Dept</th><th>Errors</th>
                    <?php elseif ($preview['type'] === 'classrooms'): ?>
                      <th>Room</th><th>Building</th><th>Capacity</th><th>MM</th><th>Notes</th><th>Errors</th>
                    <?php elseif ($preview['type'] === 'users'): ?>
                      <th>Name</th><th>Email</th><th>Role</th><th>Faculty code</th><th>Dept</th><th>Active</th><th>Errors</th>
                    <?php else: /* timeslots */ ?>
                      <th>Day</th><th>Start</th><th>End</th><th>Label</th><th>Errors</th>
                    <?php endif; ?>
                  </tr>
                </thead>
                <tbody>
                <?php foreach ($preview['rows'] as $r): ?>
                  <tr>
                    <td class="mono"><?php echo e($r['line']); ?></td>
                    <?php if ($preview['type'] === 'courses'): ?>
                      <td><?php echo e($r['code'] ?? ''); ?></td>
                      <td><?php echo e($r['title'] ?? ''); ?></td>
                      <td><?php echo e($r['enroll'] ?? ''); ?></td>
                      <td><?php echo ($r['mm'] ?? 0) ? 'Yes' : 'No'; ?></td>
                      <td><?php echo e($r['dept'] ?? ''); ?></td>
                      <td><?php if (!empty($r['errors'])) { foreach ($r['errors'] as $er) echo '<div class="err">'.e($er).'</div>'; } else { echo '<span class="text-success">OK</span>'; } ?></td>
                    <?php elseif ($preview['type'] === 'classrooms'): ?>
                      <td><?php echo e($r['room'] ?? ''); ?></td>
                      <td><?php echo e($r['building'] ?? ''); ?></td>
                      <td><?php echo e($r['capacity'] ?? ''); ?></td>
                      <td><?php echo ($r['mm'] ?? 0) ? 'Yes' : 'No'; ?></td>
                      <td><?php echo e($r['notes'] ?? ''); ?></td>
                      <td><?php if (!empty($r['errors'])) { foreach ($r['errors'] as $er) echo '<div class="err">'.e($er).'</div>'; } else { echo '<span class="text-success">OK</span>'; } ?></td>
                    <?php elseif ($preview['type'] === 'users'): ?>
                      <td><?php echo e($r['name'] ?? ''); ?></td>
                      <td><?php echo e($r['email'] ?? ''); ?></td>
                      <td><?php echo e($r['role'] ?? ''); ?></td>
                      <td><?php echo e($r['faculty_code'] ?? ''); ?></td>
                      <td><?php echo e($r['department'] ?? ''); ?></td>
                      <td><?php echo ($r['is_active'] ?? 1) ? 'Yes' : 'No'; ?></td>
                      <td><?php if (!empty($r['errors'])) { foreach ($r['errors'] as $er) echo '<div class="err">'.e($er).'</div>'; } else { echo '<span class="text-success">OK</span>'; } ?></td>
                    <?php else: ?>
                      <td><?php echo e($r['day'] ?? ''); ?></td>
                      <td><?php echo e(substr($r['start'] ?? '',0,5)); ?></td>
                      <td><?php echo e(substr($r['end'] ?? '',0,5)); ?></td>
                      <td><?php echo e($r['label'] ?? ''); ?></td>
                      <td><?php if (!empty($r['errors'])) { foreach ($r['errors'] as $er) echo '<div class="err">'.e($er).'</div>'; } else { echo '<span class="text-success">OK</span>'; } ?></td>
                    <?php endif; ?>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
            </div>

            <div class="mt-2 d-flex gap-2">
              <form method="post" onsubmit="return confirm('Commit import? This will insert valid rows into the database.');">
                <input type="hidden" name="action" value="commit_import">
                <button class="btn btn-sm btn-primary" type="submit">Commit import</button>
              </form>
              <form method="post">
                <input type="hidden" name="action" value="clear_preview">
                <button class="btn btn-sm btn-outline-secondary" type="submit">Clear preview</button>
              </form>
            </div>
          </div>
        <?php endif; ?>

      </div>

      <div class="col-lg-6">
        <div class="card p-3 mb-3">
          <h5>Instructions & Samples</h5>
          <ul class="small-muted mb-0">
            <li>Courses header example: course_code,title,enrollment,multimedia_required,department</li>
            <li>Classrooms header example: room_code,building,capacity,multimedia_available,notes</li>
            <li>Users header example: name,email,role,faculty_code,department,designation,is_active</li>
            <li>Timeslots header example: day,start_time,end_time,label</li>
            <li>Boolean fields accept 1/0, yes/no, true/false.</li>
            <li>Times use HH:MM or HH:MM:SS. Days are text (Monday..Sunday).</li>
          </ul>
        </div>

        <div class="card p-3 mb-3">
          <h6>Warnings</h6>
          <ul class="small-muted mb-0">
            <li>Rows with validation errors are not inserted on commit.</li>
            <li>Users created by import receive a temporary password (not shown). In production, send a secure invite instead of bulk setting passwords.</li>
            <li>Always review preview before committing. Commits are transactional and auditable.</li>
          </ul>
        </div>

        <div class="card p-3">
          <h6>Next steps</h6>
          <ul class="small-muted mb-0">
            <li>After committing, review created records in respective admin pages (courses, classrooms, users, timeslots).</li>
            <li>If you need CSV export templates, I can add downloadable samples per type.</li>
          </ul>
        </div>
      </div>
    </div>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
