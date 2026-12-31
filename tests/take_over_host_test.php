<?php
// Take Over of the copies Syncoid made on a ZFS host (include/ZFSMScheduleTakeOverHosts.php): the fake ssh (fixtures/fake_ssh) runs each line in a
// real sh on the host's own id, sudo and zfs, whose fake pool is its own (ZFSM_TEST_HOST_POOL), as a host with its own pools would.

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

$work = sys_get_temp_dir().'/zfsm-takeover-host-'.getmypid().'-'.bin2hex(random_bytes(4));
foreach (array('pool', 'box', 'bin', 'hostbin', 'root/boot/config/plugins/zfs.master', 'root/var/log') as $dir) mkdir($work.'/'.$dir, 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
file_put_contents($root.'/boot/config/plugins/zfs.master/schedules.json', '[]');
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
// $file of the pool here ('pool') or on box ('box').
$pool = function($where, $file, $lines) use ($work) { file_put_contents($work.'/'.$where.'/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1, 'destructive_mode' => 1);
$take = function($zdataset) use ($cfg) { return zfsmTakeOver($zdataset, zfsmTakeOverPreview($zdataset, $cfg)['plan'] ?? '', $cfg); };
$review = function() use ($cfg) { return array_intersect_key(zfsmTakeOverPreview('tank/data', $cfg), array_flip(array('error', 'moves', 'rollbacks', 'stays', 'along', 'allow'))); };
// The plugin log's Take Over lines; its quotes are ? there (zfsmSafeText).
$logged = function() use ($read) { return array_values(preg_grep('/^(Moved|Rolled back) /', array_map(function($line) { return preg_replace('/^\S+ \S+ \S+ \[\d+\] /', '', $line); }, $read('root/var/log/zfs.master.log')))); };

// This server's tools, and box's: its id, sudo, and zfs on its own pool, whose version it says; ZFSM_TEST_HOST_DENY names a verb zfs allow refuses there.
foreach (array('zfs', 'zpool') as $fake) copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
$host_tool = function($name, $body) use ($work) {
	file_put_contents($work.'/hostbin/'.$name, "#!/bin/sh\n".$body);
	chmod($work.'/hostbin/'.$name, 0755);
};
$host_tool('id', "echo \"\${ZFSM_TEST_HOST_UID:-0}\"\n");
$host_tool('sudo', "echo 'sudo: a password is required' >&2\nexit 1\n");
$host_tool('zfs', "[ \"\$*\" = version ] && { printf 'zfs-2.2.6-1\\nzfs-kmod-2.2.6-1\\n'; exit 0; }\n"
	."[ \"\$1\" = \"\${ZFSM_TEST_HOST_DENY:-}\" ] && { printf \"cannot %s '%s': permission denied\\n\" \"\$1\" \"\$2\" >&2; exit 1; }\n"
	."ZFSM_TEST_REPL_DIR=\$ZFSM_TEST_HOST_POOL ZFSM_TEST_CALL_LOG=\$ZFSM_TEST_HOST_CALLS exec \"\$ZFSM_TEST_BIN_DIR/zfs\" \"\$@\"\n");
putenv('ZFSM_TEST_HOST_BIN='.$work.'/hostbin');
putenv('ZFSM_TEST_HOST_POOL='.$work.'/box');
putenv('ZFSM_TEST_HOST_CALLS='.$work.'/box-calls.log');
putenv('ZFSM_TEST_SSH_LOG='.$work.'/ssh.log');
putenv('ZFSM_TEST_FLASH_KEY='.$work.'/flash/ssh/id_ed25519');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same(true, isset(zfsmReplicaKeyMake()['key']), 'this server has its key');
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
same(array('', ''), array(zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), zfsmReplicaHostAdd('box', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key))),
	'this server trusts the server nas, and has the ZFS host box, as its user backup');
$ssh = function() use ($read, $work) { $lines = $read('ssh.log'); @unlink($work.'/ssh.log'); return $lines; };
// The zfs commands box ran, as its sh read them.
$ran = function() use ($ssh) {
	$at = ' -- 10.0.20.12 '.ZFSM_REPLICA_HOST_PATH;
	return array_values(array_map(function($line) use ($at) { return substr($line, strpos($line, $at) + strlen($at)); }, array_filter($ssh(), function($line) use ($at) { return strpos($line, $at) !== false; })));
};
$box_names = function() use ($read) { $names = array_map(function($line) { return explode("\t", $line)[0]; }, $read('box/datasets')); sort($names, SORT_STRING); return $names; };
$box_prop = function($name, $property) use ($read) { $lines = preg_grep('/^'.preg_quote($name."\t".$property."\t", '/').'/', $read('box/props')); return $lines ? explode("\t", end($lines))[2] : null; };

// tank/data and its child here; on box the script's copies of both (<pool>/<parent>/<pool>_<dataset>), made later, mounted as Syncoid leaves them,
// the copy written to after its newest snapshot. Its scheduled copies go under backup/cu on box.
$created = function($names) { return array_map(function($name) { return $name."\tcreation\t1700000000"; }, $names); };
$sync = function($day) { return '@syncoid_tower_2026-12-'.$day.':00:00:00-GMT08:00'; };
$c = 'backup/zfs_backups/tank_data';
$setup = function($box_extra = array(), $box_marks = array(), $box_props = array()) use ($pool, $sync, $c, $created) {
	$pool('pool', 'datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem"));
	$pool('pool', 'marks', array("tank/data@autosnap_2026-12-01_00:00:01_daily\t101\t10", 'tank/data'.$sync('02')."\t102\t20", 'tank/data'.$sync('03')."\t103\t30", 'tank/data/kid'.$sync('03')."\t203\t31"));
	$pool('pool', 'props', array());
	$pool('pool', 'holds', array());
	$names = array_merge(array('backup', 'backup/cu', 'backup/zfs_backups', $c, $c.'/kid'), $box_extra);
	$pool('box', 'datasets', array_map(function($name) { return $name."\tfilesystem"; }, $names));
	$pool('box', 'marks', array_merge(array($c."@autosnap_2026-12-01_00:00:01_daily\t101\t5", $c.$sync('03')."\t103\t6", $c.'/kid'.$sync('03')."\t203\t7"), $box_marks));
	$pool('box', 'props', array_merge($created($names), array($c."\tmounted\tyes", $c."/kid\tmounted\tyes", $c."\twritten\t4096"), $box_props));
	$pool('box', 'holds', array());
};
$job = array('id' => '0a0a0a0a', 'dataset' => 'tank/data', 'dest' => 'backup/cu/', 'server' => 'box', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$jobs = function($jobs) use ($root) { file_put_contents($root.'/boot/config/plugins/zfs.master/schedules.json', json_encode($jobs)); };
$setup();
$jobs(array($job));

// The review, as root on box: the script's copy moves under Copy Under there, rolled back first, its child with it.
$ssh();
same(array('moves' => $c.' to backup/cu/tank/data on server box', 'rollbacks' => $c.' on server box (4 KiB)', 'stays' => '', 'along' => $c.'/kid on server box', 'allow' => array()), $review(),
	'the review names the copy on box that moves, the one it rolls back and how much, and the one below that goes with it, each on server box');
same(1, count(preg_grep('/^login$/', $read('ssh.log'))), 'on one connection to box');

// Take Over: on box the copy is unmounted, set as copies made here are, rolled back, then renamed under a holder made for the level above it.
$ssh();
$taken = $take('tank/data');
$ran_there = $ran();
same(array('', array('backup', 'backup/cu', 'backup/cu/tank', 'backup/cu/tank/data', 'backup/cu/tank/data/kid', 'backup/zfs_backups')), array($taken['error'], $box_names()),
	'Take Over moves the copy and its child under backup/cu on box ('.$taken['said'].')');
same(array('on', 'noauto', 'no', 'on', 'noauto', 'no', '0', 'on'), array($box_prop('backup/cu/tank/data', 'readonly'), $box_prop('backup/cu/tank/data', 'canmount'), $box_prop('backup/cu/tank/data', 'mounted'),
	$box_prop('backup/cu/tank/data/kid', 'readonly'), $box_prop('backup/cu/tank/data/kid', 'canmount'), $box_prop('backup/cu/tank/data/kid', 'mounted'), $box_prop('backup/cu/tank/data', 'written'), $box_prop('backup/cu/tank', 'zfs.master:holder')),
	'both are Read Only and unmounted as copies made here are, the copy rolled back, the level above them an empty holder');
same(array("zfs 'unmount' '".$c."/kid'", "zfs 'unmount' '".$c."'", "zfs 'rollback' '".$c.$sync('03')."'", "zfs 'create' '-o' 'canmount=off' '-o' 'readonly=on' '-o' 'zfs.master:holder=on' 'backup/cu/tank'",
	"zfs 'rename' '".$c."' 'backup/cu/tank/data'"), array_values(preg_grep("/^zfs '(unmount|rollback|create|rename)' /", $ran_there)), 'each step runs by zfs on box, in that order');
same(array('Rolled back ?'.$c.'? to ?'.$c.$sync('03').'? on server box, a copy of ?tank/data? that Syncoid made, dropping 4 KiB written after it',
	'Moved ?'.$c.'? to ?backup/cu/tank/data? on server box, a copy of ?tank/data? that Syncoid made'), $logged(), 'the log names box for each');
same(array(), array_values(preg_grep('/^(rename|rollback|unmount) /', $read('calls.log'))), 'and nothing here is renamed, rolled back or unmounted');

// The next scheduled run sends box's copy only the changes.
@unlink($work.'/calls.log');
$saved = zfsmScheduleRead()['valid'];
$made = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time(), 30);
$sends = array_values(preg_grep('/^send (?!.*-n )/', $read('calls.log')));
same(array(1, 1, 2), array(count(preg_grep('/ -i '.preg_quote('tank/data'.$sync('03'), '/').' tank\/data@auto-/', $sends)), count(preg_grep('/ -i '.preg_quote('tank/data/kid'.$sync('03'), '/').' tank\/data\/kid@auto-/', $sends)),
	count(preg_grep('~^backup/cu/tank/data(/kid)?@auto-~', $read('box/marks')))), 'the next run sends each copy on box only the changes ('.$made[0].')');

// Taken over again once the runs also made a copy on box of one Syncoid never copied: nothing is left to move, and none of the scheduled copies is named.
file_put_contents($work.'/pool/datasets', "tank/data/plain\tfilesystem\n", FILE_APPEND);
$made = zfsmScheduleCopiesMade($saved['0a0a0a0a'], $saved, $cfg, time() + 60, 30);
same(array(true, 'No backup Syncoid made of tank/data or those below it is left to move, and no Sanoid or Syncoid snapshot there has to join another Keep, so there is nothing to take over again'),
	array(in_array('backup/cu/tank/data/plain', $box_names(), true), $review()['error'] ?? ''), 'again, it names none of the scheduled copies on box ('.$made[0].')');

// The first time, a host only one below taken over before copies to is not asked: off now, it would refuse the rest.
$setup();
$pool('pool', 'props', array("tank/data/kid\tzfs.master:takeover\t1900000000"));
$jobs(array(array('dataset' => 'tank/data/kid') + $job));
putenv('ZFSM_TEST_HOST_DENY=list');
$ssh();
same(array(true, false, array('tank/data'), array()), array_merge(array_values(array_intersect_key(zfsmTakeOverPreview('tank/data', $cfg), array('can_proceed' => 0, 'again' => 0, 'datasets' => 0))), array($ssh())),
	'one below on a host that does not answer, taken over before, does not stop the first Take Over of the one above');
putenv('ZFSM_TEST_HOST_DENY');

// What the review says of copies on box that stay, each named with its server; nothing changes on box.
$says = function($box_extra, $box_marks, $box_props = array()) use ($setup, $jobs, $job, $review) {
	$setup($box_extra, $box_marks, $box_props);
	$jobs(array($job));
	return $review();
};
same(array('moves' => $c.' to backup/cu/tank/data on server box', 'rollbacks' => $c.' on server box (4 KiB)', 'stays' => 'backup/zfs_backups/odd on server box: it has snapshots of both tank/data and tank/data/kid, '
	.'so which one it is a copy of is not clear', 'along' => $c.'/kid on server box', 'allow' => array()),
	$says(array('backup/zfs_backups/odd'), array("backup/zfs_backups/odd@autosnap_2026-12-01_00:00:01_daily\t101\t8", 'backup/zfs_backups/odd'.$sync('03')."\t203\t9")),
	'one on box with snapshots of two datasets here stays, saying so, as the copy beside it moves');
same(array('moves' => $c.' to backup/cu/tank/data on server box', 'stays' => ''), array_intersect_key($says(array('backup/orig'), array("backup/orig@autosnap_2026-12-01_00:00:01_daily\t101\t2", 'backup/orig'.$sync('03')."\t103\t3"),
	array("backup/orig\tcreation\t1500000000")), array('moves' => 0, 'stays' => 0)), 'one on box made before tank/data, which Syncoid pulled from it up to its newest snapshot, is no copy: the review names it nowhere');
$review_of = $says(array('tank', 'tank/data'), array("tank/data@autosnap_2026-12-01_00:00:01_daily\t101\t8", 'tank/data'.$sync('03')."\t103\t9"));
same(array($c.' to backup/cu/tank/data on server box', 'tank/data on server box: tank/data\'s copies go into pool backup, and a copy can\'t move to another pool'), array($review_of['moves'] ?? $review_of['error'], $review_of['stays']),
	'a copy on box named as the dataset here is read as box\'s, and stays as one in another pool');
$review_of = $says(array(), array($c.$sync('04')."\t104\t8"));
same(array('', $c.' on server box: which of '.$c.' on server box and tank/data is a copy Syncoid made of the other is not clear: set the copy Read Only first; '.$c.'/kid on server box: below '.$c.', which stays'),
	array($review_of['moves'], $review_of['stays']), 'one whose newest snapshot tank/data lacks is not told apart from it, as two here are not, and stays saying what to do');
$setup(array(), array($c.'/kid'.$sync('04')."\t204\t8"));
$jobs(array(array('dataset' => 'tank/data/kid') + $job));
same(array('stays' => $c.'/kid on server box: which of '.$c.'/kid on server box and tank/data/kid is a copy Syncoid made of the other is not clear: set the copy Read Only first', 'unset' => $c.' on server box (a copy of tank/data)'),
	array_intersect_key(zfsmTakeOverPreview('tank/data', $cfg), array('stays' => 0, 'unset' => 0)), 'one there that waits for Replication is named so, and the one below it by its own reason');
same(array(null, 'backup/b on server box: why', 'backup/a on server box (a copy of tank/data/kid)'),
	array_merge(array(zfsmTakeOverMovePlace('tank/data/kid', array(), array(), 'x', 'box')),
		array_values(array_intersect_key(zfsmTakeOverPlansSaid(array('box' => array(array(), array('backup/a' => array('tank/data/kid'), 'backup/a/x' => array('tank/data/kid/x'), 'backup/b' => 'why'), array(), '')), $cfg), array('stays' => 0, 'unset' => 0)))),
	'one on box whose dataset has no scheduled copies is named with box and its source, apart from those that stay for another reason');

// Without sudo (zfs allow): a mounted copy stays, as backup can't unmount what root mounted; an unmounted one moves, the review naming the zfs allow line.
putenv('ZFSM_TEST_HOST_UID=99');
same(array('moves' => '', 'rollbacks' => '', 'stays' => $c.' on server box: it is mounted, and backup can\'t unmount it without root: Cancel, run zfs unmount '.$c.' there as root, then Take Over; '
	.$c.'/kid on server box: below '.$c.', which stays', 'along' => '', 'allow' => array()), $says(array(), array()), 'a mounted copy there stays, saying what to run as root, and the one below it with it');
$unmounted = array($c."\tmounted\tno", $c."/kid\tmounted\tno");
$allow = 'On server box, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run this there as root: '
	.'zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename backup/zfs_backups';
same(array('moves' => $c.' to backup/cu/tank/data on server box', 'rollbacks' => $c.' on server box (4 KiB)', 'stays' => '', 'along' => $c.'/kid on server box', 'allow' => array($allow)),
	$says(array(), array(), $unmounted), 'unmounted, it moves, and the review names the zfs allow backup needs on the dataset holding it');
$host = array('server' => 'box', 'run' => 'allow', 'remote' => array('user' => 'backup'));
same('On server box, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run these there as root: '
	.'zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename backup/a\\ b; zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename backup/c',
	zfsmTakeOverAllow($host, array('backup/c/tank_x' => array(), 'backup/a b/tank_y' => array(), 'backup/c/tank_z' => array())), 'copies in two datasets there: a line for each, in name order, its space typed as sh reads it');
same(array(array('A'), array('A', 'B')), array(zfsmTakeOverPlansSaid(array('box' => array(array(), array(), array(), 'A'), 'nas' => array(array(), array(), array(), '')), $cfg)['allow'],
	zfsmTakeOverPlansSaid(array('box' => array(array(), array(), array(), 'A'), 'box2' => array(array(), array(), array(), 'B')), $cfg)['allow']), 'one zfs allow paragraph for each host that needs one');
putenv('ZFSM_TEST_HOST_DENY=rename');
$taken = $take('tank/data');
same(array("tank/data taken over, but '".$c."' on server box did not move: cannot rename '".$c."': permission denied. It is unmounted and Read Only where it was. Rolled back already: '".$c."'. "
	."The first scheduled copy of 'tank/data', and of 'tank/data/kid', may send everything", true, 'on'), array($taken['error'], in_array($c, $box_names(), true), $box_prop($c, 'readonly')),
	'a step zfs refuses there says zfs\'s line and leaves the copy where it was, Read Only');
putenv('ZFSM_TEST_HOST_DENY');
putenv('ZFSM_TEST_HOST_UID');

// Box not reached, or not told from the lists: Take Over can't go on, and nothing changes.
$setup();
$jobs(array($job));
$ssh();
$moving = zfsmTakeOverPreview('tank/data', $cfg)['moving'];
putenv("ZFSM_TEST_HOST_DROP_AT='name,guid,createtxg,creation,readonly'");
same('Whether Syncoid made copies on server box could not be read: The connection to box dropped', zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? null,
	'box lost part-way through its answer: the review says so, not a line of it');
putenv('ZFSM_TEST_HOST_DROP_AT');
unlink(zfsmReplicaDownFile('box'));
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: Connection refused');
$refused = zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? '';
same(array(1, ''), array(preg_match('/^Whether Syncoid made copies on server box could not be read: .*Connection refused/', $refused), $take('tank/data')['said']), 'box not reached: why, and Take Over does not go on ('.$refused.')');
list($moved, $failed) = zfsmTakeOverMovesAll($moving, array('tank/data', 'tank/data/kid'), $cfg);
same(array(array(), 1), array($moved, preg_match('/^\''.preg_quote($c, '/').'\' on server box did not move: .*Connection refused/', zfsmTakeOverDidNot($failed))),
	'box lost after the review: its copy did not move, saying why');
putenv('ZFSM_TEST_SSH_FAIL');
unlink(zfsmReplicaDownFile('box'));
// With no copy here, the datasets here are read once more to find their copies on box: that read can fail too.
$pool('pool', 'marks', array('tank/data'.$sync('03')."\t103\t30"));
putenv('ZFSM_TEST_GUIDS_FAIL=tank/data');
same('Where this dataset\'s copies can move could not be read: cannot open \'tank/data\': Input/output error', zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? null,
	'tank/data not read here: why, and Take Over does not go on');
putenv('ZFSM_TEST_GUIDS_FAIL');
$hosts = file_get_contents($work.'/flash/ssh/hosts.json');
file_put_contents($work.'/flash/ssh/hosts.json', '{');
same('Whether Syncoid made copies on server box could not be read: '.zfsmReplicaRemotesUnreadable('hosts'), zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? null, 'a hosts.json that is no list says so');
file_put_contents($work.'/flash/ssh/hosts.json', $hosts);
$jobs(array(array('server' => 'gone') + $job));
same('Whether Syncoid made copies on server gone could not be read: No server or host here is named gone', zfsmTakeOverPreview('tank/data', $cfg)['error'] ?? null, 'a server named in neither list says so');
same(array('backup', 'backup/cu', 'backup/zfs_backups', $c, $c.'/kid'), $box_names(), 'and nothing on box changed');

// A copy here whose scheduled copies go to box stays (D3); to the trusted server nas, nas is not asked.
$here = function($server) use ($setup, $pool, $jobs, $job, $review, $c, $sync) {
	$setup();
	$pool('pool', 'datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "backup\tfilesystem", "backup/zfs_backups\tfilesystem", $c."\tfilesystem"));
	file_put_contents(getenv('ZFSM_TEST_REPL_DIR').'/marks', $c.$sync('03')."\t103\t40\n", FILE_APPEND);
	$pool('pool', 'props', array($c."\treadonly\ton"));
	$jobs(array(array('server' => $server) + $job));
	$said = $review();
	return $said['stays'] ?? $said['error'];
};
same($c.': the scheduled copies of tank/data go to server box, and a copy can\'t move to another server', explode('; ', $here('box'))[0], 'a copy here whose copies go to box stays');
$ssh();
same(array($c.': the scheduled copies of tank/data go to server nas, and a copy can\'t move to another server', array()), array($here('nas'), $ssh()), 'one whose copies go to nas stays, and nas is not asked');

// A review that no longer holds (the copy written to again on box) is refused, nothing moved.
$setup();
$jobs(array($job));
$plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
$pool('box', 'props', array($c."\tmounted\tyes", $c."/kid\tmounted\tyes", $c."\twritten\t8192"));
same(array('tank/data was not taken over: what it would change is no longer what the review showed. Take over again to see it', array('backup', 'backup/cu', 'backup/zfs_backups', $c, $c.'/kid')),
	array(zfsmTakeOver('tank/data', $plan, $cfg)['error'], $box_names()), 'a copy on box written to since the review: Take Over refuses, nothing moved');

// Two copies on box, of tank/data and of tank/data/kid, whose own scheduled copies go under backup/other: one moves, one zfs won't rename.
$setup();
$k = 'backup/zfs_backups/tank_data_kid';
$pool('box', 'datasets', array("backup\tfilesystem", "backup/cu\tfilesystem", "backup/other\tfilesystem", "backup/zfs_backups\tfilesystem", $c."\tfilesystem", $k."\tfilesystem"));
$pool('box', 'marks', array($c.$sync('03')."\t103\t6", $k.$sync('03')."\t203\t7"));
$pool('box', 'props', $created(array($c, $k)));
$jobs(array($job, array('id' => '0b0b0b0b', 'dataset' => 'tank/data/kid', 'dest' => 'backup/other/') + $job));
same(array('moves' => $c.' to backup/cu/tank/data on server box, '.$k.' to backup/other/tank/data/kid on server box', 'rollbacks' => '', 'stays' => '', 'along' => '', 'allow' => array()), $review(),
	'the review names both, each on server box');
$plan = zfsmTakeOverPreview('tank/data', $cfg)['plan'];
$ssh();
putenv('ZFSM_TEST_RENAME_FAIL='.$k);
same("tank/data taken over; moved '".$c."' to 'backup/cu/tank/data' on server box, but '".$k."' on server box did not move: cannot rename '".$k."': dataset is busy. It is unmounted and Read Only where it was. "
	."The first scheduled copy of 'tank/data/kid' may send everything", zfsmTakeOver('tank/data', $plan, $cfg)['error'], 'Take Over names the one it moved there and the one it did not, each on server box');
putenv('ZFSM_TEST_RENAME_FAIL');
same(2, count(preg_grep('/^login$/', $ssh())), 'its review again on one connection to box, then both moves on one more');

// A host named by digits alone: its copies move as box's do.
same('', zfsmReplicaHostAdd('2024', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key)), 'the host 2024 added');
$setup();
$jobs(array(array('server' => '2024') + $job));
same(array('moves' => $c.' to backup/cu/tank/data on server 2024', 'rollbacks' => $c.' on server 2024 (4 KiB)', 'stays' => '', 'along' => $c.'/kid on server 2024', 'allow' => array()), $review(), 'the review names 2024');
same(array('', array('backup', 'backup/cu', 'backup/cu/tank', 'backup/cu/tank/data', 'backup/cu/tank/data/kid', 'backup/zfs_backups')), array($take('tank/data')['error'], $box_names()), 'and Take Over moves its copy');
