<?php
// Switch to a snapshot (include/ZFSMSwitch.php): its plan, review and run, Promote's refusal of an aside, and the runs that skip an aside and
// hold a switched dataset's ZFS copies; through the real cover read, runs and route functions and the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
// Unraid's nchan publish, which a copy's run calls as it sends.
function publish($channel, $message) {}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// A folder is made where an aside would mount.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);
date_default_timezone_set('UTC');

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-switch-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
symlink('/proc', $work.'/root/proc');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$add = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, implode("\n", $lines)."\n", FILE_APPEND); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$set = function($name, $property, $value) { runProcess('zfs', array('set', $property.'='.$value, $name)); };
$unset = function($name, $property) { runProcess('zfs', array('inherit', $property, $name)); };
$now = 1700000000;
$day = '2023-11-14';
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/kid/deep\tfilesystem", "tank/data/nob\tfilesystem",
	"tank/data/nob/under\tfilesystem", "tank/data/vol\tvolume", "tank/data/shut\tfilesystem", "tank/data/layer\tfilesystem", "tank/data-switched-$day\tfilesystem",
	"tank/vol\tvolume", "tank/locked\tfilesystem", "tank/ro\tfilesystem", "tank/leg\tfilesystem", "tank/none\tfilesystem"));
$pool('marks', array("tank@b\t1\t1", "tank/data@b\t2\t2", "tank/data/kid@b\t3\t3", "tank/data/kid/deep@b\t4\t4", "tank/data/nob/under@b\t5\t5", "tank/data/vol@b\t6\t6",
	"tank/data/shut@b\t7\t7", "tank/data/layer@b\t8\t8", "tank/vol@b\t9\t9", "tank/locked@b\t10\t10", "tank/ro@b\t11\t11", "tank/leg@b\t12\t12", "tank/none@b\t13\t13", "tank/data@c\t14\t14"));
$pool('props', array("tank/data\tcompression\tzstd", "tank/data\tzfs.master:takeover\t1690000000", "tank/data/kid\trecordsize\t1048576", "tank/data/shut\tencryption\taes-256-gcm", "tank/data/shut\tkeystatus\tunavailable", "tank/data/layer\tmountpoint\tlegacy",
	"tank/locked\tencryption\taes-256-gcm", "tank/locked\tkeystatus\tunavailable", "tank/ro\treadonly\ton", "tank/leg\tmountpoint\tlegacy", "tank/none\tmountpoint\tnone",
	"tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/kid/deep\tmounted\tyes", "tank/data/nob\tmounted\tyes", "tank/data/nob/under\tmounted\tyes", "tank/data/layer\tmounted\tyes"));
$pool('holds', array());

// The plan: the dataset and each below it with the snapshot go back; the rest move across, each with why; what each switched one sets itself
// goes with it; the aside is named for the day, past a name taken; those ZFS mounted, not a legacy one; no key, as none is encrypted. Only reads.
$plan = zfsmSwitchPlan('tank/data@b', $now);
$token = $plan['token'] ?? '';
unset($plan['token']);
same(array('error' => '', 'dataset' => 'tank/data', 'aside' => "tank/data-switched-$day-2", 'switched' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep'),
	'across' => array('tank/data/layer' => 'mounted legacy', 'tank/data/nob' => 'no snapshot b', 'tank/data/nob/under' => 'a dataset above it is left out', 'tank/data/shut' => 'locked', 'tank/data/vol' => 'a volume'),
	'props' => array('tank/data' => array('compression' => 'zstd', 'zfs.master:takeover' => '1690000000'), 'tank/data/kid' => array('recordsize' => '1048576'), 'tank/data/kid/deep' => array()),
	'mounted' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep', 'tank/data/nob', 'tank/data/nob/under'), 'key' => '', 'keyed' => array(), 'sharing' => array(), 'tops' => array('tank/data'), 'used' => '', 'stops' => array()), $plan, 'the plan of a switch of tank/data to b');
same(array(1, array()), array(preg_match('/^[0-9a-f]{64}$/', $token), array_values(preg_grep('/^(?!list |get )/', $read('calls.log')))), 'a token, and zfs only read');
// The review: the plan but the properties, the mounts and what in it uses its key, which stay in the backend; its token is the plan's, the same on each read of the same pool.
$review = zfsmSwitchReview('tank/data@b', $now);
same(array(array('error', 'dataset', 'aside', 'switched', 'across', 'key', 'sharing', 'token', 'stop', 'vms', 'vm_seconds'), $token), array(array_keys($review), $review['token']), 'the review has no properties');
// The token binds what the review showed: which go back, which move across, and the aside's name.
mkdir(ZFSM_PREVIEW_ROOT."/tank/data-switched-$day-2", 0700, true);
same("tank/data-switched-$day-3", zfsmSwitchPlan('tank/data@b', $now)['aside'], 'a path in use under the previews: the next name');
rmdir(ZFSM_PREVIEW_ROOT."/tank/data-switched-$day-2");
same('tank/data-switched-2023-11-15', zfsmSwitchPlan('tank/data@b', $now + 86400)['aside'], 'named for its day');
$add('marks', array("tank/data/nob@b\t15\t15"));
$moved = zfsmSwitchPlan('tank/data@b', $now);
same(array(array('tank/data', 'tank/data/kid', 'tank/data/kid/deep', 'tank/data/nob', 'tank/data/nob/under'), false), array($moved['switched'], $moved['token'] === $token),
	'a snapshot taken since: more go back, and the token changes');
same(false, zfsmSwitchPlan('tank/data@b', $now + 86400)['token'] === $moved['token'], 'as it does with the aside\'s name');
same($moved['token'], zfsmSwitchPlan('tank/data@b', $now)['token'], 'and holds while nothing changes');
$add('datasets', array("tank/data/new\tfilesystem"));
$across = zfsmSwitchPlan('tank/data@b', $now);
same(array('no snapshot b', $moved['switched'], false), array($across['across']['tank/data/new'] ?? '', $across['switched'], $across['token'] === $moved['token']),
	'a dataset made since moves across, and the token changes');
$pool('datasets', array_values(preg_grep('/^tank\/data\/new\t/', $read('pool/datasets'), PREG_GREP_INVERT)));
// One below that is Read Only (a copy, as it gets the snapshot names of the dataset it copies) or a preview moves across, and those below it.
foreach (array(array('readonly', 'on', 'Read Only'), array(ZFSM_PREVIEW_MARK, '1', 'a snapshot preview')) as list($property, $value, $why)) {
	$set('tank/data/kid', $property, $value);
	$kept = zfsmSwitchPlan('tank/data@b', $now);
	same(array(array('tank/data', 'tank/data/nob', 'tank/data/nob/under'), $why, 'a dataset above it is left out'),
		array($kept['switched'], $kept['across']['tank/data/kid'] ?? '', $kept['across']['tank/data/kid/deep'] ?? ''), 'one below '.$why.' moves across');
	$unset('tank/data/kid', $property);
}
// An encryption root: zfs asks for its key, or reads it from its keylocation, which promote hands on, so no clone takes it; one below that is
// its own encryption root moves across, as its key is its own. One whose root is above it has no key to load.
$add('props', array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeylocation\tprompt", "tank/data/kid\tencryption\taes-256-gcm", "tank/data/kid\tencryptionroot\ttank/data",
	"tank/data/kid/deep\tencryption\taes-256-gcm", "tank/data/kid/deep\tkeylocation\tfile:///root/deep.key"));
$root = zfsmSwitchPlan('tank/data@b', $now);
same(array('prompt', array('tank/data', 'tank/data/kid', 'tank/data/nob', 'tank/data/nob/under'), 'an encryption root', array('compression' => 'zstd', 'zfs.master:takeover' => '1690000000')),
	array($root['key'], $root['switched'], $root['across']['tank/data/kid/deep'] ?? '', $root['props']['tank/data']), 'an encryption root zfs asks the key of');
$set('tank/data', 'keylocation', 'file:///root/data.key');
same('location', zfsmSwitchPlan('tank/data@b', $now)['key'], 'one whose key is in a file');
$add('props', array("tank/data\tencryptionroot\ttank"));
same('', zfsmSwitchPlan('tank/data@b', $now)['key'], 'one whose root is above it');
$pool('props', array_values(preg_grep('/^tank\/data(\/kid(\/deep)?)?\t(encryption|encryptionroot|keylocation)\t/', $read('pool/props'), PREG_GREP_INVERT)));

// Refused, each saying why.
$refused = function($snapshot) use ($now) { return zfsmSwitchPlan($snapshot, $now)['error']; };
same(array('Invalid snapshot name', 'tank is a pool\'s own dataset, which can\'t be moved aside', 'tank/vol is a volume; Rollback takes a volume back', 'tank/locked is locked. Unlock it first',
	'tank/ro is Read Only, as each copy is, and only a writable dataset can be switched', 'The mountpoint of tank/leg is legacy, and only a dataset ZFS mounts can be switched',
	'The mountpoint of tank/none is none, and only a dataset ZFS mounts can be switched', 'tank/data@gone is gone', 'tank/gone is gone'),
	array_map($refused, array('tank/data', 'tank@b', 'tank/vol@b', 'tank/locked@b', 'tank/ro@b', 'tank/leg@b', 'tank/none@b', 'tank/data@gone', 'tank/gone@b')),
	'a name that is none, a pool\'s own, a volume, locked, Read Only, legacy, no mountpoint, a snapshot gone, a dataset gone');
$set('tank/data', ZFSM_PREVIEW_MARK, '1');
$set('tank', ZFSM_SWITCH_MARK, 'away');
same('tank/data is a snapshot preview, or inside one: Keep as Dataset first', $refused('tank/data@b'), 'a preview');
$unset('tank/data', ZFSM_PREVIEW_MARK);
same('tank/data is part of a switch to an older snapshot: Switch back first', $refused('tank/data@b'), 'inside an aside: Make Permanent would destroy it');
$unset('tank', ZFSM_SWITCH_MARK);
$set('tank/data/kid', ZFSM_SWITCH_MARK, 'away');
same('tank/data/kid, below tank/data, is part of a switch to an older snapshot: Switch Back or Make Permanent first', $refused('tank/data@b'), 'an aside below: either end of its switch lifts it');
$unset('tank/data/kid', ZFSM_SWITCH_MARK);
$set('tank/data', ZFSM_SWITCH_MARK, 'to');
same('tank/data is part of a switch to an older snapshot: Switch Back or Make Permanent first', $refused('tank/data@b'), 'switched already: either end of its switch lifts it');
$unset('tank/data', ZFSM_SWITCH_MARK);
$set('tank', ZFSM_PREVIEW_MARK, '1');
same('tank/data is a snapshot preview, or inside one: Keep as Dataset first', $refused('tank/data@b'), 'inside a preview');
$unset('tank', ZFSM_PREVIEW_MARK);
$set('tank/data/kid/deep', ZFSM_SWITCH_MARK, 'to');
same('tank/data/kid/deep, below tank/data, is part of a switch to an older snapshot: Switch Back or Make Permanent first', $refused('tank/data@b'), 'one below switched already');
$unset('tank/data/kid/deep', ZFSM_SWITCH_MARK);
putenv('ZFSM_TEST_TREE_PARTIAL=tank/data/nob');
same('tank/data could not be read: cannot iterate filesystems: Input/output error', $refused('tank/data@b'), 'a read cut short');
putenv('ZFSM_TEST_TREE_PARTIAL');
putenv('ZFSM_TEST_CARRIED_FAIL=1');
same('The properties of tank/data could not be read: cannot get property for \'tank/data\': Input/output error', $refused('tank/data@b'), 'its properties unread');
putenv('ZFSM_TEST_CARRIED_FAIL');
file_put_contents($work.'/pool/unread', 'tank');
same('tank could not be read: cannot open \'tank\': Input/output error', $refused('tank/data@b'), 'the names beside it unread');
unlink($work.'/pool/unread');
$long = 'tank/data/kid/'.str_repeat('x', 236);
$add('datasets', array("$long\tfilesystem"));
$too = "What tank/data holds now would move to tank/data-switched-$day-2, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows";
same($too, $refused('tank/data@b'), 'a name too long once moved');
$pool('datasets', array_values(preg_grep('/^tank\/data\/kid\/x/', $read('pool/datasets'), PREG_GREP_INVERT)));
$add('marks', array('tank/data/kid@'.str_repeat('s', 233)."\t16\t16"));
same($too, $refused('tank/data@b'), 'a snapshot\'s name too long once moved, as zfs rename checks them');
$pool('marks', array_values(preg_grep('/^tank\/data\/kid@s/', $read('pool/marks'), PREG_GREP_INVERT)));
putenv('ZFSM_TEST_NAMES_FAIL=1');
same('The snapshots of tank/data could not be read: cannot iterate filesystems: Input/output error', $refused('tank/data@b'), 'its snapshots unread');
putenv('ZFSM_TEST_NAMES_FAIL');
$add('datasets', array_map(function($try) use ($day) { return "tank/data-switched-$day-$try\tfilesystem"; }, range(2, ZFSM_PREVIEW_TRIES)));
same("Every name from tank/data-switched-$day to -99 is taken", $refused('tank/data@b'), 'every name taken');
$pool('datasets', array_values(preg_grep('/^tank\/data(-switched-'.$day.'-|\/kid\/x)/', $read('pool/datasets'), PREG_GREP_INVERT)));
// Anything using it stops it, named: a switch unmounts it all. A process in the one below counts.
$mnt = $work.'/mnt';
mkdir($mnt.'/kid', 0700, true);
$set('tank/data', 'mountpoint', $mnt);
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $mnt.'/kid');
$pid = proc_get_status($sleeper)['pid'];
same("tank/data is in use, and a switch unmounts it and each below it. Using it now: process sleep (pid $pid) is using $mnt/kid. Stop them first", $refused('tank/data@b'), 'one in use');
proc_terminate($sleeper);
proc_close($sleeper);
same('', $refused('tank/data@b'), 'and once it is not');
$add('datasets', array("tank/data/vol\tvolume"));
mkdir($work.'/root/dev/zvol/tank/data', 0700, true);
symlink('../../../zd16', $work.'/root/dev/zvol/tank/data/vol');
mkdir($work.'/root/sys/class/block/zd16/holders/md1', 0700, true);
same(array(array('/dev/zd16 is open as /dev/md1'), ''), array(zfsmDatasetUsers('tank/data'), $refused('tank/data@b')), 'nor by a volume in use, which moves');
exec('rm -r '.escapeshellarg($work.'/root/sys/class/block/zd16').' '.escapeshellarg($work.'/root/dev/zvol'));
$unset('tank/data', 'mountpoint');

// Promote refuses an aside and each inside it, whose older snapshots the switched dataset holds; not a switched one.
runProcess('zfs', array('clone', 'tank/data@c', 'tank/aside'));
runProcess('zfs', array('create', 'tank/aside/inner'));
$set('tank/aside', ZFSM_SWITCH_MARK, 'away');
@unlink($work.'/calls.log');
same(array(array('tank/aside' => 'Nothing was promoted: tank/aside is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched'),
	array('tank/aside/inner' => 'Nothing was promoted: tank/aside/inner is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched')),
	array(promoteDataset('tank/aside')['failed'], promoteDataset('tank/aside/inner')['failed']), 'an aside, and one inside it');
same(array(), preg_grep('/^promote /', $read('calls.log')), 'nothing promoted');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=switch');
same(array('tank/aside' => 'Nothing was promoted: tank/aside could not be read: cannot get property for \'tank/aside\': Input/output error'), promoteDataset('tank/aside')['failed'], 'its mark unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
$set('tank/aside', ZFSM_SWITCH_MARK, 'to');
same('', zfsmSwitchPromoteWhy('tank/aside'), 'a switched one can be');
// And a clone of a snapshot of a switched one or of an aside: its promote would move the snapshots up to it, so the aside's origin, into it.
$held = 'Nothing was promoted: tank/aside is a clone of tank/data@c, and tank/data is part of a switch to an older snapshot: promoting it would move snapshots the switch needs into it. ';
$set('tank/data', ZFSM_SWITCH_MARK, 'to');
same(array('tank/aside' => $held.'Switch Back or Make Permanent first'), promoteDataset('tank/aside')['failed'], 'a clone of a switched one: either end of the switch lifts it');
same('', zfsmSwitchPromoteWhy('tank/aside/inner'), 'not one inside that clone, which is none');
$set('tank/data', ZFSM_SWITCH_MARK, 'away');
same(array('tank/aside' => $held.'Switch back first'), promoteDataset('tank/aside')['failed'], 'a clone of an aside: Make Permanent refuses while it is there');
same(array(), preg_grep('/^promote /', $read('calls.log')), 'neither promoted');
$unread = function($what) { return "Nothing was promoted: tank/$what could not be read: cannot get property for 'tank/$what': Input/output error"; };
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=origin');
same(array('tank/aside' => $unread('aside')), promoteDataset('tank/aside')['failed'], 'its origin unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/data');
same(array('tank/aside' => $unread('data')), promoteDataset('tank/aside')['failed'], 'its origin\'s mark unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
$unset('tank/data', ZFSM_SWITCH_MARK);
$set('tank', ZFSM_SWITCH_MARK, 'to');
same('', zfsmSwitchPromoteWhy('tank/aside'), 'one that only inherits the mark, below a switched one, has none to lose');
$unset('tank', ZFSM_SWITCH_MARK);

// Runs: a snapshot schedule skips an aside and all in it, and takes a switched dataset.
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/nob\tfilesystem", "tank/data/nob/under\tfilesystem",
	"tank/aside\tfilesystem", "tank/aside/kid\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
$pool('props', array("tank/aside\t".ZFSM_SWITCH_MARK."\taway"));
$every = array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$listed = zfsmScheduleCoverRead($cfg, 10);
same(array(array('tank' => array('tank/data', 'tank/data/kid', 'tank/data/nob', 'tank/data/nob/under')), ''), zfsmScheduleCovered($listed, $every, array($every)), 'Snapshot Every Dataset');
same(array('tank/aside is set aside by a switch to an older snapshot. Scheduled snapshots and copies skip it', 'tank/aside/kid is set aside by a switch to an older snapshot. Scheduled snapshots and copies skip it'),
	array(zfsmScheduleSnapshotNot('tank/aside', $listed), zfsmScheduleSnapshotNot('tank/aside/kid', $listed)), 'why it skips the aside');
// Copies under a dataset: one switched waits, saying so; one below it that only inherits the mark, moved across or made since, copies on.
$copies = array('id' => '0b1c2d3e', 'dataset' => 'tank/data', 'dest' => 'backup/') + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array($copies)));
// A run's code, its log line, what it told (by type, as each notification level then sends or not) and how many snapshots it took; $short: its notification's short text.
$ran = function($id, $at) use ($work, $cfg, $read, &$short) {
	@unlink($work.'/calls.log');
	$told = array();
	$code = zfsmScheduleRun($id, $cfg, $at, 0, function($title, $text, $type, $news = false, $notice = null) use (&$told, &$short) {
		$told[] = $type.': '.$text;
		$short = $notice[0] ?? null;
	});
	$logged = preg_grep('/ Schedule '.$id.': /', file(zfsmLogFile(), FILE_IGNORE_NEW_LINES));
	return array($code, preg_replace('/^.* Schedule '.$id.': /', '', (string)end($logged)), $told, count(preg_grep('/^snapshot /', $read('calls.log'))));
};
// The log writes a quote as ?, a notification as it is.
$logged_as = function($text) { return str_replace("'", '?', $text); };
$t = 1800000000;
$all = 'Scheduled copies under backup: 4 of 4 dataset(s) copied';
same(array(0, $all, array('normal: '.$all.'.'), 4), $ran('0b1c2d3e', $t), 'before the switch, each copied');
$set('tank/data/nob', ZFSM_SWITCH_MARK, 'to');
$add('datasets', array("tank/data/nob/later\tfilesystem"));
$copied = 'Scheduled copies under backup: 4 of 4 dataset(s) copied. Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (tank/data/nob)';
same(array(0, $copied, array('normal: '.$copied.'.'), 4), $ran('0b1c2d3e', $t + 3600), 'the switched one waits; the one below it and one made since copy on');
$copies = array_values(preg_grep('~^backup/~', array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets'))));
sort($copies, SORT_STRING);
same(array('backup/tank', 'backup/tank/data', 'backup/tank/data/kid', 'backup/tank/data/nob', 'backup/tank/data/nob/later', 'backup/tank/data/nob/under'), $copies, 'the copy of the one made since made');
// Under a Copy Under that never copied the switched one, those below it have no place yet: they wait with it, as no problem; one waiting below
// another, whose mark's source was not read, waits as a problem.
$under = array('id' => '0b1c2d3e', 'dataset' => 'tank/data') + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dest' => 'fresh/') + $under)));
$add('datasets', array("fresh\tfilesystem", "tank/data/kid/sub\tfilesystem"));
$set('tank/data/kid', ZFSM_SWITCH_MARK, 'to');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL=tank/data/kid');
$with = 'Scheduled copies under fresh: 1 of 2 dataset(s) copied. Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (tank/data/nob, tank/data/nob/later, tank/data/nob/under)'
	.'. Not copied yet, because the copy of the dataset above each is missing (tank/data/kid/sub). Not every dataset could be read: whether each of (tank/data/kid) is part of a switch to an older snapshot: cannot get property for \'tank/data/kid\': Input/output error';
same(array(1, $logged_as($with), array('warning: '.$with.'.'), 1), $ran('0b1c2d3e', $t + 4500), 'those below the switched one, under a new Copy Under');
same('1 of 2 datasets copied to fresh. Not every dataset could be read. Not copied: tank/data/kid/sub. Skipped: tank/data/nob and 2 more', $short, 'its short text tells the one not copied from those a switch leaves out');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL');
$unset('tank/data/kid', ZFSM_SWITCH_MARK);
$pool('datasets', array_values(preg_grep('~^tank/data/kid/sub\t~', $read('pool/datasets'), PREG_GREP_INVERT)));
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dest' => 'backup/') + $under)));
// Where each mark comes from unread: those marked wait, said as not read.
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL=1');
$unsure = 'Scheduled copies under backup: 2 of 2 dataset(s) copied. Not every dataset could be read: whether each of (tank/data/nob, tank/data/nob/later, tank/data/nob/under) is part of a switch to an older snapshot: cannot iterate filesystems: Input/output error';
same(array(1, $logged_as($unsure), array('warning: '.$unsure.'.'), 2), $ran('0b1c2d3e', $t + 5400), 'the marks\' sources unread');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL');
foreach (array('tank/data', 'tank/data/kid', 'tank/data/nob/under', 'tank/data/nob/later') as $switched) $set($switched, ZFSM_SWITCH_MARK, 'to');
$held = 'Scheduled copies under backup: 0 of 0 dataset(s) copied. Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (tank/data, tank/data/kid, tank/data/nob, and 2 more)';
same(array(0, $held, array('skipped: '.$held.'.'), 0), $ran('0b1c2d3e', $t + 7200), 'all switched: told as skipped, and no snapshot taken');
// A repeat set in Replicate of a switched one waits too, and goes once the switch is over; one that only inherits the mark sends.
$repeat = array('id' => '0c1d2e3f', 'dataset' => 'tank/data', 'dest' => 'backup/data') + $every;
$below = array('id' => '0c1d2e40', 'dataset' => 'tank/data/kid', 'dest' => 'backup/kid') + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array($repeat, $below)));
$waits = 'Replication of tank/data to backup/data not started: tank/data is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back or made permanent';
same(array(0, $waits, array('skipped: '.$waits.'.'), 0), $ran('0c1d2e3f', $t + 10800), 'a repeat of a switched dataset');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL=tank/data');
$unsure = 'Replication of tank/data to backup/data not started: whether tank/data is part of a switch to an older snapshot could not be read: cannot get property for \'tank/data\': Input/output error';
same(array(1, $logged_as($unsure), array('warning: '.$unsure.'.'), 0), $ran('0c1d2e3f', $t + 14400), 'its mark\'s source unread');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL');
$unset('tank/data/kid', ZFSM_SWITCH_MARK);
same(array(0, 1), array(zfsmScheduleRun('0c1d2e40', $cfg, $t + 18000), count(preg_grep('/^send -P -v -L tank\/data\/kid@/', $read('calls.log')))), 'one below that only inherits the mark sends');
$unset('tank/data', ZFSM_SWITCH_MARK);
same(array(0, 1, array('backup/data')), array(zfsmScheduleRun('0c1d2e3f', $cfg, $t + 21600), count(preg_grep('/^send -P -v -L tank\/data@/', $read('calls.log'))),
	array_values(preg_grep('~^backup/data$~', array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets'))))), 'and once it is not, it sends');

// The run, on a pool of its own: tank/data and kid/deep below it go back to b (kid with its own mountpoint), the rest move across.
$fresh = function($kidplace = '/mnt/kidplace') use ($pool) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/kid/deep\tfilesystem", "tank/data/nob\tfilesystem",
		"tank/data/nob/under\tfilesystem", "tank/data/vol\tvolume", "tank/data/layer\tfilesystem", "tank/data/shut\tfilesystem"));
	$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data#b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2", "tank/data/kid@c\t5\t3",
		"tank/data/kid/deep@b\t6\t2", "tank/data/nob@c\t7\t3", "tank/data/layer@b\t8\t2", "tank/data/shut@b\t9\t2"));
	$pool('props', array("tank/data\tcompression\tzstd", "tank/data/kid\tmountpoint\t$kidplace", "tank/data/layer\tmountpoint\tlegacy", "tank/data/shut\tencryption\taes-256-gcm",
		"tank/data/shut\tkeystatus\tunavailable", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/kid/deep\tmounted\tyes", "tank/data/nob\tmounted\tyes",
		"tank/data/nob/under\tmounted\tyes", "tank/data/layer\tmounted\tyes"));
	$pool('holds', array());
};
// Each dataset with its origin, its own switch mark and mountpoint, and whether it is mounted; then each snapshot and bookmark.
$state = function() use ($read) {
	$props = array();
	foreach ($read('pool/props') as $line) {
		$parts = explode("\t", $line);
		$props[$parts[0]][$parts[1]] = $parts[2];
	}
	$rows = array();
	foreach ($read('pool/datasets') as $line) {
		$name = explode("\t", $line)[0];
		$own = $props[$name] ?? array();
		$rows[] = implode(' ', array($name, $own['origin'] ?? '-', $own[ZFSM_SWITCH_MARK] ?? '-', $own['mountpoint'] ?? '-', $own['mounted'] ?? 'no'));
	}
	$marks = array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/marks'));
	sort($rows, SORT_STRING);
	sort($marks, SORT_STRING);
	return array_merge($rows, $marks);
};
$fresh();
$start = $state();
$aside = "tank/data-switched-$day";
$path = ZFSM_PREVIEW_ROOT.'/'.$aside;
$token = zfsmSwitchPlan('tank/data@b', $now)['token'];
// Refused before any change: a token from another review, the plan's own refusals, a replication running (its locks let go).
@unlink($work.'/calls.log');
same(array(array('tank/data@b' => 'What this would switch has changed since you reviewed it. Nothing was switched; please review it again.'),
	array('tank/data@x' => 'Nothing was switched: tank/data@x is gone'), array('tank' => 'Invalid snapshot name')),
	array(zfsmSwitchRun('tank/data@b', 'stale', $now)['failed'], zfsmSwitchRun('tank/data@x', $token, $now)['failed'], zfsmSwitchRun('tank', $token, $now)['failed']), 'refused');
same(array(array(), $start), array(array_values(preg_grep('/^(?!list |get )/', $read('calls.log'))), $state()), 'and zfs only read');
$lock = zfsmJobLock(zfsmJobLockFile('tank/data/kid', 'replicate'), false);
$busy = zfsmSwitchRun('tank/data@b', $token, $now);
zfsmJobUnlock($lock);
$loose = zfsmJobLock(zfsmJobLockFile('tank/data', 'replicate'), false);
same(array(array('tank/data@b' => 'Nothing was switched: a replication of tank/data/kid is running'), true, $start), array($busy['failed'], is_resource($loose), $state()), 'a replication below it running');
zfsmJobUnlock($loose);
// Each step that fails undoes all before it, newest first, saying why: the pool as it was, each mounted again. zfs's busy, with who uses it.
$nobody = '. No process using it could be found; a reboot may clear a stale mount';
foreach (array(
	array('ZFSM_TEST_UNMOUNT_FAIL=tank/data/kid', "cannot unmount '/mnt/tank/data/kid': pool or dataset is busy$nobody", 'one busy'),
	array('ZFSM_TEST_SET_FAIL=tank/data', "cannot set property for 'tank/data': permission denied", 'the aside\'s mountpoint'),
	array("ZFSM_TEST_RENAME_FAIL=tank/data ZFSM_TEST_MKDIR=$path", "cannot rename 'tank/data': dataset is busy$nobody", 'the rename aside, its folder removed'),
	array('ZFSM_TEST_SET_FAIL_PROP='.ZFSM_SWITCH_MARK, "cannot set property for '$aside': permission denied", 'the aside\'s mark'),
	array('ZFSM_TEST_CLONE_FAIL=tank/data/kid', "cannot create 'tank/data/kid': out of space", 'a clone'),
	array('ZFSM_TEST_CLONE_UNMOUNTED=tank/data/kid/deep ZFSM_TEST_CLONE_OLD=1', "cannot mount '/mnt/kidplace/deep': directory is not empty; filesystem successfully created, but not mounted",
		'a clone made but not mounted, as zfs before OpenZFS 2.4 says'),
	array('ZFSM_TEST_PROMOTE_FAIL=tank/data/kid', "cannot promote 'tank/data/kid': permission denied", 'a promote'),
	array("ZFSM_TEST_RENAME_FAIL=$aside/shut", "cannot rename '$aside/shut': dataset is busy$nobody", 'a move across, after two moved'),
	array("ZFSM_TEST_RENAME_UNMOUNTED=$aside/nob", "cannot mount '/mnt/tank/data/nob': mountpoint is not a directory", 'a move across made but not mounted'),
	// It can't be mounted after the undo either: said, the rest as it was.
	array('ZFSM_TEST_CLONE_UNMOUNTED=tank/data/kid/deep ZFSM_TEST_MOUNT_FAIL=tank/data/kid/deep', "tank/data/kid/deep could not be mounted: cannot mount '/mnt/tank/data/kid/deep': directory is not empty",
		'one that can\'t be mounted at the end', ", but tank/data/kid/deep could not be mounted: cannot mount '/mnt/tank/data/kid/deep': directory is not empty",
		str_replace('tank/data/kid/deep - - - yes', 'tank/data/kid/deep - - - no', $start)),
	array('ZFSM_TEST_PREVIEW_GET_FAIL=mounted', 'whether each is mounted could not be read: cannot get property: Input/output error', 'mounts unread at the end',
		', but whether each is mounted could not be read: cannot get property: Input/output error'),
) as $case) {
	list($env, $why, $what) = $case;
	$fresh();
	$vars = explode(' ', $env);
	foreach ($vars as $var) putenv($var);
	$answer = zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now);
	foreach ($vars as $var) putenv(strstr($var, '=', true));
	same(array(array('tank/data@b' => $why.'. Nothing was switched'.($case[3] ?? '')), $case[4] ?? $start, false, array()), array($answer['failed'], $state(), is_dir($path),
		array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))), $what.': undone, none hidden under another\'s mount');
}
// kid's own path in the dataset's: the aside's mountpoints undone, newest first, mount kid before the dataset.
foreach (array(array('ZFSM_TEST_RENAME_FAIL=tank/data', "cannot rename 'tank/data': dataset is busy$nobody", 'the rename aside'),
	array('ZFSM_TEST_CLONE_FAIL=tank/data/kid', "cannot create 'tank/data/kid': out of space", 'a clone')) as list($env, $why, $what)) {
	$fresh('/mnt/tank/data/kidplace');
	$before = $state();
	putenv($env);
	$answer = zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now);
	putenv(strstr($env, '=', true));
	same(array(array('tank/data@b' => $why.'. Nothing was switched'), $before, array()), array($answer['failed'], $state(), array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))),
		$what.', kid\'s path in the dataset\'s: undone, none hidden');
}
// An undo of a mountpoint unmounts what zfs mounted: one that can't be unmounted stops the rest, and is named.
$fresh();
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/data/kid');
$why = zfsmSwitchUndo(array(array('run' => array('promote', 'tank/data'), 'input' => null), array('run' => array('set', 'mountpoint=/mnt/kidplace', 'tank/data/kid'), 'input' => null)), 'cannot', array('folders' => array(), 'mounted' => array(), 'back' => ''));
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same("cannot. Undoing it stopped at tank/data/kid (zfs unmount: cannot unmount '/mnt/tank/data/kid': pool or dataset is busy), and what the switch did before that is not undone",
	$why, 'an unmount after an undo that fails, named');
// The undo removes the folder zfs's mount made for the aside (one stands in for it), so its name is free again.
mkdir($path, 0700, true);
same(array('cannot. Nothing was switched', array('.', '..')), array(zfsmSwitchUndo(array(), 'cannot', array('folders' => array($path), 'mounted' => array(), 'back' => '')), scandir(ZFSM_PREVIEW_ROOT)),
	'the aside\'s folder removed, and the empty one above it');
// zfs's busy names who uses the dataset of the step that failed, which need not be the one switched (a move across renames one in the aside).
$fresh();
mkdir($work.'/nobplace');
$set('tank/data/nob', 'mountpoint', $work.'/nobplace');
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $work.'/nobplace');
$pid = proc_get_status($sleeper)['pid'];
putenv('ZFSM_TEST_RENAME_FAIL=tank/data/nob');
$why = zfsmSwitchSteps(array(array('run' => array('rename', 'tank/data/nob', 'tank/data/nob2'))), array(), array('folders' => array(), 'mounted' => array(), 'back' => ''));
putenv('ZFSM_TEST_RENAME_FAIL');
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/data/nob');
$note = zfsmSwitchUndo(array(array('run' => array('unmount', 'tank/data/nob'), 'input' => null, 'left' => 'Left')), 'Why', array('folders' => array(), 'mounted' => array(), 'back' => ''));
$over = array();
$went = zfsmSwitchSteps(array(array('run' => array('unmount', 'tank/data/nob'), 'left' => 'Left')), array(), array('folders' => array(), 'mounted' => array(), 'back' => ''), $over);
putenv('ZFSM_TEST_UNMOUNT_FAIL');
proc_terminate($sleeper);
proc_close($sleeper);
same("Why. Nothing was switched. Left: cannot unmount '/mnt/tank/data/nob': pool or dataset is busy. Using it now: process sleep (pid $pid) is using $work/nobplace.", $note, 'what an undo leaves: who uses it');
same(array('', array("Left: cannot unmount '/mnt/tank/data/nob': pool or dataset is busy. Using it now: process sleep (pid $pid) is using $work/nobplace.")), array($went, $over), 'and what a switch that goes on leaves: nothing to try again');
same("cannot rename 'tank/data/nob': dataset is busy. Using it now: process sleep (pid $pid) is using $work/nobplace. Stop what uses it, then try again. Nothing was switched", $why, 'busy: who uses the step\'s dataset');
// An undo that fails stops the rest, and is named: a rename's by the dataset it would move.
foreach (array('ZFSM_TEST_DESTROY_FAIL=tank/data' => "tank/data (zfs destroy: cannot destroy 'tank/data': Input/output error)",
	"ZFSM_TEST_RENAME_FAIL=$aside" => "$aside (zfs rename: cannot rename '$aside': dataset is busy)") as $env => $stopped) {
	$fresh();
	putenv('ZFSM_TEST_PROMOTE_FAIL=tank/data/kid');
	putenv($env);
	$answer = zfsmSwitchRun('tank/data@b', $token, $now);
	putenv('ZFSM_TEST_PROMOTE_FAIL');
	putenv(strstr($env, '=', true));
	same(array('tank/data@b' => "cannot promote 'tank/data/kid': permission denied. Undoing it stopped at $stopped, and what the switch did before that is not undone"), $answer['failed'], 'an undo that fails');
}
same(array("$aside - - $path yes"), array_values(preg_grep('/^'.preg_quote($aside, '/').' /', $state())), 'and the aside is left');
// Switched: each that had b back at it, a clone promoted, with what it set itself and the mark; what they held aside, mounted under the
// previews, never a share; those across moved back.
$fresh();
$switched = "Switched to tank/data@b. What tank/data held until now is in $aside, at $path. Scheduled ZFS copies of each dataset switched wait until it is switched back or made permanent.";
same(array('succeeded' => array('tank/data@b' => $switched), 'failed' => array()), zfsmSwitchRun('tank/data@b', $token, $now), 'switched');
$once = array('tank - - - no', 'tank/data - to - yes', "$aside tank/data@b away $path yes", "$aside/kid tank/data/kid@b - $path/kid yes", "$aside/kid/deep tank/data/kid/deep@b - - yes",
	'tank/data/kid - to /mnt/kidplace yes', 'tank/data/kid/deep - to - yes', 'tank/data/layer - - legacy yes', 'tank/data/nob - - - yes', 'tank/data/nob/under - - - yes',
	'tank/data/shut - - - no', 'tank/data/vol - - - no',
	'tank/data#b', "$aside/kid@c", "$aside@c", 'tank/data/kid/deep@b', 'tank/data/kid@b', 'tank/data/layer@b', 'tank/data/nob@c', 'tank/data/shut@b', 'tank/data@a', 'tank/data@b');
same(array_merge($once, array('zstd')), array_merge($state(), array(getDatasetProperty('tank', 'tank/data', 'compression'))), 'the pool once switched');
// OpenZFS 2.1, whose zfs set mounts only one it found mounted: the end mounts each, switched or undone.
putenv('ZFSM_TEST_REMOUNT_OLD=1');
$fresh();
same(array(array('tank/data@b' => $switched), $once), array(zfsmSwitchRun('tank/data@b', $token, $now)['succeeded'], $state()), 'OpenZFS 2.1: switched, each mounted');
$fresh();
putenv('ZFSM_TEST_PROMOTE_FAIL=tank/data/kid');
same(array(array('tank/data@b' => "cannot promote 'tank/data/kid': permission denied. Nothing was switched"), $start), array(zfsmSwitchRun('tank/data@b', $token, $now)['failed'], $state()),
	'OpenZFS 2.1: a promote that fails, undone, each mounted again');
putenv('ZFSM_TEST_PROMOTE_FAIL');
putenv('ZFSM_TEST_REMOUNT_OLD');
// One whose mountpoint is none (Edit Dataset sets it) keeps it, aside too, neither mounted: on OpenZFS 2.1 too, which mounts one that was none
// once a mountpoint is set (cl_waslegacy).
$none = str_replace(array("$aside/kid/deep tank/data/kid/deep@b - - yes", 'tank/data/kid/deep - to - yes'), array("$aside/kid/deep tank/data/kid/deep@b - none no", 'tank/data/kid/deep - to none no'), $once);
foreach (array('' => '', 'ZFSM_TEST_REMOUNT_OLD=1' => ', on OpenZFS 2.1') as $env => $on) {
	$fresh();
	$pool('props', array_values(preg_grep('/^tank\/data\/kid\/deep\tmounted\t/', $read('pool/props'), PREG_GREP_INVERT)));
	$add('props', array("tank/data/kid/deep\tmountpoint\tnone"));
	if ($env !== '') putenv($env);
	same(array(array('tank/data@b' => $switched), $none, array()), array(zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['succeeded'], $state(),
		array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))), "one whose mountpoint is none: switched, none hidden$on");
	if ($env !== '') putenv(strstr($env, '=', true));
}
// Their mountpoints unread at the end: each is mounted all the same.
$fresh();
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=mountpoint');
same(array(array('tank/data@b' => $switched), $once), array(zfsmSwitchRun('tank/data@b', $token, $now)['succeeded'], $state()), 'mountpoints unread at the end: switched, each mounted');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');

// One zfs set does not mount (canmount=noauto): the end mounts the aside where the answer says it is, or the switch is undone. zfs set mounted
// the aside's kid before the aside, so it is unmounted first: mounted after it, the aside would hide it (the fake stacks mounts as the kernel does).
foreach (array(
	array('', array('tank/data@b' => $switched), 'switched'),
	array("ZFSM_TEST_MOUNT_FAIL=$aside", "$aside could not be mounted: cannot mount '/mnt/$aside': directory is not empty", 'its aside not mounted, undone'),
	array("ZFSM_TEST_UNMOUNT_FAIL=$aside/kid", "$aside/kid could not be unmounted: cannot unmount '/mnt/$aside/kid': pool or dataset is busy", 'its kid not unmounted, undone'),
) as list($env, $said, $what)) {
	$fresh();
	$set('tank/data', 'canmount', 'noauto');
	if ($env !== '') putenv($env);
	$answer = zfsmSwitchRun('tank/data@b', $token, $now);
	if ($env !== '') putenv(strstr($env, '=', true));
	same(is_array($said) ? array('succeeded' => $said, 'failed' => array()) : array('succeeded' => array(), 'failed' => array('tank/data@b' => $said.'. Nothing was switched')),
		$answer, 'canmount noauto: '.$what);
	same($env !== '' ? $start : "$aside tank/data@b away $path yes", $env !== '' ? $state() : $state()[2], 'and the pool');
	same(array(), array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props'))), 'and none hidden under another\'s mount');
}

// One not mounted, as canmount is off: the switch neither mounts it nor its aside, and so names no path for it.
$fresh();
$pool('props', array_values(preg_grep('/^tank\/data\tmounted\t/', $read('pool/props'), PREG_GREP_INVERT)));
$add('props', array("tank/data\tcanmount\toff"));
same(array(array('tank/data@b' => "Switched to tank/data@b. What tank/data held until now is in $aside. Scheduled ZFS copies of each dataset switched wait until it is switched back or made permanent."),
	array('tank/data - to - no', "$aside tank/data@b away $path no")), array(zfsmSwitchRun('tank/data@b', $token, $now)['succeeded'], array_slice($state(), 1, 2)), 'canmount off: switched, its aside named by its name only');

// An encryption root: its passphrase checked before any change, or its keylocation read; its key loaded again once promoted. A step that fails, the load
// too, undoes the switch, each key as it was. layer, mounted legacy, would hold the key the switch unloads (switch_key_test.php): unmounted here.
$root = function($location) use ($fresh, $add) {
	$fresh();
	$add('props', array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeylocation\t$location", "tank/data/layer\tmounted\tno"));
	foreach (array('tank/data/kid', 'tank/data/kid/deep', 'tank/data/nob', 'tank/data/nob/under', 'tank/data/layer') as $below) $add('props', array("$below\tencryption\taes-256-gcm", "$below\tencryptionroot\ttank/data"));
};
// Each filesystem's encryption root, key status and key location, as zfs gives them.
$keys = function() use ($read) {
	$rows = array();
	foreach ($read('pool/datasets') as $line) {
		list($name, $type) = explode("\t", $line);
		if ($type !== 'filesystem') continue;
		$get = function($property) use ($name) { return trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name))['output']); };
		$rows[] = implode(' ', array($name, $get('encryptionroot'), $get('keystatus'), $get('keylocation')));
	}
	sort($rows, SORT_STRING);
	return $rows;
};
putenv('ZFSM_TEST_PASSPHRASE=secret');
$root('prompt');
$was = array($state(), $keys());
@unlink($work.'/calls.log');
same(array(array('tank/data@b' => 'Nothing was switched: tank/data is an encryption root, and a switch must load its key again: enter its passphrase'),
	array('tank/data@b' => "Nothing was switched: Key load error: Incorrect key provided for 'tank/data'."), $was),
	array(zfsmSwitchRun('tank/data@b', $token, $now)['failed'], zfsmSwitchRun('tank/data@b', $token, $now, 'wrong')['failed'], array($state(), $keys())), 'no passphrase, or a wrong one: refused');
same(array(), array_values(preg_grep('/^(?!list |get |load-key -n )/', $read('calls.log'))), 'and zfs only read, and checked the key');
$add('props', array("tank/data/layer\tmounted\tyes"));
same(array('tank/data@b' => "Nothing was switched: tank/data/layer uses the key of tank/data, which a switch unloads, and is mounted with a legacy mountpoint, which zfs can't unmount: unmount it first"),
	zfsmSwitchRun('tank/data@b', $token, $now, 'secret')['failed'], 'one using its key mounted legacy: refused');
foreach (array(array('ZFSM_TEST_PROMOTE_FAIL=tank/data/kid', "cannot promote 'tank/data/kid': permission denied. Nothing was switched", 'a promote after the root\'s'),
	array('ZFSM_TEST_KEY_FAIL=tank/data', "Key load error: Incorrect key provided for 'tank/data'. Nothing was switched", 'the load of its key')) as list($env, $failed, $what)) {
	$root('prompt');
	putenv($env);
	$answer = zfsmSwitchRun('tank/data@b', $token, $now, 'secret');
	putenv(strstr($env, '=', true));
	same(array(array('tank/data@b' => $failed), $was), array($answer['failed'], array($state(), $keys())), 'encrypted, '.$what.' fails: undone');
}
foreach (array('prompt' => 'secret', 'file:///root/data.key' => '') as $location => $passphrase) {
	$root($location);
	@unlink($work.'/calls.log');
	same(array('succeeded' => array('tank/data@b' => $switched), 'failed' => array()), zfsmSwitchRun('tank/data@b', $token, $now, $passphrase), 'an encryption root switched, its key '.$location);
	same(array(array('load-key -n tank/data', 'load-key tank/data'), "$aside tank/data@b away $path yes", array('tank - - -', 'tank/data tank/data available '.$location, "$aside tank/data available -",
		"$aside/kid tank/data available -", "$aside/kid/deep tank/data available -", 'tank/data/kid tank/data available -', 'tank/data/kid/deep tank/data available -',
		'tank/data/layer tank/data available -', 'tank/data/nob tank/data available -', 'tank/data/nob/under tank/data available -', 'tank/data/shut tank/data/shut unavailable -')),
		array(array_values(preg_grep('/^load-key /', $read('calls.log'))), $state()[2], $keys()), 'its key checked, then loaded again, which the aside uses too');
}
putenv('ZFSM_TEST_PASSPHRASE');

echo "switch tests passed\n";
