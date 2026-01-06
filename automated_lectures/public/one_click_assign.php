<?php
require_once __DIR__.'/../includes/db.php';
require_once __DIR__.'/../services/SchedulerService.php';
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$svc = new SchedulerService($pdo, $adminId);
$res = $svc->assignInstructorsPreview();
file_put_contents(__DIR__.'/admin/tmp/assign_preview_run.json', json_encode($res, JSON_PRETTY_PRINT));
$res2 = $svc->assignInstructorsCommit();
file_put_contents(__DIR__.'/admin/tmp/assign_commit_run.json', json_encode($res2, JSON_PRETTY_PRINT));
echo "Done. Check public/admin/tmp/assign_preview_run.json and assign_commit_run.json";
