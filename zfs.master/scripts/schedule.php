#!/usr/bin/php -q
<?php
// Cron runs "run <id>" from schedules.cron (include/ZFSMSchedule.php writes it), Settings' Run Now "now <id> <time>", another script "call <id>"
// or "call <id> --wait", which start "called <id> <time>", event/disks_mounted "start", event/stopping "stop", and zfs.master.plg "heal".
// Must stay executable: pkg_build.sh.
// PHP's command line leaves DOCUMENT_ROOT empty; only the test harness sets ZFSM_TEST_DOCROOT.
$docroot = getenv('ZFSM_TEST_DOCROOT') ?: '/usr/local/emhttp';
// An array stop ends the runs and logs before the wait below, which an update may hold past event/stopping's 30 seconds.
if (($argv[1] ?? '') === 'stop' && !isset($argv[2])) {
	require_once "$docroot/plugins/zfs.master/include/ZFSMLog.php";
	require_once "$docroot/plugins/zfs.master/include/ZFSMJobsStop.php";
	exit(zfsmJobsStop());
}
// Waits while an update installs (include/ZFSMInstallLock.php); here, as any file loaded first could be one it is replacing.
$zfsm_install_hold = @fopen('/var/run/zfs.master.install.lock', 'ce');
$zfsm_install_waited = $zfsm_install_hold !== false && flock($zfsm_install_hold, LOCK_SH);
require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/plugins/zfs.master/backend/ZFSMOperations.php";
zfsmInstallDone($zfsm_install_hold, $zfsm_install_waited);

if (($argv[1] ?? '') === 'heal' && !isset($argv[2])) {
	$healed = zfsmScheduleHeal();
	if ($healed === null) exit(0);
	$said = $healed['why'] === '' ? 'Schedules and their cron file were saved again as this version reads them' : 'Schedules: '.$healed['why'];
	echo $said, "\n";
	zfsmLog($said, $healed['why'] === '' ? LOG_NOTICE : LOG_ERR);
	exit($healed['why'] === '' ? 0 : 1);
}
if (($argv[1] ?? '') === 'start' && !isset($argv[2])) exit(zfsmScheduleStartRuns());
// The calling script's own process: no zfsmJobStarted. Any id it names exits 1 when not started, as Appdata Backup reads 2 as a skip.
$call_wait = array_slice($argv, 3) === array('--wait');
if (($argv[1] ?? '') === 'call' && isset($argv[2]) && ($call_wait || !isset($argv[3]))) {
	list($code, $said) = zfsmScheduleCall($argv[2], loadConfig(parse_plugin_cfg('zfs.master', true)), time(), $call_wait);
	fwrite($code === 0 ? STDOUT : STDERR, $said."\n");
	exit($code);
}
if (!in_array($argv[1] ?? '', array('run', 'now', 'called'), true) || !zfsmScheduleId($argv[2] ?? null) || ($argv[1] !== 'run' && !ctype_digit($argv[3] ?? ''))) {
	fwrite(STDERR, "Usage: schedule.php run <schedule id> | schedule.php now <schedule id> <time> | schedule.php call <schedule id> [--wait] | schedule.php called <schedule id> <time> | schedule.php start | schedule.php stop | schedule.php heal\n");
	exit(2);
}
// zfsmScheduleStartRuns and zfsmScheduleStartNow wait for it (zfsmStartJob); cron drops what a run prints.
zfsmJobStarted();
zfsmJobStoppable();
$cfg = loadConfig(parse_plugin_cfg('zfs.master', true));
// now and called: name their snapshots from the time Run Now or the call checked (zfsmScheduleNameClash), however late this starts.
if ($argv[1] === 'run') exit(zfsmScheduleRun($argv[2], $cfg, time()));
exit($argv[1] === 'now' ? zfsmScheduleRunByHand($argv[2], $cfg, (int)$argv[3]) : zfsmScheduleRunByScript($argv[2], $cfg, (int)$argv[3]));
