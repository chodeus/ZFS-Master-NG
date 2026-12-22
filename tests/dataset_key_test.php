<?php
// Lock and Unlock (include/ZFSMKeys.php) as the Actions menu posts them, through the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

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
	.preg_quote($work.'/restore', '/').'$/', $busy['failed']['tank/restore'] ?? '')), 'Lock says which clone made elsewhere is busy, and what is using it');
runProcess('zfs', array('set', 'mountpoint=/mnt/tank/restore', 'tank/restore'));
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
// One mounted already, its key loaded, as an earlier version could leave it: passed over.
$fresh();
lockDataset('tank/vault');
runProcess('zfs', array('set', 'keystatus=available', 'mounted=yes', 'tank/vault/raw'));
same(array('succeeded' => array('tank/vault' => 0, 'tank/rawclone' => 0) + $mounted + array('tank/box/vclone' => 0), 'failed' => array()), unlockDataset('tank/vault', 'secret-pass'),
	'Unlock passes over one already mounted, and mounts the clone made elsewhere of its key');

// A key's dataset with no mountpoint: Lock unmounts those below mounted elsewhere and Unlock mounts them again, as zfs refuses to unmount or
// mount the dataset itself. One there using a key still locked waits for it. A fresh pool: the one passed over above is under vault's mount now.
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

echo "dataset key tests passed\n";
