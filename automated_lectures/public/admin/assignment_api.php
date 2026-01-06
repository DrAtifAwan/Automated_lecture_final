<?php
// public/admin/assignment_api.php
session_start();
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../../includes/db.php';

// simple JSON responder
function resp($data){ echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }

// Access control
if (empty($_SESSION['user_id']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    resp(['ok'=>false, 'errors'=>['Forbidden']]);
}

$action = $_POST['action'] ?? '';
$adminId = (int)$_SESSION['user_id'];

// helper
function audit($pdo, $actorId, $action, $context=[]){
    $ins = $pdo->prepare("INSERT INTO audit_log (user_id, action, context, ip) VALUES (:uid, :action, :context, :ip)");
    $ins->execute([':uid'=>$actorId,':action'=>$action,':context'=>json_encode($context, JSON_UNESCAPED_UNICODE),':ip'=>$_SERVER['REMOTE_ADDR'] ?? null]);
}

// normalize bool
function nb($v){ $v = strtolower(trim((string)$v)); return in_array($v,['1','yes','y','true','t']) ? 1 : 0; }

// Validate assignment (faculty exist)
if ($action === 'validate_assign') {
    $course_id = (int)($_POST['course_id'] ?? 0);
    $faculty_id = (int)($_POST['faculty_id'] ?? 0);
    $errs = [];

    if (!$course_id) $errs[] = 'Missing course_id.';
    if (!$faculty_id) $errs[] = 'Missing faculty_id.';

    if (empty($errs)) {
        $stmt = $pdo->prepare("SELECT id, enrollment, multimedia_required FROM course WHERE id = :id LIMIT 1");
        $stmt->execute([':id'=>$course_id]);
        $c = $stmt->fetch(PDO::FETCH_ASSOC); if (!$c) $errs[] = 'Course not found.';
        $stmt = $pdo->prepare("SELECT id, is_active FROM users WHERE id = :id AND role = 'faculty' LIMIT 1");
        $stmt->execute([':id'=>$faculty_id]);
        $f = $stmt->fetch(PDO::FETCH_ASSOC); if (!$f) $errs[] = 'Faculty not found or inactive.';
    }

    if (!empty($errs)) resp(['ok'=>false,'errors'=>$errs]);
    resp(['ok'=>true]);
}

// Assign course to faculty (create or update course_assignment)
if ($action === 'assign_course') {
    $course_id = (int)($_POST['course_id'] ?? 0);
    $faculty_id = (int)($_POST['faculty_id'] ?? 0);

    if (!$course_id || !$faculty_id) resp(['ok'=>false,'errors'=>['Missing parameters']]);

    try {
        $pdo->beginTransaction();
        // upsert: if assignment exists update faculty else insert
        $stmt = $pdo->prepare("SELECT id FROM course_assignment WHERE course_id = :cid LIMIT 1");
        $stmt->execute([':cid'=>$course_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $upd = $pdo->prepare("UPDATE course_assignment SET faculty_id = :fid, assigned_at = NOW() WHERE id = :id");
            $upd->execute([':fid'=>$faculty_id, ':id'=>$row['id']]);
            $actionLabel = 'course_assignment_updated';
            $affectedId = $row['id'];
        } else {
            $ins = $pdo->prepare("INSERT INTO course_assignment (course_id, faculty_id, assigned_at) VALUES (:cid, :fid, NOW())");
            $ins->execute([':cid'=>$course_id, ':fid'=>$faculty_id]);
            $actionLabel = 'course_assignment_created';
            $affectedId = $pdo->lastInsertId();
        }
        audit($pdo, $adminId, $actionLabel, ['course_id'=>$course_id,'faculty_id'=>$faculty_id,'affected_id'=>$affectedId]);
        $pdo->commit();
        resp(['ok'=>true,'message'=>'Assignment applied','course_assignment_id'=>$affectedId]);
    } catch (Exception $ex) {
        $pdo->rollBack();
        resp(['ok'=>false,'errors'=>['DB error: '.$ex->getMessage()]]);
    }
}

// Unassign (delete course_assignment)
if ($action === 'unassign_course') {
    $course_id = (int)($_POST['course_id'] ?? 0);
    if (!$course_id) resp(['ok'=>false,'errors'=>['Missing course_id']]);
    try {
        $stmt = $pdo->prepare("DELETE FROM course_assignment WHERE course_id = :cid");
        $stmt->execute([':cid'=>$course_id]);
        audit($pdo, $adminId, 'course_assignment_deleted', ['course_id'=>$course_id]);
        resp(['ok'=>true]);
    } catch (Exception $ex) { resp(['ok'=>false,'errors'=>['DB: '.$ex->getMessage()]]); }
}

// Validate placement: capacity, multimedia, double-booking
if ($action === 'validate_placement') {
    $course_id = (int)($_POST['course_id'] ?? 0);
    $faculty_id = (int)($_POST['faculty_id'] ?? 0);
    $timeslot_id = (int)($_POST['timeslot_id'] ?? 0);
    $classroom_id = (int)($_POST['classroom_id'] ?? 0);
    $errs = [];

    if (!$course_id || !$faculty_id || !$timeslot_id || !$classroom_id) $errs[] = 'Missing parameters.';

    // load course
    $stmt = $pdo->prepare("SELECT id, enrollment, multimedia_required FROM course WHERE id = :id LIMIT 1");
    $stmt->execute([':id'=>$course_id]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) $errs[] = 'Course not found.';

    // load room
    $stmt = $pdo->prepare("SELECT id, capacity, multimedia_available FROM classroom WHERE id = :id LIMIT 1");
    $stmt->execute([':id'=>$classroom_id]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$room) $errs[] = 'Classroom not found.';

    // check capacity
    if ($course && $room && ((int)$room['capacity'] < (int)$course['enrollment'])) {
        $errs[] = "Room capacity ({$room['capacity']}) is less than course enrollment ({$course['enrollment']}).";
    }

    // check multimedia
    if ($course && $room && ((int)$course['multimedia_required'] && !(int)$room['multimedia_available'])) {
        $errs[] = "Course requires multimedia but classroom does not support it.";
    }

    // check faculty booking at timeslot
    if ($faculty_id) {
        $stmt = $pdo->prepare("SELECT ls.id FROM lecture_schedule ls WHERE ls.faculty_id = :fid AND ls.timeslot_id = :ts LIMIT 1");
        $stmt->execute([':fid'=>$faculty_id, ':ts'=>$timeslot_id]);
        if ($stmt->fetch()) $errs[] = 'Faculty is already booked for the selected timeslot.';
    }

    // check room booking at timeslot
    $stmt = $pdo->prepare("SELECT ls.id FROM lecture_schedule ls WHERE ls.classroom_id = :rid AND ls.timeslot_id = :ts LIMIT 1");
    $stmt->execute([':rid'=>$classroom_id, ':ts'=>$timeslot_id]);
    if ($stmt->fetch()) $errs[] = 'Classroom is already booked for the selected timeslot.';

    if (!empty($errs)) resp(['ok'=>false,'errors'=>$errs]);
    resp(['ok'=>true]);
}

// Apply placement (create or move lecture_schedule row)
if ($action === 'apply_placement') {
    $course_id = (int)($_POST['course_id'] ?? 0);
    $faculty_id = (int)($_POST['faculty_id'] ?? 0);
    $timeslot_id = (int)($_POST['timeslot_id'] ?? 0);
    $classroom_id = (int)($_POST['classroom_id'] ?? 0);

    // revalidate server-side (repeat checks)
    // reuse validate_placement code by calling as function inline
    $errs = [];

    // minimal param check
    if (!$course_id || !$faculty_id || !$timeslot_id || !$classroom_id) $errs[] = 'Missing parameters.';

    // load course & room (and check)
    $stmt = $pdo->prepare("SELECT id, enrollment, multimedia_required FROM course WHERE id = :id LIMIT 1");
    $stmt->execute([':id'=>$course_id]);
    $course = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$course) $errs[] = 'Course not found.';

    $stmt = $pdo->prepare("SELECT id, capacity, multimedia_available FROM classroom WHERE id = :id LIMIT 1");
    $stmt->execute([':id'=>$classroom_id]);
    $room = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$room) $errs[] = 'Classroom not found.';

    if ($course && $room) {
        if ((int)$room['capacity'] < (int)$course['enrollment']) $errs[] = "Room capacity is less than course enrollment.";
        if ((int)$course['multimedia_required'] && !(int)$room['multimedia_available']) $errs[] = "Classroom lacks required multimedia.";
    }

    // check faculty booking
    $stmt = $pdo->prepare("SELECT id FROM lecture_schedule WHERE faculty_id = :fid AND timeslot_id = :ts LIMIT 1");
    $stmt->execute([':fid'=>$faculty_id, ':ts'=>$timeslot_id]);
    if ($stmt->fetch()) $errs[] = 'Faculty is already booked for this timeslot.';

    // check room booking
    $stmt = $pdo->prepare("SELECT id FROM lecture_schedule WHERE classroom_id = :rid AND timeslot_id = :ts LIMIT 1");
    $stmt->execute([':rid'=>$classroom_id, ':ts'=>$timeslot_id]);
    if ($stmt->fetch()) $errs[] = 'Classroom is already booked for this timeslot.';

    if (!empty($errs)) resp(['ok'=>false,'errors'=>$errs]);

    // All good — insert lecture_schedule (or if a lecture already exists for this course in same timeslot skip duplicate)
    try {
        $pdo->beginTransaction();
        // optional: delete any existing lecture rows for same course+timeslot? Here we only insert new
        $chk = $pdo->prepare("SELECT id FROM lecture_schedule WHERE course_id = :cid AND timeslot_id = :ts LIMIT 1");
        $chk->execute([':cid'=>$course_id, ':ts'=>$timeslot_id]);
        if ($chk->fetch()) {
            $pdo->commit();
            resp(['ok'=>false,'errors'=>['An identical lecture schedule row already exists.']]);
        }

        $ins = $pdo->prepare("INSERT INTO lecture_schedule (course_id, faculty_id, classroom_id, timeslot_id, created_at) VALUES (:cid, :fid, :rid, :ts, NOW())");
        $ins->execute([':cid'=>$course_id, ':fid'=>$faculty_id, ':rid'=>$classroom_id, ':ts'=>$timeslot_id]);

        // ensure course assignment exists for this faculty (upsert)
        $stmt = $pdo->prepare("SELECT id FROM course_assignment WHERE course_id = :cid LIMIT 1");
        $stmt->execute([':cid'=>$course_id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $upd = $pdo->prepare("UPDATE course_assignment SET faculty_id = :fid, assigned_at = NOW() WHERE id = :id");
            $upd->execute([':fid'=>$faculty_id, ':id'=>$row['id']]);
            audit($pdo, $adminId, 'course_assignment_updated_via_place', ['course_id'=>$course_id,'faculty_id'=>$faculty_id]);
        } else {
            $ins2 = $pdo->prepare("INSERT INTO course_assignment (course_id, faculty_id, assigned_at) VALUES (:cid, :fid, NOW())");
            $ins2->execute([':cid'=>$course_id, ':fid'=>$faculty_id]);
            audit($pdo, $adminId, 'course_assignment_created_via_place', ['course_id'=>$course_id,'faculty_id'=>$faculty_id]);
        }

        audit($pdo, $adminId, 'lecture_schedule_created', ['course_id'=>$course_id,'faculty_id'=>$faculty_id,'classroom_id'=>$classroom_id,'timeslot_id'=>$timeslot_id]);
        $pdo->commit();
        resp(['ok'=>true,'message'=>'Lecture scheduled.']);
    } catch (Exception $ex) {
        $pdo->rollBack();
        resp(['ok'=>false,'errors'=>['DB: '.$ex->getMessage()]]);
    }
}

// Delete lecture row
if ($action === 'delete_lecture') {
    $lecture_id = (int)($_POST['lecture_id'] ?? 0);
    if (!$lecture_id) resp(['ok'=>false,'errors'=>['Missing lecture_id']]);
    try {
        $stmt = $pdo->prepare("DELETE FROM lecture_schedule WHERE id = :id");
        $stmt->execute([':id'=>$lecture_id]);
        audit($pdo, $adminId, 'lecture_schedule_deleted', ['lecture_id'=>$lecture_id]);
        resp(['ok'=>true]);
    } catch (Exception $ex) { resp(['ok'=>false,'errors'=>['DB: '.$ex->getMessage()]]); }
}

// Unknown action
resp(['ok'=>false,'errors'=>['Unknown action']]);
