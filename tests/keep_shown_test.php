<?php
// Kept as (include/ZFSMKeepShown.php) through the real store and the fake zfs's small pool (ZFSM_TEST_REPL_DIR): the rules that keep each
// snapshot, whose they are, and that what it says the next run removes is what that run's Keep then removes.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
function publish($channel, $message) {}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-shown-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array($work.'/pool', $root.'/boot/config/plugins/zfs.master', $root.'/usr/local/sbin', $root.'/var/log') as $folder) mkdir($folder, 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$GLOBALS['zfsm_root'] = $root;
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
date_default_timezone_set('UTC');

$calls = function() use ($work) {
	$lines = is_file($work.'/calls.log') ? file($work.'/calls.log', FILE_IGNORE_NEW_LINES) : array();
	@unlink($work.'/calls.log');
	return $lines;
};
$made = 100;
// A dataset with its snapshots, oldest first: name => array(taken, props), as zfs lists them.
$dataset = function($zdataset, $snapshots, $props = array()) use ($work, &$made) {
	$put = function($file, $line) use ($work) { file_put_contents($work.'/pool/'.$file, $line."\n", FILE_APPEND); };
	$put('datasets', $zdataset."\tfilesystem");
	foreach ($props as $property => $value) $put('props', "$zdataset\t$property\t$value");
	foreach ($snapshots as $name => list($taken, $set)) {
		$made++;
		$put('marks', "$zdataset@$name\t$made\t$made");
		$put('props', "$zdataset@$name\tcreation\t".strtotime($taken));
		foreach ($set as $property => $value) $put($property === 'hold' ? 'holds' : 'props', "$zdataset@$name\t".($property === 'hold' ? $value : "$property\t$value"));
	}
};
$save = function($jobs) {
	$records = array();
	foreach ($jobs as $id => $job) $records[$id] = $job + array('id' => $id, 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'days', 'minute' => 0, 'hour' => 3, 'days' => range(0, 6), 'keep' => 0);
	same(array('saved' => true, 'why' => ''), zfsmScheduleChange(function() use ($records) { return $records; }), 'the schedules are saved');
	same(array_keys($records), array_keys(zfsmScheduleRead()['valid'] ?? array()), 'and each reads back as a schedule');
};
$cfg = array('snap_prefix' => '', 'snap_pattern' => 'Y-m-d-His', 'snap_utc' => 0, 'replica_accept' => '', 'replica_keep' => 0);
$names = function($zdataset) { return array_column(zfsmKeepSnapshots($zdataset) ?? array(), 'name'); };
// Each snapshot of $zdatasets with what the column says ('' for one it leaves blank), by its name alone; or null.
$texts = function($cfg, ...$zdatasets) use ($names) {
	$shown = zfsmKeepShown(array_merge(...array_map($names, $zdatasets)), $cfg);
	if ($shown === null) return null;
	$by = array();
	foreach ($zdatasets as $zdataset) foreach ($names($zdataset) as $name) $by[substr(strstr($name, '@'), 1)] = $shown[$name]['text'] ?? '';
	return $by;
};

// A copy's repeat: its own snapshots by their tag, by the rules in the order Settings names them; one by hand is none of its.
$tag = array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/data'));
$other = array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'other/data'));
$tiers = array('oct' => array('2026-10-31 03:00', $tag), 'nov' => array('2026-11-30 03:00', $tag), 'held' => array('2026-12-02 03:00', $tag + array('hold' => 'mine')), 'cloned' => array('2026-12-03 03:00', $tag + array('clones' => 'tank/try')),
	'old' => array('2026-12-12 03:00', $tag), 'sunday' => array('2026-12-20 03:00', $tag), 'elsewhere' => array('2026-12-21 03:00', $other), 'thursday' => array('2026-12-24 03:00', $tag), 'friday' => array('2026-12-25 03:00', $tag),
	'hand' => array('2026-12-26 09:00', array()), 'saturday' => array('2026-12-26 03:00', $tag));
$dataset('tank', array());
$dataset('tank/data', $tiers);
$dataset('backup', array());
$dataset('backup/data', array_map(function($snapshot) { return array($snapshot[0], array()); }, $tiers));
$job = array('dataset' => 'tank/data', 'dest' => 'backup/data', 'keep' => '2 3d 2w 2m');
$save(array('0000000a' => $job));
$calls();
same(array('oct' => 'none: next run removes it', 'nov' => 'monthly', 'held' => 'none: held', 'cloned' => 'none: has a clone', 'old' => 'none: next run removes it', 'sunday' => 'weekly', 'elsewhere' => '',
	'thursday' => 'daily', 'friday' => 'newest, daily', 'hand' => '', 'saturday' => 'newest, daily, weekly, monthly'), $texts($cfg, 'tank/data'), 'each snapshot the schedule took says the rules that keep it, or why it is still there');
$shown = zfsmKeepShown($names('tank/data'), $cfg);
$keeps = 'Snapshots to keep in the source of the copy to backup/data: the newest 2, 3 daily, 2 weekly and 2 monthly';
same(array($keeps, $keeps.'. It is not among them, but no run removes it until its hold is off', $keeps.'. It is not among them, but no run removes it while it has a clone',
	$keeps.'. It is not among them, so the next run removes it, unless its copy is held or has a clone'),
	array_map(function($name) use ($shown) { return $shown['tank/data@'.$name]['title']; }, array('sunday', 'held', 'cloned', 'old')), 'and on hover whose rules they are, and why it stays or goes');
// The run's own Keep then removes those, and no other.
$calls();
same('', zfsmKeepPrune('tank/data', array('snapshot' => 'tank/data@saturday', 'dest' => 'backup/data'), '2 3d 2w 2m', $tag[ZFSM_KEEP_TAG]), 'that run\'s Keep has nothing to say');
same(array('destroy tank/data@oct', 'destroy tank/data@old'), array_values(preg_grep('~^destroy tank/~', $calls())), 'and removes the two said to go');

// The copy: blank while it keeps what its source keeps; with Copy Keeps every snapshot counts, whoever took it. '0' keeps all, so nothing to say.
$copied = array_map(function($name) { return substr($name, strlen('backup/data@')); }, $names('backup/data'));
same(array_fill_keys($copied, ''), $texts($cfg, 'backup/data'), 'a copy without Copy Keeps says nothing');
$save(array('0000000a' => array('copy_keeps' => '1 1y') + $job));
$shown = $texts($cfg, 'backup/data');
same(array(count($copied), 'newest, yearly', array('none: next run removes it')), array(count($shown), $shown['saturday'], array_values(array_unique(array_diff_key($shown, array('saturday' => 0))))), 'with Copy Keeps every snapshot of the copy counts');
same('Snapshots to keep in the copy to backup/data: the newest 1 and 1 yearly. It is not among them, so the next run removes it', zfsmKeepShown(array('backup/data@hand'), $cfg)['backup/data@hand']['title'], 'and on hover, Copy Keeps');
$both = zfsmKeepShown(array('tank/data@nov', 'backup/data@nov'), $cfg);
same(array('monthly', 'none: next run removes it'), array($both['tank/data@nov']['text'], $both['backup/data@nov']['text']), 'a list of both says each by its own');
$save(array('0000000a' => array('copy_keeps' => 0) + $job));
same(array_fill_keys($copied, ''), $texts($cfg, 'backup/data'), 'Copy Keeps all says nothing');
$dataset('tank/sent', array('t1' => array('2026-12-25 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('10.0.0.9', 'sent'))), 't2' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('10.0.0.9', 'sent')))));
$save(array('0000000d' => array('dataset' => 'tank/sent', 'dest' => 'sent', 'server' => '10.0.0.9', 'keep' => 1)));
same(array('none: next run removes it', 'Snapshots to keep in the source of the copy to sent on server 10.0.0.9: the newest 1. It is not among them, so the next run removes it'), array_values(zfsmKeepShown(array('tank/sent@t1'), $cfg)['tank/sent@t1']),
	'a trusted server decides for its copy, so nothing there keeps the source');
$save(array('0000000a' => array('dest' => 'backup/data', 'server' => '10.0.0.9', 'copy_keeps' => '1') + $job));
same(array_fill_keys($copied, ''), $texts($cfg, 'backup/data'), 'nor does the dataset here with the name of a server\'s copy');

// Copies under a dataset on another server: a ZFS host's copy, held or cloned, keeps its source, as this server's zfs reaches it; a trusted server's doesn't.
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
mkdir($work.'/ssh', 0700);
$server = array('host' => '192.0.2.8', 'port' => 22, 'key' => 'ssh-ed25519 '.base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20".str_repeat("\x01", 32)));
file_put_contents($work.'/ssh/remotes.json', json_encode(array(array('name' => 'nas') + $server)));
file_put_contents($work.'/ssh/hosts.json', json_encode(array(array('name' => 'box', 'user' => 'root') + $server)));
$why = array();
foreach (array('nas', 'box') as $on) {
	$dataset('tank/to'.$on, array('t1' => array('2026-12-25 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag($on, 'copies/'))), 't2' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag($on, 'copies/')))));
	$save(array('0000000d' => array('dataset' => 'tank/to'.$on, 'dest' => 'copies/', 'server' => $on, 'keep' => 1)));
	$why[$on] = substr(strstr(zfsmKeepShown(array('tank/to'.$on.'@t1'), $cfg)['tank/to'.$on.'@t1']['title'], ', so '), 5);
}
same(array('nas' => 'the next run removes it', 'box' => 'the next run removes it, unless its copy is held or has a clone'), $why, 'copies under a dataset on a trusted server and on a ZFS host');

// Copies of a dataset and below, under one here: each copy by Copy Keeps, each source by its own tag; the copies' own area is no source.
$dataset('tank/apps', array());
$dataset('tank/apps/db', array('d1' => array('2026-12-25 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/'))), 'd2' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/')))));
$dataset('backup/tank', array());
$dataset('backup/tank/apps', array());
$dataset('backup/tank/apps/db', array('c1' => array('2026-12-25 03:00', array()), 'c2' => array('2026-12-26 03:00', array())));
$under = array('dataset' => 'tank/apps', 'dest' => 'backup/', 'keep' => 1, 'copy_keeps' => '2d');
$save(array('0000000b' => $under));
same(array('d1' => 'none: next run removes it', 'd2' => 'newest', 'c1' => 'daily', 'c2' => 'daily'), $texts($cfg, 'tank/apps/db', 'backup/tank/apps/db'), 'copies under a dataset, and their sources');
$shown = zfsmKeepShown(array('tank/apps/db@d2', 'backup/tank/apps/db@c2'), $cfg);
$keeps = 'Snapshots to keep in the source of the copies of tank/apps and below: the newest 1';
same(array($keeps.'. It is not among them, so the next run removes it', $keeps, 'Snapshots to keep in the copies of tank/apps and below: 2 daily'),
	array($shown['tank/apps/db@d1']['title'], $shown['tank/apps/db@d2']['title'], $shown['backup/tank/apps/db@c2']['title']), 'by the schedule that makes them; with Copy Keeps a source goes whatever holds its copy');
$save(array('0000000b' => array('dataset' => '') + $under));
same('Snapshots to keep in the copies of Replicate Every Dataset: 2 daily', zfsmKeepShown(array('backup/tank/apps/db@c2'), $cfg)['backup/tank/apps/db@c2']['title'] ?? null, 'a copy Replicate Every Dataset makes');
$save(array('0000000b' => $under));
// A dataset the run doesn't take now has nothing removed, so neither it nor its copy says anything: Read Only, or gone.
file_put_contents($work.'/pool/props', "tank/apps/db\treadonly\ton\n", FILE_APPEND);
same(array('d1' => '', 'd2' => '', 'c1' => '', 'c2' => ''), $texts($cfg, 'tank/apps/db', 'backup/tank/apps/db'), 'a Read Only source is left out of the run');
$dataset('backup/tank/apps/gone', array('g1' => array('2026-12-25 03:00', array()), 'g2' => array('2026-12-26 03:00', array())));
$dataset('tank/apps/new', array('n1' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/')))));
same(array('g1' => '', 'g2' => '', 'n1' => 'newest'), $texts($cfg, 'backup/tank/apps/gone', 'tank/apps/new'), 'nor does the copy of one that is gone, while another is still said');

// A copy's dataset switched to an older snapshot has no run until Switch Back or Make Permanent, so nothing is said of it or its copy; one
// below only inherits the mark, and a snapshot schedule still takes it. Whether it is part of a switch, not read: null.
$put = function($file, $line) use ($work) { file_put_contents($work.'/pool/'.$file, $line."\n", FILE_APPEND); };
$dataset('tank/moved', array('v1' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/')))), array('zfs.master:switch' => 'to'));
$dataset('tank/moved/kid', array('v2' => array('2026-12-26 03:00', array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/'))), 'v3' => array('2026-12-26 04:00', array(ZFSM_KEEP_TAG => ZFSM_KEEP_SNAPSHOTS))));
$dataset('backup/tank/moved', array('w1' => array('2026-12-26 03:00', array())));
$save(array('0000000b' => array('dataset' => 'tank/moved') + $under));
same(array('v1' => '', 'v2' => 'newest', 'v3' => '', 'w1' => ''), $texts($cfg, 'tank/moved', 'tank/moved/kid', 'backup/tank/moved'), 'a switched dataset\'s copies wait');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL=1');
same(null, zfsmKeepShown(array('tank/moved@v1'), $cfg), 'whether it is switched can\'t be read');
putenv('ZFSM_TEST_SWITCH_SOURCE_FAIL');
$put('props', "tank/moved@v1\t".ZFSM_KEEP_TAG."\t".ZFSM_KEEP_SNAPSHOTS);
$save(array('0000000c' => array('dataset' => 'tank/moved', 'keep' => 1)));
same(array('v1' => 'newest', 'v3' => 'newest'), array_filter($texts($cfg, 'tank/moved', 'tank/moved/kid')), 'while its snapshot schedule goes on');

// Each kind's own run tags what it takes: the column finds it by the same tag.
$dataset('tank/live', array());
$kinds = array('0000001a' => array('dest' => ''), '0000001b' => array('dest' => 'backup/live'), '0000001c' => array('dest' => 'backup/'));
$save(array_map(function($kind) { return $kind + array('dataset' => 'tank/live', 'keep' => 1); }, $kinds));
$whose = array();
foreach (array_keys($kinds) as $k => $id) {
	same(0, zfsmScheduleRun($id, $cfg, strtotime('2026-12-26 05:0'.$k)), 'the run of '.$id);
	$whose[] = zfsmKeepShown(array('tank/live@x'), $cfg)['tank/live@'.zfsmNewSnapshotName($cfg, strtotime('2026-12-26 05:0'.$k))] ?? null;
}
same(array_map(function($what) { return array('text' => 'newest', 'title' => 'Snapshots to keep '.$what.': the newest 1'); }, array('of the snapshot schedule of tank/live', 'in the source of the copy to backup/live', 'in the source of the copies of tank/live and below')),
	$whose, 'a snapshot schedule\'s, a copy\'s and copies under a dataset');

// A snapshot schedule: past ZFSM_KEEP_PER_RUN, the oldest go with the next run and the rest with a coming one, as its run removes them.
$many = array();
for ($k = 1; $k <= ZFSM_KEEP_PER_RUN + 5; $k++) $many['m'.$k] = array('2026-12-'.($k > 40 ? '02' : '01').' '.sprintf('%02d:%02d', 1 + intdiv($k, 60), $k % 60), array(ZFSM_KEEP_TAG => ZFSM_KEEP_SNAPSHOTS));
$dataset('tank/many', $many);
$save(array('0000000c' => array('dataset' => 'tank/many', 'keep' => 2)));
$shown = $texts($cfg, 'tank/many');
$said = function($text) use (&$shown) { return array_keys($shown, $text, true); };
same(array(ZFSM_KEEP_PER_RUN, array('m51', 'm52', 'm53'), array('m54', 'm55')), array(count($said('none: next run removes it')), $said('none: a coming run removes it'), $said('newest')), 'at most 50 with the next run');
same('Snapshots to keep of the snapshot schedule of tank/many: the newest 2. It is not among them, so a coming run removes it (each removes 50 at most, the oldest first)', zfsmKeepShown($names('tank/many'), $cfg)['tank/many@m51']['title'], 'and on hover why it waits');
same('Snapshots to keep of the snapshot schedule of tank/many: the newest 2. It is not among them, so the next run removes it', zfsmKeepShown($names('tank/many'), $cfg)['tank/many@m50']['title'], 'with no copy to keep it');
$calls();
same(array(), zfsmScheduleSnapshotKeep('tank', array('tank/many'), 2), 'that run\'s Keep removes all it may');
same(array_map(function($name) { return 'destroy tank/many@'.$name; }, $said('none: next run removes it')), array_values(preg_grep('~^destroy ~', $calls())), 'the ones said to go next');
$dataset('tank/lots', array_map(function($snapshot) { return array($snapshot[0], array(ZFSM_KEEP_TAG => zfsmKeepTag('', 'backup/lots'))); }, $many));
$save(array('0000000a' => array('dataset' => 'tank/lots', 'dest' => 'backup/lots', 'keep' => 2)));
same('Snapshots to keep in the source of the copy to backup/lots: the newest 2. It is not among them, so a coming run removes it (each removes 50 at most, the oldest first), unless its copy is held or has a clone',
	zfsmKeepShown($names('tank/lots'), $cfg)['tank/lots@m51']['title'], 'nor does a coming run remove one whose copy stays');

// Keep Replicas: the copies this server receives, below the area of a server whose key may send them, each receive removing the rest.
mkdir($root.'/boot/config/ssh/root', 0700, true);
file_put_contents($root.'/boot/config/ssh/root/authorized_keys', 'restrict,from="192.0.2.7",command="'.ZFSM_REPLICA_SERVE.' tower" ssh-ed25519 AAAA root@tower'."\n");
$recv = array('r1' => array('2026-12-25 03:00', array()), 'r2' => array('2026-12-26 03:00', array()));
$dataset('tank/recv/tower', array('area' => array('2026-12-25 03:00', array())));
$dataset('tank/recv/tower/data', $recv);
$accepts = array('replica_accept' => 'tank/recv', 'replica_keep' => 1) + $cfg;
$save(array());
$calls();
same(array('r1' => 'none: next receive removes it', 'r2' => 'newest', 'area' => ''), $texts($accepts, 'tank/recv/tower/data', 'tank/recv/tower'), 'a received copy, but not the area it is in');
same('Keep Replicas: the newest 1. It is not among them, so the next receive removes it', zfsmKeepShown(array('tank/recv/tower/data@r1'), $accepts)['tank/recv/tower/data@r1']['title'], 'and on hover, Keep Replicas');
same(array('r1' => '', 'r2' => ''), $texts(array('replica_keep' => 0) + $accepts, 'tank/recv/tower/data'), 'nothing without Keep Replicas');
$dataset('tank/recv/cache/data', $recv);
same(array('r1' => '', 'r2' => ''), $texts($accepts, 'tank/recv/cache/data'), 'nor for one no server\'s key sends into');
$dataset('tank/tower/data', $recv);
same(array('r1' => '', 'r2' => ''), $texts(array('replica_accept' => 'tank') + $accepts, 'tank/tower/data'), 'nor where this server takes no copies: a pool\'s own dataset accepts none');
$save(array('0000000a' => $job));
$shown = $texts($accepts, 'tank/data', 'tank/recv/tower/data');
same(array('monthly', 'newest'), array($shown['nov'], $shown['r2']), 'and beside a schedule\'s snapshots, each says its own');

// Nothing counts them: no column, and not one more zfs read. A schedule that never repeats, or keeps all, is none.
$listed = array('tank/data@nov', 'tank/data@hand');
$calls();
foreach (array(array(), array('0000000a' => array('keep' => 0) + $job), array('0000000c' => array('dataset' => 'tank/many', 'keep' => 2))) as $jobs) {
	$save($jobs);
	$calls();
	same(array(array(), array()), array(zfsmKeepShown($listed, $cfg), $calls()), 'no rules count these snapshots');
}
// What can't be read is null, which the page says: the schedules, what the run takes, or the snapshots.
$save(array('0000000a' => $job));
same('monthly', zfsmKeepShown($listed, $cfg)['tank/data@nov']['text'], 'read again');
foreach (array('ZFSM_TEST_COVER_FAIL=1', 'ZFSM_TEST_COVER_FAIL=silent', 'ZFSM_TEST_KEEP_LIST_FAIL=tank/data') as $fail) {
	putenv($fail);
	same(null, zfsmKeepShown($listed, $cfg), $fail);
	putenv(strstr($fail, '=', true));
}
file_put_contents(zfsmScheduleFile(), '{');
same(null, zfsmKeepShown($listed, $cfg), 'schedules.json that can\'t be read');

echo "keep shown tests passed\n";
