#!/usr/bin/php -q
<?php
// Cron runs "run <id>" from schedules.cron (include/ZFSMSchedule.php writes it), Settings' Run Now "now <id> <time>", event/disks_mounted "start",
// event/stopping "stop", and zfs.master.plg "heal".
// Must stay executable: pkg_build.sh.
// PHP's command line leaves DOCUMENT_ROOT empty; only the test harness sets ZFSM_TEST_DOCROOT.
$docroot = getenv('ZFSM_TEST_DOCROOT') ?: '/usr/local/emhttp';
// An array stop ends the runs before the wait below, which an update may hold past event/stopping's 30 seconds.
$zfsm_stop = ($argv[1] ?? '') === 'stop' && !isset($argv[2]);
if ($zfsm_stop) {
	require_once "$docroot/plugins/zfs.master/include/ZFSMJobsStop.php";
	$zfsm_killed = zfsmJobsStop();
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
if ($zfsm_stop) {
	if ($zfsm_killed !== '') zfsmLog($zfsm_killed);
	exit($zfsm_killed === '' ? 0 : 1);
}
if (!in_array($argv[1] ?? '', array('run', 'now'), true) || !zfsmScheduleId($argv[2] ?? null) || ($argv[1] === 'now' && !ctype_digit($argv[3] ?? ''))) {
	fwrite(STDERR, "Usage: schedule.php run <schedule id> | schedule.php now <schedule id> <time> | schedule.php start | schedule.php stop | schedule.php heal\n");
	exit(2);
}
// zfsmScheduleStartRuns and zfsmScheduleRunNow wait for it (zfsmStartJob); cron drops what a run prints.
zfsmJobStarted();
zfsmJobStoppable();
$cfg = loadConfig(parse_plugin_cfg('zfs.master', true));
// now: names its snapshots from the time Run Now checked (zfsmScheduleNameClash), however late this starts.
exit($argv[1] === 'now' ? zfsmScheduleRunByHand($argv[2], $cfg, (int)$argv[3]) : zfsmScheduleRun($argv[2], $cfg, time()));
