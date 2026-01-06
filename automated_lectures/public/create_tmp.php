<?php
@mkdir(__DIR__.'/public/admin/tmp', 0755, true);
@mkdir(__DIR__.'/scheduler/logs', 0755, true);
echo "OK: tmp and logs ensured\n";
