<?php
// Switch back of an encryption root (include/ZFSMSwitchBack.php), switched by the real Switch run (zfsmSwitchRun) on the fake zfs's small pool
// (ZFSM_TEST_REPL_DIR): the passphrase checked before any change, the dataset's key unloaded before the promotes, the aside's loaded unless it is.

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

$work = sys_get_temp_dir().'/zfsm-switch-back-key-'.getmypid().'-'.bin2hex(random_bytes(4));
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
$now = 1700000000;
$later = $now + 86400;
$aside = 'tank/data-switched-2023-11-14';
$preview = 'tank/data-preview-b';
$at = ZFSM_PREVIEW_ROOT.'/'.$preview;

// Each dataset with its origin, its own switch and preview marks and mountpoint, and whether it is mounted; each snapshot.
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
// Each filesystem's encryption root, key status and key location, as zfs gives them.
$keys = function() use ($read) {
	$rows = array();
	foreach ($read('pool/datasets') as $line) {
		$name = explode("\t", $line)[0];
		$get = function($property) use ($name) { return trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name))['output']); };
		$rows[] = implode(' ', array($name, $get('encryptionroot'), $get('keystatus'), $get('keylocation')));
	}
	sort($rows, SORT_STRING);
	return $rows;
};
// tank/data and kid switched to b, nob moved across, all under $root's key at $location, the switch's run with $env; the pool and keys before it.
$switch = function($location, $root = 'tank/data', $env = '') use ($pool, $state, $keys, $now) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/nob\tfilesystem"));
	$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2"));
	$pool('holds', array());
	$props = array("$root\tencryption\taes-256-gcm", "$root\tkeylocation\t$location", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/nob\tmounted\tyes");
	foreach (array('tank/data', 'tank/data/kid', 'tank/data/nob') as $below) if ($below !== $root) array_push($props, "$below\tencryption\taes-256-gcm", "$below\tencryptionroot\t$root");
	$pool('props', $props);
	$start = array($state(), $keys());
	if ($env !== '') putenv($env);
	same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now, 'secret')['failed'], "switched, $root's key at $location $env");
	if ($env !== '') putenv(strstr($env, '=', true));
	return $start;
};
$back = function($passphrase, $env = '') use ($aside, $later, $work) {
	@unlink($work.'/calls.log');
	$vars = $env === '' ? array() : explode(' ', $env);
	foreach ($vars as $var) putenv($var);
	$answer = zfsmSwitchBackRun($aside, zfsmSwitchBackPlan($aside)['token'] ?? '', $later, $passphrase);
	foreach ($vars as $var) putenv(strstr($var, '=', true));
	return $answer;
};
$keyCalls = function() use ($read) { return array_values(preg_grep('/^((un)?load-key |get -H -o value,source keystatus )/', $read('calls.log'))); };
// $name promoted by hand, as after Lock: its key status then, available only when a key is left loaded under its dir.
$byHand = function($name) { return array(runProcess('zfs', array('promote', $name))['code'], trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'keystatus', $name))['output'])); };
$mounted = function() use ($state) { return array_values(array_map(function($row) { return preg_replace('/ .* /', ' ', $row); }, preg_grep('/^tank\/(data(\/kid|\/nob)?|keep) /', $state()))); };
$busy = ". No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.";
$done = "Switched tank/data back. What it held until now is in $preview, at $at, a snapshot preview: Keep as Dataset or Discard Preview on Main.";
$made = array("$preview tank/data@b - $later $at yes", "$preview/kid tank/data/kid@b - $later - yes");
$madeKeys = array("$preview tank/data available -", "$preview/kid tank/data available -");
$plus = function($rows, $more) { $rows = array_merge($rows, $more); sort($rows, SORT_STRING); return $rows; };

// No passphrase, or a wrong one: refused before any change, zfs only read and checked the key.
$start = $switch('prompt');
same(array('tank - - -', 'tank/data tank/data available prompt', 'tank/data/kid tank/data available -', 'tank/data/nob tank/data available -'), $start[1], 'the keys before the switch');
$switched = array($state(), $keys());
same(array(array($aside => 'Nothing was switched back: tank/data is an encryption root, and Switch back may have to load its key again: enter its passphrase'), $switched),
	array($back('')['failed'], array($state(), $keys())), 'no passphrase: refused');
same(array(), array_values(preg_grep('/^(?!list |get )/', $read('calls.log'))), 'and zfs only read');
same(array(array($aside => "Nothing was switched back: Key load error: Incorrect key provided for 'tank/data'."), $switched, array('load-key -n tank/data')),
	array($back('wrong')['failed'], array($state(), $keys()), array_values(preg_grep('/^(?!list |get )/', $read('calls.log')))), 'a wrong one: refused, zfs only read and checked it');

// The switch could not unload the aside's key (an open volume): promoted back, the aside has it loaded, so it is read and not loaded again.
$start = $switch('prompt', 'tank/data', "ZFSM_TEST_KEY_FAIL=unload:$aside");
same(array('succeeded' => array($aside => $done), 'failed' => array()), $back('secret'), 'switched back, the aside\'s key left loaded by its switch');
same(array('load-key -n tank/data', 'unload-key tank/data', "get -H -o value,source keystatus $aside"), $keyCalls(), 'the key checked and unloaded, the aside\'s read, and not loaded again');
same(array($plus($start[0], $made), $plus($start[1], $madeKeys)), array($state(), $keys()), 'the pool as before the switch and the preview, each mounted, each key loaded');
same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');

// Those across move into the aside (the unload removes the device nodes of volumes below the dataset), the dataset's key is unloaded while it is the
// root, and the aside's, which the switch unloaded, is loaded once it is promoted back, before any rename, so each mounts: from the passphrase, or its file.
foreach (array('prompt' => 'secret', 'file:///root/data.key' => '') as $location => $passphrase) {
	$start = $switch($location);
	same(array('succeeded' => array($aside => $done), 'failed' => array()), $back($passphrase), "switched back, the key at $location");
	same(array('load-key -n tank/data', "rename tank/data/nob $aside/nob", 'unload-key tank/data', "promote $aside", "promote $aside/kid", "load-key $aside", "rename -u tank/data $preview"),
		array_slice(array_values(preg_grep('/^((un)?load-key|promote|rename) /', $read('calls.log'))), 0, 7), 'the key checked, nob moved into the aside, the key unloaded, then promoted and the aside\'s loaded, before the renames');
	same(array($plus($start[0], $made), $plus($start[1], $madeKeys)), array($state(), $keys()),
		'the pool as before the switch and the preview, each mounted, each key loaded');
	same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
	same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');
}

// No key left under the preview: a promote of it by hand, as after Lock, finds none. The unload refused (an open volume using the key): switched back
// all the same, saying the preview still opens so.
$switch('prompt');
same(array(array(), array(0, 'unavailable')), array($back('secret')['failed'], $byHand($preview)), 'switched back: no key left under the preview');
$switch('prompt');
same(array('succeeded' => array($aside => $done), 'failed' => array(), 'said' => array($aside => 'The key of tank/data could not be unloaded, so what it held until now still opens '
	."after Lock, until a reboot: Key unload error: 'tank/data' is busy$busy")), $back('secret', 'ZFSM_TEST_KEY_FAIL=unload:tank/data'), 'the unload refused: switched back, and said');
same(array(array('tank/data yes', 'tank/data/kid yes', 'tank/data/nob yes'), array(0, 'available')), array($mounted(), $byHand($preview)), 'each mounted, and the preview\'s key left loaded');

// A clone of an older snapshot made elsewhere uses the key: the plan names it, the token holds it, one using it stops the switch back. Unmounted for the
// unload, it is mounted again after, or after an undo.
$switch('prompt');
same(0, runProcess('zfs', array('clone', '-o', 'mountpoint='.$work.'/keepplace', 'tank/data@a', 'tank/keep'))['code'], 'tank/keep cloned');
$plan = zfsmSwitchBackPlan($aside);
$keyed = $plan['keyed'] ?? array();
sort($keyed, SORT_STRING);
same(array('', array('tank/keep'), array('tank/data', $aside, "$aside/kid", 'tank/data/kid', 'tank/data/nob')), array($plan['error'], $plan['sharing'], $keyed),
	'the plan: those in both trees using its key, and one elsewhere');
runProcess('zfs', array('unmount', 'tank/keep'));
same(array(array(), false), array(zfsmSwitchBackPlan($aside)['sharing'], zfsmSwitchBackPlan($aside)['token'] === $plan['token']), 'it unmounted: none, and another token');
runProcess('zfs', array('mount', 'tank/keep'));
// One below it mounted legacy, its own encryption root, which zfs can't unmount: refused, naming both.
$add('datasets', array("tank/keep/leg\tfilesystem"));
$add('props', array("tank/keep/leg\tencryption\taes-256-gcm", "tank/keep/leg\tmountpoint\tlegacy", "tank/keep/leg\tmounted\tyes"));
same("tank/keep/leg, below tank/keep, is mounted with a legacy mountpoint, which zfs can't unmount, and tank/keep uses the key of tank/data, which Switch back unloads: unmount it first",
	zfsmSwitchBackPlan($aside)['error'], 'one below one elsewhere mounted legacy: refused');
runProcess('zfs', array('destroy', 'tank/keep/leg'));
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $work.'/keepplace');
$pid = proc_get_status($sleeper)['pid'];
$refused = zfsmSwitchBackPlan($aside)['error'];
proc_terminate($sleeper);
proc_close($sleeper);
same("tank/keep uses the key of tank/data, which Switch back unloads. tank/keep is in use, and Switch back unmounts it and each below it. Using it now: process sleep (pid $pid) "
	."is using $work/keepplace. Stop them first", $refused, 'one elsewhere in use: refused');
$was = array($state(), $keys());
same(array(array($aside => "cannot promote '$aside/kid': permission denied. Nothing was switched back"), $was), array($back('secret', "ZFSM_TEST_PROMOTE_FAIL=$aside/kid")['failed'],
	array($state(), $keys())), 'a promote failing: undone, the one elsewhere mounted again');
// The last mount failing once all are mounted, the one elsewhere too: all unmounted again first, so the undo unloads the aside's key, saying nothing more.
same(array(array($aside => "$preview/kid could not be mounted: cannot mount '/mnt/$preview/kid': directory is not empty. Nothing was switched back"), $was),
	array($back('secret', "ZFSM_TEST_REMOUNT_OLD=1 ZFSM_TEST_MOUNT_FAIL=$preview/kid")['failed'], array($state(), $keys())),
	'the last mount failing: undone, the one elsewhere mounted again');
same(array('succeeded' => array($aside => $done), 'failed' => array()), $back('secret'), 'switched back, one elsewhere using its key');
same(array(array('unmount tank/keep', 'unload-key tank/data', 'mount tank/keep'), array('tank/keep yes'), array('tank/keep tank/data available -')),
	array(array_values(preg_grep('/^((un)?mount tank\/keep|unload-key \S+)$/', $read('calls.log'))), array_values(preg_grep('/^tank\/keep /', $mounted())),
		array_values(preg_grep('/^tank\/keep /', $keys()))),
	'unmounted for the unload, and mounted again after, its key loaded');

// A step failing after the unload: undone to the switched pool as zfs shows it, the dataset's key loaded again and each mounted again, saying why. One
// after the aside's load: its key unloaded again, so a promote of the aside by hand finds none.
$nobody = '. No process using it could be found; a reboot may clear a stale mount';
$check = array('load-key -n tank/data', 'unload-key tank/data');
$status = "get -H -o value,source keystatus $aside";
foreach (array(
	array("ZFSM_TEST_PROMOTE_FAIL=$aside/kid", "cannot promote '$aside/kid': permission denied", array_merge($check, array('load-key tank/data')), 'a promote'),
	array("ZFSM_TEST_KEY_FAIL=$aside", "Key load error: Incorrect key provided for '$aside'", array_merge($check, array($status, "load-key $aside", 'load-key tank/data')), 'the aside\'s load'),
	array('ZFSM_TEST_RENAME_FAIL=tank/data', "cannot rename 'tank/data': dataset is busy$nobody", array_merge($check, array($status, "load-key $aside", "unload-key $aside", 'load-key tank/data')),
		'a rename after it'),
	array('ZFSM_TEST_PREVIEW_GET_FAIL=keystatus', "$aside could not be read: cannot get property for '$aside': Input/output error", array_merge($check, array($status, 'load-key tank/data')),
		'the aside\'s key status unread'),
	array("ZFSM_TEST_REMOUNT_OLD=1 ZFSM_TEST_MOUNT_FAIL=$preview/kid", "$preview/kid could not be mounted: cannot mount '/mnt/$preview/kid': directory is not empty",
		array_merge($check, array($status, "load-key $aside", "unload-key $aside", 'load-key tank/data')), 'the last mount'),
) as list($env, $why, $calls, $what)) {
	$switch('prompt');
	$was = array($state(), $keys());
	same(array(array($aside => $why.'. Nothing was switched back'), $was, $calls), array($back('secret', $env)['failed'], array($state(), $keys()), $keyCalls()),
		"$what failing: undone, the dataset's key loaded again");
	same(array(array('tank/data yes', 'tank/data/kid yes', 'tank/data/nob yes'), array(0, 'unavailable')), array($mounted(), $byHand($aside)), 'each mounted, and no key left under the aside');
}
// The dataset's key loaded again last, once those across are back below it: load-key makes the device nodes of volumes there, which the
// undo's unload of the aside removed, and a rename only renames them.
$switch('prompt');
$back('secret', 'ZFSM_TEST_RENAME_FAIL=tank/data');
same(array("rename tank/data/nob $aside/nob", 'unload-key tank/data', "load-key $aside", "unload-key $aside", "rename $aside/nob tank/data/nob", 'load-key tank/data'),
	array_values(preg_grep('/^((un)?load-key \S+|rename \S+ \S+)$/', $read('calls.log'))), 'undone: the dataset\'s key loaded after those across moved back');
// The undo's unload of the aside's key refused: the undo goes on, and says the aside still opens so.
$switch('prompt');
$was = array($state(), $keys());
same(array(array($aside => "cannot rename 'tank/data': dataset is busy$nobody. Nothing was switched back. The key of $aside could not be unloaded, so what it holds still opens after Lock, "
	."until a reboot: Key unload error: '$aside' is busy$busy"), $was), array($back('secret', "ZFSM_TEST_RENAME_FAIL=tank/data ZFSM_TEST_KEY_FAIL=unload:$aside")['failed'], array($state(), $keys())),
	'the undo\'s unload refused: undone all the same, and said');
same(array(0, 'available'), $byHand($aside), 'and the aside\'s key left loaded');

// One encrypted under its parent's key has no key of its own to load: nothing is asked, nothing loaded.
$start = $switch('prompt', 'tank');
same('', zfsmSwitchBackPlan($aside)['key'], 'the key of one encrypted under its parent');
same(array('succeeded' => array($aside => $done), 'failed' => array()), $back(''), 'switched back, no passphrase');
same(array(), $keyCalls(), 'no key checked or loaded');
same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');

echo "switch back key tests passed\n";
