<?php
session_start();
require_once __DIR__ . '/../../includes/db.php';

if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ../login.php');
    exit;
}

$adminId = (int) $_SESSION['user_id'];
$errors = [];
$messages = [];

function e($v){ return htmlspecialchars($v ?? '', ENT_QUOTES, 'UTF-8'); }

$counts = [
    'users' => 0,
    'faculty' => 0,
    'courses' => 0,
    'classrooms' => 0,
    'timeslots' => 0,
    'assignments' => 0,
    'scheduled_slots' => 0
];

try {
    $stmt = $pdo->query("SELECT COUNT(*) FROM users");
    $counts['users'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role = 'faculty'");
    $stmt->execute();
    $counts['faculty'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM course");
    $counts['courses'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM classroom");
    $counts['classrooms'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM timeslot");
    $counts['timeslots'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM course_assignment");
    $counts['assignments'] = (int)$stmt->fetchColumn();

    $stmt = $pdo->query("SELECT COUNT(*) FROM lecture_schedule");
    $counts['scheduled_slots'] = (int)$stmt->fetchColumn();
} catch (Exception $ex) {
    $errors[] = "Failed to fetch counts: " . $ex->getMessage();
}


$schedulerAvailable = false;
if (file_exists(__DIR__ . '/../../services/SchedulerService.php')) {
    require_once __DIR__ . '/../../services/SchedulerService.php';
    if (class_exists('SchedulerService')) {
        $schedulerAvailable = true;
        $scheduler = new SchedulerService($pdo);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    try {
        if (!$schedulerAvailable) {
            throw new Exception('SchedulerService not found. Implement services/SchedulerService.php with required methods.');
        }

        if ($action === 'assign_preview') {
            $result = $scheduler->assignInstructorsPreview();
            $messages[] = "Assign preview completed. Summary: " . e(json_encode($result));
        } elseif ($action === 'assign_commit') {
            $pdo->beginTransaction();
            $result = $scheduler->assignInstructorsCommit();
            $pdo->commit();
            $messages[] = "Assign commit completed. Summary: " . e(json_encode($result));
        } elseif ($action === 'generate_preview') {
            $result = $scheduler->generateTimetablePreview();
            $messages[] = "Generate preview completed. Summary: " . e(json_encode($result));
        } elseif ($action === 'generate_commit') {
            $pdo->beginTransaction();
            $result = $scheduler->generateTimetableCommit();
            $pdo->commit();
            $messages[] = "Generate commit completed. Summary: " . e(json_encode($result));
        } else {
            $errors[] = "Unknown action.";
        }
        $stmt = $pdo->query("SELECT id, run_type, created_at, executed_by, result FROM scheduler_runs ORDER BY created_at DESC LIMIT 1");
        $lastRun = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $errors[] = "Operation failed: " . $ex->getMessage();
    }
}

$serviceNote = $schedulerAvailable ? '' : 'Scheduler service not found; preview/commit will not run until SchedulerService is implemented.';

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Admin Dashboard — Automated Timetable</title>
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
  <style>
    :root {
      --primary: #4361ee;
      --secondary: #3f37c9;
      --accent: #4cc9f0;
      --light: #f8f9fa;
      --dark: #212529;
      --success: #4bb543;
      --warning: #ff9e00;
      --info: #4895ef;
      --danger: #e63946;
    }
    
    body {
      background: linear-gradient(135deg, #f5f7fa 0%, #e4e8f0 100%);
      font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
      min-height: 100vh;
    }
    
    .navbar {
      background: white;
      box-shadow: 0 2px 15px rgba(0, 0, 0, 0.08);
      padding: 12px 0;
    }
    
    .navbar-brand {
      font-weight: 700;
      color: var(--primary) !important;
      font-size: 1.4rem;
    }
    
    .user-info {
      text-align: right;
    }
    
    .user-name {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 2px;
    }
    
    .user-role {
      color: #6c757d;
      font-size: 0.85rem;
    }
    
    .btn-logout {
      background: transparent;
      border: 1px solid #dee2e6;
      color: #6c757d;
      padding: 6px 12px;
      border-radius: 8px;
      transition: all 0.3s;
    }
    
    .btn-logout:hover {
      background: #f8f9fa;
      color: var(--primary);
    }
    
    .dashboard-container {
      padding: 30px 0;
    }
    
    .card {
      border: none;
      border-radius: 12px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
      transition: transform 0.3s, box-shadow 0.3s;
      margin-bottom: 20px;
    }
    
    .card:hover {
      transform: translateY(-5px);
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
    }
    
    .card-header {
      background: white;
      border-bottom: 1px solid #eef2f7;
      padding: 15px 20px;
      border-radius: 12px 12px 0 0 !important;
    }
    
    .card-title {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 0;
      font-size: 1.1rem;
    }
    
    .stat-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      text-align: center;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
      transition: transform 0.3s, box-shadow 0.3s;
      height: 100%;
    }
    
    .stat-card:hover {
      transform: translateY(-5px);
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
    }
    
    .stat-icon {
      width: 60px;
      height: 60px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.5rem;
      margin: 0 auto 15px;
    }
    
    .stat-number {
      font-size: 2rem;
      font-weight: 700;
      color: var(--dark);
      display: block;
      line-height: 1;
    }
    
    .stat-label {
      color: #6c757d;
      font-size: 0.9rem;
      margin-top: 5px;
    }
    
    .action-card {
      background: white;
      border-radius: 12px;
      padding: 20px;
      box-shadow: 0 5px 15px rgba(0, 0, 0, 0.05);
      height: 100%;
    }
    
    .btn-action {
      width: 100%;
      margin-bottom: 10px;
      padding: 10px 15px;
      border-radius: 8px;
      font-weight: 500;
      transition: all 0.3s;
    }
    
    .btn-preview {
      background: rgba(67, 97, 238, 0.1);
      color: var(--primary);
      border: 1px solid rgba(67, 97, 238, 0.2);
    }
    
    .btn-preview:hover {
      background: var(--primary);
      color: white;
    }
    
    .btn-commit {
      background: var(--primary);
      color: white;
      border: 1px solid var(--primary);
    }
    
    .btn-commit:hover {
      background: var(--secondary);
      border-color: var(--secondary);
    }
    
    .btn-manage {
      background: transparent;
      color: #6c757d;
      border: 1px solid #dee2e6;
      text-align: left;
      padding: 8px 15px;
    }
    
    .btn-manage:hover {
      background: #f8f9fa;
      color: var(--primary);
    }
    
    .run-item {
      padding: 15px 0;
      border-bottom: 1px solid #f1f3f9;
    }
    
    .run-item:last-child {
      border-bottom: none;
    }
    
    .run-type {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 5px;
    }
    
    .run-details {
      color: #6c757d;
      font-size: 0.9rem;
      margin-bottom: 5px;
    }
    
    .run-result {
      background: #f8f9fa;
      padding: 10px;
      border-radius: 6px;
      font-family: monospace;
      font-size: 0.85rem;
      color: #495057;
      margin-top: 8px;
    }
    
    .alert-custom {
      border-radius: 12px;
      border: none;
      padding: 16px;
      margin-bottom: 25px;
    }
    
    .alert-warning {
      background: rgba(255, 158, 0, 0.1);
      color: var(--warning);
      border-left: 4px solid var(--warning);
    }
    
    .alert-success {
      background: rgba(75, 181, 67, 0.1);
      color: var(--success);
      border-left: 4px solid var(--success);
    }
    
    .alert-danger {
      background: rgba(230, 57, 70, 0.1);
      color: var(--danger);
      border-left: 4px solid var(--danger);
    }
    
    .code-block {
      background: #f8f9fa;
      border-radius: 8px;
      padding: 15px;
      font-family: monospace;
      font-size: 0.85rem;
      color: #495057;
      overflow-x: auto;
      margin: 10px 0;
    }
    
    .nav-link {
      color: #6c757d;
      font-weight: 500;
      padding: 8px 16px;
      border-radius: 8px;
      transition: all 0.3s;
    }
    
    .nav-link:hover, .nav-link.active {
      background: rgba(67, 97, 238, 0.1);
      color: var(--primary);
    }
    
    @media (max-width: 768px) {
      .user-info {
        text-align: left;
        margin-bottom: 15px;
      }
    }
  </style>
</head>
<body>
  <nav class="navbar navbar-expand-lg">
    <div class="container">
      <a class="navbar-brand" href="../index.php">
        <i class="fas fa-cog me-2"></i>Admin Dashboard
      </a>
      
      <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
        <span class="navbar-toggler-icon"></span>
      </button>
      
      <div class="collapse navbar-collapse" id="navbarNav">
        <ul class="navbar-nav me-auto">
          <li class="nav-item">
            <a class="nav-link active" href="index.php">Dashboard</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="users.php">Users</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="courses.php">Courses</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="classrooms.php">Classrooms</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="timeslots.php">Timeslots</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="requests.php">Requests</a>
          </li>
        </ul>
        
        <div class="d-flex align-items-center">
          <div class="user-info me-3">
            <div class="user-name">Administrator</div>
            <div class="user-role">System Admin</div>
          </div>
<a href="logout.php" class="btn btn-logout">
  <i class="fas fa-sign-out-alt me-1"></i> Logout
</a>


        </div>
      </div>
    </div>
  </nav>

  <div class="dashboard-container">
    <div class="container">
      <?php if ($serviceNote): ?>
        <div class="alert alert-warning alert-custom">
          <i class="fas fa-exclamation-triangle me-2"></i>
          <?php echo e($serviceNote); ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($messages)): foreach ($messages as $m): ?>
        <div class="alert alert-success alert-custom">
          <i class="fas fa-check-circle me-2"></i> <?php echo e($m); ?>
        </div>
      <?php endforeach; endif; ?>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-custom">
          <i class="fas fa-exclamation-circle me-2"></i>
          <strong>Operation failed:</strong>
          <ul class="mb-0 mt-2">
            <?php foreach ($errors as $err) echo '<li>'.e($err).'</li>'; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="row g-4 mb-4">
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-primary text-white">
              <i class="fas fa-users"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['users']); ?></span>
            <div class="stat-label">Total Users</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-success text-white">
              <i class="fas fa-chalkboard-teacher"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['faculty']); ?></span>
            <div class="stat-label">Faculty Members</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-info text-white">
              <i class="fas fa-book"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['courses']); ?></span>
            <div class="stat-label">Courses</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-warning text-white">
              <i class="fas fa-building"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['classrooms']); ?></span>
            <div class="stat-label">Classrooms</div>
          </div>
        </div>
        
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-secondary text-white">
              <i class="fas fa-clock"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['timeslots']); ?></span>
            <div class="stat-label">Timeslots</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-dark text-white">
              <i class="fas fa-tasks"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['assignments']); ?></span>
            <div class="stat-label">Assignments</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon bg-danger text-white">
              <i class="fas fa-calendar-day"></i>
            </div>
            <span class="stat-number"><?php echo e($counts['scheduled_slots']); ?></span>
            <div class="stat-label">Scheduled Slots</div>
          </div>
        </div>
        <div class="col-md-3 col-sm-6">
          <div class="stat-card">
            <div class="stat-icon" style="background: linear-gradient(135deg, var(--primary) 0%, var(--accent) 100%); color: white;">
              <i class="fas fa-cogs"></i>
            </div>
            <span class="stat-number"><?php echo $schedulerAvailable ? 'Ready' : 'Setup'; ?></span>
            <div class="stat-label">Scheduler Status</div>
          </div>
        </div>
      </div>
<div class="row g-4">
  <!-- Left Column - Scheduler button and Management -->
  <div class="col-lg-4">
    <div class="action-card">
      <h5 class="card-title mb-3">
        <i class="fas fa-rocket me-2 text-primary"></i>Scheduler
      </h5>

      <div class="mb-4">
        <h6 class="mb-2">Run Scheduler</h6>
        <p class="small text-muted mb-2">Open the scheduler page to run assignment and timetable generation in one place.</p>
        <a href="scheduler.php" class="btn btn-action btn-primary mb-2" <?php if(!$schedulerAvailable) echo 'aria-disabled="true"'; ?>>
          <i class="fas fa-play me-2"></i>Open Scheduler
        </a>
      </div>

      <div>
        <h6 class="mb-2">Management</h6>
        <a href="users.php" class="btn btn-action btn-manage mb-1 d-block">
          <i class="fas fa-users me-2"></i>Manage Users
        </a>
        <a href="courses.php" class="btn btn-action btn-manage mb-1 d-block">
          <i class="fas fa-book me-2"></i>Manage Courses
        </a>
        <a href="classrooms.php" class="btn btn-action btn-manage mb-1 d-block">
          <i class="fas fa-building me-2"></i>Manage Classrooms
        </a>
        <a href="timeslots.php" class="btn btn-action btn-manage mb-1 d-block">
          <i class="fas fa-clock me-2"></i>Manage Timeslots
        </a>
        <a href="requests.php" class="btn btn-action btn-manage mb-1 d-block">
          <i class="fas fa-inbox me-2"></i>Review Requests
        </a>
      </div>
    </div>
  </div>

  <!-- Right Column - Scheduler page teaser and quick notes -->
  <div class="col-lg-8">
    <div class="card">
      <div class="card-header">
        <h5 class="card-title">
          <i class="fas fa-list-alt me-2 text-success"></i>Scheduler Overview
        </h5>
      </div>
      <div class="card-body">
        <p class="mb-3">Click <strong>Open Scheduler</strong> to go to the scheduler page where you can:</p>
        <ul>
          <li>Preview and commit instructor assignments</li>
          <li>Preview and commit timetable generation</li>
          <li>See detailed debug output and run history</li>
        </ul>

        <div class="mt-3">
          <h6 class="mb-2">Quick checks</h6>
          <div class="row">
            <div class="col-sm-6">
              <div class="small text-muted">Courses</div>
              <div class="fw-bold"><?php echo e($counts['courses']); ?></div>
            </div>
            <div class="col-sm-6">
              <div class="small text-muted">Faculty</div>
              <div class="fw-bold"><?php echo e($counts['faculty']); ?></div>
            </div>
          </div>

          <div class="mt-3">
            <p class="small text-muted mb-1">Scheduler status: <strong><?php echo $schedulerAvailable ? 'Ready' : 'Setup required'; ?></strong></p>
            <p class="small text-muted">If the scheduler reports no placements, open the Scheduler page and follow the guided steps there (preview → commit).</p>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    document.querySelectorAll('form').forEach(form => {
      if (form.querySelector('button.btn-commit')) {
        form.addEventListener('submit', function(e) {
          const action = this.querySelector('input[name="action"]').value;
          if (action.includes('commit')) {
            if (!confirm('This action will write to the database. Are you sure you want to proceed?')) {
              e.preventDefault();
            }
          }
        });
      }
    });
  </script>
</body>
</html>