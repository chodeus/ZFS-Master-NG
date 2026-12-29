<?php
// Take Over pressed before Replication was set, then again once it is (include/ZFSMScheduleTakeOver.php): the copy Syncoid made moves the second time,
// through the real cover read and the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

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

$work = sys_get_temp_dir().'/zfsm-takeover-again-'.getmypid().'-'.bin2hex(random_bytes(4));
foreach (array('pool', 'root/boot/config/plugins/zfs.master', 'root/var/log', 'ssh') as $dir) mkdir($work.'/'.$dir, 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$root = $GLOBALS['zfsm_root'] = $work.'/root';
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1, 'destructive_mode' => 1);
$jobs = function($jobs) use ($root) { file_put_contents($root.'/boot/config/plugins/zfs.master/schedules.json', json_encode($jobs)); };
$review = function($zdataset = 'tank/data') use ($cfg) { return zfsmTakeOverPreview($zdataset, $cfg); };
$only = function($preview, ...$keys) { return array_values(array_map(function($key) use ($preview) { return $preview[$key] ?? null; }, $keys)); };
$take = function($zdataset = 'tank/data') use ($cfg) { return zfsmTakeOver($zdataset, zfsmTakeOverPreview($zdataset, $cfg)['plan'] ?? '', $cfg); };
$dialog = function($zdataset) use ($cfg) { return zfsmScheduleDialogPreview($zdataset, $cfg)['take_over_again']; };
$names = function() use ($read) { $names = array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')); sort($names, SORT_STRING); return $names; };
$prop = function($name, $property) use ($read) { $lines = preg_grep('/^'.preg_quote($name."\t".$property."\t", '/').'/', $read('pool/props')); return $lines ? explode("\t", end($lines))[2] : null; };

// tank/data and its child with the copies a script made of both; tank/off was never Syncoid's, tank/data/plain neither.
$sync = '@syncoid_nas_2026-12-03:00:00:00-GMT08:00';
$c = 'backup/zfs_backups/tank_data';
$setup = function($extra = array(), $marks = array(), $props = array()) use ($pool, $sync, $c) {
	$pool('datasets', array_map(function($name) { return $name."\tfilesystem"; }, array_merge(array('tank', 'tank/data', 'tank/data/kid', 'tank/data/plain', 'tank/off', 'backup', 'backup/zfs_backups', $c, $c.'/kid'), $extra)));
	$pool('marks', array_merge(array("tank/data@autosnap_2026-12-01_00:00:01_daily\t101\t10", 'tank/data'.$sync."\t103\t30", 'tank/data/kid'.$sync."\t203\t31", $c.$sync."\t103\t6", $c.'/kid'.$sync."\t203\t7"), $marks));
	$pool('props', array_merge(array($c."\tcreation\t1700000000", $c."/kid\tcreation\t1700000000", $c."\tmounted\tyes", $c."/kid\tmounted\tyes"), $props));
	$pool('holds', array());
};
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
same(array('', ''), array(zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $key, zfsmKeyFingerprint($key)), zfsmReplicaHostAdd('box', '10.0.20.12', 22, 'backup', $key, zfsmKeyFingerprint($key))), 'nas has this plugin, box is a ZFS host');
$job = array('id' => '0a0a0a0a', 'dataset' => 'tank/data', 'dest' => 'backup/', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);

// The first time with no Replication set: the review names the copy that would stay, not the one below it.
$setup();
$jobs(array());
same(array(true, false, '', '', $c.' (a copy of tank/data)', array()), $only($review(), 'can_proceed', 'again', 'moves', 'stays', 'unset', 'moving'), 'the first review names the copy that stays for want of Replication');
same(array('said' => 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it; 3 of their snapshots join Keep', 'error' => ''), $take(), 'taken over without it, the copy stays');
$none = 'No backup Syncoid made of tank/data or those below it can move to where the scheduled copies go, so there is nothing to take over again';
same(array(array(false, false, false), $none.'. These stay until Replication copies their datasets: '.$c.' (a copy of tank/data)', true),
	array(array($dialog('tank/data'), $dialog('tank/data/kid'), $dialog('tank/off')), $review()['error'] ?? '', in_array($c, $names(), true)), 'with none set yet Schedules has no Take Over Again, and a page left open is told what the copy waits for');

// Where it is offered: taken over, with copies that repeat and go to this server; never one not taken over.
$jobs(array($job, array('id' => '0b0b0b0b', 'dataset' => 'tank/off') + $job));
$offered = array($dialog('tank/data'), $dialog('tank/data/kid'), $dialog('tank/off'));
$jobs(array(array('every' => 'none') + $job));
$offered[] = $dialog('tank/data');
$jobs(array(array('server' => 'nas') + $job));
$offered[] = $dialog('tank/data');
$jobs(array(array('dest' => 'tank/copies/') + $job));
$offered[] = $dialog('tank/data');
$jobs(array(array('server' => 'box') + $job));
$offered[] = $dialog('tank/data');
same(array(true, true, false, false, false, false, true), $offered,
	'Take Over Again is offered on one taken over and on one below it, not on one never taken over, nor with Replication None, to a server with this plugin or into its own pool; to a ZFS host it is');

// Again once Replication is set: the copy moves with the one below it, and the next scheduled copy sends only the changes.
$jobs(array($job));
$again = $review();
same(array(true, true, '', array('tank/data', 'tank/data/kid', 'tank/data/plain'), array('tank/data'), $c.' to backup/tank/data', '', '', $c.'/kid'), $only($again, 'can_proceed', 'again', 'below', 'datasets', 'marks', 'moves', 'stays', 'unset', 'along'), 'again, the review names the move, none as newly taken');
same(1, preg_match('/^Their 3 Sanoid and Syncoid snapshots join the Keep of .*: the copies of tank\/data and below \(tank\/data, tank\/data\/kid\)\./', $again['keep']), 'and that their snapshots join the Keep of the copies now: '.$again['keep']);
$marked = $prop('tank/data', ZFSM_TAKE_OVER_MARK);
same(array('said' => "tank/data taken over from Sanoid and Syncoid; 3 of their snapshots join Keep; moved '".$c."' to 'backup/tank/data'", 'error' => ''), $take(), 'it says what it moved');
same(array(array('backup', 'backup/tank', 'backup/tank/data', 'backup/tank/data/kid', 'backup/zfs_backups', 'tank', 'tank/data', 'tank/data/kid', 'tank/data/plain', 'tank/off'), true, 'on', 'no', null),
	array($names(), (int)$prop('tank/data', ZFSM_TAKE_OVER_MARK) >= (int)$marked, $prop('backup/tank/data', 'readonly'), $prop('backup/tank/data', 'mounted'), $prop('tank/data/plain', ZFSM_TAKE_OVER_MARK)), 'the copy is where the scheduled copies go, Read Only and unmounted, and one below that inherits the mark gets none of its own');
@unlink($work.'/calls.log');
$run = zfsmScheduleCopiesMade(zfsmScheduleRead()['valid']['0a0a0a0a'], zfsmScheduleRead()['valid'], $cfg, time(), 30);
$sends = array_values(preg_grep('/^send (?!.*-n )/', $read('calls.log')));
same(array(false, 3, 2), array($run[1], count($sends), count(preg_grep('~ -i tank/data(/kid)?'.preg_quote($sync, '~').' ~', $sends))), 'the next run sends both only the changes, and in full only the one that had no copy ('.$run[0].')');
same($none, $review()['error'] ?? '', 'a third time there is nothing to move');

// A scheduled copy ran first: the place is taken, so the copy stays, and it says why.
$setup(array('backup/tank', 'backup/tank/data'), array('tank/data@auto-20261204000000'."\t104\t40", 'backup/tank/data@auto-20261204000000'."\t104\t9"), array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\treadonly\ton"));
same($none.'. These stay where they are: '.$c.': backup/tank/data already exists; '.$c.'/kid: below '.$c.', which stays', $review()['error'] ?? '', 'one whose place a scheduled copy took is refused, saying so');

// The copy is there already, changed since its newest snapshot: rolling it back is something to do; unchanged, nothing is.
$at = array('backup/tank', 'backup/tank/data');
$there = array('backup/tank/data'.$sync."\t103\t9");
$setup($at, $there, array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096"));
$changed = $only($review(), 'again', 'moves', 'rollbacks');
$setup($at, $there, array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100"));
same(array(array(true, 'backup/tank/data (there already)', 'backup/tank/data (4 KiB)'), 0), array($changed, strpos($review()['error'] ?? '', $none.'. These stay where they are: '.$c.': backup/tank/data already exists')),
	'one there already is taken again to roll back what changed in it, and refused when nothing did');

// None of theirs left on the dataset but Take Over's bookmark: the copy still moves, with no word of Keep.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem", "backup/zfs_backups\tfilesystem", $c."\tfilesystem"));
$pool('marks', array('tank/data#'.substr($sync, 1)."\t103\t30", "tank/data@auto-20261204000000\t104\t40", $c.$sync."\t103\t6"));
$pool('props', array("tank/data\tzfs.master:takeover\t1750000000", $c."\tcreation\t1700000000"));
same(array(true, true, '', $c.' to backup/tank/data'), $only($review(), 'can_proceed', 'again', 'keep', 'moves'), 'with only the bookmark left the copy moves, and Keep goes unsaid');
same(array('said' => "tank/data taken over from Sanoid and Syncoid; moved '".$c."' to 'backup/tank/data'", 'error' => ''), $take(), 'and none of their snapshots is said to join it');

// The child alone, taken over with the one above it, whose copy a script put elsewhere.
$setup(array('backup/kid'), array('backup/kid'.$sync."\t203\t8"), array("tank/data\tzfs.master:takeover\t1750000000", "backup/kid\tcreation\t1700000200"));
$jobs(array(array('dataset' => 'tank/data/kid') + $job));
same(array(true, 'backup/kid to backup/tank/data/kid'), $only($review('tank/data/kid'), 'again', 'moves'), 'one below, taken over with the one above it, is taken over again by itself');

echo "take over again tests passed\n";
