<?php
// Make Permanent (include/ZFSMSwitchPermanent.php): its plan, review and run, of a pool switched by the real Switch run (zfsmSwitchRun) on the fake zfs's
// small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// Folders are made where an aside mounts.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);
date_default_timezone_set('UTC');

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-switch-permanent-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
symlink('/proc', $work.'/root/proc');
// Make Permanent drops the aside's schedules; update_cron does nothing.
mkdir($work.'/root/usr/local/sbin', 0700, true);
file_put_contents($work.'/root/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($work.'/root/usr/local/sbin/update_cron', 0755);
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$add = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, implode("\n", $lines)."\n", FILE_APPEND); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$zfs = function(...$args) { return runProcess('zfs', $args); };
$now = 1700000000;
$aside = 'tank/data-switched-2023-11-14';
$path = ZFSM_PREVIEW_ROOT.'/'.$aside;

// switch_back_test.php's pool: tank/data, kid and kid/deep go back to b, the rest moves across.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/kid/deep\tfilesystem", "tank/data/nob\tfilesystem",
	"tank/data/nob/under\tfilesystem", "tank/data/vol\tvolume", "tank/data/layer\tfilesystem", "tank/data/shut\tfilesystem"));
$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data#b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2", "tank/data/kid@c\t5\t3",
	"tank/data/kid/deep@b\t6\t2", "tank/data/nob@c\t7\t3", "tank/data/layer@b\t8\t2", "tank/data/shut@b\t9\t2"));
$pool('props', array("tank/data\tcompression\tzstd", "tank/data/kid\tmountpoint\t/mnt/kidplace", "tank/data/layer\tmountpoint\tlegacy", "tank/data/shut\tencryption\taes-256-gcm",
	"tank/data/shut\tkeystatus\tunavailable", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/kid/deep\tmounted\tyes", "tank/data/nob\tmounted\tyes",
	"tank/data/nob/under\tmounted\tyes", "tank/data/layer\tmounted\tyes"));
$pool('holds', array());
same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], 'switched');
$saved = array_map(function($file) use ($read) { return $read('pool/'.$file); }, array('datasets', 'marks', 'props', 'holds'));
$restore = function() use ($pool, $saved) { foreach (array('datasets', 'marks', 'props', 'holds') as $i => $file) $pool($file, $saved[$i]); };

// The plan: the aside and each below it, with their snapshots (those newer than b: what the dataset held before the switch), go; the marks of the
// three switched go; no hold to release. Only reads.
@unlink($work.'/calls.log');
$plan = zfsmSwitchPermanentPlan($aside);
$token = $plan['token'] ?? '';
unset($plan['token']);
same(array('error' => '', 'dataset' => 'tank/data', 'snapshot' => 'tank/data@b', 'aside' => $aside, 'datasets' => array($aside, "$aside/kid", "$aside/kid/deep"),
	'snapshots' => array("$aside@c", "$aside/kid@c"), 'reclaim' => 4096.0, 'unmark' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep'), 'release' => array(),
	'marks' => array(), 'copies' => array(), 'by_hand' => array(), 'tops' => array($aside), 'used' => '', 'stops' => array()), $plan, 'the plan of Make Permanent');
same(1, preg_match('/^[0-9a-f]{64}$/', $token), 'with a token');
same(array(), array_values(preg_grep('/^(?!list |get |holds )/', $read('calls.log'))), 'zfs only read');
$review = zfsmSwitchPermanentReview($aside);
same(array('error', 'dataset', 'snapshot', 'aside', 'datasets', 'snapshots', 'reclaim', 'copies', 'by_hand', 'token', 'stop', 'vms', 'vm_seconds'), array_keys($review), 'the review: all but the marks and holds');
same($token, $review['token'], 'with the same token');

// The token changes with what goes and what it drops, not with the bytes it frees.
$zfs('snapshot', "$aside/kid/deep@byhand");
same(array(array("$aside@c", "$aside/kid@c", "$aside/kid/deep@byhand"), false), array(zfsmSwitchPermanentPlan($aside)['snapshots'], zfsmSwitchPermanentPlan($aside)['token'] === $token),
	'a snapshot taken in the aside: listed, and the token changes');
$zfs('destroy', "$aside/kid/deep@byhand");
$zfs('inherit', ZFSM_SWITCH_MARK, 'tank/data/kid/deep');
same(array(array('tank/data', 'tank/data/kid'), false), array(zfsmSwitchPermanentPlan($aside)['unmark'], zfsmSwitchPermanentPlan($aside)['token'] === $token),
	'a mark gone: not dropped again, and the token changes');
$restore();
same($token, zfsmSwitchPermanentPlan($aside)['token'], 'and as it was');
putenv('ZFSM_TEST_USED_FAIL=1');
same(array('', null, $token), array_values(array_intersect_key(zfsmSwitchPermanentPlan($aside), array('error' => 1, 'reclaim' => 1, 'token' => 1))), 'what it frees unread: unknown, the token the same');
putenv('ZFSM_TEST_USED_FAIL');

// Each copy a zfsm_ bookmark in the aside names gets a mark on the dataset switched at that place, of its snapshot there: here, on a server, of a part
// below. Not another tool's, nor one on the dataset, nor one in a part of the aside no switch paired with a dataset there; one there already is not made again.
list($hd, $hb, $hk, $he) = array_map('bin2hex', array('backup/data', 'box@pool/x', 'backup/data/kid', 'backup/else'));
$bookmarks = array("$aside#zfsm_{$hd}_c\t3\t3", "$aside#zfsm_{$hb}_c\t3\t3", "$aside/kid#zfsm_{$hk}_c\t5\t3",
	"$aside#zfsm_ab_daily\t3\t3", 'tank/data#zfsm_'.bin2hex('backup/old')."_a\t1\t1");
$add('marks', $bookmarks);
$rolls = array(array('tank/data@b', "tank/data#zfsmr_$hd"), array('tank/data@b', "tank/data#zfsmr_$hb"),
	array('tank/data/kid@b', "tank/data/kid#zfsmr_$hk"));
$copies = array('backup/data', 'backup/data/kid', 'pool/x on server box');
same(array($rolls, $copies, false), array(zfsmSwitchPermanentPlan($aside)['marks'], zfsmSwitchPermanentPlan($aside)['copies'], zfsmSwitchPermanentPlan($aside)['token'] === $token),
	'the copies\' marks, and the token changes');
same(array(false, $copies), array(isset(zfsmSwitchPermanentReview($aside)['marks']), zfsmSwitchPermanentReview($aside)['copies']), 'the review: where the copies are, not the marks');
// A copy on a trusted server, which rolls back nothing it is sent, is to be rolled back by hand; on a ZFS host, or a server no list names or
// a list that can't be read, one a run may roll back. The token changes when one moves between the two.
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
$where = function() use ($aside) { $plan = zfsmSwitchPermanentPlan($aside); return array($plan['copies'], $plan['by_hand'], $plan['token']); };
$unknown = $where();
same(array($copies, array()), array_slice($unknown, 0, 2), 'box named by no list: a run may roll it back');
same('', zfsmReplicaRemoteAdd('box', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), 'box is a trusted server');
$trusted = $where();
same(array(array('backup/data', 'backup/data/kid'), array('pool/x on server box'), false), array($trusted[0], $trusted[1], $trusted[2] === $unknown[2]),
	'a trusted server\'s copy: by hand, and the token changes');
same(array('pool/x on server box'), zfsmSwitchPermanentReview($aside)['by_hand'], 'and the review says so');
$marks_now = $read('pool/marks');
$hy = bin2hex('box@pool/y');
$zfs('bookmark', 'tank/data@b', "tank/data#zfsmr_$hy");
$add('marks', array("$aside#zfsm_{$hy}_c\t3\t3"));
$another = $where();
same(array($trusted[0], array('pool/x on server box', 'pool/y on server box'), false), array($another[0], $another[1], $another[2] === $trusted[2]),
	'another copy there, its mark made already: only the list by hand grows, and the token changes');
$pool('marks', $marks_now);
same(array('', ''), array(zfsmReplicaRemoteRemove('box'), zfsmReplicaHostAdd('box', '10.0.20.11', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key))), 'box made a ZFS host');
same($unknown, $where(), 'a ZFS host\'s copy: a run may roll it back');
file_put_contents($work.'/ssh/remotes.json', 'not json');
same($unknown, $where(), 'a list that can\'t be read tells nothing');
unlink($work.'/ssh/remotes.json');
same('', zfsmReplicaRemoteRemove('box', 'hosts'), 'box named by no list again');
$before = zfsmSwitchPermanentPlan($aside)['token'];
$zfs('bookmark', 'tank/data@b', "tank/data#zfsmr_$hd");
same(array(array_slice($rolls, 1), $copies, false), array(zfsmSwitchPermanentPlan($aside)['marks'], zfsmSwitchPermanentPlan($aside)['copies'], zfsmSwitchPermanentPlan($aside)['token'] === $before),
	'one there already: not made again, and the token changes');
$zfs('create', 'tank/else');
$zfs('snapshot', 'tank/else@b');
$zfs('clone', 'tank/else@b', "$aside/other");
$add('marks', array("$aside/other#zfsm_{$he}_b\t9\t9"));
same(array_slice($rolls, 1), zfsmSwitchPermanentPlan($aside)['marks'], 'nor for a clone by hand in the aside');
// An earlier Make Permanent's mark in the aside, as when switched again before its copy ran: carried to the snapshot switched to now.
$hl = bin2hex('backup/later');
$add('marks', array("$aside#zfsmr_$hl\t3\t3"));
same(array(array_merge(array_slice($rolls, 1), array(array('tank/data@b', "tank/data#zfsmr_$hl"))), array('backup/data', 'backup/data/kid', 'backup/later', 'pool/x on server box')),
	array(zfsmSwitchPermanentPlan($aside)['marks'], zfsmSwitchPermanentPlan($aside)['copies']), 'an earlier Make Permanent\'s mark: carried, its copy listed');
putenv('ZFSM_TEST_BOOKMARKS_FAIL=1');
same("The bookmarks of $aside and tank/data could not be read: cannot open 'tank/data': Input/output error", zfsmSwitchPermanentPlan($aside)['error'], 'the bookmarks unread');
putenv('ZFSM_TEST_BOOKMARKS_FAIL');
putenv("ZFSM_TEST_BOOKMARKS_PARTIAL=$aside/kid");
same("The bookmarks of $aside and tank/data could not be read: cannot iterate filesystems: Input/output error", zfsmSwitchPermanentPlan($aside)['error'], 'and some left out');
putenv('ZFSM_TEST_BOOKMARKS_PARTIAL');
$restore();

// Run again after its marks went but the aside stayed (a destroy that failed): nothing to drop, the rest as before.
foreach (array('tank/data', 'tank/data/kid', 'tank/data/kid/deep') as $name) $zfs('inherit', ZFSM_SWITCH_MARK, $name);
same(array('', array(), array($aside, "$aside/kid", "$aside/kid/deep")), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark'],
	zfsmSwitchPermanentPlan($aside)['datasets']), 'the marks gone already: it still takes the aside');
$restore();

// A part of the aside a clone of one marked outside the dataset stops it, as Switch back: renamed out while switched, or another switch's, whose
// mark it must not drop.
$zfs('rename', 'tank/data/kid', 'tank/kidout');
$moved = "What tank/kidout held before its switch is in $aside/kid, and their names no longer match: first rename tank/kidout to tank/data/kid";
same($moved, zfsmSwitchPermanentPlan($aside)['error'], 'one renamed out of the dataset');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/kidout');
same("tank/kidout could not be read: cannot get property for 'tank/kidout': Input/output error", zfsmSwitchPermanentPlan($aside)['error'], 'and its mark unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
$restore();
$zfs('create', 'tank/else');
$zfs('snapshot', 'tank/else@b');
$zfs('clone', 'tank/else@b', "$aside/other");
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'a clone by hand in the aside of one no switch marked');
$zfs('set', ZFSM_SWITCH_MARK.'=to', 'tank/else');
same("What tank/else held before its switch is in $aside/other, and their names no longer match: first rename tank/else to tank/data/other",
	zfsmSwitchPermanentPlan($aside)['error'], 'and of one another switch marked, at a snapshot of the same name');
$restore();

// Another switch's, renamed into the dataset while both are switched, keeps its mark: its own aside, not this one, is a clone of it. Renamed into
// this aside, Make Permanent would destroy it.
$zfs('create', 'tank/other');
$zfs('snapshot', 'tank/other@y');
$zfs('snapshot', 'tank/other@z');
same(array(), zfsmSwitchRun('tank/other@y', zfsmSwitchPlan('tank/other@y', $now)['token'], $now)['failed'], 'another switched');
$zfs('rename', 'tank/other', 'tank/data/other');
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'another switch\'s renamed into the dataset: its mark kept');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/other-switched-2023-11-14');
same("tank/other-switched-2023-11-14 could not be read: cannot get property for 'tank/other-switched-2023-11-14': Input/output error", zfsmSwitchPermanentPlan($aside)['error'],
	'and its aside unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
putenv('ZFSM_TEST_HELD_FAIL=1');
same("The snapshots of tank/data/other could not be read: cannot open 'tank/data/other': Input/output error", zfsmSwitchPermanentPlan($aside)['error'], 'and its snapshots unread');
putenv('ZFSM_TEST_HELD_FAIL');
// A clone made with Clone in an aside makes nothing that switch's: one of it in this aside, one of a part of this switch in the other's.
$zfs('snapshot', 'tank/data/other@extra');
same(0, $zfs('clone', 'tank/data/other@extra', "$aside/extra")['code'], 'a clone of it in this aside');
same(0, $zfs('clone', 'tank/data/kid@b', 'tank/other-switched-2023-11-14/kid')['code'], 'a clone of a part of this switch in the other\'s aside');
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'and clones in the asides: its mark kept, this switch\'s dropped');
same(array(0, 0), array($zfs('destroy', "$aside/extra")['code'], $zfs('destroy', 'tank/other-switched-2023-11-14/kid')['code']), 'those clones destroyed');
// Below one whose part of the aside is gone: only each one's own snapshots tell whose it is.
$zfs('rename', 'tank/data/other', 'tank/data/kid/deep/other');
$zfs('destroy', '-r', "$aside/kid/deep");
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'and moved below one whose part of the aside is gone: that one\'s mark dropped, its own kept');
same(0, $zfs('clone', 'tank/data/kid/deep@b', "$aside/deep")['code'], 'a clone in this aside of the one whose part is gone');
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'and its mark still dropped');
$zfs('rename', 'tank/data/kid/deep/other', "$aside/other");
same("$aside/other is inside $aside, which Make Permanent destroys: rename $aside/other out of it first", zfsmSwitchPermanentPlan($aside)['error'], 'and renamed into the aside');
$restore();
// A part of the aside destroyed by hand: its mark still goes, as Switch back's does.
same(0, $zfs('destroy', '-r', "$aside/kid/deep")['code'], 'a part of the aside destroyed');
same(array('', array('tank/data', 'tank/data/kid', 'tank/data/kid/deep')), array(zfsmSwitchPermanentPlan($aside)['error'], zfsmSwitchPermanentPlan($aside)['unmark']),
	'its mark dropped');
$restore();

// The holds a copy's stopped run left are listed to release; any other hold stops it, as zfs destroys no held snapshot; holds unread stop it.
$zfs('hold', ZFSM_KEEP_HOLD.'0123456789abcdef', "$aside/kid@c");
same(array(array(array("$aside/kid@c", ZFSM_KEEP_HOLD.'0123456789abcdef')), false), array(zfsmSwitchPermanentPlan($aside)['release'], zfsmSwitchPermanentPlan($aside)['token'] === $token),
	'a copy\'s hold: to release, and the token changes');
$zfs('hold', 'mine', "$aside/kid@c");
same("$aside/kid@c has a hold of another tool, mine, and Make Permanent destroys it: release that hold first", zfsmSwitchPermanentPlan($aside)['error'], 'another tool\'s hold beside it');
$zfs('release', 'mine', "$aside/kid@c");
$zfs('hold', ZFSM_HOLD, "$aside/kid@c");
same("$aside/kid@c is held, and Make Permanent destroys it: release its hold in Snapshots Admin first", zfsmSwitchPermanentPlan($aside)['error'], 'Snapshots Admin\'s hold');
putenv('ZFSM_TEST_HOLDS_READ_FAIL=1');
same("The holds on the snapshots of $aside could not be read: cannot get holds for '$aside/kid@c': permission denied", zfsmSwitchPermanentPlan($aside)['error'], 'holds unread');
putenv('ZFSM_TEST_HOLDS_READ_FAIL');
$restore();

// Refused, each saying why.
$refused = function($aside) { return zfsmSwitchPermanentPlan($aside)['error']; };
same(array('Invalid dataset name', 'tank/data is not set aside by a switch to an older snapshot', "$aside/kid is inside $aside, set aside by a switch to an older snapshot: Make Permanent on $aside",
	'tank/gone is gone'), array_map($refused, array('tank/data@b', 'tank/data', "$aside/kid", 'tank/gone')), 'a snapshot\'s name, the dataset switched, one inside the aside, one gone');
$zfs('create', 'tank/lone');
$zfs('set', ZFSM_SWITCH_MARK.'=away', 'tank/lone');
same('tank/lone is set aside, but no dataset was switched in its place, so there is nothing to make permanent', $refused('tank/lone'), 'an aside that is no clone');
$restore();
$zfs('rename', 'tank/data', "$aside/data");
same("$aside/data is inside $aside, which Make Permanent destroys: rename $aside/data out of it first", $refused($aside), 'the dataset switched moved into its aside');
$zfs('inherit', ZFSM_SWITCH_MARK, "$aside/data");
same("$aside/data is inside $aside, which Make Permanent destroys: rename $aside/data out of it first", $refused($aside), 'and so with its mark gone already');
$restore();
$zfs('rename', 'tank/data/kid', "$aside/kidin");
same("What $aside/kidin held before its switch is in $aside/kid, and their names no longer match: first rename $aside/kidin to tank/data/kid", $refused($aside),
	'one switched below it moved into the aside');
$restore();
$zfs('rename', $aside, 'tank/data/held');
$zfs('rename', 'tank/data/kid', 'tank/data/held/kidin');
same('tank/data/held/kidin is inside tank/data/held, which Make Permanent destroys: rename tank/data/held/kidin out of it first', $refused('tank/data/held'),
	'and so with the aside moved into the dataset');
$restore();
$zfs('clone', "$aside@c", 'tank/peek');
same("$aside@c has a clone, tank/peek; discard or destroy that first", $refused($aside), 'a clone of a snapshot it destroys, outside it');
$restore();
putenv('ZFSM_TEST_PREVIEW_GET_FAIL='.$aside);
same("$aside could not be read: cannot get property for '$aside': Input/output error", $refused($aside), 'the aside unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/data');
same("tank/data could not be read: cannot get property for 'tank/data': Input/output error", $refused($aside), 'the dataset unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
putenv('ZFSM_TEST_HELD_FAIL=1');
same("The snapshots of $aside could not be read: cannot open '$aside': Input/output error", $refused($aside), 'its snapshots unread');
putenv('ZFSM_TEST_HELD_FAIL');
// Anything using the aside stops it, named: zfs unmounts it to destroy it.
mkdir($path, 0700, true);
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $path);
$pid = proc_get_status($sleeper)['pid'];
same("$aside is in use, and Make Permanent unmounts it and each below it. Using it now: process sleep (pid $pid) is using $path. Stop them first", $refused($aside), 'the aside in use');
proc_terminate($sleeper);
proc_close($sleeper);
same('', $refused($aside), 'and as it was');

// The run. Refused before any change: a token from another review, one that is no aside, a replication of a part of either running (the locks it
// took let go). zfs only reads.
$state = function() use ($read) {
	$rows = array_merge($read('pool/datasets'), $read('pool/marks'), $read('pool/holds'), preg_grep('/\t'.preg_quote(ZFSM_SWITCH_MARK, '/').'\t/', $read('pool/props')));
	sort($rows, SORT_STRING);
	return $rows;
};
// $rows less those of $name and each below it, as datasets, snapshots, holds or marks.
$but = function($rows, ...$names) {
	foreach ($names as $name) $rows = preg_grep('~^'.preg_quote($name, '~').'[\t/@#]~', $rows, PREG_GREP_INVERT);
	return array_values($rows);
};
$permanent = function($env = '') use ($aside) {
	$vars = $env === '' ? array() : explode(' ', $env);
	foreach ($vars as $var) putenv($var);
	$answer = zfsmSwitchPermanentRun($aside, zfsmSwitchPermanentPlan($aside)['token'] ?? '');
	foreach ($vars as $var) putenv(strstr($var, '=', true));
	return $answer;
};
$waits = function() { return zfsmSwitchCopyWaits('tank/data', zfsmScheduleListed(zfsmScheduleCoverRead(array('snap_prefix' => '', 'snap_pattern' => 'YmdHis'), 10))[0]['tank/data']); };
same(array('tank/data is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back or made permanent', null), $waits(), 'while switched, its copies wait');
$switched = $state();
@unlink($work.'/calls.log');
same(array(array($aside => 'What Make Permanent would do has changed since you reviewed it. Nothing was made permanent; please review it again.'),
	array('tank/data' => 'Nothing was made permanent: tank/data is not set aside by a switch to an older snapshot'), array('tank/data@b' => 'Nothing was made permanent: Invalid dataset name')),
	array(zfsmSwitchPermanentRun($aside, 'stale')['failed'], zfsmSwitchPermanentRun('tank/data', $token)['failed'], zfsmSwitchPermanentRun('tank/data@b', $token)['failed']), 'the run refused');
same(array(array(), $switched), array(array_values(preg_grep('/^(?!list |get |holds )/', $read('calls.log'))), $state()), 'and zfs only read');
$lock = zfsmJobLock(zfsmJobLockFile("$aside/kid", 'replicate'), false);
$busy = $permanent();
zfsmJobUnlock($lock);
$loose = zfsmJobLock(zfsmJobLockFile('tank/data', 'replicate'), false);
same(array(array($aside => "Nothing was made permanent: a replication of $aside/kid is running"), true, $switched), array($busy['failed'], is_resource($loose), $state()),
	'a replication in the aside running: the dataset\'s locks let go');
zfsmJobUnlock($loose);
$lock = zfsmJobLock(zfsmJobLockFile('tank/data/nob', 'replicate'), false);
same(array(array($aside => 'Nothing was made permanent: a replication of tank/data/nob is running'), $switched), array($permanent()['failed'], $state()), 'and one in the dataset');
zfsmJobUnlock($lock);
// Planned again under the locks: what came since the review stops it too.
$review = zfsmSwitchPermanentReview($aside)['token'];
$zfs('clone', "$aside@c", 'tank/peek');
same(array($aside => "Nothing was made permanent: $aside@c has a clone, tank/peek; discard or destroy that first"), zfsmSwitchPermanentRun($aside, $review)['failed'], 'a clone made since the review');
$zfs('destroy', 'tank/peek');
same($switched, $state(), 'and nothing changed');
// The aside moved into the dataset, or the dataset into the aside: one in the other's tree is locked once, with it.
$zfs('rename', $aside, 'tank/data/held');
putenv('ZFSM_TEST_INHERIT_FAIL=tank/data/kid/deep');
same(array('tank/data/kid/deep' => "cannot inherit zfs.master:switch for 'tank/data/kid/deep': permission denied. Make Permanent again finishes it"),
	zfsmSwitchPermanentRun('tank/data/held', zfsmSwitchPermanentPlan('tank/data/held')['token'] ?? '')['failed'], 'the aside moved into the dataset: past the locks, to its first step');
putenv('ZFSM_TEST_INHERIT_FAIL');
$restore();
$zfs('rename', 'tank/data', "$aside/data");
same(array($aside => "Nothing was made permanent: $aside/data is inside $aside, which Make Permanent destroys: rename $aside/data out of it first"),
	zfsmSwitchPermanentRun($aside, 'stale')['failed'], 'the dataset moved into the aside: the plan\'s refusal');
$restore();
same($switched, $state(), 'and as it was');

// A step that fails stops the rest, named, with what ran before it done, as a destroy has no undo; Make Permanent again takes what is left.
$add('marks', array_slice($bookmarks, 0, 3));
$zfs('hold', ZFSM_KEEP_HOLD.'0123456789abcdef', "$aside/kid@c");
$held = $state();
same(array(array("$aside/kid@c" => "cannot release hold from snapshot '$aside/kid@c': permission denied. Make Permanent again finishes it"), $held),
	array($permanent('ZFSM_TEST_RELEASE_FAIL=1')['failed'], $state()), 'a hold it could not release: nothing changed');
$mark = function($name) { return "$name\t".ZFSM_SWITCH_MARK."\tto"; };
$released = array_values(preg_grep('~^'.preg_quote("$aside/kid@c\t".ZFSM_KEEP_HOLD, '~').'~', $held, PREG_GREP_INVERT));
same(array(array('tank/data' => "cannot create bookmark 'tank/data#zfsmr_$hd': permission denied. Make Permanent again finishes it"), $released),
	array($permanent('ZFSM_TEST_BOOKMARK_FAIL=1')['failed'], $state()), 'a copy\'s mark it could not make: the hold released, no mark made');
$marked = array_merge($released, array("tank/data#zfsmr_$hd\t2\t2", "tank/data#zfsmr_$hb\t2\t2", "tank/data/kid#zfsmr_$hk\t4\t2"));
sort($marked, SORT_STRING);
same(array(array('tank/data/kid' => "cannot inherit zfs.master:switch for 'tank/data/kid': permission denied. Make Permanent again finishes it"),
	array_values(array_diff($marked, array($mark('tank/data/kid/deep'))))), array($permanent('ZFSM_TEST_INHERIT_FAIL=tank/data/kid')['failed'], $state()),
	'a switch mark it could not drop: the hold released, the copies\' marks made of the snapshot switched to, and the switch mark below it dropped first, the aside kept');
$unmarked = array_values(array_diff($marked, array_map($mark, array('tank/data', 'tank/data/kid', 'tank/data/kid/deep'))));
same(array(array("$aside/kid" => "cannot destroy '$aside/kid': Input/output error. Make Permanent again finishes it"), $but($unmarked, "$aside@c", "$aside/kid@c", "$aside/kid/deep"),
	array($aside, "$aside/kid"), array()), array($permanent("ZFSM_TEST_DESTROY_FAIL=$aside/kid")['failed'], $state(), zfsmSwitchPermanentReview($aside)['datasets'],
	zfsmSwitchPermanentReview($aside)['snapshots']), 'a destroy that fails: the marks dropped, those before it destroyed, and the review shows what is left');
$left = $state();
same(array(array("$aside/kid" => "cannot unmount '$path/kid': pool or dataset is busy. No process using it could be found; a reboot may clear a stale mount. Make Permanent again finishes it"),
	$left), array($permanent("ZFSM_TEST_DESTROY_INUSE=$aside/kid")['failed'], $state()), 'one busy, said so');
$zfs('mount', "$aside/kid");
unlink($work.'/root/proc');
mkdir($work.'/root/proc/self', 0700, true);
file_put_contents($work.'/root/proc/self/mountinfo', '');
@unlink($work.'/calls.log');
$answer = $permanent("ZFSM_TEST_DESTROY_HELD=$aside/kid");
same(array(array("$aside/kid"), $left, array("mount $aside/kid")), array(array_keys($answer['failed']), $state(), array_values(preg_grep('/^mount /', $read('calls.log')))), 'one that zfs unmounted before it found it busy is mounted again');

// Made permanent: the aside and all in it gone, its folders and its schedules too; the dataset keeps the snapshot, those older and what was made while
// switched; its copies no longer wait.
$zfs('create', 'tank/data/new');
$zfs('snapshot', 'tank/data@d');
mkdir("$path/kid", 0700, true);
$every = array('server' => '', 'every' => 'daily', 'hour' => 3, 'day' => 0);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('id' => '0d0d0d01', 'dataset' => $aside, 'dest' => 'backup/a') + $every,
	array('id' => '0d0d0d02', 'dataset' => "$aside/kid", 'dest' => 'backup/k') + $every, array('id' => '0d0d0d03', 'dataset' => 'tank/data/kid', 'dest' => 'backup/d') + $every)));
same(array('succeeded' => array($aside => "Made the switch to tank/data@b permanent: $aside is destroyed, and with it what tank/data held before the switch."), 'failed' => array()),
	$permanent(), 'made permanent');
$names = function() use ($read) {
	$names = array_map(function($row) { return explode("\t", $row)[0]; }, array_merge($read('pool/datasets'), $read('pool/marks')));
	sort($names, SORT_STRING);
	return $names;
};
same(array(array('tank', 'tank/data', 'tank/data#b', "tank/data#zfsmr_$hd", "tank/data#zfsmr_$hb", 'tank/data/kid', "tank/data/kid#zfsmr_$hk", 'tank/data/kid/deep', 'tank/data/kid/deep@b',
	'tank/data/kid@b', 'tank/data/layer', 'tank/data/layer@b', 'tank/data/new', 'tank/data/nob', 'tank/data/nob/under', 'tank/data/nob@c', 'tank/data/shut', 'tank/data/shut@b', 'tank/data/vol',
	'tank/data@a', 'tank/data@b', 'tank/data@d'), array(), array()),
	array($names(), $read('pool/holds'), array_values(preg_grep('/\t'.preg_quote(ZFSM_SWITCH_MARK, '/').'\t/', $read('pool/props')))),
	'the dataset with all it holds and its copies\' marks; no aside, hold or switch mark');
same(array(false, false, array('tank/data/kid')), array(is_dir($path), is_dir("$path/kid"), array_column(json_decode(file_get_contents(zfsmScheduleFile()), true), 'dataset')),
	'the aside\'s folders and schedules gone');
same(array('', null), $waits(), 'and its copies no longer wait');
same(array($aside => "Nothing was made permanent: $aside is gone"), $permanent()['failed'], 'and nothing left to make permanent');

echo "switch permanent tests passed\n";
