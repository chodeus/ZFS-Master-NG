<?php
// Switch, Switch Back and Make Permanent of what containers and VMs use (include/ZFSMSwitchUse.php): what stops for each and starts again, what it refuses, and which container stays off,
// on the fake zfs's pool and the server of fixtures/stops_server.php.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/mnt/user');
zfsmTestScratch('/mnt/zfsm-preview');
date_default_timezone_set('UTC');

$work = sys_get_temp_dir().'/zfsm-switch-stops-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
$proc = $root.'/proc';
foreach (array('pool', 'bin', 'docker', 'vms', 'docroot/plugins/dynamix/scripts', 'root/proc/self', 'root/var/local/emhttp', 'root/var/log', 'root/usr/local/sbin', 'root/boot/config/plugins/zfs.master') as $folder) mkdir($work.'/'.$folder, 0755, true);
$children = array();
register_shutdown_function(function() use ($work, &$children) {
	foreach ($children as $child) if (is_resource($child)) proc_terminate($child, 9);
	exec('rm -rf '.escapeshellarg($work).' /mnt/user/data /mnt/zfsm-pool');
});
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'BIN_DIR' => 'bin', 'DOCKER' => 'docker', 'VIRSH' => 'vms', 'CALL_LOG' => 'calls.log', 'NOTIFY_LOG' => 'titles', 'NOTIFY_DETAIL_LOG' => 'notified') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
putenv('ZFSM_TEST_PASSPHRASE=secret');
foreach (array('bin/zfs' => 'bin/zfs', 'bin/zpool' => 'bin/zpool', 'docker' => 'bin/docker', 'virsh' => 'bin/virsh', 'unraid/notify' => 'docroot/plugins/dynamix/scripts/notify') as $fixture => $at) {
	copy(__DIR__.'/fixtures/'.$fixture, $work.'/'.$at);
	chmod($work.'/'.$at, 0755);
}
// Make Permanent drops the aside's schedules; update_cron does nothing.
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
$GLOBALS['zfsm_root'] = $root;
$GLOBALS['docroot'] = $work.'/docroot';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$now = 1700000000;
$aside = 'tank/data-switched-2023-11-14';
$old = ZFSM_PREVIEW_ROOT.'/'.$aside;
foreach (array('/mnt/zfsm-pool/data/kid', '/mnt/zfsm-pool/data/config', '/mnt/user/data/config', '/mnt/user/data/kid') as $folder) mkdir($folder, 0777, true);
file_put_contents($root.'/var/local/emhttp/var.ini', "fsState=\"Started\"\n");
file_put_contents($root.'/boot/config/domain.cfg', "TIMEOUT=\"1\"\n");
$server = array('60 45 0:48 / /mnt/zfsm-pool rw shared:16 - zfs tank rw', '61 60 0:49 / /mnt/zfsm-pool/data rw shared:17 - zfs tank/data rw', '62 61 0:50 / /mnt/zfsm-pool/data/kid rw shared:18 - zfs tank/data/kid rw', '63 61 0:51 / /mnt/zfsm-pool/data/.zfs/snapshot/b ro shared:19 - zfs tank/data@b ro', '64 45 0:52 / /mnt/user rw shared:20 - fuse.shfs shfs rw');
$both = array_merge($server, array("70 45 0:60 / $old rw shared:21 - zfs $aside rw", "71 70 0:61 / $old/kid rw shared:22 - zfs $aside/kid rw"));
require __DIR__.'/fixtures/stops_server.php';

// tank/data and tank/data/kid, both with snapshot b, as $pool has them: 'fresh', 'keyed' (encrypted, its key asked for) or 'switched' (to b, with $aside).
$pools = array('fresh' => array("tank\tmountpoint\t/mnt/zfsm-pool", "tank\tmounted\tyes", "tank/data\tmounted\tyes", "tank/data/kid\tmounted\tyes"));
$pools['keyed'] = array_merge($pools['fresh'], array("tank/data\tencryption\taes-256-gcm", "tank/data\tkeylocation\tprompt", "tank/data/kid\tencryption\taes-256-gcm", "tank/data/kid\tencryptionroot\ttank/data"));
foreach ($pools as $name => $props) {
	mkdir($work.'/'.$name);
	foreach (array('datasets' => array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem"), 'marks' => array("tank/data@b\t1\t10", "tank/data/kid@b\t2\t10", "tank/data@c\t3\t20"), 'props' => $props) as $file => $lines) file_put_contents($work.'/'.$name.'/'.$file, implode("\n", $lines)."\n");
}
$restore = function($from, $to) use ($work) { exec('rm -rf '.escapeshellarg($work.'/'.$to).' && cp -r '.escapeshellarg($work.'/'.$from).' '.escapeshellarg($work.'/'.$to)); };
$has = function($pool, $processes, $containers = array(), $vms = array()) use ($work, $server, $both, $serves, $restore) {
	$serves($pool === 'switched' ? $both : $server, $processes, $containers, $vms);
	$restore($pool, 'pool');
	@unlink($work.'/calls.log');
};
$did = function() use ($work) { return is_file($work.'/calls.log') ? array_values(preg_grep('/^(?!list |get |holds )/', file($work.'/calls.log', FILE_IGNORE_NEW_LINES))) : array(); };
$switches = function($stop, $passphrase = '') use ($now) { return zfsmSwitchRun('tank/data@b', zfsmSwitchPlan('tank/data@b', $now)['token'], $now, $passphrase, $stop); };
$has('fresh', array());
same(array(), $switches('')['failed'], 'nobody uses it: switched as before');
same(array(), $log(), 'and Docker told nothing');
$restore('pool', 'switched');
if (!is_dir($old.'/config')) mkdir($old.'/config', 0777, true);

$db = 'false false bridge 2026-12-01T00:00:00Z db';
$web = 'false false container:'.$id('a').' 2026-12-01T00:00:01Z web';
$data_mount = '91 90 0:49 /config /config rw - zfs tank/data rw';
$old_mount = "91 90 0:60 /config /old rw - zfs $aside rw";
$maps = function($letter, $sources) use ($work, $id) { file_put_contents($work.'/docker/'.$id($letter).'.maps', json_encode(array_map(function($source) { return array('Type' => 'bind', 'Source' => $source); }, $sources))); };
$again = function($names) { return array('Containers running again' => $names); };

// The reviews: what each offers to stop, and none of what is for the run alone.
$offers = function($review) { return array_intersect_key($review, array_flip(array('error', 'stop', 'vms', 'vm_seconds', 'tops', 'used', 'stops'))); };
$has('fresh', array($in_container('a', array($data_mount)), $in_vm('c', array('/mnt/zfsm-pool/data/kid/vdisk1.img'))), array('a' => $db, 'b' => $web), array('c' => 'yes running Debian'));
$offered = array('error' => '', 'stop' => array($id('a') => 'db', $id('b') => 'web (on the network of db)'), 'vms' => array($uuid('c') => 'Debian'), 'vm_seconds' => 1);
same($offered, $offers(zfsmSwitchReview('tank/data@b', $now)), 'a switch: a container with the one on its network, and a VM with a disk below it');
$has('switched', array($in_container('a', array($data_mount)), $in_container('d', array($old_mount))), array('a' => $db, 'd' => 'false false bridge 2026-12-01T00:00:02Z old'));
same(array($id('a') => 'db', $id('d') => 'old'), zfsmSwitchBackReview($aside)['stop'], 'Switch Back: what uses either');
same(array($id('d') => 'old'), zfsmSwitchPermanentReview($aside)['stop'], 'Make Permanent: what uses the old data alone');
$has('switched', array($in_container('a', array($data_mount)), $in_container('d', array($old_mount))), array('a' => 'false false container:'.$id('d').' 2026-12-01T00:00:00Z db', 'd' => 'false false bridge 2026-12-01T00:00:02Z vpn'));
same(array('vpn' => 0, 'db' => 1), array_column(zfsmSwitchBackPlan($aside)['stops'], 'level', 'name'), 'one that uses the dataset is on the network of one that uses the old data: it stops first');
$has('fresh', array($in_container('a', array($data_mount)), array('open' => array('/mnt/zfsm-pool/data/config/file'))), array('a' => $db));
same(array('error' => 'tank/data is in use, and a switch unmounts it and each below it. Using it now: container db has it mounted; process app (pid 4194401) is using /mnt/zfsm-pool/data/config/file. Stop them first', 'stop' => array(), 'vms' => array(), 'vm_seconds' => 1),
	$offers(zfsmSwitchReview('tank/data@b', $now)), 'a program that nothing here stops: refused, as before');

// Containers stop first, with the dataset's replication lock let go, as a schedule's copy would fail on it; they start once all is switched.
$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db, 'b' => $web));
$copies = zfsmJobLockFile('tank/data', 'replicate');
$maps('a', array('/mnt/zfsm-pool/data/config', '/mnt/user/data/config', '/etc/none'));
$ends('docker/'.$id('a'), 0, 'flock -n '.escapeshellarg($copies).' cp '.escapeshellarg($work.'/calls.log').' '.escapeshellarg($work.'/at-stop').';');
file_put_contents($work.'/docker/'.$id('a').'.run', 'cp '.escapeshellarg($work.'/calls.log').' '.escapeshellarg($work.'/at-start').'; cp '.escapeshellarg($work.'/state/convert').'/*.stopped '.escapeshellarg($work.'/kept')."\n");
$answer = $switches($id('a').','.$id('b'));
same(array(array('tank/data@b'), array(), $again('db, web')), array(array_keys($answer['succeeded']), $answer['failed'], $answer['said']), 'a switch that stops containers');
same(array('stop -t 10 web', 'stop -t 10 db', 'start db', 'start web'), $log(), 'in that order');
same(array(0, 2), array(preg_match('/^(clone|promote) /m', file_get_contents($work.'/at-stop')), preg_match_all('/^promote /m', file_get_contents($work.'/at-start'))), 'none switched as they stop, all as they start');
list($subject, , $dataset, $stops, $what, $mounts) = json_decode(file_get_contents($work.'/kept'), true);
same(array('tank/data', 'tank/data', array('db', 'web'), 'the switch', array('/mnt/zfsm-pool/data', '/mnt/zfsm-pool/data/kid')), array($subject, $dataset, array_column($stops, 'name'), $what, $mounts), 'what it stops and where is kept until they run again');

// Refused with nothing stopped: not what its review said it stops, a changed review, and a passphrase that is wrong or missing.
$changed = 'Nothing was switched: what uses it has changed since you reviewed it, so please review it again. Using it now: container db has it mounted';
foreach (array('' => 'none ticked', $id('a') => 'one more on its network', $id('d') => 'another one') as $stop => $what) {
	$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db, 'b' => $web));
	same(array(array('tank/data@b' => $changed), array(), array()), array($switches((string)$stop)['failed'], $log(), $did()), 'refused: '.$what);
}
$stale = 'What this would switch has changed since you reviewed it. Nothing was switched; please review it again.';
same(array('tank/data@b' => $stale), zfsmSwitchRun('tank/data@b', 'x', $now, '', $id('a').','.$id('b'))['failed'], 'refused: another review');
foreach (array('' => 'Nothing was switched: ', 'wrong' => 'Nothing was switched: ') as $passphrase => $begins) {
	$has('keyed', array($in_container('a', array($data_mount))), array('a' => $db));
	$failed = $switches($id('a'), $passphrase)['failed']['tank/data@b'];
	same(array(true, false, array()), array(strpos($failed, $begins) === 0, strpos($failed, 'uses it'), $log()), 'refused before anything stops: the passphrase "'.$passphrase.'", '.$failed);
}
$ends('docker/'.$id('a'), 0);
$answer = $switches($id('a'), 'secret');
same(array(array('tank/data@b'), array(), $again('db')), array(array_keys($answer['succeeded']), $answer['failed'], $answer['said']), 'and with the right one: switched');

// One that did not let go, or a review that changed as they stopped: nothing is switched, and what stopped runs again.
$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db));
$answer = $switches($id('a'));
same(array(array('tank/data@b' => 'Nothing was switched: it is still in use. Using it now: container db has it mounted. Stop what uses it, then try again'), $again('db'), array('stop -t 10 db', 'start db'), array()), array($answer['failed'], $answer['said'], $log(), $did()), 'one that still uses it');
$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db));
$ends('docker/'.$id('a'), 0, 'printf "tank/data/new\tfilesystem\n" >> '.escapeshellarg($work.'/pool/datasets').';');
$answer = $switches($id('a'));
same(array(array('tank/data@b' => $stale), $again('db'), array()), array($answer['failed'], $answer['said'], $did()), 'a dataset made as it stopped');
$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db));
$ends('docker/'.$id('a'), 0, 'flock '.escapeshellarg($copies).' sleep 4 > /dev/null 2>&1 & sleep 0.2;');
$answer = $switches($id('a'));
same(array(1, $again('db'), array()), array(preg_match('/^Nothing was switched: .*replication/', $answer['failed']['tank/data@b']), $answer['said'], $did()), 'a copy that began as it stopped: '.$answer['failed']['tank/data@b']);
exec('flock '.escapeshellarg($copies).' true');

// A program that is in it for a moment as the switch looks once more, as Cache Dirs is every few seconds: the switch waits for it to go.
rename($work.'/bin/zfs', $work.'/bin/zfs.real');
$passer = $proc.'/4194440';
file_put_contents($work.'/bin/zfs', '#!/bin/sh'."\n".'case "$*" in *name,type,keystatus*) [ -e "$ZFSM_TEST_DOCKER/'.$id('a').'.up" ] || [ ! -e '.escapeshellarg($work.'/passer').' ] || { mv '.escapeshellarg($work.'/passer').' '.escapeshellarg($passer)
	.'; (sleep "$(cat '.escapeshellarg($work.'/stays').')"; rm -rf '.escapeshellarg($passer).') > /dev/null 2>&1 & } ;; esac'."\n".'exec '.escapeshellarg($work.'/bin/zfs.real').' "$@"'."\n");
chmod($work.'/bin/zfs', 0755);
foreach (array('0.5' => true, '30' => false) as $stays => $goes) {
	$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db));
	rename($process(40, array('comm' => "find\n", 'open' => array('/mnt/zfsm-pool/data/config'))), $work.'/passer');
	file_put_contents($work.'/stays', $stays);
	$ends('docker/'.$id('a'), 0);
	$answer = $switches($id('a'));
	same(array($goes ? array('tank/data@b') : array(), $goes ? array() : array('tank/data@b' => 'Nothing was switched: tank/data is in use, and a switch unmounts it and each below it. Using it now: process find (pid 4194440) is using /mnt/zfsm-pool/data/config. Stop them first'), $again('db')),
		array(array_keys($answer['succeeded']), $answer['failed'], $answer['said']), 'a program that comes as what uses it has stopped, and stays '.$stays.' seconds');
}
rename($work.'/bin/zfs.real', $work.'/bin/zfs');

// Docker does not say what a container maps, or what it says is cut off: it stays off, as it may find an empty folder.
foreach (array('touch '.escapeshellarg($work.'/docker/unsaid').';', 'printf "[{" > '.escapeshellarg($work.'/docker/'.$id('a').'.maps').';') as $breaks) {
	$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db));
	$ends('docker/'.$id('a'), 0, $breaks);
	$answer = $switches($id('a'));
	same(array(array('tank/data@b'), array('container db' => 'It was stopped for the switch and is not started again: Docker did not say which folders it maps, and one of them may be gone'), array('stop -t 10 db')), array(array_keys($answer['succeeded']), $answer['failed'], $log()), 'maps that Docker does not give: '.$breaks);
}

// A container that would find an empty folder stays off, named, and the others start. $cut: the mounts gone meanwhile, a pattern.
$without = function($cut) use ($proc) { return 'sed -i '.escapeshellarg('\~'.$cut.'~d').' '.escapeshellarg($proc.'/self/mountinfo').';'; };
$off = function($place, $what = 'the switch') { return array('container db' => 'It was stopped for '.$what.' and is not started again: '.$place.' is not in its place, so it would write to an empty folder there'); };
$cases = array(
	'its own folder, not in the snapshot' => array(array('/mnt/zfsm-pool/data/newer'), '', '/mnt/zfsm-pool/data/newer'),
	'that folder through /mnt/user' => array(array('/etc/none', '/mnt/user/data/newer'), '', '/mnt/user/data/newer'),
	'a folder of a dataset not mounted again' => array(array('/mnt/zfsm-pool/data/kid'), ' /mnt/zfsm-pool/data/kid ', '/mnt/zfsm-pool/data/kid'),
	'through /mnt/user' => array(array('/mnt/user/data/kid'), ' /mnt/zfsm-pool/data/kid ', '/mnt/zfsm-pool/data/kid'),
	'the folder above one' => array(array('/mnt/zfsm-pool/data'), ' /mnt/zfsm-pool/data/kid ', '/mnt/zfsm-pool/data/kid'),
	'all of /mnt/user' => array(array('/mnt/user'), ' /mnt/zfsm-pool/data/kid ', '/mnt/zfsm-pool/data/kid'),
	'a folder with a snapshot that was open' => array(array('/mnt/zfsm-pool/data'), '/.zfs/snapshot/b ', ''),
	'a tmpfs, which has no folder here' => array(array(''), ' /mnt/zfsm-pool/data/kid ', ''),
	'another folder' => array(array('/mnt/zfsm-pool/other', '/mnt/user/data2'), ' /mnt/zfsm-pool/data/kid ', ''),
);
foreach ($cases as $what => list($sources, $cut, $place)) {
	$has('fresh', array($in_container('a', array($data_mount)), $in_container('d', array($data_mount))), array('a' => $db, 'd' => 'false false bridge 2026-12-01T00:00:02Z other'));
	$maps('a', $sources);
	$ends('docker/'.$id('a'), 0, $cut === '' ? '' : $without($cut));
	$ends('docker/'.$id('d'), 1);
	$answer = $switches($id('a').','.$id('d'));
	same(array(array('tank/data@b'), $place === '' ? array() : $off($place), $again($place === '' ? 'db, other' : 'other')), array(array_keys($answer['succeeded']), $answer['failed'], $answer['said']), 'a container that maps '.$what);
}

$has('fresh', array($in_container('a', array($data_mount))), array('a' => $db, 'b' => $web));
$maps('a', array('/mnt/zfsm-pool/data/newer'));
$ends('docker/'.$id('a'), 0);
file_put_contents($work.'/docker/'.$id('b').'.start', 'cannot join network of a non running container: '.$id('a'));
same(array('container web' => 'It was stopped for the switch and is not started again: Error response from daemon: cannot start container: web: cannot join network of a non running container: db') + $off('/mnt/zfsm-pool/data/newer'),
	array_reverse($switches($id('a').','.$id('b'))['failed']), 'one on the network of one that stays off, by its name');

// Switch Back and Make Permanent unmount the old data's folder for good: who maps it stays off, but not who maps a folder above it.
$has('switched', array($in_container('a', array($old_mount)), $in_container('d', array($data_mount, $old_mount))), array('a' => $db, 'd' => 'false false bridge 2026-12-01T00:00:02Z other'));
$maps('a', array($old.'/config'));
$maps('d', array('/mnt'));
$ends('docker/'.$id('a'), 0, $without(' '.$old));
$ends('docker/'.$id('d'), 1);
$answer = zfsmSwitchBackRun($aside, zfsmSwitchBackPlan($aside)['token'], $now, '', $id('a').','.$id('d'));
same(array(array($aside), $off($old, 'the switch back'), $again('other')), array(array_keys($answer['succeeded']), $answer['failed'], $answer['said']), 'a switch back');

// Make Permanent through its route, as the page asks for it: the old data's schedule goes though a container stays off, and each is notified.
$every = array('server' => '', 'every' => 'daily', 'hour' => 3, 'day' => 0);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('id' => '0d0d0d01', 'dataset' => $aside, 'dest' => 'backup/a') + $every, array('id' => '0d0d0d02', 'dataset' => 'tank/data', 'dest' => 'backup/d') + $every)));
$has('switched', array($in_container('a', array($old_mount))), array('a' => $db));
$maps('a', array($old.'/config'));
$ends('docker/'.$id('a'), 0, $without(' '.$old));
$review = $posts(array('cmd' => 'previewpermanent', 'zdataset' => $aside));
same(array($id('a') => 'db'), $review['stop'], 'the review the page gets');
$answer = $posts(array('cmd' => 'makepermanent', 'zdataset' => $aside, 'token' => $review['token'], 'stop' => $id('a')));
same(array(array($aside), $off($old, 'Make Permanent'), array('tank/data')), array(array_keys($answer['succeeded']), $answer['failed'], array_column(json_decode(file_get_contents(zfsmScheduleFile()), true), 'dataset')), 'made permanent');
same(array('normal: Made permanent: '.$aside, 'warning: Look at this after Make Permanent: container db: '.$off($old, 'Make Permanent')['container db']), file($work.'/notified', FILE_IGNORE_NEW_LINES), 'and notified, with the container that stays off');

// The other two routes, with a VM forced off: told in the answer and by a notification.
foreach (array('fresh' => array(array('cmd' => 'previewswitch', 'snapshot' => 'tank/data@b'), 'switchsnapshot', 'Switched to the snapshot: tank/data@b'), 'switched' => array(array('cmd' => 'previewswitchback', 'zdataset' => $aside), 'switchback', 'Switched back: '.$aside)) as $pool => list($post, $cmd, $done)) {
	@unlink($work.'/notified');
	$has($pool, array($in_vm('c', array('/mnt/zfsm-pool/data/vdisk1.img'))), array(), array('c' => 'yes running Debian'));
	$ends('vms/'.$uuid('c'), 0);
	file_put_contents($work.'/vms/'.$uuid('c').'.slow', "60\n");
	$review = $posts($post);
	same(array($uuid('c') => 'Debian'), $review['vms'], $cmd.': the review the page gets');
	$answer = $posts(array('cmd' => $cmd, 'token' => $review['token'], 'stop' => $uuid('c')) + $post);
	same(array(1, array(), array(ZFSM_VMS_FORCED => 'Debian', 'VMs running again' => 'Debian')), array(count($answer['succeeded']), $answer['failed'], $answer['said']), $cmd.': what the page gets');
	same(array('shutdown Debian', 'destroy Debian', 'start Debian'), $log(), 'the VM is off meanwhile');
	same(array('warning: '.ZFSM_VMS_FORCED.': Debian', 'normal: '.$done), file($work.'/notified', FILE_IGNORE_NEW_LINES), 'and both are notified');
	unlink($work.'/notified');
	$has($pool, array());
	same(array(1, false), array(count($posts(array('cmd' => $cmd, 'token' => $review['token'], 'stop' => '') + $post)['succeeded']), file_exists($work.'/notified')), $cmd.' of what nobody uses: the page alone says it is done');
}

// One of the three that was killed: a schedule's next run starts what it stopped, but not what would find an empty folder, under its own title.
foreach (array('the switch' => 'ZFS Snapshot Switch', 'the switch back' => 'ZFS Snapshot Switch Back', 'Make Permanent' => 'ZFS Make Permanent') as $what => $title) {
	$has('fresh', array(), array('a' => $db, 'd' => 'false false bridge 2026-12-01T00:00:02Z other'));
	foreach (array('a', 'd') as $letter) unlink($work.'/docker/'.$id($letter).'.up');
	$maps('a', array($old.'/config'));
	$stopped = function($name) { return array('name' => $name, 'level' => 0, 'place' => PHP_INT_MAX, 'wait' => 0, 'on' => '', 'keeps' => true, 'since' => $name); };
	same('', zfsmStopsKeep(array('tank/data', '', 'tank/data'), $what, array($id('a') => $stopped('db'), $id('d') => $stopped('other')), array('/mnt/zfsm-pool/data', $old)), 'what it stopped is kept');
	$told = array();
	zfsmScheduleConvertLeft('0a1b2c3d', function($title, $text, $type, $news, $notice) use (&$told) { $told[] = array($title, $text, $notice[1]); });
	same(array(array('start other'), array(array($title, ucfirst($what).' of tank/data was cut short with containers or VMs stopped. Not started again: container db.', array('container db: '.$off($old, $what)['container db'], 'Containers running again: other')))), array($log(), $told), $what.', cut short');
}
echo "switch stops tests passed\n";
