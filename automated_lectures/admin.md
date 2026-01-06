### High-level decision and recommendation
Build the **Admin** functionality first. Reason: admin pages provide the authoritative data (courses, classrooms, timeslots, users) and the scheduler controls. Once admin CRUD, imports, and scheduler endpoints exist, faculty features (many of which depend on that data) will work reliably and you can iterate safely. After core admin work, implement coordinator/user utilities (requests review, messages, limited assignment tools).

---

### Phase plan (3 phases, ordered priorities)
1. Phase A — Admin core (must do now)
   - Admin auth & dashboard
   - Users management (approve / roles / is_active)
   - Courses CRUD + bulk import
   - Classrooms CRUD + capacity/multimedia flags
   - Timeslots CRUD
   - Scheduler endpoints: assignInstructors (preview + commit) and generateTimetable (preview + commit)
   - Imports/exports (CSV)
   - Audit log + requests queue admin view

2. Phase B — Admin operations & QA (after A)
   - Manual assignment editor (slot editor)
   - Admin schedule view (filter by faculty/room/course)
   - Requests review/approve/reject workflow
   - Messages composer (broadcast or targeted)
   - Scheduler run logs, diagnostics, unplaced report UI

3. Phase C — Coordinator / Admin+ UX & automation (last)
   - Approve faculty proposals, delegated coordinator actions
   - Notification system (email/in-app hooks)
   - Reporting, analytics, export templates (CSV/PDF/ICS)
   - Job scheduling for automated runs (cron / manual triggers)

---

### Feature → pages / endpoints (complete mapping with responsibilities)
- public/admin/index.php
  - What: Admin dashboard with counts, last scheduler run, quick-run buttons (preview/commit)
  - Responsibilities: launch scheduler preview, commit results to DB, show alerts

- public/admin/login.php & public/admin/logout.php
  - What: Admin authentication (reuse public/login.php with role check)
  - Responsibilities: secure role-based login, session handling

- public/admin/users.php
  - What: List, create/edit, enable/disable, change role, reset password
  - DB: users (is_active, role)
  - Key validations: unique email, unique faculty_code

- public/admin/users_edit.php
  - What: Single-user editor, change password, set role, activate/deactivate, audit updates

- public/admin/courses.php
  - What: List/add/edit/delete courses
  - DB: course (course_code unique, title, enrollment, multimedia_required, department)
  - Extras: bulk import CSV; validation of course_code uniqueness

- public/admin/classrooms.php
  - What: CRUD classrooms
  - DB: classroom (room_code unique, building, capacity, multimedia_available)
  - Validation: capacity positive integer; multimedia boolean

- public/admin/timeslots.php
  - What: CRUD timeslots
  - DB: timeslot (day, start_time, end_time); unique constraint for same day+time
  - UI: visual timeslot list with add/edit; validation no overlapping identical timeslot

- public/admin/imports.php
  - What: CSV upload preview and commit for courses/classrooms/users/timeslots
  - Responsibilities: validate rows, show preview errors, transactionally commit

- services/SchedulerService.php (backend service file, not a public page)
  - Methods:
    - assignInstructorsPreview(): run matching using preferences & availability + return candidate course_assignment without committing
    - assignInstructorsCommit(): commit mappings to course_assignment
    - generateTimetablePreview(): allocates timeslot+room from course_assignment and returns lecture_schedule candidates + unplaced list
    - generateTimetableCommit(): commit lecture_schedule rows; record scheduler_runs
  - Responsibilities: constraint enforcement (room capacity, multimedia, availability), conflict detection, unplaced reasoning

- public/admin/scheduler_preview.php (POST)
  - What: run preview, present summary (placed/unplaced, conflicts)
  - Action: admin reviews and confirms commit

- public/admin/scheduler_commit.php (POST)
  - What: commit preview results to DB; write scheduler_runs log; push messages to affected users (optional)

- public/admin/assignment_edit.php (slot editor)
  - What: manual override: pick course → faculty → room → timeslot; validate conflicts; commit change
  - DB actions: insert/update lecture_schedule and course_assignment as needed; write audit_log

- public/admin/schedule.php
  - What: full timetable grid with filters (faculty, room, course, day)
  - Responsibilities: support manual edits from UI and open slot editor modal

- public/admin/requests.php
  - What: review faculty requests/proposals (from requests table); approve/reject with comments
  - DB: requests (id,user_id,type,payload JSON,status,reviewed_by,reviewed_at)

- public/admin/messages.php
  - What: compose and send messages (single user or broadcast)
  - DB: messages (user_id, type, title, body, status)

- public/admin/logs.php / diagnostics.php
  - What: scheduler_runs and audit_log viewer, re-run ability, download JSON diagnostics

---

### Database changes / new tables (SQL-level tasks)
- Ensure tables exist and columns:
  - users: add is_active TINYINT DEFAULT 0, role ENUM('admin','faculty','coordinator','student'), indexes on email and faculty_code unique
  - course: id, course_code UNIQUE, title, enrollment INT, multimedia_required TINYINT
  - classroom: id, room_code UNIQUE, building, capacity INT, multimedia_available TINYINT
  - timeslot: id, day ENUM or VARCHAR, start_time TIME, end_time TIME, unique(day,start_time,end_time)
  - faculty_preference, faculty_availability (already used)
  - course_assignment: (id, course_id, faculty_id, assigned_at)
  - lecture_schedule: (id, course_id, faculty_id, classroom_id, timeslot_id, created_at)
  - requests: (id, user_id, type, payload JSON, status ENUM('pending','approved','rejected'), created_at, reviewed_by, reviewed_at)
  - messages (already created earlier)
  - scheduler_runs: (id, run_type ENUM('assign','generate'), result JSON, created_at, executed_by)
  - audit_log: (id, user_id, action, context JSON, ip, created_at)
- Add foreign keys and indexes for performance; keep JSON fields for diagnostics/unplaced lists.

---

### APIs & data flow (how scheduler + admin pages interact)
1. Admin clicks "Preview Assign" → POST to admin/scheduler_preview.php
   - Server calls SchedulerService::assignInstructorsPreview()
   - Returns candidate list (course_id => faculty_id), conflicts, counts
   - UI shows preview with accept/commit button

2. Admin clicks "Commit Assign" → POST to admin/scheduler_commit.php
   - Server calls assignInstructorsCommit() inside transaction
   - Writes course_assignment; logs scheduler_runs; creates messages for assigned faculty

3. Admin clicks "Preview Generate Timetable" → POST to admin/generate_preview.php
   - Server calls generateTimetablePreview() (uses course_assignment as input)
   - Returns lecture_schedule candidates and unplaced report

4. Admin clicks "Commit Generate" → POST to admin/generate_commit.php
   - Server calls generateTimetableCommit() inside transaction to persist lecture_schedule, write scheduler_runs
   - Create messages for affected faculty and record audit_log entries

5. Manual edits via assignment_edit.php:
   - Admin selects course+timeslot+room+faculty
   - Validate constraints; if OK, update lecture_schedule and/or course_assignment; record audit

6. Requests workflow:
   - Faculty submits to requests table (slot modal or propose assign)
   - Admin reviews requests list, opens request detail, validates, and approves or rejects
   - On approve, admin may commit changes (assignment_edit) using request payload

---

### Validation, security and permissions
- Every admin endpoint must validate session and role === 'admin' (or coordinator with restricted scope).
- All DB writes must be inside transactions with try/catch and audit_log entries.
- Use prepared statements (PDO) for all queries.
- Validate all input IDs server-side and check FK existence.
- Apply rate-limits on heavy operations (e.g., schedule generation) and require confirmation before commit.
- Maintain scheduler_runs logs containing preview JSON to allow rollback or re-run.

---

### Acceptance tests and QA checklist (must pass before deployment)
- Users/roles:
  - Create admin user; create faculty; ensure role enforcement.
  - Ensure is_active toggle blocks login when false.
- Data consistency:
  - Add courses, rooms, timeslots; verify constraints (unique codes).
  - Import CSVs: preview shows rows and errors; commit inserts correct rows.
- Scheduler:
  - Run assign preview on seeded data; inspect preview result; commit; ensure course_assignment rows created.
  - Run generate preview; verify unplaced reasons generated; commit; ensure lecture_schedule entries created and no double-bookings.
- Manual override:
  - Admin edits a slot; check lecture_schedule updated; ensure audit_log entry exists.
- Requests/messages:
  - Faculty submits request; admin sees it; approve/reject flows work and messages generated.
- Security:
  - Non-admins cannot access admin pages.
  - Inputs validated and prepared statements prevent SQL injection.
- Performance:
  - Scheduler preview returns within acceptable time for dataset size (define threshold).

---

### Milestones & estimated time (developer estimate)
- Admin core (Phase A): 2–4 days
  - users.php, courses.php, classrooms.php, timeslots.php, imports.php, admin dashboard
- SchedulerService + preview/commit endpoints: 3–5 days (depends on algorithm complexity)
- Manual assignment editor + admin schedule view: 1–2 days
- Requests/messages admin UI + audit/log: 1–2 days
- Testing, hardening, small bugfixes: 1–2 days

Total initial admin sprint estimate: 8–15 working days (can be split, parallelized).

---

### Immediate next step I will implement for you (pick one)
Option 1 — Start admin core: I will scaffold public/admin/users.php and public/admin/courses.php with full CRUD and validation.  
Option 2 — Implement SchedulerService skeleton and admin preview endpoints (assign preview + generate preview).  
Option 3 — Build admin requests/messages UI (review queue and message composer).

Tell me which option (1, 2 or 3) to start and I’ll produce the exact pages, SQL and code next.