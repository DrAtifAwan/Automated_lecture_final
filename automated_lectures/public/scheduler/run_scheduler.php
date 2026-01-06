#!/usr/bin/env php
<?php
// scheduler/run_scheduler.php
// Usage:
//   php run_scheduler.php --action=assign|generate [--mode=preview|commit] [--actor=ID] [--auto] [--verbose] [--help]
$shortopts = "";
$longopts = ["action:", "mode::", "actor::", "auto", "verbose", "help"];
$options = getopt($shortopts, $longopts);

if (isset($options['help']) || (empty($options['action']) && empty($options['auto']))) {
    fwrite(STDOUT, "Usage: php run_scheduler.php --action=assign|generate [--mode=preview|commit] [--actor=ID]\n");
    fwrite(STDOUT, "       php run_scheduler.php --auto --actor=ID   # run assign commit then generate commit\n");
    fwrite(STDOUT, "Flags: --verbose  Print full JSON results\n");
    exit(0);
}

$action = $options['action'] ?? null;
$mode = $options['mode'] ?? 'preview';
$actor = isset($options['actor']) ? (int)$options['actor'] : null;
$auto = isset($options['auto']);
$verbose = isset($options['verbose']);

require __DIR__ . '/../includes/db.php';
$svcFile = __DIR__ . '/../services/SchedulerService.php';
if (!file_exists($svcFile)) {
    fwrite(STDERR, "SchedulerService file missing: {$svcFile}\n");
    exit(2);
}
require_once $svcFile;
if (!class_exists('SchedulerService')) {
    fwrite(STDERR, "SchedulerService class not found inside {$svcFile}\n");
    exit(3);
}

$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// determine actor if not provided
if (empty($actor)) {
    try {
        $actor = (int)$pdo->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
        if (empty($actor)) {
            $actor = (int)$pdo->query("SELECT id FROM users LIMIT 1")->fetchColumn();
        }
    } catch (Exception $ex) {
        fwrite(STDERR, "Warning: could not determine actor from DB: " . $ex->getMessage() . "\n");
        $actor = null;
    }
}

$svc = new SchedulerService($pdo, $actor);

// helper: save JSON log
function save_json_log(string $prefix, $data): string {
    $dir = __DIR__ . '/logs';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $fname = $dir . '/' . $prefix . '_' . date('Ymd_His') . '.json';
    file_put_contents($fname, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    return $fname;
}

try {
    // AUTO mode: run assign commit then generate commit
    if ($auto) {
        fwrite(STDOUT, "AUTO: running assign commit then generate commit\n");
        // assign commit
        $assignRes = $svc->assignInstructorsCommit();
        $assignFile = save_json_log('assign_commit_auto', $assignRes);
        fwrite(STDOUT, "Assign commit: inserted=" . ((int)($assignRes['inserted'] ?? 0)) . "\n");
        fwrite(STDOUT, "Assign result saved to: {$assignFile}\n");
        if ($verbose) { fwrite(STDOUT, json_encode($assignRes, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n"); }

        // generate commit
        $generateRes = $svc->generateTimetableCommit();
        $generateFile = save_json_log('generate_commit_auto', $generateRes);
        $inserted = (int)($generateRes['inserted'] ?? 0);
        $unplacedCount = is_array($generateRes['unplaced']) ? count($generateRes['unplaced']) : ($generateRes['unplaced'] ? 1 : 0);
        fwrite(STDOUT, "Generate commit: inserted={$inserted}, unplaced={$unplacedCount}\n");
        fwrite(STDOUT, "Generate result saved to: {$generateFile}\n");
        if ($verbose) { fwrite(STDOUT, json_encode($generateRes, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n"); }

        exit(0);
    }

    if (empty($action)) {
        throw new Exception('No action specified. Use --action or --auto.');
    }

    if ($action === 'assign') {
        if ($mode === 'preview') {
            $res = $svc->assignInstructorsPreview();
            $msg = sprintf("Assign preview: assigned=%d, unassigned=%d\n", $res['summary']['assigned'] ?? 0, $res['summary']['unassigned'] ?? 0);
            fwrite(STDOUT, $msg);
            $fname = save_json_log('assign_preview', $res);
            fwrite(STDOUT, "Preview saved to: {$fname}\n");
            if ($verbose) fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n");
        } elseif ($mode === 'commit') {
            $res = $svc->assignInstructorsCommit();
            $inserted = (int)($res['inserted'] ?? 0);
            fwrite(STDOUT, "Assign commit: inserted={$inserted}\n");
            $fname = save_json_log('assign_commit', $res);
            fwrite(STDOUT, "Commit result saved to: {$fname}\n");
            if ($verbose) fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n");
        } else {
            throw new Exception('Unknown mode: ' . $mode);
        }
    } elseif ($action === 'generate') {
        if ($mode === 'preview') {
            try {
                $caCount = (int)$pdo->query("SELECT COUNT(*) FROM course_assignment")->fetchColumn();
            } catch (Exception $ex) {
                $caCount = 0;
            }
            if ($caCount === 0) {
                fwrite(STDOUT, "Warning: course_assignment table is empty. Generate preview will likely produce no placements.\n");
            }
            $res = $svc->generateTimetablePreview();
            $msg = sprintf("Generate preview: placed=%d, unplaced=%d\n", $res['summary']['placed'] ?? 0, $res['summary']['unplaced'] ?? 0);
            fwrite(STDOUT, $msg);
            $fname = save_json_log('generate_preview', $res);
            fwrite(STDOUT, "Preview saved to: {$fname}\n");
            if ($verbose) fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n");
        } elseif ($mode === 'commit') {
            try {
                $caCount = (int)$pdo->query("SELECT COUNT(*) FROM course_assignment")->fetchColumn();
            } catch (Exception $ex) {
                $caCount = 0;
            }
            if ($caCount === 0) {
                fwrite(STDOUT, "Warning: course_assignment table is empty. Generate commit will likely insert 0 placements.\n");
            }
            $res = $svc->generateTimetableCommit();
            $inserted = (int)($res['inserted'] ?? 0);
            $unplacedCount = is_array($res['unplaced']) ? count($res['unplaced']) : ($res['unplaced'] ? 1 : 0);
            fwrite(STDOUT, "Generate commit: inserted={$inserted}, unplaced={$unplacedCount}\n");
            $fname = save_json_log('generate_commit', $res);
            fwrite(STDOUT, "Commit result saved to: {$fname}\n");
            if ($verbose) fwrite(STDOUT, json_encode($res, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE) . "\n");
        } else {
            throw new Exception('Unknown mode: ' . $mode);
        }
    } else {
        throw new Exception('Unknown action: ' . $action);
    }

    exit(0);
} catch (Exception $ex) {
    $msg = "Scheduler run failed: " . $ex->getMessage() . "\n" . $ex->getTraceAsString() . "\n";
    fwrite(STDERR, $msg);
    $errfile = __DIR__ . '/logs/scheduler_error_' . date('Ymd_His') . '.log';
    if (!is_dir(dirname($errfile))) @mkdir(dirname($errfile), 0755, true);
    file_put_contents($errfile, $msg);
    exit(4);
}
