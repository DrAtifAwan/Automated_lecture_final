<?php
// public/faculty/assignments.php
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

// Fetch faculty info
$stmt = $pdo->prepare("SELECT id, name, faculty_code, department FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $facultyId]);
$faculty = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$faculty) {
    die('Faculty not found.');
}

// Fetch assigned courses (from course_assignment). Left join course details.
$assignStmt = $pdo->prepare("
  SELECT ca.id AS assign_id, c.id AS course_id, c.course_code, c.title, c.enrollment, c.multimedia_required, ca.assigned_at
  FROM course_assignment ca
  JOIN course c ON c.id = ca.course_id
  WHERE ca.faculty_id = :fid
  ORDER BY ca.assigned_at DESC
");
$assignStmt->execute([':fid' => $facultyId]);
$assignments = $assignStmt->fetchAll(PDO::FETCH_ASSOC);

// For each assigned course, fetch scheduled lectures (lecture_schedule entries)
$scheduleMap = [];
if (!empty($assignments)) {
    $courseIds = array_column($assignments, 'course_id');
    $placeholders = implode(',', array_fill(0, count($courseIds), '?'));
    $sql = "
      SELECT ls.id, ls.course_id, ls.classroom_id, ls.timeslot_id,
             c.course_code, c.title,
             cr.room_code, t.day, t.start_time, t.end_time
      FROM lecture_schedule ls
      JOIN course c ON c.id = ls.course_id
      JOIN classroom cr ON cr.id = ls.classroom_id
      JOIN timeslot t ON t.id = ls.timeslot_id
      WHERE ls.course_id IN ($placeholders) AND ls.faculty_id = ?
      ORDER BY FIELD(t.day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), t.start_time
    ";
    $params = array_merge($courseIds, [$facultyId]);
    $schStmt = $pdo->prepare($sql);
    $schStmt->execute($params);
    $srows = $schStmt->fetchAll(PDO::FETCH_ASSOC);
    foreach ($srows as $r) {
        $scheduleMap[$r['course_id']][] = $r;
    }
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>My Assignments — Faculty</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    body { background:#f7f9fc; font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial; }
    .card-hover { transition: transform .08s ease, box-shadow .08s ease; cursor: default; }
    .card-hover:hover { transform: translateY(-4px); box-shadow:0 8px 30px rgba(10,20,40,0.06); }
    .small-muted { color:#6c757d; font-size:.9rem; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm">
    <div class="container">
      <a class="navbar-brand" href="../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <span class="me-3"><?php echo htmlspecialchars($faculty['name']); ?></span>
        <a href="../logout.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-sign-out-alt me-1"></i> Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-4">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h4>My Assignments</h4>
      <div>
        <a href="index.php" class="btn btn-secondary btn-sm me-2"><i class="fas fa-arrow-left me-1"></i> Dashboard</a>
        <a href="preferences.php" class="btn btn-outline-primary btn-sm"><i class="fas fa-star me-1"></i> Preferences</a>
      </div>
    </div>

    <?php if ($success): ?>
      <div class="alert alert-success"><?php echo htmlspecialchars($success); ?></div>
    <?php endif; ?>
    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $e) echo "<li>".htmlspecialchars($e)."</li>"; ?></ul></div>
    <?php endif; ?>

    <?php if (empty($assignments)): ?>
      <div class="card mb-3">
        <div class="card-body">
          <p class="mb-0 small-muted">No course assignments found yet. When admin runs assignment you will see assigned courses here.</p>
        </div>
      </div>
    <?php else: ?>
      <div class="row g-3">
        <?php foreach ($assignments as $a): ?>
          <div class="col-md-6">
            <div class="card card-hover h-100">
              <div class="card-body">
                <div class="d-flex justify-content-between">
                  <div>
                    <h5 class="card-title mb-1"><?php echo htmlspecialchars($a['course_code']); ?></h5>
                    <p class="mb-1"><?php echo htmlspecialchars($a['title']); ?></p>
                    <div class="small-muted">Enrollment: <?php echo (int)$a['enrollment']; ?> · Multimedia: <?php echo $a['multimedia_required'] ? 'Yes' : 'No'; ?></div>
                  </div>
                  <div class="text-end">
                    <div class="small-muted">Assigned</div>
                    <div><?php echo date('d M Y', strtotime($a['assigned_at'])); ?></div>
                  </div>
                </div>

                <hr>

                <h6 class="mb-2">Scheduled Lectures</h6>
                <?php if (empty($scheduleMap[$a['course_id']])): ?>
                  <div class="small-muted">No scheduled lectures yet for this course.</div>
                <?php else: ?>
                  <ul class="list-unstyled mb-0">
                    <?php foreach ($scheduleMap[$a['course_id']] as $s): ?>
                      <li class="mb-2">
                        <strong><?php echo htmlspecialchars($s['day']); ?></strong>
                        &nbsp;|&nbsp; <?php echo substr($s['start_time'],0,5); ?> - <?php echo substr($s['end_time'],0,5); ?>
                        &nbsp;·&nbsp; Room: <?php echo htmlspecialchars($s['room_code']); ?>
                        <div class="mt-1">
                          <a href="../scheduler/schedule.php?view=slot&id=<?php echo (int)$s['id']; ?>" class="btn btn-sm btn-outline-secondary">View Slot</a>
                          <a href="profile.php" class="btn btn-sm btn-outline-primary">Contact Coordinator</a>
                        </div>
                      </li>
                    <?php endforeach; ?>
                  </ul>
                <?php endif; ?>

              </div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

  </div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
