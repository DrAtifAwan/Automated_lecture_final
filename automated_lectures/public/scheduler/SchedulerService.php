<?php

class SchedulerService
{
    private $pdo;
    private $actorId;

    public function __construct(PDO $pdo, int $actorId = null)
    {
        $this->pdo = $pdo;
        $this->actorId = $actorId;
        $this->ensureSchedulerRunsTable();
    }

    public function assignInstructorsPreview(): array
    {
        $courses = $this->fetchCoursesNeedingAssignment();
        $faculty = $this->fetchFacultyData();
        $loads = $this->fetchFacultyLoads();
        $timeslots = $this->fetchTimeslots(); // needed to know the universe of timeslot ids
        $timeslotIds = array_column($timeslots, 'id');

        // Build map faculty_id => availability timeslot ids (may be empty array)
        $facultyAvailability = [];
        foreach ($faculty as $f) {
            $facultyAvailability[$f['id']] = $f['availability_timeslot_ids'] ?? [];
        }

        // Debug: write preview input to public/admin/tmp for inspection (safe, non-blocking)
        @file_put_contents(__DIR__ . '/../public/admin/tmp/debug_assign_input.json', json_encode([
            'courses' => $courses,
            'faculty' => $faculty,
            'loads' => $loads,
            'timeslots' => $timeslots,
            'facultyAvailability' => $facultyAvailability
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));


        $assignments = [];
        $unassigned = [];

        foreach ($courses as $c) {
            $dept = $c['department'];
            $cid = (int)$c['id'];

            $candidates = [];
            foreach ($faculty as $f) {
                // skip faculty who are not suitable by preference/other loose checks
                if (!$this->facultyMeetsBasicRequirements($f, $c)) continue;

                // If faculty has explicit availability rows, ensure there's at least one timeslot in common with system timeslots
                $avail = $facultyAvailability[$f['id']] ?? [];
                if (!empty($avail)) {
                    // require that availability intersects with known timeslots
                    $intersect = array_intersect($avail, $timeslotIds);
                    if (empty($intersect)) {
                        // faculty has availability entries but none match known timeslots -> not usable
                        continue;
                    }
                }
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
        $assignments = $this->fetchCourseAssignments();
        $timeslots = $this->fetchTimeslots();
        $classrooms = $this->fetchClassrooms();

        $roomIndex = [];
        foreach ($classrooms as $r) $roomIndex[$r['id']] = $r;
        $timeslotIndex = [];
        foreach ($timeslots as $t) $timeslotIndex[$t['id']] = $t;

        // Existing bookings
        $existingFacultyBooking = $this->fetchFacultyBookings();
        $existingRoomBooking = $this->fetchRoomBookings();

        // Fetch faculty availability map (faculty_id => timeslot_id => true) for quick check
        $facultyAvailabilityMap = $this->fetchFacultyAvailabilityMap(); // returns map or [] if no availability table

        $placements = [];
        $unplaced = [];

        usort($assignments, function($a,$b){ return ($b['enrollment'] ?? 0) <=> ($a['enrollment'] ?? 0); });

        foreach ($assignments as $a) {
            $cid = (int)$a['course_id'];
            $fid = (int)$a['faculty_id'];
            $requiredMM = (int)($a['multimedia_required'] ?? 0);
            $enrollment = (int)($a['enrollment'] ?? 0);

            $placed = false;

            foreach ($timeslots as $ts) {
                $tsid = $ts['id'];

                // enforce faculty availability: if availability data exists for this faculty, require tsid present
                if (isset($facultyAvailabilityMap[$fid])) {
                    if (empty($facultyAvailabilityMap[$fid][$tsid])) continue;
                }
                // skip if faculty already booked at this slot
                if (!empty($existingFacultyBooking[$fid][$tsid])) continue;

                foreach ($classrooms as $r) {
                    if ($r['capacity'] < $enrollment) continue;
                    if ($requiredMM && !$r['multimedia_available']) continue;
                    if (!empty($existingRoomBooking[$r['id']][$tsid])) continue;

                    $placements[] = [
                        'course_id' => $cid,
                        'faculty_id' => $fid,
                        'timeslot_id' => $tsid,
                        'classroom_id' => $r['id'],
                        'start_time' => $ts['start_time'],
                        'end_time' => $ts['end_time'],
                        'timeslot_label' => $ts['label'],
                        'room_code' => $r['room_code'],
                        'course_code' => $a['course_code'] ?? null,
                        'enrollment' => $enrollment
                    ];

                    $existingFacultyBooking[$fid][$tsid] = true;
                    $existingRoomBooking[$r['id']][$tsid] = true;
                    $placed = true;
                    break 2;
                }
            }

            if (!$placed) {
                $unplaced[] = ['course_id'=>$cid, 'faculty_id'=>$fid, 'reason'=>'No compatible timeslot+room found respecting availability/capacity/multimedia'];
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
     * Helpers (availability related)
     * ---------------------------
     */

    private function fetchFacultyAvailabilityMap(): array
    {
        // returns map: [faculty_id => [timeslot_id => true, ...], ...]
        $map = [];
        try {
            $stmt = $this->pdo->query("SELECT faculty_id, timeslot_id FROM faculty_availability");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['faculty_id']][(int)$r['timeslot_id']] = true;
            }
        } catch (\Exception $ex) {
            // table missing or error -> return empty map to indicate permissive behavior
            return [];
        }
        return $map;
    }

    private function facultyMeetsBasicRequirements(array $faculty, array $course): bool
    {
        // placeholder for extra checks. For now always true.
        return true;
    }

    /* ---------------------------
     * Existing helpers (unchanged)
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
        $sql = "SELECT c.id, c.course_code, c.title, c.enrollment, c.multimedia_required, c.department
                FROM course c
                LEFT JOIN course_assignment ca ON ca.course_id = c.id
                WHERE ca.id IS NULL";
        $stmt = $this->pdo->query($sql);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private function fetchFacultyData(): array
    {
        $stmt = $this->pdo->prepare("SELECT id, name, email FROM users WHERE role = 'faculty' AND is_active = 1");
        $stmt->execute();
        $fac = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($fac as &$f) {
            $fid = $f['id'];
            $f['preferred_courses'] = $this->fetchFacultyPreferenceList($fid, 'course_code');
            $f['preferred_departments'] = $this->fetchFacultyPreferenceList($fid, 'department');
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
        try {
            $stmt = $this->pdo->query("SELECT faculty_id, COUNT(*) AS cnt FROM course_assignment GROUP BY faculty_id");
            $loads = [];
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) $loads[(int)$r['faculty_id']] = (int)$r['cnt'];
            return $loads;
        } catch (\Exception $ex) {
            return [];
        }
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
        $map = [];
        try {
            $stmt = $this->pdo->query("SELECT faculty_id, timeslot_id FROM lecture_schedule");
            while ($r = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $map[(int)$r['faculty_id']][(int)$r['timeslot_id']] = true;
            }
        } catch (\Exception $ex) {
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
        }
        return $map;
    }

    private function getDefaultLectureDuration(): int
    {
        return 1;
    }
}
