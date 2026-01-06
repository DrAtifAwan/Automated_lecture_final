<?php
// public/scheduler/slot.php
// Slot detail page + "request change" action
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control: logged-in users only
if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

$uid = (int) $_SESSION['user_id'];
$role = $_SESSION['role'] ?? '';

// Validate incoming id
$scheduleId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($scheduleId <= 0) {
    http_response_code(400);
    echo "Invalid slot id.";
    exit;
}

// Fetch schedule row with joins
$sql = "
  SELECT ls.id AS schedule_id,
         ls.course_id, ls.faculty_id, ls.classroom_id, ls.timeslot_id, ls.created_at,
         c.course_code, c.title AS course_title, c.enrollment, c.multimedia_required,
         u.name AS faculty_name, u.email AS faculty_email, u.faculty_code,
         cr.room_code, cr.building, cr.capacity AS room_capacity, cr.multimedia_available,
         t.day, t.start_time, t.end_time
  FROM lecture_schedule ls
  JOIN course c ON c.id = ls.course_id
  JOIN users u ON u.id = ls.faculty_id
  JOIN classroom cr ON cr.id = ls.classroom_id
  JOIN timeslot t ON t.id = ls.timeslot_id
  WHERE ls.id = :sid
  LIMIT 1
";
$stmt = $pdo->prepare($sql);
$stmt->execute([':sid' => $scheduleId]);
$slot = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$slot) {
    http_response_code(404);
    echo "Slot not found.";
    exit;
}

// Permission check:
// - admin may view any
// - coordinator may view any (optional policy)
// - faculty may view only if they are assigned to this slot
$allowed = false;
if ($role === 'admin' || $role === 'coordinator') $allowed = true;
if ($role === 'faculty' && $uid === (int)$slot['faculty_id']) $allowed = true;

if (!$allowed) {
    http_response_code(403);
    echo "You are not authorized to view this slot.";
    exit;
}

// Conflict checks:
// 1) Room double-booking: find other lecture_schedule entries with same classroom_id and timeslot_id (except this slot)
$conflicts = ['room_conflicts' => [], 'faculty_conflicts' => []];

$confRoomStmt = $pdo->prepare("
  SELECT ls.id, c.course_code, c.title, u.name AS faculty_name, cr.room_code
  FROM lecture_schedule ls
  JOIN course c ON c.id = ls.course_id
  JOIN users u ON u.id = ls.faculty_id
  JOIN classroom cr ON cr.id = ls.classroom_id
  WHERE ls.classroom_id = :cid AND ls.timeslot_id = :tid AND ls.id <> :sid
");
$confRoomStmt->execute([':cid' => $slot['classroom_id'], ':tid' => $slot['timeslot_id'], ':sid' => $scheduleId]);
$conflicts['room_conflicts'] = $confRoomStmt->fetchAll(PDO::FETCH_ASSOC);

// 2) Faculty double-booking: same faculty assigned to another slot at same timeslot (except this slot)
$confFacStmt = $pdo->prepare("
  SELECT ls.id, c.course_code, c.title, cr.room_code
  FROM lecture_schedule ls
  JOIN course c ON c.id = ls.course_id
  JOIN classroom cr ON cr.id = ls.classroom_id
  WHERE ls.faculty_id = :fid AND ls.timeslot_id = :tid AND ls.id <> :sid
");
$confFacStmt->execute([':fid' => $slot['faculty_id'], ':tid' => $slot['timeslot_id'], ':sid' => $scheduleId]);
$conflicts['faculty_conflicts'] = $confFacStmt->fetchAll(PDO::FETCH_ASSOC);

// 3) Capacity / multimedia warnings
$capacity_issue = ((int)$slot['enrollment'] > (int)$slot['room_capacity']);
$multimedia_issue = ((int)$slot['multimedia_required'] === 1 && (int)$slot['multimedia_available'] === 0);

// Handle POST: request change
$requestSuccess = '';
$requestErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_change'])) {
    $reason = trim($_POST['reason'] ?? '');
    if ($reason === '') $requestErrors[] = 'Please provide a reason for the change request.';
    if (empty($requestErrors)) {
        // Save into audit_log table as a change request (context includes schedule id and reason)
        $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
        $context = json_encode([
            'type' => 'change_request',
            'schedule_id' => $scheduleId,
            'reason' => $reason,
            'timestamp' => date('c')
        ]);
        $ok = $ins->execute([
            ':uid' => $uid,
            ':action' => 'change_request',
            ':context' => $context,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? null
        ]);
        if ($ok) {
            // optional: create scheduler_runs entry or notification later by admin
            $requestSuccess = 'Your change request has been submitted. Admin will review it shortly.';
        } else {
            $requestErrors[] = 'Failed to submit request. Try again later.';
        }
    }
}

// Simple helper for escaping
function e($v){ return htmlspecialchars($v, ENT_QUOTES, 'UTF-8'); }

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Slot Details — Schedule</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    .small-muted { color:#6c757d; }
    .warning { background:#fff7e6; border-left:4px solid #ffcc00; padding:10px; border-radius:4px; }
    .danger { background:#fff0f0; border-left:4px solid #ff4d4d; padding:10px; border-radius:4px; }
    .ok { background:#f3fff6; border-left:4px solid #28a745; padding:10px; border-radius:4px; }
  </style>
</head>
<body>
  <nav class="navbar navbar-light bg-white shadow-sm mb-3">
    <div class="container">
      <a class="navbar-brand" href="../../index.php"><i class="fas fa-calendar-alt me-2"></i>AutoTimetable</a>
      <div>
        <a href="../faculty/index.php" class="btn btn-outline-secondary btn-sm me-2">Faculty Dashboard</a>
        <a href="../../logout.php" class="btn btn-outline-danger btn-sm">Logout</a>
      </div>
    </div>
  </nav>

  <div class="container py-3">
    <div class="row g-3">
      <div class="col-lg-8">
        <div class="card mb-3">
          <div class="card-body">
            <h4 class="mb-2">Slot Details</h4>
            <div class="row">
              <div class="col-sm-6">
                <strong>Course</strong>
                <div><?php echo e($slot['course_code']); ?> — <?php echo e($slot['course_title']); ?></div>
                <div class="small-muted">Enrollment: <?php echo (int)$slot['enrollment']; ?> · Multimedia required: <?php echo $slot['multimedia_required'] ? 'Yes' : 'No'; ?></div>
              </div>
              <div class="col-sm-6">
                <strong>Faculty</strong>
                <div><?php echo e($slot['faculty_name']); ?> <?php if(!empty($slot['faculty_code'])) echo '('.e($slot['faculty_code']).')'; ?></div>
                <div class="small-muted"><?php echo e($slot['faculty_email']); ?></div>
              </div>
            </div>

            <hr>

            <div class="row">
              <div class="col-sm-6">
                <strong>Time</strong>
                <div><?php echo e($slot['day']); ?> • <?php echo e(substr($slot['start_time'],0,5)); ?> - <?php echo e(substr($slot['end_time'],0,5)); ?></div>
              </div>
              <div class="col-sm-6">
                <strong>Room</strong>
                <div><?php echo e($slot['room_code']); ?> — <?php echo e($slot['building']); ?></div>
                <div class="small-muted">Capacity: <?php echo (int)$slot['room_capacity']; ?> · Multimedia: <?php echo $slot['multimedia_available'] ? 'Yes' : 'No'; ?></div>
              </div>
            </div>

            <hr>

            <h6>Checks & Warnings</h6>

            <?php if (!empty($conflicts['room_conflicts'])): ?>
              <div class="danger mb-2">
                <strong>Room conflict(s):</strong>
                <ul class="mb-0">
                  <?php foreach ($conflicts['room_conflicts'] as $c): ?>
                    <li><?php echo e($c['course_code']); ?> — <?php echo e($c['title']); ?> (Faculty: <?php echo e($c['faculty_name']); ?>) — slot id <?php echo (int)$c['id']; ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>

            <?php if (!empty($conflicts['faculty_conflicts'])): ?>
              <div class="danger mb-2">
                <strong>Faculty double-booking:</strong>
                <ul class="mb-0">
                  <?php foreach ($conflicts['faculty_conflicts'] as $c): ?>
                    <li><?php echo e($c['course_code']); ?> — <?php echo e($c['title']); ?> — Room: <?php echo e($c['room_code']); ?> — slot id <?php echo (int)$c['id']; ?></li>
                  <?php endforeach; ?>
                </ul>
              </div>
            <?php endif; ?>

            <?php if ($capacity_issue): ?>
              <div class="warning mb-2">
                <strong>Capacity warning:</strong> Course enrollment (<?php echo (int)$slot['enrollment']; ?>) exceeds room capacity (<?php echo (int)$slot['room_capacity']; ?>).
              </div>
            <?php else: ?>
              <div class="ok mb-2">Room capacity is sufficient for enrollment.</div>
            <?php endif; ?>

            <?php if ($multimedia_issue): ?>
              <div class="warning mb-2">
                <strong>Multimedia mismatch:</strong> Course requires multimedia but the assigned room does not have multimedia equipment.
              </div>
            <?php else: ?>
              <div class="ok mb-2">Multimedia requirement satisfied.</div>
            <?php endif; ?>

          </div>
        </div>

        <div class="card mb-3">
          <div class="card-body">
            <h5>Request a change for this slot</h5>
            <?php if ($requestSuccess): ?>
              <div class="alert alert-success"><?php echo e($requestSuccess); ?></div>
            <?php endif; ?>
            <?php if (!empty($requestErrors)): ?>
              <div class="alert alert-danger"><ul class="mb-0"><?php foreach ($requestErrors as $er) echo '<li>'.e($er).'</li>'; ?></ul></div>
            <?php endif; ?>

            <form method="post">
              <div class="mb-3">
                <label for="reason" class="form-label">Reason / details</label>
                <textarea name="reason" id="reason" class="form-control" rows="4" required><?php echo isset($_POST['reason']) ? e($_POST['reason']) : ''; ?></textarea>
              </div>

              <div class="d-flex gap-2">
                <button type="submit" name="request_change" class="btn btn-primary">Submit request</button>
                <a href="../faculty/schedule.php" class="btn btn-outline-secondary">Back to timetable</a>
              </div>
            </form>

            <div class="mt-3 small-muted">
              Submitting a change request notifies administrators. Admins will review and either update the schedule or contact you.
            </div>
          </div>
        </div>

      </div>

      <div class="col-lg-4">
        <div class="card mb-3">
          <div class="card-body">
            <h6>Slot metadata</h6>
            <dl class="row">
              <dt class="col-6 small-muted">Schedule ID</dt><dd class="col-6"><?php echo (int)$slot['schedule_id']; ?></dd>
              <dt class="col-6 small-muted">Created at</dt><dd class="col-6"><?php echo e($slot['created_at']); ?></dd>
              <dt class="col-6 small-muted">Course</dt><dd class="col-6"><?php echo e($slot['course_code']); ?></dd>
              <dt class="col-6 small-muted">Faculty</dt><dd class="col-6"><?php echo e($slot['faculty_name']); ?></dd>
              <dt class="col-6 small-muted">Room</dt><dd class="col-6"><?php echo e($slot['room_code']); ?></dd>
              <dt class="col-6 small-muted">Timeslot</dt><dd class="col-6"><?php echo e($slot['day'] . ' ' . substr($slot['start_time'],0,5) . '-' . substr($slot['end_time'],0,5)); ?></dd>
            </dl>
          </div>
        </div>

        <div class="card">
          <div class="card-body">
            <h6>Quick actions</h6>
            <a href="mailto:<?php echo e($slot['faculty_email']); ?>?subject=About%20Slot%20<?php echo (int)$slot['schedule_id']; ?>&body=Hello%20<?php echo urlencode($slot['faculty_name']); ?>," class="btn btn-outline-primary btn-sm w-100 mb-2">Email Faculty</a>
            <?php if ($role === 'admin' || $role === 'coordinator'): ?>
              <a href="edit_slot.php?id=<?php echo (int)$slot['schedule_id']; ?>" class="btn btn-outline-secondary btn-sm w-100">Edit Slot (admin)</a>
            <?php endif; ?>
          </div>
        </div>

      </div>
    </div>
  </div>

</body>
</html>
