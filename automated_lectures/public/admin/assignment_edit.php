<?php
// public/admin/assignment_edit.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

$courseId = (int)($_GET['course_id'] ?? 0);
$errors = [];
$info = '';

// Load course
if ($courseId <= 0) {
    $errors[] = 'No course selected. Use ?course_id=ID.';
} else {
    $stmt = $pdo->prepare("SELECT id, course_code, title, enrollment, multimedia_required, department FROM course WHERE id = :id");
    $stmt->execute([':id'=>$courseId]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) $errors[] = 'Course not found.';
}

// load current assignment (if any)
$assignment = null;
if (empty($errors)) {
    $stmt = $pdo->prepare("SELECT ca.id, ca.faculty_id, u.name as faculty_name FROM course_assignment ca LEFT JOIN users u ON u.id = ca.faculty_id WHERE ca.course_id = :cid LIMIT 1");
    $stmt->execute([':cid'=>$courseId]);
    $assignment = $stmt->fetch(PDO::FETCH_ASSOC);
}

// load current lecture_schedule rows for this course
$lectures = [];
if (empty($errors)) {
    $stmt = $pdo->prepare("SELECT ls.id, ls.timeslot_id, t.day, t.start_time, t.end_time, t.label, ls.classroom_id, cr.room_code FROM lecture_schedule ls LEFT JOIN timeslot t ON t.id = ls.timeslot_id LEFT JOIN classroom cr ON cr.id = ls.classroom_id WHERE ls.course_id = :cid ORDER BY t.day, t.start_time");
    $stmt->execute([':cid'=>$courseId]);
    $lectures = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// load faculty list (active)
$faculty = [];
if (empty($errors)) {
    $stmt = $pdo->query("SELECT id, name, email FROM users WHERE role = 'faculty' AND is_active = 1 ORDER BY name");
    $faculty = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// load timeslots
$timeslots = [];
if (empty($errors)) {
    $stmt = $pdo->query("SELECT id, day, start_time, end_time, label FROM timeslot ORDER BY FIELD(day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), start_time");
    $timeslots = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// load classrooms
$classrooms = [];
if (empty($errors)) {
    $stmt = $pdo->query("SELECT id, room_code, capacity, multimedia_available FROM classroom ORDER BY capacity DESC");
    $classrooms = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Assignment Editor — Admin</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <style>.mono{font-family:monospace}</style>
</head>
<body>
<nav class="navbar navbar-light bg-white shadow-sm mb-3">
  <div class="container">
    <a class="navbar-brand" href="index.php">Admin Console</a>
    <div>
      <a class="btn btn-outline-secondary btn-sm" href="scheduler_preview.php">Scheduler</a>
      <a class="btn btn-outline-secondary btn-sm" href="index.php">Dashboard</a>
      <a class="btn btn-outline-secondary btn-sm" href="../logout.php">Logout</a>
    </div>
  </div>
</nav>

<div class="container">
  <?php if (!empty($errors)): ?>
    <div class="alert alert-danger"><?php foreach($errors as $er) echo '<div>'.e($er).'</div>'; ?></div>
  <?php else: ?>
    <div class="card mb-3 p-3">
      <h5>Course</h5>
      <div class="row">
        <div class="col-md-8">
          <div><strong class="mono"><?php echo e($course['course_code']); ?></strong> — <?php echo e($course['title']); ?></div>
          <div class="small text-muted">Enrollment: <?php echo e($course['enrollment']); ?> · Multimedia required: <?php echo $course['multimedia_required'] ? 'Yes' : 'No'; ?></div>
        </div>
        <div class="col-md-4 text-end">
          <a class="btn btn-sm btn-outline-secondary" href="courses.php">Back to Courses</a>
        </div>
      </div>
    </div>

    <div class="row g-3">
      <div class="col-lg-6">
        <div class="card p-3 mb-3">
          <h6>Current assignment</h6>
          <?php if ($assignment): ?>
            <div><strong class="mono"><?php echo e($assignment['faculty_id']); ?></strong> — <?php echo e($assignment['faculty_name'] ?? '(no name)'); ?></div>
            <form id="unassignForm" method="post" action="assignment_api.php" class="mt-2">
              <input type="hidden" name="action" value="unassign_course">
              <input type="hidden" name="course_id" value="<?php echo e($courseId); ?>">
              <button class="btn btn-sm btn-outline-danger" type="submit" onclick="return confirm('Unassign faculty from this course?');">Unassign</button>
            </form>
          <?php else: ?>
            <div class="small-muted">No faculty assigned yet.</div>
          <?php endif; ?>

          <hr>
          <h6>Assign faculty</h6>
          <form id="assignForm" method="post" action="assignment_api.php">
            <input type="hidden" name="action" value="assign_course">
            <input type="hidden" name="course_id" value="<?php echo e($courseId); ?>">
            <div class="mb-2">
              <label class="form-label">Faculty</label>
              <select name="faculty_id" class="form-select form-select-sm" required>
                <option value="">Select faculty</option>
                <?php foreach ($faculty as $f): ?>
                  <option value="<?php echo e($f['id']); ?>" <?php if (!empty($assignment) && $assignment['faculty_id']==$f['id']) echo 'selected'; ?>><?php echo e($f['name']); ?> (<?php echo e($f['id']); ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <button type="button" id="assignValidate" class="btn btn-sm btn-primary">Validate assignment</button>
              <button type="submit" class="btn btn-sm btn-success">Assign</button>
            </div>

            <div id="assignResult" class="mt-2"></div>
          </form>
        </div>

        <div class="card p-3">
          <h6>Existing lecture schedule for this course</h6>
          <?php if (empty($lectures)): ?>
            <div class="small-muted">No lecture schedule created yet.</div>
          <?php else: ?>
            <table class="table table-sm">
              <thead><tr><th>Timeslot</th><th>Room</th><th></th></tr></thead>
              <tbody>
                <?php foreach ($lectures as $l): ?>
                  <tr>
                    <td><?php echo e($l['day'].' '.substr($l['start_time'],0,5).' - '.substr($l['end_time'],0,5)); ?><?php if ($l['label']) echo ' — '.e($l['label']); ?></td>
                    <td class="mono"><?php echo e($l['room_code'] ?? $l['classroom_id']); ?></td>
                    <td>
                      <form method="post" action="assignment_api.php" style="display:inline;">
                        <input type="hidden" name="action" value="delete_lecture">
                        <input type="hidden" name="lecture_id" value="<?php echo e($l['id']); ?>">
                        <button class="btn btn-sm btn-outline-danger" type="submit" onclick="return confirm('Delete this lecture schedule row?');">Delete</button>
                      </form>
                    </td>
                  </tr>
                <?php endforeach; ?>
              </tbody>
            </table>
          <?php endif; ?>
        </div>
      </div>

      <div class="col-lg-6">
        <div class="card p-3 mb-3">
          <h6>Create/Move lecture (place a lecture into timeslot + room)</h6>
          <form id="placeForm" method="post" action="assignment_api.php">
            <input type="hidden" name="action" value="apply_placement">
            <input type="hidden" name="course_id" value="<?php echo e($courseId); ?>">

            <div class="mb-2">
              <label class="form-label">Faculty (assigned or choose)</label>
              <select name="faculty_id" class="form-select form-select-sm" required>
                <option value="">Select faculty</option>
                <?php foreach ($faculty as $f): ?>
                  <option value="<?php echo e($f['id']); ?>" <?php if (!empty($assignment) && $assignment['faculty_id']==$f['id']) echo 'selected'; ?>><?php echo e($f['name']); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <label class="form-label">Timeslot</label>
              <select name="timeslot_id" class="form-select form-select-sm" required>
                <option value="">Select timeslot</option>
                <?php foreach ($timeslots as $ts): ?>
                  <option value="<?php echo e($ts['id']); ?>"><?php echo e($ts['day'].' '.substr($ts['start_time'],0,5).' - '.substr($ts['end_time'],0,5).' '.($ts['label'] ? '('.$ts['label'].')' : '')); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <label class="form-label">Classroom</label>
              <select name="classroom_id" class="form-select form-select-sm" required>
                <option value="">Select classroom</option>
                <?php foreach ($classrooms as $cr): ?>
                  <option value="<?php echo e($cr['id']); ?>"><?php echo e($cr['room_code'].' — cap:'.$cr['capacity'].' mm:'.($cr['multimedia_available']? 'Y':'N')); ?></option>
                <?php endforeach; ?>
              </select>
            </div>

            <div class="mb-2">
              <button type="button" id="validatePlacement" class="btn btn-sm btn-primary">Validate placement</button>
              <button type="submit" class="btn btn-sm btn-success">Apply placement</button>
            </div>

            <div id="placementResult" class="mt-2"></div>
          </form>
        </div>

        <div class="card p-3">
          <h6>Validation rules</h6>
          <ul class="small-muted mb-0">
            <li>Room capacity must be >= course enrollment.</li>
            <li>If course requires multimedia, selected room must have multimedia_available.</li>
            <li>Faculty and room must not be booked for the same timeslot.</li>
            <li>API will return detailed errors before applying changes.</li>
          </ul>
        </div>
      </div>
    </div>
  <?php endif; ?>
</div>

<script>
document.getElementById('assignValidate')?.addEventListener('click', function(){
  const form = document.getElementById('assignForm');
  const fd = new FormData(form);
  fd.set('action','validate_assign');
  fetch('assignment_api.php', {method:'POST', body:fd})
    .then(r=>r.json()).then(j=>{
      const el = document.getElementById('assignResult');
      if (j.ok) el.innerHTML = '<div class="alert alert-success">OK — assignment valid</div>';
      else el.innerHTML = '<div class="alert alert-danger">'+(j.errors||[]).map(x=>x).join('<br>')+'</div>';
    }).catch(err=> alert('Request failed: '+err));
});

document.getElementById('validatePlacement')?.addEventListener('click', function(){
  const form = document.getElementById('placeForm');
  const fd = new FormData(form);
  fd.set('action','validate_placement');
  fetch('assignment_api.php', {method:'POST', body:fd})
    .then(r=>r.json()).then(j=>{
      const el = document.getElementById('placementResult');
      if (j.ok) el.innerHTML = '<div class="alert alert-success">OK — placement valid</div>';
      else el.innerHTML = '<div class="alert alert-danger">'+(j.errors||[]).map(x=>x).join('<br>')+'</div>';
    }).catch(err=> alert('Request failed: '+err));
});
</script>
</body>
</html>
