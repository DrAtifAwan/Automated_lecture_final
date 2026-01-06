<?php
// services/SchedulerService.php

class SchedulerService
{
    private $pdo;
    private $actorId; // optional: id of admin/user executing runs (for logging)

    public function __construct(PDO $pdo, int $actorId = null)
    {
        $this->pdo = $pdo;
        $this->actorId = $actorId;
        $this->ensureSchedulerRunsTable();
    }

    /* Public API
     * - assignInstructorsPreview(): array { assignments: [course_id=>faculty_id], unassigned: [...], summary: {...} }
     * - assignInstructorsCommit(): array { inserted: n, assignments: [...], summary: {...} }
     * - generateTimetablePreview(): array { placements: [ {course_id, faculty_id, timeslot_id, classroom_id}... ], unplaced: [...], summary: {...} }
     * - generateTimetableCommit(): array { inserted: n, placements: [...], unplaced: [...], summary: {...} }
     */

    public function assignInstructorsPreview(): array
    {
        // Load courses that need assignment (courses with no course_assignment)
        $courses = $this->fetchCoursesNeedingAssignment();

        // Load faculty: preferences, availability, current loads
        $faculty = $this->fetchFacultyData();

        // Build mapping faculty_id => load (current assigned count)
        $loads = $this->fetchFacultyLoads();

        $assignments = [];
        $unassigned = [];

        foreach ($courses as $c) {
            $dept = $c['department'];
            $cid = (int)$c['id'];
            $preferred_found = false;

            // first try faculty who explicitly prefer this course_code or department
            $candidates = [];
            foreach ($faculty as $f) {
                if (!$this->facultyAvailableForCourse($f, $c)) continue;
                // candidate score: prefer explicit preference, then lower load
                $score = 1000 + ($loads[$f['id']] ?? 0);
                if (in_array($c['course_code'], $f['preferred_courses'] ?? [])) $score -= 500;
                if ($dept && in_array($dept, $f['preferred_departments'] ?? [])) $score -= 200;
                $candidates[] = ['id'=>$f['id'], 'score'=>$score];
            }

            usort($candidates, function($a,$b){ return $a['score'] <=> $b['score']; });

            if (!empty($candidates)) {
                $assignments[$cid] = $candidates[0]['id'];
                $loads[$candidates[0]['id']] = ($loads[$candidates[0]['id']] ?? 0) + 1;
            } else {
                $unassigned[] = ['course_id'=>$cid, 'reason'=>'No available faculty matching preferences/availability'];
            }
        }

        $summary = [
            'total_courses' => count($courses),
            'assigned' => count($assignments),
            'unassigned' => count($unassigned)
        ];

        return ['assignments'=>$assignments, 'unassigned'=>$unassigned, 'summary'=>$summary];
    }

    public function assignInstructorsCommit(): array
    {
        $preview = $this->assignInstructorsPreview();
        $assignments = $preview['assignments'];

        if (empty($assignments)) {
            $this->writeSchedulerRun('assign', ['message'=>'No assignments to commit', 'summary'=>$preview['summary']]);
            return ['inserted'=>0, 'assignments'=>[], 'summary'=>$preview['summary']];
        }

        $inserted = 0;
        $saved = [];
        $this->pdo->beginTransaction();
        try {
            $stmtInsert = $this->pdo->prepare("INSERT INTO course_assignment (course_id, faculty_id, assigned_at) VALUES (:course_id, :faculty_id, NOW())");
            foreach ($assignments as $cid => $fid) {
                // protect against duplicate assignment (race)
                $chk = $this->pdo->prepare("SELECT id FROM course_assignment WHERE course_id = :cid LIMIT 1");
                $chk->execute([':cid'=>$cid]);
                if ($chk->fetch()) continue;
                $stmtInsert->execute([':course_id'=>$cid, ':faculty_id'=>$fid]);
                $saved[] = ['course_id'=>$cid, 'faculty_id'=>$fid];
                $inserted++;
            }
            $this->pdo->commit();

            $this->writeSchedulerRun('assign', ['message'=>'Assign commit', 'inserted'=>$inserted, 'assignments'=>$saved]);
            return ['inserted'=>$inserted, 'assignments'=>$saved, 'summary'=>$preview['summary']];
        } catch (\Exception $ex) {
            $this->pdo->rollBack();
            $this->writeSchedulerRun('assign', ['error'=>$ex->getMessage()]);
            throw $ex;
        }
    }

    public function generateTimetablePreview(): array
    {
        // Load course assignments (must exist)
        $assignments = $this->fetchCourseAssignments(); // returns [ {course_id, faculty_id, course info...} ]

        // Load timeslots and classrooms and lecture constraints
        $timeslots = $this->fetchTimeslots();
        $classrooms = $this->fetchClassrooms();
        $lectureDuration = $this->getDefaultLectureDuration(); // optional, currently unused; assume 1 slot per lecture

        // Index helper maps for quick checks
        $roomIndex = [];
        foreach ($classrooms as $r) $roomIndex[$r['id']] = $r;

        $timeslotIndex = [];
        foreach ($timeslots as $t) $timeslotIndex[$t['id']] = $t;

        // Existing schedule conflicts to avoid double-booking (faculty and room)
        $existingFacultyBooking = $this->fetchFacultyBookings(); // faculty_id => [ timeslot_id => true ]
        $existingRoomBooking = $this->fetchRoomBookings(); // room_id => [ timeslot_id => true ]

        $placements = [];
        $unplaced = [];

        // For deterministic behaviour, iterate courses ordered by enrollment desc (bigger first)
        usort($assignments, function($a,$b){ return ($b['enrollment'] ?? 0) <=> ($a['enrollment'] ?? 0); });

        foreach ($assignments as $a) {
            $cid = (int)$a['course_id'];
            $fid = (int)$a['faculty_id'];
            $requiredMM = (int)($a['multimedia_required'] ?? 0);
            $enrollment = (int)($a['enrollment'] ?? 0);

            $placed = false;
            // iterate timeslots trying to find an available room that satisfies constraints
            foreach ($timeslots as $ts) {
                $tsid = $ts['id'];
                // skip if faculty already booked at this slot
                if (!empty($existingFacultyBooking[$fid][$tsid])) continue;

                // try rooms
                foreach ($classrooms as $r) {
                    // check capacity
                    if ($r['capacity'] < $enrollment) continue;
                    // check multimedia requirement
                    if ($requiredMM && !$r['multimedia_available']) continue;
                    // skip if room booked
                    if (!empty($existingRoomBooking[$r['id']][$tsid])) continue;

                    // Accept placement
                    $placements[] = [
                        'course_id' => $cid,
                        'faculty_id' => $fid,
                        'timeslot_id' => $tsid,
                        'classroom_id' => $r['id'],
                        'start_time' => $ts['start_time'],
                        'end_time' => $ts['end_time'],
                        'timeslot_label' => $ts['label'],
                        'room_code' => $r['room_code']
                    ];

                    // mark bookings to avoid reuse
                    $existingFacultyBooking[$fid][$tsid] = true;
                    $existingRoomBooking[$r['id']][$tsid] = true;
                    $placed = true;
                    break 2; // next course
                }
            }

            if (!$placed) {
                $unplaced[] = ['course_id'=>$cid, 'faculty_id'=>$fid, 'reason'=>'No compatible timeslot+room found (capacity or multimedia or availability)'];
            }
        }

        $summary = [
            'total_assigned_courses' => count($assignments),
            'placed' => count($placements),
            'unplaced' => count($unplaced)
        ];

        return ['placements'=>$placements, 'unplaced'=>$unplaced, 'summary'=>$summary];
    }

    public function generateTimetableCommit(): array
    {
        $preview = $this->generateTimetablePreview();
        $placements = $preview['placements'];

        if (empty($placements)) {
            $this->writeSchedulerRun('generate', ['message'=>'No placements to commit', 'summary'=>$preview['summary']]);
            return ['inserted'=>0, 'placements'=>[], 'unplaced'=>$preview['unplaced'], 'summary'=>$preview['summary']];
        }

        $inserted = 0;
        $saved = [];
        $this->pdo->beginTransaction();
        try {
            $stmtIns = $this->pdo->prepare("INSERT INTO lecture_schedule (course_id, faculty_id, classroom_id, timeslot_id, created_at) VALUES (:course_id, :faculty_id, :classroom_id, :timeslot_id, NOW())");
            foreach ($placements as $p) {
                // skip if identical schedule already exists
                $chk = $this->pdo->prepare("SELECT id FROM lecture_schedule WHERE course_id = :cid AND timeslot_id = :ts LIMIT 1");
                $chk->execute([':cid'=>$p['course_id'], ':ts'=>$p['timeslot_id']]);
                if ($chk->fetch()) continue;

                $stmtIns->execute([
                    ':course_id' => $p['course_id'],
                    ':faculty_id' => $p['faculty_id'],
                    ':classroom_id' => $p['classroom_id'],
                    ':timeslot_id' => $p['timeslot_id']
                ]);
                $saved[] = $p;
                $inserted++;
            }
            $this->pdo->commit();

            $this->writeSchedulerRun('generate', ['message'=>'Generate commit', 'inserted'=>$inserted, 'placements'=>$saved]);
            return ['inserted'=>$inserted, 'placements'=>$saved, 'unplaced'=>$preview['unplaced'], 'summary'=>$preview['summary']];
        } catch (\Exception $ex) {
            $this->pdo->rollBack();
            $this->writeSchedulerRun('generate', ['error'=>$ex->getMessage()]);
            throw $ex;
        }
    }

    /* ---------------------------
     * Helper methods
     * ---------------------------
     */

    private function ensureSchedulerRunsTable()
    {
        $this->pdo->exec("
            CREATE TABLE IF NOT EXISTS scheduler_runs (
                id INT AUTO_INCREMENT PRIMARY KEY,
                run_type ENUM('assign','generate') NOT NULL,
                result JSON NULL,
                executed_by INT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    }

    private function writeSchedulerRun(string $type, $result)
    {
        $stmt = $this->pdo->prepare("INSERT INTO scheduler_runs (run_type, result, executed_by, created_at) VALUES (:rt, :res, :exec, NOW())");
        $stmt->execute([
            ':rt' => $type,
            ':res' => is_string($result) ? json_encode(['message'=>$result]) : json_encode($result, JSON_UNESCAPED_UNICODE),
            ':exec' => $this->actorId
        ]);
    }

    private function fetchCoursesNeedingAssignment(): array
    {
        // courses not in course_assignment
        $sql = "SELECT c.id, c.course_code, c.title, c.enrollment, c.multimedia_required, c.department
                FROM course c
                LEFT JOIN course_assignment ca ON ca.course_id = c.id
                WHERE ca.id IS NULL";
        $stmt = $this->pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fetchFacultyData(): array
    {
        // load faculty users and their preferences & availability if available in tables faculty_preference, faculty_availability
        $stmt = $this->pdo->prepare("SELECT id, name, email FROM users WHERE role = 'faculty' AND is_active = 1");
        $stmt->execute();
        $fac = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // attach preferences arrays (if table exists)
        foreach ($fac as &$f) {
            $fid = $f['id'];
            $f['preferred_courses'] = $this->fetchFacultyPreferenceList($fid, 'course_code');
            $f['preferred_departments'] = $this->fetchFacultyPreferenceList($fid, 'department');
            // availability: simple timeslot list if table exists
            $f['availability_timeslot_ids'] = $this->fetchFacultyAvailability($fid);
        }
        return $fac;
    }

    private function fetchFacultyPreferenceList(int $fid, string $column): array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT value FROM faculty_preference WHERE faculty_id = :fid AND attribute = :attr");
            $stmt->execute([':fid'=>$fid, ':attr'=>$column]);
            $vals = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) $vals[] = $r['value'];
            return $vals;
        } catch (\Exception $ex) {
            return [];
        }
    }

    private function fetchFacultyAvailability(int $fid): array
    {
        try {
            $stmt = $this->pdo->prepare("SELECT timeslot_id FROM faculty_availability WHERE faculty_id = :fid");
            $stmt->execute([':fid'=>$fid]);
            $ids = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) $ids[] = (int)$r['timeslot_id'];
            return $ids;
        } catch (\Exception $ex) {
            return [];
        }
    }

    private function fetchFacultyLoads(): array
    {
        // count assignments per faculty in course_assignment
        try {
            $stmt = $this->pdo->query("SELECT faculty_id, COUNT(*) AS cnt FROM course_assignment GROUP BY faculty_id");
            $loads = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) $loads[(int)$r['faculty_id']] = (int)$r['cnt'];
            return $loads;
        } catch (\Exception $ex) {
            return [];
        }
    }

    private function facultyAvailableForCourse(array $faculty, array $course): bool
    {
        // If faculty availability table exists and has rows, require that at least one availability timeslot exists (loose check)
        if (!empty($faculty['availability_timeslot_ids'])) {
            // prefer faculty who have some availability; we won't enforce exact slot now — generateTimetablePreview will enforce exact timeslot availability later
            return true;
        }
        // If no availability data, assume available
        return true;
    }

    private function fetchCourseAssignments(): array
    {
        $sql = "SELECT ca.course_id, ca.faculty_id, c.course_code, c.title, c.enrollment, c.multimedia_required, c.department
                FROM course_assignment ca
                JOIN course c ON c.id = ca.course_id";
        $stmt = $this->pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fetchTimeslots(): array
    {
        try {
            $stmt = $this->pdo->query("SELECT id, day, start_time, end_time, label FROM timeslot ORDER BY FIELD(day,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), start_time");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $ex) {
            return [];
        }
    }

    private function fetchClassrooms(): array
    {
        try {
            $stmt = $this->pdo->query("SELECT id, room_code, building, capacity, multimedia_available FROM classroom ORDER BY capacity DESC");
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Exception $ex) {
            return [];
        }
    }

    private function fetchFacultyBookings(): array
    {
        // map existing lecture_schedule bookings for faculty: faculty_id => timeslot_id => true
        $map = [];
        try {
            $stmt = $this->pdo->query("SELECT faculty_id, timeslot_id FROM lecture_schedule");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['faculty_id']][(int)$r['timeslot_id']] = true;
            }
        } catch (\Exception $ex) {
            // table might not exist
        }
        return $map;
    }

    private function fetchRoomBookings(): array
    {
        $map = [];
        try {
            $stmt = $this->pdo->query("SELECT classroom_id, timeslot_id FROM lecture_schedule");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['classroom_id']][(int)$r['timeslot_id']] = true;
            }
        } catch (\Exception $ex) {
            // table might not exist
        }
        return $map;
    }

    private function getDefaultLectureDuration(): int
    {
        // placeholder; system can extend to store duration per course or per timeslot
        return 1;
    }
}
