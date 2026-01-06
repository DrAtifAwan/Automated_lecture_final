<?php
// public/student/dashboard.php
// Full student dashboard showing the same schedule data other users see.
// Place this file at public/student/dashboard.php (adjust include paths if needed).

session_start();
require_once __DIR__ . '/../../includes/db.php'; // ensure this sets $pdo (PDO instance)

// Basic checks
if (!isset($pdo) || !$pdo instanceof PDO) {
    http_response_code(500);
    echo "Database connection missing.";
    exit;
}

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'student') {
    header('Location: /auth/login.php?next=/student/dashboard.php');
    exit;
}

$studentId = (int) $_SESSION['user_id'];

// Helpers
function safe($v) {
    return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8');
}
function tableExists(PDO $pdo, string $tableName): bool {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t");
        $st->execute([':t' => $tableName]);
        return (bool)$st->fetchColumn();
    } catch (Exception $ex) {
        error_log("tableExists error: " . $ex->getMessage());
        return false;
    }
}
$days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];

// Load student basic info
$stmt = $pdo->prepare("SELECT id, name, email FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $studentId]);
$student = $stmt->fetch(PDO::FETCH_ASSOC);

// Ensure student has profile or enrollment
$hasProfile = false;
if (tableExists($pdo, 'student_profile')) {
    $pst = $pdo->prepare("SELECT id FROM student_profile WHERE user_id = :uid LIMIT 1");
    $pst->execute([':uid' => $studentId]);
    if ($pst->fetch()) $hasProfile = true;
}
if (!$hasProfile && tableExists($pdo, 'enrollment')) {
    $est = $pdo->prepare("SELECT id FROM enrollment WHERE user_id = :uid LIMIT 1");
    $est->execute([':uid' => $studentId]);
    if ($est->fetch()) $hasProfile = true;
}
if (!$hasProfile) {
    header('Location: /student/profile_setup.php');
    exit;
}

// Determine enrolled courses (if enrollment table exists)
$enrolledCourseIds = [];
if (tableExists($pdo, 'enrollment')) {
    try {
        $est = $pdo->prepare("SELECT course_id FROM enrollment WHERE user_id = :uid AND (status IS NULL OR status IN ('enrolled','active'))");
        $est->execute([':uid' => $studentId]);
        while ($r = $est->fetch(PDO::FETCH_ASSOC)) $enrolledCourseIds[] = (int)$r['course_id'];
    } catch (Exception $ex) {
        $enrolledCourseIds = [];
    }
}

// Try to show the same "generate commit" placements first (admin debug JSON)
$placements = [];
$unplaced = [];
$summary = null;
$jsonPath = __DIR__ . '/../admin/tmp/generate_commit_latest.json';
if (file_exists($jsonPath) && is_readable($jsonPath)) {
    $raw = file_get_contents($jsonPath);
    $gen = json_decode($raw, true);
    if (is_array($gen)) {
        $allPlacements = is_array($gen['placements'] ?? null) ? $gen['placements'] : [];
        $allUnplaced   = is_array($gen['unplaced'] ?? null)   ? $gen['unplaced']   : [];
        $summary       = $gen['summary'] ?? null;

        // Filter placements for student's enrolled courses if enrollment exists, else show all
        if (!empty($enrolledCourseIds)) {
            $enrolledMap = array_flip($enrolledCourseIds);
            foreach ($allPlacements as $p) {
                if (!is_array($p)) continue;
                if (!empty($p['course_id']) && isset($enrolledMap[(int)$p['course_id']])) {
                    $placements[] = $p;
                }
            }
            foreach ($allUnplaced as $u) {
                if (!is_array($u)) continue;
                if (!empty($u['course_id']) && isset($enrolledMap[(int)$u['course_id']])) {
                    $unplaced[] = $u;
                }
            }
        } else {
            // no enrollment info: show all placements
            foreach ($allPlacements as $p) if (is_array($p)) $placements[] = $p;
            foreach ($allUnplaced as $u) if (is_array($u)) $unplaced[] = $u;
        }
    }
}

// If no JSON or no placements found, fallback to lecture_schedule table
if (empty($placements)) {
    // Build query to fetch lecture_schedule rows
    $sql = "SELECT ls.id AS lecture_id, ls.course_id, c.course_code, c.title AS course_title,
                   ls.faculty_id, u.name AS faculty_name,
                   ls.classroom_id, cr.room_code,
                   ls.timeslot_id, t.day, t.start_time, t.end_time, t.label AS timeslot_label
            FROM lecture_schedule ls
            JOIN course c ON c.id = ls.course_id
            LEFT JOIN users u ON u.id = ls.faculty_id
            LEFT JOIN classroom cr ON cr.id = ls.classroom_id
            LEFT JOIN timeslot t ON t.id = ls.timeslot_id
            WHERE 1=1";

    // If student has enrolled courses, restrict to those; otherwise show all schedules
    if (!empty($enrolledCourseIds)) {
        $in = implode(',', array_map('intval', $enrolledCourseIds));
        $sql .= " AND ls.course_id IN ($in)";
    }

    $sql .= " ORDER BY FIELD(t.day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), t.start_time, cr.room_code";

    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $placements[] = [
                'course_id'     => $r['course_id'],
                'course_code'   => $r['course_code'] ?: $r['course_title'],
                'faculty_id'    => $r['faculty_id'],
                'faculty'       => $r['faculty_name'],
                'classroom_id'  => $r['classroom_id'],
                'room_code'     => $r['room_code'],
                'timeslot_id'   => $r['timeslot_id'],
                'timeslot_label'=> $r['timeslot_label'] ?? ($r['day'] ? $r['day'].' '.$r['start_time'].'-'.$r['end_time'] : ''),
                'start_time'    => $r['start_time'] ?? '',
                'end_time'      => $r['end_time'] ?? '',
                'note'          => '',
            ];
        }
    } catch (Exception $ex) {
        $placements = [];
    }
}

// Build maps for labels (course, faculty, room, timeslot)
$courseIds = $facultyIds = $roomIds = $timeslotIds = [];
foreach ($placements as $p) {
    if (!is_array($p)) continue;
    if (!empty($p['course_id'])) $courseIds[] = (int)$p['course_id'];
    if (!empty($p['faculty_id'])) $facultyIds[] = (int)$p['faculty_id'];
    if (!empty($p['classroom_id'])) $roomIds[] = (int)$p['classroom_id'];
    if (!empty($p['timeslot_id'])) $timeslotIds[] = (int)$p['timeslot_id'];
}
foreach ($unplaced as $u) {
    if (!is_array($u)) continue;
    if (!empty($u['course_id'])) $courseIds[] = (int)$u['course_id'];
    if (!empty($u['faculty_id'])) $facultyIds[] = (int)$u['faculty_id'];
}
$courseIds   = array_values(array_unique(array_filter($courseIds, fn($v)=>$v>0)));
$facultyIds  = array_values(array_unique(array_filter($facultyIds, fn($v)=>$v>0)));
$roomIds     = array_values(array_unique(array_filter($roomIds, fn($v)=>$v>0)));
$timeslotIds = array_values(array_unique(array_filter($timeslotIds, fn($v)=>$v>0)));

function fetchMap(PDO $pdo, $table, $idCol, $labelExpr, $ids) {
    if (empty($ids)) return [];
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v)=>$v>0));
    if (empty($ids)) return [];
    $in = implode(',', $ids);
    $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
    return $map;
}

$courseMap  = fetchMap($pdo, 'course', 'id', "COALESCE(course_code, title)", $courseIds);
$facultyMap = fetchMap($pdo, 'users', 'id', "name", $facultyIds);
$roomMap    = fetchMap($pdo, 'classroom', 'id', "room_code", $roomIds);

// timeslot map (use virtual label column)
$timeslotMap = [];
if (!empty($timeslotIds)) {
    $in = implode(',', $timeslotIds);
    $rows = $pdo->query("SELECT id, label FROM timeslot WHERE id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) $timeslotMap[(int)$r['id']] = $r['label'];
}

// Summary values
$insertedCount = (int)($gen['inserted'] ?? $summary['inserted'] ?? 0);
$placedCount   = (int)($summary['placed'] ?? count($placements));
$unplacedCount = (int)($summary['unplaced'] ?? count($unplaced));

// Render HTML
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Student Dashboard - Timetable</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
  <style>
    :root {
      --primary: #4361ee;
      --primary-dark: #3a56d4;
      --primary-light: #6b8aff;
      --secondary: #3f37c9;
      --accent: #4cc9f0;
      --light: #f8f9fa;
      --dark: #212529;
      --success: #4bb543;
      --warning: #ff9e00;
      --info: #4895ef;
      --danger: #e63946;
      --gradient-blue: linear-gradient(135deg, #4361ee 0%, #3a56d4 100%);
      --gradient-light: linear-gradient(135deg, #f8f9ff 0%, #f0f3ff 100%);
      --shadow-sm: 0 4px 12px rgba(67, 97, 238, 0.08);
      --shadow-md: 0 8px 24px rgba(67, 97, 238, 0.12);
      --shadow-lg: 0 15px 35px rgba(67, 97, 238, 0.15);
    }
    
    * {
      transition: all 0.25s ease;
    }
    
    body {
      background: var(--gradient-light);
      font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
      min-height: 100vh;
      position: relative;
    }
    
    body::before {
      content: '';
      position: fixed;
      top: 0;
      left: 0;
      width: 100%;
      height: 300px;
      background: var(--gradient-blue);
      z-index: -1;
      opacity: 0.05;
    }
    
    .container {
      position: relative;
      z-index: 1;
    }
    
    /* Header Styling */
    .d-flex.justify-content-between.align-items-center.mb-3 {
      background: white;
      padding: 20px 25px;
      border-radius: 16px;
      box-shadow: var(--shadow-md);
      margin-top: 20px;
      border-left: 5px solid var(--primary);
      position: relative;
      overflow: hidden;
    }
    
    .d-flex.justify-content-between.align-items-center.mb-3::before {
      content: '';
      position: absolute;
      top: 0;
      right: 0;
      width: 100px;
      height: 100%;
      background: linear-gradient(90deg, transparent, rgba(67, 97, 238, 0.05));
      transform: skewX(-15deg);
    }
    
    .d-flex.justify-content-between.align-items-center.mb-3 h4 {
      color: var(--primary);
      font-weight: 700;
      position: relative;
      padding-left: 15px;
    }
    
    .d-flex.justify-content-between.align-items-center.mb-3 h4::before {
      content: '';
      position: absolute;
      left: 0;
      top: 50%;
      transform: translateY(-50%);
      width: 4px;
      height: 70%;
      background: var(--primary);
      border-radius: 4px;
    }
    
    .small-muted {
      color: #666;
      font-size: 0.95rem;
      margin-top: 5px;
      padding-left: 15px;
    }
    
    /* Button Styling */
    .btn-outline-secondary.btn-sm {
      background: white;
      border: 2px solid var(--primary);
      color: var(--primary);
      padding: 8px 20px;
      border-radius: 10px;
      font-weight: 600;
      transition: all 0.3s;
      position: relative;
      overflow: hidden;
      z-index: 1;
    }
    
    .btn-outline-secondary.btn-sm::before {
      content: '';
      position: absolute;
      top: 0;
      left: -100%;
      width: 100%;
      height: 100%;
      background: var(--gradient-blue);
      transition: all 0.4s;
      z-index: -1;
    }
    
    .btn-outline-secondary.btn-sm:hover {
      color: white;
      border-color: var(--primary);
      transform: translateY(-2px);
      box-shadow: 0 6px 15px rgba(67, 97, 238, 0.3);
    }
    
    .btn-outline-secondary.btn-sm:hover::before {
      left: 0;
    }
    
    /* Card Styling */
    .card-custom {
      border: none;
      border-radius: 16px;
      box-shadow: var(--shadow-md);
      overflow: hidden;
      background: white;
      margin-bottom: 25px;
      border-top: 3px solid var(--primary);
      transition: transform 0.3s, box-shadow 0.3s;
    }
    
    .card-custom:hover {
      transform: translateY(-5px);
      box-shadow: var(--shadow-lg);
    }
    
    .card-header-custom {
      background: linear-gradient(90deg, var(--primary), var(--primary-dark));
      color: white;
      padding: 18px 25px;
      border-bottom: none;
      position: relative;
      overflow: hidden;
    }
    
    .card-header-custom::after {
      content: '';
      position: absolute;
      top: 0;
      right: 0;
      width: 60px;
      height: 100%;
      background: rgba(255, 255, 255, 0.1);
      transform: skewX(-20deg);
    }
    
    .card-header-custom h5 {
      font-weight: 700;
      margin: 0;
      font-size: 1.25rem;
      position: relative;
      z-index: 1;
    }
    
    .card-body {
      padding: 25px;
    }
    
    /* Alert Styling */
    .alert-info {
      background: linear-gradient(135deg, rgba(76, 201, 240, 0.1), rgba(67, 97, 238, 0.05));
      border: 2px solid rgba(76, 201, 240, 0.3);
      border-radius: 12px;
      color: var(--primary-dark);
      font-weight: 500;
      padding: 15px 20px;
    }
    
    /* Summary Styling */
    .mb-3 strong {
      color: var(--primary-dark);
      font-size: 1.1rem;
    }
    
    .mb-3 span {
      background: rgba(67, 97, 238, 0.08);
      padding: 6px 12px;
      border-radius: 8px;
      margin-right: 10px;
      display: inline-block;
      color: var(--primary-dark);
      font-weight: 500;
    }
    
    .mb-3 span strong {
      color: var(--primary);
      font-weight: 700;
      margin-left: 3px;
    }
    
    /* Table Styling */
    .table-responsive {
      border-radius: 12px;
      overflow: hidden;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
      border: 1px solid rgba(67, 97, 238, 0.1);
    }
    
    .table {
      margin: 0;
    }
    
    .table thead th {
      background: linear-gradient(90deg, rgba(67, 97, 238, 0.1), rgba(67, 97, 238, 0.05));
      color: var(--primary-dark);
      font-weight: 700;
      border: none;
      padding: 16px 15px;
      position: relative;
    }
    
    .table thead th::after {
      content: '';
      position: absolute;
      bottom: 0;
      left: 0;
      width: 100%;
      height: 3px;
      background: linear-gradient(90deg, var(--primary), var(--accent));
    }
    
    .table tbody tr {
      background: white;
      border-bottom: 1px solid rgba(67, 97, 238, 0.05);
      transition: all 0.2s;
    }
    
    .table tbody tr:hover {
      background: rgba(67, 97, 238, 0.04);
      transform: scale(1.002);
      box-shadow: 0 3px 10px rgba(67, 97, 238, 0.1);
    }
    
    .table tbody td {
      padding: 14px 15px;
      color: #555;
      font-weight: 500;
      vertical-align: middle;
      border: none;
    }
    
    .table tbody td:first-child {
      font-weight: 700;
      color: var(--primary);
      background: rgba(67, 97, 238, 0.03);
      text-align: center;
    }
    
    .table-striped tbody tr:nth-of-type(odd) {
      background-color: rgba(67, 97, 238, 0.02);
    }
    
    .table-bordered {
      border: 1px solid rgba(67, 97, 238, 0.1);
    }
    
    .table-bordered td, .table-bordered th {
      border: 1px solid rgba(67, 97, 238, 0.1);
    }
    
    /* Text Colors */
    .text-center.text-muted {
      padding: 30px;
      font-style: italic;
      color: #888;
    }
    
    .text-warning {
      color: var(--primary-dark) !important;
      font-weight: 700;
      position: relative;
      padding-bottom: 10px;
      display: inline-block;
    }
    
    .text-warning::after {
      content: '';
      position: absolute;
      bottom: 0;
      left: 0;
      width: 40%;
      height: 3px;
      background: linear-gradient(90deg, var(--primary), transparent);
    }
    
    /* Small Table */
    .table-sm thead th {
      background: linear-gradient(90deg, rgba(255, 158, 0, 0.1), rgba(255, 158, 0, 0.05));
      color: #ff7b00;
    }
    
    .table-sm thead th::after {
      background: linear-gradient(90deg, #ff9e00, #ffcc00);
    }
    
    .table-sm tbody tr:hover {
      background: rgba(255, 158, 0, 0.05);
    }
    
    /* Back Link */
    .back-link {
      display: inline-block;
      padding: 12px 30px;
      background: var(--gradient-blue);
      color: white;
      text-decoration: none;
      border-radius: 12px;
      font-weight: 600;
      box-shadow: 0 6px 20px rgba(67, 97, 238, 0.3);
      position: relative;
      overflow: hidden;
      transition: all 0.3s;
    }
    
    .back-link::before {
      content: '';
      position: absolute;
      top: 0;
      left: -100%;
      width: 100%;
      height: 100%;
      background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent);
      transition: left 0.7s;
    }
    
    .back-link:hover {
      color: white;
      text-decoration: none;
      transform: translateY(-3px);
      box-shadow: 0 10px 25px rgba(67, 97, 238, 0.4);
    }
    
    .back-link:hover::before {
      left: 100%;
    }
    
    /* Animation for table rows */
    @keyframes fadeInUp {
      from {
        opacity: 0;
        transform: translateY(10px);
      }
      to {
        opacity: 1;
        transform: translateY(0);
      }
    }
    
    .table tbody tr {
      animation: fadeInUp 0.5s ease forwards;
      animation-delay: calc(var(--row-index) * 0.05s);
      opacity: 0;
    }
    
    /* Responsive Design */
    @media (max-width: 768px) {
      .d-flex.justify-content-between.align-items-center.mb-3 {
        flex-direction: column;
        align-items: flex-start !important;
        padding: 15px;
      }
      
      .d-flex.justify-content-between.align-items-center.mb-3 > div:first-child {
        margin-bottom: 15px;
      }
      
      .mb-3 span {
        display: block;
        margin-bottom: 10px;
        width: 100%;
      }
      
      .table-responsive {
        border-radius: 8px;
      }
      
      .table thead {
        display: none;
      }
      
      .table tbody tr {
        display: block;
        margin-bottom: 15px;
        border: 2px solid rgba(67, 97, 238, 0.1);
        border-radius: 10px;
        overflow: hidden;
      }
      
      .table tbody td {
        display: block;
        text-align: right;
        padding: 12px 15px;
        border-bottom: 1px solid rgba(67, 97, 238, 0.05);
      }
      
      .table tbody td:first-child {
        background: rgba(67, 97, 238, 0.08);
        text-align: right;
      }
      
      .table tbody td:before {
        content: attr(data-label);
        float: left;
        font-weight: 700;
        color: var(--primary);
      }
    }
    
    /* Print Styles */
    @media print {
      body {
        background: white !important;
      }
      
      body::before {
        display: none;
      }
      
      .d-flex.justify-content-between.align-items-center.mb-3 {
        box-shadow: none;
        border: 1px solid #ddd;
      }
      
      .btn-outline-secondary.btn-sm {
        display: none;
      }
      
      .card-custom {
        box-shadow: none;
        border: 1px solid #ddd;
      }
      
      .back-link {
        display: none;
      }
    }
  </style>
</head>
<body>
  <div class="container">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <div>
        <h4>Welcome, <?php echo safe($student['name'] ?? 'Student'); ?></h4>
        <div class="small-muted"><?php echo safe($student['email'] ?? ''); ?></div>
      </div>
      <div>
        <a href="/public/logout.php" class="btn btn-outline-secondary btn-sm">Logout</a>
      </div>
    </div>

    <div class="card card-custom mb-4">
      <div class="card-header card-header-custom">
        <h5 class="card-title mb-0">Latest Generate Commit / Schedule</h5>
      </div>
      <div class="card-body">
        <?php if (empty($placements) && empty($unplaced) && $insertedCount === 0): ?>
          <div class="alert alert-info mb-0">No schedule data available at the moment.</div>
        <?php else: ?>
          <div class="mb-3">
            <strong>Summary:</strong>
            <span class="ms-2">Inserted: <strong><?php echo $insertedCount; ?></strong></span>
            <span class="ms-3">Placed: <strong><?php echo $placedCount; ?></strong></span>
            <span class="ms-3">Unplaced: <strong><?php echo $unplacedCount; ?></strong></span>
          </div>

          <h6 class="mb-2">Placements</h6>
          <div class="table-responsive mb-3">
            <table class="table table-striped table-bordered">
              <thead class="table-light">
                <tr>
                  <th style="width:40px">#</th>
                  <th>Course</th>
                  <th>Faculty</th>
                  <th>Room</th>
                  <th>Timeslot</th>
                  <th style="width:90px">Start</th>
                  <th style="width:90px">End</th>
                  <th>Notes</th>
                </tr>
              </thead>
              <tbody>
                <?php if (empty($placements)): ?>
                  <tr><td colspan="8" class="text-center text-muted">No placements recorded</td></tr>
                <?php else: foreach ($placements as $i => $p):
                  $idx = $i + 1;
                  $courseLabel = '';
                  if (!empty($p['course_id'])) $courseLabel = $courseMap[(int)$p['course_id']] ?? ('Course '.(int)$p['course_id']);
                  elseif (!empty($p['course_code'])) $courseLabel = $p['course_code'];
                  elseif (!empty($p['course_title'])) $courseLabel = $p['course_title'];

                  $facultyLabel = !empty($p['faculty_id']) ? ($facultyMap[(int)$p['faculty_id']] ?? ('Faculty '.(int)$p['faculty_id'])) : ($p['faculty'] ?? '-');
                  $roomLabel    = !empty($p['classroom_id']) ? ($roomMap[(int)$p['classroom_id']] ?? ('Room '.(int)$p['classroom_id'])) : ($p['room_code'] ?? '-');
                  $tsLabel      = $p['timeslot_label'] ?? ($timeslotMap[(int)($p['timeslot_id'] ?? 0)] ?? '');
                  $start = $p['start_time'] ?? ($p['ts_start'] ?? '');
                  $end   = $p['end_time'] ?? ($p['ts_end'] ?? '');
                ?>
                  <tr>
                    <td><?php echo $idx; ?></td>
                    <td><?php echo safe($courseLabel); ?></td>
                    <td><?php echo safe($facultyLabel); ?></td>
                    <td><?php echo safe($roomLabel); ?></td>
                    <td><?php echo safe($tsLabel); ?></td>
                    <td><?php echo safe($start); ?></td>
                    <td><?php echo safe($end); ?></td>
                    <td><?php echo safe($p['note'] ?? ''); ?></td>
                  </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
          </div>

          <?php if (!empty($unplaced)): ?>
            <h6 class="mb-2 text-warning">Unplaced Courses</h6>
            <div class="table-responsive">
              <table class="table table-sm table-bordered">
                <thead class="table-light">
                  <tr>
                    <th>Course</th>
                    <th>Faculty</th>
                    <th>Reason</th>
                  </tr>
                </thead>
                <tbody>
                  <?php foreach ($unplaced as $u):
                    $cLab = !empty($u['course_id']) ? ($courseMap[(int)$u['course_id']] ?? ('Course '.(int)$u['course_id'])) : ($u['course'] ?? ($u['course_title'] ?? ''));
                    $fLab = !empty($u['faculty_id']) ? ($facultyMap[(int)$u['faculty_id']] ?? ('Faculty '.(int)$u['faculty_id'])) : ($u['faculty'] ?? '-');
                  ?>
                    <tr>
                      <td><?php echo safe($cLab); ?></td>
                      <td><?php echo safe($fLab); ?></td>
                      <td><?php echo safe($u['reason'] ?? 'No reason provided'); ?></td>
                    </tr>
                  <?php endforeach; ?>
                </tbody>
              </table>
            </div>
          <?php endif; ?>

        <?php endif; ?>
      </div>
    </div>


  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
