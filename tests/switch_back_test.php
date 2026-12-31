<?php
// Switch back (include/ZFSMSwitchBack.php): its plan, review and run, of a pool switched by the real Switch run (zfsmSwitchRun) on the fake zfs's
// small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// Folders are made where an aside and a preview would mount.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);
date_default_timezone_set('UTC');

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-switch-back-'.getmypid().'-'.bin2hex(random_bytes(4));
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
$drop = function($file, $pattern) use ($pool, $read) { $pool($file, array_values(preg_grep($pattern, $read('pool/'.$file), PREG_GREP_INVERT))); };
$set = function($name, $property, $value) { runProcess('zfs', array('set', $property.'='.$value, $name)); };
$unset = function($name, $property) { runProcess('zfs', array('inherit', $property, $name)); };
$now = 1700000000;
$aside = 'tank/data-switched-2023-11-14';
$path = ZFSM_PREVIEW_ROOT.'/'.$aside;

// Switched to b: tank/data, kid (its own mountpoint) and kid/deep went back, the rest moved across, as switch_test.php's run leaves them.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/kid/deep\tfilesystem", "tank/data/nob\tfilesystem",
	"tank/data/nob/under\tfilesystem", "tank/data/vol\tvolume", "tank/data/layer\tfilesystem", "tank/data/shut\tfilesystem"));
$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data#b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2", "tank/data/kid@c\t5\t3",
	"tank/data/kid/deep@b\t6\t2", "tank/data/nob@c\t7\t3", "tank/data/layer@b\t8\t2", "tank/data/shut@b\t9\t2"));
$pool('props', array("tank/data\tcompression\tzstd", "tank/data/kid\tmountpoint\t/mnt/kidplace", "tank/data/layer\tmountpoint\tlegacy", "tank/data/shut\tencryption\taes-256-gcm",
	"tank/data/shut\tkeystatus\tunavailable", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/kid/deep\tmounted\tyes", "tank/data/nob\tmounted\tyes",
	"tank/data/nob/under\tmounted\tyes", "tank/data/layer\tmounted\tyes"));
$pool('holds', array());
// Each dataset with its origin, its own switch and preview marks and mountpoint, and whether it is mounted; each snapshot and bookmark.
$state = function() use ($read) {
	$props = array();
	foreach ($read('pool/props') as $line) {
		$parts = explode("\t", $line);
		$props[$parts[0]][$parts[1]] = $parts[2];
	}
	$rows = array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/marks'));
	foreach ($read('pool/datasets') as $line) {
		$own = $props[$name = explode("\t", $line)[0]] ?? array();
		$rows[] = implode(' ', array($name, $own['origin'] ?? '-', $own[ZFSM_SWITCH_MARK] ?? '-', $own[ZFSM_PREVIEW_MARK] ?? '-', $own['mountpoint'] ?? '-', $own['mounted'] ?? 'no'));
	}
	sort($rows, SORT_STRING);
	return $rows;
};
$start = $state();
same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], 'switched');

// The plan: those whose aside is a clone of them go back; those below one that are not stay with it; each one's own mountpoint, now and in the
// aside; the preview named for the snapshot; those ZFS mounted in both, not a legacy one; no key, as it is no encryption root. Only reads.
@unlink($work.'/calls.log');
$plan = zfsmSwitchBackPlan($aside);
$token = $plan['token'] ?? '';
unset($plan['token']);
same(array('error' => '', 'dataset' => 'tank/data', 'snapshot' => 'tank/data@b', 'aside' => $aside, 'preview' => 'tank/data-preview-b',
	'switched' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep'), 'across' => array('tank/data/layer', 'tank/data/nob', 'tank/data/shut', 'tank/data/vol'),
	'unmark' => array(), 'mountpoints' => array('tank/data' => array(null, $path), 'tank/data/kid' => array('/mnt/kidplace', "$path/kid"), 'tank/data/kid/deep' => array(null, null)),
	'mounted' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep', 'tank/data/nob', 'tank/data/nob/under', $aside, "$aside/kid", "$aside/kid/deep"), 'key' => '',
	'keyed' => array(), 'sharing' => array(), 'tops' => array('tank/data', $aside), 'used' => '', 'stops' => array()),
	$plan, 'the plan of a switch back');
same(array(1, array()), array(preg_match('/^[0-9a-f]{64}$/', $token), array_values(preg_grep('/^(?!list |get )/', $read('calls.log')))), 'a token, and zfs only read');
// The review: the plan but the mountpoints, the marks dropped, the mounts and what uses its key, which stay in the backend; its token is the plan's.
$review = zfsmSwitchBackReview($aside);
same(array(array('error', 'dataset', 'snapshot', 'aside', 'preview', 'switched', 'across', 'key', 'sharing', 'token', 'stop', 'vms', 'vm_seconds'), $token), array(array_keys($review), $review['token']), 'the review');
// The token binds which go back, which stay with it, and the preview's name.
$add('datasets', array("tank/data/new\tfilesystem"));
$made = zfsmSwitchBackPlan($aside);
same(array(array('tank/data/layer', 'tank/data/new', 'tank/data/nob', 'tank/data/shut', 'tank/data/vol'), false), array($made['across'], $made['token'] === $token),
	'one made below it while switched stays with it, and the token changes');
$drop('datasets', '/^tank\/data\/new\t/');
mkdir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b', 0700, true);
$taken = zfsmSwitchBackPlan($aside);
same(array('tank/data-preview-b-2', false), array($taken['preview'], $taken['token'] === $token), 'the preview\'s path in use: the next name, and the token changes');
rmdir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b');
same($token, zfsmSwitchBackPlan($aside)['token'], 'and it holds while nothing changes');
// One made in the aside by hand goes back with it: it neither goes back on its own nor moves.
$add('datasets', array("$aside/byhand\tfilesystem"));
$hand = zfsmSwitchBackPlan($aside);
same(array($plan['switched'], $plan['across'], $token), array($hand['switched'], $hand['across'], $hand['token']), 'one made in the aside by hand');
$drop('datasets', '/^'.preg_quote($aside, '/').'\/byhand\t/');
// A mountpoint set while switched is the one the dataset gets back, a tab in it as a path can hold; one inherited in the aside is null there.
$set('tank/data/kid/deep', 'mountpoint', "/mnt/deep\tplace");
same(array("/mnt/deep\tplace", null), zfsmSwitchBackPlan($aside)['mountpoints']['tank/data/kid/deep'], 'a mountpoint set while switched, with a tab');
$unset('tank/data/kid/deep', 'mountpoint');

// Refused, each saying why.
$refused = function($aside) { return zfsmSwitchBackPlan($aside)['error']; };
same(array('Invalid dataset name', 'tank/data is not set aside by a switch to an older snapshot', "$aside/kid is inside $aside, set aside by a switch to an older snapshot: Switch back on $aside",
	'tank/gone is gone'), array_map($refused, array('tank/data@b', 'tank/data', "$aside/kid", 'tank/gone')), 'a snapshot\'s name, the dataset switched, one inside the aside, one gone');
$none = ' is set aside, but no dataset was switched in its place, so there is nothing to switch back';
runProcess('zfs', array('create', 'tank/lone'));
$set('tank/lone', ZFSM_SWITCH_MARK, 'away');
same('tank/lone'.$none, $refused('tank/lone'), 'an aside that is no clone, as a switch whose undo stopped leaves one');
runProcess('zfs', array('destroy', 'tank/lone'));
$unset('tank/data', ZFSM_SWITCH_MARK);
same($aside.$none, $refused($aside), 'the dataset it is a clone of not switched');
$set('tank', ZFSM_SWITCH_MARK, 'to');
same($aside.$none, $refused($aside), 'nor only inside one switched');
$unset('tank', ZFSM_SWITCH_MARK);
$set('tank/data', ZFSM_SWITCH_MARK, 'to');
$add('props', array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeystatus\tunavailable"));
same('tank/data is locked. Unlock it first', $refused($aside), 'the dataset locked');
$drop('props', '/^tank\/data\t(encryption|keystatus)\t/');
$add('datasets', array_merge(array("tank/data-preview-b\tfilesystem"), array_map(function($try) { return "tank/data-preview-b-$try\tfilesystem"; }, range(2, ZFSM_PREVIEW_TRIES))));
same('Every preview name of tank/data@b is taken, up to -99. Discard some first', $refused($aside), 'every preview name taken');
$drop('datasets', '/^tank\/data-preview-b/');
$add('datasets', array("$aside/new\tfilesystem", "tank/data/new\tfilesystem"));
same("tank/data/new and $aside/new would both be named tank/data/new once switched back: rename one of them first", $refused($aside),
	'one made in the aside by hand where one made below the dataset would move back');
$drop('datasets', '/\/new\t/');
// A snapshot of one switched, taken while switched: 250 characters, 260 once tank/data is named tank/data-preview-b.
$add('marks', array('tank/data/kid@'.str_repeat('x', 236)."\t10\t4"));
same('What tank/data holds now would move to tank/data-preview-b, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows',
	$refused($aside), 'a name too long once moved');
$drop('marks', '/^tank\/data\/kid@x/');
// One across moves into the aside first, so its names count there, not in the preview: 240 characters, 250 in the preview, 260 in the aside; then 248,
// too long in the preview too, where it no longer goes.
$across = "What tank/data/nob holds now would move to $aside/nob, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows";
foreach (array(226 => 'a name across too long once in the aside', 234 => 'and only the aside counts for it') as $length => $message) {
	$add('datasets', array('tank/data/nob/'.str_repeat('x', $length)."\tfilesystem"));
	same($across, $refused($aside), $message);
	$drop('datasets', '/^tank\/data\/nob\/x/');
}
// And the aside's, once it takes the dataset's name back: the dataset renamed longer while switched, a name in the aside 250 characters long.
$long = 'tank/'.str_repeat('d', 40);
runProcess('zfs', array('rename', 'tank/data', $long));
$add('datasets', array("$aside/".str_repeat('x', 220)."\tfilesystem"));
same("What $aside holds now would move to $long, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows",
	$refused($aside), 'a name in the aside too long once it has the dataset\'s name');
$drop('datasets', '/^'.preg_quote($aside, '/').'\/x/');
runProcess('zfs', array('rename', $long, 'tank/data'));
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=1');
same("$aside could not be read: cannot get property for '$aside': Input/output error", $refused($aside), 'the aside unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
putenv('ZFSM_TEST_TREE_PARTIAL=tank/data/nob');
same('tank/data could not be read: cannot iterate filesystems: Input/output error', $refused($aside), 'the dataset\'s tree cut short');
putenv('ZFSM_TEST_TREE_PARTIAL');
file_put_contents($work.'/pool/unread', 'tank');
same('tank could not be read: cannot open \'tank\': Input/output error', $refused($aside), 'the names beside it unread');
unlink($work.'/pool/unread');
putenv('ZFSM_TEST_NAMES_FAIL=1');
same('The snapshots of tank/data could not be read: cannot iterate filesystems: Input/output error', $refused($aside), 'its snapshots unread');
putenv('ZFSM_TEST_NAMES_FAIL');
// Anything using either stops it, named: a switch back unmounts both. A process in the aside, under the previews, counts.
$users = function($where, $named) use ($refused, $aside) {
	$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $where);
	$pid = proc_get_status($sleeper)['pid'];
	same("$named is in use, and Switch back unmounts it and each below it. Using it now: process sleep (pid $pid) is using $where. Stop them first", $refused($aside), $named.' in use');
	proc_terminate($sleeper);
	proc_close($sleeper);
};
mkdir($path, 0700, true);
$users($path, $aside);
rmdir($path);
mkdir($work.'/mnt');
$set('tank/data', 'mountpoint', $work.'/mnt');
$users($work.'/mnt', 'tank/data');
$unset('tank/data', 'mountpoint');
same('', $refused($aside), 'and once nothing is');

// While switched, zfs renames (a dataset, the snapshot), destroys and clones: a part of the aside pairs with the one it is a clone of, as zfs
// names its origin now, and only with one the switch marked.
$saved = array_map($read, array('pool/datasets', 'pool/marks', 'pool/props', 'pool/holds'));
$restore = function() use ($pool, $saved) { foreach (array('datasets', 'marks', 'props', 'holds') as $i => $file) $pool($file, $saved[$i]); };
runProcess('zfs', array('rename', 'tank/data@b', 'tank/data@b2'));
$moved = zfsmSwitchBackPlan($aside);
same(array('', 'tank/data@b2', 'tank/data-preview-b2', $plan['switched'], $plan['across']), array($moved['error'], $moved['snapshot'] ?? '', $moved['preview'] ?? '',
	$moved['switched'] ?? array(), $moved['across'] ?? array()), 'the snapshot switched to renamed, on the dataset only: each still goes back');
$restore();
$what = function($origin, $moved, $rename) { return "What $origin held before its switch is in $moved, and their names no longer match: first rename $origin to $rename"; };
runProcess('zfs', array('rename', 'tank/data/kid', 'tank/data/kid2'));
same($what('tank/data/kid2', "$aside/kid", "tank/data/kid, or $aside/kid to $aside/kid2"), $refused($aside), 'one switched renamed while switched');
$restore();
runProcess('zfs', array('rename', "$aside/kid", "$aside/kid9"));
same($what('tank/data/kid', "$aside/kid9", "tank/data/kid9, or $aside/kid9 to $aside/kid"), $refused($aside), 'its part of the aside renamed');
$restore();
runProcess('zfs', array('rename', 'tank/data/kid', 'tank/kid'));
same($what('tank/kid', "$aside/kid", 'tank/data/kid'), $refused($aside), 'one switched renamed out of the dataset');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=switch');
same("tank/kid could not be read: cannot get property for 'tank/kid': Input/output error", $refused($aside), 'and its mark unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
$restore();
same(0, runProcess('zfs', array('destroy', '-r', "$aside/kid/deep"))['code'], 'its part of the aside destroyed');
$gone = zfsmSwitchBackPlan($aside);
same(array('', array('tank/data', 'tank/data/kid'), array('tank/data/kid/deep', 'tank/data/layer', 'tank/data/nob', 'tank/data/shut', 'tank/data/vol'), array('tank/data/kid/deep')),
	array($gone['error'], $gone['switched'] ?? array(), $gone['across'] ?? array(), $gone['unmark'] ?? array()), 'its part of the aside destroyed: it stays with the dataset, its mark dropped');
runProcess('zfs', array('create', "$aside/kid/deep"));
same("tank/data/kid/deep and $aside/kid/deep would both be named tank/data/kid/deep once switched back: rename one of them first", $refused($aside),
	'and one made by hand in its place, no clone of it, is not taken for it');
$restore();
// Another switch's, renamed into the dataset while both are switched: moved across like any other, its mark kept for its own switch.
runProcess('zfs', array('create', 'tank/other'));
runProcess('zfs', array('snapshot', 'tank/other@y'));
runProcess('zfs', array('snapshot', 'tank/other@z'));
same(array(), zfsmSwitchRun('tank/other@y', zfsmSwitchPlan('tank/other@y', $now)['token'], $now)['failed'], 'another switched');
runProcess('zfs', array('rename', 'tank/other', 'tank/data/other'));
$theirs = zfsmSwitchBackPlan($aside);
same(array('', array(), true), array($theirs['error'], $theirs['unmark'] ?? null, in_array('tank/data/other', $theirs['across'] ?? array(), true)),
	'another switch\'s renamed into the dataset: moved across, its mark kept');
$restore();
runProcess('zfs', array('clone', 'tank/data/layer@b', "$aside/layer"));
same("tank/data/layer and $aside/layer would both be named tank/data/layer once switched back: rename one of them first", $refused($aside),
	'a clone in the aside of one never switched is not taken for its part');
$restore();
runProcess('zfs', array('rename', $aside, 'tank/data/old'));
same('tank/data/old is inside tank/data, and Switch back renames both: rename tank/data/old out of it first', $refused('tank/data/old'), 'the aside moved inside the dataset');
$restore();
runProcess('zfs', array('rename', 'tank/data', "$aside/data"));
same("$aside/data is inside $aside, and Switch back renames both: rename $aside/data out of it first", $refused($aside), 'the dataset moved inside the aside');
$restore();
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/data');
same("tank/data could not be read: cannot get property for 'tank/data': Input/output error", $refused($aside), 'the dataset unread, the aside read');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
same('', $refused($aside), 'and as it was');

// Destroy refuses what Switch back needs, before its dry run: the dataset switched and one switched below it, the aside and one inside it, one
// holding the aside; its confirm too, zfs only read. One that only inherits the mark, moved across or made while switched, goes.
$first = function($name) { return "$name is part of a switch to an older snapshot: Switch Back or Make Permanent first"; };
@unlink($work.'/calls.log');
same(array($first('tank/data'), $first('tank/data/kid/deep'), $first($aside), $first("$aside/kid"), array('tank/data' => $first('tank/data'))),
	array(zfsmDestroyPreview('tank/data', 1)['error'], zfsmDestroyPreview('tank/data/kid/deep', 0)['error'], zfsmDestroyPreview($aside, 1)['error'],
		zfsmDestroyPreview("$aside/kid", 0)['error'], zfsmDestroyReviewed('tank/data', 1, 'any')['failed']), 'the dataset switched, one below it, the aside, one inside it, and a confirm');
same(array(), array_values(preg_grep('/^(?!get )/', $read('calls.log'))), 'zfs only read the marks');
runProcess('zfs', array('create', 'tank/box'));
runProcess('zfs', array('rename', $aside, 'tank/box/aside'));
same('tank/box/aside, below tank/box, is part of a switch to an older snapshot: Switch Back or Make Permanent first', zfsmDestroyPreview('tank/box', 1)['error'], 'one holding the aside');
$restore();
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=tank/data/nob');
same("tank/data/nob could not be read: cannot get property for 'tank/data/nob': Input/output error", zfsmDestroyPreview('tank/data/nob', 1)['error'], 'the marks unread: refused');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
runProcess('zfs', array('create', 'tank/data/new'));
$across = zfsmDestroyPreview('tank/data/nob', 1);
$new = zfsmDestroyPreview('tank/data/new', 0);
same(array('', true, '', true), array($across['error'], $across['can_proceed'], $new['error'], $new['can_proceed']), 'one moved across with one below it, and one made while switched, can go');
same(array(array('tank/data/new'), array()), array(array_keys(zfsmDestroyReviewed('tank/data/new', 0, $new['token'])['succeeded']), preg_grep('/^tank\/data\/new\t/', $read('pool/datasets'))), 'and goes');
// The snapshot switched to: its review stops at its clone, the aside.
$snapshot = zfsmDestroyPreview('tank/data@b', 0);
same(array('', array("$aside (from tank/data@b)"), false), array($snapshot['error'], $snapshot['clones'], $snapshot['can_proceed']), 'the snapshot switched to');
$restore();

// The run. Refused before any change: a token from another review, the plan's refusals, a replication running (the locks it took let go).
$switched = $state();
$later = $now + 86400;
$preview = 'tank/data-preview-b';
$at = ZFSM_PREVIEW_ROOT.'/'.$preview;
$back = function($env = '') use ($aside, $later) {
	$vars = $env === '' ? array() : explode(' ', $env);
	foreach ($vars as $var) putenv($var);
	$answer = zfsmSwitchBackRun($aside, zfsmSwitchBackPlan($aside)['token'] ?? '', $later);
	foreach ($vars as $var) putenv(strstr($var, '=', true));
	return $answer;
};
@unlink($work.'/calls.log');
same(array(array($aside => 'What this would switch back has changed since you reviewed it. Nothing was switched back; please review it again.'),
	array('tank/data' => 'Nothing was switched back: tank/data is not set aside by a switch to an older snapshot'), array('tank/data@b' => 'Invalid dataset name')),
	array(zfsmSwitchBackRun($aside, 'stale', $later)['failed'], zfsmSwitchBackRun('tank/data', $token, $later)['failed'], zfsmSwitchBackRun('tank/data@b', $token, $later)['failed']), 'refused');
same(array(array(), $switched), array(array_values(preg_grep('/^(?!list |get )/', $read('calls.log'))), $state()), 'and zfs only read');
$lock = zfsmJobLock(zfsmJobLockFile("$aside/kid", 'replicate'), false);
$busy = $back();
zfsmJobUnlock($lock);
$loose = zfsmJobLock(zfsmJobLockFile('tank/data', 'replicate'), false);
same(array(array($aside => "Nothing was switched back: a replication of $aside/kid is running"), true, $switched), array($busy['failed'], is_resource($loose), $state()), 'a replication in the aside running');
zfsmJobUnlock($loose);
$lock = zfsmJobLock(zfsmJobLockFile('tank/data/nob', 'replicate'), false);
$busy = $back();
zfsmJobUnlock($lock);
same(array(array($aside => 'Nothing was switched back: a replication of tank/data/nob is running'), $switched), array($busy['failed'], $state()), 'and one in the dataset');
// Each step that fails undoes all before it, newest first, saying why: the pool as switched, each mounted again. One whose undo fails is named.
$nobody = '. No process using it could be found; a reboot may clear a stale mount';
foreach (array(
	array('ZFSM_TEST_UNMOUNT_FAIL=tank/data/kid', "cannot unmount '/mnt/tank/data/kid': pool or dataset is busy$nobody", 'one busy'),
	array("ZFSM_TEST_PROMOTE_FAIL=$aside/kid", "cannot promote '$aside/kid': permission denied", 'a promote back'),
	array('ZFSM_TEST_SET_FAIL=tank/data', "cannot set property for 'tank/data': permission denied", 'the preview\'s mountpoint'),
	array('ZFSM_TEST_INHERIT_FAIL=tank/data/kid', "cannot inherit mountpoint for 'tank/data/kid': permission denied", 'the preview\'s mountpoint below it'),
	array("ZFSM_TEST_RENAME_FAIL=tank/data ZFSM_TEST_MKDIR=$at", "cannot rename 'tank/data': dataset is busy$nobody", 'the rename to the preview, its folder removed'),
	array('ZFSM_TEST_SET_FAIL_PROP='.ZFSM_PREVIEW_MARK, "cannot set property for '$preview': permission denied", 'the preview\'s mark'),
	array("ZFSM_TEST_RENAME_FAIL=$aside", "cannot rename '$aside': dataset is busy$nobody", 'the aside given the dataset\'s name'),
	// The undo of a mark unmounts nothing: one busy under the preview's name stops only an unmount.
	array("ZFSM_TEST_RENAME_FAIL=$aside ZFSM_TEST_UNMOUNT_FAIL=$preview", "cannot rename '$aside': dataset is busy$nobody", 'the aside given the dataset\'s name, the preview busy'),
	array('ZFSM_TEST_RENAME_FAIL=tank/data/nob', "cannot rename 'tank/data/nob': dataset is busy$nobody", 'a move back across, into the aside'),
	array("ZFSM_TEST_REMOUNT_OLD=1 ZFSM_TEST_MOUNT_FAIL=$preview/kid", "$preview/kid could not be mounted: cannot mount '/mnt/$preview/kid': directory is not empty",
		'one that can\'t be mounted at the end, on OpenZFS 2.1'),
) as list($env, $why, $what)) {
	$answer = $back($env);
	same(array(array($aside => $why.'. Nothing was switched back'), $switched, false, array()), array($answer['failed'], $state(), is_dir($at),
		array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))), $what.': undone, none hidden under another\'s mount');
}
// kid's own path in the dataset's: the preview's mountpoints undone, newest first, mount kid before the dataset.
$set('tank/data/kid', 'mountpoint', '/mnt/tank/data/kidplace');
$under = $state();
foreach (array(
	array('ZFSM_TEST_INHERIT_FAIL=tank/data/kid', "cannot inherit mountpoint for 'tank/data/kid': permission denied", 'the preview\'s mountpoint below it'),
	array('ZFSM_TEST_RENAME_FAIL=tank/data', "cannot rename 'tank/data': dataset is busy$nobody", 'the rename to the preview'),
) as list($env, $why, $what)) {
	same(array(array($aside => $why.'. Nothing was switched back'), $under, array()), array($back($env)['failed'], $state(),
		array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))), $what.', kid\'s path in the dataset\'s: undone, none hidden');
}
$set('tank/data/kid', 'mountpoint', '/mnt/kidplace');
same($switched, $state(), 'kid\'s own path as it was');
$failed = $back('ZFSM_TEST_INHERIT_FAIL=tank/data')['failed'];
same(array($aside => "cannot inherit zfs.master:switch for 'tank/data': permission denied. Undoing it stopped at tank/data (zfs inherit: cannot inherit mountpoint for 'tank/data': "
	.'permission denied), and what the switch back did before that is not undone'), $failed, 'an undo that fails, named');
$restore();
// Switched back: the aside's parts take their places back, what they held until now a preview of the snapshot; with that discarded, the pool as
// before the switch. The aside's folders go.
mkdir("$path/kid", 0700, true);
$answer = $back();
same(array('succeeded' => array($aside => "Switched tank/data back. What it held until now is in $preview, at $at, a snapshot preview: Keep as Dataset or Discard Preview on Main."),
	'failed' => array()), $answer, 'switched back, nothing said');
$made = array("$preview tank/data@b - $later $at yes", "$preview/kid tank/data/kid@b - $later - yes", "$preview/kid/deep tank/data/kid/deep@b - $later - yes");
$expected = array_merge($start, $made);
sort($expected, SORT_STRING);
same(array($expected, false), array($state(), is_dir($path)), 'the pool as before the switch, and the preview');
same(array("$preview (from tank/data@b)"), zfsmDestroyPreview('tank/data@b', 0)['clones'], 'the snapshot\'s clone, by its new name');
same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
same($start, $state(), 'and the pool as before the switch');
same(array(array('tank/data@a', false), array('tank/data@b', false), array('tank/data@c', false)), array_map(function($row) { return array($row['name'], $row['cloned']); }, zfsmKeepSnapshots('tank/data')),
	'and Keep finds no clone of its snapshots');
// On OpenZFS 2.1, whose zfs set mounts none that is not mounted unless its mountpoint was none or legacy, and with one switched that ZFS mounts only when asked (canmount noauto): the same.
// Each is mounted at the end, after the one it is in: before it, that one's mount would hide it.
putenv('ZFSM_TEST_REMOUNT_OLD=1');
$set('tank/data/kid', 'canmount', 'noauto');
same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], 'switched on 2.1');
@unlink($work.'/calls.log');
same(array(), $back()['failed'], 'and back');
same(array('mount tank/data', "mount $preview", "mount $preview/kid", "mount $preview/kid/deep", 'mount tank/data/kid', 'mount tank/data/kid/deep', 'mount tank/data/nob',
	'mount tank/data/nob/under'), array_values(preg_grep('/^mount /', $read('calls.log'))), 'each mounted after the one it is in');
same($expected, $state(), 'the pool as before the switch, and the preview, each mounted');
same(array(), zfsmDiscardPreview($preview)['failed'], 'that preview discarded');
putenv('ZFSM_TEST_REMOUNT_OLD');
$unset('tank/data/kid', 'canmount');
// One whose mountpoint is none (Edit Dataset sets it) keeps it through the switch and back, its part in the preview too, none mounted: on
// OpenZFS 2.1 too, which mounts one that was none once a mountpoint is set (cl_waslegacy). An aside an older version mounted at its path: the same.
$drop('props', '/^tank\/data\/kid\/deep\tmounted\t/');
$add('props', array("tank/data/kid/deep\tmountpoint\tnone"));
$none = str_replace(array('tank/data/kid/deep - - - - yes', "$preview/kid/deep tank/data/kid/deep@b - $later - yes"),
	array('tank/data/kid/deep - - - none no', "$preview/kid/deep tank/data/kid/deep@b - $later none no"), $expected);
foreach (array(array('', 'switched back'), array('ZFSM_TEST_REMOUNT_OLD=1', 'on OpenZFS 2.1'), array('', 'its aside mounted at its path')) as $i => list($env, $what)) {
	if ($env !== '') putenv($env);
	same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], "none: switched, $what");
	if ($i === 2) $set("$aside/kid/deep", 'mountpoint', "$path/kid/deep");
	same(array(array(), $none, array()), array($back()['failed'], $state(), array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))),
		"one whose mountpoint is none: $what, none hidden");
	if ($env !== '') putenv(strstr($env, '=', true));
	same(array(), zfsmDiscardPreview($preview)['failed'], 'that preview discarded');
}
$drop('props', '/^tank\/data\/kid\/deep\tmountpoint\t/');
$add('props', array("tank/data/kid/deep\tmounted\tyes"));
// One given legacy while switched (Edit Dataset offers it) gets it back, its part in the preview keeps it, neither mounted.
same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], 'legacy: switched');
$set('tank/data/kid/deep', 'mountpoint', 'legacy');
same(array(array(), str_replace(' none no', ' legacy no', $none), array()), array($back()['failed'], $state(), array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))),
	'one given legacy while switched: switched back, none hidden');
same(array(), zfsmDiscardPreview($preview)['failed'], 'that preview discarded');
$unset('tank/data/kid/deep', 'mountpoint');
same($start, $state(), 'and the pool as before the switch');
// One with its own path below one whose mountpoint is none: its part in the preview gets its path below the preview, not none by inheriting.
$set('tank/data/kid', 'mountpoint', 'none');
$set('tank/data/kid/deep', 'mountpoint', '/mnt/deepplace');
$under = str_replace(array('tank/data/kid - - - /mnt/kidplace yes', 'tank/data/kid/deep - - - - yes', "$preview/kid tank/data/kid@b - $later - yes", "$preview/kid/deep tank/data/kid/deep@b - $later - yes"),
	array('tank/data/kid - - - none no', 'tank/data/kid/deep - - - /mnt/deepplace yes', "$preview/kid tank/data/kid@b - $later none no", "$preview/kid/deep tank/data/kid/deep@b - $later $at/kid/deep yes"), $expected);
foreach (array('' => '', 'ZFSM_TEST_REMOUNT_OLD=1' => ', on OpenZFS 2.1') as $env => $on) {
	if ($env !== '') putenv($env);
	same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], "below one with none: switched$on");
	same(array(array(), $under, array()), array($back()['failed'], $state(), array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', $read('pool/props')))),
		"one with its own path below one with none: switched back, its preview part mounted below the preview$on, none hidden");
	if ($env !== '') putenv(strstr($env, '=', true));
	same(array(), zfsmDiscardPreview($preview)['failed'], 'that preview discarded');
}
$set('tank/data/kid', 'mountpoint', '/mnt/kidplace');
$unset('tank/data/kid/deep', 'mountpoint');
same($start, $state(), 'and the pool as before the switch again');
// While switched: one made below the dataset and one below a switched one go back with it, a snapshot taken stays with the preview, a mountpoint
// set is the one it gets back; the folder zfs made in the aside's files for one switched with its own mountpoint goes, now the dataset's.
same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now)['failed'], 'switched again');
foreach (array(array('create', 'tank/data/new'), array('create', 'tank/data/kid/later'), array('snapshot', 'tank/data@d')) as $command) runProcess('zfs', $command);
$set('tank/data', 'mountpoint', $work.'/mnt');
$set('tank/data/kid/deep', 'mountpoint', '/mnt/deepnew');
mkdir($work.'/mnt/kid');
same(array(), $back()['failed'], 'switched back again');
$rows = preg_grep('/^tank\/data(-preview-b)?(\/[a-z\/]+)?[ @]/', $state());
same(array("tank/data - - - $work/mnt yes", "$preview tank/data@b - $later $at yes", "$preview/kid tank/data/kid@b - $later - yes", "$preview/kid/deep tank/data/kid/deep@b - $later - yes",
	"$preview@d", 'tank/data/kid - - - /mnt/kidplace yes', 'tank/data/kid/deep - - - /mnt/deepnew yes', 'tank/data/kid/later - - - - yes', 'tank/data/new - - - - yes'),
	array_values(preg_grep('/^tank\/data(-preview-b)?(\/(kid|kid\/deep|kid\/later|new))?( |@d)/', $rows)), 'those made while switched, a snapshot, mountpoints set');
same(false, is_dir($work.'/mnt/kid'), 'the folder left in the dataset\'s files');
// Kept as a dataset, the preview is no snapshot preview: its marks go.
same(array(), zfsmKeepPreview($preview)['failed'], 'the preview kept');
same(array(), preg_grep('/^'.preg_quote($preview, '/').'[ \/].* '.$later.' /', $state()), 'and no longer marked');
$restore();
// One switched whose part of the aside was destroyed goes back as one moved across, its mark dropped; undone, the mark is back.
same(0, runProcess('zfs', array('destroy', '-r', "$aside/kid/deep"))['code'], 'its part of the aside destroyed');
$gone = $state();
$failed = $back("ZFSM_TEST_REMOUNT_OLD=1 ZFSM_TEST_MOUNT_FAIL=$preview/kid")['failed'];
same(array(array($aside => "$preview/kid could not be mounted: cannot mount '/mnt/$preview/kid': directory is not empty. Nothing was switched back"), $gone),
	array($failed, $state()), 'the mount at the end failing: undone');
same(array(), $back()['failed'], 'switched back without it');
same(array('tank/data/kid/deep - - - - yes'), array_values(preg_grep('/^tank\/data\/kid\/deep /', $state())), 'in the dataset, its mark dropped');
$restore();
// With the aside and its kid mounted only when asked (canmount noauto), unmounted as after a reboot: the folders zfs made for them under the
// aside's go, deepest first, and none in the files of a parent not mounted.
foreach (array($aside, "$aside/kid") as $name) $set($name, 'canmount', 'noauto');
$set("$aside/kid/deep", 'mountpoint', "$path/kid/deep");
foreach (array("$aside/kid/deep", "$aside/kid", $aside) as $name) runProcess('zfs', array('unmount', $name));
runProcess('zfs', array('mount', "$aside/kid/deep"));
$set('tank/data', 'mountpoint', $work.'/mnt2');
mkdir("$path/kid/deep", 0700, true);
mkdir($work.'/mnt2/kid', 0700, true);
same(array(), $back()['failed'], 'switched back, the aside unmounted');
same(array(array('.', '..'), true), array(scandir(ZFSM_PREVIEW_ROOT), is_dir($work.'/mnt2/kid')), 'its folders gone, and the empty one above them; the one in a parent not mounted left');
$restore();
// The aside and a part of it given a mountpoint by hand while switched: their folders there are not the switch's, and stay; the one the
// switch made for the aside goes.
$set($aside, 'mountpoint', $work.'/asideaway');
$set("$aside/kid/deep", 'mountpoint', $work.'/deepaway');
foreach (array($work.'/asideaway', $work.'/deepaway', $path) as $folder) @mkdir($folder, 0700, true);
same(array(), $back()['failed'], 'switched back, the aside and one of it moved by hand');
same(array(true, true, false), array(is_dir($work.'/asideaway'), is_dir($work.'/deepaway'), is_dir($path)), 'their folders left, the switch\'s gone');
$restore();

// An encryption root: zfs asks for its key, or reads it from its keylocation, which the switch's promote handed to it; one whose root is above
// it has no key to load.
$add('props', array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeylocation\tprompt"));
same('prompt', zfsmSwitchBackPlan($aside)['key'], 'an encryption root zfs asks the key of');
$set('tank/data', 'keylocation', 'file:///root/data.key');
same('location', zfsmSwitchBackPlan($aside)['key'], 'one whose key is in a file');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=mark');
same("tank/data could not be read: cannot get property for 'tank/data': Input/output error", $refused($aside), 'its key location unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
$add('props', array("tank/data\tencryptionroot\ttank"));
same('', zfsmSwitchBackPlan($aside)['key'], 'one whose root is above it');

echo "switch back tests passed\n";
