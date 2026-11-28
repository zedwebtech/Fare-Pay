<?php
// One-off driver: rewrite every pre-v2 feedback letter, oldest first. Usage: php scripts/rewrite_feedback.php
require __DIR__ . '/../bootstrap.php';
set_time_limit(0);
$t0 = time(); $n = 0;
while (($left = feedback_rewrite_pending_count()) > 0) {
    $d = feedback_rewrite_run(3, 60, ($argv[1] ?? 'ASC') === 'DESC' ? 'DESC' : 'ASC');
    $n += $d;
    echo gmdate('H:i:s'), " rewritten=$d total=$n left=", feedback_rewrite_pending_count(), "\n";
    if ($d === 0) { sleep(5); }
    if (time() - $t0 > 3 * 3600) break;
}
echo "done total=$n\n";
