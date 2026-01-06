<?php
// public/admin/scheduler.php
session_start();
require_once __DIR__ . '/../../includes/db.php';
require_once __DIR__ . '/../../services/SchedulerService.php';

// ensure tmp folder
@mkdir(__DIR__ . '/tmp', 0755, true);
$tmpDir = __DIR__ . '/tmp';

// basic auth check (adapt to your app)
if (empty($_SESSION['user_id'])) {
    header('Location: ../login.php');
    exit;
}

// determine admin actor id
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$svc = new SchedulerService($pdo, $adminId);

// helper: save and return filename
if (!function_exists('save_tmp_json')) {
    function save_tmp_json($name, $data) {
        global $tmpDir;
        $fname = $tmpDir . '/' . $name . '_' . date('Ymd_His') . '.json';
        file_put_contents($fname, json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        // also write fixed-name latest copy for quick access
        file_put_contents($tmpDir . '/' . $name . '_latest.json', json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE));
        return $fname;
    }
}

// run actions
$messages = [];
$errors = [];
$lastResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    try {
        if ($action === 'assign_preview') {
            $res = $svc->assignInstructorsPreview();
            save_tmp_json('assign_preview', $res);
            $messages[] = 'Assign preview complete';
            $lastResult = $res;
        } elseif ($action === 'assign_commit') {
            // preview first (optional)
            $preview = $svc->assignInstructorsPreview();
            save_tmp_json('assign_preview', $preview);
            $res = $svc->assignInstructorsCommit();
            save_tmp_json('assign_commit', $res);
            $messages[] = 'Assign commit complete';
            $lastResult = $res;
        } elseif ($action === 'generate_preview') {
            $res = $svc->generateTimetablePreview();
            save_tmp_json('generate_preview', $res);
            $messages[] = 'Generate preview complete';
            $lastResult = $res;
        } elseif ($action === 'generate_commit') {
            $preview = $svc->generateTimetablePreview();
            save_tmp_json('generate_preview', $preview);
            $res = $svc->generateTimetableCommit();
            save_tmp_json('generate_commit', $res);
            $messages[] = 'Generate commit complete';
            $lastResult = $res;
        } elseif ($action === 'auto_run') {
            // safe auto: assign commit then generate commit
            $ap = $svc->assignInstructorsPreview(); save_tmp_json('assign_preview', $ap);
            $ac = $svc->assignInstructorsCommit(); save_tmp_json('assign_commit', $ac);
            $gp = $svc->generateTimetablePreview(); save_tmp_json('generate_preview', $gp);
            $gc = $svc->generateTimetableCommit(); save_tmp_json('generate_commit', $gc);
            $messages[] = 'Auto run complete';
            $lastResult = ['assign_commit'=>$ac,'generate_commit'=>$gc];
        } else {
            $errors[] = 'Unknown action';
        }
    } catch (Throwable $ex) {
        $errors[] = $ex->getMessage();
        save_tmp_json('last_exception', ['message'=>$ex->getMessage(),'trace'=>$ex->getTraceAsString()]);
    }
}

// read latest debug files if present
$latest = function($name) {
    $p = __DIR__ . "/tmp/{$name}_latest.json";
    if (file_exists($p)) return json_decode(file_get_contents($p), true);
    return null;
};

$assignPreview = $latest('assign_preview');
$assignCommit = $latest('assign_commit');
$generatePreview = $latest('generate_preview');
$generateCommit = $latest('generate_commit');
$debugAssignInput = file_exists(__DIR__.'/tmp/debug_assign_input.json') ? json_decode(file_get_contents(__DIR__.'/tmp/debug_assign_input.json'), true) : null;
$debugGenerateInput = file_exists(__DIR__.'/tmp/debug_generate_input.json') ? json_decode(file_get_contents(__DIR__.'/tmp/debug_generate_input.json'), true) : null;

// counts for quick status (safe defaults)
$counts = $counts ?? [
    'courses' => (int)$pdo->query("SELECT COUNT(*) FROM course")->fetchColumn(),
    'faculty' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='faculty'")->fetchColumn(),
];

$schedulerAvailable = true;

// helper once: map id => label
if (!function_exists('fetchMapForScheduler')) {
    function fetchMapForScheduler(PDO $pdo, string $table, string $idCol, string $labelExpr, array $ids) {
        if (empty($ids)) return [];
        $in = implode(',', array_map('intval', $ids));
        $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
        return $map;
    }
}
?>
<?php
// Latest Assign Preview (table view)
// choose preview data
$ap = $assignPreview ?? null;

if (!$ap) {
    echo '<div class="card card-custom mb-4"><div class="card-body"><div class="alert alert-info mb-0">No assign preview data available.</div></div></div>';
} else {
    $assignments = $ap['assignments'] ?? [];
    $unassigned  = $ap['unassigned'] ?? [];
$courseIds  = array_unique(array_map(function($a){
    return is_array($a) ? (int)$a['course_id'] : (int)$a;
}, $assignments));

$facultyIds = array_unique(array_map(function($a){
    return is_array($a) ? (int)$a['faculty_id'] : 0;
}, $assignments));


    // ensure helper exists
    if (!function_exists('fetchMapForScheduler')) {
        function fetchMapForScheduler(PDO $pdo, string $table, string $idCol, string $labelExpr, array $ids) {
            if (empty($ids)) return [];
            $in = implode(',', array_map('intval', $ids));
            $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $map = [];
            foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
            return $map;
        }
    }

    // use safe column names; adjust if your schema differs
    $courseMap = fetchMapForScheduler($pdo, 'course', 'id', "course_code", $courseIds);
    // change "name" to appropriate column if your users table differs
    $facultyMap = fetchMapForScheduler($pdo, 'users', 'id', "name", $facultyIds);
    ?>
    <?php
// Prepare Latest Assign Commit data for rendering (place in scheduler.php before HTML)
$ac = $assignCommit ?? null;

if ($ac) {
    $ac_assignments = $ac['assignments'] ?? [];
    $ac_summary = $ac['summary'] ?? [];
    // collect ids for label lookup
    $courseIdsAC  = array_unique(array_map(fn($a)=>(int)$a['course_id'], $ac_assignments));
    $facultyIdsAC = array_unique(array_map(fn($a)=>(int)$a['faculty_id'], $ac_assignments));

    // ensure helper exists
    if (!function_exists('fetchMapForScheduler')) {
        function fetchMapForScheduler(PDO $pdo, string $table, string $idCol, string $labelExpr, array $ids) {
            if (empty($ids)) return [];
            $in = implode(',', array_map('intval', $ids));
            $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            $map = [];
            foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
            return $map;
        }
    }

    // Adjust label expressions to your schema if needed
    $courseMapAC  = fetchMapForScheduler($pdo, 'course', 'id', "course_code", $courseIdsAC);
    $facultyMapAC = fetchMapForScheduler($pdo, 'users', 'id', "name", $facultyIdsAC); // change if your users name field differs
} else {
    $ac_assignments = [];
    $ac_summary = [];
    $courseMapAC = [];
    $facultyMapAC = [];
}
?>

<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Scheduler Dashboard</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.8.1/font/bootstrap-icons.css">
  <style>
    :root {
      --primary-color: #4361ee;
      --secondary-color: #3f37c9;
      --success-color: #4cc9f0;
      --light-color: #f8f9fa;
      --dark-color: #212529;
      --card-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
      --hover-shadow: 0 8px 15px rgba(0, 0, 0, 0.1);
    }
    
    body {
      background: linear-gradient(135deg, #f5f7fa 0%, #c3cfe2 100%);
      font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
      min-height: 100vh;
      padding-bottom: 2rem;
    }
    
    .navbar-custom {
      background: linear-gradient(to right, var(--primary-color), var(--secondary-color));
      box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
    }
    
    .container-main {
      max-width: 1200px;
      margin-top: 30px;
    }
    
    .card-custom {
      border: none;
      border-radius: 12px;
      box-shadow: var(--card-shadow);
      transition: all 0.3s ease;
      overflow: hidden;
    }
    
    .card-custom:hover {
      transform: translateY(-5px);
      box-shadow: var(--hover-shadow);
    }
    
    .card-header-custom {
      background: linear-gradient(to right, var(--primary-color), var(--secondary-color));
      color: white;
      border-bottom: none;
      padding: 15px 20px;
    }
    
    .btn-custom-primary {
      background: linear-gradient(to right, var(--primary-color), var(--secondary-color));
      border: none;
      color: white;
      padding: 10px 15px;
      border-radius: 8px;
      transition: all 0.3s ease;
    }
    
    .btn-custom-primary:hover {
      transform: translateY(-2px);
      box-shadow: 0 4px 8px rgba(67, 97, 238, 0.3);
      color: white;
    }
    
    .btn-custom-outline {
      border: 2px solid var(--primary-color);
      color: var(--primary-color);
      background: transparent;
      padding: 10px 15px;
      border-radius: 8px;
      transition: all 0.3s ease;
    }
    
    .btn-custom-outline:hover {
      background: var(--primary-color);
      color: white;
      transform: translateY(-2px);
    }
    
    .btn-custom-success {
      background: linear-gradient(to right, #4cc9f0, #4895ef);
      border: none;
      color: white;
      padding: 10px 15px;
      border-radius: 8px;
      transition: all 0.3s ease;
    }
    
    .btn-custom-success:hover {
      transform: translateY(-2px);
      box-shadow: 0 4px 8px rgba(76, 201, 240, 0.3);
      color: white;
    }
    
    .alert-custom {
      border-radius: 10px;
      border: none;
      box-shadow: var(--card-shadow);
    }
    
    .alert-success {
      background: linear-gradient(to right, #4ade80, #22c55e);
      color: white;
    }
    
    .alert-danger {
      background: linear-gradient(to right, #f87171, #ef4444);
      color: white;
    }
    
    .json-container {
      background: #1e293b;
      color: #e2e8f0;
      border-radius: 8px;
      padding: 15px;
      max-height: 300px;
      overflow-y: auto;
      font-family: 'Courier New', monospace;
      font-size: 0.85rem;
    }
    
    .debug-links {
      list-style: none;
      padding-left: 0;
    }
    
    .debug-links li {
      margin-bottom: 8px;
    }
    
    .debug-links a {
      color: var(--primary-color);
      text-decoration: none;
      transition: color 0.2s;
      display: flex;
      align-items: center;
    }
    
    .debug-links a:hover {
      color: var(--secondary-color);
      text-decoration: underline;
    }
    
    .debug-links i {
      margin-right: 8px;
      font-size: 1.1rem;
    }
    
    .back-link {
      color: var(--primary-color);
      text-decoration: none;
      font-weight: 500;
      display: inline-flex;
      align-items: center;
      transition: all 0.2s;
    }
    
    .back-link:hover {
      color: var(--secondary-color);
      transform: translateX(-3px);
    }
    
    .action-buttons .btn {
      margin-bottom: 12px;
      padding: 12px 15px;
      display: flex;
      align-items: center;
      justify-content: flex-start;
    }
    
    .action-buttons .btn i {
      margin-right: 10px;
      font-size: 1.2rem;
    }
    
    .section-title {
      color: var(--primary-color);
      border-bottom: 2px solid var(--primary-color);
      padding-bottom: 8px;
      margin-bottom: 15px;
      font-weight: 600;
    }
    
    .card-title {
      font-weight: 600;
      color: var(--dark-color);
    }
    
    /* Custom scrollbar for JSON containers */
    .json-container::-webkit-scrollbar {
      width: 8px;
    }
    
    .json-container::-webkit-scrollbar-track {
      background: #334155;
      border-radius: 4px;
    }
    
    .json-container::-webkit-scrollbar-thumb {
      background: var(--primary-color);
      border-radius: 4px;
    }
    
    .json-container::-webkit-scrollbar-thumb:hover {
      background: var(--secondary-color);
    }
    
    /* Responsive adjustments */
    @media (max-width: 768px) {
      .container-main {
        margin-top: 15px;
      }
      
      .card-custom {
        margin-bottom: 20px;
      }
    }
  </style>
</head>
<body>
  <!-- Navigation Bar -->
  <nav class="navbar navbar-expand-lg navbar-dark navbar-custom">
    <div class="container">
      <a class="navbar-brand d-flex align-items-center" href="#">
        <i class="bi bi-calendar-event me-2" style="font-size: 1.5rem;"></i>
        <span class="fw-bold">Scheduler Dashboard</span>
      </a>
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
        <span class="navbar-toggler-icon"></span>
      </button>
      <div class="collapse navbar-collapse" id="navbarNav">
        <ul class="navbar-nav ms-auto">
          <li class="nav-item">
            <a class="nav-link active" href="#"><i class="bi bi-speedometer2 me-1"></i> Dashboard</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="#"><i class="bi bi-gear me-1"></i> Settings</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="#"><i class="bi bi-question-circle me-1"></i> Help</a>
          </li>
        </ul>
      </div>
    </div>
  </nav>

  <div class="container container-main">
    <!-- Alerts Section -->
    <?php if (!empty($messages)): ?>
      <?php foreach ($messages as $m): ?>
        <div class="alert alert-success alert-custom alert-dismissible fade show" role="alert">
          <i class="bi bi-check-circle-fill me-2"></i>
          <?php echo htmlspecialchars($m); ?>
          <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
    
    <?php if (!empty($errors)): ?>
      <div class="alert alert-danger alert-custom alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-triangle-fill me-2"></i>
        <?php echo htmlspecialchars(implode(' | ', $errors)); ?>
        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="alert"></button>
      </div>
    <?php endif; ?>

    <div class="row">
      <!-- Left Column - Actions & Debug -->
      <div class="col-lg-4">
        <!-- Actions Card -->
        <div class="card card-custom mb-4">
          <div class="card-header card-header-custom">
            <h5 class="card-title mb-0"><i class="bi bi-lightning-charge me-2"></i>Quick Actions</h5>
          </div>
          <div class="card-body">
            <div class="action-buttons">
              <form method="post" class="mb-3">
                <input type="hidden" name="action" value="assign_preview">
                <button class="btn btn-custom-outline w-100" type="submit">
                  <i class="bi bi-eye"></i> Preview Assignments
                </button>
              </form>

              <form method="post" onsubmit="return confirm('Commit assignments? This will write course_assignment rows.')" class="mb-3">
                <input type="hidden" name="action" value="assign_commit">
                <button class="btn btn-custom-primary w-100" type="submit">
                  <i class="bi bi-check-square"></i> Commit Assignments
                </button>
              </form>

              <form method="post" class="mb-3">
                <input type="hidden" name="action" value="generate_preview">
                <button class="btn btn-custom-outline w-100" type="submit">
                  <i class="bi bi-calendar-week"></i> Preview Timetable
                </button>
              </form>

              <form method="post" onsubmit="return confirm('Commit timetable? This will write lecture_schedule rows.')" class="mb-3">
                <input type="hidden" name="action" value="generate_commit">
                <button class="btn btn-custom-primary w-100" type="submit">
                  <i class="bi bi-calendar-check"></i> Commit Timetable
                </button>
              </form>

              <form method="post" onsubmit="return confirm('Run assign and generate in sequence?')">
                <input type="hidden" name="action" value="auto_run">
                <button class="btn btn-custom-success w-100">
                  <i class="bi bi-play-circle"></i> Run Assign + Generate (Auto)
                </button>
              </form>
            </div>
          </div>
        </div>


      </div>



    <div class="card card-custom mb-4">
      <div class="card-header card-header-custom">
        <h5 class="card-title mb-0"><i class="bi bi-eye me-2"></i>Latest Assign Preview</h5>
      </div>
      <div class="card-body">
        <div class="mb-2">
          <strong>Summary:</strong>
          <span class="ms-2">Total courses: <strong><?php echo intval($ap['summary']['total_courses'] ?? 0); ?></strong></span>
          <span class="ms-3">Assigned: <strong><?php echo intval($ap['summary']['assigned'] ?? count($assignments)); ?></strong></span>
          <span class="ms-3">Unassigned: <strong><?php echo intval($ap['summary']['unassigned'] ?? count($unassigned)); ?></strong></span>
        </div>

        <h6 class="mb-2">Assignments</h6>
        <div class="table-responsive mb-3">
          <table class="table table-striped table-bordered align-middle">
            <thead class="table-light">
              <tr>
                <th style="width:40px">#</th>
                <th>Course</th>
                <th>Faculty</th>
                <th>Notes</th>
              </tr>
            </thead>
            <tbody>
 <?php if (empty($assignments)): ?>
  <tr><td colspan="4" class="text-center text-muted">No assignments in preview</td></tr>
<?php else: foreach ($assignments as $i => $a):
  $idx = $i + 1;

  // Safely extract values
  $courseId   = is_array($a) && isset($a['course_id'])   ? (int)$a['course_id']   : (int)$a;
  $facultyId  = is_array($a) && isset($a['faculty_id'])  ? (int)$a['faculty_id']  : 0;
  $note       = is_array($a) && isset($a['note'])        ? $a['note']             : '';

  $courseLabel  = $courseMap[$courseId]  ?? ('Course '.$courseId);
  $facultyLabel = $facultyMap[$facultyId] ?? ($facultyId ? 'Faculty '.$facultyId : '-');
?>
  <tr>
    <td><?php echo $idx; ?></td>
    <td><?php echo htmlspecialchars($courseLabel); ?></td>
    <td><?php echo htmlspecialchars($facultyLabel); ?></td>
    <td><?php echo htmlspecialchars($note); ?></td>
  </tr>
<?php endforeach; endif; ?>
</tbody>
</table>
</div>

<?php if (!empty($unassigned)): ?>
  <h6 class="mb-2 text-warning">Unassigned Courses</h6>
  <div class="table-responsive">
    <table class="table table-sm table-bordered">
      <thead class="table-light">
        <tr>
          <th>Course</th>
          <th>Preferred Faculty</th>
          <th>Reason</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($unassigned as $u):
          $courseIdU  = is_array($u) && isset($u['course_id'])  ? (int)$u['course_id']  : (int)$u;
          $facultyIdU = is_array($u) && isset($u['faculty_id']) ? (int)$u['faculty_id'] : 0;
          $reason     = is_array($u) && isset($u['reason'])     ? $u['reason']          : 'Not available';

          $cLab = $courseMap[$courseIdU]  ?? ('Course '.$courseIdU);
          $fLab = $facultyIdU ? ($facultyMap[$facultyIdU] ?? 'Faculty '.$facultyIdU) : '-';
        ?>
          <tr>
            <td><?php echo htmlspecialchars($cLab); ?></td>
            <td><?php echo htmlspecialchars($fLab); ?></td>
            <td><?php echo htmlspecialchars($reason); ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>

</div>
</div>


<?php } // end if $ap ?>

<!-- Latest Assign Commit -->
<div class="card card-custom mb-4">
  <div class="card-header card-header-custom">
    <h5 class="card-title mb-0"><i class="bi bi-check-square me-2"></i>Latest Assign Commit</h5>
  </div>
  <div class="card-body">
    <?php if (!$ac): ?>
      <div class="alert alert-info mb-0">No assign commit data available.</div>
    <?php else: ?>
      <div class="mb-3">
        <strong>Summary:</strong>
        <span class="ms-2">Inserted: <strong><?php echo intval($ac['inserted'] ?? 0); ?></strong></span>
        <span class="ms-3">Total Courses: <strong><?php echo intval($ac_summary['total_courses'] ?? 0); ?></strong></span>
        <span class="ms-3">Assigned: <strong><?php echo intval($ac_summary['assigned'] ?? count($ac_assignments)); ?></strong></span>
        <span class="ms-3">Unassigned: <strong><?php echo intval($ac_summary['unassigned'] ?? 0); ?></strong></span>
      </div>

      <h6 class="mb-2">Assignments Committed</h6>
      <div class="table-responsive mb-3">
        <table class="table table-striped table-bordered align-middle">
          <thead class="table-light">
            <tr>
              <th style="width:40px">#</th>
              <th>Course</th>
              <th>Faculty</th>
              <th>Notes</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($ac_assignments)): ?>
              <tr><td colspan="4" class="text-center text-muted">No assignments were committed</td></tr>
            <?php else: foreach ($ac_assignments as $i => $a):
              $idx = $i + 1;
              $courseLabel = $courseMapAC[(int)$a['course_id']] ?? ('Course ' . (int)$a['course_id']);
              $facultyLabel = $facultyMapAC[(int)$a['faculty_id']] ?? ('Faculty ' . (int)$a['faculty_id']);
            ?>
              <tr>
                <td><?php echo $idx; ?></td>
                <td><?php echo htmlspecialchars($courseLabel); ?></td>
                <td><?php echo htmlspecialchars($facultyLabel); ?></td>
                <td><?php echo htmlspecialchars($a['note'] ?? ''); ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($ac['unassigned'] ?? [])): ?>
        <h6 class="mb-2 text-warning">Unassigned (from commit)</h6>
        <div class="table-responsive">
          <table class="table table-sm table-bordered">
            <thead class="table-light">
              <tr><th>Course</th><th>Preferred Faculty</th><th>Reason</th></tr>
            </thead>
            <tbody>
              <?php foreach ($ac['unassigned'] as $u):
                $cLab = $courseMapAC[(int)$u['course_id']] ?? ('Course '.(int)$u['course_id']);
                $fLab = isset($u['faculty_id']) ? ($facultyMapAC[(int)$u['faculty_id']] ?? ('Faculty '.(int)$u['faculty_id'])) : '-';
              ?>
                <tr>
                  <td><?php echo htmlspecialchars($cLab); ?></td>
                  <td><?php echo htmlspecialchars($fLab); ?></td>
                  <td><?php echo htmlspecialchars($u['reason'] ?? ''); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

     
<?php
// Choose which result to display: prefer commit then preview
$gen = $generateCommit ?? $generatePreview ?? null;
if (!$gen) {
    echo '<div class="alert alert-info">No generate preview or commit data available.</div>';
} else {
    $placements = $gen['placements'] ?? $gen['placements'] ?? [];
    $unplaced = $gen['unplaced'] ?? [];
    // Collect IDs to resolve names in one go
    $courseIds = array_unique(array_map(fn($p)=>$p['course_id'], $placements));
    $facultyIds = array_unique(array_map(fn($p)=>$p['faculty_id'], $placements));
    $roomIds = array_unique(array_map(fn($p)=>$p['classroom_id'], $placements));
    $timeslotIds = array_unique(array_map(fn($p)=>$p['timeslot_id'], $placements));

    // helper: batch fetch map id=>name for tables
    function fetchMap(PDO $pdo, string $table, string $idCol, string $labelCol, array $ids) {
        if (empty($ids)) return [];
        $in = implode(',', array_map('intval', $ids));
        $sql = "SELECT {$idCol}, {$labelCol} FROM {$table} WHERE {$idCol} IN ({$in})";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) $map[$r[$idCol]] = $r[$labelCol];
        return $map;
    }

    $courseMap = fetchMap($pdo, 'course', 'id', 'course_code', $courseIds);
    // optionally fetch title if you have one: change 'course_code' to 'course_title' or adjust
    $facultyMap = fetchMap($pdo, 'users', 'id', 'name', $facultyIds);
    $roomMap = fetchMap($pdo, 'classroom', 'id', 'room_code', $roomIds);
    // timeslot label normally provided in JSON as timeslot_label; fallback to DB
    $timeslotMap = [];
    if (!empty($timeslotIds)) {
        $in = implode(',', array_map('intval', $timeslotIds));
        $rows = $pdo->query("SELECT id, CONCAT(day, ' ', start_time, '-', end_time) AS label FROM timeslot WHERE id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $timeslotMap[$r['id']] = $r['label'];
    }

    // Render placements table
    ?>
   
    </div>

    <?php
    // Render unplaced list
    if (!empty($unplaced)): ?>
      
    <?php endif;
}
?>
 
<?php
// Helper once: map id => label (unique name to avoid redeclare)
if (!function_exists('fetchMapForScheduler')) {
    function fetchMapForScheduler(PDO $pdo, string $table, string $idCol, string $labelExpr, array $ids) {
        if (empty($ids)) return [];
        $in = implode(',', array_map('intval', $ids));
        $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
        $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
        return $map;
    }
}

$gen = $generateCommit ?? $generatePreview ?? null;
?>

<div class="card card-custom mb-4">
  <div class="card-header card-header-custom">
    <h5 class="card-title mb-0"><i class="bi bi-calendar-check me-2"></i>Latest Generate Commit</h5>
  </div>
  <div class="card-body">
    <?php if (!$gen): ?>
      <div class="alert alert-info mb-0">No generate commit/preview data available.</div>
    <?php else:
      $placements = $gen['placements'] ?? [];
      $unplaced   = $gen['unplaced'] ?? [];

      $courseIds   = array_unique(array_map(fn($p)=> (int)$p['course_id'], $placements));
      $facultyIds  = array_unique(array_map(fn($p)=> (int)$p['faculty_id'], $placements));
      $roomIds     = array_unique(array_map(fn($p)=> (int)$p['classroom_id'], $placements));
      $timeslotIds = array_unique(array_map(fn($p)=> (int)$p['timeslot_id'], $placements));

      // Use existing columns only
      $courseMap  = fetchMapForScheduler($pdo, 'course', 'id', "course_code", $courseIds);
      // If your schema uses full_name or first_name/last_name, change below accordingly
      $facultyMap = fetchMapForScheduler($pdo, 'users', 'id', "name", $facultyIds);
      $roomMap    = fetchMapForScheduler($pdo, 'classroom', 'id', "room_code", $roomIds);

      // Timeslot fallback (payload may have timeslot_label)
      $timeslotMap = [];
      if (!empty($timeslotIds)) {
        $in = implode(',', $timeslotIds);
        $rows = $pdo->query("SELECT id, CONCAT(day, ' ', start_time, '-', end_time) AS label FROM timeslot WHERE id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) $timeslotMap[(int)$r['id']] = $r['label'];
      }
    ?>
      <div class="mb-3">
        <strong>Summary:</strong>
        <span class="ms-2">Inserted: <strong><?php echo (int)($gen['inserted'] ?? 0); ?></strong></span>
        <span class="ms-3">Placed: <strong><?php echo (int)($gen['summary']['placed'] ?? count($placements)); ?></strong></span>
        <span class="ms-3">Unplaced: <strong><?php echo (int)($gen['summary']['unplaced'] ?? count($unplaced)); ?></strong></span>
      </div>

      <h6 class="mb-2">Placements</h6>
      <div class="table-responsive mb-3">
        <table class="table table-striped table-bordered align-middle">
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
              $courseLabel  = $courseMap[(int)$p['course_id']]   ?? ('Course '.$p['course_id']);
              $facultyLabel = $facultyMap[(int)$p['faculty_id']] ?? ('Faculty '.$p['faculty_id']);
              $roomLabel    = $roomMap[(int)$p['classroom_id']]  ?? ($p['room_code'] ?? ('Room '.$p['classroom_id']));
              $tsLabel      = $p['timeslot_label'] ?? ($timeslotMap[(int)$p['timeslot_id']] ?? ('TS '.$p['timeslot_id']));
            ?>
              <tr>
                <td><?php echo $idx; ?></td>
                <td><?php echo htmlspecialchars($courseLabel); ?></td>
                <td><?php echo htmlspecialchars($facultyLabel); ?></td>
                <td><?php echo htmlspecialchars($roomLabel); ?></td>
                <td><?php echo htmlspecialchars($tsLabel); ?></td>
                <td><?php echo htmlspecialchars($p['start_time'] ?? ''); ?></td>
                <td><?php echo htmlspecialchars($p['end_time'] ?? ''); ?></td>
                <td><?php echo htmlspecialchars($p['note'] ?? ''); ?></td>
              </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>

      <?php if (!empty($unplaced)): ?>
        <h6 class="mb-2 text-warning">Unplaced</h6>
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
                $cLab = $courseMap[(int)$u['course_id']]   ?? ('Course '.$u['course_id']);
                $fLab = $facultyMap[(int)$u['faculty_id']] ?? ('Faculty '.$u['faculty_id']);
              ?>
                <tr>
                  <td><?php echo htmlspecialchars($cLab); ?></td>
                  <td><?php echo htmlspecialchars($fLab); ?></td>
                  <td><?php echo htmlspecialchars($u['reason'] ?? ''); ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>

    <?php endif; ?>
  </div>
</div>

    <p class="mt-4 text-center">
      <a href="index.php" class="back-link">
        <i class="bi bi-arrow-left me-1"></i> Back to dashboard
      </a>
    </p>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0-alpha1/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // Add some interactive functionality
    document.addEventListener('DOMContentLoaded', function() {
      // Add animation to cards on load
      const cards = document.querySelectorAll('.card-custom');
      cards.forEach((card, index) => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        
        setTimeout(() => {
          card.style.transition = 'opacity 0.5s ease, transform 0.5s ease';
          card.style.opacity = '1';
          card.style.transform = 'translateY(0)';
        }, index * 100);
      });
      
      // Add confirmation for critical actions
      const criticalButtons = document.querySelectorAll('form[onsubmit] button');
      criticalButtons.forEach(button => {
        button.addEventListener('click', function(e) {
          if (!confirm(this.closest('form').getAttribute('onsubmit').match(/return confirm\('([^']+)'/)[1])) {
            e.preventDefault();
          }
        });
      });
    });
  </script>
</body>
</html>
