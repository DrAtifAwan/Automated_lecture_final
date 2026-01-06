<?php
// public/faculty/index.php
session_start();
require_once __DIR__ . '/../../includes/db.php';

// Access control: only logged-in faculty
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'faculty') {
  header('Location: ../login.php');
  exit;
}

$fid = (int) $_SESSION['user_id'];

// Fetch faculty basic info
$stmt = $pdo->prepare("SELECT id, name, faculty_code, department, designation, email FROM users WHERE id = :id LIMIT 1");
$stmt->execute([':id' => $fid]);
$faculty = $stmt->fetch(PDO::FETCH_ASSOC);

// Stats: number of assigned courses, number of scheduled lectures, number of preferences submitted
$stats = [
  'assigned_courses' => 0,
  'scheduled_lectures' => 0,
  'preferences' => 0
];

$stmt = $pdo->prepare("SELECT COUNT(*) FROM course_assignment WHERE faculty_id = :fid");
$stmt->execute([':fid' => $fid]);
$stats['assigned_courses'] = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM lecture_schedule WHERE faculty_id = :fid");
$stmt->execute([':fid' => $fid]);
$stats['scheduled_lectures'] = (int)$stmt->fetchColumn();

$stmt = $pdo->prepare("SELECT COUNT(*) FROM faculty_preference WHERE faculty_id = :fid");
$stmt->execute([':fid' => $fid]);
$stats['preferences'] = (int)$stmt->fetchColumn();

// Upcoming lectures: join lecture_schedule -> course, classroom, timeslot (limit 6)
$stmt = $pdo->prepare("
  SELECT ls.id, c.course_code, c.title, cr.room_code, t.day, t.start_time, t.end_time
  FROM lecture_schedule ls
  JOIN course c ON c.id = ls.course_id
  JOIN classroom cr ON cr.id = ls.classroom_id
  JOIN timeslot t ON t.id = ls.timeslot_id
  WHERE ls.faculty_id = :fid
  ORDER BY FIELD(t.day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), t.start_time
  LIMIT 6
");
$stmt->execute([':fid' => $fid]);
$upcoming = $stmt->fetchAll(PDO::FETCH_ASSOC);

?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Faculty Dashboard — Automated Timetable</title>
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
    
    .user-code {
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
    
    .profile-card {
      background: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
      color: white;
      border-radius: 16px;
      padding: 25px;
      box-shadow: 0 10px 30px rgba(67, 97, 238, 0.3);
      position: relative;
      overflow: hidden;
    }
    
    .profile-card::before {
      content: '';
      position: absolute;
      top: -50px;
      right: -50px;
      width: 150px;
      height: 150px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.1);
    }
    
    .profile-card::after {
      content: '';
      position: absolute;
      bottom: -80px;
      left: -80px;
      width: 200px;
      height: 200px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.05);
    }
    
    .profile-avatar {
      width: 80px;
      height: 80px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.15);
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 2rem;
      font-weight: 600;
      margin-right: 20px;
      border: 2px solid rgba(255, 255, 255, 0.3);
    }
    
    .profile-details h4 {
      font-weight: 700;
      margin-bottom: 5px;
    }
    
    .profile-details p {
      margin-bottom: 5px;
      opacity: 0.9;
      font-size: 0.95rem;
    }
    
    .profile-stats {
      display: flex;
      justify-content: space-between;
      margin-top: 25px;
      position: relative;
      z-index: 1;
    }
    
    .stat-item {
      text-align: center;
      flex: 1;
    }
    
    .stat-number {
      font-size: 1.8rem;
      font-weight: 700;
      display: block;
      line-height: 1;
    }
    
    .stat-label {
      font-size: 0.85rem;
      opacity: 0.8;
    }
    
    .profile-actions {
      margin-top: 20px;
      display: flex;
      gap: 10px;
      position: relative;
      z-index: 1;
    }
    
    .btn-profile {
      background: rgba(255, 255, 255, 0.2);
      color: white;
      border: 1px solid rgba(255, 255, 255, 0.3);
      border-radius: 8px;
      padding: 8px 16px;
      font-size: 0.9rem;
      transition: all 0.3s;
    }
    
    .btn-profile:hover {
      background: white;
      color: var(--primary);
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
    
    .module-card {
      cursor: pointer;
      height: 100%;
      border-radius: 12px;
      overflow: hidden;
      transition: all 0.3s;
    }
    
    .module-card:hover {
      transform: translateY(-5px);
      box-shadow: 0 10px 25px rgba(0, 0, 0, 0.1);
    }
    
    .module-icon {
      width: 60px;
      height: 60px;
      border-radius: 12px;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.5rem;
      margin-right: 15px;
    }
    
    .module-content h5 {
      font-weight: 600;
      margin-bottom: 5px;
      color: var(--dark);
    }
    
    .module-content p {
      color: #6c757d;
      font-size: 0.9rem;
      margin-bottom: 0;
    }
    
    .lecture-item {
      padding: 15px 0;
      border-bottom: 1px solid #f1f3f9;
      transition: background 0.2s;
    }
    
    .lecture-item:hover {
      background: #f8f9fa;
    }
    
    .lecture-item:last-child {
      border-bottom: none;
    }
    
    .lecture-course {
      font-weight: 600;
      color: var(--dark);
      margin-bottom: 4px;
    }
    
    .lecture-details {
      color: #6c757d;
      font-size: 0.9rem;
    }
    
    .lecture-time {
      display: inline-block;
      background: rgba(67, 97, 238, 0.1);
      color: var(--primary);
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 0.8rem;
      font-weight: 500;
    }
    
    .lecture-room {
      display: inline-block;
      background: rgba(76, 201, 240, 0.1);
      color: var(--info);
      padding: 3px 8px;
      border-radius: 6px;
      font-size: 0.8rem;
      font-weight: 500;
      margin-left: 5px;
    }
    
    .no-data {
      text-align: center;
      padding: 30px 20px;
      color: #6c757d;
    }
    
    .no-data i {
      font-size: 2.5rem;
      margin-bottom: 15px;
      opacity: 0.5;
    }
    
    @media (max-width: 768px) {
      .profile-stats {
        flex-direction: column;
        gap: 15px;
      }
      
      .stat-item {
        text-align: left;
        display: flex;
        justify-content: space-between;
        align-items: center;
      }
      
      .profile-actions {
        flex-direction: column;
      }
      
      .user-info {
        text-align: left;
        margin-bottom: 15px;
      }
    }
  </style>
</head>
<body>
  <!-- Navigation Bar -->
  <nav class="navbar navbar-expand-lg">
    <div class="container">
      <a class="navbar-brand" href="../index.php">
        <i class="fas fa-calendar-alt me-2"></i>AutoTimetable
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
            <a class="nav-link" href="preferences.php">Preferences</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="availability.php">Availability</a>
          </li>
          <li class="nav-item">
            <a class="nav-link" href="../scheduler/schedule.php">Timetable</a>
          </li>
        </ul>
        
        <div class="d-flex align-items-center">
          <div class="user-info me-3">
            <div class="user-name"><?php echo htmlspecialchars($faculty['name']); ?></div>
            <div class="user-code"><?php echo htmlspecialchars($faculty['faculty_code'] ?? ''); ?></div>
          </div>
          <a href="../logout.php" class="btn btn-logout">
            <i class="fas fa-sign-out-alt me-1"></i> Logout
          </a>
        </div>
      </div>
    </div>
  </nav>

  <!-- Dashboard Content -->
  <div class="dashboard-container">
    <div class="container">
      <div class="row g-4">
        <!-- Left Column - Profile and Upcoming Lectures -->
        <div class="col-lg-4">
          <!-- Profile Card -->
          <div class="profile-card">
            <div class="d-flex align-items-center">
              <div class="profile-avatar">
                <?php echo strtoupper(substr($faculty['name'],0,1)); ?>
              </div>
              <div class="profile-details">
                <h4><?php echo htmlspecialchars($faculty['name']); ?></h4>
                <p><?php echo htmlspecialchars($faculty['designation'] ?? 'Faculty Member'); ?></p>
                <p><?php echo htmlspecialchars($faculty['department'] ?? 'Department'); ?></p>
              </div>
            </div>

            <!-- Stats -->
            <div class="profile-stats">
              <div class="stat-item">
                <span class="stat-number"><?php echo $stats['assigned_courses']; ?></span>
                <div class="stat-label">Courses</div>
              </div>
              <div class="stat-item">
                <span class="stat-number"><?php echo $stats['scheduled_lectures']; ?></span>
                <div class="stat-label">Lectures</div>
              </div>
              <div class="stat-item">
                <span class="stat-number"><?php echo $stats['preferences']; ?></span>
                <div class="stat-label">Preferences</div>
              </div>
            </div>

            <!-- Action Buttons -->
            <div class="profile-actions">
              <a href="profile.php" class="btn btn-profile">
                <i class="fas fa-user-edit me-1"></i> Edit Profile
              </a>
              <a href="preferences.php" class="btn btn-profile">
                <i class="fas fa-star me-1"></i> Preferences
              </a>
            </div>
          </div>

          <!-- Upcoming Lectures Card -->
          <div class="card">
            <div class="card-header">
              <h5 class="card-title">
                <i class="fas fa-clock me-2 text-primary"></i>Upcoming Lectures
              </h5>
            </div>
            <div class="card-body">
              <?php if (empty($upcoming)): ?>
                <div class="no-data">
                  <i class="fas fa-calendar-times"></i>
            <!-- My Timetable -->
            <div class="col-md-16">
              <div class="card module-card" onclick="location.href='../scheduler/schedule.php'">
                <div class="card-body">
                  <div class="d-flex align-items-center">
                    <div class="module-icon bg-warning text-white">
                      <i class="fas fa-table"></i>
                    </div>
                    <div class="module-content">
                      <h6>Timetable</h6>
                      <p>View  timetable</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>
                </div>
              <?php else: ?>
                <div class="lecture-list">
                  <?php foreach ($upcoming as $lecture): ?>
                    <div class="lecture-item">
                      <div class="lecture-course">
                        <?php echo htmlspecialchars($lecture['course_code']); ?> - <?php echo htmlspecialchars($lecture['title']); ?>
                      </div>
                      <div class="lecture-details">
                        <span class="lecture-time">
                          <i class="fas fa-calendar-day me-1"></i>
                          <?php echo htmlspecialchars($lecture['day']); ?> 
                          <?php echo substr($lecture['start_time'], 0, 5); ?>-<?php echo substr($lecture['end_time'], 0, 5); ?>
                        </span>
                        <span class="lecture-room">
                          <i class="fas fa-door-open me-1"></i>
                          <?php echo htmlspecialchars($lecture['room_code']); ?>
                        </span>
                      </div>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>

        <!-- Right Column - Modules -->
        <div class="col-lg-8">
          <div class="row g-3">
            <!-- My Preferences -->
            <div class="col-md-6">
              <div class="card module-card" onclick="location.href='preferences.php'">
                <div class="card-body">
                  <div class="d-flex align-items-center">
                    <div class="module-icon bg-primary text-white">
                      <i class="fas fa-star"></i>
                    </div>
                    <div class="module-content">
                      <h5>My Preferences</h5>
                      <p>Submit or update ranked course preferences</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- Availability -->
            <div class="col-md-6">
              <div class="card module-card" onclick="location.href='availability.php'">
                <div class="card-body">
                  <div class="d-flex align-items-center">
                    <div class="module-icon bg-success text-white">
                      <i class="fas fa-calendar-check"></i>
                    </div>
                    <div class="module-content">
                      <h5>Availability</h5>
                      <p>Mark available timeslots for scheduling</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>

            <!-- My Timetable -->
            <div class="col-md-6">
              <div class="card module-card" onclick="location.href='../scheduler/schedule.php'">
                <div class="card-body">
                  <div class="d-flex align-items-center">
                    <div class="module-icon bg-warning text-white">
                      <i class="fas fa-table"></i>
                    </div>
                    <div class="module-content">
                      <h5>My Timetable</h5>
                      <p>View your personal weekly timetable</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>


            <!-- Messages -->
            <div class="col-md-6">
              <div class="card module-card" onclick="location.href='messages.php'">
                <div class="card-body">
                  <div class="d-flex align-items-center">
                    <div class="module-icon bg-secondary text-white">
                      <i class="fas fa-envelope"></i>
                    </div>
                    <div class="module-content">
                      <h5>Messages</h5>
                      <p>Notifications and admin messages</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // Add active state to module cards on click
    document.querySelectorAll('.module-card').forEach(card => {
      card.addEventListener('mousedown', function() {
        this.style.transform = 'translateY(0)';
      });
      
      card.addEventListener('mouseup', function() {
        this.style.transform = 'translateY(-5px)';
      });
    });
  </script>
</body>
</html>