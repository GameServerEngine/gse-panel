<?php
require_once __DIR__ . '/../includes/status_history_lib.php';
function sh_test($ok, $message) { if (!$ok) { fwrite(STDERR, "FAIL: $message\n"); exit(1); } }
$reply = "1;cores=8\nbaseline={\"measured_at\":1796641487,\"cpu_model\":\"Intel(R) Xeon(R) E-2236 CPU @ 3.40GHz\",\"cores\":8,\"cpu_score\":283222,\"disk_write_mb_s\":45.6,\"fsync_ms_avg\":27.45,\"fsync_ms_p95\":47.25,\"volume\":\"/home/gameserver\"}\n";
$parsed = sh_parse_agent_reply($reply);
sh_test(isset($parsed['baseline']) && $parsed['baseline']['cpu_score'] === 283222, 'baseline line parses');
$error = sh_parse_agent_reply("1;baseline={\"measured_at\":1,\"error\":\"volume unavailable\"}\n");
sh_test(isset($error['baseline']) && $error['baseline']['error'] === 'volume unavailable', 'baseline error parses');
sh_test(!isset(sh_parse_agent_reply("1;baseline={bad}\n")['baseline']), 'garbled baseline is ignored');
$settings = sh_settings_from_rows(array('status_history_raw_hours' => 'bad'));
sh_test(!isset($settings['enabled']) && $settings['raw_hours'] === 25, 'settings no longer include enabled and defaults are current');
echo "All status history library tests passed.\n";
