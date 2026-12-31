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
$joined = function($zdataset, $dest = 'backup/') use ($sync) { return array_map(function($name) use ($zdataset, $dest) { return $zdataset.$name."\tzfs.master:schedule\t".zfsmKeepTag('', $dest); }, $zdataset === 'tank/data' ? array('@autosnap_2026-12-01_00:00:01_daily', $sync) : array($sync)); };
// In $props a mark of Take Over's: it tagged the script's snapshots for the copies under backup too.
$setup = function($extra = array(), $marks = array(), $props = array()) use ($pool, $sync, $c, $joined) {
	if (preg_grep('/\tzfs\.master:takeover\t/', $props)) $props = array_merge($joined('tank/data'), $joined('tank/data/kid'), $props);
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
$none = 'No backup Syncoid made of tank/data or those below it is left to move, and no Sanoid or Syncoid snapshot there has to join another Keep, so there is nothing to take over again';
$unmoved = 'Taking tank/data over again would change nothing now';
same(array(array(false, false, false), $unmoved.'. These stay until Replication copies their datasets: '.$c.' (a copy of tank/data)', true),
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
$jobs(array(array('dataset' => '', 'leave_out' => array('data')) + $job));
$offered[] = $dialog('tank/data');
$jobs(array(array('dataset' => '') + $job));
$offered[] = $dialog('tank/data');
$jobs(array(array('server' => 'box') + $job));
$offered[] = $dialog('tank/data');
same(array(true, true, false, false, true, false, false, true, true), $offered,
	'Take Over Again is offered on one taken over and on one below it, not on one never taken over, nor with Replication None, into its own pool or left out of Replicate Every Dataset; with that taking it, to a ZFS host, or to a server with this plugin, whose schedule does not count its snapshots yet, it is');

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

// The schedules of those below ran before the one above: its copy is where it goes, and none of theirs below it is said to be in the way.
$setup();
$pool('props', array_merge(array("tank/data\tzfs.master:takeover\t1750000000"), array($c."\tcreation\t1700000000", $c."/kid\tcreation\t1700000000")));
$own = array($job, array('id' => '0c0c0c0c', 'dataset' => 'tank/data/kid') + $job, array('id' => '0d0d0d0d', 'dataset' => 'tank/data/plain') + $job);
$jobs($own);
same('', $take()['error'], 'moved, each with a schedule of its own');
foreach (array('0c0c0c0c', '0d0d0d0d') as $id) $ran[] = zfsmScheduleCopiesMade(zfsmScheduleRead()['valid'][$id], zfsmScheduleRead()['valid'], $cfg, time() + 60, 30)[1];
same(array(array(false, false), $none), array($ran, $review()['error'] ?? ''), 'with only those below copied since, there is still nothing to move');

// A scheduled copy ran first: the place is taken, so the copy stays, and it says why.
$setup(array('backup/tank', 'backup/tank/data'), array('tank/data@auto-20261204000000'."\t104\t40", 'backup/tank/data@auto-20261204000000'."\t104\t9"), array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\treadonly\ton"));
same($unmoved.'. These stay where they are: '.$c.': backup/tank/data already exists; '.$c.'/kid: below '.$c.', which stays', $review()['error'] ?? '', 'one whose place a scheduled copy took is refused, saying so');

// The copy is there already, changed since its newest snapshot: rolling it back is something to do; unchanged, nothing is.
$at = array('backup/tank', 'backup/tank/data');
$there = array('backup/tank/data'.$sync."\t103\t9");
$setup($at, $there, array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096"));
$changed = $only($review(), 'again', 'moves', 'rollbacks');
$setup($at, $there, array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\treadonly\ton"));
same(array(array(true, 'backup/tank/data (there already)', 'backup/tank/data (4 KiB)'), 0), array($changed, strpos($review()['error'] ?? '', $unmoved.'. These stay where they are: '.$c.': backup/tank/data already exists')),
	'one there already is taken again to roll back what changed in it, and refused when nothing did');

// Read Only already, as after a rollback that failed, or with a snapshot taken by hand as its newest: what changed in it is still rolled back.
$setup($at, $there, array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096", "backup/tank/data\treadonly\ton"));
$changed = array($only($review(), 'again', 'rollbacks'));
$setup($at, array_merge($there, array("tank/data@before-upgrade\t105\t50", "backup/tank/data@before-upgrade\t105\t10")), array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096"));
$changed[] = $only($review(), 'again', 'rollbacks');
same(array_fill(0, 2, array(true, 'backup/tank/data (4 KiB)')), $changed, 'one Read Only already, or whose newest snapshot is no script\'s, is still rolled back');

// A schedule's own copy below one there already is left as it is while that one is rolled back.
$setup(array_merge($at, array('backup/tank/data/plain')), array_merge($there, array("tank/data/plain@auto-20261204000000\t305\t60", "backup/tank/data/plain@auto-20261204000000\t305\t11")),
	array("tank/data\tzfs.master:takeover\t1750000000", "backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096", "backup/tank/data/plain\twritten\t512", "backup/tank/data/plain\treadonly\ton"));
@unlink($work.'/calls.log');
same(array(array('said' => 'tank/data taken over from Sanoid and Syncoid; 3 of their snapshots join Keep; rolled back backup/tank/data (4 KiB)', 'error' => ''), array('rollback backup/tank/data'.$sync), array()),
	array($take(), array_values(preg_grep('/^(rollback|rename|destroy) /', $read('calls.log'))), preg_grep('~^(set|unmount) .*backup/tank/data/plain$~', $read('calls.log'))),
	'one there already is rolled back, which the answer says, and a schedule\'s own copy below it is left as it is');

// So with one a Replication of its own puts there, the first time with that one taken over before, and one whose Replication is None since.
$plain = array(array_merge($at, array('backup/tank/data/plain')), array_merge($there, array("tank/data/plain@auto-20261204000000\t305\t60", "backup/tank/data/plain@auto-20261204000000\t305\t11")));
$places = array("backup/tank/data\tcreation\t1700000100", "backup/tank/data\twritten\t4096", "backup/tank/data/plain\treadonly\ton");
$its_own = array('id' => '0b0b0b0b', 'dataset' => 'tank/data/plain') + $job;
$changed = array();
foreach (array(array('tank/data', array($job, $its_own)), array('tank/data/plain', array($job)), array('tank/data', array($job, array('every' => 'none', 'dest' => '/') + $its_own))) as list($before, $set)) {
	$setup($plain[0], $plain[1], array_merge($places, array($before."\tzfs.master:takeover\t1750000000")));
	$jobs($set);
	$changed[] = $only($review(), 'rollbacks');
}
same(array_fill(0, 3, array('backup/tank/data (4 KiB)')), $changed, 'a schedule\'s own copy below does not hold back the rollback, whoever its Replication is from or was, or when it was taken over');

// A dataset of the owner's own there, no copy, would go Read Only and unmounted with the one above it: the review names it, and it is left alone.
$jobs(array($job));
$own_there = array();
foreach (array("mounted\tyes", "readonly\toff") as $as) {
	$setup($plain[0], $there, array("backup/tank/data\tcreation\t1700000100", "backup/tank/data/plain\treadonly\ton", 'backup/tank/data/plain'."\t".$as));
	@unlink($work.'/calls.log');
	$own_there[] = array(strpos($review()['stays'], 'backup/tank/data: backup/tank/data/plain is below it but is no copy Syncoid made of tank/data/plain: move it out first') !== false,
		$take()['error'], preg_grep('~^(set readonly|set canmount|unmount) .*backup/tank/data~', $read('calls.log')));
}
same(array_fill(0, 2, array(true, '', array())), $own_there, 'one that is no copy, mounted or not Read Only, is named by the first review, and nothing there is set or unmounted');

// One there already that was busy the first time: pressed again, it is made as copies made here are; then nothing is left.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem", "backup/tank\tfilesystem", "backup/tank/data\tfilesystem"));
$pool('marks', array('tank/data'.$sync."\t103\t30", $there[0]));
$pool('props', array("backup/tank/data\tcreation\t1700000100", "backup/tank/data\tmounted\tyes"));
putenv('ZFSM_TEST_UNMOUNT_FAIL=backup/tank/data');
$busy = $take()['error'];
putenv('ZFSM_TEST_UNMOUNT_FAIL');
$left = array($prop('tank/data', ZFSM_TAKE_OVER_MARK) !== null, $prop('backup/tank/data', 'readonly'));
same(array(1, array(true, null), array(true, 'backup/tank/data (there already)'), '', array('no', 'on'), $none),
	array(preg_match('/was not set as copies made here are: cannot unmount/', $busy), $left, $only($review(), 'again', 'moves'), $take()['error'], array($prop('backup/tank/data', 'mounted'), $prop('backup/tank/data', 'readonly')), $review()['error'] ?? ''),
	'one there already that was busy is taken again: unmounted and Read Only, then nothing is left ('.$busy.')');

// A rename would take a schedule's own copy below it along, away from where that schedule goes.
$setup(array('backup/old', 'backup/old/tank', 'backup/old/tank/data', 'backup/old/tank/data/plain'), array('backup/old/tank/data'.$sync."\t103\t14", "tank/data/plain@auto-20261204000000\t305\t60", "backup/old/tank/data/plain@auto-20261204000000\t305\t11"),
	array("tank/data\tzfs.master:takeover\t1750000000", "backup/old/tank/data\tcreation\t1700000100", "backup/old/tank/data/plain\treadonly\ton"));
$jobs(array($job, array('dest' => 'backup/old/') + $its_own));
same(true, strpos($only($review(), 'stays')[0], 'backup/old/tank/data: backup/old/tank/data/plain is below it but is no copy Syncoid made of tank/data/plain: move it out first') !== false, 'one with another schedule\'s own copy below it stays');

// One below a copy that stays for want of Replication, with Replication of its own: it is said to stay.
$setup();
$jobs(array(array('dataset' => 'tank/data/kid') + $job));
same(array($c.' (a copy of tank/data)', $c.'/kid: below '.$c.', which stays'), $only($review(), 'unset', 'stays'), 'one below with Replication of its own is said to stay');
$jobs(array($job));

// One a repeat set in Replicate goes on into needs no Replication: it is said to stay, as that schedule's.
$setup();
$jobs(array(array('dest' => $c) + $job));
same(array('', $c.': a schedule sends copies into it (the copy to '.$c.'); '.$c.'/kid: below '.$c.', which stays'), $only($review(), 'unset', 'stays'), 'one a repeat goes on into is not said to want Replication');

// With Destructive Mode off, as installed, or a copy that can't go where the one below it could: what stays and why, not that nothing is left.
$setup(array(), array(), array("tank/data\tzfs.master:takeover\t1750000000"));
$jobs(array($job));
$told = array(zfsmTakeOverPreview('tank/data', array('destructive_mode' => 0) + $cfg)['error'] ?? '');
$jobs(array(array('dest' => 'usb/') + $job, array('id' => '0b0b0b0b', 'dataset' => 'tank/data/kid') + $job));
$setup(array(), array(), array_merge(array("tank/data\tzfs.master:takeover\t1750000000"), $joined('tank/data', 'usb/')));
$told[] = $review()['error'] ?? '';
same(array(array($unmoved.'. These stay where they are: '.$c.': moving it renames it, and renames need Destructive Mode: Cancel, turn it on in Settings, ZFS Master NG, then Take Over; '.$c.'/kid: below '.$c.', which stays',
	$unmoved.'. These stay where they are: '.$c.': tank/data\'s copies go into pool usb, and a copy can\'t move to another pool; '.$c.'/kid: below '.$c.', which stays'), $c.'/kid to backup/tank/data/kid'),
	array($told, $review('tank/data/kid')['moves'] ?? ''), 'what holds each back is said, and the one below can still go by itself');

// A copy sent with --no-sync-snap holds Sanoid's snapshots alone: its newest gets a bookmark, so once Keep has removed them it is still found, and added to.
$nosync = array("autosnap_2026-12-01_00:00:01_daily\t101\t10", "autosnap_2026-12-02_00:00:01_daily\t102\t20");
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem", "backup/zfs_backups\tfilesystem", $c."\tfilesystem"));
$pool('marks', array_merge(preg_replace('~^~', 'tank/data@', $nosync), array("tank/data@autosnap_2026-12-03_00:00:01_daily\t103\t30"), preg_replace('~^~', $c.'@', $nosync)));
$pool('props', array($c."\tcreation\t1700000000"));
$snapshots = array('id' => '0e0e0e0e') + zfsmScheduleSnapshotRecord('tank/data', 'hourly', '', '', 1);
$jobs(array($snapshots));
same(array($c.' (a copy of tank/data)', 1), array($review()['unset'], preg_match('/ The newest of them on each copy here, and Syncoid\'s newest .* get a bookmark first,/', $review()['keep'])), 'it is named as one that would stay, its newest snapshot to get a bookmark');
$take();
$kept = zfsmScheduleRead()['valid'];
zfsmScheduleSnapshotsTaken($kept['0e0e0e0e'], $kept, $cfg, time() + 60, 30);
same(array(array(), array("tank/data#autosnap_2026-12-02_00:00:01_daily\t102\t20")), array(preg_grep('~^tank/data@autosnap~', $read('pool/marks')), array_values(preg_grep('~^tank/data#~', $read('pool/marks')))),
	'Keep removes Sanoid\'s, and the bookmark of the one the copy holds stays');
$jobs(array($snapshots, $job));
same(array($c.' to backup/tank/data', ''), array($review()['moves'] ?? $review()['error'], $take()['error']), 'Replication set later, Take Over Again moves it');
@unlink($work.'/calls.log');
$kept = zfsmScheduleRead()['valid'];
$run = zfsmScheduleCopiesMade($kept['0a0a0a0a'], $kept, $cfg, time() + 120, 30);
same(array(false, 1, array()), array($run[1], count(preg_grep('/^send (?!.*-n ).* -i /', $read('calls.log'))), preg_grep('/^send (?!.*(-n | -i ))/', $read('calls.log'))), 'and the first run sends only the changes ('.$run[0].')');

// Save says to press it when Replication gives one taken over a new place, not when it only changes the time.
$setup(array(), array(), array("tank/data\tzfs.master:takeover\t1750000000"));
$jobs(array());
mkdir($root.'/usr/local/sbin', 0700, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#/bin/bash\n");
$part = function($every, $time = '', $under = '') { return array('every' => $every, 'time' => $time, 'days' => '0,1,2,3,4,5,6', 'keep' => 0, 'note' => '', 'copy_keeps' => null, 'under' => $under, 'server' => ''); };
$press = array();
foreach (array(array('hourly', '', 'backup'), array('days', '03:00', 'backup'), array('days', '03:00', 'backup/zfs_backups'), array('none', '', '')) as list($every, $time, $under)) {
	$saved = zfsmScheduleDialogSave('tank/data', $part('default'), $part($every, $time, $under), $cfg);
	$press[] = array($saved['saved'], strstr($saved['said'], '. If Syncoid made a backup') ?: '');
}
$first = '. If Syncoid made a backup of tank/data, open its Schedules again and press Take Over Again before the first run, or that run may send everything again';
same(array(array(true, $first), array(true, ''), array(true, $first), array(true, '')), $press, 'Replication saved on one taken over says to press Take Over Again when its copies get a new place alone');

// Default can start it too, by the schedule above: said then, and not when Default changes nothing or nothing above copies.
$above = array('id' => '0c0c0c0c', 'dataset' => 'tank') + $job;
$own_none = array('id' => '0d0d0d0d') + zfsmScheduleCopiesRecord('tank/data', 'none', '', '', '', 0, null, '');
$press = array();
foreach (array(array($above, $own_none), array($above), array($own_none)) as $before) {
	$jobs($before);
	$saved = zfsmScheduleDialogSave('tank/data', $part('default'), $part('default'), $cfg);
	$press[] = array($saved['saved'], strpos($saved['said'], 'press Take Over Again before the first run') !== false);
}
same(array(array(true, true), array(true, false), array(true, false)), $press, 'Default says it too when the schedule above then copies it');

// None of theirs left on the dataset but Take Over's bookmark: the copy still moves, with no word of Keep.
$jobs(array($job));
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem", "backup/zfs_backups\tfilesystem", $c."\tfilesystem"));
$pool('marks', array('tank/data#'.substr($sync, 1)."\t103\t30", "tank/data@auto-20261204000000\t104\t40", $c.$sync."\t103\t6"));
$pool('props', array("tank/data\tzfs.master:takeover\t1750000000", $c."\tcreation\t1700000000"));
same(array(true, true, '', $c.' to backup/tank/data'), $only($review(), 'can_proceed', 'again', 'keep', 'moves'), 'with only the bookmark left the copy moves, and Keep goes unsaid');
same(array('said' => "tank/data taken over from Sanoid and Syncoid; moved '".$c."' to 'backup/tank/data'", 'error' => ''), $take(), 'and none of their snapshots is said to join it');

// The child alone, taken over with the one above it, whose copy a script put elsewhere.
$setup(array('backup/kid'), array('backup/kid'.$sync."\t203\t8"), array("tank/data\tzfs.master:takeover\t1750000000", "backup/kid\tcreation\t1700000200"));
$jobs(array(array('dataset' => 'tank/data/kid') + $job));
same(array(true, 'backup/kid to backup/tank/data/kid'), $only($review('tank/data/kid'), 'again', 'moves'), 'one below, taken over with the one above it, is taken over again by itself');

// The script's copy is gone, as its owner destroyed it: Take Over Again has the Replication set since count the script's snapshots, which nothing would remove else.
$tags = function() use ($read, $prop) { $tags = array(); foreach ($read('pool/marks') as $line) if (preg_match('/^(tank\/data(?:\/kid)?)@(?:autosnap|syncoid)_/', $line, $of)) $tags[$of[1]][] = $prop(strtok($line, "\t"), ZFSM_KEEP_TAG); return $tags; };
$gone = function() use ($pool, $read) { foreach (array('datasets', 'marks') as $file) $pool($file, preg_grep('~^backup/zfs_backups/~', $read('pool/'.$file), PREG_GREP_INVERT)); };
$backup = zfsmKeepTag('', 'backup/');
$jobs(array());
$setup();
same('', $take()['error'], 'taken over before Replication was set');
$gone();
$counts = 'Snapshots to keep in the source count the old Sanoid and Syncoid snapshots';
$press = array();
foreach (array(array(0, '03:00'), array('1', '03:00'), array('1', '04:00')) as list($keep, $time)) {
	$saved = zfsmScheduleDialogSave('tank/data', $part('default'), array('keep' => $keep) + $part('days', $time, 'backup'), $cfg);
	$press[] = array($saved['saved'], strstr($saved['said'], '. If Syncoid made a backup') ?: strstr($saved['said'], '. To have') ?: '');
}
same(array(array(true, $first), array(true, '. To have '.$counts.' too, open the Schedules of tank/data again and press Take Over Again'), array(true, '')), $press,
	'Save says so when Snapshots to keep can count them, not while it is empty or when only the time changes');
$jobs(array());
$saved = zfsmScheduleDialogSave('tank/data', $part('default'), array('keep' => '1') + $part('days', '04:00', 'backup'), $cfg);
same($first.'. Take Over Again also has '.$counts, strstr($saved['said'], '. If Syncoid made a backup'), 'and both when the place is new too');
$copies = function() use ($cfg) { $read = zfsmScheduleRead()['valid']; $job = current(array_filter($read, 'zfsmScheduleCopiesUnder')); return zfsmScheduleCopiesMade($job, $read, $cfg, time() + 60, 30); };
$theirs = function() use ($read) { return count(preg_grep('/^tank\/data(\/kid)?@(autosnap|syncoid)_/', $read('pool/marks'))); };
$run = $copies();
same(array(false, 3), array($run[1], $theirs()), 'until then a run that keeps 1 removes none of them ('.$run[0].')');
$again = $review();
same(array(true, true, '', '', '', true), array_merge($only($again, 'can_proceed', 'again', 'moves', 'stays', 'unset'), array(strpos($again['keep'] ?? '', 'past its rules: the copies of tank/data and below (tank/data, tank/data/kid).') !== false)), 'the review: nothing moves, their snapshots join the Keep of the copies');
same(array('said' => 'tank/data taken over from Sanoid and Syncoid; 3 of their snapshots join Keep', 'error' => ''), $take(), 'it says what joined');
same(array('tank/data' => array($backup, $backup), 'tank/data/kid' => array($backup)), $tags(), 'each now has the tag of the copies');
same($none, $review()['error'] ?? '', 'then nothing is left');
// Snapshots to keep emptied, then set again: they count already, so Save has nothing to press for; one it can't read is said, as a press says why.
$press = array();
foreach (array(array(0, ''), array('1', ''), array(0, ''), array('1', 'tank/data')) as list($keep, $fails)) {
	putenv('ZFSM_TEST_KEEP_LIST_FAIL='.$fails);
	$saved = zfsmScheduleDialogSave('tank/data', $part('default'), array('keep' => $keep) + $part('days', '04:00', 'backup'), $cfg);
	$press[] = array($saved['saved'], strpos($saved['said'], 'Take Over Again') !== false);
}
putenv('ZFSM_TEST_KEEP_LIST_FAIL');
same(array(array(true, false), array(true, false), array(true, false), array(true, true)), $press, 'with Snapshots to keep emptied and set again Save does not send to Take Over Again');
$run = $copies();
same(array(false, 0), array($run[1], $theirs()), 'and the next run removes them ('.$run[0].')');

// Those of one below alone are enough; ones that can't be read refuse the review.
$kid_waits = array("tank/data\tzfs.master:takeover\t1750000000", 'tank/data/kid'.$sync."\tzfs.master:schedule\tsnapshots");
$keeps = array('keep' => 1) + $job;
$setup(array(), array(), $kid_waits);
$jobs(array($keeps));
$gone();
same(true, $review()['can_proceed'], 'one below that waits is enough');
putenv('ZFSM_TEST_KEEP_LIST_FAIL=tank/data');
same(array(false, true), array($review()['can_proceed'], strpos($review()['error'], 'Which schedule removes the Sanoid and Syncoid snapshots now could not be read: ') === 0), 'one that can\'t be read is not said to be done: '.($review()['error'] ?? ''));
putenv('ZFSM_TEST_KEEP_LIST_FAIL');
putenv('ZFSM_TEST_KEEP_LIST_HANG=tank/data');
$from = microtime(true);
$hung = zfsmWithDeadline(1, function() use ($sync) { return zfsmTakeOverKeepElsewhere(array('tank/data' => array('snapshots', array('tank/data'.$sync), array(), true))); });
same(array('Which schedule removes the Sanoid and Syncoid snapshots now could not be read: zfs timed out', true), array($hung, microtime(true) - $from < 15), 'a pool that hangs is said, not waited for');
putenv('ZFSM_TEST_KEEP_LIST_HANG');

// With Snapshots to keep empty the copies' schedule keeps all, so nothing is gained by joining it, and a snapshot schedule may be removing them.
$jobs(array(array('keep' => 0) + $job));
same($none, $review()['error'] ?? '', 'with Snapshots to keep empty there is nothing to take over again');

// To a server with this plugin no copy moves, but its schedule counts their snapshots, also when only one below has any left.
$pool('marks', preg_grep('~^tank/data@(autosnap|syncoid)_~', $read('pool/marks'), PREG_GREP_INVERT));
$jobs(array());
$saved = zfsmScheduleDialogSave('tank/data', $part('default'), array('keep' => '1', 'server' => 'nas') + $part('days', '03:00', 'backup'), $cfg);
same(array(true, '. To have '.$counts.' too, open the Schedules of tank/data again and press Take Over Again'), array($saved['saved'], strstr($saved['said'], '. To have')), 'Save says so for a server with this plugin ('.$saved['why'].$saved['said'].')');
same(array(true, true, '', zfsmKeepTag('nas', 'backup/')), array($dialog('tank/data'), $review()['can_proceed'], $take()['error'], $tags()['tank/data/kid'][0]), 'Schedules offers it, and they join that schedule');
same($none, $review()['error'] ?? '', 'then nothing is left there either');
$pool('marks', preg_grep('~^tank/data/kid@(autosnap|syncoid)_~', $read('pool/marks'), PREG_GREP_INVERT));
$jobs(array());
$saved = zfsmScheduleDialogSave('tank/data', $part('default'), array('keep' => '1', 'server' => 'nas') + $part('days', '03:00', 'backup'), $cfg);
same(array(true, false), array($saved['saved'], strpos($saved['said'], 'Take Over Again') !== false), 'with none of theirs left Save says nothing of them');

// Copied by a repeat set in Replicate alone: offered too.
$setup(array(), array(), $kid_waits);
$jobs(array(array('id' => '0f0f0f0f', 'dest' => 'usb/data', 'keep' => 1) + $job));
same(true, $dialog('tank/data'), 'a repeat set in Replicate has it offered too');

echo "take over again tests passed\n";
