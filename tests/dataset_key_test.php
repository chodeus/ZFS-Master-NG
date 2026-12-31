<?php
// Lock, Unlock (include/ZFSMKeys.php) and Edit Dataset's Can Mount as the Actions menu posts them, through the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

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

$work = sys_get_temp_dir().'/zfsm-key-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
// Each encrypted dataset => the one whose key it uses: raw, raw/inner and docs/own under tank/vault have their own, as raw copies do;
// tank/restore, tank/box/vclone (tank/vault's) and tank/rawclone (raw's) are clones made elsewhere; tank/copies/c is a copy Replicate received.
$keys = array('tank/box' => 'tank/box', 'tank/box/media' => 'tank/box', 'tank/box/vclone' => 'tank/vault', 'tank/copies/c' => 'tank/copies/c', 'tank/manual' => 'tank/manual',
	'tank/rawclone' => 'tank/vault/raw', 'tank/restore' => 'tank/vault', 'tank/vault' => 'tank/vault', 'tank/vault/a' => 'tank/vault', 'tank/vault/docs' => 'tank/vault',
	'tank/vault/docs/deep' => 'tank/vault', 'tank/vault/docs/own' => 'tank/vault/docs/own', 'tank/vault/legacy' => 'tank/vault', 'tank/vault/noauto' => 'tank/vault', 'tank/vault/none' => 'tank/vault',
	'tank/vault/off' => 'tank/vault', 'tank/vault/raw' => 'tank/vault/raw', 'tank/vault/raw/inner' => 'tank/vault/raw/inner');
$fresh = function() use ($pool, $work, $keys) {
	$pool('datasets', array_map(function($name) { return "$name\tfilesystem"; }, array_merge(array('tank', 'tank/copies', 'tank/plain'), array_keys($keys))));
	$props = array("tank/plain\tmounted\tyes", "tank/vault/a\tmountpoint\t/mnt/tank/vault/docs/a", "tank/vault/legacy\tmountpoint\tlegacy",
		"tank/vault/noauto\tcanmount\tnoauto", "tank/vault/none\tmountpoint\tnone", "tank/vault/off\tcanmount\toff", "tank/box\tmountpoint\tnone",
		"tank/box/media\tmountpoint\t/mnt/media", "tank/box/vclone\tmountpoint\t/mnt/vclone", "tank/copies\tmountpoint\tnone", "tank/copies/c\tcanmount\tnoauto",
		"tank/copies/c\tkeystatus\tunavailable", "tank/manual\tcanmount\tnoauto", "tank/manual\tkeystatus\tunavailable");
	foreach ($keys as $name => $root) {
		$props[] = "$name\tencryption\taes-256-gcm";
		$props[] = "$name\tmounted\t".(in_array($name, array('tank/vault/legacy', 'tank/vault/none', 'tank/vault/off', 'tank/box', 'tank/copies/c', 'tank/manual'), true) ? 'no' : 'yes');
		if ($root !== $name) $props[] = "$name\tencryptionroot\t$root";
	}
	$pool('props', $props);
	$pool('marks', array());
	$pool('holds', array());
	@unlink($work.'/calls.log');
	@unlink($work.'/pool/below.later');
};
$state = function($property, $names) {
	return array_combine($names, array_map(function($name) use ($property) { return rtrim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name))['output'], "\n"); }, $names));
};
$vault = array('tank/rawclone', 'tank/restore', 'tank/box/vclone', 'tank/vault', 'tank/vault/a', 'tank/vault/docs', 'tank/vault/docs/deep', 'tank/vault/noauto', 'tank/vault/raw');
$ran = function($verb) use ($work) {
	return array_values(preg_grep('/^'.preg_quote($verb, '/').' /', is_file($work.'/calls.log') ? file($work.'/calls.log', FILE_IGNORE_NEW_LINES) : array()));
};
$mounted = array('tank/vault' => 0, 'tank/restore' => 0, 'tank/vault/docs' => 0, 'tank/vault/a' => 0, 'tank/vault/docs/deep' => 0);

// A dataset using another's key: refused, naming that one, before anything runs; zfs would unmount it and say Lock worked, or refuse Unlock.
$fresh();
$refused = function($zdataset, $verb) { return array('succeeded' => array(), 'failed' => array($zdataset => "'$zdataset' uses the key of 'tank/vault': $verb 'tank/vault', which {$verb}s '$zdataset' and every dataset that uses that key")); };
same($refused('tank/vault/docs', 'lock'), lockDataset('tank/vault/docs'), 'Lock of a dataset using another key names that key\'s dataset');
same($refused('tank/restore', 'lock'), lockDataset('tank/restore'), 'Lock of a clone made elsewhere names its origin\'s key dataset');
same(array(array(), array()), array($ran('unmount'), $ran('unload-key')), 'Lock of a dataset using another key unmounts nothing and unloads no key');
same(array('tank/vault/docs' => 'yes'), $state('mounted', array('tank/vault/docs')), 'Lock of a dataset using another key leaves it mounted');
same($refused('tank/vault/docs', 'unlock'), unlockDataset('tank/vault/docs', 'secret-pass'), 'Unlock of a dataset using another key names that key\'s dataset');
same(array(), $ran('load-key'), 'Unlock of a dataset using another key loads none');

// The pool unread: said, and nothing run.
foreach (array('quiet' => 'zfs list failed (exit 1)', 'tank/vault/docs/deep' => "cannot open 'tank/vault/docs/deep': Input/output error") as $knob => $why) {
	putenv("ZFSM_TEST_BELOW_FAIL=$knob");
	same(array(lockDataset('tank/vault'), unlockDataset('tank/vault', 'secret-pass')), array_fill(0, 2, array('succeeded' => array(), 'failed' => array('tank/vault' => 'which datasets use its key could not be read: '.$why))),
		"Lock and Unlock say when the pool could not be read ($knob)");
	putenv('ZFSM_TEST_BELOW_FAIL');
}
same(array(array(), array(), array()), array($ran('unmount'), $ran('unload-key'), $ran('load-key')), 'Lock and Unlock run nothing when the pool could not be read');
same(array('succeeded' => array(), 'failed' => array('tank/plain' => "'tank/plain' is not encrypted")), lockDataset('tank/plain'), 'Lock of an unencrypted dataset says so');

// The key's own dataset: a busy one stops Lock; Lock unmounts each dataset using its key or one below, clones made elsewhere too, and
// unloads the keys; Unlock mounts again what zfs mount -a would (not noauto, off, none, legacy, or a key still locked), parent mountpoint first.
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/vault');
same(array('succeeded' => array(), 'failed' => array('tank/vault' => "cannot unmount '/mnt/tank/vault': pool or dataset is busy")), lockDataset('tank/vault'), 'Lock says what is busy');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same(array(array(), 'available'), array($ran('unload-key'), $state('keystatus', array('tank/vault'))['tank/vault']), 'Lock unloads no key when one is busy');
// A clone made elsewhere that is busy: said under its own name, with who is using it, as the admin route explains it.
$fresh();
mkdir($work.'/restore');
runProcess('zfs', array('set', 'mountpoint='.$work.'/restore', 'tank/restore'));
$holder = proc_open(array('sleep', '30'), array(), $pipes, $work.'/restore');
usleep(200000);
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/restore');
$busy = zfsmExplainBusy(lockDataset('tank/vault'), 'tank/vault');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
proc_terminate($holder);
proc_close($holder);
same(array(array('tank/restore'), 1), array(array_keys($busy['failed']), preg_match("/^cannot unmount '\\/mnt\\/tank\\/restore': pool or dataset is busy\\. Using it now: process sleep \\(pid \\d+\\) is using "
	.preg_quote($work.'/restore. Stop what uses it, then try again', '/').'$/', $busy['failed']['tank/restore'] ?? '')), 'Lock says which clone made elsewhere is busy, and what is using it');
runProcess('zfs', array('set', 'mountpoint=/mnt/tank/restore', 'tank/restore'));
// A Lock that fails leaves each mounted as it was: those it unmounted before the busy one, and all of them when a container still uses the key.
$was = array_fill_keys($vault, 'yes');
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/box/vclone');
$busy = lockDataset('tank/vault');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
same(array(array('tank/box/vclone'), true, $was, false), array(array_keys($busy['failed']), in_array('unmount -f tank/restore', $ran('unmount'), true), $state('mounted', $vault), isset($busy['said'])), 'Lock mounts again those it unmounted before the busy one');
putenv('ZFSM_TEST_KEY_FAIL=unload');
same(array(array('succeeded' => array(), 'failed' => array('tank/vault' => "Key unload error: 'tank/vault' is busy.")), $was, 'available'), array(lockDataset('tank/vault'), $state('mounted', $vault), $state('keystatus', array('tank/vault'))['tank/vault']),
	'and all of them when the key is in use');
putenv('ZFSM_TEST_MOUNT_FAIL=tank/vault');
$said = lockDataset('tank/vault')['said'];
same(array("not locked, but not mounted: cannot mount '/mnt/tank/vault': directory is not empty", "not mounted, as 'tank/vault' could not be mounted"), array($said['tank/vault'], $said['tank/vault/a']), 'one that can\'t be mounted again is said, with those in its folder');
putenv('ZFSM_TEST_MOUNT_FAIL');
// Its own key unloaded, one below it in use: that one waits for it, as with Unlock.
$fresh();
putenv('ZFSM_TEST_KEY_FAIL=unload:tank/vault/raw');
same(array('succeeded' => array(), 'failed' => array('tank/vault' => "Key unload error: 'tank/vault/raw' is busy."), 'said' => array('tank/vault/raw' => "not mounted while 'tank/vault' is locked", 'tank/vault/raw/inner' => "not mounted while 'tank/vault' is locked")),
	lockDataset('tank/vault'), 'one below with its own key in use');
putenv('ZFSM_TEST_KEY_FAIL');
$fresh();
same(array('succeeded' => array('tank/vault' => 0), 'failed' => array()), lockDataset('tank/vault'), 'Lock of a key\'s dataset works');
same(array_fill_keys($vault, 'no'), $state('mounted', $vault), 'Lock unmounts each dataset using its key or one below');
same(array_fill_keys($vault, 'unavailable'), $state('keystatus', $vault), 'Lock unloads its key and the keys below it');
same(array('succeeded' => $mounted + array('tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'), 'Unlock names each dataset it mounted, parent mountpoint first');
same(array('tank/rawclone' => 'no', 'tank/restore' => 'yes', 'tank/box/vclone' => 'yes', 'tank/vault' => 'yes', 'tank/vault/a' => 'yes', 'tank/vault/docs' => 'yes', 'tank/vault/docs/deep' => 'yes',
	'tank/vault/noauto' => 'no', 'tank/vault/raw' => 'no'), $state('mounted', $vault), 'Unlock mounts what zfs mount -a would');

// One below with its own key, unlocked first, waits for the one above it, whose mount would hide its own; its clone made elsewhere mounts.
$fresh();
lockDataset('tank/vault');
same(array('succeeded' => array('tank/vault/raw' => "unlocked; not mounted while 'tank/vault' is locked", 'tank/rawclone' => 0), 'failed' => array()), unlockDataset('tank/vault/raw', 'secret-pass'),
	'Unlock of a dataset below a locked one says it waits');
same(array('succeeded' => array('tank/vault/raw/inner' => "unlocked; not mounted while 'tank/vault' is locked"), 'failed' => array()), unlockDataset('tank/vault/raw/inner', 'secret-pass'),
	'Unlock of a dataset below an unlocked one below a locked one says it waits for the locked one');
same(array('succeeded' => array('tank/vault/docs/own' => "unlocked; not mounted while 'tank/vault' is locked"), 'failed' => array()), unlockDataset('tank/vault/docs/own', 'secret-pass'),
	'Unlock of a dataset below one using a locked key names the dataset of that key');
same(array('tank/vault/raw' => 'no', 'tank/vault/raw/inner' => 'no'), $state('mounted', array('tank/vault/raw', 'tank/vault/raw/inner')), 'Unlock of a dataset below a locked one leaves it unmounted');
same(array('succeeded' => $mounted + array('tank/vault/docs/own' => 0, 'tank/vault/raw' => 0, 'tank/vault/raw/inner' => 0, 'tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'),
	'Unlock of the one above mounts them after');
// Ones mounted already in its folder, as an earlier version's Unlock or zfs mount -a could leave them, plain not using its key: unmounted deepest
// first and mounted again after it, with raw/out that zfs unmount takes along by name (not raw/leg, legacy); none hidden under its mount.
$hidden = function() use ($work) { return array_values(preg_grep('/\tzfsm_test_hidden\tyes$/', file($work.'/pool/props', FILE_IGNORE_NEW_LINES))); };
$early = function() {
	lockDataset('tank/vault');
	runProcess('zfs', array('set', 'keystatus=available', 'mounted=yes', 'tank/vault/raw'));
};
$fresh();
$early();
runProcess('zfs', array('set', 'keystatus=available', 'tank/vault/raw/inner'));
runProcess('zfs', array('set', 'mountpoint=/mnt/tank/vault/inner', 'tank/vault/raw/inner'));
runProcess('zfs', array('set', 'mountpoint=/mnt/tank/vault/raw/plain', 'tank/plain'));
file_put_contents($work.'/pool/datasets', "tank/vault/raw/leg\tfilesystem\ntank/vault/raw/out\tfilesystem\n", FILE_APPEND);
foreach (array('leg' => 'legacy', 'out' => '/mnt/out') as $kid => $where) {
	file_put_contents($work.'/pool/props', "tank/vault/raw/$kid\tencryption\taes-256-gcm\ntank/vault/raw/$kid\tencryptionroot\ttank/vault/raw\ntank/vault/raw/$kid\tmountpoint\t$where\n"
		."tank/vault/raw/$kid\tmounted\tyes\n", FILE_APPEND);
}
$again = array('tank/plain', 'tank/vault/raw', 'tank/vault/raw/inner', 'tank/vault/raw/leg', 'tank/vault/raw/out');
same(array(array_fill_keys($again, 'yes'), array()), array($state('mounted', $again), $hidden()), 'Ones mounted in the folder of a locked dataset, none hidden yet');
same(array('succeeded' => array('tank/vault' => 0, 'tank/vault/raw/out' => 0, 'tank/rawclone' => 0) + $mounted + array('tank/vault/raw/inner' => 0, 'tank/vault/raw' => 0, 'tank/plain' => 0,
	'tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'), 'Unlock mounts again each already mounted in its folder, after it');
same(array(array_fill_keys($again, 'yes'), array()), array($state('mounted', $again), $hidden()), 'Unlock leaves each already mounted in its folder mounted, none hidden');

// One there busy: the one above stays unmounted, so none is hidden, and says which, with who uses it; another
// it unmounted there is mounted again.
$fresh();
runProcess('zfs', array('set', 'mountpoint='.$work.'/vault', 'tank/vault'));
$early();
runProcess('zfs', array('set', 'mountpoint='.$work.'/vault/plain', 'tank/plain'));
mkdir($work.'/vault/raw', 0700, true);
$holder = proc_open(array('sleep', '30'), array(), $pipes, $work.'/vault/raw');
usleep(200000);
putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/vault/raw');
$busy = unlockDataset('tank/vault', 'secret-pass');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
proc_terminate($holder);
proc_close($holder);
same(array(array('tank/rawclone' => 0, 'tank/restore' => 0, 'tank/vault/a' => 0, 'tank/box/vclone' => 0, 'tank/plain' => 0), array('tank/vault/raw', 'tank/vault', 'tank/vault/docs', 'tank/vault/docs/deep'),
	array('unlocked, but not mounted, as a dataset mounted in its folder could not be unmounted', "not mounted, as 'tank/vault' could not be mounted"), 1),
	array($busy['succeeded'], array_keys($busy['failed']), array($busy['failed']['tank/vault'] ?? '', $busy['failed']['tank/vault/docs'] ?? ''),
	preg_match("/^cannot unmount '\\/mnt\\/tank\\/vault\\/raw': pool or dataset is busy\\. Using it now: process sleep \\(pid \\d+\\) is using ".preg_quote($work.'/vault/raw', '/').'$/',
	$busy['failed']['tank/vault/raw'] ?? '')), 'Unlock with one busy in its folder mounts the rest, and says which one kept it unmounted and who uses that one');
same(array(array('tank/plain' => 'yes', 'tank/vault' => 'no', 'tank/vault/raw' => 'yes'), array(), 'available'),
	array($state('mounted', array('tank/plain', 'tank/vault', 'tank/vault/raw')), $hidden(), $state('keystatus', array('tank/vault'))['tank/vault']),
	'Unlock with one busy in its folder hides none and leaves its key loaded');

// Its own mount failing: the one unmounted there is mounted again where it was.
$fresh();
$early();
putenv('ZFSM_TEST_MOUNT_FAIL=tank/vault');
same(array('succeeded' => array('tank/rawclone' => 0, 'tank/restore' => 0, 'tank/vault/raw' => 0, 'tank/box/vclone' => 0), 'failed' => array(
	'tank/vault' => "unlocked, but not mounted: cannot mount '/mnt/tank/vault': directory is not empty", 'tank/vault/docs' => "not mounted, as 'tank/vault' could not be mounted",
	'tank/vault/a' => "not mounted, as 'tank/vault' could not be mounted", 'tank/vault/docs/deep' => "not mounted, as 'tank/vault' could not be mounted")),
	unlockDataset('tank/vault', 'secret-pass'), 'Unlock whose own mount fails mounts again the one it unmounted in its folder');
putenv('ZFSM_TEST_MOUNT_FAIL');
same(array(array('tank/vault' => 'no', 'tank/vault/raw' => 'yes'), array()), array($state('mounted', array('tank/vault', 'tank/vault/raw')), $hidden()),
	'Unlock whose own mount fails leaves the one in its folder mounted');

// One unmounted there that won't mount again is said, and so is the one inside it, left unmounted.
$fresh();
$early();
runProcess('zfs', array('set', 'keystatus=available', 'mounted=yes', 'tank/vault/raw/inner'));
putenv('ZFSM_TEST_MOUNT_FAIL=tank/vault/raw');
same(array('succeeded' => array('tank/vault' => 0, 'tank/rawclone' => 0) + $mounted + array('tank/box/vclone' => 0), 'failed' => array(
	'tank/vault/raw' => "unmounted, but not mounted again: cannot mount '/mnt/tank/vault/raw': directory is not empty",
	'tank/vault/raw/inner' => 'unmounted, and not mounted again, as the one whose folder holds it could not be mounted')),
	unlockDataset('tank/vault', 'secret-pass'), 'Unlock says which one it unmounted in its folder could not be mounted again');
putenv('ZFSM_TEST_MOUNT_FAIL');

// One of another pool there, as a mountpoint set in Edit Dataset puts it: found in the host's mounts, that pool is read once (not this one
// again, nor a pool or tmpfs mounted elsewhere) and it too is unmounted first and mounted again after; unread, Unlock says so and mounts none.
$other = function() use ($work) {
	file_put_contents($work.'/pool/datasets', "pool2\tfilesystem\npool2/media\tfilesystem\npool2/media/kid\tfilesystem\n", FILE_APPEND);
	file_put_contents($work.'/pool/props', "pool2\tmountpoint\tnone\npool2/media\tmountpoint\t/mnt/tank/vault/media\npool2/media\tmounted\tyes\npool2/media/kid\tmounted\tyes\n", FILE_APPEND);
	@mkdir($work.'/root/proc/self', 0700, true);
	@mkdir($work.'/root/var/log', 0700, true);
	file_put_contents($work.'/root/proc/self/mountinfo', "120 1 0:60 / /mnt/tank/vault/media rw shared:70 - zfs pool2/media rw\n121 120 0:61 / /mnt/tank/vault/media/kid rw shared:71 - zfs pool2/media/kid rw\n"
		."122 1 0:62 / /mnt/tank/vault/raw rw shared:72 - zfs tank/vault/raw rw\n123 1 0:63 / /mnt/pool3/x rw shared:73 - zfs pool3/x rw\n"
		."124 1 0:64 / /mnt/tank/vault/scratch rw shared:74 - tmpfs tmpfs rw\n");
	$GLOBALS['zfsm_root'] = $work.'/root';
	@unlink($work.'/calls.log');
};
$fresh();
$early();
$other();
same(array('succeeded' => array('tank/vault' => 0, 'tank/rawclone' => 0) + $mounted + array('pool2/media' => 0, 'pool2/media/kid' => 0, 'tank/vault/raw' => 0, 'tank/box/vclone' => 0),
	'failed' => array()), unlockDataset('tank/vault', 'secret-pass'), 'Unlock mounts again, after it, one of another pool mounted in its folder');
$read = array_map(function($line) { return preg_replace('/^.* -r /', '', $line); }, array_values(preg_grep('/ -r \S+$/', $ran('list'))));
same(array(array('pool2/media' => 'yes', 'pool2/media/kid' => 'yes'), array(), array('tank', 'tank', 'pool2')), array($state('mounted', array('pool2/media', 'pool2/media/kid')), $hidden(), $read),
	'Unlock reads that pool once, leaves none hidden');
$fresh();
$early();
$other();
putenv('ZFSM_TEST_BELOW_FAIL=pool2/media/kid');
same(array('succeeded' => array(), 'failed' => array('tank/vault' => "unlocked, but which datasets are mounted in its folder could not be read: cannot open 'pool2/media/kid': Input/output error")),
	unlockDataset('tank/vault', 'secret-pass'), 'Unlock says when another pool mounted in its folder could not be read');
putenv('ZFSM_TEST_BELOW_FAIL');
same(array(array('tank/vault' => 'no', 'pool2/media' => 'yes'), array()), array($state('mounted', array('tank/vault', 'pool2/media')), $hidden()),
	'Unlock with another pool unread mounts none, so none is hidden');
unlink($work.'/root/proc/self/mountinfo');
lockDataset('tank/vault');
same(array('succeeded' => array(), 'failed' => array('tank/vault' => 'unlocked, but which datasets are mounted in its folder could not be read: the mounts in /proc/self/mountinfo could not be read')),
	unlockDataset('tank/vault', 'secret-pass'), 'Unlock says when the host\'s mounts could not be read');
unset($GLOBALS['zfsm_root']);

// One set to the same folder is left as it is: whichever mounts there, the other is under it.
$fresh();
lockDataset('tank/vault');
runProcess('zfs', array('set', 'mountpoint=/mnt/tank/vault', 'tank/plain'));
runProcess('zfs', array('set', 'keystatus=available', 'mounted=yes', 'tank/vault/raw'));
same(array('succeeded' => array('tank/vault' => 0, 'tank/rawclone' => 0) + $mounted + array('tank/vault/raw' => 0, 'tank/box/vclone' => 0), 'failed' => array()),
	unlockDataset('tank/vault', 'secret-pass'), 'Unlock leaves one mounted at its own folder as it is');
same(array('tank/plain' => 'yes'), $state('mounted', array('tank/plain')), 'Unlock leaves one mounted at its own folder mounted');

// A key's dataset with no mountpoint: Lock unmounts those below mounted elsewhere and Unlock mounts them again, as zfs refuses to unmount or
// mount the dataset itself. One there using a key still locked waits for it.
$fresh();
same(array('succeeded' => array('tank/box' => 0), 'failed' => array()), lockDataset('tank/box'), 'Lock of a key\'s dataset with no mountpoint works');
same(array('tank/box' => 'unavailable', 'tank/box/media' => 'unavailable'), $state('keystatus', array('tank/box', 'tank/box/media')), 'Lock of a key\'s dataset with no mountpoint unloads its key');
same(array('tank/box' => 'no', 'tank/box/media' => 'no', 'tank/box/vclone' => 'no'), $state('mounted', array('tank/box', 'tank/box/media', 'tank/box/vclone')),
	'Lock of a key\'s dataset with no mountpoint unmounts those below');
lockDataset('tank/vault');
same(array('succeeded' => $mounted + array('tank/box/vclone' => "not mounted while 'tank/box' is locked"), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'),
	'Unlock says which one using its key waits for a locked one above it');
same(array('succeeded' => array('tank/box' => 0, 'tank/box/media' => 0, 'tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/box', 'secret-pass'), 'Unlock of a key\'s dataset with no mountpoint works');
same(array('tank/box' => 'no', 'tank/box/media' => 'yes', 'tank/box/vclone' => 'yes'), $state('mounted', array('tank/box', 'tank/box/media', 'tank/box/vclone')),
	'Unlock of a key\'s dataset with no mountpoint mounts those below');

// One noauto with a mountpoint is mounted when it is the one unlocked, as zfs mount <name> mounts it.
same(array('succeeded' => array('tank/manual' => 0), 'failed' => array()), unlockDataset('tank/manual', 'secret-pass'), 'Unlock of a noauto dataset works');
same(array('tank/manual' => 'yes'), $state('mounted', array('tank/manual')), 'Unlock of a noauto dataset mounts it');

// A raw copy, noauto with no mountpoint: unlocked and locked again, never mounted.
same(array('succeeded' => array('tank/copies/c' => 0), 'failed' => array()), unlockDataset('tank/copies/c', 'secret-pass'), 'Unlock of a copy works');
same(array('tank/copies/c' => 'no'), $state('mounted', array('tank/copies/c')), 'Unlock of a copy leaves it unmounted');
same(array('succeeded' => array('tank/copies/c' => 0), 'failed' => array()), lockDataset('tank/copies/c'), 'Lock of an unlocked copy works');
same(array('tank/copies/c' => 'unavailable'), $state('keystatus', array('tank/copies/c')), 'Lock of an unlocked copy unloads its key');

// One that won't mount is said, with those mounted inside it; a read after the key loads that fails says so and mounts none.
$inside = function($at) { return "not mounted, as '$at' could not be mounted"; };
foreach (array(array('ZFSM_TEST_MOUNT_FAIL=tank/vault/docs', array('succeeded' => array('tank/vault' => 0, 'tank/restore' => 0, 'tank/box/vclone' => 0), 'failed' => array(
		'tank/vault/docs' => "cannot mount '/mnt/tank/vault/docs': directory is not empty", 'tank/vault/a' => $inside('tank/vault/docs'), 'tank/vault/docs/deep' => $inside('tank/vault/docs'))), 'yes'),
	array('ZFSM_TEST_MOUNT_FAIL=tank/vault', array('succeeded' => array('tank/restore' => 0, 'tank/box/vclone' => 0), 'failed' => array('tank/vault' => "unlocked, but not mounted: cannot mount '/mnt/tank/vault': directory is not empty",
		'tank/vault/docs' => $inside('tank/vault'), 'tank/vault/a' => $inside('tank/vault'), 'tank/vault/docs/deep' => $inside('tank/vault'))), 'no'),
	array('ZFSM_TEST_BELOW_FAIL_LATER=tank/vault/docs/deep', array('succeeded' => array(), 'failed' => array('tank/vault' => "unlocked, but which datasets to mount could not be read: cannot open 'tank/vault/docs/deep': Input/output error")), 'no'),
	array('ZFSM_TEST_BELOW_FAIL_LATER=quiet', array('succeeded' => array(), 'failed' => array('tank/vault' => 'unlocked, but which datasets to mount could not be read: zfs list failed (exit 1)')), 'no')) as list($knob, $answer, $was)) {
	$fresh();
	lockDataset('tank/vault');
	putenv($knob);
	same($answer, unlockDataset('tank/vault', 'secret-pass'), "Unlock with $knob says what it mounted and what it could not");
	putenv(explode('=', $knob)[0]);
	same(array('tank/vault' => $was, 'tank/vault/a' => 'no', 'tank/vault/docs/deep' => 'no'), $state('mounted', array('tank/vault', 'tank/vault/a', 'tank/vault/docs/deep')),
		"Unlock with $knob mounts nothing inside one that failed");
}

// One with its own key below a clone made elsewhere, as Create Dataset makes it: zfs unmount of the clone takes it, so Unlock mounts it again.
$fresh();
file_put_contents($work.'/pool/datasets', "tank/restore/private\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/restore/private\tencryption\taes-256-gcm\ntank/restore/private\tmounted\tyes\n", FILE_APPEND);
$private = array('tank/restore/private');
same(array('succeeded' => array('tank/vault' => 0), 'failed' => array()), lockDataset('tank/vault'), 'Lock of a key\'s dataset with one below a clone made elsewhere works');
same(array(array('tank/restore/private' => 'no'), array('tank/restore/private' => 'available')), array($state('mounted', $private), $state('keystatus', $private)),
	'Lock unmounts one with its own key below a clone made elsewhere, and leaves that key loaded');
same(array('succeeded' => array('tank/vault' => 0, 'tank/restore' => 0, 'tank/restore/private' => 0, 'tank/vault/docs' => 0, 'tank/vault/a' => 0, 'tank/vault/docs/deep' => 0,
	'tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'), 'Unlock names one with its own key below a clone made elsewhere');
same(array('tank/restore/private' => 'yes'), $state('mounted', $private), 'Unlock mounts again one with its own key below a clone made elsewhere');

// Can Mount: On mounts it too, as zfs set does not, and says where, or why it is not mounted; Noauto leaves it as it is; Off unmounts it.
$back = 'tank/plain/back';
$comes = function($props = array()) use ($fresh, $work, $back) {
	$fresh();
	file_put_contents($work.'/pool/datasets', $back."\tfilesystem\n", FILE_APPEND);
	file_put_contents($work.'/pool/props', implode("\n", array_merge(array("$back\tcanmount\tnoauto", "$back\tmounted\tno"), $props))."\n", FILE_APPEND);
};
$can = function($value) use ($state, $ran, $back) {
	$answer = setDatasetProperty($back, 'canmount', $value);
	return array($answer['succeeded'], $answer['failed'], $state('canmount', array($back))[$back], $state('mounted', array($back))[$back], $ran('mount'));
};
$on = array($back => 'Can Mount is on, and it is mounted at /mnt/'.$back);
$comes();
same('noauto', getAllDatasetProperties($back, 0)['canmount'] ?? null, 'the dialog opens on what it is now');
same(array($on, array(), 'on', 'yes', array('mount '.$back)), $can('on'), 'a dataset brought back from a copy is mounted by On');
same(array($on, array(), 'on', 'yes', array('mount '.$back)), $can('on'), 'one mounted already is not mounted again');
same(array(array('canmount' => 0), array(), 'noauto', 'yes', array('mount '.$back)), $can('noauto'), 'Noauto leaves it mounted');
same(array(array('canmount' => 0), array(), 'off', 'no', array('mount '.$back)), $can('off'), 'Off unmounts it');
$comes(array("$back\treadonly\ton"));
same(array(array($back => $on[$back].'. It is Read Only: if it is a copy, the next copy into it sets Can Mount to noauto again'), array(), 'on', 'yes', array('mount '.$back)), $can('on'), 'On of what may be a copy');
foreach (array('none', 'legacy') as $where) {
	$comes(array("$back\tmountpoint\t$where"));
	same(array(array($back => 'Can Mount is on; zfs does not mount it while its mountpoint is '.$where), array(), 'on', 'no', array()), $can('on'), "On with its mountpoint $where");
}
$comes(array("$back\tencryption\taes-256-gcm", "$back\tkeystatus\tunavailable"));
same(array(array($back => "Can Mount is on; not mounted while '$back' is locked"), array(), 'on', 'no', array()), $can('on'), 'On of a locked one');
$comes(array("tank/plain\tencryption\taes-256-gcm", "tank/plain\tkeystatus\tunavailable"));
same(array(array($back => "Can Mount is on; not mounted while 'tank/plain' is locked"), array(), 'on', 'no', array()), $can('on'), 'On of one below a locked one, whose mount would hide it');
// One mounted in its folder, as one below it mounted first or left by Off: unmounted first and mounted again after, as Unlock does, so its files stay in sight.
$inside = function() use ($comes, $work, $back) {
	$comes(array("$back/kid\tmounted\tyes"));
	file_put_contents($work.'/pool/datasets', "$back/kid\tfilesystem\n", FILE_APPEND);
};
$inside();
same(array($on + array($back.'/kid' => 0), array(), 'on', 'yes', array('mount '.$back, 'mount '.$back.'/kid')), $can('on'), 'On mounts one inside its folder again after it');
same(array('unmount '.$back.'/kid'), $ran('unmount'), 'having unmounted it first');
$inside();
putenv('ZFSM_TEST_UNMOUNT_FAIL='.$back.'/kid');
list($done, $failed, $value, $mounted_now, $mounts) = $can('on');
same(array(array(), array($back.'/kid', $back), 'on', 'no', array(), 'Can Mount is on, but not mounted, as a dataset mounted in its folder could not be unmounted',
	"cannot unmount '/mnt/$back/kid': pool or dataset is busy. No process using it could be found; a reboot may clear a stale mount."),
	array($done, array_keys($failed), $value, $mounted_now, $mounts, $failed[$back], $failed[$back.'/kid']), 'one there that is busy is not hidden, and is told');
$inside();
mkdir($work.'/inside/kid', 0700, true);
runProcess('zfs', array('set', 'mountpoint='.$work.'/inside', $back));
$holder = proc_open(array('sleep', '30'), array(), $pipes, $work.'/inside/kid');
$said = $can('on')[1][$back.'/kid'];
putenv('ZFSM_TEST_UNMOUNT_FAIL');
proc_terminate($holder);
proc_close($holder);
same(1, preg_match('/ is busy\. Using it now: process sleep \(pid \d+\) is using '.preg_quote($work.'/inside/kid', '/').'$/', $said), 'and who uses it: '.$said);
$comes();
putenv('ZFSM_TEST_MOUNT_FAIL='.$back);
same(array(array(), array($back => "Can Mount is on, but not mounted: cannot mount '/mnt/$back': directory is not empty"), 'on', 'no', array('mount '.$back)), $can('on'), 'a mount that fails is told, with what was set');
putenv('ZFSM_TEST_MOUNT_FAIL');
$comes();
putenv('ZFSM_TEST_BELOW_FAIL=quiet');
same(array(array(), array($back => 'Can Mount is on, but whether it is mounted could not be read: zfs list failed (exit 1)'), 'on', 'no', array()), $can('on'), 'a pool that could not be read');
putenv('ZFSM_TEST_BELOW_FAIL');
$comes();
putenv('ZFSM_TEST_SET_FAIL=1');
same(array(array(), array('canmount' => "cannot set property for '$back': permission denied"), 'noauto', 'no', array()), $can('on'), 'a set zfs refuses mounts nothing');
putenv('ZFSM_TEST_SET_FAIL');
// Off of one in use: zfs only says busy.
$comes(array("$back\tmounted\tyes"));
putenv('ZFSM_TEST_UNMOUNT_FAIL='.$back);
same(array('canmount' => "cannot unmount '/mnt/$back': pool or dataset is busy. No process using it could be found; a reboot may clear a stale mount."), setDatasetProperty($back, 'canmount', 'off')['failed'], 'Off of a busy one says what uses it');
putenv('ZFSM_TEST_UNMOUNT_FAIL');
// Destroy with Force. $env: knobs, 'ZFSM_TEST_...' => value; $props: more of the pool's; $datasets: other ones.
$destroy = function($env = array(), $props = array(), $force = 1, $target = 'tank/data', $datasets = array()) use ($pool, $work) {
	$pool('datasets', $datasets ?: array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/child\tfilesystem", "tank/data/kept\tfilesystem", "tank/other\tfilesystem"));
	$pool('props', array_merge(array("tank/data\tmounted\tyes", "tank/data/child\tmounted\tyes", "tank/other\tmounted\tyes"), $props ?: array("tank/data/kept\tmounted\tyes")));
	$pool('marks', array("tank/data@daily\t100\t1000\t1"));
	@unlink($work.'/calls.log');
	foreach ($env as $knob => $value) putenv("$knob=$value");
	$answer = zfsmDestroyReviewed($target, $force, zfsmDestroyPreview($target, $force)['token']);
	foreach ($env as $knob => $value) putenv($knob);
	return $answer;
};
$destroyed = function() use ($ran) { return array_values(preg_grep('/^destroy -n/', $ran('destroy'), PREG_GREP_INVERT)); };
$left = array('tank/data', 'tank/data/child', 'tank/data/kept', 'tank/other');
$as_was = array_combine($left, array('yes', 'yes', 'yes', 'yes'));
// A process with mounts of its own, as a container's, that the server's unmount does not reach.
$proc = $work.'/root/proc';
@mkdir($proc.'/self', 0700, true);
file_put_contents($proc.'/self/mountinfo', '');
mkdir($proc.'/4100077/ns', 0700, true);
symlink('mnt:[4026999999]', $proc.'/4100077/ns/mnt');
file_put_contents($proc.'/4100077/comm', "db\n");
file_put_contents($proc.'/4100077/mountinfo', "90 1 0:50 / /x rw - zfs tank/data/kept rw\n");
$GLOBALS['zfsm_root'] = $work.'/root';
$answer = $destroy(array('ZFSM_TEST_DESTROY_HELD' => 'tank/data/kept'));
same(array(array('succeeded' => array(), 'failed' => array('tank/data' => 'Nothing was destroyed: it is in use. Using it now: process db (pid 4100077) has it mounted. Stop what uses it, then try again')), $as_was, array()),
	array($answer, $state('mounted', $left), $destroyed()), 'one a container holds stops the destroy before a snapshot goes, and each is mounted again');
$legacy = array("tank/data/kept\tmounted\tyes", "tank/data/kept\tmountpoint\tlegacy");
$answer = $destroy(array(), $legacy);
same(array(true, array(), array()), array(strpos($answer['failed']['tank/data'], 'Nothing was destroyed: it is in use. ') === 0, $ran('unmount'), $destroyed()), 'a legacy one held stops it too, with none unmounted: it could not be mounted again');
// A VM's mounts are a copy of the server's that follows them.
file_put_contents($proc.'/self/mountinfo', "45 1 0:2 /mnt /mnt rw shared:1 - rootfs rootfs rw\n60 45 0:50 / /mnt/kept rw shared:9 - zfs tank/data/kept rw\n");
file_put_contents($proc.'/4100077/mountinfo', "70 1 0:2 /mnt /mnt rw master:1 - rootfs rootfs rw\n71 70 0:50 / /mnt/kept rw master:9 - zfs tank/data/kept rw\n");
same(array(array('tank/data' => 0), array()), array($destroy(array(), $legacy)['succeeded'], $ran('unmount')), 'one with a copy of the server\'s mounts holds none');
mkdir($proc.'/4100077/fd', 0700);
symlink('/mnt/kept/file', $proc.'/4100077/fd/7');
same(array(array('tank/data' => 'Nothing was destroyed: it is in use. Using it now: process db (pid 4100077) is using /mnt/kept/file. Stop what uses it, then try again'), array()), array($destroy(array(), $legacy)['failed'], $destroyed()),
	'but with a file open there, as no unmount shows it');
unlink($proc.'/4100077/fd/7');
mkdir($work.'/root/sys/class/block/loop2/loop', 0700, true);
file_put_contents($work.'/root/sys/class/block/loop2/loop/backing_file', "/mnt/tank/data/child/docker.img\n");
same(array(array('tank/data' => 'Nothing was destroyed: it is in use. Using it now: this server has a disk image mounted from /mnt/tank/data/child/docker.img. Stop what uses it, then try again'), array()),
	array($destroy(array(), $legacy)['failed'], $destroyed()), 'nor with a disk image mounted from one');
same(array('tank/data' => "Nothing was destroyed: cannot unmount '/mnt/tank/data': pool or dataset is busy. Using it now: this server has a disk image mounted from /mnt/tank/data/child/docker.img. Stop what uses it, then try again"),
	$destroy(array('ZFSM_TEST_UNMOUNT_FAIL' => 'tank/data'))['failed'], 'which is named when an unmount finds it busy');
exec('rm -r '.escapeshellarg($work.'/root/sys/class/block/loop2'));
$target = $work.'/root/sys/kernel/config/target/core/fileio_0/games';
mkdir($target, 0700, true);
file_put_contents($target.'/info', "Status: DEACTIVATED  Max Queue Depth: 0  SectorSize: 512  HwMaxSectors: 16384\n        TCM FILEIO ID: 0        File: /mnt/tank/data/child/games.img  Size: 16777216  Mode: O_DSYNC Async: 0\n");
$using = 'Using it now: this server has a disk image open for iSCSI from /mnt/tank/data/child/games.img. Stop what uses it, then try again';
same(array(array('tank/data' => 'Nothing was destroyed: it is in use. '.$using), array()), array($destroy(array(), $legacy)['failed'], $destroyed()), 'nor with one open for iSCSI');
same(array('tank/data' => "Nothing was destroyed: cannot unmount '/mnt/tank/data': pool or dataset is busy. ".$using), $destroy(array('ZFSM_TEST_UNMOUNT_FAIL' => 'tank/data'))['failed'], 'which is named then too');
file_put_contents($target.'/info', str_replace('/mnt/tank/data/child/', '/mnt/kept/', file_get_contents($target.'/info')));
same(array(array('tank/data' => 'Nothing was destroyed: it is in use. '.str_replace('/mnt/tank/data/child/', '/mnt/kept/', $using)), array()), array($destroy(array(), $legacy)['failed'], $destroyed()), 'nor with one on the legacy one itself, whose mountpoint zfs does not list');
exec('rm -r '.escapeshellarg($work.'/root/sys/kernel'));
file_put_contents($proc.'/self/mountinfo', '');
file_put_contents($proc.'/4100077/mountinfo', "90 1 0:50 / /x rw - zfs tank/other rw\n");
$answer = $destroy();
same(array(array('tank/data' => 0), array('destroy -r -f tank/data'), 'yes'), array($answer['succeeded'], $destroyed(), $state('mounted', array('tank/other'))['tank/other']), 'one that holds another dataset does not, and that one stays mounted');
$answer = $destroy(array('ZFSM_TEST_UNMOUNT_FAIL' => 'tank/data'));
same(array(array('succeeded' => array(), 'failed' => array('tank/data' => "Nothing was destroyed: cannot unmount '/mnt/tank/data': pool or dataset is busy. No process using it could be found; a reboot may clear a stale mount.")), $as_was, array()),
	array($answer, $state('mounted', $left), $destroyed()), 'nor is one destroyed when one can\'t be unmounted');
// zfs unmount of tank/data takes the child mounted elsewhere too.
same(array(array('tank/data' => 0), array('unmount -f tank/data')), array($destroy(array(), array("tank/data/child\tmountpoint\t/mnt/a"))['succeeded'], $ran('unmount')), 'a child mounted in a folder that sorts first');
same(array(array('tank/data' => 0), array('unmount -f tank/data/kept', 'unmount -f tank/data/child')), array($destroy(array(), array("tank/data\tmounted\tno", "tank/data/child\tmountpoint\t/mnt/media", "tank/data/kept\tmounted\tyes", "tank/data/kept\tmountpoint\t/mnt/media/photos"))['succeeded'], $ran('unmount')),
	'one mounted in the folder of another goes first');
// A volume, as a VM's disk is, that a process has open.
mkdir($work.'/root/dev/zvol/tank/data', 0700, true);
symlink('../../../../zd16', $work.'/root/dev/zvol/tank/data/kept');
symlink('/dev/zd16', $proc.'/4100077/fd/9');
$volume = array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/child\tfilesystem", "tank/data/kept\tvolume", "tank/other\tfilesystem");
$answer = $destroy(array(), array(), 1, 'tank/data', $volume);
same(array('Nothing was destroyed: it is in use. Using it now: process db (pid 4100077) is using /dev/zd16. Stop what uses it, then try again', array(), array()),
	array($answer['failed']['tank/data'], $ran('unmount'), $destroyed()), 'a volume in use stops it before a snapshot goes or a folder is unmounted');
// Its folder open as well, or one of the volume's partitions alone.
touch($work.'/root/dev/zd16p1');
symlink('/dev/zd16p1', $proc.'/4100077/fd/8');
symlink('/mnt/tank/data', $proc.'/4100077/cwd');
unlink($proc.'/4100077/ns/mnt');
symlink(readlink('/proc/self/ns/mnt'), $proc.'/4100077/ns/mnt');
$partition = array($destroy(array(), array(), 1, 'tank/data', $volume)['failed']['tank/data'] ?? '');
unlink($proc.'/4100077/fd/9');
$partition[] = $destroy(array(), array(), 1, 'tank/data', $volume)['failed']['tank/data'] ?? '';
same(array(1, 1), array_map(function($why) { return preg_match('~process db \(pid 4100077\) is using /dev/zd16p1\. ~', $why); }, $partition), 'or one of its partitions: '.json_encode($partition));
unlink($proc.'/4100077/fd/8');
unlink($proc.'/4100077/cwd');
unlink($proc.'/4100077/ns/mnt');
symlink('mnt:[4026999999]', $proc.'/4100077/ns/mnt');
symlink('/dev/zd160', $proc.'/4100077/fd/10');
same(array('tank/data' => 0), $destroy(array(), array(), 1, 'tank/data', $volume)['succeeded'], 'another volume does not');
$answers = array();
foreach (array('/dev/zd16p1', '/dev/zd16', '/dev/zd160p1') as $device) {
	file_put_contents($proc.'/self/mountinfo', "60 45 230:1 / /mnt/disks/My\\040Disk rw - ext4 $device rw\n");
	$answer = $destroy(array(), array(), 1, 'tank/data', $volume);
	$answers[$device] = array($answer['failed']['tank/data'] ?? '', $destroyed() === array());
}
file_put_contents($proc.'/self/mountinfo', '');
same(array('/dev/zd16p1' => array('Nothing was destroyed: it is in use. Using it now: /dev/zd16p1 is mounted at /mnt/disks/My Disk. Stop what uses it, then try again', true),
	'/dev/zd16' => array('Nothing was destroyed: it is in use. Using it now: /dev/zd16 is mounted at /mnt/disks/My Disk. Stop what uses it, then try again', true), '/dev/zd160p1' => array('', false)),
	$answers, 'nor is one destroyed whose volume holds a mounted file system');
// A device made on a partition of a volume, as an encrypted disk's is. The volume's name has a space, which its link does not.
mkdir($work.'/root/sys/class/block/zd16p1/holders/dm-0/dm', 0700, true);
file_put_contents($work.'/root/sys/class/block/zd16p1/holders/dm-0/dm/name', "backup\n");
mkdir($work.'/root/dev/zvol/tank/My+VMs', 0700);
symlink('../../../../zd16', $work.'/root/dev/zvol/tank/My+VMs/disk+1');
same(array(array('tank/My VMs' => 'Nothing was destroyed: it is in use. Using it now: /dev/zd16p1 is open as /dev/mapper/backup. Stop what uses it, then try again'), array()),
	array($destroy(array(), array(), 1, 'tank/My VMs', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/child\tfilesystem", "tank/other\tfilesystem", "tank/My VMs\tfilesystem", "tank/My VMs/disk 1\tvolume"))['failed'], $destroyed()), 'or a device made on it');
exec('rm -r '.escapeshellarg($work.'/root/sys/class/block/zd16p1'));
// A volume open for iSCSI, by its device or as a file by its link: nothing but the target's own info shows it.
$target = $work.'/root/sys/kernel/config/target/core/';
foreach (array('iblock_0', 'fileio_0', 'iblock_1') as $kind) mkdir($target.$kind.'/games', 0700, true);
$volumes = array(array(), array(), 1, 'tank/My VMs', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/child\tfilesystem", "tank/other\tfilesystem", "tank/My VMs\tfilesystem", "tank/My VMs/disk 1\tvolume"));
$answers = array();
foreach (array('iblock_0' => 'iBlock device: zd16  UDEV PATH: /dev/zd16  readonly: 0', 'fileio_0' => 'TCM FILEIO ID: 0        File: /dev/zvol/tank/My+VMs/disk+1  Size: 16777216  Mode: O_DSYNC Async: 0',
	'iblock_1' => 'iBlock device: zd160  UDEV PATH: /dev/zd160  readonly: 0') as $kind => $info) {
	file_put_contents($target.$kind.'/games/info', "Status: DEACTIVATED  Max Queue Depth: 0  SectorSize: 512  HwMaxSectors: 32768\n        ".$info."\n");
	$answers[$kind] = array($destroy(...$volumes)['failed'] ?? array(), $destroyed() === array());
	unlink($target.$kind.'/games/info');
}
$held = array(array('tank/My VMs' => 'Nothing was destroyed: it is in use. Using it now: /dev/zd16 is open for iSCSI as games. Stop what uses it, then try again'), true);
same(array('iblock_0' => $held, 'fileio_0' => $held, 'iblock_1' => array(array(), false)), $answers, 'nor is one destroyed whose volume is open for iSCSI');
same(array(array('tank/data' => 'Nothing was destroyed: whether something holds it could not be read (zfs could not list its mountpoints, so open files were not checked)'), array()),
	array($destroy(array('ZFSM_TEST_USERS_LIST_FAIL' => 1))['failed'], $destroyed()), 'nothing is destroyed when who uses it could not be read');
// Destroyed, but its schedules could not be removed.
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
file_put_contents(zfsmScheduleFile(), 'cut short');
$answer = $destroy();
same(array(array('tank/data' => 0), array('Schedules of tank/data'), false), array($answer['succeeded'], array_keys($answer['failed']), isset($answer['said'])), 'schedules that stay do not make it a destroy that failed');
unset($GLOBALS['zfsm_root']);
// Held by what was not seen: ZFS destroys every snapshot and each dataset it can. What is left is mounted again, and what is gone is said.
$held = array('ZFSM_TEST_DESTROY_HELD' => 'tank/data/kept');
$gone = 'tank/data/child, tank/data@daily';
$left = array('tank/data', 'tank/data/kept', 'tank/other');
$answer = $destroy($held);
same(array(array('tank/data'), array('Destroyed before it failed' => $gone), array('tank/data' => 'yes', 'tank/data/kept' => 'yes', 'tank/other' => 'yes')),
	array(array_keys($answer['failed']), $answer['said'], $state('mounted', $left)), 'a destroy that fails leaves what is left mounted as it was, and says what is gone');
$destroy($held, array("tank/data/kept\tmounted\tno"));
same(array('yes', 'no'), array_values($state('mounted', array('tank/data', 'tank/data/kept'))), 'one that was not mounted stays so');
$answer = $destroy($held + array('ZFSM_TEST_MOUNT_FAIL' => 'tank/data/kept'));
same(array('Destroyed before it failed' => $gone, 'tank/data/kept' => "cannot mount '/mnt/tank/data/kept': directory is not empty"), $answer['said'], 'one that can\'t be mounted again is said');
same(array(array('tank/data' => 'Nothing was destroyed: what is mounted could not be read: zfs list failed (exit 1)'), array()), array($destroy(array('ZFSM_TEST_BELOW_FAIL' => 'quiet'))['failed'], $destroyed()),
	'nothing is destroyed when what is mounted could not be read');
$answer = $destroy($held + array('ZFSM_TEST_BELOW_FAIL' => 'quiet'), array(), 0, 'tank/data/kept');
same(array(array('tank/data/kept' => 'not destroyed, but whether it is still mounted could not be read: zfs list failed (exit 1)'), array()), array($answer['said'], $ran('unmount')), 'and mounts that could not be read');
same(array('yes', 'no'), array_values($state('mounted', array('tank/data', 'tank/data/kept'))), 'the test zfs unmounts each, as ZFS does');
putenv('ZFSM_TEST_LIST_FAIL=tank/data');
same(array('Whether anything was destroyed could not be read' => "cannot open 'tank/data': Input/output error"), zfsmDestroyGone('tank/data', array('tank/data')), 'nor what is gone');
putenv('ZFSM_TEST_LIST_FAIL');
$answer = $destroy($held, $legacy);
same(array(array('Destroyed before it failed' => $gone, 'Unmounted, and not mounted again, as their mountpoint is legacy' => 'tank/data/kept'), array(), 'yes'), array($answer['said'], $ran('unmount'), $state('mounted', array('tank/data'))['tank/data']),
	'a legacy one can\'t be mounted again, so it is not unmounted first, and is said');
// tank/data was locked with kept, which has no encryption, mounted in it.
$answer = $destroy($held, array("tank/data/kept\tmounted\tyes", "tank/data\tencryption\taes-256-gcm", "tank/data\tkeystatus\tunavailable"), 0, 'tank/data/kept');
same(array(false, 'yes', array()), array(isset($answer['said']), $state('mounted', array('tank/data/kept'))['tank/data/kept'], $ran('unmount')), 'without Force ZFS decides; one below a dataset that was locked before is mounted again');
// Unraid's zfs mount <pool> would fail at the next start.
same(array(array('canmount' => "Unraid mounts a pool's own dataset itself, so its Can Mount stays as it is"), array()), array(setDatasetProperty('tank', 'canmount', 'off')['failed'], $ran('set canmount=off tank')), "a pool's own dataset is refused");

echo "dataset key tests passed\n";
