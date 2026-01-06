<?php
// public/login.php
session_start();
require_once __DIR__ . '/../includes/db.php'; // adjust path if your includes folder is elsewhere

// If already logged in redirect
if (!empty($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'admin')
        header('Location: admin/index.php');
    elseif ($_SESSION['role'] === 'faculty')
        header('Location: faculty/index.php');
    elseif ($_SESSION['role'] === 'coordinator')
        header('Location: coordinator/index.php');
    elseif ($_SESSION['role'] === 'student')
        header('Location: student/dashboard.php');
    else
        header('Location: index.php');
    exit;
}

$errors = [];
$messages = [];

/* helpers */
function isValidEmail($e) {
    return filter_var($e, FILTER_VALIDATE_EMAIL);
}

function isStrongPassword($p) {
    return strlen($p) >= 8;
}

/* --- Registration (self-register for faculty / student / coordinator) --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register'])) {

    $name = trim($_POST['name'] ?? '');
    $facultyCode = strtoupper(trim($_POST['faculty_code'] ?? ''));
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirm = $_POST['confirm_password'] ?? '';
    $roleInput = $_POST['role'] ?? 'faculty';

    if ($name === '')
        $errors[] = 'Full name is required.';

    if ($facultyCode === '' && $roleInput === 'faculty')
        $errors[] = 'Faculty Code is required for faculty.';

    if (!isValidEmail($email))
        $errors[] = 'Valid email is required.';

    if (!isStrongPassword($password))
        $errors[] = 'Password must be at least 8 characters.';

    if ($password !== $confirm)
        $errors[] = 'Passwords do not match.';

    if (empty($errors)) {

        // check uniqueness
        $stmt = $pdo->prepare("
            SELECT id FROM users
            WHERE email = :email OR (faculty_code = :fcode AND faculty_code <> '')
            LIMIT 1
        ");
        $stmt->execute([':email' => $email, ':fcode' => $facultyCode]);

        if ($stmt->fetch()) {
            $errors[] = 'Email or Faculty Code already registered.';
        } else {
            $hash = password_hash($password, PASSWORD_BCRYPT);

            // restrict self-registration role (do not allow admin)
            $role = in_array($roleInput, ['faculty','student','coordinator']) ? $roleInput : 'faculty';

            $ins = $pdo->prepare("
                INSERT INTO users (name, faculty_code, email, password, role, is_active, created_at)
                VALUES (:name, :fcode, :email, :pass, :role, 1, NOW())
            ");

            $ok = $ins->execute([
                ':name' => $name,
                ':fcode' => $facultyCode ?: null,
                ':email' => $email,
                ':pass' => $hash,
                ':role' => $role
            ]);

            if ($ok)
                $messages[] = 'Registration successful. You can now log in.';
            else
                $errors[] = 'Registration failed, please try again later.';
        }
    }
}

/* --- Login (faculty / admin / student / coordinator) --- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login'])) {

    $email = trim($_POST['login_email'] ?? '');
    $password = $_POST['login_password'] ?? '';

    if (!isValidEmail($email)) {
        $errors[] = 'Enter a valid email.';
    } else {
        $stmt = $pdo->prepare("
            SELECT id, name, email, password, role, is_active
            FROM users
            WHERE email = :email
            LIMIT 1
        ");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user) {
            $errors[] = 'No account found with that email.';
        } else {
            // treat absent is_active as active (fallback)
            $isActive = isset($user['is_active']) ? (int)$user['is_active'] : 1;
            if ($isActive !== 1) {
                $errors[] = 'Account inactive. Contact administrator.';
            } elseif (!password_verify($password, $user['password'])) {
                $errors[] = 'Incorrect password.';
            } else {
                // login success
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user['id'];
                $_SESSION['user_name'] = $user['name'];
                $_SESSION['role'] = $user['role'];

                // redirect by role
                if ($user['role'] === 'admin')
                    header('Location: admin/index.php');
                elseif ($user['role'] === 'faculty')
                    header('Location: faculty/index.php');
                elseif ($user['role'] === 'coordinator')
                    header('Location: coordinator/index.php');
                elseif ($user['role'] === 'student')
                    header('Location: student/dashboard.php');
                else
                    header('Location: index.php');

                exit;
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>Login / Register - Automated Lecture Timetable</title>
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
      --danger: #e63946;
      --warning: #ff9e00;
    }
    
    body {
      background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
      font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 20px;
    }
    
    .auth-container {
      max-width: 1100px;
      width: 100%;
      background: white;
      border-radius: 20px;
      overflow: hidden;
      box-shadow: 0 15px 50px rgba(0, 0, 0, 0.15);
      display: flex;
      min-height: 650px;
    }
    
    .auth-left {
      background: linear-gradient(135deg, var(--primary) 0%, var(--secondary) 100%);
      color: white;
      padding: 50px 40px;
      width: 45%;
      display: flex;
      flex-direction: column;
      justify-content: space-between;
      position: relative;
      overflow: hidden;
    }
    
    .auth-left::before {
      content: '';
      position: absolute;
      top: -50px;
      right: -50px;
      width: 200px;
      height: 200px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.1);
    }
    
    .auth-left::after {
      content: '';
      position: absolute;
      bottom: -80px;
      left: -80px;
      width: 250px;
      height: 250px;
      border-radius: 50%;
      background: rgba(255, 255, 255, 0.1);
    }
    
    .auth-right {
      padding: 50px 40px;
      width: 55%;
      display: flex;
      flex-direction: column;
      justify-content: center;
    }
    
    .auth-header {
      margin-bottom: 40px;
    }
    
    .auth-logo {
      display: flex;
      align-items: center;
      margin-bottom: 15px;
    }
    
    .auth-logo i {
      font-size: 2rem;
      margin-right: 12px;
      color: var(--primary);
    }
    
    .auth-logo h1 {
      font-size: 1.8rem;
      font-weight: 700;
      margin: 0;
      color: var(--dark);
    }
    
    .auth-subtitle {
      color: #6c757d;
      font-size: 1rem;
    }
    
    .form-toggle {
      display: flex;
      background: #f1f3f9;
      border-radius: 12px;
      padding: 6px;
      margin-bottom: 30px;
    }
    
    .toggle-btn {
      flex: 1;
      padding: 12px;
      text-align: center;
      border-radius: 10px;
      background: transparent;
      border: none;
      font-weight: 600;
      color: #6c757d;
      transition: all 0.3s ease;
      cursor: pointer;
    }
    
    .toggle-btn.active {
      background: white;
      color: var(--primary);
      box-shadow: 0 4px 10px rgba(0, 0, 0, 0.08);
    }
    
    .form-panel {
      display: none;
    }
    
    .form-panel.active {
      display: block;
      animation: fadeIn 0.5s ease;
    }
    
    @keyframes fadeIn {
      from { opacity: 0; transform: translateY(10px); }
      to { opacity: 1; transform: translateY(0); }
    }
    
    .form-group {
      position: relative;
      margin-bottom: 25px;
    }
    
    .form-control {
      padding: 14px 16px 14px 48px;
      border-radius: 12px;
      border: 2px solid #e9ecef;
      font-size: 1rem;
      transition: all 0.3s;
    }
    
    .form-control:focus {
      border-color: var(--primary);
      box-shadow: 0 0 0 3px rgba(67, 97, 238, 0.15);
    }
    
    .input-icon {
      position: absolute;
      left: 16px;
      top: 15px;
      color: #6c757d;
      font-size: 1.1rem;
      transition: color 0.3s;
    }
    
    .form-control:focus + .input-icon {
      color: var(--primary);
    }
    
    .btn-auth {
      background: linear-gradient(to right, var(--primary), var(--secondary));
      color: white;
      border: none;
      padding: 14px;
      border-radius: 12px;
      font-weight: 600;
      font-size: 1rem;
      width: 100%;
      transition: all 0.3s;
      box-shadow: 0 4px 15px rgba(67, 97, 238, 0.3);
    }
    
    .btn-auth:hover {
      transform: translateY(-2px);
      box-shadow: 0 6px 20px rgba(67, 97, 238, 0.4);
    }
    
    .auth-footer {
      display: flex;
      justify-content: space-between;
      margin-top: 20px;
      font-size: 0.9rem;
    }
    
    .auth-footer a {
      color: var(--primary);
      text-decoration: none;
      font-weight: 500;
      transition: color 0.3s;
    }
    
    .auth-footer a:hover {
      color: var(--secondary);
    }
    
    .password-strength {
      margin-top: 8px;
      height: 6px;
      border-radius: 3px;
      background: #e9ecef;
      overflow: hidden;
    }
    
    .strength-bar {
      height: 100%;
      width: 0;
      border-radius: 3px;
      transition: width 0.3s, background 0.3s;
    }
    
    .strength-text {
      font-size: 0.8rem;
      margin-top: 5px;
      text-align: right;
    }
    
    .feature-list {
      list-style: none;
      padding: 0;
      margin: 0;
    }
    
    .feature-list li {
      margin-bottom: 20px;
      display: flex;
      align-items: flex-start;
    }
    
    .feature-list i {
      background: rgba(255, 255, 255, 0.2);
      width: 36px;
      height: 36px;
      border-radius: 50%;
      display: flex;
      align-items: center;
      justify-content: center;
      margin-right: 15px;
      flex-shrink: 0;
    }
    
    .feature-list h5 {
      margin: 0 0 5px;
      font-weight: 600;
    }
    
    .feature-list p {
      margin: 0;
      opacity: 0.9;
      font-size: 0.9rem;
    }
    
    .alert-custom {
      border-radius: 12px;
      border: none;
      padding: 16px;
      margin-bottom: 25px;
    }
    
    .alert-success {
      background: rgba(75, 181, 67, 0.1);
      color: var(--success);
    }
    
    .alert-danger {
      background: rgba(230, 57, 70, 0.1);
      color: var(--danger);
    }
    
    @media (max-width: 992px) {
      .auth-container {
        flex-direction: column;
        max-width: 500px;
      }
      
      .auth-left, .auth-right {
        width: 100%;
      }
      
      .auth-left {
        padding: 30px 25px;
      }
    }
    
    @media (max-width: 576px) {
      body {
        padding: 15px;
      }
      
      .auth-container {
        border-radius: 15px;
      }
      
      .auth-left, .auth-right {
        padding: 30px 20px;
      }
    }
  </style>
</head>
<body>
  <div class="auth-container">
    <div class="auth-left">
      <div>
        <h2 class="mb-3">Automated Lecture Timetable System</h2>
        <p class="mb-4">Streamline your university scheduling with our intelligent timetable generation system.</p>
        
        <ul class="feature-list">
          <li>
            <i class="fas fa-calendar-check"></i>
            <div>
              <h5>Automated Scheduling</h5>
              <p>Generate optimized timetables automatically</p>
            </div>
          </li>
          <li>
            <i class="fas fa-users"></i>
            <div>
              <h5>Multi-User Access</h5>
              <p>Different access levels for admins, faculty, and students</p>
            </div>
          </li>
          <li>
            <i class="fas fa-cogs"></i>
            <div>
              <h5>Smart Constraints</h5>
              <p>Accommodates faculty preferences and classroom capacities</p>
            </div>
          </li>
        </ul>
      </div>
      
      <div class="small text-light opacity-75">
        <i class="fas fa-info-circle me-1"></i> Need an admin account? Contact an existing administrator.
      </div>
    </div>

    <div class="auth-right">
      <div class="auth-header">
        <div class="auth-logo">
          <i class="fas fa-calendar-alt"></i>
          <h1>AutoTimetable</h1>
        </div>
        <p class="auth-subtitle">Sign in to your account or register for a new one</p>
      </div>

      <?php if (!empty($messages)): foreach ($messages as $m): ?>
        <div class="alert alert-success alert-custom">
          <i class="fas fa-check-circle me-2"></i> <?php echo htmlspecialchars($m); ?>
        </div>
      <?php endforeach; endif; ?>

      <?php if (!empty($errors)): ?>
        <div class="alert alert-danger alert-custom">
          <i class="fas fa-exclamation-triangle me-2"></i>
          <strong>Please fix the following:</strong>
          <ul class="mb-0 mt-2">
            <?php foreach ($errors as $e) echo '<li>'.htmlspecialchars($e).'</li>'; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="form-toggle">
        <button class="toggle-btn active" data-target="panel-login">Sign In</button>
        <button class="toggle-btn" data-target="panel-register">Register</button>
      </div>

      <!-- LOGIN FORM -->
      <div id="panel-login" class="form-panel active">
        <form method="post" novalidate>
          <div class="form-group">
            <i class="fas fa-envelope input-icon"></i>
            <input type="email" name="login_email" class="form-control" placeholder="Email address" required>
          </div>
          
          <div class="form-group">
            <i class="fas fa-lock input-icon"></i>
            <input type="password" name="login_password" id="login-pass" class="form-control" placeholder="Password" required>
          </div>
          
          <input type="hidden" name="login" value="1">
          <button type="submit" class="btn-auth mb-3">
            <i class="fas fa-sign-in-alt me-2"></i> Sign In
          </button>
          
          <div class="auth-footer">
            <a href="admin/login.php">
              <i class="fas fa-user-shield me-1"></i> Admin Login
            </a>
            <a href="#">
              <i class="fas fa-key me-1"></i> Forgot password?
            </a>
          </div>
        </form>
      </div>

      <!-- REGISTER FORM -->
      <div id="panel-register" class="form-panel">
        <form method="post" novalidate>
          <div class="form-group">
            <i class="fas fa-user input-icon"></i>
            <input type="text" name="name" class="form-control" placeholder="Full name" required>
          </div>

          <div class="form-group">
            <i class="fas fa-id-badge input-icon"></i>
            <input type="text" name="faculty_code" class="form-control" placeholder="Faculty Code (e.g., DCS001)" >
            <small class="form-text text-muted">Required for faculty, optional for students</small>
          </div>

          <div class="form-group">
            <i class="fas fa-envelope input-icon"></i>
            <input type="email" name="email" class="form-control" placeholder="Email address" required>
          </div>

          <div class="form-group">
            <i class="fas fa-lock input-icon"></i>
            <input type="password" name="password" id="reg-pass" class="form-control" placeholder="Password" required oninput="updatePasswordStrength(this.value)">
            <div class="password-strength">
              <div class="strength-bar" id="password-strength-bar"></div>
            </div>
            <div class="strength-text" id="password-strength-text">Password strength</div>
          </div>

          <div class="form-group">
            <i class="fas fa-lock input-icon"></i>
            <input type="password" name="confirm_password" id="reg-confirm" class="form-control" placeholder="Confirm password" required>
          </div>

          <div class="form-group">
            <select name="role" class="form-control">
              <option value="faculty">Faculty Member</option>
              <option value="student">Student</option>
              <option value="coordinator">Class Coordinator</option>
            </select>
          </div>

          <input type="hidden" name="register" value="1">
          <button type="submit" class="btn-auth mb-3">
            <i class="fas fa-user-plus me-2"></i> Create Account
          </button>
          
          <div class="auth-footer">
            <span>Already have an account?</span>
            <a href="#" class="switch-form" data-target="panel-login">Sign in here</a>
          </div>
        </form>
      </div>
    </div>
  </div>

  <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
  <script>
    // Toggle between login and register forms
    document.querySelectorAll('.toggle-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        document.querySelectorAll('.toggle-btn').forEach(x => x.classList.remove('active'));
        btn.classList.add('active');
        const target = btn.getAttribute('data-target');
        document.querySelectorAll('.form-panel').forEach(p => p.classList.remove('active'));
        document.getElementById(target).classList.add('active');
      });
    });

    // Switch form from internal links
    document.querySelectorAll('.switch-form').forEach(link => {
      link.addEventListener('click', e => {
        e.preventDefault();
        const target = link.getAttribute('data-target');
        document.querySelectorAll('.toggle-btn').forEach(x => {
          x.classList.toggle('active', x.getAttribute('data-target') === target);
        });
        document.querySelectorAll('.form-panel').forEach(p => p.classList.remove('active'));
        document.getElementById(target).classList.add('active');
      });
    });

    // Password strength indicator
    function updatePasswordStrength(password) {
      const strengthBar = document.getElementById('password-strength-bar');
      const strengthText = document.getElementById('password-strength-text');
      
      // Calculate password strength
      let strength = 0;
      let feedback = '';
      
      if (password.length >= 8) strength += 25;
      if (password.match(/[a-z]/) && password.match(/[A-Z]/)) strength += 25;
      if (password.match(/\d/)) strength += 25;
      if (password.match(/[^a-zA-Z\d]/)) strength += 25;
      
      // Update strength bar
      strengthBar.style.width = strength + '%';
      
      // Update colors and text based on strength
      if (strength < 50) {
        strengthBar.style.background = '#e63946';
        feedback = 'Weak password';
      } else if (strength < 75) {
        strengthBar.style.background = '#ff9e00';
        feedback = 'Medium strength';
      } else {
        strengthBar.style.background = '#4bb543';
        feedback = 'Strong password';
      }
      
      strengthText.textContent = feedback;
    }
  </script>
</body>
</html>