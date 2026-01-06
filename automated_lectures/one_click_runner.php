<?php
require_once __DIR__.'/includes/db.php';
require_once __DIR__.'/services/SchedulerService.php';
$adminId = (int)$pdo->query("SELECT id FROM users WHERE role='admin' LIMIT 1")->fetchColumn();
$svc = new SchedulerService($pdo, $adminId);
try {
  $res = $svc->assignInstructorsCommit();
  file_put_contents(__DIR__.'/public/admin/tmp/assign_debug.json', json_encode($res, JSON_PRETTY_PRINT));
  echo "Assign commit result written to public/admin/tmp/assign_debug.json\n";
  var_export($res);
} catch (Exception $ex) {
  file_put_contents(__DIR__.'/public/admin/tmp/assign_debug.json', json_encode(['error'=>$ex->getMessage()], JSON_PRETTY_PRINT));
  echo "Error running assign commit. See public/admin/tmp/assign_debug.json\n";
  echo $ex->getMessage();
}
