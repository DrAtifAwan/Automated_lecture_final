<?php
// public/scheduler/schedule.php
// Faculty view: show latest generate commit placements and unplaced items
session_start();

// Access control: only faculty allowed (adjust as needed)
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'faculty') {
    header('Location: ../login.php');
    exit;
}

$uid = (int) $_SESSION['user_id'];

// include DB connection (expects $pdo)
require_once __DIR__ . '/../../includes/db.php';

// safe output helper
function safe($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

// fetch id->label map helper
function fetchMapForScheduler(PDO $pdo, string $table, string $idCol, string $labelExpr, array $ids) {
    if (empty($ids)) return [];
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
    if (empty($ids)) return [];
    $in = implode(',', $ids);
    $sql = "SELECT {$idCol} AS id, {$labelExpr} AS label FROM {$table} WHERE {$idCol} IN ({$in})";
    $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) $map[(int)$r['id']] = $r['label'];
    return $map;
}

// Try to load admin debug JSON (generate commit latest)
$jsonPath = __DIR__ . '/../admin/tmp/generate_commit_latest.json';
$gen = null;
if (file_exists($jsonPath) && is_readable($jsonPath)) {
    $raw = file_get_contents($jsonPath);
    $tmp = json_decode($raw, true);
    if (is_array($tmp)) $gen = $tmp;
}

// Prepare arrays
$placements = [];
$unplaced = [];
$summary = null;
$userName = '';

// fetch current faculty name for label matching
try {
    $stmt = $pdo->prepare("SELECT name FROM users WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $uid]);
    $userName = $stmt->fetchColumn() ?: '';
} catch (Throwable $e) {
    // ignore
}

// If JSON present, filter placements/unplaced for this faculty
if (is_array($gen)) {
    $allPlacements = is_array($gen['placements'] ?? null) ? $gen['placements'] : [];
    $allUnplaced   = is_array($gen['unplaced'] ?? null)   ? $gen['unplaced']   : [];
    $summary       = is_array($gen['summary'] ?? null)    ? $gen['summary']    : null;

    foreach ($allPlacements as $p) {
        if (!is_array($p)) continue;
        $fid = isset($p['faculty_id']) ? (int)$p['faculty_id'] : 0;
        if ($fid === $uid) {
            $placements[] = $p;
            continue;
        }
        if (!empty($p['faculty']) && $userName !== '' && stripos($p['faculty'], $userName) !== false) {
            $placements[] = $p;
            continue;
        }
    }

    foreach ($allUnplaced as $u) {
        if (!is_array($u)) continue;
        $fid = isset($u['faculty_id']) ? (int)$u['faculty_id'] : 0;
        if ($fid === $uid) {
            $unplaced[] = $u;
            continue;
        }
        if (!empty($u['faculty']) && $userName !== '' && stripos($u['faculty'], $userName) !== false) {
            $unplaced[] = $u;
            continue;
        }
    }
}

// If no placements from JSON, fallback to lecture_schedule DB table
if (empty($placements)) {
    $sql = "
        SELECT ls.id, ls.course_id, c.course_code, c.title AS course_title,
               ls.faculty_id, u.name AS faculty_name,
               ls.classroom_id, cl.room_code,
               ls.timeslot_id, t.label AS timeslot_label, t.start_time AS ts_start, t.end_time AS ts_end,
               ls.created_at
        FROM lecture_schedule ls
        LEFT JOIN course c ON c.id = ls.course_id
        LEFT JOIN users u ON u.id = ls.faculty_id
        LEFT JOIN classroom cl ON cl.id = ls.classroom_id
        LEFT JOIN timeslot t ON t.id = ls.timeslot_id
        WHERE ls.faculty_id = :uid
        ORDER BY FIELD(t.day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), t.start_time
    ";
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':uid' => $uid]);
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
                'timeslot_label'=> $r['timeslot_label'] ?? ($r['ts_start'] ? ($r['ts_start'].'-'.$r['ts_end']) : ''),
                'start_time'    => $r['ts_start'] ?? '',
                'end_time'      => $r['ts_end'] ?? '',
                'note'          => '',
            ];
        }
    } catch (Throwable $e) {
        // ignore DB errors here
    }
}

// If still empty and scheduler_runs table exists, try to read last committed generate run
if (empty($placements)) {
    try {
        $stmt = $pdo->query("
            SELECT result, unplaced
            FROM scheduler_runs
            WHERE run_type = 'generate'
            ORDER BY created_at DESC
            LIMIT 1
        ");
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            // result may be JSON text or null; unplaced column may be JSON
            $res = null;
            if (!empty($row['result'])) {
                $res = json_decode($row['result'], true);
            }
            if (is_array($res)) {
                $allPlacements = is_array($res['placements'] ?? null) ? $res['placements'] : [];
                foreach ($allPlacements as $p) {
                    if (!is_array($p)) continue;
                    $fid = isset($p['faculty_id']) ? (int)$p['faculty_id'] : 0;
                    if ($fid === $uid) $placements[] = $p;
                    elseif (!empty($p['faculty']) && $userName !== '' && stripos($p['faculty'], $userName) !== false) $placements[] = $p;
                }
                $allUnplaced = is_array($res['unplaced'] ?? null) ? $res['unplaced'] : [];
                foreach ($allUnplaced as $u) {
                    if (!is_array($u)) continue;
                    $fid = isset($u['faculty_id']) ? (int)$u['faculty_id'] : 0;
                    if ($fid === $uid) $unplaced[] = $u;
                    elseif (!empty($u['faculty']) && $userName !== '' && stripos($u['faculty'], $userName) !== false) $unplaced[] = $u;
                }
                $summary = $res['summary'] ?? $summary;
            } else {
                // try unplaced column (JSON)
                $ujson = $row['unplaced'] ?? null;
                if ($ujson) {
                    $allUnplaced = json_decode($ujson, true);
                    if (is_array($allUnplaced)) {
                        foreach ($allUnplaced as $u) {
                            if (!is_array($u)) continue;
                            $fid = isset($u['faculty_id']) ? (int)$u['faculty_id'] : 0;
                            if ($fid === $uid) $unplaced[] = $u;
                            elseif (!empty($u['faculty']) && $userName !== '' && stripos($u['faculty'], $userName) !== false) $unplaced[] = $u;
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        // ignore
    }
}

// Build maps for labels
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

$courseMap  = fetchMapForScheduler($pdo, 'course', 'id', "course_code", $courseIds);
$facultyMap = fetchMapForScheduler($pdo, 'users', 'id', "name", $facultyIds);
$roomMap    = fetchMapForScheduler($pdo, 'classroom', 'id', "room_code", $roomIds);

// timeslot map using virtual label column
$timeslotMap = [];
if (!empty($timeslotIds)) {
    $in = implode(',', $timeslotIds);
    $rows = $pdo->query("SELECT id, label FROM timeslot WHERE id IN ({$in})")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) $timeslotMap[(int)$r['id']] = $r['label'];
}

// Summary fallbacks
$insertedCount = (int)($gen['inserted'] ?? $summary['inserted'] ?? 0);
$placedCount   = (int)($summary['placed'] ?? count($placements));
$unplacedCount = (int)($summary['unplaced'] ?? count($unplaced));

// HTML output
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>My Schedule</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="/path/to/bootstrap.min.css" rel="stylesheet"> <!-- adjust path -->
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
  <div class="container">
    <div class="d-flex justify-content-between align-items-center mb-3">
      <h3>My Timetable</h3>
      <div>
        <a href="/public/logout.php" class="btn btn-outline-secondary btn-sm">Logout</a>
      </div>
    </div>

    <div class="card card-custom mb-4">
      <div class="card-header card-header-custom">
        <h5 class="card-title mb-0"><i class="bi bi-calendar-check me-2"></i>Latest Generate Commit</h5>
      </div>
      <div class="card-body">
        <?php if (empty($placements) && empty($unplaced) && $insertedCount === 0): ?>
          <div class="alert alert-info mb-0">No generate commit/preview data available.</div>
        <?php else: ?>
          <div class="mb-3">
            <strong>Summary:</strong>
            <span class="ms-2">Inserted: <strong><?php echo $insertedCount; ?></strong></span>
            <span class="ms-3">Placed: <strong><?php echo $placedCount; ?></strong></span>
            <span class="ms-3">Unplaced: <strong><?php echo $unplacedCount; ?></strong></span>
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
                  // course label
                  $courseLabel = '';
                  if (!empty($p['course_id'])) $courseLabel = $courseMap[(int)$p['course_id']] ?? ('Course '.(int)$p['course_id']);
                  elseif (!empty($p['course_code'])) $courseLabel = $p['course_code'];
                  elseif (!empty($p['course_title'])) $courseLabel = $p['course_title'];

                  // faculty label
                  $facultyLabel = !empty($p['faculty_id']) ? ($facultyMap[(int)$p['faculty_id']] ?? ('Faculty '.(int)$p['faculty_id'])) : ($p['faculty'] ?? '-');

                  // room label
                  $roomLabel = !empty($p['classroom_id']) ? ($roomMap[(int)$p['classroom_id']] ?? ('Room '.(int)$p['classroom_id'])) : ($p['room_code'] ?? '-');

                  // timeslot label
                  $tsLabel = $p['timeslot_label'] ?? ($timeslotMap[(int)($p['timeslot_id'] ?? 0)] ?? '');

                  $start = $p['start_time'] ?? ($p['ts_start'] ?? '');
                  $end   = $p['end_time']   ?? ($p['ts_end'] ?? '');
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

    <p class="mt-4 text-center">
      <a href="/public/index.php" class="back-link">
      </a>
    </p>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    document.addEventListener('DOMContentLoaded', function() {
      const cards = document.querySelectorAll('.card-custom');
      cards.forEach((card, index) => {
        card.style.opacity = '0';
        card.style.transform = 'translateY(20px)';
        setTimeout(() => {
          card.style.transition = 'opacity 0.45s ease, transform 0.45s ease';
          card.style.opacity = '1';
          card.style.transform = 'translateY(0)';
        }, index * 80);
      });
    });
  </script>
</body>
</html>
