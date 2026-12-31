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
// nas, the schedules' other server, is a trusted one: Take Over asks only ZFS hosts (include/ZFSMScheduleTakeOverHosts.php).
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
exec('ssh-keygen -q -t ed25519 -N "" -C nas -f '.escapeshellarg($work.'/nas'));
$nas_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/nas.pub'))), 0, 2));
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $nas_key, zfsmKeyFingerprint($nas_key)), 'this server trusts the server nas');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1, 'destructive_mode' => 1);
// The review as the dialog shows it, and Take Over as its button posts it, with the review's plan.
$reviewed = function($zdataset) use ($cfg) { $preview = zfsmTakeOverPreview($zdataset, $cfg); unset($preview['plan']); return $preview; };
$take = function($zdataset) use ($cfg) { return zfsmTakeOver($zdataset, zfsmTakeOverPreview($zdataset, $cfg)['plan'] ?? '', $cfg); };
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
$marked = ' The newest of them on each copy here, and Syncoid\'s newest syncoid_ snapshot for each copy it made, get a bookmark first, so that copy can still take only the changes once they go.';
$keep_none = 'Their 2 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: snapshot schedules (tank/data, tank/data/kid). No snapshot schedule takes tank/data, tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'.$marked;
same(array('can_proceed' => true, 'again' => false, 'below' => 'tank/data/kid', 'datasets' => array('tank/data', 'tank/data/kid'), 'marks' => array('tank/data', 'tank/data/kid'), 'read_only' => '', 'copies' => array(), 'keep' => $keep_none, 'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array()),
	$reviewed('tank/data'), 'the review names those below it that runs then no longer skip, and whose Keep their snapshots join: none takes them yet');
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
same(array('said' => '', 'error' => 'User Scripts runs ZFS Dataset Replication (At Startup of Array), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first'), $take('tank/data'),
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
$log = function() use ($root) { return (string)@file_get_contents($root.'/var/log/zfs.master.log'); };
$tag = function($snapshot) use ($read) { $lines = preg_grep('/^'.preg_quote($snapshot, '/')."\tzfs\\.master:schedule\t/", $read('pool/props')); return $lines ? explode("\t", end($lines))[2] : null; };
// Syncoid's newest snapshot for each copy gets a bookmark of its name, all before any tag: a failure stops it all.
same(array('tank/a@syncoid_nas_2026-12-02_00:00:00-GMT08:00', 'tank/a@syncoid_odd', 'tank/a@syncoid_off_nas_2026-12-01:00:00:00-GMT08:00'),
	zfsmTakeOverSyncoidNewest(array('tank/a@autosnap_2026-12-01_00:00:01_daily', 'tank/a@syncoid_nas_2026-12-01_00:00:00-GMT08:00', 'tank/a@syncoid_nas_2026-12-02_00:00:00-GMT08:00',
		'tank/a@syncoid_odd', 'tank/a@syncoid_off_nas_2026-12-01:00:00:00-GMT08:00')),
	'Syncoid\'s newest for each copy: the last of those whose names differ only in the time (as master and 2.2 stamp it), an identifier\'s its own, one with no time alone; none of Sanoid\'s');
$bookmarks = function() use ($read) { return array_values(preg_grep('/#/', $read('pool/marks'))); };
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
$failed = $take('tank/data');
putenv('ZFSM_TEST_BOOKMARK_FAIL');
$unmarked = "tank/data was not taken over: a bookmark of tank/data/kid@syncoid_nas_2026-11-17:00:00:01-GMT00:00 could not be made: cannot create bookmark 'tank/data/kid#syncoid_nas_2026-11-17:00:00:01-GMT00:00': permission denied";
same(array(array('said' => '', 'error' => $unmarked), null, array(), array(), 1),
	array($failed, $mark('tank/data'), array_values(preg_grep('/^set /', $read('calls.log'))), $bookmarks(), substr_count($log(), ' error ['.getmypid().'] '.str_replace("'", '?', $unmarked)."\n")),
	'a bookmark zfs refuses stops it before any tag: said and logged, nothing set, nothing marked');
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_SET_FAIL=1');
$failed = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
$untagged = "tank/data was not taken over: the Sanoid and Syncoid snapshots of tank/data could not join Keep: cannot set property for 'tank/data@autosnap_2026-11-17_00:00:01_hourly': permission denied";
same(array(array('said' => '', 'error' => $untagged), null, array("set zfs.master:schedule=snapshots tank/data@autosnap_2026-11-17_00:00:01_hourly"), 1),
	array($failed, $mark('tank/data'), array_values(preg_grep('/^set /', $read('calls.log'))), substr_count($log(), ' error ['.getmypid().'] '.str_replace("'", '?', $untagged)."\n")),
	'a tag zfs refuses comes first: said and logged, nothing else set, nothing marked');
putenv('ZFSM_TEST_SET_FAIL_PROP='.ZFSM_TAKE_OVER_MARK);
$failed = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL_PROP');
same(array(array('said' => '', 'error' => "tank/data could not all be taken over: cannot set property for 'tank/data/kid': permission denied"), 1),
	array($failed, preg_match("/ error \\[\\d+\\] tank\\/data could not all be taken over: cannot set property for \\?tank\\/data\\/kid\\?: permission denied\n/", $log())), 'a mark zfs refuses is said and logged');
$before = time();
same(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 2 of their snapshots join Keep', 'error' => ''), $take('tank/data'), 'Take Over says what it did, counting those below it and their snapshots');
$at = $mark('tank/data');
same(array(true, $at, null, 1, array('snapshots', 'snapshots', null, null)), array(ctype_digit((string)$at) && (int)$at >= $before && (int)$at <= time(), $mark('tank/data/kid'), $mark('tank/data/ro'),
	preg_match("/ notice \\[\\d+\\] tank\\/data taken over from Sanoid and Syncoid, with 1 dataset\\(s\\) below it; 2 of their snapshots join Keep\n/", $log()),
	array($tag('tank/data@autosnap_2026-11-17_00:00:01_hourly'), $tag('tank/data/kid@syncoid_nas_2026-11-17:00:00:01-GMT00:00'), $tag('tank/data/ro@autosnap_2026-11-17_00:00:01_daily'), $tag('tank/data/plain@by-hand'))),
	'it marks them with the time, not one Read Only, logs it, and tags their snapshots for the snapshot schedules: not those of one Read Only, nor one by hand');
same(array("tank/data/kid#syncoid_nas_2026-11-17:00:00:01-GMT00:00\t22\t31"), $bookmarks(),
	'Syncoid\'s snapshot alone has a bookmark of its name and guid, made once: the one left by the refused tag counts at each Take Over after');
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
same(array(array('fact' => 'tank/data/kid has a Sanoid or Syncoid snapshot taken after Take Over', 'impact' => 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', 'guide' => 'sanoid-or-syncoid-snapshots-after-take-over'), true, array(null, false)),
	array($again['warning'], $again['take_over'], $dialog('tank/data')), 'one of theirs taken after it leaves out that one alone, with Take Over again');
$GLOBALS['zfsm_skipped'] = array();
same(array('until' => 'tank/data/kid is taken over again', 'unread' => ''), zfsmScheduleSkippedUntil(array(), 'tank/data/kid'), 'and is named for when a run takes it');
$keep_kid = 'Their 2 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: snapshot schedules (tank/data/kid). No snapshot schedule takes tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'.$marked;
$keep_both = str_replace(array('Their 2 ', '(tank/data/kid)', 'takes tank/data/kid yet'), array('Their 3 ', '(tank/data, tank/data/kid)', 'takes tank/data, tank/data/kid yet'), $keep_kid);
$nothing = array('moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array());
same(array(array('can_proceed' => true, 'again' => false, 'below' => '', 'datasets' => array('tank/data/kid'), 'marks' => array('tank/data/kid'), 'read_only' => '', 'copies' => array(), 'keep' => $keep_kid) + $nothing,
	array('can_proceed' => true, 'again' => true, 'below' => 'tank/data/kid', 'datasets' => array('tank/data', 'tank/data/kid', 'tank/data/plain'), 'marks' => array('tank/data', 'tank/data/kid'), 'read_only' => '', 'copies' => array(), 'keep' => $keep_both) + $nothing),
	array($reviewed('tank/data/kid'), $reviewed('tank/data')), 'Take Over again takes that one, or it with the one above it, taken before');
$marks_kept = $read('pool/marks');
$pool('marks', array_merge($marks_kept, array("tank/data/kid#syncoid_nas_2099-01-01:00:00:01-GMT00:00\t99\t36")));
same("tank/data/kid was not taken over: a bookmark of tank/data/kid@syncoid_nas_2099-01-01:00:00:01-GMT00:00 could not be made: cannot create bookmark 'tank/data/kid#syncoid_nas_2099-01-01:00:00:01-GMT00:00': bookmark exists",
	$take('tank/data/kid')['error'], 'one of its name with another guid refuses it');
$pool('marks', $marks_kept);
sleep(1);
same(array('said' => 'tank/data/kid taken over from Sanoid and Syncoid; 2 of their snapshots join Keep', 'error' => ''), $take('tank/data/kid'), 'none below it: no count');
same(array("tank/data/kid#syncoid_nas_2026-11-17:00:00:01-GMT00:00\t22\t31", "tank/data/kid#syncoid_nas_2099-01-01:00:00:01-GMT00:00\t27\t36"), $bookmarks(),
	'Take Over again bookmarks the newest of that copy, the older one\'s bookmark kept');
same(array(null, false), $dialog('tank/data/kid'), 'and takes it again');
same('No backup Syncoid made of tank/data or those below it is left to move, and no Sanoid or Syncoid snapshot there has to join another Keep, so there is nothing to take over again', zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? '',
	'with none left out and no copy to move, the one above has nothing to take over again');
putenv('ZFSM_TEST_SINCE_FAIL=1');
$unread = zfsmScheduleRepeatRead('tank/data', $cfg, 30);
$preview = zfsmScheduleDialogPreview('tank/data', $cfg);
$GLOBALS['zfsm_skipped'] = array();
$until = zfsmScheduleSkippedUntil(array(), 'tank/data');
$run = zfsmScheduleSnapshotNot('tank/data', zfsmScheduleCoverRead($cfg, 30, array('-d', '1', 'tank/data')));
putenv('ZFSM_TEST_SINCE_FAIL');
$warning = array('fact' => 'tank/data was taken over, but its snapshots could not be read', 'impact' => 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', 'guide' => 'snapshots-unread-after-take-over');
same(array($warning, null, $warning, false, array('until' => 'tank/data can be read again', 'unread' => ''), 'tank/data was taken over, but its snapshots could not be read. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot'),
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
$failed = function($output, $code = 1) { return zfsmScheduleUnreadOf(array('code' => $code, 'output' => $output), 'zfsmScheduleSinceLine', array('tank/a', 'tank/b')); };
same(array(array('tank/a', 'tank/b'), array('tank/b'), array(), array()),
	array($failed("tank/a@autosnap_1\t1700000000\ncannot iterate filesystems: Input/output error", 0), $failed("cannot open 'tank/b': Input/output error", 0),
		$failed("tank/a@autosnap_1\t1700000000", 0), $failed('', 0)),
	'at exit 0, an error still leaves those it names unread, or every one; with none, none');
same(array(array('tank/b'), array('tank/a', 'tank/b'), array('tank/a', 'tank/b'), array('tank/a', 'tank/b')),
	array($failed("tank/a@autosnap_1\t1700000000\ncannot open 'tank/b@autosnap_2': dataset does not exist"), $failed("cannot open 'tank/b': Input/output error\ncannot iterate filesystems: Input/output error"),
		$failed('zfs timed out'), $failed('')),
	'one naming a snapshot leaves its dataset unread; one naming none beside one that does, a timeout, or a failure that says nothing, each');
same(array(array('tank/b'), array()), array(zfsmScheduleUnreadOf(array('code' => 1, 'output' => "tank/a@x\ncannot open 'tank/b': Input/output error"), 'zfsmValidSnapshotName', array('tank/a', 'tank/b', 'tank/c')),
	zfsmScheduleUnreadOf(array('code' => 0, 'output' => "tank/a@x\ntank/c@y"), 'zfsmValidSnapshotName', array('tank/a', 'tank/b', 'tank/c'))), 'the names read is judged by its own lines: a name is no error');
// A run of a dataset's own schedule minds an error about one below it (zfsmScheduleErrorDataset), not one elsewhere.
$own = zfsmScheduleSnapshotRecord('tank/data', 'hourly', '', '', 0);
$why = function($fail) use ($cfg, $own) { putenv('ZFSM_TEST_COVER_FAIL='.$fail); $covered = zfsmScheduleCovered(zfsmScheduleCoverRead($cfg, 30), $own, array($own)); putenv('ZFSM_TEST_COVER_FAIL'); return $covered[1]; };
same(array("cannot open 'tank/data/kid': Input/output error", ''), array($why('tank/data/kid'), $why('tank/legacy')), 'its own run names a read that failed below its dataset, and not one elsewhere');
$partial = function($how, $fail) use ($cfg, $own) {
	putenv($how.'='.$fail);
	$said = array(zfsmScheduleCovered(zfsmScheduleCoverRead($cfg, 30), $own, array($own))[1], zfsmTakeOverPreview('tank/data', $cfg)['error']);
	putenv($how);
	return $said;
};
$part_said = array('cannot iterate filesystems: Input/output error', 'tank/data and the datasets below it could not all be read: cannot iterate filesystems: Input/output error');
same(array($part_said, $part_said), array($partial('ZFSM_TEST_SINCE_PARTIAL', 'tank/data'), $partial('ZFSM_TEST_NAMES_PARTIAL', 'tank/data@')),
	'a read of when theirs were taken, or of the names, that leaves some out at exit 0 failed: its run says why, and Take Over refuses saying so');
file_put_contents($work.'/pool/props', "tank/data\tzfs.master:takeover\tsoon\n", FILE_APPEND);
same(array('sanoid-or-syncoid-snapshots', true), $dialog('tank/data'), 'a mark that is no time takes nothing over');

// Copies Syncoid made here (include/ZFSMScheduleTakeOverCopies.php): those below it are set Read Only, not taken; Take Over of a copy is refused.
$sync = function($day, $second = '00') { return '@syncoid_nas_2026-12-'.$day.':00:00:'.$second.'-GMT08:00'; };
$pool('datasets', array_map(function($name) { return $name."\tfilesystem"; }, array('tank', 'tank/data', 'tank/data/kid', 'tank/data/copy', 'tank/data/copy/sub', 'tank/data/twin',
	'tank/data/other', 'tank/src', 'tank/src/sub', 'tank/one', 'tank/elsewhere', 'tank/solo', 'tank/solo/mirror', 'tank/live', 'tank/far', 'tank/nest', 'tank/nest/copy', 'tank/nest/copy/local',
	'tank/plain', 'tank/ns', 'tank/ns/copy', 'tank/mine', 'backup', 'backup/tank_src', 'backup/mirror2', 'backup/live', 'backup/mine')));
// Sanoid names the snapshots it takes in one second alike. backup/mirror2 and backup/live are copies that took one more of their own since,
// as one Syncoid sends on does: mirror2 is a second, later source of what tank/data/copy holds; which of tank/live and backup/live is the copy is unclear.
$pool('marks', array("tank/data@autosnap_2026-12-01_00:00:01_hourly\t21\t30", 'tank/data/kid'.$sync('01', '09')."\t22\t31", "tank/data/kid@autosnap_2026-12-01_00:00:01_hourly\t23\t32",
	'backup/mirror2'.$sync('01')."\t41\t12", "backup/mirror2@autosnap_2026-12-02_00:00:01_daily\t51\t13", "tank/src@autosnap_2026-11-30_00:00:01_daily\t40\t20",
	'tank/src'.$sync('01')."\t41\t35", "tank/src@autosnap_2026-12-02_00:00:01_daily\t42\t60", 'tank/src/sub'.$sync('01', '05')."\t46\t36", "tank/data/copy@autosnap_2026-11-30_00:00:01_daily\t40\t70",
	'tank/data/copy'.$sync('01')."\t41\t71", 'tank/data/copy/sub'.$sync('01', '05')."\t46\t72", 'backup/tank_src'.$sync('01')."\t41\t10", 'tank/one'.$sync('02')."\t43\t80",
	'tank/data/twin'.$sync('02')."\t43\t81", 'tank/data/other'.$sync('03')."\t44\t82", 'tank/elsewhere'.$sync('03')."\t45\t83", 'tank/elsewhere'.$sync('04')."\t47\t84",
	"tank/elsewhere@autosnap_2026-12-05_00:00:01_daily\t48\t90", "tank/solo@autosnap_2026-12-01_00:00:01_daily\t49\t91", 'tank/solo/mirror'.$sync('04')."\t47\t92",
	'tank/live'.$sync('06')."\t60\t100", 'backup/live'.$sync('06')."\t60\t14", "backup/live@syncoid_offsite_2026-12-07:00:00:00-GMT08:00\t61\t15",
	'tank/far'.$sync('07')."\t71\t105", "tank/far@autosnap_2026-12-08_00:00:01_daily\t73\t106", "tank/nest@autosnap_2026-12-08_00:00:01_daily\t70\t110", 'tank/nest/copy'.$sync('07')."\t71\t111",
	"tank/nest/copy/local@autosnap_2026-12-08_00:00:01_daily\t72\t112", "tank/plain@autosnap_2026-12-09_00:00:01_daily\t90\t120", "tank/plain@autosnap_2026-12-10_00:00:01_daily\t91\t121",
	"tank/ns@autosnap_2026-12-10_00:00:01_daily\t92\t122", "tank/ns/copy@autosnap_2026-12-09_00:00:01_daily\t90\t123", "tank/mine@autosnap_zfsm_2026-12-01\t95\t124", "backup/mine@autosnap_zfsm_2026-12-01\t95\t16", "backup/mine@syncoid_mine_2026-12-11:00:00:00-GMT08:00\t97\t17"));
$base = array_merge(array("backup/mirror2\tcreation\t1650000000"), array_map(function($copy) { return $copy."\tcreation\t1700000000"; },
	array('tank/data/copy', 'tank/data/copy/sub', 'tank/data/twin', 'tank/solo/mirror', 'tank/nest/copy', 'tank/ns/copy', 'backup/tank_src', 'backup/live', 'backup/mine')));
$pool('props', $base);
$pool('holds', array());
same(array(array('backup/tank_src' => 'tank/src', 'tank/data/copy' => 'tank/src', 'tank/data/copy/sub' => 'tank/src/sub', 'tank/data/twin' => 'tank/one',
	'tank/nest/copy' => 'tank/far', 'tank/ns/copy' => 'tank/plain', 'tank/solo/mirror' => 'tank/elsewhere'), array('backup/live' => 'tank/live', 'backup/mine' => 'tank/mine', 'backup/mirror2' => 'tank/src', 'tank/live' => 'backup/live', 'tank/mine' => 'backup/mine',
	'tank/src' => 'backup/mirror2'), ''),
	array_slice(zfsmTakeOverCopiesRead(array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')), '', 30), 0, 3),
	'a copy is made later and its newest snapshot is its source\'s, or both newest are each other\'s, by Syncoid\'s or Sanoid\'s names; of two sources the first made; where those disagree, unclear');
same(array(array(array(), array(), '', array()), true, 'Which of backup/mine and tank/mine is a copy Syncoid made of the other is not clear: set the copy Read Only first'),
	array(zfsmTakeOverCopiesRead(array('backup/mine'), '@autosnap_zfsm', 30), zfsmTakeOverPreview('backup/mine', array('snap_prefix' => 'autosnap_zfsm') + $cfg)['can_proceed'],
		zfsmTakeOverPreview('backup/mine', $cfg)['error'] ?? ''), 'one paired only by ours, under a Snapshots Prefix that starts as Sanoid\'s, is not read');
$waits = array();
zfsmTakeOverCopiesRead(array('tank/a'), '', 30, function($wait) use (&$waits) { $waits[] = $wait; return array('code' => 0, 'output' => count($waits) === 1 ? "tank/a@syncoid_x\ntank/b@syncoid_x" : ''); });
same(array(30, 60), $waits, 'the guid read, of most of a server\'s snapshots, waits longer than the names read');
$line = function($name, $guid, $made, $readonly = '-', $txg = null) { return $name."\t".$guid."\t".($txg ?? $guid)."\t".$made."\t".$readonly; };
same(array(array('tank/c' => 'tank/s'), array('tank/d' => 'tank/s', 'tank/e1' => 'tank/e2', 'tank/e2' => 'tank/e1', 'tank/r' => 'tank/w', 'tank/s' => 'tank/d', 'tank/w' => 'tank/r')),
	zfsmTakeOverCopyOf(zfsmTakeOverSeen(array($line('tank/s', 1, 100, 'off'), $line('tank/s@x', 10, 100), $line('tank/c', 2, 200, 'off'), $line('tank/c@x', 10, 100), $line('tank/d', 3, 300, 'off'),
		$line('tank/d@x', 10, 100), $line('tank/d@y', 11, 300), $line('tank/e1', 4, 500, 'off'), $line('tank/e1@z', 12, 500), $line('tank/e2', 5, 500, 'off'), $line('tank/e2@z', 12, 500),
		$line('tank/r', 6, 50, 'on'), $line('tank/r@v', 13, 50), $line('tank/w', 7, 600, 'off'), $line('tank/w@v', 13, 50), $line('tank/w@u', 14, 600)))),
	'a copy of one is no unclear pair with a third; made at once is unclear; a Read Only one made first and one made later are unclear');
same(array(array('tank/h' => 'tank/g', 'tank/i' => 'tank/j'), array('tank/b' => 'tank/k', 'tank/k' => 'tank/b', 'tank/o' => 'tank/p', 'tank/p' => 'tank/o', 'tank/u' => 'tank/v', 'tank/v' => 'tank/u')),
	zfsmTakeOverCopyOf(zfsmTakeOverSeen(array($line('tank/o', 1, 100, 'on'), $line('tank/o@k', 15, 100), $line('tank/p', 2, 700, 'off'), $line('tank/p@k', 15, 100),
		$line('tank/b', 3, 900, 'on'), $line('tank/b#m', 16, 100), $line('tank/k', 4, 800, 'off'), $line('tank/k@m', 16, 100), $line('tank/k@n', 17, 800),
		$line('tank/g', 5, 100, 'off'), $line('tank/g#q', 18, 100), $line('tank/h', 6, 900, 'off'), $line('tank/h@q', 18, 100),
		$line('tank/u', 7, 100, 'on'), $line('tank/u@x', 19, 100), $line('tank/u@y', 20, 700), $line('tank/v', 8, 800, 'off'), $line('tank/v@x', 19, 100), $line('tank/v@z', 21, 800),
		$line('tank/i', 9, 300, 'on'), $line('tank/i@w', 22, 300), $line('tank/j', 10, 300, 'off'), $line('tank/j@w', 22, 300)))),
	'Read Only against the one made later is unclear, the newest agreeing with it or not; of two made at once it decides; one with only a bookmark is never the copy; a bookmark pairs a source with its copy');
same(array(array(), array('tank/a', 'tank/b')), array(zfsmTakeOverPaired(array('tank/a#autosnap_zfsm_1', 'tank/c#autosnap_zfsm_1'), array('tank/a'), '@autosnap_zfsm'),
	zfsmTakeOverPaired(array('tank/a#autosnap_1', 'tank/b@autosnap_1'), array('tank/b'), '@autosnap_zfsm')), 'a bookmark pairs by name as its snapshot would: under our Snapshots Prefix it is ours');
same(array(null, null, 'zfs list failed (exit 1)', array()), zfsmTakeOverCopiesRead(array('tank/data'), '', 30, function() { return array('code' => 1, 'output' => ''); }), 'a read that fails saying nothing still fails');
// A ZFS host's copy may have its source's name, so the copy's and the source's snapshots are told apart. A copy whose newest is not on its source
// names the newest the two share, by txg, not by name or guid, to roll back to; none when they share only a bookmark the copy has.
$copy_side = zfsmTakeOverSeen(array($line('tank/a', 1, 100, 'off'), $line('tank/a@z-older', 39, 100, '-', 31), $line('tank/a@a-newer', 32, 100), $line('tank/a@own', 33, 100),
	$line('tank/b', 2, 100, 'off'), $line('tank/b#k', 50, 100), $line('tank/b@own', 51, 100), $line('tank/c', 3, 100, 'off'), $line('tank/c@k', 50, 100)));
$source_side = zfsmTakeOverSeen(array($line('tank/a', 4, 50, 'off'), $line('tank/a@z-older', 39, 50, '-', 31), $line('tank/a@a-newer', 32, 50), $line('tank/a@later', 40, 50),
	$line('tank/s', 5, 50, 'off'), $line('tank/s@k', 50, 50)));
same(array('its newest snapshot, own, is not on tank/a, so a scheduled copy could not add to it: Cancel, roll it back to a-newer, its newest snapshot that is on tank/a too, then Take Over',
	'its newest snapshot, own, is not on tank/s, so a scheduled copy could not add to it', ''),
	array(zfsmTakeOverNotOn('tank/a', 'tank/a', $copy_side, $source_side), zfsmTakeOverNotOn('tank/b', 'tank/s', $copy_side, $source_side), zfsmTakeOverNotOn('tank/c', 'tank/s', $copy_side, $source_side)),
	'a copy named as its source is read from its own snapshots and the source\'s apart; it names the newest shared snapshot to roll back to, none when only its bookmark is shared');
// Two scripts that copied one dataset, as one here and one to another server, each remove the other's syncoid_: neither newest is on the other,
// which only a rollback of the copy mends (Read Only would only have the copy stay, sent again in full). One newest on the other: Read Only.
$pairs = zfsmTakeOverSeen(array($line('tank/p', 1, 100, 'off'), $line('tank/p@shared', 60, 100), $line('tank/p@mine', 62, 100), $line('tank/q', 2, 200, 'off'), $line('tank/q@shared', 60, 100),
	$line('tank/q@theirs', 61, 200), $line('tank/r', 3, 100, 'off'), $line('tank/r@x', 63, 100), $line('tank/t', 4, 50, 'off'), $line('tank/t@x', 63, 100), $line('tank/t@y', 64, 50)));
$rolled_words = ' is a copy Syncoid made of the other is not clear: the newest snapshot of each is not on the other, as when two scripts copied one dataset. Roll the copy back to its newest snapshot that is on the other too, then Take Over';
same(array('Which of tank/p and tank/q'.$rolled_words, 'Which of tank/r and tank/t is a copy Syncoid made of the other is not clear: set the copy Read Only first',
	'Which of tank/t and tank/r is a copy Syncoid made of the other is not clear: set the copy Read Only first', array('tank/p' => 'tank/q', 'tank/q' => 'tank/p')),
	array(zfsmTakeOverUnclear('tank/p', 'tank/q', $pairs), zfsmTakeOverUnclear('tank/r', 'tank/t', $pairs), zfsmTakeOverUnclear('tank/t', 'tank/r', $pairs), zfsmTakeOverCopyOf($pairs)[1]),
	'two whose newest snapshots are each not on the other are unclear and told to roll the copy back; one whose newest is on the other is told Read Only');
// Two made in one second: Read Only on the copy settles them (zfsmTakeOverWhich). Only the older one Read Only: the copy needs Read Only and the rollback.
$apart = zfsmTakeOverSeen(array($line('tank/f', 1, 100, 'on'), $line('tank/f@a', 70, 100), $line('tank/f@b', 71, 100), $line('tank/g', 2, 200, 'off'), $line('tank/g@a', 70, 100),
	$line('tank/g@c', 72, 200), $line('tank/h', 3, 300, 'off'), $line('tank/h@a', 73, 300), $line('tank/h@b', 74, 300), $line('tank/i', 4, 300, 'off'), $line('tank/i@a', 73, 300), $line('tank/i@c', 75, 300)));
$read_only_words = ' is a copy Syncoid made of the other is not clear: set the copy Read Only first';
$both_words = ' is a copy Syncoid made of the other is not clear: the newest snapshot of each is not on the other, as when two scripts copied one dataset. Set the copy Read Only, roll it back to its newest snapshot that is on the other too, then Take Over';
same(array(array('tank/f' => 'tank/g', 'tank/g' => 'tank/f', 'tank/h' => 'tank/i', 'tank/i' => 'tank/h'), 'Which of tank/f and tank/g'.$both_words, 'Which of tank/h and tank/i'.$read_only_words),
	array(zfsmTakeOverCopyOf($apart)[1], zfsmTakeOverUnclear('tank/f', 'tank/g', $apart), zfsmTakeOverUnclear('tank/h', 'tank/i', $apart)),
	'two whose newest snapshots are each not on the other: with the older Read Only, the copy is told Read Only and the rollback; made in one second, Read Only');
// Read Only, as no rollback can settle them: they share only a bookmark (j, l), or only the older keeps the shared snapshot (m, n).
$no_point = zfsmTakeOverSeen(array($line('tank/j', 1, 100, 'off'), $line('tank/j#k', 80, 100), $line('tank/j@j1', 81, 100), $line('tank/l', 2, 200, 'off'), $line('tank/l#k', 80, 100),
	$line('tank/l@l1', 82, 200), $line('tank/m', 3, 100, 'off'), $line('tank/m@k', 83, 100), $line('tank/m@m1', 84, 100), $line('tank/n', 4, 200, 'off'), $line('tank/n#k', 83, 100), $line('tank/n@n1', 85, 200)));
same(array(array('tank/j' => 'tank/l', 'tank/l' => 'tank/j', 'tank/m' => 'tank/n', 'tank/n' => 'tank/m'), 'Which of tank/j and tank/l'.$read_only_words, 'Which of tank/m and tank/n'.$read_only_words),
	array(zfsmTakeOverCopyOf($no_point)[1], zfsmTakeOverUnclear('tank/j', 'tank/l', $no_point), zfsmTakeOverUnclear('tank/m', 'tank/n', $no_point)),
	'two that a rollback of the later can\'t settle, as it keeps no snapshot the other has, are told Read Only, not to roll back');
// As each message says, done to the copy: rolled back (q), Read Only and rolled back (g), Read Only (i). Take Over then tells which is the copy.
same(array(array('tank/g' => 'tank/f', 'tank/i' => 'tank/h', 'tank/q' => 'tank/p'), array()), zfsmTakeOverCopyOf(zfsmTakeOverSeen(array($line('tank/p', 1, 100, 'off'), $line('tank/p@shared', 60, 100), $line('tank/p@mine', 62, 100),
	$line('tank/q', 2, 200, 'off'), $line('tank/q@shared', 60, 100), $line('tank/f', 3, 100, 'on'), $line('tank/f@a', 70, 100), $line('tank/f@b', 71, 100), $line('tank/g', 4, 200, 'on'), $line('tank/g@a', 70, 100),
	$line('tank/h', 5, 300, 'off'), $line('tank/h@a', 73, 300), $line('tank/h@b', 74, 300), $line('tank/i', 6, 300, 'on'), $line('tank/i@a', 73, 300), $line('tank/i@c', 75, 300)))),
	'each copy, once its message is done, is told apart from its source');
$two = array($read('pool/datasets'), $read('pool/marks'));
$pool('datasets', array_merge($two[0], array("tank/two\tfilesystem", "backup/two\tfilesystem")));
$pool('marks', array_merge($two[1], array("tank/two@autosnap_2026-12-12_00:00:01_daily\t130\t130", "tank/two@syncoid_offsite_2026-12-13:00:00:00-GMT08:00\t132\t131",
	"backup/two@autosnap_2026-12-12_00:00:01_daily\t130\t18", "backup/two@syncoid_tower_2026-12-12:00:00:00-GMT08:00\t131\t19")));
$pool('props', array_merge($base, array("backup/two\tcreation\t1700000000")));
same('Which of tank/two and backup/two'.$rolled_words, zfsmTakeOverPreview('tank/two', $cfg)['error'] ?? '', 'Take Over of a dataset two scripts copied says to roll the copy back, not to set it Read Only');
$pool('datasets', $two[0]);
$pool('marks', $two[1]);
$pool('props', $base);
@unlink($work.'/calls.log');
same(array('can_proceed' => true, 'again' => false, 'below' => 'tank/data/kid, tank/data/other', 'datasets' => array('tank/data', 'tank/data/kid', 'tank/data/other'), 'marks' => array('tank/data', 'tank/data/kid', 'tank/data/other'),
	'read_only' => 'tank/data/copy (a copy of tank/src), tank/data/copy/sub (a copy of tank/src/sub), tank/data/twin (a copy of tank/one)', 'copies' => array('tank/data/copy', 'tank/data/copy/sub', 'tank/data/twin'),
	'keep' => 'Their 4 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: snapshot schedules (tank/data, tank/data/kid, tank/data/other). No snapshot schedule takes tank/data, tank/data/kid, tank/data/other yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'.$marked,
	'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array()),
	$reviewed('tank/data'), 'the review sets the copies below it Read Only, and takes the rest, whose snapshots alone join Keep, not the copies\'');
same(array('list -H -p -o name,guid,createtxg,creation,readonly -t filesystem,volume,snapshot,bookmark -d 1 backup/mirror2 backup/tank_src tank/data tank/data/copy tank/data/copy/sub tank/data/kid tank/data/other tank/data/twin tank/elsewhere tank/one tank/src tank/src/sub'),
	array_values(preg_grep('/name,guid,createtxg,creation/', $read('calls.log'))), 'their guids are read for those alone that share a Sanoid or Syncoid snapshot\'s name with one at or below it');
same(array('backup/tank_src is a copy Syncoid made of tank/src: take over tank/src instead', 'Which of tank/live and backup/live is a copy Syncoid made of the other is not clear: set the copy Read Only first',
	'tank/nest/copy/local is below tank/nest/copy, a copy Syncoid made of tank/far, but is no copy itself: move it out first, as Take Over sets tank/nest/copy Read Only'),
	array_map(function($zdataset) use ($cfg) { return zfsmTakeOverPreview($zdataset, $cfg)['error'] ?? ''; }, array('backup/tank_src', 'tank/live', 'tank/nest')),
	'a copy itself is refused naming its source, one unclear refused, and so is a copy below it over a dataset that is no copy');
$pool('props', array_merge($base, array("backup/live\treadonly\ton", "tank/nest/copy\treadonly\ton")));
same(array(true, true), array(zfsmTakeOverPreview('tank/live', $cfg)['can_proceed'], zfsmTakeOverPreview('tank/nest', $cfg)['can_proceed']),
	'once the copy is Read Only it is clear, and what is below one already Read Only is no refusal');
$pool('props', array_merge($base, array("tank/one\treadonly\ton")));
$own_read_only = zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? '';
$pool('props', array_merge($base, array("tank/one\treadonly\ton", "tank/data/twin\treadonly\ton")));
same(array('Which of tank/data/twin and tank/one is a copy Syncoid made of the other is not clear: set the copy Read Only first', true, array('tank/data/twin' => 'tank/one')),
	array($own_read_only, zfsmTakeOverPreview('tank/data', $cfg)['can_proceed'], zfsmTakeOverCopiesRead(array('tank/data/twin'), '', 30)[0]),
	'a source its owner set Read Only is no copy of its later copy: unclear until the copy is Read Only too, then the copy');
$pool('props', $base);
$keep_one = function($zdataset) { return 'Their 1 Sanoid or Syncoid snapshot joins the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes it as it ages past its rules: snapshot schedules ('.$zdataset.'). No snapshot schedule takes '.$zdataset.' yet, so it stays until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'; };
same(array('can_proceed' => true, 'again' => false, 'below' => '', 'datasets' => array('tank/nest/copy/local'), 'marks' => array('tank/nest/copy/local'), 'read_only' => '', 'copies' => array(), 'keep' => $keep_one('tank/nest/copy/local'), 'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array()), $reviewed('tank/nest/copy/local'),
	'one inside a copy, taken over alone, is not refused for it, and its one snapshot is said as one');
$unread = function($how, $fail) use ($cfg) { putenv($how.'='.$fail); $error = zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? ''; putenv($how); return $error; };
$whether = 'Whether Syncoid made copies on this server could not be read: ';
same(array($whether.'cannot iterate filesystems: Input/output error', $whether."cannot open 'tank/one': Input/output error", $whether."cannot open 'tank/elsewhere': Input/output error"),
	array($unread('ZFSM_TEST_GUIDS_FAIL', '1'), $unread('ZFSM_TEST_GUIDS_FAIL', 'tank/one'), $unread('ZFSM_TEST_COVER_FAIL', 'tank/elsewhere')),
	'a guid read that fails refuses it, one past a dataset it can\'t list at exit 0 too, and a names read failing outside it');
$readonly = function($zdataset) use ($read) { return array_values(preg_grep('/^'.preg_quote($zdataset, '/')."\treadonly\t/", $read('pool/props'))); };
$fail = function($fail) use ($take, $pool, $base) { $pool('props', $base); putenv('ZFSM_TEST_SET_FAIL='.$fail); $failed = $take('tank/data'); putenv('ZFSM_TEST_SET_FAIL'); return $failed['error']; };
$denied = function($zdataset) { return "cannot set property for '".$zdataset."': permission denied"; };
same(array('tank/data could not be taken over: tank/data/copy could not be set Read Only: '.$denied('tank/data/copy'), null, array(),
	'tank/data could not be taken over: tank/data/copy/sub could not be set Read Only: '.$denied('tank/data/copy/sub').'. Set Read Only already: \'tank/data/copy\'',
	'tank/data could not all be taken over: '.$denied('tank/data').'. Set Read Only already: \'tank/data/copy\', \'tank/data/copy/sub\', \'tank/data/twin\'', 1),
	array($fail('tank/data/copy'), $mark('tank/data'), array_slice($readonly('tank/data/copy'), 1), $fail('tank/data/copy/sub'), $fail('tank/data'),
		preg_match("/ error \\[\\d+\\] tank\\/data could not be taken over: tank\\/data\\/copy\\/sub could not be set Read Only: .*\\. Set Read Only already: \\?tank\\/data\\/copy\\?\n/", $log())),
	'a copy zfs won\'t set Read Only stops it before the mark; the copies set already, and a mark that fails after them, are said and logged');
$pool('props', $base);
@unlink($work.'/calls.log');
same(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 2 dataset(s) below it; 3 copies below it set Read Only; 4 of their snapshots join Keep', 'error' => ''), $take('tank/data'), 'Take Over says it set the copies Read Only');
$sets = array_values(preg_grep('/^set /', $read('calls.log')));
same(array(array('set zfs.master:schedule=snapshots tank/data@autosnap_2026-12-01_00:00:01_hourly', 'set zfs.master:schedule=snapshots tank/data/kid@autosnap_2026-12-01_00:00:01_hourly tank/data/kid'.$sync('01', '09'),
	'set zfs.master:schedule=snapshots tank/data/other'.$sync('03'), 'set readonly=on tank/data/copy', 'set readonly=on tank/data/copy/sub', 'set readonly=on tank/data/twin'), 1, 1),
	array(array_slice($sets, 0, 6), preg_match('/^set zfs\.master:takeover=[0-9]+ tank\/data tank\/data\/kid tank\/data\/other$/D', $sets[6] ?? ''),
		preg_match("/ notice \\[\\d+\\] tank\\/data taken over from Sanoid and Syncoid, with 2 dataset\\(s\\) below it; 3 copies below it set Read Only; 4 of their snapshots join Keep\n/", $log())),
	'their snapshots are tagged first, one set for each dataset, none of the copies\', then the copies set Read Only, then the rest get the mark, and it is logged');
same(array(array('read-only', false), array('read-only', false), array('read-only', false), array(null, false), array(null, false)),
	array($dialog('tank/data/copy'), $dialog('tank/data/copy/sub'), $dialog('tank/data/twin'), $dialog('tank/data/kid'), $dialog('tank/data')), 'runs then skip the copies as Read Only, and take the rest');
same(array('can_proceed' => true, 'again' => false, 'below' => '', 'datasets' => array('tank/ns'), 'marks' => array('tank/ns'), 'read_only' => 'tank/ns/copy (a copy of tank/plain)', 'copies' => array('tank/ns/copy'), 'keep' => $keep_one('tank/ns'), 'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array()),
	$reviewed('tank/ns'), 'a copy Syncoid sent with no snapshot of its own (--no-sync-snap) is found by Sanoid\'s names');
$pool('props', array_merge($base, array("tank/solo/mirror\tmountpoint\tlegacy", "tank/solo/mirror\tmounted\tyes")));
$solo = zfsmTakeOverPreview('tank/solo', $cfg)['plan'];
@unlink($work.'/calls.log');
same(array(array('said' => 'tank/solo taken over from Sanoid and Syncoid; 1 copy below it set Read Only; 1 of their snapshots joins Keep', 'error' => ''), array("tank/solo/mirror\treadonly\ton"), array('read-only', false)),
	array(zfsmTakeOver('tank/solo', $solo, $cfg), $readonly('tank/solo/mirror'), $dialog('tank/solo/mirror')), 'one copy is said as one, and one mounted legacy, which runs skip for now, is set Read Only too');
same(array('list -H -p -o name,guid,createtxg,creation,readonly -t filesystem,volume,snapshot,bookmark -d 1 tank/elsewhere tank/solo/mirror'), array_values(preg_grep('/name,guid,createtxg,creation/', $read('calls.log'))),
	'one whose snapshot names no other dataset shares is not read for guids');
// Syncoid --no-sync-snap --create-bookmark: the source keeps only the bookmark once Sanoid prunes the snapshot its copy holds.
file_put_contents($work.'/pool/datasets', "tank/bm\tfilesystem\ntank/kept\tfilesystem\ntank/kept/copy\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/bm#autosnap_2026-12-12_00:00:01_daily\t130\t125\ntank/kept/copy@autosnap_2026-12-12_00:00:01_daily\t130\t126\n"
	."tank/kept@autosnap_2026-12-13_00:00:01_daily\t131\t127\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/kept/copy\tcreation\t1700000000\n", FILE_APPEND);
same(array('can_proceed' => true, 'again' => false, 'below' => '', 'datasets' => array('tank/kept'), 'marks' => array('tank/kept'), 'read_only' => 'tank/kept/copy (a copy of tank/bm)', 'copies' => array('tank/kept/copy'), 'keep' => $keep_one('tank/kept'), 'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array()),
	$reviewed('tank/kept'), 'a copy whose source keeps only the bookmark Syncoid made of their snapshot is found: the review sets it Read Only, not taken over');

// Take Over moves the copies Syncoid made (include/ZFSMScheduleTakeOverMoves.php) to where the scheduled copies of their sources go.
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$c = 'backup/zfs_backups/tank_data';
$snap = 'syncoid_nas_2026-12-03:00:00:00-GMT08:00';
$snap_02 = 'syncoid_nas_2026-12-02:00:00:00-GMT08:00';
// What a copy that stays as its newest snapshot is not on $source says to do: roll it back to $snap, the newest the two share.
$roll_to = function($source) use ($snap) { return ': Cancel, roll it back to '.$snap.', its newest snapshot that is on '.$source.' too, then Take Over'; };
// tank/data and its child, with their copies under the script's layout (pool/parent/<pool>_<dataset>), mounted, as Syncoid leaves them; with
// $others an older copy and one in another pool.
$moving = function($extra = array(), $props = array(), $marks = array(), $others = false) use ($pool, $sync, $c) {
	$pool('datasets', array_map(function($name) { return $name."\tfilesystem"; }, array_merge(array('tank', 'tank/data', 'tank/data/kid', 'backup', 'backup/zfs_backups', $c, $c.'/kid', 'backup/old_data', 'usb', 'usb/tank_data'), $extra)));
	$pool('marks', array_merge(array("tank/data@autosnap_2026-12-01_00:00:01_daily\t101\t10", 'tank/data'.$sync('02')."\t102\t20", 'tank/data'.$sync('03')."\t103\t30", 'tank/data/kid'.$sync('03')."\t203\t31",
		$c."@autosnap_2026-12-01_00:00:01_daily\t101\t5", $c.$sync('03')."\t103\t6", $c.'/kid'.$sync('03')."\t203\t7"),
		$others ? array('backup/old_data'.$sync('02')."\t102\t3", 'usb/tank_data'.$sync('03')."\t103\t4") : array(), $marks));
	$pool('props', array_merge(array($c."\tcreation\t1700000000", $c."/kid\tcreation\t1700000000", "backup/old_data\tcreation\t1700000000", "usb/tank_data\tcreation\t1700000100",
		$c."\tmounted\tyes", $c."/kid\tmounted\tyes"), $props));
	$pool('holds', array());
};
$copies_job = array('id' => '0a0a0a0a', 'dataset' => 'tank/data', 'dest' => 'backup/', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$jobs = function($jobs) use ($root) { file_put_contents($root.'/boot/config/plugins/zfs.master/schedules.json', is_string($jobs) ? $jobs : json_encode($jobs)); };
$review = function() use ($cfg) { return array_intersect_key(zfsmTakeOverPreview('tank/data', $cfg), array('error' => 0, 'moves' => 0, 'stays' => 0, 'moving' => 0)); };
$moving(array(), array(), array(), true);
$jobs(array());
$kid = '; '.$c.'/kid: below '.$c.', which stays';
$unset = 'backup/old_data (a copy of tank/data), '.$c.' (a copy of tank/data), usb/tank_data (a copy of tank/data)';
same(array(array('moves' => '', 'stays' => '', 'moving' => array()), $unset), array($review(), zfsmTakeOverPreview('tank/data', $cfg)['unset']),
	'with no scheduled copies here, each copy of one it takes is named as one that would stay for want of Replication; the copy below one goes unnamed');
// As the review asks: Replication set in the dialog on tank/data, which only theirs leave out, is saved, and gives its copies a place.
mkdir($root.'/usr/local/sbin', 0700, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#/bin/bash\n");
$dialog_part = function($every, $under = '') { return array('every' => $every, 'time' => '', 'days' => '', 'keep' => 0, 'note' => '', 'copy_keeps' => null, 'under' => $under, 'server' => ''); };
$replication = zfsmScheduleDialogSave('tank/data', $dialog_part('default'), $dialog_part('hourly', 'backup'), $cfg);
same(array(true, '', 1, $c.' to backup/tank/data'), array($replication['saved'], $replication['why'], preg_match('/\. Saved: a copy of each of 0 dataset\(s\) \(tank\/data and below\) under backup every hour at :[0-9]{2}; .*\. '
	.'Runs skip tank\/data until you take it over\. Open its Schedules again and press Take Over$/D', $replication['said']), $review()['moves']),
	'Replication saved on one only theirs leave out says runs skip it until Take Over ('.$replication['said'].'), and the review then moves its copy there');
// A run before Take Over: one below it that theirs don't leave out waits for its copy, so no dataset takes the place the copy moves to (the level above it may be made).
$pool('datasets', array_merge($read('pool/datasets'), array("tank/data/new\tfilesystem")));
$backup_tank = function() use ($read) { $names = array_values(preg_grep('~^backup/tank(/|\t)~', $read('pool/datasets'))); sort($names, SORT_STRING); return $names; };
$saved = zfsmScheduleRead()['valid'];
$own = current(array_filter($saved, function($job) { return ($job['dataset'] ?? '') === 'tank/data' && ($job['dest'] ?? '') === 'backup/'; }));
$early = zfsmScheduleCopiesMade($own, $saved, $cfg, time(), 30);
same(array(1, array("backup/tank\tfilesystem"), $c.' to backup/tank/data'), array(preg_match('/\. Not copied yet, because the copy of the dataset above each is missing \(tank\/data\/new\)/', $early[0]), $backup_tank(), $review()['moves']),
	'a run before Take Over leaves one below it waiting ('.$early[0].'), so the review still moves the copy there');
// Then Take Over moves the copy under the level the run made, and the next run sends the copy only the changes and the one that waited in full.
$taken = $take('tank/data');
@unlink($work.'/calls.log');
$after = zfsmScheduleCopiesMade($own, zfsmScheduleRead()['valid'], $cfg, time(), 30);
$sends = array_values(preg_grep('/^send (?!.*-n )/', $read('calls.log')));
$holder = preg_grep("~^backup/tank\tzfs\.master:holder\ton$~", $read('pool/props'));
same(array('', 1, array("backup/tank\tfilesystem", "backup/tank/data\tfilesystem", "backup/tank/data/kid\tfilesystem", "backup/tank/data/new\tfilesystem"), false, 1, 1),
	array($taken['error'], count($holder), $backup_tank(), $after[1], count(preg_grep('/ -i '.preg_quote('tank/data@'.$snap, '/').' tank\/data@/', $sends)), count(preg_grep('~^send (?:(?! -i ).)* tank/data/new@~', $sends))),
	'Take Over then moves the copy under the level the run made to hold it, and the next run sends it the changes and the one that waited in full ('.$after[0].')');
// Set to send the newest, a run doesn't wait: it copies all in full before Take Over. Syncoid's copy then stays, said, and the next run sends its own copy the changes.
$moving(array(), array(), array(), true);
$newest = array('sends' => 'newest') + $copies_job;
$jobs(array($newest));
$early = zfsmScheduleCopiesMade($newest, zfsmScheduleRead()['valid'], $cfg, time(), 30);
$stays = $review();
$taken = $take('tank/data');
$pool('marks', array_merge($read('pool/marks'), array("tank/data@later\t140\t90")));
@unlink($work.'/calls.log');
$after = zfsmScheduleCopiesMade($newest, zfsmScheduleRead()['valid'], $cfg, time(), 30);
$sent = array_values(preg_grep('/^send (?!.*-n )/', $read('calls.log')));
same(array(false, array("backup/tank\tfilesystem", "backup/tank/data\tfilesystem", "backup/tank/data/kid\tfilesystem"), 'backup/tank/data (there already)', 1, '', false, 1, 1),
	array($early[1], $backup_tank(), $stays['moves'], substr_count($stays['stays'], $c.': backup/tank/data already exists'), $taken['error'], $after[1], count($sent), count(preg_grep('/ -i \S+ tank\/data@later$/', $sent))),
	'a run of the newest copies before Take Over; Syncoid\'s copy stays ('.$stays['stays'].'), and the next run sends the changes ('.$after[0].')');
// One a schedule above covers is copied around it, as before: a dataset holds the copy below it.
$moving(array('tank/data/new'), array(), array(), true);
$jobs(array(array('id' => '0c0c0c0c', 'dataset' => 'tank') + $copies_job));
$saved = zfsmScheduleRead()['valid'];
$around = zfsmScheduleCopiesMade($saved['0c0c0c0c'], $saved, $cfg, time(), 30);
same(array(0, array("backup/tank\tfilesystem", "backup/tank/data\tfilesystem", "backup/tank/data/new\tfilesystem")), array(preg_match('/Not copied yet/', $around[0]), $backup_tank()),
	'one covered by a schedule above is copied around, a dataset made to hold the copy below it ('.$around[0].')');
// One whose own schedule waits on more than Take Over, as one set Read Only since, with one below it set back, is copied around: Take Over would not lift it.
$moving(array('tank/data/new'), array("tank/data\treadonly\ton", "tank/data/new\treadonly\toff"), array(), true);
$jobs(array($copies_job));
$saved = zfsmScheduleRead()['valid'];
$read_only = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
same(array(0, array("backup/tank\tfilesystem", "backup/tank/data\tfilesystem", "backup/tank/data/new\tfilesystem")), array(preg_match('/Not copied yet/', $read_only[0]), $backup_tank()),
	'one with its own schedule that Read Only leaves out too is copied around, not waited for ('.$read_only[0].')');
$moving(array(), array(), array(), true);
$jobs(array($copies_job));
same(array('moves' => $c.' to backup/tank/data', 'stays' => 'backup/old_data: '.$c.', a newer copy of tank/data, moves instead; usb/tank_data: tank/data\'s copies go into pool backup, and a copy can\'t move to another pool',
	'moving' => array('' => array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), array($c => '103', $c.'/kid' => '203'), array(), false)))), $review(),
	'the newest copy moves to where its scheduled copies go, the copy below it with it; an older one, and one in another pool, stay');
$moving(array('backup/twin_data'), array("backup/twin_data\tcreation\t1700000100"), array('backup/twin_data'.$sync('03')."\t103\t9"));
same(array('moves' => 'backup/twin_data to backup/tank/data', 'stays' => $c.': backup/twin_data, a copy of tank/data as new, moves instead'.$kid,
	'moving' => array('' => array('backup/twin_data' => array('tank/data', 'backup/tank/data', 'backup/', array(), array('backup/twin_data' => '103'), array(), false)))),
	$review(), 'of two as new, the first by name moves');
// As $moving, tank/data's snapshot 103 gone but a bookmark of it kept, as Syncoid's --create-bookmark leaves one; the review.
$bookmarked = function($props, $marks = array(), $extra = array()) use ($moving, $pool, $read, $sync, $review) {
	$moving($extra, $props, $marks);
	$pool('marks', array_merge(array_values(array_diff($read('pool/marks'), array('tank/data'.$sync('03')."\t103\t30"))), array('tank/data#'.substr($sync('03'), 1)."\t103\t30")));
	return $review();
};
$plain = array('moves' => $c.' to backup/tank/data', 'stays' => '', 'moving' => array('' => array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), array($c => '103', $c.'/kid' => '203'), array(), false))));
same(array($plain, $plain, array('moves' => $plain['moves'], 'stays' => 'backup/old_data: '.$c.', a newer copy of tank/data, moves instead', 'moving' => $plain['moving']),
	array('moves' => 'backup/twin_data to backup/tank/data', 'stays' => $c.': backup/twin_data, a copy of tank/data as new, moves instead'.$kid,
		'moving' => array('' => array('backup/twin_data' => array('tank/data', 'backup/tank/data', 'backup/', array(), array('backup/twin_data' => '103'), array(), false))))),
	array($bookmarked(array()), $bookmarked(array($c."\treadonly\ton")), $bookmarked(array(), array('backup/old_data'.$sync('02')."\t102\t3")),
		$bookmarked(array("backup/twin_data\tcreation\t1700000100"), array("backup/twin_data@autosnap_2026-12-01_00:00:01_daily\t101\t8", 'backup/twin_data'.$sync('03')."\t103\t9"), array('backup/twin_data'))),
	'a copy whose newest snapshot is on its source only as a bookmark, Read Only or not, is a copy that moves and ranks by it, as a scheduled copy adds to it from there');
$moving(array(), array(), array($c."#offsite\t105\t8"));
same($plain, $review(), 'a bookmark of the copy\'s own, newer than its snapshots, is not taken for its newest');
$place = function($job, $source = 'tank/data', $server = '') use ($cfg) {
	return zfsmTakeOverMovePlace($source, array('off', '/mnt/'.$source, true), $job === null ? array() : array($job), zfsmNewSnapshotName($cfg, 1800000000), $server);
};
same(array(null, null, null, null, null, array('backup/tank/data', 'backup/'), array('usb/tank/data', 'usb/')),
	array($place(null), $place(array('every' => 'none', 'dest' => '/') + $copies_job), $place(array('dest' => 'tank/backup/') + $copies_job),
		$place(array('dataset' => '') + $copies_job, 'tank'), $place(array('dataset' => '', 'leave_out' => array('data')) + $copies_job), $place($copies_job), $place(array('dest' => 'usb/') + $copies_job)),
	'none go here: no schedule, None, Copy Under in its own pool, a pool\'s own dataset under the default, one the default leaves out; else where, in its pool or not');
same(array('the scheduled copies of tank/data go to server nas, and a copy can\'t move to another server', array('backup/tank/data', 'backup/'),
	'the scheduled copies of tank/data go to this server, and a copy can\'t move to another server', 'the scheduled copies of tank/data go to server nas, and a copy can\'t move to another server'),
	array($place(array('server' => 'nas') + $copies_job), $place(array('server' => 'box') + $copies_job, 'tank/data', 'box'), $place($copies_job, 'tank/data', 'box'), $place(array('server' => 'nas') + $copies_job, 'tank/data', 'box')),
	'a copy goes where its scheduled copies go on its own server, and stays, saying where they go, when they go to another');
$jobs(array(array('server' => 'nas') + $copies_job));
same(array('moves' => '', 'stays' => $c.': the scheduled copies of tank/data go to server nas, and a copy can\'t move to another server'.$kid, 'moving' => array()), $review(),
	'with Copy Under on another server, the review says the copy here stays because its scheduled copies go there, not that Replication is unset');
$jobs(array($copies_job));
$moving();
$pool('datasets', array_merge($read('pool/datasets'), array("backup/vol\tvolume")));
$under = function($dest, $env = '') use ($jobs, $copies_job, $review) {
	$jobs(array(array('dest' => $dest) + $copies_job));
	if ($env !== '') putenv($env);
	$seen = $review();
	if ($env !== '') putenv(strstr($env, '=', true));
	return $seen['stays'] ?? $seen['error'];
};
same(array($c.": the scheduled copies of 'tank/data' go under 'backup/gone', which does not exist: Cancel, set Copy Under in Replication again, then Take Over".$kid,
	$c.": the scheduled copies of 'tank/data' go under 'backup/vol', a volume, which holds no datasets".$kid,
	$c.": whether 'backup', where the scheduled copies of 'tank/data' go, is there could not be read: cannot open 'backup': Input/output error".$kid),
	array($under('backup/gone/'), $under('backup/vol/'), $under('backup/', 'ZFSM_TEST_LIST_FAIL=backup')),
	'a copy stays where its Copy Under is gone, a volume, or not read, as zfs rename needs it there');
$jobs(array($copies_job));
$stays = function($extra = array(), $props = array(), $marks = array(), $env = '') use ($moving, $cfg) {
	$moving($extra, $props, $marks);
	if ($env !== '') putenv($env);
	$preview = zfsmTakeOverPreview('tank/data', $cfg);
	if ($env !== '') putenv(strstr($env, '=', true));
	return $preview['stays'] ?? $preview['error'];
};
$repeat = array('id' => '1a2b3c4d', 'dataset' => 'tank/data', 'dest' => $c, 'server' => '', 'every' => 'hourly') + zfsmScheduleAt('hourly', '', '') + array('keep' => 0);
$stayed = array($stays(array('backup/tank', 'backup/tank/data')), $stays(array(), array(), array(), 'ZFSM_TEST_LIST_FAIL=backup/tank/data'),
	$stays(array(), array($c."\treadonly\ton"), array($c.$sync('04')."\t104\t8")), $stays(array($c.'/mine')),
	$stays(array(), array($c."\tencryption\taes-256-gcm", $c."\tencryptionroot\tbackup/zfs_backups")), $stays(array(), array(), array(), 'ZFSM_TEST_STATE_FAIL='.$c.'/kid'),
	$stays(array(), array($c."\tencryption\taes-256-gcm", $c."\tencryptionroot\t".$c)));
$jobs(array($copies_job, $repeat));
$stayed[] = $stays();
$jobs(array($copies_job, array('dest' => 'backup/tank/data') + $repeat));
$stayed[] = $stays();
foreach (array($c, $c.'/kid') as $own) {
	$jobs(array($copies_job, array('dataset' => $own, 'dest' => 'usb/offsite') + $repeat));
	$stayed[] = $stays();
}
$jobs(array($copies_job));
same(array($c.': backup/tank/data already exists'.$kid, $c.': whether it can move could not be read: backup/tank/data could not be read'.$kid,
	$c.': its newest snapshot, syncoid_nas_2026-12-04:00:00:00-GMT08:00, is not on tank/data, so a scheduled copy could not add to it'.$roll_to('tank/data').$kid,
	$c.': '.$c.'/mine is below it but is no copy Syncoid made of tank/data/mine: move it out first'.$kid,
	$c.": it uses the key of 'backup/zfs_backups', and 'backup/tank/data' is not below 'backup/zfs_backups'".$kid, $c.": whether it can move could not be read: cannot open '".$c."/kid': Input/output error".$kid, '',
	$c.': a schedule sends copies into it (the copy to '.$c.')'.$kid, '', $c.': a schedule is set for it or one below it (the copy to usb/offsite)'.$kid,
	$c.': a schedule is set for it or one below it (the copy to usb/offsite)'.$kid), $stayed,
	'a copy stays when a dataset is where it would go or that can\'t be read, its newest snapshot is not its source\'s, one below it is no copy, zfs would not move it from its key, it can\'t be read, or a schedule sends into it or is set for it or one below it; one with its own key moves, and so does one whose source has a repeat of its own to where it goes');
// One written to since its newest snapshot, or with one below it that was, as Syncoid's first copy of one below it can leave it, moves: the review names each it
// rolls back, how much changed, and the move carries each with its newest snapshot.
$rolls = function($props) use ($moving, $cfg, $c) {
	$moving(array(), $props);
	$preview = zfsmTakeOverPreview('tank/data', $cfg);
	return array($preview['moves'] ?? $preview['error'], $preview['rollbacks'] ?? null, $preview['moving'][''][$c][5] ?? null);
};
same(array(array($c.' to backup/tank/data', $c.' (4 KiB)', array($c => array(4096, $snap))), array($c.' to backup/tank/data', $c.'/kid (1.5 KiB)', array($c.'/kid' => array(1536, $snap))),
	array($c.' to backup/tank/data', $c.' (4 KiB), '.$c.'/kid (1.5 KiB)', array($c => array(4096, $snap), $c.'/kid' => array(1536, $snap))), array($c.' to backup/tank/data', '', array())),
	array($rolls(array($c."\twritten\t4096")), $rolls(array($c."/kid\twritten\t1536")), $rolls(array($c."\twritten\t4096", $c."/kid\twritten\t1536")), $rolls(array())),
	'a copy that changed since its newest snapshot, or one below it, moves, the review naming each it rolls back with how much; none when none changed');
$odd = $stays(array($c.'/odd'), array($c."/odd\tcreation\t1700000000"), array($c.'/odd'.$sync('03')."\t203\t8"));
$self = $stays(array('backup/tank'), array("backup/tank\tcreation\t1700000100"), array('backup/tank'.$sync('03')."\t103\t9"));
$inside = $stays(array('backup/tank', 'tank/other'), array("backup/tank\tcreation\t1700000100"), array('tank/other'.$sync('03')."\t503\t33", 'backup/tank'.$sync('03')."\t503\t9"));
same(array($c.': '.$c.'/odd is below it but is no copy Syncoid made of tank/data/odd: move it out first'.$kid.'; '.$c.'/odd: below '.$c.', which stays',
	'backup/tank: backup/tank/data would be below it, and zfs can\'t move a dataset below itself; '.$c.': backup/tank/data would be inside backup/tank, a copy Syncoid made of tank/data'.$kid,
	$c.': backup/tank/data would be inside backup/tank, a copy Syncoid made of tank/other'.$kid), array($odd, $self, $inside),
	'a copy below it of another dataset below its source stays, as does one whose place would be below itself or inside another copy');
$enc = array($c."\tencryption\taes-256-gcm", $c."\tencryptionroot\tbackup");
$own = array("backup/tank\tencryption\taes-256-gcm");
$keys = array($stays(array('backup/tank'), array_merge($enc, $own)), $stays(array('backup/tank'), $enc),
	$stays(array('backup/tank'), array_merge($enc, array("backup/tank\tencryption\taes-256-gcm", "backup/tank\tencryptionroot\tbackup"))), $stays(array(), $enc),
	$stays(array('backup/tank'), $enc, array(), 'ZFSM_TEST_PROP_FAIL=backup/tank encryptionroot'), $stays(array('backup/tank'), $enc, array(), 'ZFSM_TEST_LIST_FAIL=backup/tank'));
$jobs(array(array('dest' => 'backup/enc/') + $copies_job));
$keys[] = $stays(array('backup/enc'), array_merge($enc, array("backup/enc\tencryption\taes-256-gcm")));
$jobs(array($copies_job));
same(array($c.": it uses the key of 'backup', and 'backup/tank', above where it would go, uses the key of 'backup/tank'".$kid,
	$c.": it uses the key of 'backup', and 'backup/tank', above where it would go, uses no key".$kid, '', '',
	$c.": whether it can move could not be read: the key of 'backup/tank' could not be read: cannot get property for 'backup/tank': Input/output error".$kid,
	$c.": whether it can move could not be read: 'backup/tank' could not be read".$kid,
	$c.": it uses the key of 'backup', and 'backup/enc', above where it would go, uses the key of 'backup/enc'".$kid), $keys,
	'one using the key of a dataset above it stays where the nearest dataset there above its place uses another key or none, as zfs won\'t move it there, Copy Under\'s own included; it moves under that same key');
$legacy = array($stays(array(), array($c."/kid\tmountpoint\tlegacy")), $stays(array(), array($c."\tmountpoint\tlegacy")),
	$stays(array(), array($c."\tmountpoint\tlegacy", $c."\tmounted\tno", $c."/kid\tmounted\tno")));
same(array($c.': '.$c.'/kid below it is mounted at a legacy mountpoint, which zfs won\'t unmount: unmount it with umount first'.$kid,
	$c.': it is mounted at a legacy mountpoint, which zfs won\'t unmount: unmount it with umount first'.$kid, ''), $legacy,
	'one mounted at a legacy mountpoint, below the copy or the copy itself, stays, as zfs unmount refuses it; one at a legacy mountpoint not mounted moves');
$along = function($extra = array(), $props = array(), $marks = array()) use ($moving, $cfg) {
	$moving($extra, $props, $marks);
	$preview = zfsmTakeOverPreview('tank/data', $cfg);
	return $preview['error'] ?? array_intersect_key($preview, array('moves' => 0, 'stays' => 0, 'along' => 0));
};
$alongs = array($along(array('backup/a'), array("backup/a\tcreation\t1700000100"), array('backup/a'.$sync('03')."\t203\t9")),
	$along(array(), array($c."/kid\treadonly\ton"), array($c.'/kid'.$sync('04')."\t204\t9")));
$jobs(array($copies_job, array('id' => '0c0c0c0c', 'dataset' => 'tank/data/kid', 'dest' => 'backup/elsewhere/') + $copies_job));
$alongs[] = $along();
$jobs(array($copies_job, array('id' => '0c0c0c0c', 'dataset' => 'tank/data/kid', 'dest' => 'usb/') + $copies_job));
$alongs[] = $along();
$jobs(array($copies_job));
$alongs[] = $along(array('backup/a', 'backup/a/x', 'tank/data/kid/x'), array("backup/a\tcreation\t1700000100", "backup/a/x\tcreation\t1700000100"),
	array('backup/a'.$sync('03')."\t203\t9", 'tank/data/kid/x'.$sync('03')."\t403\t34", 'backup/a/x'.$sync('03')."\t403\t9"));
same(array(array('moves' => $c.' to backup/tank/data', 'stays' => 'backup/a: '.$c.'/kid, below '.$c.', moves there with it', 'along' => $c.'/kid'),
	array('moves' => $c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid: its newest snapshot, syncoid_nas_2026-12-04:00:00:00-GMT08:00, is not on tank/data/kid, so a scheduled copy could not add to it'.$roll_to('tank/data/kid')),
	array('moves' => $c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid: the scheduled copies of tank/data/kid go to backup/elsewhere/tank/data/kid'),
	array('moves' => $c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid: the scheduled copies of tank/data/kid go to usb/tank/data/kid'),
	array('moves' => $c.' to backup/tank/data', 'stays' => 'backup/a: '.$c.'/kid, below '.$c.', moves there with it; backup/a/x: below backup/a, which stays', 'along' => $c.'/kid')), $alongs,
	'a copy below one that moves goes with it, in place of another copy of its source due there, whose own copies below then stay with it; it is said where its source\'s scheduled copies won\'t add to it, in its pool or another');
$chain = $along(array('backup/a', 'backup/a/g', 'backup/b', 'tank/data/kid/g'), array("backup/a\tcreation\t1700000100", "backup/a/g\tcreation\t1700000100", "backup/b\tcreation\t1700000100"),
	array('backup/a'.$sync('03')."\t203\t9", 'tank/data/kid/g'.$sync('03')."\t303\t32", 'backup/a/g'.$sync('03')."\t303\t9", 'backup/b'.$sync('03')."\t303\t9"));
same(array('moves' => 'backup/b to backup/tank/data/kid/g, '.$c.' to backup/tank/data', 'stays' => 'backup/a: '.$c.'/kid, below '.$c.', moves there with it; backup/a/g: below backup/a, which stays', 'along' => $c.'/kid'),
	$chain, 'one below a copy that gives way itself takes no other copy\'s place, so that copy moves');
same($chain, $along(array('backup/a', 'backup/a/g', 'backup/b', 'tank/data/kid/g'), array("backup/a\tcreation\t1700000100", "backup/a/g\tcreation\t1700000100", "backup/b\tcreation\t1700000100", "tank/data\tencryption\taes-256-gcm", "tank/data/kid\tencryption\taes-256-gcm"),
	array('backup/a'.$sync('03')."\t203\t9", 'tank/data/kid/g'.$sync('03')."\t303\t32", 'backup/a/g'.$sync('03')."\t303\t9", 'backup/b'.$sync('03')."\t303\t9")),
	'where another copy lands first, above where one goes, no dataset is made to hold it, so none stops the copy due there');
$four = $along(array('tank/data/x1', 'tank/data/x2', 'tank/data/x3', 'backup/c1', 'backup/c2', 'backup/c3'),
	array("backup/c1\tcreation\t1700000100", "backup/c2\tcreation\t1700000100", "backup/c3\tcreation\t1700000100"),
	array('tank/data/x1'.$sync('03')."\t701\t35", 'tank/data/x2'.$sync('03')."\t702\t36", 'tank/data/x3'.$sync('03')."\t703\t37", 'backup/c1'.$sync('03')."\t701\t9", 'backup/c2'.$sync('03')."\t702\t9", 'backup/c3'.$sync('03')."\t703\t9"));
same(array('moves' => 'backup/c1 to backup/tank/data/x1, backup/c2 to backup/tank/data/x2, backup/c3 to backup/tank/data/x3, '.$c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid'), $four,
	'each move is said, past three too, as the owner confirms each rename');
// $c stays: its newest snapshot is not on tank/data.
$c_stays = array("backup/a\tcreation\t1700000100", $c."\treadonly\ton");
$holders = array($along(array('backup/a'), $c_stays, array('backup/a'.$sync('03')."\t203\t9", $c.$sync('04')."\t104\t8")),
	$along(array('backup/a'), array_merge($c_stays, array("tank/data\tencryption\taes-256-gcm")), array('backup/a'.$sync('03')."\t203\t9", $c.$sync('04')."\t104\t8")));
putenv('ZFSM_TEST_LIST_FAIL=backup/tank/data');
$holders[] = $along(array('backup/a'), $c_stays, array('backup/a'.$sync('03')."\t203\t9", $c.$sync('04')."\t104\t8"));
putenv('ZFSM_TEST_LIST_FAIL');
$stayed_c = $c.': its newest snapshot, syncoid_nas_2026-12-04:00:00:00-GMT08:00, is not on tank/data, so a scheduled copy could not add to it'.$roll_to('tank/data').$kid;
same(array(array('moves' => 'backup/a to backup/tank/data/kid', 'stays' => $stayed_c, 'along' => ''),
	array('moves' => '', 'stays' => 'backup/a: zfs could not receive the copy due at backup/tank/data over the dataset made there to hold this one, as one of the two is encrypted; '.$stayed_c, 'along' => ''),
	array('moves' => '', 'stays' => 'backup/a: whether it can move could not be read: the datasets above backup/tank/data/kid could not be read; '.$c.': whether it can move could not be read: backup/tank/data could not be read'.$kid, 'along' => '')), $holders,
	'one whose place needs a dataset made above it to hold it stays where that would stop the copy due there, of one taken over too, or where the levels can\'t be read');
$deep = $along(array('tank/data/kid/g', 'tank/data/kid/g/h', 'backup/b'), array("backup/b\tcreation\t1700000100", $c."/kid\tencryption\taes-256-gcm", $c."/kid\tencryptionroot\t".$c.'/kid'),
	array('tank/data/kid/g/h'.$sync('03')."\t803\t38", 'backup/b'.$sync('03')."\t803\t9"));
same(array('moves' => $c.' to backup/tank/data', 'stays' => 'backup/b: zfs could not receive the copy due at backup/tank/data/kid/g over the dataset made there to hold this one, as one of the two is encrypted', 'along' => $c.'/kid'),
	$deep, 'where another copy lands above where a dataset would be made to hold one, that copy\'s encryption is read, as zfs rename keeps it');
// backup/b, a copy of tank/data/kid/g, uses the pool's key; $c/kid lands at backup/tank/data/kid, above where it goes, using $kid_root's.
$keyed = function($kid_root) use ($along, $c, $sync) {
	return $along(array('tank/data/kid/g', 'backup/b'), array("backup/b\tcreation\t1700000100", "backup/b\tencryption\taes-256-gcm", "backup/b\tencryptionroot\tbackup", $c."\tencryption\taes-256-gcm",
		$c."\tencryptionroot\tbackup", $c."/kid\tencryption\taes-256-gcm", $c."/kid\tencryptionroot\t".$kid_root), array('tank/data/kid/g'.$sync('03')."\t903\t39", 'backup/b'.$sync('03')."\t903\t9"));
};
same(array(array('moves' => $c.' to backup/tank/data', 'stays' => "backup/b: it uses the key of 'backup', and 'backup/tank/data/kid', above where it would go, uses the key of 'backup/tank/data/kid'", 'along' => $c.'/kid'),
	array('moves' => 'backup/b to backup/tank/data/kid/g, '.$c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid')), array($keyed($c.'/kid'), $keyed('backup')),
	'one using a key above it stays where a copy landing above its place first uses another key, read as it will be there; it moves where that one uses the same key');
putenv('ZFSM_TEST_STATE_FAIL_LATER=backup/b');
$unread = $keyed('backup');
putenv('ZFSM_TEST_STATE_FAIL_LATER');
@unlink($work.'/pool/state.later');
same(array('moves' => $c.' to backup/tank/data', 'stays' => "backup/b: whether it can move could not be read: cannot open 'backup/b': Input/output error", 'along' => $c.'/kid'), $unread,
	'one whose state can\'t be read again, where the moves land, stays, saying so');
same(array(array('backup/tank/data' => $c, 'backup/tank/data/gone' => $c.'/gone'), array('backup/tank/data' => 'backup'), array()),
	zfsmTakeOverLandings(array($c => array('tank/data', 'backup/tank/data', 'backup/', array(), array($c => '103', $c.'/gone' => '203')))),
	'one the plan names below a moving copy, gone when the keys are read, lands with no key read for it');
$moving(array('backup/k ', 'backup/k /tank'), array("backup/k /tank\tencryption\taes-256-gcm", "backup/k /tank\tencryptionroot\tbackup/k ", "backup/k \tencryption\taes-256-gcm"));
same(array('', "it uses the key of 'backup/k', and 'backup/k /tank', above where it would go, uses the key of 'backup/k '"),
	array(zfsmTakeOverKeyAbove('backup/k /tank/data', 'backup/k '), zfsmTakeOverKeyAbove('backup/k /tank/data', 'backup/k')),
	'a key whose name ends in a space is read whole, so a copy using it moves below it, and one using another does not');
$jobs(array($copies_job, array('id' => '0d0d0d0d', 'dataset' => 'tank/data/kid', 'server' => 'nas') + $copies_job));
$far = $along();
$jobs(array($copies_job));
$moving(array('tank/data/kid/g', $c.'/kid/g'), array($c."/kid/g\tcreation\t1700000000"), array('tank/data/kid/g'.$sync('03')."\t303\t32", $c.'/kid/g'.$sync('03')."\t303\t8"));
same(array(array('moves' => $c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid'), array('' => array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid', 'tank/data/kid/g'), array($c => '103', $c.'/kid' => '203', $c.'/kid/g' => '303'), array(), false)))),
	array($far, zfsmTakeOverPreview('tank/data', $cfg)['moving'] ?? null),
	'one below whose source\'s scheduled copies go to another server is not named; one two below goes with the copy at the top');
same(array('moves' => 'backup/tank/data (there already)', 'stays' => $c.': backup/tank/data already exists'.$kid, 'along' => ''),
	$along(array('backup/tank', 'backup/tank/data'), array("backup/tank\tcreation\t1700000100", "backup/tank/data\tcreation\t1700000100"),
		array('tank'.$sync('03')."\t603\t29", 'backup/tank'.$sync('03')."\t603\t9", 'backup/tank/data'.$sync('03')."\t103\t9")),
	'one already where its scheduled copies go, inside a copy of the pool as syncoid -r makes, is not refused for it');
$mirror = $along(array('backup/tank'), array("backup/tank\tcreation\t1700000100"), array('tank'.$sync('03')."\t603\t29", 'backup/tank'.$sync('03')."\t603\t9"));
$there = $along(array('backup/tank', 'backup/tank/data', 'tank/other'), array("backup/tank\tcreation\t1700000100", "backup/tank/data\tcreation\t1700000100"),
	array('tank/other'.$sync('03')."\t503\t33", 'backup/tank'.$sync('03')."\t503\t9", 'backup/tank/data'.$sync('03')."\t103\t9"));
same(array(array('moves' => $c.' to backup/tank/data', 'stays' => '', 'along' => $c.'/kid'), array('moves' => 'backup/tank/data (there already)', 'stays' => $c.': backup/tank/data already exists'.$kid, 'along' => '')),
	array($mirror, $there), 'one moves inside a copy where that copy\'s source has its source, as syncoid -r would put it; one already there stays in place inside any copy');
$jobs(array($copies_job, array('id' => '0c0c0c0c', 'dataset' => 'tank/data/kid', 'dest' => 'backup/elsewhere/') + $copies_job));
$in_place = $along(array('backup/tank', 'backup/tank/data', 'backup/tank/data/kid'), array("backup/tank\tcreation\t1700000100", "backup/tank/data\tcreation\t1700000100", "backup/tank/data/kid\tcreation\t1700000100"),
	array('tank'.$sync('03')."\t603\t29", 'backup/tank'.$sync('03')."\t603\t9", 'backup/tank/data'.$sync('03')."\t103\t9", 'backup/tank/data/kid'.$sync('03')."\t203\t9"));
$jobs(array($copies_job));
same(array('moves' => 'backup/tank/data (there already)', 'stays' => 'backup/tank/data/kid: the scheduled copies of tank/data/kid go to backup/elsewhere/tank/data/kid; '.$c.': backup/tank/data already exists'.$kid, 'along' => ''),
	$in_place, 'one below a copy already where its scheduled copies go stays where it is with it, saying where its own go');
$moving(array('tank/lone'), array(), array("tank/lone@autosnap_2026-12-09_00:00:01_daily\t301\t40"));
$jobs('{');
$unreadable = "Where this dataset's scheduled copies go could not be read: ".$root.'/boot/config/plugins/zfs.master/schedules.json could not be read as a list of schedules. No schedule runs until it is fixed or removed';
same(array($unreadable, $unreadable), array(zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? '', zfsmTakeOverPreview('tank/lone', $cfg)['error'] ?? ''),
	'schedules that can\'t be read refuse it, where a copy would move and where none would, as whose Keep their snapshots join is not known');
$jobs(array($copies_job));

// Take Over: X's locks held, the copy made as one made here and moved, then the mark; the first scheduled copy after sends only the changes.
$prop = function($zdataset, $property) use ($read) { $lines = preg_grep('/^'.preg_quote($zdataset, '/')."\t".preg_quote($property, '/')."\t/", $read('pool/props')); return $lines ? explode("\t", end($lines))[2] : null; };
$moving();
$held = zfsmScheduleCopiesHold('tank/data');
$refused = $take('tank/data');
array_map('zfsmJobUnlock', $held[0]);
same(array(array('said' => '', 'error' => 'tank/data could not be taken over: a replication of tank/data is running'), null, 'yes'), array($refused, $mark('tank/data'), $prop($c, 'mounted')),
	'a replication of it running refuses it before any change');
$held = zfsmScheduleCopiesHold($c);
$refused = $take('tank/data');
array_map('zfsmJobUnlock', $held[0]);
putenv('ZFSM_TEST_TREE_FAIL=1');
same("the datasets at and below ".$c." could not be read: cannot open '".$c."': Input/output error", zfsmTakeOverHold(array($c)), 'a copy whose datasets can\'t be read for its locks is named');
putenv('ZFSM_TEST_TREE_FAIL');
$nested = zfsmTakeOverHold(array('tank/data', 'tank/data/kid'));
$locked = is_array($nested) ? array_keys($nested) : $nested;
if (is_array($nested)) array_map('zfsmJobUnlock', $nested);
same(array(array('said' => '', 'error' => 'tank/data could not be taken over: a replication of '.$c.' is running'), null, 'yes', array('tank/data', 'tank/data/kid')),
	array($refused, $mark('tank/data'), $prop($c, 'mounted'), $locked), 'so does a replication of a copy that would move, its locks held beside its source\'s, each once where one is below another');
$moving(array(), array($c."\tmountpoint\tlegacy"));
$legacy = zfsmTakeOverHold(array($c));
$locked = is_array($legacy) ? array_keys($legacy) : $legacy;
if (is_array($legacy)) array_map('zfsmJobUnlock', $legacy);
same(array($c), $locked, 'a copy at a legacy mountpoint has its own lock held; one below it that inherits that is not');
$moving();
$jobs(array());
$held = zfsmScheduleCopiesHold('tank/data');
$alone = $take('tank/data');
array_map('zfsmJobUnlock', $held[0]);
same('tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 4 of their snapshots join Keep', $alone['said'], 'with nothing to move it does not wait for them');
$moving();
$stale_plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
$jobs(array($copies_job));
@unlink($work.'/calls.log');
same(array(array('said' => '', 'error' => 'tank/data was not taken over: what it would change is no longer what the review showed. Take over again to see it'),
	array('said' => '', 'error' => 'tank/data was not taken over: the page sent no review to hold it to. Reload the page, then take over again'), null, 'yes', array()),
	array(zfsmTakeOver('tank/data', $stale_plan, $cfg), zfsmTakeOver('tank/data', '', $cfg), $mark('tank/data'), $prop($c, 'mounted'), array_values(preg_grep('/^(unmount|set|rename) /', $read('calls.log')))),
	'a review out of date, as a copy it showed staying would move now, changes nothing; nor does a page that sent no review');
$moving();
$settings = zfsmJobLock(zfsmJobDir('schedule').'/settings.lock', false);
@unlink($work.'/calls.log');
$locked_out = $take('tank/data');
zfsmJobUnlock($settings);
same(array(array('said' => '', 'error' => 'tank/data was not taken over: another change to the schedules is being saved; try again'), null, array()),
	array($locked_out, $mark('tank/data'), array_values(preg_grep('/^(unmount|set|rename) /', $read('calls.log')))),
	'while the schedules are being changed it changes nothing, saying to try again');
file_put_contents($work.'/not-a-folder', '');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/not-a-folder');
$unopened = $take('tank/data');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
same(array(array('said' => '', 'error' => 'tank/data was not taken over: could not open the schedule lock in '.$work.'/not-a-folder/schedule'), null),
	array($unopened, $mark('tank/data')), 'a schedule lock that can\'t be opened is named, nothing changed');
$no_rename = array('destructive_mode' => 0) + $cfg;
$off = zfsmTakeOverPreview('tank/data', $no_rename);
$on_plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
same(array('', $c.': moving it renames it, and renames need Destructive Mode: Cancel, turn it on in Settings, ZFS Master NG, then Take Over; '.$c.'/kid: below '.$c.', which stays', array(),
	array('said' => '', 'error' => 'tank/data was not taken over: what it would change is no longer what the review showed. Take over again to see it'), null, array()),
	array($off['moves'], $off['stays'], $off['moving'], zfsmTakeOver('tank/data', $on_plan, $no_rename), $mark('tank/data'), array_values(preg_grep('/^(unmount|set|rename) /', $read('calls.log')))),
	'with Destructive Mode off a copy it would rename stays, saying how to turn it on, and a review with the rename is refused, nothing changed');
$crypt = array("tank/data\tencryption\taes-256-gcm", "tank/data/kid\tencryption\taes-256-gcm", $c."\tencryption\taes-256-gcm", $c."\tencryptionroot\tbackup", $c."/kid\tencryption\taes-256-gcm", $c."/kid\tencryptionroot\t".$c.'/kid');
$moving(array(), $crypt);
putenv('ZFSM_TEST_PHP='.PHP_BINARY);
putenv('ZFSM_TEST_LOCK_PROBE='.zfsmJobGuidLock(getDatasetProperty('', 'tank/data', 'guid'), 'replicate'));
@unlink($work.'/calls.log');
$answer = $take('tank/data');
putenv('ZFSM_TEST_LOCK_PROBE');
$calls = array_values(preg_grep('/^(unmount|set|rename) /', $read('calls.log')));
$under = function($zdataset) use ($read) {
	$names = array_values(preg_grep('~^'.preg_quote($zdataset, '~').'(?:/|$)~', array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets'))));
	sort($names, SORT_STRING);
	return $names;
};
$made = array();
foreach (array('backup/tank/data', 'backup/tank/data/kid') as $zdest) foreach (array('mounted', 'canmount', 'readonly', 'zfs.master:raw') as $property) $made[] = $prop($zdest, $property);
same(array(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 4 of their snapshots join Keep', 'error' => ''),
	array('set zfs.master:schedule=566faf8de07e3eb6 tank/data@autosnap_2026-12-01_00:00:01_daily tank/data@'.$snap_02.' tank/data@'.$snap, 'set zfs.master:schedule=566faf8de07e3eb6 tank/data/kid@'.$snap,
		'unmount '.$c.'/kid', 'unmount '.$c, 'set canmount=noauto readonly=on '.$c, 'set canmount=noauto readonly=on '.$c.'/kid', 'set zfs.master:raw=off '.$c, 'rename '.$c.' backup/tank/data'), 1,
	array('no', 'noauto', 'on', 'off', 'no', 'noauto', 'on', null), array('backup/tank', 'backup/tank/data', 'backup/tank/data/kid'), array('held'), 1),
	array($answer, array_slice($calls, 0, 8), preg_match('/^set zfs\.master:takeover=[0-9]+ tank\/data tank\/data\/kid$/D', $calls[8] ?? ''), $made,
		$under('backup/tank'), $read('pool/probe.log'),
		preg_match("/ notice \\[\\d+\\] Moved \\?backup\\/zfs_backups\\/tank_data\\? to \\?backup\\/tank\\/data\\?, a copy of \\?tank\\/data\\? that Syncoid made\n/", $log())),
	'their snapshots tagged first for the copies job, then the copy and the one below it unmounted deepest first, set as copies made here are, the one Syncoid sent decrypted marked so, moved with its locks held, then the mark; logged');
$saved = zfsmScheduleRead()['valid'];
@unlink($work.'/calls.log');
$ran = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
$sends = array_values(preg_grep('/^send (?!.*-n )/', $read('calls.log')));
$base = function($zdataset, $how) use ($snap) { return '/^send (?:(?!-[wL] ).)*'.$how.' -i '.preg_quote($zdataset.'@'.$snap, '/').' '.preg_quote($zdataset, '/').'@auto-[0-9]{14}$/D'; };
same(array(false, 2, 1, 1), array($ran[1], count($sends), preg_match($base('tank/data', '-L'), $sends[0] ?? ''), preg_match($base('tank/data/kid', '-w'), $sends[1] ?? '')),
	'the first scheduled copy after sends each only the changes since the copy\'s newest snapshot, decrypted or raw as Syncoid sent it');
// As Syncoid's first copy of one below it can leave a copy, written to since its newest snapshot: rolled back once unmounted and Read Only, before the move, and logged;
// the first scheduled copy after sends only the changes, which zfs refuses into one written to. A folder copy's own bookmark, newer than that snapshot, goes first.
$jobs(array($copies_job));
$moving(array(), array($c."\twritten\t4096"), array($c."#zfsm-folder-0f0f0f0f\t204\t8"));
@unlink($work.'/calls.log');
$rolled = $take('tank/data');
$calls = array_values(preg_grep('/^(unmount |set canmount=|rollback |rename )/', $read('calls.log')));
$saved = zfsmScheduleRead()['valid'];
$ran = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
$logged = 'Rolled back ?'.$c.'? to ?'.$c.'@'.$snap.'?, a copy of ?tank/data? that Syncoid made, dropping 4 KiB written after it';
same(array('', array('unmount '.$c.'/kid', 'unmount '.$c, 'set canmount=noauto readonly=on '.$c, 'set canmount=noauto readonly=on '.$c.'/kid', 'rollback '.$c.'@'.$snap, 'rename '.$c.' backup/tank/data'),
	'0', 'on', 1, false), array($rolled['error'], $calls, $prop('backup/tank/data', 'written'), $prop('backup/tank/data', 'readonly'), preg_match('/ notice \[\d+\] '.preg_quote($logged, '/')."\n/", $log()), $ran[1]),
	'a changed copy is rolled back to its newest snapshot after it is unmounted and Read Only, then moved, and logged; the next scheduled copy adds to it');
// One below it too, each rolled back, though each keeps a block written, as zfs may when its snapshot held intent log data: its exit code says it worked.
$moving(array(), array($c."\twritten\t4096", $c."/kid\twritten\t1536"));
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_ROLLBACK_WRITTEN=512');
$rolled = $take('tank/data');
putenv('ZFSM_TEST_ROLLBACK_WRITTEN');
$saved = zfsmScheduleRead()['valid'];
$ran = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
same(array('', array('rollback '.$c.'@'.$snap, 'rollback '.$c.'/kid@'.$snap), array('backup/tank/data', 'backup/tank/data/kid'), false),
	array($rolled['error'], array_values(preg_grep('/^rollback /', $read('calls.log'))), $under('backup/tank/data'), $ran[1]),
	'each changed one in the tree is rolled back, the copy first, and it moves though zfs left a block written by the rollback, which the next scheduled copy adds to');
// A write that unmount flushed after the review: Read Only, nothing more can come, so the amount is checked then, before any rollback.
$moving(array(), array($c."\twritten\t4096"));
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_UNMOUNT_FLUSH='.$c);
$flushed = $take('tank/data');
putenv('ZFSM_TEST_UNMOUNT_FLUSH');
same(array("tank/data taken over, but '".$c."' did not move: it changed after the review. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything",
	array(), '8192', array('no', 'on')), array($flushed['error'], array_values(preg_grep('/^rollback /', $read('calls.log'))), $prop($c, 'written'), array($prop($c, 'mounted'), $prop($c, 'readonly'))),
	'a write unmount flushed after the review is not rolled back: the copy stays, unmounted and Read Only, saying it changed');
// One below it that zfs won't roll back: the copy stays, unmounted and Read Only, naming the one rolled back before it.
$moving(array(), array($c."\twritten\t4096", $c."/kid\twritten\t1536"));
putenv('ZFSM_TEST_ROLLBACK_FAIL='.$c.'/kid');
$rolled = $take('tank/data');
putenv('ZFSM_TEST_ROLLBACK_FAIL');
same(array("tank/data taken over, but '".$c."' did not move: '".$c."/kid' below it could not be rolled back to its newest snapshot, ".$snap.": cannot rollback '".$c."/kid': dataset is busy. "
	."It is unmounted and Read Only where it was. Rolled back already: '".$c."'. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything", array('no', 'on', '0', '1536'), array()),
	array($rolled['error'], array($prop($c, 'mounted'), $prop($c.'/kid', 'readonly'), $prop($c, 'written'), $prop($c.'/kid', 'written')), $under('backup/tank/data')),
	'one that could not be rolled back stays, unmounted and Read Only, saying why and which were rolled back');
// A bookmark on one below it newer than its newest snapshot, as where Sanoid on the copy removed the snapshot it was made from: zfs won't roll back past it without -r.
$moving(array(), array($c."/kid\twritten\t1536"), array($c."/kid#gone\t204\t8"));
same("tank/data taken over, but '".$c."' did not move: '".$c."/kid' below it could not be rolled back to its newest snapshot, ".$snap.": cannot rollback to '".$c.'/kid@'.$snap
	."': more recent snapshots or bookmarks exist; use '-r' to force deletion of the following snapshots and bookmarks: ".$c."/kid#gone. It is unmounted and Read Only where it was. "
	."The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything", $take('tank/data')['error'],
	'one with a bookmark newer than its newest snapshot is not rolled back past it, saying what zfs said');
// More written since the review: refused at confirm by its review, and at the move by what the review saw.
$moving(array(), array($c."\twritten\t4096"));
$grown_plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
$pool('props', array_merge($read('pool/props'), array($c."\twritten\t8192")));
@unlink($work.'/calls.log');
$grown = zfsmTakeOver('tank/data', $grown_plan, $cfg);
$grown_move = zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), array($c => '103', $c.'/kid' => '203'), array($c => array(4096, $snap)))),
	array('tank/data', 'tank/data/kid'), $cfg);
same(array('tank/data was not taken over: what it would change is no longer what the review showed. Take over again to see it',
	array(array(), array($c => array(array('tank/data', 'tank/data/kid'), ' did not move: it changed after the review', ''))), array(), '8192'),
	array($grown['error'], $grown_move, array_values(preg_grep('/^(unmount|set|rollback|rename) /', $read('calls.log'))), $prop($c, 'written')),
	'a copy written to again after the review is not rolled back: Take Over is refused, and at the move it stays with nothing changed');
$moving();
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_RENAME_FAIL='.$c);
$busy = $take('tank/data');
putenv('ZFSM_TEST_RENAME_FAIL');
same(array(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 4 of their snapshots join Keep',
	'error' => 'tank/data taken over, but \''.$c."' did not move: cannot rename '".$c."': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything"),
	true, array('no', 'on'), 1),
	array($busy, ctype_digit((string)$mark('tank/data')), array($prop($c, 'mounted'), $prop($c, 'readonly')),
		preg_match("/ warning \\[\\d+\\] tank\\/data taken over, but \\?backup\\/zfs_backups\\/tank_data\\? did not move: .*\\. The first scheduled copy of \\?tank\\/data\\?, and of \\?tank\\/data\\/kid\\?, may send everything\n/", $log())),
	'a copy zfs won\'t rename is said, with what it set, as a warning after the mark; the take over goes on');
$full_said = array();
foreach (array(array('server' => 'nas'), array('dest' => 'backup/elsewhere/')) as $kid_job) {
	$moving();
	$jobs(array($copies_job, $kid_job + array('id' => '0d0d0d0d', 'dataset' => 'tank/data/kid') + $copies_job));
	putenv('ZFSM_TEST_RENAME_FAIL='.$c);
	$full_said[] = $take('tank/data')['error'];
	putenv('ZFSM_TEST_RENAME_FAIL');
}
$jobs(array($copies_job));
same(array_fill(0, 2, 'tank/data taken over, but \''.$c."' did not move: cannot rename '".$c."': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data' may send everything"), $full_said,
	'one below whose scheduled copies go to another server, or elsewhere here, is not said to send in full when the copy above it does not move');
$moving();
putenv('ZFSM_TEST_UNMOUNT_FAIL='.$c.'/kid');
$busy = $take('tank/data');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same('tank/data taken over, but \''.$c."' did not move: cannot unmount '/mnt/".$c."/kid': pool or dataset is busy. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything", $busy['error'],
	'one that could not be unmounted first says only that');
$moving();
putenv('ZFSM_TEST_UNMOUNT_FAIL='.$c);
$busy = $take('tank/data');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same(array('tank/data taken over, but \''.$c."' did not move: cannot unmount '/mnt/".$c."': pool or dataset is busy. Unmounted already: '".$c."/kid'. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything",
	array('yes', 'no', null)), array($busy['error'], array($prop($c, 'mounted'), $prop($c.'/kid', 'mounted'), $prop($c, 'readonly'))),
	'one that could not be unmounted after one below it names the one below, left unmounted');
$moving(array(), $crypt);
putenv('ZFSM_TEST_SET_FAIL_PROP='.ZFSM_REPLICA_RAW);
$busy = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL_PROP');
same(array('tank/data taken over, but \''.$c."' did not move: cannot set property for '".$c."': permission denied. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything",
	array('no', 'on', null)), array($busy['error'], array($prop($c, 'mounted'), $prop($c, 'readonly'), $prop($c, ZFSM_REPLICA_RAW))),
	'one whose decrypted mark fails after Read Only says it is unmounted and Read Only');
$moving();
putenv('ZFSM_TEST_SET_FAIL='.$c);
$busy = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
same(array('tank/data taken over, but \''.$c."' did not move: cannot set property for '".$c."': permission denied. Unmounted already: '".$c."/kid', '".$c."'. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything",
	array('no', null)), array($busy['error'], array($prop($c, 'mounted'), $prop($c, 'readonly'))), 'one that could not be set Read Only names those it unmounted, not Read Only');
$moving();
putenv('ZFSM_TEST_SET_FAIL='.$c.'/kid');
$busy = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
same(array('tank/data taken over, but \''.$c."' did not move: cannot set property for '".$c."/kid': permission denied. Unmounted already: '".$c."/kid', '".$c."'. Set Read Only already: '".$c
	."'. The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything", array('on', 'noauto', null, null)),
	array($busy['error'], array($prop($c, 'readonly'), $prop($c, 'canmount'), $prop($c.'/kid', 'readonly'), $prop($c.'/kid', 'canmount'))),
	'one below it that could not be set, after the copy was, names the copy as set Read Only, and the one below as not');
$moving();
putenv('ZFSM_TEST_SET_FAIL=tank/data');
$failed = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
same(array('said' => '', 'error' => "tank/data could not all be taken over: cannot set property for 'tank/data': permission denied; moved already: '".$c."' to 'backup/tank/data'"), $failed,
	'a mark that fails after a move names the move');
$moving(array(), array($c."\tencryption\taes-256-gcm", $c."\tencryptionroot\t".$c, $c."/kid\tencryption\taes-256-gcm", $c."/kid\tencryptionroot\t".$c));
same(array('', null, null), array($take('tank/data')['error'], $prop('backup/tank/data', ZFSM_REPLICA_RAW), $prop('backup/tank/data/kid', ZFSM_REPLICA_RAW)),
	'a copy Syncoid sent raw, with its own key, and one below it using that key, are not marked decrypted');
// Copies of tank/data and of its child, neither below the other, with no copy of the two together.
$pair = function() use ($pool, $sync) {
	$pool('datasets', array_map(function($name) { return $name."\tfilesystem"; }, array('tank', 'tank/data', 'tank/data/kid', 'backup', 'backup/a', 'backup/x')));
	$pool('marks', array("tank/data@autosnap_2026-12-01_00:00:01_daily\t101\t10", 'tank/data'.$sync('03')."\t103\t30", 'tank/data/kid'.$sync('03')."\t203\t31",
		"backup/x@autosnap_2026-12-01_00:00:01_daily\t101\t5", 'backup/x'.$sync('03')."\t103\t6", 'backup/a'.$sync('03')."\t203\t7"));
	$pool('props', array("backup/x\tcreation\t1700000000", "backup/a\tcreation\t1700000000", "backup/x\tmounted\tyes", "backup/a\tmounted\tyes"));
	$pool('holds', array());
};
$pair();
@unlink($work.'/calls.log');
same(array('backup/a to backup/tank/data/kid, backup/x to backup/tank/data', '', array('rename backup/x backup/tank/data', 'rename backup/a backup/tank/data/kid'), array('backup/tank', 'backup/tank/data', 'backup/tank/data/kid')),
	array(zfsmTakeOverPreview('tank/data', $cfg)['moves'], $take('tank/data')['error'], array_values(preg_grep('/^rename /', $read('calls.log'))), $under('backup/tank')),
	'the copy that goes nearest the pool moves first, so the one that goes below it lands there');
$pair();
putenv('ZFSM_TEST_RENAME_FAIL=backup/a');
putenv('ZFSM_TEST_SET_FAIL=tank/data');
$failed = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
putenv('ZFSM_TEST_RENAME_FAIL');
$said = "tank/data could not all be taken over: cannot set property for 'tank/data': permission denied; moved already: 'backup/x' to 'backup/tank/data'. 'backup/a' did not move: cannot rename 'backup/a': dataset is busy. It is unmounted and Read Only where it was";
same(array(array('said' => '', 'error' => $said), 1), array($failed, substr_count($log(), str_replace("'", '?', $said)."\n")), 'a mark that fails names the moves, and each that did not move with why, logged once');
$pair();
putenv('ZFSM_TEST_RENAME_FAIL=backup/a');
$half = $take('tank/data');
putenv('ZFSM_TEST_RENAME_FAIL');
same("tank/data taken over; moved 'backup/x' to 'backup/tank/data', but 'backup/a' did not move: cannot rename 'backup/a': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data/kid' may send everything",
	$half['error'], 'one that did not move is said with each that did, and where to');
$encrypted = function() use ($pair, $pool, $read) { $pair(); $pool('props', array_merge($read('pool/props'), array("tank/data\tencryption\taes-256-gcm"))); };
$encrypted();
putenv('ZFSM_TEST_UNMOUNT_FAIL=backup/x');
@unlink($work.'/calls.log');
$stuck = $take('tank/data');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same(array("tank/data taken over, but 'backup/x' did not move: cannot unmount '/mnt/backup/x': pool or dataset is busy; 'backup/a' did not move: zfs could not receive the copy due at backup/tank/data "
	.'over the dataset made there to hold this one, as one of the two is encrypted. It is unmounted and Read Only where it was. The first scheduled copy of \'tank/data\', and of \'tank/data/kid\', may send everything', array(), array()),
	array($stuck['error'], array_values(preg_grep('/^rename /', $read('calls.log'))), $under('backup/tank')),
	'where the copy due to land above one does not move, the one below makes no dataset to hold it there, as that would stop the first scheduled copy of the one taken over');
$encrypted();
same(array('', array('backup/tank', 'backup/tank/data', 'backup/tank/data/kid')), array($take('tank/data')['error'], $under('backup/tank')), 'once it lands there, the one below moves into it');
$moving();
putenv('ZFSM_TEST_RENAME_UNMOUNTED='.$c);
$landed = $take('tank/data');
putenv('ZFSM_TEST_RENAME_UNMOUNTED');
same(array("tank/data taken over; moved '".$c."' to 'backup/tank/data', but '".$c."' moved with an error: cannot mount '/mnt/backup/tank/data': mountpoint is not a directory", array('backup/tank/data', 'backup/tank/data/kid')),
	array($landed['error'], $under('backup/tank/data')), 'a rename zfs says failed after it moved, as 2.0 and 2.1 do one they can\'t mount there, is said as moved, with the error, and no full send');
$moving(array('tank/src', 'tank/data/copy'), array("tank/data/copy\tcreation\t1700000000"), array('tank/src'.$sync('05')."\t401\t50", 'tank/data/copy'.$sync('05')."\t401\t51"));
putenv('ZFSM_TEST_SET_FAIL=tank/data/copy');
$stopped = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
same(array("tank/data could not be taken over: tank/data/copy could not be set Read Only: cannot set property for 'tank/data/copy': permission denied", 'yes', null),
	array($stopped['error'], $prop($c, 'mounted'), $mark('tank/data')), 'a copy below it that can\'t be set Read Only stops it before any copy moves');
$moving(array(), array($c."/kid\twritten\t512"));
@unlink($work.'/calls.log');
$seen_newest = array($c => '103', $c.'/kid' => '203');
same(array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: '".$c."/kid' below it changed after the review", ''))), array()),
	array(zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg), preg_grep('/^(unmount|set|rename) /', $read('calls.log'))),
	'one changed after the review does not move, saying which, and nothing is set on it or below it');
$moving(array('backup/tank'), array($c."\tencryption\taes-256-gcm", $c."\tencryptionroot\tbackup", "backup/tank\tencryption\taes-256-gcm", "backup/tank\tencryptionroot\tbackup/tank"));
@unlink($work.'/calls.log');
same(array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: it uses the key of 'backup', and 'backup/tank', above where it would go, uses the key of 'backup/tank'", ''))), array()),
	array(zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg), preg_grep('/^(unmount|set|rename) /', $read('calls.log'))),
	'one whose place a copy moved before it put under another key does not move, and nothing is set on it or below it');
$based = array();
// A guid of a tab: every snapshot of it goes, so it keeps only the bookmark.
foreach (array(array('tank/data', "\t103\t", ''), array('tank/data', "\t103\t", "tank/data#kept\t103\t30"), array('tank/data', "\t", "tank/data#kept\t103\t30"), array('tank/data/kid', "\t203\t", '')) as list($of, $guid, $kept)) {
	$moving();
	$pool('marks', array_merge(array_values(array_filter($read('pool/marks'), function($line) use ($of, $guid) { return strpos($line, $of.'@') !== 0 || strpos($line, $guid) === false; })), array_filter(array($kept))));
	@unlink($work.'/calls.log');
	$based[] = array(zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg)[1],
		count(preg_grep('/^(unmount|set) /', $read('calls.log'))));
}
same(array(array(array($c => array(array('tank/data', 'tank/data/kid'), " did not move: the newest snapshot of it is no longer on 'tank/data', so a scheduled copy could not add to it", '')), 0), array(array(), 4), array(array(), 4),
	array(array($c => array(array('tank/data', 'tank/data/kid'), " did not move: the newest snapshot of '".$c."/kid' below it is no longer on 'tank/data/kid', so a scheduled copy could not add to it", '')), 0)), $based,
	'one whose newest snapshot, or that of one below it, is gone from its source since the review does not move, nothing set; one whose source keeps it as a bookmark moves, with snapshots of its own or none');
$moving();
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_MARK_RACE=tank/data'.$sync('03'));
$based = zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg);
putenv('ZFSM_TEST_MARK_RACE');
@unlink($work.'/pool/guids.race');
same(array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: the newest snapshot of it is no longer on 'tank/data', so a scheduled copy could not add to it", '. It is unmounted and Read Only where it was'))), array()),
	array($based, preg_grep('/^rename /', $read('calls.log'))), 'one whose source loses that snapshot while it is set Read Only, checked again then, does not move');
$moving();
@unlink($work.'/calls.log');
$gone_under = zfsmTakeOverMoves(array($c => array('tank/data', 'backup/gone/tank/data', 'backup/gone/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg);
same(array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: the scheduled copies of 'tank/data' go under 'backup/gone', which does not exist: Cancel, set Copy Under in Replication again, then Take Over", ''))), array()),
	array($gone_under, preg_grep('/^(unmount|set|rename) /', $read('calls.log'))), 'one whose Copy Under is gone since the review does not move, and nothing is set on it');
// A read that hangs, as on a pool that stopped answering, under a test's 3 s limit: the sooner limit stays (zfsmWithDeadline).
$hung = function($env, $run) { putenv($env); try { return zfsmWithDeadline(3, $run); } finally { putenv(strstr($env, '=', true)); } };
$move = array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array()));
$moves = function() use ($move, $cfg) { return zfsmTakeOverMoves($move, array('tank/data', 'tank/data/kid'), $cfg); };
$moving();
$jobs(array($copies_job));
$plan_hung = $hung('ZFSM_TEST_STATE_FAIL=hang', function() use ($cfg) { return zfsmTakeOverPreview('tank/data', $cfg); });
@unlink($work.'/calls.log');
$first_hung = array($hung('ZFSM_TEST_STATE_FAIL=hang', $moves), preg_grep('/^(unmount|set|rename) /', $read('calls.log')));
$moving();
@unlink($work.'/calls.log');
@unlink($work.'/pool/state.later');
$later_hung = array($hung('ZFSM_TEST_STATE_FAIL_LATER=hang', $moves), preg_grep('/^rename /', $read('calls.log')));
@unlink($work.'/pool/state.later');
$moving();
$rename_hung = $hung('ZFSM_TEST_LIST_HANG=backup/tank', function() use ($c, $cfg) { return zfsmScheduleCopiesRename('backup/', $c, 'backup/tank/data', array(), $cfg); });
@unlink($work.'/calls.log');
$place_hung = array($hung('ZFSM_TEST_LIST_HANG=tank/data', function() use ($c, $cfg) { return zfsmScheduleCopiesRename('backup/', $c, 'backup/tank/data', array(), $cfg); }),
	preg_grep('/^(create|rename) /', $read('calls.log')));
$hold_hung = $hung('ZFSM_TEST_LIST_HANG=tank/data', function() use ($c) { return zfsmTakeOverHold(array('tank/data', $c)); });
$moving();
@unlink($work.'/calls.log');
$level_hung = array($hung('ZFSM_TEST_TYPED_HANG=backup/tank/data', function() use ($c, $cfg) { return zfsmScheduleCopiesRename('backup/', $c, 'backup/tank/data/kid', array(), $cfg); }),
	array_values(preg_grep('/^(create|rename) /', $read('calls.log'))));
$moving();
putenv('ZFSM_TEST_RENAME_FAIL='.$c);
$landed_hung = $hung('ZFSM_TEST_LIST_HANG='.$c, $moves);
putenv('ZFSM_TEST_RENAME_FAIL');
$timed_out = ' did not move: whether it can move could not be read: zfs timed out';
same(array("Where this dataset's copies can move could not be read: zfs timed out",
	array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), $timed_out, ''))), array()),
	array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), $timed_out, '. It is unmounted and Read Only where it was'))), array()),
	'the datasets above its new name could not be read: zfs timed out',
	array('whether tank/data is still there could not be read: zfs timed out, so no dataset was made to hold its copy', array()),
	'the datasets at and below tank/data could not be read: zfs timed out',
	array('whether backup/tank/data is there could not be read: zfs timed out', array('create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank')),
	array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: cannot rename '".$c."': dataset is busy", '. It is unmounted and Read Only where it was')))),
	array($plan_hung['error'] ?? '', $first_hung, $later_hung, $rename_hung, $place_hung, $hold_hung, $level_hung, $landed_hung),
	'a read that hangs ends at its limit, so the schedules lock is let go: in the review, before any setting, once Read Only, above where it goes, before a dataset is made to hold it (none is), taking the replication locks, at a level below one made to hold it (not said as none made), and after a failed rename');
// The limit itself, with no sooner one around it (the 3 s above hides a missing one).
$moving();
putenv('ZFSM_TEST_LIMIT_LOG='.$work.'/limit.log');
$renamed = zfsmScheduleCopiesRename('backup/', $c, 'backup/tank/data', array(), $cfg);
putenv('ZFSM_TEST_LIMIT_LOG');
$limits = array_map(function($line) {
	$at = strrpos($line, "\t");
	$within = preg_match('/^([\d.]+)s$/', substr($line, $at + 1), $m) && $m[1] > ZFSM_SCHEDULE_COVER_WAIT - 5 && $m[1] <= ZFSM_SCHEDULE_COVER_WAIT;
	return substr($line, 0, $at).' | '.($within ? 'limited' : substr($line, $at + 1));
}, $read('limit.log'));
same(array('', array('list -H -o name backup/tank | limited', 'list -H -o name tank/data | limited', 'list -H -o name -t filesystem backup/tank | limited',
	'create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank | none', 'rename '.$c.' backup/tank/data | none')), array($renamed, $limits),
'a rename reads under its limit, each level above the copy too, and makes the dataset to hold it and renames under none');
$moving();
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_STATE_RACE='.$c.'/new');
$raced = zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg);
putenv('ZFSM_TEST_STATE_RACE');
@unlink($work.'/pool/state.race');
same(array(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), " did not move: '".$c."/new' below it changed after the review", '. It is unmounted and Read Only where it was'))), 'yes', null, array()),
	array($raced, $prop($c.'/new', 'mounted'), $prop($c.'/new', 'readonly'), preg_grep('/^rename /', $read('calls.log'))),
	'one made below it after the first check is left as it is, and the check once Read Only finds it, so it does not move');
$from = array($c => 'tank/data', $c.'/kid' => 'tank/data/kid');
putenv('ZFSM_TEST_STATE_FAIL='.$c.'/kid');
$still = array(zfsmTakeOverStill($c, $seen_newest, $from));
putenv('ZFSM_TEST_STATE_FAIL');
$moving(array(), array(), array($c."@by-hand\t104\t8"));
$still[] = zfsmTakeOverStill($c, $seen_newest, $from);
$moving(array($c.'/new'));
$still[] = zfsmTakeOverStill($c, $seen_newest, $from);
$moving();
$still[] = zfsmTakeOverStill($c, $seen_newest + array($c.'/gone' => '303'), $from);
putenv('ZFSM_TEST_GUIDS_FAIL=1');
$still[] = zfsmTakeOverStill($c, $seen_newest, $from);
putenv('ZFSM_TEST_GUIDS_FAIL=tank/data');
$still[] = zfsmTakeOverStill($c, $seen_newest, $from);
putenv('ZFSM_TEST_GUIDS_FAIL');
$still[] = zfsmTakeOverStill($c, $seen_newest, $from) === zfsmTakeOverCopyState($c);
same(array("whether it can move could not be read: cannot open '".$c."/kid': Input/output error", 'it changed after the review', "'".$c."/new' below it changed after the review",
	"the newest snapshot the review saw of '".$c."/gone' below it could not be found again", 'whether it can move could not be read: cannot iterate filesystems: Input/output error',
	"whether it can move could not be read: cannot open 'tank/data': Input/output error", true), $still,
	'one that can\'t be read again, or whose source can\'t, a snapshot taken of it after the review, one made below it or one gone is said; one as the review saw it gives back its state as read');
$jobs('{');
same(array(array(), array($c => array(array('tank/data', 'tank/data/kid'), ' did not move: '.$root.'/boot/config/plugins/zfs.master/schedules.json could not be read as a list of schedules. No schedule runs until it is fixed or removed', ''))),
	zfsmTakeOverMoves(array($c => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), $seen_newest, array())), array('tank/data', 'tank/data/kid'), $cfg), 'schedules that can\'t be read when it moves leave it where it is, saying why');
same('tank/data taken over; moved p/d to q/d, p/e to q/e, but \'p/a\' did not move: busy. It is unmounted and Read Only where it was; \'p/b\' did not move: gone. Unmounted already: \'p/b/x\', \'p/b/y\'; '
	.'\'p/a\' on server box did not move: lost. The first scheduled copy of \'tank/data\', and of \'tank/data/kid\', and of \'tank/data/kid/sub\', and of \'tank/data/two\', may send everything',
	zfsmTakeOverUnmoved('tank/data', array('p/d to q/d', 'p/e to q/e'), array('' => array('p/a' => array(array('tank/data'), ' did not move: busy', '. It is unmounted and Read Only where it was'), 'p/b' => array(array('tank/data/kid', 'tank/data/kid/sub'), ' did not move: gone', '. Unmounted already: \'p/b/x\', \'p/b/y\'')),
		'box' => array('p/a' => array(array('tank/data/two'), ' did not move: lost', '')))), 'each moved, then those that did not, each with why and what it left unmounted and one of the same name on a ZFS host with its server, then each source, with those of the copies taken along');
$row = function($type, $mounted, $decrypted) { return array('type' => $type, 'written' => 0, 'root' => '-', 'decrypted' => $decrypted, 'mounted' => $mounted); };
same(array(array('unmount', 'p/c/b'), array('unmount', 'p/c'), array('set', 'canmount=noauto', 'readonly=on', 'p/c'), array('set', 'canmount=noauto', 'readonly=on', 'p/c/a'), array('set', 'canmount=noauto', 'readonly=on', 'p/c/b'),
	array('set', 'volmode=none', 'readonly=on', 'p/c/v'), array('set', 'zfs.master:raw=off', 'p/c/a')),
	zfsmTakeOverSettings(array('p/c' => $row('filesystem', true, false), 'p/c/a' => $row('filesystem', false, true), 'p/c/b' => $row('filesystem', true, false), 'p/c/v' => $row('volume', false, false))),
	'only the mounted are unmounted, deepest first; each is set alone, so a failure says which were; a volume gets volmode=none, not canmount; only one received decrypted is marked so');
$moving(array('backup/tank'));
runProcess('zfs', array('rename', $c, 'backup/tank/data'));
$pool('props', array_merge($read('pool/props'), array("backup/tank/data/kid\tmounted\tno")));
$jobs(array($copies_job, array('id' => '0b0b0b0b', 'dataset' => 'tank/other', 'dest' => 'backup/tank/data/') + $copies_job));
@unlink($work.'/calls.log');
same(array('backup/tank/data (there already)', 'backup/tank/data (there already)', array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 4 of their snapshots join Keep', 'error' => '')),
	array(zfsmTakeOverPreview('tank/data', $cfg)['moves'], zfsmTakeOverPreview('tank/data', $no_rename)['moves'], zfsmTakeOver('tank/data', zfsmTakeOverPreview('tank/data', $no_rename)['plan'] ?? '', $no_rename)),
	'a copy already where its scheduled copies go is said so, though a schedule copies into it, and taken so with Destructive Mode off, as it renames none');
same(array(array('unmount backup/tank/data', 'set canmount=noauto readonly=on backup/tank/data', 'set canmount=noauto readonly=on backup/tank/data/kid'), array(), 0),
	array(array_slice(array_values(preg_grep('/^(unmount|set (?!'.ZFSM_KEEP_TAG.'=))/', $read('calls.log'))), 0, 3), preg_grep('/^rename /', $read('calls.log')), preg_match('/ Moved \?backup\/tank\/data\? /', $log())),
	'and is made as a copy made here is, not renamed, nor logged as moved');
$moving(array('backup/tank'));
runProcess('zfs', array('rename', $c, 'backup/tank/data'));
$pool('props', array_merge($read('pool/props'), array("backup/tank/data\twritten\t512")));
$there = function() use ($cfg) {
	return zfsmTakeOverMoves(array('backup/tank/data' => array('tank/data', 'backup/tank/data', 'backup/', array('tank/data/kid'), array('backup/tank/data' => '103', 'backup/tank/data/kid' => '203'), array())), array('tank/data', 'tank/data/kid'), $cfg);
};
same(array(array(), array('backup/tank/data' => array(array(), ', where the scheduled copies go already, was not set as copies made here are: it changed after the review', ''))), $there(),
	'one there already that changed after the review says so, nothing set on it, and no source sends everything');
$moving(array('backup/tank'));
runProcess('zfs', array('rename', $c, 'backup/tank/data'));
putenv('ZFSM_TEST_STATE_RACE=backup/tank/data/new');
$raced = $there();
putenv('ZFSM_TEST_STATE_RACE');
@unlink($work.'/pool/state.race');
same(array(array(array(), array('backup/tank/data' => array(array(), ', where the scheduled copies go already, is unmounted and Read Only, but \'backup/tank/data/new\' below it changed after the review', ''))), null),
	array($raced, $prop('backup/tank/data/new', 'readonly')), 'one there already that changed once Read Only, checked again then, says so, the new one left as it is');
$jobs(array($copies_job));
$moving(array('backup/tank'));
runProcess('zfs', array('rename', $c, 'backup/tank/data'));
$pool('props', array_merge($read('pool/props'), array("backup/tank/data\tmounted\tyes", "backup/tank/data/kid\tmounted\tno")));
putenv('ZFSM_TEST_SET_FAIL=backup/tank/data');
same("tank/data taken over, but 'backup/tank/data', where the scheduled copies go already, was not set as copies made here are: cannot set property for 'backup/tank/data': permission denied. Unmounted already: 'backup/tank/data'",
	$take('tank/data')['error'], 'one there already that could not be set as a copy made here says so, and no source sends everything');
putenv('ZFSM_TEST_SET_FAIL');
// One there already, written to since its newest snapshot: rolled back where it is; one zfs won't roll back says so, unmounted and Read Only.
$there_changed = function($env = '') use ($moving, $pool, $read, $c, $take) {
	$moving(array('backup/tank'));
	runProcess('zfs', array('rename', $c, 'backup/tank/data'));
	$pool('props', array_merge($read('pool/props'), array("backup/tank/data\twritten\t4096")));
	if ($env !== '') putenv($env);
	$error = $take('tank/data')['error'];
	if ($env !== '') putenv(strstr($env, '=', true));
	return $error;
};
same(array('', '0', "tank/data taken over, but 'backup/tank/data', where the scheduled copies go already, is unmounted and Read Only, but it could not be rolled back to its newest snapshot, ".$snap
	.": cannot rollback 'backup/tank/data': dataset is busy", array('no', 'on', '4096')),
	array($there_changed(), $prop('backup/tank/data', 'written'), $there_changed('ZFSM_TEST_ROLLBACK_FAIL=backup/tank/data'),
		array($prop('backup/tank/data', 'mounted'), $prop('backup/tank/data', 'readonly'), $prop('backup/tank/data', 'written'))),
	'one there already that changed is rolled back where it is; one that could not be says so, unmounted and Read Only, and no source sends everything');

// Their snapshots join Keep (include/ZFSMScheduleTakeOverKeep.php): of the copy schedule that takes snapshots of each dataset, else of the snapshot schedules; then a run's Keep removes them.
$keep_said = function($groups, $tail = '') use ($marked) { return 'Their 4 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: '.$groups.'.'.$tail.$marked; };
$snapshot_job = array('id' => '0e0e0e0e') + zfsmScheduleSnapshotRecord('tank/data', 'hourly', '', '', 1);
$theirs_of = array('tank/data@autosnap_2026-12-01_00:00:01_daily', 'tank/data@'.$snap_02, 'tank/data@'.$snap, 'tank/data/kid@'.$snap);
$tags = function() use ($tag, $theirs_of) { return array_map($tag, $theirs_of); };
$owners = array();
foreach (array(array($copies_job), array(array('server' => 'nas', 'keep' => 5) + $copies_job), array(array('dataset' => '', 'leave_out' => array('data')) + $copies_job, array('dest' => 'backup/tank/data') + $repeat),
	array($snapshot_job), array(array('keep' => 0) + $snapshot_job), array(array('dest' => 'backup/data', 'keep' => 5) + $repeat),
	array(array('id' => '2b2b2b2b', 'dest' => 'backup/elsewhere') + $repeat, array('dataset' => '', 'leave_out' => array('data')) + $copies_job, array('dest' => 'backup/tank/data', 'keep' => 5) + $repeat)) as $set) {
	$moving();
	$jobs($set);
	$review_keep = zfsmTakeOverPreview('tank/data', $cfg)['keep'] ?? '';
	$owners[] = array($review_keep, $take('tank/data')['said'] ?? '', $tags());
}
$said_4 = 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 4 of their snapshots join Keep';
$untaken = array();
foreach (array(array(array('every' => 'none', 'dest' => '/') + $copies_job, array('id' => '0e0e0e0e') + zfsmScheduleSnapshotRecord('tank/data', 'none', '', '', 0)),
	array(array('dataset' => '', 'leave_out' => array('data')) + $snapshot_job)) as $set) {
	$moving();
	$jobs($set);
	$untaken[] = array(zfsmTakeOverPreview('tank/data', $cfg)['keep'] ?? '', $take('tank/data')['said'] ?? '', $tags());
}
$jobs(array($copies_job));
same(array_fill(0, 2, array($keep_said('snapshot schedules (tank/data, tank/data/kid)', ' No snapshot schedule takes tank/data, tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4, array_fill(0, 4, 'snapshots'))), $untaken,
	'copies set to None give none their Keep, so theirs join the snapshot schedules\'; snapshots set to None, or Snapshot Every Dataset leaving it out, take none yet');
$empty = function($of, $keep = 'Snapshots to keep in the source') { return ' '.$keep.' is empty in the schedule of '.$of.', so they stay until it is set.'; };
same(array(array($keep_said('the copies of tank/data and below (tank/data, tank/data/kid)', $empty('each of tank/data, tank/data/kid')), $said_4, array_fill(0, 4, '566faf8de07e3eb6')),
	array($keep_said('the copies of tank/data and below (tank/data, tank/data/kid)'), $said_4, array_fill(0, 4, 'bc5cd77b27d4e5aa')),
	array($keep_said('the copy to backup/tank/data (tank/data); snapshot schedules (tank/data/kid)', ' No snapshot schedule takes tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'.$empty('tank/data')), $said_4,
		array('d5577e4749db261c', 'd5577e4749db261c', 'd5577e4749db261c', 'snapshots')),
	array($keep_said('snapshot schedules (tank/data, tank/data/kid)'), $said_4, array_fill(0, 4, 'snapshots')),
	array($keep_said('snapshot schedules (tank/data, tank/data/kid)', $empty('each of tank/data, tank/data/kid', 'Snapshots to keep')), $said_4, array_fill(0, 4, 'snapshots')),
	array($keep_said('the copy to backup/data (tank/data); snapshot schedules (tank/data/kid)', ' No snapshot schedule takes tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4,
		array('c8f1a28c63e09172', 'c8f1a28c63e09172', 'c8f1a28c63e09172', 'snapshots')),
	array($keep_said('the copy to backup/tank/data (tank/data); snapshot schedules (tank/data/kid)', ' No snapshot schedule takes tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4,
		array('d5577e4749db261c', 'd5577e4749db261c', 'd5577e4749db261c', 'snapshots'))), $owners,
	'each dataset\'s snapshots get the tag of the copies job that takes it, here or on a server; else of a repeat of it, its own into that job\'s place before another; '
	.'else of the snapshot schedules; the review naming each, those none takes yet, and those whose schedule keeps all');
// Copies that send the newest have no Keep in the source, so theirs join another's; Schedules still offers Take Over again, for a copy left behind.
$newest_job = array('sends' => 'newest') + $copies_job;
$of_newest = array();
foreach (array(array($newest_job, array('keep' => 3) + $snapshot_job), array($newest_job, array('dest' => 'backup/tank/data', 'keep' => 5) + $repeat), array($newest_job)) as $set) {
	$moving();
	$jobs($set);
	$of_newest[] = array(zfsmTakeOverPreview('tank/data', $cfg)['keep'] ?? '', $take('tank/data')['said'] ?? '', $tags(), zfsmScheduleDialogPreview('tank/data', $cfg)['take_over_again'] ?? null);
}
same(array(array($keep_said('snapshot schedules (tank/data, tank/data/kid)'), $said_4, array_fill(0, 4, 'snapshots'), true),
	array($keep_said('the copy to backup/tank/data (tank/data); snapshot schedules (tank/data/kid)', ' No snapshot schedule takes tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4,
		array('d5577e4749db261c', 'd5577e4749db261c', 'd5577e4749db261c', 'snapshots'), true),
	array($keep_said('snapshot schedules (tank/data, tank/data/kid)', ' No snapshot schedule takes tank/data, tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4, array_fill(0, 4, 'snapshots'), true)), $of_newest,
	'beside copies that send the newest: a snapshot schedule\'s Keep, that of a repeat which takes snapshots, or none yet');
$moving(array(), array(), array("tank/data@autosnap_mine-20261201000000\t110\t15", "tank/data@by-hand\t111\t16"));
$jobs(array());
$mine = array('snap_prefix' => 'autosnap_mine-') + $cfg;
$mine_keep = zfsmTakeOverPreview('tank/data', $mine)['keep'] ?? '';
$mine_said = zfsmTakeOver('tank/data', zfsmTakeOverPreview('tank/data', $mine)['plan'] ?? '', $mine)['said'];
same(array($keep_said('snapshot schedules (tank/data, tank/data/kid)', ' No snapshot schedule takes tank/data, tank/data/kid yet, so they stay until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.'), $said_4, array_fill(0, 4, 'snapshots'), null, null),
	array($mine_keep, $mine_said, $tags(), $tag('tank/data@autosnap_mine-20261201000000'), $tag('tank/data@by-hand')),
	'only theirs are tagged: not ours under a Snapshots Prefix that starts as Sanoid\'s, nor one taken by hand');
$moving();
$jobs(array($copies_job));
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_SET_FAIL=tank/data/kid@'.$snap);
$untagged = $take('tank/data');
putenv('ZFSM_TEST_SET_FAIL');
$kid_said = "tank/data was not taken over: the Sanoid and Syncoid snapshots of tank/data/kid could not join Keep: cannot set property for 'tank/data/kid@".$snap."': permission denied";
same(array(array('said' => '', 'error' => $kid_said), array('set zfs.master:schedule=566faf8de07e3eb6 tank/data@autosnap_2026-12-01_00:00:01_daily tank/data@'.$snap_02.' tank/data@'.$snap,
	'set zfs.master:schedule=566faf8de07e3eb6 tank/data/kid@'.$snap), null, 'yes', array('566faf8de07e3eb6', '566faf8de07e3eb6', '566faf8de07e3eb6', null), 1),
	array($untagged, array_values(preg_grep('/^(unmount|set|rename) /', $read('calls.log'))), $mark('tank/data'), $prop($c, 'mounted'), $tags(), substr_count($log(), str_replace("'", '?', $kid_said)."\n")),
	'a tag that fails stops it before any copy is set or moved and before the mark, those tagged before it keeping theirs; said and logged');
same(array('said' => $said_4, 'error' => ''), $take('tank/data'), 'and Take Over again tags them all, then goes on');
$moving();
$jobs(array());
$before_plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
$jobs(array(array('server' => 'nas') + $copies_job));
@unlink($work.'/calls.log');
same(array(array('said' => '', 'error' => 'tank/data was not taken over: what it would change is no longer what the review showed. Take over again to see it'), array(), null),
	array(zfsmTakeOver('tank/data', $before_plan, $cfg), preg_grep('/^set /', $read('calls.log')), $mark('tank/data')),
	'a schedule set since the review that changes whose Keep they join, nothing else, refuses it, nothing set');
// Through the real runs: the first scheduled copy lands, and its Keep removes theirs past it, with their twins on the copy that moved.
$snapshots_at = function($zdataset) use ($read) { return array_values(preg_grep('/^'.preg_quote($zdataset, '/').'@/', array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/marks')))); };
$ours = function($names) { return count($names) === 1 && preg_match('/@auto-[0-9]{14}$/D', $names[0]) === 1; };
$moving();
$jobs(array(array('keep' => 1) + $copies_job));
$take('tank/data');
$saved = zfsmScheduleRead()['valid'];
$copied = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
same(array(false, true, true, true, true), array($copied[1], $ours($snapshots_at('tank/data')), $ours($snapshots_at('tank/data/kid')), $ours($snapshots_at('backup/tank/data')), $ours($snapshots_at('backup/tank/data/kid'))),
	'the first scheduled copy after Take Over lands, then its Keep of 1 leaves only its own snapshot: theirs go from each source, and their twins from the copies Syncoid made');
$moving();
$jobs(array($snapshot_job));
$take('tank/data');
$saved = zfsmScheduleRead()['valid'];
$snapped = zfsmScheduleSnapshotsTaken($saved['0e0e0e0e'], $saved, $cfg, time(), 30);
same(array(false, true, true, array($c.'@autosnap_2026-12-01_00:00:01_daily', $c.'@'.$snap), array($c.'/kid@'.$snap)),
	array((bool)$snapped[1], $ours($snapshots_at('tank/data')), $ours($snapshots_at('tank/data/kid')), $snapshots_at($c), $snapshots_at($c.'/kid')),
	'with no copies job, a snapshot schedule\'s run and its Keep of 1 remove theirs; the copy Syncoid made, which did not move, keeps its own');
$jobs(array($copies_job));
