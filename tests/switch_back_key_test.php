<?php
// Switch back of an encryption root (include/ZFSMSwitchBack.php), switched by the real Switch run (zfsmSwitchRun) on the fake zfs's small pool
// (ZFSM_TEST_REPL_DIR): the passphrase checked before any change, the aside's key loaded once promoted back only when it is not.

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
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_PASSPHRASE=secret');
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$add = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, implode("\n", $lines)."\n", FILE_APPEND); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$drop = function($file, $pattern) use ($pool, $read) { $pool($file, array_values(preg_grep($pattern, $read('pool/'.$file), PREG_GREP_INVERT))); };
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
// tank/data and kid switched to b, nob moved across, all under $root's key at $location; its pool and keys as they were before the switch.
$switch = function($location, $root = 'tank/data') use ($pool, $state, $keys, $now) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/nob\tfilesystem"));
	$pool('marks', array("tank/data@a\t1\t1", "tank/data@b\t2\t2", "tank/data@c\t3\t3", "tank/data/kid@b\t4\t2"));
	$pool('holds', array());
	$props = array("$root\tencryption\taes-256-gcm", "$root\tkeylocation\t$location", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes", "tank/data/nob\tmounted\tyes");
	foreach (array('tank/data', 'tank/data/kid', 'tank/data/nob') as $below) if ($below !== $root) array_push($props, "$below\tencryption\taes-256-gcm", "$below\tencryptionroot\t$root");
	$pool('props', $props);
	$start = array($state(), $keys());
	same(array(), zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now, 'secret')['failed'], "switched, $root's key at $location");
	return $start;
};
// As after a reboot: zfs keeps no key, and Unlock loads only the dataset's, its root's; the aside's own, still loaded since the switch, is not.
$reboot = function() use ($drop, $add, $aside) {
	$drop('props', '/^'.preg_quote($aside, '/').'\tkeystatus\t/');
	$add('props', array("$aside\tkeystatus\tunavailable"));
};
$back = function($passphrase, $env = '') use ($aside, $later, $work) {
	@unlink($work.'/calls.log');
	if ($env !== '') putenv($env);
	$answer = zfsmSwitchBackRun($aside, zfsmSwitchBackPlan($aside)['token'] ?? '', $later, $passphrase);
	if ($env !== '') putenv(strstr($env, '=', true));
	return $answer;
};
$keyCalls = function() use ($read) { return array_values(preg_grep('/^(load-key |get -H -o value,source keystatus )/', $read('calls.log'))); };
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

// In the boot it was switched in, the aside's key is still loaded once promoted back: checked, and not loaded again.
same(array('succeeded' => array($aside => $done), 'failed' => array()), $back('secret'), 'switched back in the same boot');
same(array('load-key -n tank/data', "get -H -o value,source keystatus $aside"), $keyCalls(), 'the key checked, the aside\'s read, and not loaded again');
same(array($plus($start[0], $made), $plus($start[1], $madeKeys)), array($state(), $keys()), 'the pool as before the switch and the preview, each mounted, each key loaded');
same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');

// After a reboot, the aside's key is loaded once it is promoted back, before any rename, so each mounts: from the passphrase, or the key's file.
foreach (array('prompt' => 'secret', 'file:///root/data.key' => '') as $location => $passphrase) {
	$start = $switch($location);
	$reboot();
	same(array('succeeded' => array($aside => $done), 'failed' => array()), $back($passphrase), "switched back after a reboot, the key at $location");
	same(array('load-key -n tank/data', "promote $aside", "promote $aside/kid", "load-key $aside", "rename -u tank/data $preview"),
		array_slice(array_values(preg_grep('/^(load-key|promote|rename) /', $read('calls.log'))), 0, 5), 'the key checked, then the aside\'s loaded after the promotes, before the renames');
	same(array($plus($start[0], $made), $plus($start[1], $madeKeys)), array($state(), $keys()),
		'the pool as before the switch and the preview, each mounted, each key loaded');
	same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
	same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');
}

// After a reboot, the load failing, a step after it failing, or the aside's key status unread: undone to the switched pool as zfs shows it (a key loaded
// stays loaded, as after a switch in its boot), the dataset's key still loaded and each mounted again, saying why.
$nobody = '. No process using it could be found; a reboot may clear a stale mount';
foreach (array(
	array('ZFSM_TEST_KEY_FAIL=load', "Key load error: Incorrect key provided for '$aside'", array('load-key -n tank/data', "get -H -o value,source keystatus $aside", "load-key $aside"), 'the load'),
	array('ZFSM_TEST_RENAME_FAIL=tank/data', "cannot rename 'tank/data': dataset is busy$nobody", array('load-key -n tank/data', "get -H -o value,source keystatus $aside", "load-key $aside"), 'a rename after it'),
	array('ZFSM_TEST_PREVIEW_GET_FAIL=keystatus', "$aside could not be read: cannot get property for '$aside': Input/output error", array('load-key -n tank/data', "get -H -o value,source keystatus $aside"),
		'the aside\'s key status unread'),
) as list($env, $why, $calls, $what)) {
	$switch('prompt');
	$reboot();
	$was = array($state(), $keys());
	same(array(array($aside => $why.'. Nothing was switched back'), $was, $calls), array($back('secret', $env)['failed'], array($state(), $keys()), $keyCalls()),
		"after a reboot, $what failing: undone");
	same(array('tank/data yes', 'tank/data/kid yes', 'tank/data/nob yes'), array_values(array_map(function($row) { return preg_replace('/ .* /', ' ', $row); },
		preg_grep('/^tank\/data(\/kid|\/nob)? /', $state()))), 'and the dataset\'s tree mounted');
}

// One encrypted under its parent's key has no key of its own to load: nothing is asked, nothing loaded.
$start = $switch('prompt', 'tank');
same('', zfsmSwitchBackPlan($aside)['key'], 'the key of one encrypted under its parent');
same(array('succeeded' => array($aside => $done), 'failed' => array()), $back(''), 'switched back, no passphrase');
same(array(), $keyCalls(), 'no key checked or loaded');
same(array(), zfsmDiscardPreview($preview)['failed'], 'the preview discarded');
same($start, array($state(), $keys()), 'and the pool and its keys as before the switch');

echo "switch back key tests passed\n";
