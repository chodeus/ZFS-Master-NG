<?php
// Take Over (include/ZFSMScheduleTakeOver.php): the Schedules dialog's button, its review, User Scripts' check and the mark, then a
// Sanoid snapshot taken after it; through the real cover read and the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-takeover-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
mkdir($root.'/boot/config/plugins/zfs.master', 0700, true);
mkdir($root.'/var/log', 0700, true);
file_put_contents($root.'/boot/config/plugins/zfs.master/schedules.json', '[]');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$old = 1700000000;
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/ro\tfilesystem", "tank/data/plain\tfilesystem", "tank/legacy\tfilesystem"));
$pool('marks', array("tank/data@autosnap_2026-11-17_00:00:01_hourly\t21\t30", "tank/data/kid@syncoid_nas_2026-11-17:00:00:01-GMT00:00\t22\t31", "tank/data/ro@autosnap_2026-11-17_00:00:01_daily\t23\t32",
	"tank/data/plain@by-hand\t24\t33", "tank/legacy@autosnap_2026-11-17_00:00:01_daily\t25\t34"));
$pool('props', array("tank/data/ro\treadonly\ton", "tank/legacy\tmountpoint\tlegacy", "tank/data@autosnap_2026-11-17_00:00:01_hourly\tcreation\t$old",
	"tank/data/kid@syncoid_nas_2026-11-17:00:00:01-GMT00:00\tcreation\t$old", "tank/data/ro@autosnap_2026-11-17_00:00:01_daily\tcreation\t$old"));
$pool('holds', array());
$dialog = function($zdataset) use ($cfg) { $preview = zfsmScheduleDialogPreview($zdataset, $cfg); return array($preview['warning']['guide'] ?? null, $preview['take_over']); };
$mark = function($zdataset) use ($read) {
	$lines = preg_grep('/^'.preg_quote($zdataset, '/')."\tzfs\\.master:takeover\t/", $read('pool/props'));
	return $lines ? explode("\t", end($lines))[2] : null;
};
$since = function() use ($read) { return array_values(preg_grep('/^list -H -p -o name,creation /', $read('calls.log'))); };

// The dialog: Take Over shows only where theirs are all that leave a dataset out.
@unlink($work.'/calls.log');
same(array(array('sanoid-or-syncoid-snapshots', true), array('mounted-legacy', false), array('read-only', false), array(null, false)),
	array($dialog('tank/data'), $dialog('tank/legacy'), $dialog('tank/data/ro'), $dialog('tank/data/plain')), 'Take Over under theirs alone; legacy and Read Only warn first, without it');
same(array(), $since(), 'and with none taken over, no read of when snapshots were taken');

// The review: those below it that runs then no longer skip, not one Read Only.
same(array('can_proceed' => true, 'below' => 'tank/data/kid', 'datasets' => array('tank/data', 'tank/data/kid')), zfsmTakeOverPreview('tank/data', $cfg), 'the review names those below it that runs then no longer skip');
same(array('tank/legacy is mounted legacy. Scheduled snapshots and copies skip it', 'tank/data/ro is Read Only. Scheduled snapshots and copies skip it',
	'No Sanoid or Syncoid snapshots leave tank/data/plain out, so there is nothing to take over', 'Invalid dataset name', "tank/gone could not be read: cannot open 'tank/gone': dataset does not exist"),
	array_map(function($zdataset) use ($cfg) { return zfsmTakeOverPreview($zdataset, $cfg)['error'] ?? ''; }, array('tank/legacy', 'tank/data/ro', 'tank/data/plain', 'tank/bad name!', 'tank/gone')),
	'one still left out after, one with none of theirs, a name that is none, and one gone are refused');
putenv('ZFSM_TEST_COVER_FAIL=tank/data/kid');
same(array(false, "tank/data and the datasets below it could not all be read: cannot open 'tank/data/kid': Input/output error"), array_values(array_intersect_key(zfsmTakeOverPreview('tank/data', $cfg), array('can_proceed' => 0, 'error' => 0))),
	'one below it that can\'t be read refuses it, naming that one');
putenv('ZFSM_TEST_COVER_FAIL');

// User Scripts: a script on a schedule that runs Syncoid on its pool refuses it; the runner's copy in /tmp wins over the flash's.
$scripts = $root.'/boot/config/plugins/user.scripts';
$script = function($folder, $text, $name = null) use ($scripts) {
	@mkdir($scripts.'/scripts/'.$folder, 0700, true);
	file_put_contents($scripts.'/scripts/'.$folder.'/script', $text);
	if ($name !== null) file_put_contents($scripts.'/scripts/'.$folder.'/name', $name."\n");
};
$entry = function($folder, $every) { $path = ZFSM_USER_SCRIPTS.'/scripts/'.$folder.'/script'; return array($path => array('script' => $path, 'frequency' => $every, 'id' => 'schedule'.$folder, 'custom' => '')); };
$schedules = function($where, $entries) use ($root) { @mkdir(dirname($root.$where), 0700, true); file_put_contents($root.$where, is_string($entries) ? $entries : json_encode($entries)); };
$script('ZFS_Replication', "#!/bin/bash\nsource_pool=\"tank\"\nsyncoid -r \"\$source_pool/\$ds\" backup/x\n", 'ZFS Dataset Replication');
$script('other_pool', "#!/bin/bash\nsanoid --cron --configdir /etc/sanoid/tank2\n");
$script('no_name', "#!/bin/bash\n/usr/local/sbin/syncoid tank/appdata backup/appdata\n");
$schedules(ZFSM_USER_SCRIPTS.'/schedule.json', $entry('ZFS_Replication', 'daily'));
file_put_contents($scripts.'/script', "syncoid tank/data backup/data\n");
$refused = function() use ($cfg) { return zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? ''; };
same('', $refused(), 'User Scripts not installed: nothing runs its schedules');
mkdir($root.'/usr/local/emhttp/plugins/user.scripts', 0700, true);
same('User Scripts runs ZFS Dataset Replication (Scheduled Daily), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first', $refused(), 'a script on a schedule that runs Syncoid on its pool refuses it, by its name and schedule');
$schedules('/tmp/user.scripts/schedule.json', $entry('ZFS_Replication', 'disabled') + $entry('other_pool', 'hourly'));
same('', $refused(), 'the runner\'s copy has it off, and the one left names only another pool');
$schedules('/tmp/user.scripts/schedule.json', $entry('no_name', 'custom'));
same('User Scripts runs no_name (Custom), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first', $refused(), 'one without a name file goes by its folder');
$script('unread', '');
unlink($scripts.'/scripts/unread/script');
// Opens, then its read fails (EIO), as a failing flash does.
symlink('/proc/self/mem', $scripts.'/scripts/unread/script');
$schedules('/tmp/user.scripts/schedule.json', $entry('gone', 'daily') + $entry('unread', 'weekly'));
same('User Scripts runs unread (Scheduled Weekly), but its script could not be read, so whether it runs Sanoid or Syncoid is not known: set it to Schedule Disabled first', $refused(),
	'one whose script is gone runs nothing; one there that can\'t be read to its end refuses it');
$schedules('/tmp/user.scripts/schedule.json', array('/boot/config/plugins/user.scripts/scripts/../no_name/script' => array('script' => '/boot/config/plugins/user.scripts/scripts/../no_name/script', 'frequency' => 'daily'),
	'v' => array('script' => ZFSM_USER_SCRIPTS.'/scripts/../script', 'frequency' => 'daily'), 'x' => array('script' => '/root/no_name/script', 'frequency' => 'daily'), 'y' => array('script' => array(), 'frequency' => 'daily'), 'z' => 'daily', 'w' => array('script' => "/boot/config/plugins/user.scripts/scripts/no_name\0/script", 'frequency' => 'daily')));
same('', $refused(), 'a script outside User Scripts\' own folder, or an entry of another shape, is not read');
$schedules('/tmp/user.scripts/schedule.json', '{"x": }');
same('User Scripts\' schedules could not be read, so whether a script there still runs Sanoid or Syncoid is not known: '.$root.'/tmp/user.scripts/schedule.json: Syntax error', $refused(), 'schedules it can\'t read refuse it');
$schedules('/tmp/user.scripts/schedule.json', '5');
same('User Scripts\' schedules could not be read, so whether a script there still runs Sanoid or Syncoid is not known: '.$root.'/tmp/user.scripts/schedule.json: it holds no list of schedules', $refused(), 'and so does JSON that is no list');
$schedules('/tmp/user.scripts/schedule.json', $entry('ZFS_Replication', 'start'));
same(array('said' => '', 'error' => 'User Scripts runs ZFS Dataset Replication (At Startup of Array), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first'), zfsmTakeOver('tank/data', $cfg),
	'Take Over checks again, and refuses');
same(null, $mark('tank/data'), 'and marks nothing');
$schedules('/tmp/user.scripts/schedule.json', array());
// One there that can't be read (a link to itself, a file where its folder goes) refuses it, as a failed stat is no missing file.
$flash = $root.ZFSM_USER_SCRIPTS.'/schedule.json';
$kept = file_get_contents($flash);
unlink($root.'/tmp/user.scripts/schedule.json');
unlink($flash);
symlink('schedule.json', $flash);
$looped = $refused();
unlink($flash);
same(array('User Scripts\' schedules could not be read, so whether a script there still runs Sanoid or Syncoid is not known: '.$flash.': it could not be opened', ''), array($looped, $refused()),
	'schedules there that can\'t be read refuse it; none at all leaves nothing scheduled');
file_put_contents($flash, $kept);
$script('loop', '');
unlink($scripts.'/scripts/loop/script');
symlink('script', $scripts.'/scripts/loop/script');
file_put_contents($scripts.'/scripts/flat', '');
$unread = array();
foreach (array('loop', 'flat') as $folder) {
	$schedules('/tmp/user.scripts/schedule.json', $entry($folder, 'hourly'));
	$unread[] = $refused();
}
same(array_map(function($folder) { return 'User Scripts runs '.$folder.' (Scheduled Hourly), but its script could not be read, so whether it runs Sanoid or Syncoid is not known: set it to Schedule Disabled first'; }, array('loop', 'flat')),
	$unread, 'a script there that can\'t be opened, or whose folder can\'t be listed, refuses it');
$schedules('/tmp/user.scripts/schedule.json', array());

// Take Over: it and those below it that runs then no longer skip get the time; the dialog then has no warning, and reads when theirs were taken.
putenv('ZFSM_TEST_SET_FAIL=1');
$failed = zfsmTakeOver('tank/data', $cfg);
putenv('ZFSM_TEST_SET_FAIL');
$log = function() use ($root) { return (string)@file_get_contents($root.'/var/log/zfs.master.log'); };
same(array(array('said' => '', 'error' => "tank/data could not all be taken over: cannot set property for 'tank/data': permission denied"), 1),
	array($failed, preg_match("/ error \\[\\d+\\] tank\\/data could not all be taken over: cannot set property for \\?tank\\/data\\?: permission denied\n/", $log())), 'a mark zfs refuses is said and logged');
$before = time();
same(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it', 'error' => ''), zfsmTakeOver('tank/data', $cfg), 'Take Over says what it did, counting those below it');
$at = $mark('tank/data');
same(array(true, $at, null, 1), array(ctype_digit((string)$at) && (int)$at >= $before && (int)$at <= time(), $mark('tank/data/kid'), $mark('tank/data/ro'),
	preg_match("/ notice \\[\\d+\\] tank\\/data taken over from Sanoid and Syncoid, with 1 dataset\\(s\\) below it\n/", $log())), 'it marks them with the time, not one Read Only, and logs it');
@unlink($work.'/calls.log');
same(array(array(null, false), array(null, false), array('read-only', false)), array($dialog('tank/data'), $dialog('tank/data/kid'), $dialog('tank/data/ro')), 'runs then no longer skip them');
same(array('list -H -p -o name,creation -t snapshot -d 1 tank/data', 'list -H -p -o name,creation -t snapshot -d 1 tank/data/kid', 'list -H -p -o name,creation -t snapshot -d 1 tank/data/ro'), $since(),
	'from a read of when the snapshots of each taken over were taken, a mark it inherits included');
same('', zfsmScheduleSnapshotNot('tank/data', zfsmScheduleCoverRead($cfg, 30, array('-d', '1', 'tank/data'))), 'a run of its own takes it');

// Sanoid again: one of theirs taken after the mark leaves it out with its own warning, until Take Over again; ours after it do not.
$pool('marks', array_merge($read('pool/marks'), array("tank/data@auto-20991231000000\t26\t35", "tank/data/kid@syncoid_nas_2099-01-01:00:00:01-GMT00:00\t27\t36")));
file_put_contents($work.'/pool/props', "tank/data@auto-20991231000000\tcreation\t".($at + 60)."\ntank/data/kid@syncoid_nas_2099-01-01:00:00:01-GMT00:00\tcreation\t$at\n", FILE_APPEND);
same(array(array(null, false), array(null, false)), array($dialog('tank/data'), $dialog('tank/data/kid')), 'ours after the mark, and theirs in its second, leave it taken');
file_put_contents($work.'/pool/props', "tank/data/kid@syncoid_nas_2099-01-01:00:00:01-GMT00:00\tcreation\t".($at + 1)."\n", FILE_APPEND);
$again = zfsmScheduleDialogPreview('tank/data/kid', $cfg);
same(array(array('fact' => 'tank/data/kid has a Sanoid or Syncoid snapshot taken after Take Over', 'impact' => 'Scheduled snapshots and copies skip it', 'guide' => 'sanoid-or-syncoid-snapshots-after-take-over'), true, array(null, false)),
	array($again['warning'], $again['take_over'], $dialog('tank/data')), 'one of theirs taken after it leaves out that one alone, with Take Over again');
$GLOBALS['zfsm_skipped'] = array();
same(array('until' => 'tank/data/kid is taken over again', 'unread' => ''), zfsmScheduleSkippedUntil('tank/data/kid'), 'and is named for when a run takes it');
same(array(array('can_proceed' => true, 'below' => '', 'datasets' => array('tank/data/kid')), 'No Sanoid or Syncoid snapshots leave tank/data out, so there is nothing to take over'),
	array(zfsmTakeOverPreview('tank/data/kid', $cfg), zfsmTakeOverPreview('tank/data', $cfg)['error']), 'Take Over again takes that one; the one taken before has nothing to take over');
sleep(1);
same(array('said' => 'tank/data/kid taken over from Sanoid and Syncoid', 'error' => ''), zfsmTakeOver('tank/data/kid', $cfg), 'none below it: no count');
same(array(null, false), $dialog('tank/data/kid'), 'and takes it again');
putenv('ZFSM_TEST_SINCE_FAIL=1');
$unread = zfsmScheduleRepeatRead('tank/data', $cfg, 30);
$preview = zfsmScheduleDialogPreview('tank/data', $cfg);
$GLOBALS['zfsm_skipped'] = array();
$until = zfsmScheduleSkippedUntil('tank/data');
$run = zfsmScheduleSnapshotNot('tank/data', zfsmScheduleCoverRead($cfg, 30, array('-d', '1', 'tank/data')));
putenv('ZFSM_TEST_SINCE_FAIL');
$warning = array('fact' => 'tank/data was taken over, but its snapshots could not be read', 'impact' => 'Scheduled snapshots and copies skip it', 'guide' => 'snapshots-unread-after-take-over');
same(array($warning, null, $warning, false, array('until' => 'tank/data can be read again', 'unread' => ''), 'tank/data was taken over, but its snapshots could not be read. Scheduled snapshots and copies skip it'),
	array($unread['warning'], $unread['unread'], $preview['warning'], $preview['take_over'], $until, $run), 'when theirs were taken unread: left out, saying so, with no Take Over');
$theirs = function($fail, $how = 'ZFSM_TEST_SINCE_FAIL') use ($cfg) {
	putenv($how.'='.$fail);
	$rows = zfsmScheduleListed(zfsmScheduleCoverRead($cfg, 30, array('-r', 'tank/data')))[0];
	putenv($how);
	return array($rows['tank/data'][2], $rows['tank/data/kid'][2], $rows['tank/data/ro'][2]);
};
same(array(array('unread', 'unread', 'unread'), array(false, 'unread', false), array('unread', 'unread', 'unread')),
	array($theirs('1'), $theirs('tank/data/kid'), $theirs('tank/data/kid', 'ZFSM_TEST_SINCE_PARTIAL')),
	'an error that names no dataset leaves each taken over unread; one that names a dataset, that one alone; one at exit 0 counts too');
$failed = function($output, $code = 1) { return zfsmScheduleSinceUnread(array('since' => $code, 'since_output' => $output), array('tank/a', 'tank/b')); };
same(array(array('tank/a', 'tank/b'), array('tank/b'), array(), array()),
	array($failed("tank/a@autosnap_1\t1700000000\ncannot iterate filesystems: Input/output error", 0), $failed("cannot open 'tank/b': Input/output error", 0),
		$failed("tank/a@autosnap_1\t1700000000", 0), $failed('', 0)),
	'at exit 0, an error still leaves those it names unread, or every one; with none, none');
same(array(array('tank/b'), array('tank/a', 'tank/b'), array('tank/a', 'tank/b'), array('tank/a', 'tank/b')),
	array($failed("tank/a@autosnap_1\t1700000000\ncannot open 'tank/b@autosnap_2': dataset does not exist"), $failed("cannot open 'tank/b': Input/output error\ncannot iterate filesystems: Input/output error"),
		$failed('zfs timed out'), $failed('')),
	'one naming a snapshot leaves its dataset unread; one naming none beside one that does, a timeout, or a failure that says nothing, each');
// A run of a dataset's own schedule minds an error about one below it (zfsmScheduleErrorDataset), not one elsewhere.
$own = zfsmScheduleSnapshotRecord('tank/data', 'hourly', '', '', 0);
$why = function($fail) use ($cfg, $own) { putenv('ZFSM_TEST_COVER_FAIL='.$fail); $covered = zfsmScheduleCovered(zfsmScheduleCoverRead($cfg, 30), $own, array($own)); putenv('ZFSM_TEST_COVER_FAIL'); return $covered[1]; };
same(array("cannot open 'tank/data/kid': Input/output error", ''), array($why('tank/data/kid'), $why('tank/legacy')), 'its own run names a read that failed below its dataset, and not one elsewhere');
putenv('ZFSM_TEST_SINCE_PARTIAL=tank/data');
$partial = array(zfsmScheduleCovered(zfsmScheduleCoverRead($cfg, 30), $own, array($own))[1], zfsmTakeOverPreview('tank/data', $cfg)['error']);
putenv('ZFSM_TEST_SINCE_PARTIAL');
same(array('cannot iterate filesystems: Input/output error', 'tank/data and the datasets below it could not all be read: cannot iterate filesystems: Input/output error'), $partial,
	'a read of when theirs were taken that leaves some out at exit 0 failed: its run says why, and Take Over refuses saying so');
file_put_contents($work.'/pool/props', "tank/data\tzfs.master:takeover\tsoon\n", FILE_APPEND);
same(array('sanoid-or-syncoid-snapshots', true), $dialog('tank/data'), 'a mark that is no time takes nothing over');
