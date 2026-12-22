<?php
// Switch back (include/ZFSMSwitchBack.php): its plan and review, of a pool switched by the real Switch run (zfsmSwitchRun) on the fake zfs's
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
	'mounted' => array('tank/data', 'tank/data/kid', 'tank/data/kid/deep', 'tank/data/nob', 'tank/data/nob/under', $aside, "$aside/kid", "$aside/kid/deep"), 'key' => ''),
	$plan, 'the plan of a switch back');
same(array(1, array()), array(preg_match('/^[0-9a-f]{64}$/', $token), array_values(preg_grep('/^(?!list |get )/', $read('calls.log')))), 'a token, and zfs only read');
// The review: the plan but the mountpoints and mounts, which stay in the backend; its token is the plan's.
$review = zfsmSwitchBackReview($aside);
same(array(array('error', 'dataset', 'snapshot', 'aside', 'preview', 'switched', 'across', 'key', 'token'), $token), array(array_keys($review), $review['token']), 'the review');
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
// 250 characters, 260 once tank/data is named tank/data-preview-b.
$add('datasets', array('tank/data/kid/'.str_repeat('x', 236)."\tfilesystem"));
same('What tank/data holds now would move to tank/data-preview-b, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows',
	$refused($aside), 'a name too long once moved');
$drop('datasets', '/^tank\/data\/kid\/x/');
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
$what = function($origin, $moved, $rename) { return "What $origin held before its switch is in $moved, and their names no longer match: rename $origin to $rename first"; };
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
$first = function($name) { return "$name is part of a switch to an older snapshot: Switch back first"; };
@unlink($work.'/calls.log');
same(array($first('tank/data'), $first('tank/data/kid/deep'), $first($aside), $first("$aside/kid"), array('tank/data' => $first('tank/data'))),
	array(zfsmDestroyPreview('tank/data', 1)['error'], zfsmDestroyPreview('tank/data/kid/deep', 0)['error'], zfsmDestroyPreview($aside, 1)['error'],
		zfsmDestroyPreview("$aside/kid", 0)['error'], zfsmDestroyReviewed('tank/data', 1, 'any')['failed']), 'the dataset switched, one below it, the aside, one inside it, and a confirm');
same(array(), array_values(preg_grep('/^(?!get )/', $read('calls.log'))), 'zfs only read the marks');
runProcess('zfs', array('create', 'tank/box'));
runProcess('zfs', array('rename', $aside, 'tank/box/aside'));
same('tank/box/aside, below tank/box, is part of a switch to an older snapshot: Switch back first', zfsmDestroyPreview('tank/box', 1)['error'], 'one holding the aside');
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
