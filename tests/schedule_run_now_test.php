<?php
// Settings' Run Now (zfsmScheduleRunNow) and its name check for Take one now, a repeat's first run and Take Snapshot: refusals, the run
// it starts through the real scripts/schedule.php in ZFSM_TEST_DOCROOT, what a run by hand notifies, on the fake zfs's pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedule_rows.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

// The run it starts reads the real paths, as this test does: the schedules on the tmpfs the runner mounts on /boot/config, and a
// notify script put in ZFSM_TEST_DOCROOT.
zfsmTestScratch('/boot/config');
$docroot = getenv('ZFSM_TEST_DOCROOT');
same(false, file_exists($docroot.'/plugins/dynamix'), 'no notify script in ZFSM_TEST_DOCROOT before this test puts its own');
mkdir($docroot.'/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $docroot.'/plugins/dynamix/scripts/notify');
chmod($docroot.'/plugins/dynamix/scripts/notify', 0755);
@mkdir('/boot/config/plugins/zfs.master', 0700, true);
$work = sys_get_temp_dir().'/zfsm-run-now-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work, $docroot) {
	exec('rm -rf '.escapeshellarg($work).' '.escapeshellarg($docroot.'/plugins/dynamix'));
	@unlink(zfsmScheduleFile());
});
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
$GLOBALS['docroot'] = $docroot;
$GLOBALS['zfsm_php'] = PHP_BINARY;

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$names = function($dataset, $types) { return array_column(zfsmReplicaMarks($dataset, $types) ?? array(), 'name'); };
$sends = function() use ($read) { return array_values(array_filter($read('calls.log'), function($line) { return strpos($line, 'send ') === 0 && strpos($line, ' -n ') === false; })); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log') as $name) @unlink($work.'/'.$name); };
// What this test logged: the log is shared with the tests before it and the runs it starts.
clearstatcache();
$from = (int)@filesize(zfsmLogFile());
$logged = function($pattern) use ($from) { return preg_match($pattern.'m', (string)@file_get_contents(zfsmLogFile(), false, null, $from)); };
$until = function($done) { for ($waited = 0; $waited < 200 && !$done(); $waited++) usleep(50000); return $done(); };
// A copy that someone destroyed: gone from the pool with its snapshots.
$drop = function($dataset) use ($work) {
	foreach (array('datasets', 'marks') as $file) {
		$kept = array_filter(file($work.'/pool/'.$file, FILE_IGNORE_NEW_LINES), function($line) use ($dataset) { return preg_match('~^'.preg_quote($dataset, '~').'[@\t]~', $line) !== 1; });
		file_put_contents($work.'/pool/'.$file, $kept ? implode("\n", $kept)."\n" : '');
	}
};
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem"));
$pool('marks', array("tank/data@a\t11\t10"));
$pool('props', array());
$pool('holds', array());
// As the run's own settings (tests/fixtures/unraid/Helpers.php).
$cfg = array('snap_prefix' => '', 'snap_pattern' => 'Y-m-d-His', 'snap_utc' => 0);
$copy = array('id' => '0c0c0c0c', 'dataset' => 'tank/data', 'dest' => 'backup/data', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$none = array('id' => '0d0d0d0d', 'dest' => '', 'every' => 'none') + $copy;
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $none)));
same(array('0c0c0c0c', '0d0d0d0d'), array_keys(zfsmScheduleRead()['valid'] ?? array()), 'a copy every hour, and tank/data\'s snapshots set to None');
same(0, zfsmRunReplicate('tank/data', 'a', 'backup/data'), 'the copy, made once by hand');

// Settings: Run Now in a row that repeats, with what its dialog says; none in a None row.
$html = zfsmSchedulesHtml($cfg);
same(array(1, array(array('No snapshots', 'tank/data and below', '', '', '', '', '[Edit] [Remove]'))), array(substr_count($html, '<button type="button" value="Run Now" aria-label="Run Now" data-id="0c0c0c0c" data-dataset="tank/data"'
	.' data-what="The copy to backup/data, every hour at :30" data-with-keep="1" onclick="zfsmScheduleRunDialog(this)">'), zfsmTestScheduleRowsOf($html, 'tank/data and below')), 'Run Now in the copy\'s row; none in the None row: '.$html);
// Copies under a dataset: Run Now's dialog names it.
$under = array('id' => '0e0e0e0e', 'dataset' => 'tank/data', 'dest' => 'backup/', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
same(1, substr_count(zfsmScheduleRowHtml($under, array($under['id'] => $under), $cfg, time()), ' data-what="The copies of tank/data and below under backup, every hour at :30" data-with-keep="1"'), 'Run Now of copies under a dataset names it');
// Keep is named only for a schedule that has one: the newest keeps none in the source, so only by its copy's rules.
same(array(1, 0, 1), array_map(function($more) use ($copy) { return substr_count(zfsmScheduleRunButton($more + $copy, '', '', ''), 'data-with-keep'); },
	array(array('sends' => 'all'), array('sends' => 'newest'), array('sends' => 'newest', 'copy_keeps' => '30d'))), 'Run Now says Keep for one that has any');
same(' data-id="a&quot;b" data-what="&lt;i&gt; &amp; &#039;"', zfsmHtmlData(array('id' => 'a"b', 'what' => '<i> & \'')), 'each value of a button\'s data is escaped');

// Remove's question: what stays, and which schedule takes over, by kind.
$then = function($job, $others = array()) use ($copy) {
	$job += array('id' => '0f0f0f0f') + $copy;
	$jobs = array($job['id'] => $job);
	foreach ($others as $n => $other) $jobs['0a00000'.$n] = $other + array('id' => '0a00000'.$n) + $copy;
	foreach ($jobs as $one) same(true, zfsmScheduleValid($one), 'a schedule the plugin reads');
	return zfsmScheduleRemoveThen($job, $jobs);
};
$snaps = array('dataset' => '', 'dest' => '');
$unders = array('dataset' => '', 'dest' => 'backup/');
$versions = array('dataset' => '', 'dest' => '/mnt/disk1/backup', 'folder' => 'versions');
$mirror = array('folder' => 'mirror') + $versions;
$own = array('dataset' => 'tank/data');
$off = array('every' => 'none', 'minute' => 0);
$stays = 'Only the schedule is removed, not the snapshots or copies it made.';
$follow = ' With it removed, the datasets it covers follow ';
$now = 'Only the schedule is removed now.';
$lost = ' Its runs can remove older ones this schedule made.';
$nothing = 'No other schedule takes the datasets it covers, so nothing changes.';
foreach (array(
	'a repeat set in Replicate, with every default on' => array($stays, array(), array(array('keep' => 1) + $snaps, array('keep' => 1) + $unders)),
	'snapshots with nothing else' => array($stays, $own + $snaps),
	'snapshots, with only a copies default' => array($stays, $own + $snaps, array(array('keep' => 1) + $unders)),
	'snapshots, then a default that keeps all' => array($stays.$follow.'Snapshot Every Dataset, every hour at :30; it keeps all it takes.', $own + $snaps, array($snaps)),
	'snapshots, then a default with a Keep' => array($now.$follow.'Snapshot Every Dataset, every hour at :30; it keeps the newest 1 of each dataset\'s scheduled snapshots.'.$lost, $own + $snaps, array(array('keep' => 1) + $snaps)),
	'snapshots, then the schedule above, not the default' => array($now.$follow.'the snapshot schedule of tank, when the array starts; it keeps the newest 2 of each dataset\'s scheduled snapshots.'.$lost,
		$own + $snaps, array($snaps, array('dataset' => 'tank', 'every' => 'start', 'minute' => 0, 'keep' => 2) + $snaps)),
	'snapshots, then a None above' => array($stays, $own + $snaps, array(array('keep' => 1) + $snaps, array('dataset' => 'tank') + $off + $snaps)),
	'snapshots, left out of the default' => array($stays, $own + $snaps, array(array('keep' => 1, 'leave_out' => array('da*')) + $snaps)),
	'a pool\'s own, which the default leaves out' => array($now.' With it removed, the datasets it covers below tank follow Snapshot Every Dataset, every hour at :30; it keeps the newest 1 of each dataset\'s scheduled snapshots.'.$lost,
		array('dataset' => 'tank') + $snaps, array(array('keep' => 1) + $snaps)),
	'a pool\'s own, then a default that leaves some of its datasets out' => array($stays.' With it removed, the datasets it covers below tank follow Snapshot Every Dataset, every hour at :30; it keeps all it takes. Its Leave Out leaves out data, x*.',
		array('dataset' => 'tank') + $snaps, array(array('leave_out' => array('data', 'x*')) + $snaps)),
	'copies elsewhere, of a dataset in the pool the default copies into' => array($stays, array('dataset' => 'backup/data', 'dest' => 'usb/'), array($unders)),
	// Datasets: This dataset only hands on just itself, Only those below itself too.
	'this dataset only, then a default with a Keep' => array($now.' With it removed, tank/data follows Snapshot Every Dataset, every hour at :30; it keeps the newest 1 of each dataset\'s scheduled snapshots.'.$lost,
		array('leave_out' => 'below') + $own + $snaps, array(array('keep' => 1) + $snaps)),
	'this dataset only, a pool\'s own, which the default leaves out' => array($stays, array('dataset' => 'tank', 'leave_out' => 'below') + $snaps, array(array('keep' => 1) + $snaps)),
	'only those below, then a default that keeps all' => array($stays.' With it removed, tank/data and the datasets it covers follow Replicate Every Dataset, every hour at :30; it keeps all its snapshots.',
		array('leave_out' => 'self') + $own + $unders, array($unders)),
	'only those below a pool\'s own, then the default' => array($stays.' With it removed, the datasets it covers below tank follow Snapshot Every Dataset, every hour at :30; it keeps all it takes.',
		array('dataset' => 'tank', 'leave_out' => 'self') + $snaps, array($snaps)),
	'None with nothing else' => array($nothing, $own + $off + $snaps),
	'None, then a default that keeps all' => array(ltrim($follow).'Snapshot Every Dataset, every hour at :30; it keeps all it takes.', $own + $off + $snaps, array($snaps)),
	'None, then a default with a Keep' => array(ltrim($follow).'Snapshot Every Dataset, every hour at :30; it keeps the newest 1 of each dataset\'s scheduled snapshots. Its runs can remove older ones.',
		$own + $off + $snaps, array(array('keep' => 1) + $snaps)),
	'copies, then a default with only Copy Keeps' => array($now.$follow.'Replicate Every Dataset, every hour at :30; it keeps all its snapshots; each copy keeps the newest 3.'.$lost, $own + $unders, array(array('copy_keeps' => 3) + $unders)),
	'versions, then a default with a Keep' => array($now.$follow.'Copy Every Dataset to a Folder, every hour at :30; it keeps the newest 3 of its versions.'.$lost, $own + $versions, array(array('keep' => 3) + $versions)),
	'versions, then a default into another folder' => array($stays, $own + $versions, array(array('keep' => 3, 'dest' => '/mnt/disk2/backup') + $versions)),
	'versions, then a default Mirror' => array($stays.$follow.'Copy Every Dataset to a Folder, every hour at :30.', $own + $versions, array($mirror)),
	'a mirror, then default versions with a Keep' => array($stays.$follow.'Copy Every Dataset to a Folder, every hour at :30; it keeps the newest 3 of its versions.', $own + $mirror, array(array('keep' => 3) + $versions)),
) as $label => $case) same($case[0], $then($case[1], $case[2] ?? array()), 'Remove\'s question: '.$label);
same(1, substr_count(zfsmScheduleRowHtml($none, array($none['id'] => $none), $cfg, time()), ' data-what="No snapshots" data-then="'.$nothing.'" onclick="zfsmScheduleRemoveDialog(this)">'), 'Remove holds its question');

// Refusals, in the order it checks: none starts a run. A press at 10:00, half an hour from the copy's runs.
$reset();
$calm = mktime(10, 0, 0, 6, 1, 2026);
clearstatcache();
$quiet = (int)@filesize(zfsmLogFile());
$refused = function($why) { return array('said' => '', 'why' => 'Not started: '.$why); };
$gone = 'no such schedule; it may have been removed already. Reload the page';
same($refused($gone), zfsmScheduleRunNow('../x', $cfg, $calm), 'an id that is no id');
same($refused($gone), zfsmScheduleRunNow('abcdef01', $cfg, $calm), 'a schedule removed since the page showed it');
same($refused('this schedule is None now. Reload the page'), zfsmScheduleRunNow('0d0d0d0d', $cfg, $calm), 'one set to None since');
same($refused('Snapshots Pattern has no seconds, so this run could take the snapshot name a scheduled run needs: add the seconds (s) to Snapshots Pattern'),
	zfsmScheduleRunNow('0c0c0c0c', array('snap_pattern' => 'Y-m-d-Hi') + $cfg, $calm), 'a Snapshots Pattern with no seconds');
$held = zfsmJobLock(zfsmScheduleLockFile('0c0c0c0c'));
same($refused('a run of this schedule is still going'), zfsmScheduleRunNow('0c0c0c0c', $cfg, $calm), 'while a run of it goes');
zfsmJobUnlock($held);
// Cron names a run from its own clock, taken here as up to 7 seconds after its minute; Run Now's from the press (schedule.php now <time>).
$at = mktime(10, 30, 0, 6, 1, 2026);
$near = 'Snapshots Pattern could give the run at Mon 1 Jun 10:30 of the copy to backup/data the same snapshot name as this run. Try again in 10 seconds';
same($refused($near), zfsmScheduleRunNow('0c0c0c0c', $cfg, $at), 'at the second a cron run of it starts');
$held = zfsmJobLock(zfsmScheduleLockFile('0c0c0c0c'));
same($refused($near), zfsmScheduleRunNow('0c0c0c0c', $cfg, $at), 'and so before its lock is probed, though a run of it holds it');
zfsmJobUnlock($held);
same(array('', $near, $near, ''), array_map(function($now) use ($copy, $cfg) { return zfsmScheduleNameClash(array($copy), $cfg, $now); }, array($at - 1, $at, $at + 7, $at + 8)),
	'from the second a run of it starts to 7 after');
// Of the schedules read, a run of one that shares its dataset; one that shares none lets it go on to start (here schedule.php can't).
$snaps = array('id' => '0e0e0e0e', 'dest' => '', 'every' => 'hourly', 'minute' => 45) + $copy;
$other = array('id' => '0f0f0f0f', 'dataset' => 'tank/other', 'minute' => 45) + $snaps;
$listed = file_get_contents(zfsmScheduleFile());
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $snaps)));
same($refused('Snapshots Pattern could give the run at Mon 1 Jun 10:45 of the snapshot schedule of tank/data the same snapshot name as this run. Try again in 10 seconds'),
	zfsmScheduleRunNow('0c0c0c0c', $cfg, $at + 900), 'and of a schedule that shares its dataset');
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $other)));
$GLOBALS['zfsm_php'] = $work.'/no-php';
$failed = zfsmScheduleRunNow('0c0c0c0c', $cfg, $at + 900);
$GLOBALS['zfsm_php'] = PHP_BINARY;
file_put_contents(zfsmScheduleFile(), $listed);
same(array('', 1), array($failed['said'], preg_match('/^Not started: schedule\.php could not be started \(.*no-php.*\)$/D', $failed['why'])),
	'but not of one that shares none, and a script that can\'t start says what was printed: '.$failed['why']);
// A pattern with seconds but no minutes names a run at 10:30 as any press at second 0 to 7 of that hour; Save takes it for an hourly schedule.
$hours = array('snap_pattern' => 'Y-m-d-Hs') + $cfg;
same(array($near, ''), array(zfsmScheduleNameClash(array($copy), $hours, $calm), zfsmScheduleNameClash(array($copy), $hours, $calm + 10)),
	'a press half an hour before a run that would take its name, but not one 10 seconds later');
// A run still going keeps the name it started with, its lock's time: with that pattern a press at 10:10:20 gets one started at 10:00:20's.
$held = zfsmJobLock(zfsmScheduleLockFile('0c0c0c0c'));
touch(zfsmScheduleLockFile('0c0c0c0c'), $calm + 20);
$going = 'Snapshots Pattern could give the run at Mon 1 Jun 10:00 of the copy to backup/data the same snapshot name as this run. Try again in 10 seconds';
same(array($going, ''), array(zfsmScheduleNameClash(array($copy), $hours, $calm + 620), zfsmScheduleNameClash(array($copy), $hours, $calm + 630)),
	'a press with the name of a run still going, but not one 10 seconds later');
$by_hour = array('snap_pattern' => 'Y-m-d-H') + $cfg;
same(1, preg_match('/^Snapshots Pattern could give the run at Mon 1 Jun 10:30 of /', zfsmScheduleNameClash(array($copy), $by_hour, $at)), 'a cron run that takes the name too is found before the lock is probed');
zfsmJobUnlock($held);
same('', zfsmScheduleNameClash(array($copy), $hours, $calm + 620), 'nor once that run has ended');
same(array(1, ''), array(preg_match('/^Snapshots Pattern could give the run at Mon 1 Jun 10:30 of /', zfsmScheduleNameClash(array($copy), $by_hour, $at + 3 * ZFSM_SCHEDULE_COVER_WAIT + 29)),
	zfsmScheduleNameClash(array($copy), $by_hour, $at + 3 * ZFSM_SCHEDULE_COVER_WAIT + 31)), 'a cron run not yet locked is found while it may still read zfs, not past that');
// With no seconds a name holds its minute or more: the wait it says is a minute only when a minute on clears it.
$minutes = array('snap_pattern' => 'Y-m-d-Hi') + $cfg;
$by_minute = 'Snapshots Pattern could give the run at Mon 1 Jun 10:30 of the copy to backup/data the same snapshot name as this snapshot. ';
same(array('', $by_minute.'Try again in a minute, or add the seconds (s) to Snapshots Pattern', ''),
	array_map(function($now) use ($copy, $minutes) { return zfsmScheduleNameClash(array($copy), $minutes, $now, 'this snapshot'); }, array($at - 1, $at + 59, $at + 60)),
	'with no seconds, from a run\'s minute to its end');
$next = array('id' => '0b0b0b0b', 'dest' => 'backup/next', 'minute' => 31) + $copy;
same(array_fill(0, 2, $by_minute.'Add the seconds (s) to Snapshots Pattern'), array(zfsmScheduleNameClash(array($copy, $next), $minutes, $at + 30, 'this snapshot'),
	zfsmScheduleNameClash(array($copy), $by_hour, $at - 1500, 'this snapshot')),
	'only the seconds when a run a minute on takes the name too, or the pattern has no minutes either');
same($by_minute.'Add the seconds (s) to Snapshots Pattern', zfsmScheduleNameClash(array($copy), $by_hour, $at + 80, 'this snapshot'),
	'a copy\'s run that may still be reading zfs, with no lock to name it yet');
$monthly = array('every' => 'cron', 'minute' => 0, 'hour' => 0, 'cron' => '0 3 28 * *') + $copy;
same(array(1, ''), array(preg_match('/^Snapshots Pattern could give the run at Sun 28 Jun 03:00 of /', zfsmScheduleNameClash(array($monthly), array('snap_pattern' => 'Y-m') + $cfg, $at)), zfsmScheduleNameClash(array($monthly), $by_hour, $at)),
	'a Monthly run four weeks on takes a month\'s name, not one with the day in it');
$listed = file_get_contents(zfsmScheduleFile());
file_put_contents(zfsmScheduleFile(), '{');
same($refused(zfsmScheduleUnreadable()), zfsmScheduleRunNow('0c0c0c0c', $cfg, $calm), 'a list that can\'t be read');
same($refused($gone), zfsmScheduleRunNow('../x', $cfg, $calm), 'an id that is no id is refused before the list is read');
file_put_contents(zfsmScheduleFile(), $listed);
usleep(300000);
same(array(array(), array(), ''), array($sends(), $read('notify.log'), (string)@file_get_contents(zfsmLogFile(), false, null, $quiet)), 'none of them ran, notified or logged anything');

// Started: the real script runs it as cron does, under the schedule's lock, and notifies a run that works too.
$reset();
$before = count($names('backup/data', 'snapshot'));
same(array('said' => 'Started: a notification says when it is done.', 'why' => ''), zfsmScheduleRunNow('0c0c0c0c', $cfg, $calm), 'Run Now starts it');
same(true, $until(function() use ($read) { return $read('notify-detail.log') !== array(); }) && $until(function() { return !zfsmJobRunning(zfsmScheduleLockFile('0c0c0c0c')); }), 'its run ends');
same(array(1, $before + 1), array(count($sends()), count($names('backup/data', 'snapshot'))), 'it sent the copy a new snapshot: '.implode(' | ', $sends()));
same(1, preg_match('/^normal: Replication of tank\/data@2026-06-01-100000 to backup\/data finished \(changes since a\)\.$/D', implode("\n", $read('notify-detail.log'))),
	'and notified that it worked, its snapshot named from the press: '.implode(' | ', $read('notify-detail.log')));
same(1, $logged('/ notice \[\d+\] Schedule 0c0c0c0c: started by Run Now in Settings$/'), 'the log says Run Now started it');

// By hand each problem notifies, where cron's runs notify the first only; the count is the schedule's, and a run that works clears it.
$reset();
$drop('backup/data');
$copy_gone = 'warning: Replication of tank/data to backup/data not started: backup/data is gone, though this dataset made a copy there before; this schedule sends only changes, so replicate it once by hand to make a new copy';
same(array(1, 1, 1), array(zfsmScheduleRunByHand('0c0c0c0c', $cfg, time() + 3600), zfsmScheduleRun('0c0c0c0c', $cfg, time() + 7200), zfsmScheduleRunByHand('0c0c0c0c', $cfg, time() + 10800)),
	'by hand, by cron, by hand: each a problem');
same(array(array($copy_gone.'. Later problems of this schedule are only logged until a run works again; Run Now still notifies.', $copy_gone), 3),
	array($read('notify-detail.log'), zfsmScheduleFailures('0c0c0c0c')), 'both runs by hand notify, cron\'s does not, and all three count');
same(0, zfsmRunReplicate('tank/data', 'a', 'backup/data'), 'the copy, made again by hand');
$reset();
same(0, zfsmScheduleRunByHand('0c0c0c0c', $cfg, time() + 14400), 'a run by hand that works');
same(array(1, 0), array(preg_match('/^normal: Replication of tank\/data@[0-9-]{17} to backup\/data finished \(changes since [^)]+\)\. It works again after 3 run\(s\) with a problem\.$/D',
	implode("\n", $read('notify-detail.log'))), zfsmScheduleFailures('0c0c0c0c')), 'says it works again, and clears the count: '.implode(' | ', $read('notify-detail.log')));

// One that did not start notifies why, as it logs it, and counts as no problem: here a start while a run goes, and a removed schedule.
$reset();
$held = zfsmJobLock(zfsmScheduleLockFile('0c0c0c0c'));
touch(zfsmScheduleLockFile('0c0c0c0c'), time() + 18000);
same(0, zfsmScheduleRunByHand('0c0c0c0c', $cfg, time() + 18000), 'a run by hand while another goes');
zfsmJobUnlock($held);
same(array(array('normal: ZFS Replication'), array('normal: Replication of tank/data to backup/data not started: the run before is still going'), array(), 0, 1),
	array($read('notify.log'), $read('notify-detail.log'), $sends(), zfsmScheduleFailures('0c0c0c0c'),
	$logged('/ Schedule 0c0c0c0c: Replication of tank\/data to backup\/data not started: the run before is still going$/')),
	'it sends nothing, and notifies and logs why');
$reset();
same(array(0, array('normal: Schedule abcdef01 not started: Settings has no such schedule')), array(zfsmScheduleRunByHand('abcdef01', $cfg, time()), $read('notify-detail.log')),
	'one whose schedule was removed before it ran');

// One with nothing to do, here snapshots of a pool not imported: it notifies what it logs.
$reset();
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $none, array('id' => '0e0e0e0e', 'dataset' => 'gone/data', 'dest' => '', 'minute' => 15) + $copy)));
same(0, zfsmScheduleRunByHand('0e0e0e0e', $cfg, time()), 'snapshots by hand of a pool not imported');
same(array(array('normal: ZFS Snapshot'), array('normal: Scheduled snapshots of gone/data not taken: its pool is not imported.'), 1),
	array($read('notify.log'), $read('notify-detail.log'), $logged('/ Schedule 0e0e0e0e: Scheduled snapshots of gone\/data not taken: its pool is not imported$/')),
	'it notifies and logs what it did');

// Which schedules a snapshot by hand of a dataset ($below: and of those below it) can share a name with, read without zfs: its own
// copy, and Snapshot Every Dataset unless a None of its own or Leave Out stops it; below it, each of a dataset there and each it follows.
$taking = function($jobs, $zdataset, $below) { return array_keys(zfsmScheduleTaking(array_column($jobs, null, 'id'), $zdataset, $below, 'n')); };
$every = array('id' => '1d1d1d1d', 'dataset' => '', 'dest' => '', 'minute' => 5) + $copy;
$child = array('id' => '1c1c1c1c', 'dataset' => 'tank/data/child', 'dest' => '') + $copy;
$sibling = array('id' => '1e1e1e1e', 'dataset' => 'tank/other', 'dest' => 'backup/other') + $copy;
$four = array($copy, $every, $child, $sibling);
same(array(array('0c0c0c0c', '1d1d1d1d'), array('0c0c0c0c', '1d1d1d1d', '1c1c1c1c'), array('0c0c0c0c'), array(), array('0c0c0c0c', '1d1d1d1d', '1c1c1c1c', '1e1e1e1e')),
	array($taking($four, 'tank/data', false), $taking($four, 'tank/data', true), $taking(array_merge($four, array($none)), 'tank/data', false), $taking($four, 'tank', false), $taking($four, 'tank', true)),
	'tank/data: its copy and the default; and below, its child\'s; with its own None, the copy only; tank, a pool\'s own dataset: none; and below, all');
$left = array('leave_out' => array('data')) + $every;
same(array(array('0c0c0c0c'), array('0c0c0c0c'), array('0c0c0c0c', '1d1d1d1d')),
	array($taking(array($copy, $left), 'tank/data', false), $taking(array($copy, $left), 'tank/data', true), $taking(array($copy, $left), 'tank', true)),
	'a default whose Leave Out leaves out tank/data and those below it, but not all of tank');
$replaces = array('id' => '1a1a1a1a', 'dest' => '') + $copy;
same(array('1a1a1a1a'), $taking(array($every, $replaces, array('id' => '1f1f1f1f', 'dataset' => 'tank/other') + $replaces), 'tank/data', true),
	'below tank/data, its own snapshot schedule, but not the default it replaces there, nor another dataset\'s');
$away = array('id' => '2a2a2a2a', 'dataset' => '', 'dest' => 'backup/') + $copy;
$own = array('id' => '2c2c2c2c', 'dest' => 'backup/tank/data') + $copy;
$home = array('id' => '2b2b2b2b', 'dest' => 'tank/') + $away;
same(array(array('2c2c2c2c'), array('2c2c2c2c', '2a2a2a2a'), array('0c0c0c0c'), array('0c0c0c0c')),
	array($taking(array($own, $away), 'tank/data', false), $taking(array($own, $away), 'tank/data', true), $taking(array($copy, $home), 'tank/data', false), $taking(array($copy, $home), 'tank/data', true)),
	'Replicate Every Dataset: not tank/data, which repeats that copy itself, but those below; and none in the pool it copies into');
$in_pool = array('id' => '2d2d2d2d', 'dataset' => 'tank/data/child', 'dest' => 'tank/backup/') + $copy;
$out_pool = array('id' => '2e2e2e2e', 'dataset' => 'tank/data/kid', 'dest' => 'backup/') + $copy;
same(array('2e2e2e2e'), $taking(array($in_pool, $out_pool), 'tank/data', true),
	'below tank/data, copies of a dataset there under another pool, not under its own pool, where a run takes none');

// Take one now, a repeat's first run and Take Snapshot, at the second the copy's cron run starts: refused, and nothing taken, started or saved.
$reset();
file_put_contents(zfsmScheduleFile(), json_encode(array($copy, $none)));
$listed = file_get_contents(zfsmScheduleFile());
$taken = $names('tank/data', 'snapshot');
$by_hand = str_replace('as this run', 'as this snapshot', $near);
same(array(array('tank/data' => $near), array('tank/data' => 'Nothing was scheduled: '.$near), array('tank/data' => $by_hand), array('tank' => $by_hand)),
	array(zfsmStartReplicate('tank/data', '', 'backup/data', $cfg, '', null, array(), $at)['failed'], zfsmScheduleAdd('tank/data', '', 'backup/two', '', 'days', '05:00', '1', 0, $cfg, null, array(), $at)['failed'],
		zfsmSnapshotByHand('tank/data', '0', $cfg, $at)['failed'], zfsmSnapshotByHand('tank', '1', $cfg, $at)['failed']),
	'Take one now, a repeat and Take Snapshot of tank/data, and of tank with those below');
usleep(300000);
same(array($taken, array(), $listed), array($names('tank/data', 'snapshot'), $sends(), file_get_contents(zfsmScheduleFile())), 'none took a snapshot, sent one or saved a schedule');
same(array(array('tank@2026-06-01-103000' => 0), array('tank/data@2026-06-01-103008' => 0)), array(zfsmSnapshotByHand('tank', '0', $cfg, $at)['succeeded'], zfsmSnapshotByHand('tank/data', '0', $cfg, $at + 8)['succeeded']),
	'Take Snapshot of tank alone, and 8 seconds later of tank/data, are taken');
// Take Snapshot with a note: on the snapshot, trimmed; with those below, one zfs snapshot -r -o gives each it takes the note (checked on 2.4.4).
$reset();
same(array('tank/data@2026-06-01-103016' => 0), zfsmSnapshotByHand('tank/data', '0', $cfg, $at + 16, " Before the Nextcloud update \n")['succeeded'], 'Take Snapshot with a note');
same(array('tank/data@2026-06-01-103016' => 'Before the Nextcloud update'), zfsmSnapshotNotes('tank/data', false), 'the note is on it, trimmed');
same(array('tank@2026-06-01-103024' => 0, 'tank/data@2026-06-01-103032' => 0), zfsmSnapshotByHand('tank', '1', $cfg, $at + 24, 'Both')['succeeded'] + zfsmSnapshotByHand('tank/data', '0', $cfg, $at + 32, '')['succeeded'],
	'with those below, and with no note');
$commands = array_values(preg_grep('/^snapshot /', $read('calls.log')));
same(array('snapshot -o zfs.master:note=Before the Nextcloud update tank/data@2026-06-01-103016', 'snapshot -r -o zfs.master:note=Both tank@2026-06-01-103024', 'snapshot tank/data@2026-06-01-103032'), $commands,
	'the note goes with the snapshot command, and none without one');
$taken = $names('tank/data', 'snapshot');
same(array(array('tank/data' => 'No snapshot was taken: keep the note to 255 characters or fewer'), array('tank/data' => 'No snapshot was taken: write the note as plain text, with no tabs or other control characters'), array('tank/data' => $by_hand)),
	array(zfsmSnapshotByHand('tank/data', '0', $cfg, $at + 40, str_repeat('x', 256))['failed'], zfsmSnapshotByHand('tank/data', '0', $cfg, $at + 48, "a\tb")['failed'], zfsmSnapshotByHand('tank/data', '0', $cfg, $at, 'x')['failed']),
	'a note that cannot be saved, and the name check with a note given');
same($taken, $names('tank/data', 'snapshot'), 'none of them took a snapshot');
file_put_contents(zfsmScheduleFile(), '{');
same('', zfsmScheduleHandClash('tank/data', false, $cfg, $at, 'this run'), 'with schedules.json unread none is checked, as no cron run starts');
file_put_contents(zfsmScheduleFile(), $listed);
// One that names no new snapshot is not checked: a snapshot picked, and a stopped run it carries on.
$free = function() { return !zfsmJobRunning(zfsmJobLockFile('tank/data', 'replicate')); };
same(array('tank/data' => 'Replication to backup/data started; a notification says when it is done'), zfsmStartReplicate('tank/data', '2026-06-01-103008', 'backup/data', $cfg, '', null, array(), $at)['succeeded'],
	'a snapshot picked, at a cron run\'s second');
same(true, $until($free), 'and its run ends');
$props = file_get_contents($work.'/pool/props');
file_put_contents($work.'/pool/props', "backup/data\treceive_resume_token\ttok:tank/data@a\n", FILE_APPEND);
same(array('tank/data' => 'Replication of tank/data@a to backup/data carries on from where it stopped; replicate again afterwards for newer snapshots; a notification says when it is done'),
	zfsmStartReplicate('tank/data', '', 'backup/data', $cfg, '', null, array(), $at)['succeeded'], 'a stopped run carried on at a cron run\'s second');
same(true, $until($free), 'and it ends');
file_put_contents($work.'/pool/props', $props);

// The script's now takes a schedule id and a time only.
$script = function($args) use ($docroot) {
	exec(escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($docroot.'/plugins/zfs.master/scripts/schedule.php').' now '.$args.' 2>&1', $said, $code);
	return array($code, $said);
};
$usage = array(2, array('Usage: schedule.php run <schedule id> | schedule.php now <schedule id> <time> | schedule.php call <schedule id> [--wait] | schedule.php called <schedule id> <time> | schedule.php start | schedule.php stop | schedule.php heal'));
same(array($usage, $usage, $usage), array($script('../x 1780300800'), $script('0c0c0c0c'), $script('0c0c0c0c -5')), 'now with no id, no time or a time that is not one is refused');

echo "schedule run now tests passed\n";
