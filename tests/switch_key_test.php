<?php
// Switch of an encryption root (include/ZFSMSwitch.php) on the fake zfs's small pool (ZFSM_TEST_REPL_DIR): no key is left loaded under the aside, where
// a promote back by hand would find it. Each dataset using the key, a clone made elsewhere too, is unmounted and the aside's key unloaded after the clones.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// Folders are made where an aside would mount.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);
date_default_timezone_set('UTC');

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-switch-key-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
mkdir($work.'/keepplace', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_PASSPHRASE=secret');
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
symlink('/proc', $work.'/root/proc');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$add = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, implode("\n", $lines)."\n", FILE_APPEND); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$zfs = function($args) { return runProcess('zfs', $args); };
$now = 1700000000;
$aside = 'tank/data-switched-2023-11-14';
$path = ZFSM_PREVIEW_ROOT.'/'.$aside;

// Each dataset with its origin, its own switch mark and whether it is mounted.
$state = function() use ($read) {
	$props = array();
	foreach ($read('pool/props') as $line) {
		$parts = explode("\t", $line);
		$props[$parts[0]][$parts[1]] = $parts[2];
	}
	$rows = array();
	foreach ($read('pool/datasets') as $line) {
		$own = $props[$name = explode("\t", $line)[0]] ?? array();
		$rows[] = implode(' ', array($name, $own['origin'] ?? '-', $own[ZFSM_SWITCH_MARK] ?? '-', $own['mounted'] ?? 'no'));
	}
	sort($rows, SORT_STRING);
	return $rows;
};
// Each filesystem's encryption root and key status, as zfs gives them.
$keys = function() use ($read, $zfs) {
	$rows = array();
	foreach ($read('pool/datasets') as $line) {
		$name = explode("\t", $line)[0];
		$get = function($property) use ($name, $zfs) { return trim($zfs(array('get', '-H', '-p', '-o', 'value', $property, $name))['output']); };
		$rows[] = implode(' ', array($name, $get('encryptionroot'), $get('keystatus')));
	}
	sort($rows, SORT_STRING);
	return $rows;
};
// tank/data, its key at $location, with kid switched to b, nob moved across and own, its own encryption root, too; tank/keep, a clone of tank/data@a
// made elsewhere, uses its key, and tank/keep/own below it has its own; each mounted. The pool and its keys as they are.
$fresh = function($location) use ($pool, $add, $zfs, $state, $keys, $work) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/nob\tfilesystem", "tank/data/own\tfilesystem"));
	$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2"));
	$pool('holds', array());
	$pool('props', array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeylocation\t$location", "tank/data/kid\tencryption\taes-256-gcm", "tank/data/kid\tencryptionroot\ttank/data",
		"tank/data/nob\tencryption\taes-256-gcm", "tank/data/nob\tencryptionroot\ttank/data", "tank/data/own\tencryption\taes-256-gcm", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes",
		"tank/data/nob\tmounted\tyes", "tank/data/own\tmounted\tyes"));
	same(0, $zfs(array('clone', '-o', 'mountpoint='.$work.'/keepplace', 'tank/data@a', 'tank/keep'))['code'], 'tank/keep cloned');
	$add('datasets', array("tank/keep/own\tfilesystem"));
	$add('props', array("tank/keep/own\tencryption\taes-256-gcm", "tank/keep/own\tmounted\tyes"));
	return array($state(), $keys());
};
$run = function($passphrase, $env = '') use ($now, $work) {
	@unlink($work.'/calls.log');
	if ($env !== '') putenv($env);
	$answer = zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'] ?? '', $now, $passphrase);
	if ($env !== '') putenv(strstr($env, '=', true));
	return $answer;
};
// The moves across, unmounts, key commands and promotes after the last clone, in order.
$after = function() use ($read) {
	$calls = $read('calls.log');
	$clones = array_keys(preg_grep('/^clone /', $calls));
	return array_values(preg_grep('/^(rename|unmount|unload-key|promote|load-key) /', array_slice($calls, end($clones) + 1)));
};
$switched = "Switched to tank/data@b. What tank/data held until now is in $aside, at $path. Scheduled ZFS copies of each dataset switched wait until it is switched back or made permanent.";

// The plan names those elsewhere that use its key, and each mounted below them, and its token holds them: one unmounted since changes it.
$fresh('prompt');
$plan = zfsmSwitchPlan('tank/data@b', $now);
same(array('', array('tank/keep', 'tank/keep/own'), array('tank/data', 'tank/data/kid', 'tank/data/nob')), array($plan['error'], $plan['sharing'], $plan['keyed']), 'the plan: those elsewhere using its key');
$add('props', array("tank/keep\tmounted\tno", "tank/keep/own\tmounted\tno"));
same(array(array(), false), array(zfsmSwitchPlan('tank/data@b', $now)['sharing'], zfsmSwitchPlan('tank/data@b', $now)['token'] === $plan['token']), 'none mounted: none, and another token');
// One below it mounted legacy, which zfs can't unmount: refused, naming both.
$fresh('prompt');
$add('props', array("tank/keep/own\tmountpoint\tlegacy"));
same("tank/keep/own, below tank/keep, is mounted with a legacy mountpoint, which zfs can't unmount, and tank/keep uses the key of tank/data, which a switch unloads: unmount it first",
	zfsmSwitchPlan('tank/data@b', $now)['error'], 'one below one elsewhere mounted legacy: refused');

// Anything using one elsewhere stops it, named, as the switch unmounts it.
$fresh('prompt');
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $work.'/keepplace');
$pid = proc_get_status($sleeper)['pid'];
$refused = zfsmSwitchPlan('tank/data@b', $now)['error'];
proc_terminate($sleeper);
proc_close($sleeper);
same("tank/keep uses the key of tank/data, which a switch unloads. tank/keep is in use, and a switch unmounts it and each below it. Using it now: process sleep (pid $pid) is using $work/keepplace. Stop them first",
	$refused, 'one elsewhere in use: refused');

// Switched: those across moved back (the unload removes the device nodes of volumes below the aside), each using the key unmounted, deepest first, its
// key unloaded, promoted and loaded again; each mounted again. Before OpenZFS 2.4 too (clone exits 1 on a failed mount): unloaded after the clones.
foreach (array(array('prompt', 'secret', ''), array('file:///root/data.key', '', ''), array('prompt', 'secret', 'ZFSM_TEST_CLONE_OLD=1')) as list($location, $passphrase, $env)) {
	list($start, $startKeys) = $fresh($location);
	same(array('succeeded' => array('tank/data@b' => $switched), 'failed' => array()), $run($passphrase, $env), "switched, its key at $location $env");
	same(array("rename $aside/nob tank/data/nob", "rename $aside/own tank/data/own", 'unmount tank/keep/own', 'unmount tank/keep', 'unmount tank/data/nob', 'unmount tank/data/kid',
		"unmount $aside/kid", "unmount $aside", 'unmount tank/data', "unload-key $aside", 'promote tank/data', 'promote tank/data/kid', 'load-key tank/data'), $after(),
		'those across moved back, each using it unmounted, its key unloaded, then promoted and loaded');
	same(array('tank/data yes', "$aside yes", "$aside/kid yes", 'tank/data/kid yes', 'tank/data/nob yes', 'tank/data/own yes', 'tank/keep yes', 'tank/keep/own yes'),
		array_values(array_map(function($row) { return preg_replace('/ .* /', ' ', $row); }, preg_grep('/^tank\/(data(\/kid|\/nob|\/own)?|keep(\/own)?|data-switched-2023-11-14(\/kid)?) /', $state()))),
		'each mounted again, the aside too');
	same(array('tank - -', 'tank/data tank/data available', "$aside tank/data available", "$aside/kid tank/data available", 'tank/data/kid tank/data available', 'tank/data/nob tank/data available',
		'tank/data/own tank/data/own available', 'tank/keep tank/data available', 'tank/keep/own tank/keep/own available'), $keys(), 'each key loaded');
	// A promote back by hand finds no key: the aside would not mount without its passphrase.
	same(array(0, 'unavailable'), array($zfs(array('promote', $aside))['code'], trim($zfs(array('get', '-H', '-p', '-o', 'value', 'keystatus', $aside))['output'])), 'no key left under the aside');
}

// The unload refused (an open volume using the key): switched all the same, each mounted again; the answer says the aside's key stays loaded.
$fresh('prompt');
same(array('succeeded' => array('tank/data@b' => $switched), 'failed' => array(), 'said' => array('tank/data@b' => "The key of $aside could not be unloaded, so what it holds still opens after Lock, "
	."until a reboot: Key unload error: '$aside' is busy. No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.")),
	$run('secret', 'ZFSM_TEST_KEY_FAIL=unload'), 'the unload refused: switched, and said');
same(array('tank/data yes', "$aside yes", "$aside/kid yes", 'tank/data/kid yes', 'tank/data/nob yes', 'tank/data/own yes', 'tank/keep yes', 'tank/keep/own yes'),
	array_values(array_map(function($row) { return preg_replace('/ .* /', ' ', $row); }, preg_grep('/^tank\/(data(\/kid|\/nob|\/own)?|keep(\/own)?|data-switched-2023-11-14(\/kid)?) /', $state()))),
	'and each mounted again');
same(array(0, 'available'), array($zfs(array('promote', $aside))['code'], trim($zfs(array('get', '-H', '-p', '-o', 'value', 'keystatus', $aside))['output'])), 'and the aside\'s key still loaded');

// A step after the unload failing: undone, the aside's key loaded again with the passphrase, the pool and its keys as before, each mounted again,
// those elsewhere too.
foreach (array(
	array('ZFSM_TEST_PROMOTE_FAIL=tank/data/kid', "cannot promote 'tank/data/kid': permission denied. Nothing was switched", 'a promote after it'),
	array('ZFSM_TEST_KEY_FAIL=tank/data', "Key load error: Incorrect key provided for 'tank/data'. Nothing was switched", 'the load of the dataset\'s key'),
) as list($env, $why, $what)) {
	$was = $fresh('prompt');
	same(array(array('tank/data@b' => $why), $was), array($run('secret', $env)['failed'], array($state(), $keys())), "$what failing: undone");
	same(array("load-key $aside"), array_values(preg_grep('/^load-key '.preg_quote($aside, '/').'$/', $read('calls.log'))), 'and the aside\'s key loaded again');
}

// One encrypted under its parent's key: its key stays, as it is no switch's to unload; nothing elsewhere read for it.
$fresh('prompt');
$add('props', array("tank\tencryption\taes-256-gcm", "tank/data\tencryptionroot\ttank", "tank/data/kid\tencryptionroot\ttank", "tank/data/nob\tencryptionroot\ttank", "tank/keep\tencryptionroot\ttank",
	"tank/data/own\tencryptionroot\ttank"));
same(array('succeeded' => array('tank/data@b' => $switched), 'failed' => array()), $run(''), 'switched, under its parent\'s key');
same(array(), array_values(preg_grep('/^(unload-key|load-key|list -H -o name,encryptionroot)/', $read('calls.log'))), 'no key unloaded or loaded, and none read');

echo "switch key tests passed\n";
