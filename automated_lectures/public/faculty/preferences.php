<?php
// public/faculty/preferences.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'faculty') {
    header('Location: ../login.php');
    exit;
}

$facultyId = (int)$_SESSION['user_id'];
$errors = [];
$success = '';

// Fetch faculty
$stmt = $pdo->prepare("SELECT id, name, faculty_code, department, designation FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $facultyId]);
$faculty = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$faculty) {
    die('Faculty not found');
}

// Fetch all courses (order by department then course_code)
$coursesStmt = $pdo->query("SELECT id, course_code, title, department FROM course ORDER BY department, course_code");
$courses = $coursesStmt->fetchAll(PDO::FETCH_ASSOC);

// Fetch existing preferences for this faculty (map by course_id)
$prefStmt = $pdo->prepare("SELECT course_id, pref_rank FROM faculty_preference WHERE faculty_id = :fid");
$prefStmt->execute([':fid' => $facultyId]);
$existing = $prefStmt->fetchAll(PDO::FETCH_KEY_PAIR); // course_id => pref_rank

// Handle form submit
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_prefs'])) {
    // Expecting inputs like rank[<course_id>] => integer or empty
    $ranks = $_POST['rank'] ?? [];
    // Normalize: keep only numeric ranks
    $clean = [];
    foreach ($ranks as $cid => $val) {
        $cid = (int)$cid;
        $val = trim($val);
        if ($val === '') continue; // skip empty -> means no preference
        if (!ctype_digit($val)) {
            $errors[] = "Rank for course ID {$cid} must be a positive integer.";
            continue;
        }
        $rankInt = (int)$val;
        if ($rankInt <= 0) {
            $errors[] = "Rank for course ID {$cid} must be greater than zero.";
            continue;
        }
        $clean[$cid] = $rankInt;
    }

    // Validate no duplicate ranks
    $ranksOnly = array_values($clean);
    if (count($ranksOnly) !== count(array_unique($ranksOnly))) {
        $errors[] = "Duplicate preference ranks found. Each rank number must be unique.";
    }

    // Optionally limit preferences count (configurable)
    $maxPrefs = 20;
    if (count($clean) > $maxPrefs) {
        $errors[] = "You may set at most {$maxPrefs} preferences.";
    }

    if (empty($errors)) {
        // Use transaction: delete existing preferences for those courses submitted, then insert/update
        try {
            $pdo->beginTransaction();

            // Strategy: remove all existing preferences for this faculty and re-insert submitted ones
            $del = $pdo->prepare("DELETE FROM faculty_preference WHERE faculty_id = :fid");
            $del->execute([':fid' => $facultyId]);

            if (!empty($clean)) {
                $ins = $pdo->prepare("INSERT INTO faculty_preference (faculty_id, course_id, pref_rank, created_at) VALUES (:fid, :cid, :rank, NOW())");
                foreach ($clean as $cid => $rankInt) {
                    $ins->execute([':fid' => $facultyId, ':cid' => $cid, ':rank' => $rankInt]);
                }
            }

            $pdo->commit();
            $success = "Preferences saved successfully.";
            // refresh existing map
            $existing = $clean;
        } catch (Exception $e) {
            $pdo->rollBack();
            $errors[] = "Failed to save preferences: " . $e->getMessage();
        }
    }
}
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>My Preferences — Faculty</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    .small-muted { color:#6c757d; font-size:.9rem; }
    .pref-input { width:90px; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <span class="me-3"><?php echo htmlspecialchars($faculty['name']); ?></span>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-sign-out-alt"></i> Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4>My Course Preferences</h4>
      <div>
        <a href="index.php" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left me-1"></i> Dashboard</a>
      </div>
    </div>

    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $e) echo "<li>".htmlspecialchars($e)."</li>"; ?></ul></div>
    <?php endif; ?>

    <p class="small-muted">Enter a numeric rank for courses you prefer (1 = highest). Leave blank to skip a course. Avoid duplicate ranks.</p>

    <form method="post">
      <div class="card mb-3">
        <div class="card-body p-2">
          <div class="row g-2 align-items-center fw-bold border-bottom py-2">
            <div class="col-1 text-center">#</div>
            <div class="col-3">Course Code</div>
            <div class="col-5">Title</div>
            <div class="col-3 text-center">Your Rank</div>
          </div>

          <?php $i = 1; foreach ($courses as $c): ?>
            <div class="row g-2 align-items-center py-2 border-bottom">
              <div class="col-1 text-center"><?php echo $i++; ?></div>
              <div class="col-3"><?php echo htmlspecialchars($c['course_code']); ?></div>
              <div class="col-5"><?php echo htmlspecialchars($c['title']); ?> <span class="d-block small-muted"><?php echo htmlspecialchars($c['department']); ?></span></div>
              <div class="col-3 text-center">
                <input type="text" name="rank[<?php echo (int)$c['id']; ?>]" value="<?php echo isset($existing[$c['id']]) ? htmlspecialchars($existing[$c['id']]) : ''; ?>" class="form-control form-control-sm pref-input mx-auto" placeholder="e.g. 1">
              </div>
            </div>
          <?php endforeach; ?>

        </div>
      </div>

      <div class="d-flex justify-content-between">
        <div class="small-muted">Max preferences allowed: <?php echo $maxPrefs ?? 20; ?></div>
        <div>
          <a href="index.php" class="btn btn-outline-secondary me-2">Cancel</a>
          <button type="submit" name="save_prefs" class="btn btn-primary">Save Preferences</button>
        </div>
      </div>
    </form>
  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
