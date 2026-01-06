<?php
// public/faculty/availability.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control: only logged-in faculty
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'faculty') {
    header('Location: ../login.php');
    exit;
}

$facultyId = (int) $_SESSION['user_id'];
$errors = [];
$success = '';

// Fetch faculty basic info
$stmt = $pdo->prepare("SELECT id, name, faculty_code FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $facultyId]);
$faculty = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$faculty) {
    die('Faculty not found.');
}

// Load timeslots grouped by day
$timeslotStmt = $pdo->query("SELECT id, day, start_time, end_time FROM timeslot ORDER BY FIELD(day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), start_time");
$timeslotsRaw = $timeslotStmt->fetchAll(PDO::FETCH_ASSOC);
$days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

// Build a map day => [ timeslot rows... ]
$timeslotsByDay = [];
foreach ($timeslotsRaw as $t) {
    $timeslotsByDay[$t['day']][] = $t;
}

// Load existing availability for this faculty (set of timeslot_id)
$availStmt = $pdo->prepare("SELECT timeslot_id FROM faculty_availability WHERE faculty_id = :fid");
$availStmt->execute([':fid' => $facultyId]);
$existing = $availStmt->fetchAll(PDO::FETCH_COLUMN, 0);
$existingMap = array_flip(array_map('intval', $existing)); // quick isset checks

// Handle POST save
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_availability'])) {
    // Expecting input as availability[] = timeslot_id
    $selected = $_POST['availability'] ?? [];
    // Normalize selected ids as ints and filter invalid
    $validIds = [];
    foreach ($selected as $tid) {
        $tid = (int)$tid;
        if ($tid > 0) $validIds[$tid] = true;
    }

    // Validate that provided IDs exist in timeslot table
    if (!empty($validIds)) {
        $placeholders = implode(',', array_fill(0, count($validIds), '?'));
        $checkStmt = $pdo->prepare("SELECT id FROM timeslot WHERE id IN ($placeholders)");
        $checkStmt->execute(array_keys($validIds));
        $found = $checkStmt->fetchAll(PDO::FETCH_COLUMN, 0);
        $foundMap = array_flip(array_map('intval', $found));
        foreach (array_keys($validIds) as $tid) {
            if (!isset($foundMap[$tid])) {
                $errors[] = "Invalid timeslot selected (id: {$tid}).";
                break;
            }
        }
    }

    if (empty($errors)) {
        try {
            $pdo->beginTransaction();
            // Delete all existing availability for this faculty
            $del = $pdo->prepare("DELETE FROM faculty_availability WHERE faculty_id = :fid");
            $del->execute([':fid' => $facultyId]);

            // Insert new selections
            if (!empty($validIds)) {
                $ins = $pdo->prepare("INSERT INTO faculty_availability (faculty_id, timeslot_id, created_at) VALUES (:fid, :tid, NOW())");
                foreach (array_keys($validIds) as $tid) {
                    $ins->execute([':fid' => $facultyId, ':tid' => $tid]);
                }
            }

            $pdo->commit();
            $success = 'Availability saved successfully.';
            // refresh existingMap
            $existingMap = array_flip(array_map('intval', array_keys($validIds)));
        } catch (Exception $e) {
            $pdo->rollBack();
            $errors[] = 'Failed to save availability: ' . $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Availability — Faculty</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f7f9fc; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .slot-box { border-radius:8px; padding:12px; background:#fff; box-shadow:0 6px 18px rgba(15,30,60,0.04); }
    .timeslot-item { display:flex; align-items:center; gap:10px; padding:6px 0; }
    .day-header { display:flex; justify-content:space-between; align-items:center; }
    .small-muted { color:#6c757d; font-size:.9rem; }
    .select-all-day { cursor:pointer; color:#0d6efd; text-decoration:underline; font-size:.9rem; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="../../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <span class="me-3"><?php echo htmlspecialchars($faculty['name']); ?></span>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4>My Availability</h4>
      <div>
        <a href="index.php" class="btn btn-secondary btn-sm me-2"><i class="fas fa-arrow-left me-1"></i> Dashboard</a>
        <button class="btn btn-outline-primary btn-sm" id="selectAll">Select All</button>
        <button class="btn btn-outline-danger btn-sm" id="clearAll">Clear All</button>
      </div>
    </div>

    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $e) echo '<li>'.htmlspecialchars($e).'</li>'; ?></ul></div>
    <?php endif; ?>

    <p class="small-muted">Select timeslots when you are available to teach. Scheduler uses these selections to avoid assigning you to unavailable slots.</p>

    <form method="post" id="availabilityForm">
      <input type="hidden" name="save_availability" value="1">
      <div class="row g-3">
        <?php foreach ($days as $day): ?>
          <div class="col-md-6">
            <div class="slot-box">
              <div class="day-header mb-2">
                <div><strong><?php echo $day; ?></strong></div>
                <div class="select-all-day" data-day="<?php echo $day; ?>">Toggle Day</div>
              </div>

              <?php if (empty($timeslotsByDay[$day])): ?>
                <div class="small-muted">No timeslots defined for <?php echo $day; ?>.</div>
              <?php else: ?>
                <?php foreach ($timeslotsByDay[$day] as $t): 
                  $checked = isset($existingMap[(int)$t['id']]) ? 'checked' : '';
                  $label = substr($t['start_time'],0,5) . ' - ' . substr($t['end_time'],0,5);
                ?>
                  <div class="timeslot-item">
                    <div class="form-check">
                      <input class="form-check-input timeslot-checkbox" type="checkbox" name="availability[]" id="ts-<?php echo $t['id']; ?>" value="<?php echo $t['id']; ?>" data-day="<?php echo $day; ?>" <?php echo $checked; ?>>
                    </div>
                    <label class="form-check-label" for="ts-<?php echo $t['id']; ?>">
                      <strong><?php echo htmlspecialchars($label); ?></strong>
                      <div class="small-muted"><?php echo htmlspecialchars($label); ?></div>
                    </label>
                  </div>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="mt-4 d-flex justify-content-end">
        <button type="submit" class="btn btn-primary">Save Availability</button>
      </div>
    </form>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
  // Select/Deselect all timeslots
  document.getElementById('selectAll').addEventListener('click', function(){
    document.querySelectorAll('.timeslot-checkbox').forEach(cb => cb.checked = true);
  });
  document.getElementById('clearAll').addEventListener('click', function(){
    document.querySelectorAll('.timeslot-checkbox').forEach(cb => cb.checked = false);
  });

  // Toggle per-day: if at least one unchecked, check all; otherwise uncheck all
  document.querySelectorAll('.select-all-day').forEach(link => {
    link.addEventListener('click', function(){
      const day = this.getAttribute('data-day');
      const boxes = Array.from(document.querySelectorAll('.timeslot-checkbox[data-day="'+day+'"]'));
      if (boxes.length === 0) return;
      const allChecked = boxes.every(b => b.checked);
      boxes.forEach(b => b.checked = !allChecked);
    });
  });
</script>
</body>
</html>
