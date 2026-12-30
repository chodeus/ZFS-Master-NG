<?php
// Rollback of a dataset that is in use (include/ZFSMRollback.php): who counts, what stops for it and starts again, and what it refuses, on the fake zfs's pool, fixtures/docker,
// fixtures/virsh and a /proc of its own under $GLOBALS['zfsm_root'], as Unraid 7.4.1 has it.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/mnt/user');

$work = sys_get_temp_dir().'/zfsm-rollback-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
$proc = $root.'/proc';
foreach (array('pool', 'bin', 'docker', 'vms', 'docroot/plugins/dynamix/scripts', 'root/proc/self', 'root/var/local/emhttp', 'root/dev/zvol/tank') as $folder) mkdir($work.'/'.$folder, 0755, true);
$children = array();
register_shutdown_function(function() use ($work, &$children) {
	foreach ($children as $child) if (is_resource($child)) proc_terminate($child, 9);
	exec('rm -rf '.escapeshellarg($work).' /mnt/user/app /mnt/user/plain /mnt/zfsm-pool');
});
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'BIN_DIR' => 'bin', 'DOCKER' => 'docker', 'VIRSH' => 'vms', 'NOTIFY_LOG' => 'titles', 'NOTIFY_DETAIL_LOG' => 'notified') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
foreach (array('bin/zfs' => 'bin/zfs', 'bin/zpool' => 'bin/zpool', 'docker' => 'bin/docker', 'virsh' => 'bin/virsh', 'unraid/notify' => 'docroot/plugins/dynamix/scripts/notify') as $fixture => $at) {
	copy(__DIR__.'/fixtures/'.$fixture, $work.'/'.$at);
	chmod($work.'/'.$at, 0755);
}
$GLOBALS['zfsm_root'] = $root;
$GLOBALS['docroot'] = $work.'/docroot';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

// tank/app with tank/app/db mounted inside it, a volume, and a plain folder at the pool's root.
foreach (array('/mnt/zfsm-pool/app/db', '/mnt/zfsm-pool/plain') as $folder) mkdir($folder, 0777, true);
foreach (array('app/file', 'app/db/file', 'plain/file') as $file) touch('/mnt/zfsm-pool/'.$file);
$array = function($state) use ($root) { file_put_contents($root.'/var/local/emhttp/var.ini', 'fsState="'.$state."\"\n"); };
$array('Started');
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/app\tfilesystem\ntank/app/db\tfilesystem\ntank/vm\tvolume\ntank/out\tfilesystem\n");
file_put_contents($work.'/pool/props', "tank\tmountpoint\t/mnt/zfsm-pool\ntank\tmounted\tyes\ntank/app\tmounted\tyes\ntank/app/db\tmounted\tyes\n");
$marks = "tank/app@old\t1\t10\ntank/app@new\t2\t20\ntank/vm@old\t3\t30\n";
symlink('../../zd0', $root.'/dev/zvol/tank/vm');
$server = array('60 45 0:48 / /mnt/zfsm-pool rw shared:16 - zfs tank rw', '61 60 0:49 / /mnt/zfsm-pool/app rw shared:17 - zfs tank/app rw', '62 61 0:50 / /mnt/zfsm-pool/app/db rw shared:18 - zfs tank/app/db rw',
	'63 61 0:51 / /mnt/zfsm-pool/app/.zfs/snapshot/old ro shared:19 - zfs tank/app@old ro', '64 45 0:52 / /mnt/user rw shared:20 - fuse.shfs shfs rw');

$id = function($letter) { return str_repeat($letter, 64); };
$uuid = function($letter) { return preg_replace('/^(.{8})(.{4})(.{4})(.{4})/', '$1-$2-$3-$4-', str_repeat($letter, 32)); };
$own = readlink('/proc/self/ns/mnt');
// One process of $proc: $has 'open' (files) and 'mounts' (its own namespace's; none: the server's), 'comm', 'cgroup' and 'cmdline'. Pids above Linux's pid_max.
$process = function($number, $has) use ($proc, $own) {
	$base = $proc.'/'.(4194400 + $number);
	mkdir($base.'/ns', 0777, true);
	mkdir($base.'/fd');
	symlink(isset($has['mounts']) ? 'mnt:['.(4026990000 + $number).']' : $own, $base.'/ns/mnt');
	foreach ($has['open'] ?? array() as $fd => $file) symlink($file, $base.'/fd/'.($fd + 3));
	if (isset($has['mounts'])) file_put_contents($base.'/mountinfo', implode("\n", $has['mounts'])."\n");
	foreach (array('comm' => "app\n", 'cgroup' => "0::/\n", 'cmdline' => '') as $file => $else) file_put_contents($base.'/'.$file, $has[$file] ?? $else);
	return $base;
};
$in_container = function($letter, $mounts, $open = array()) use ($id) {
	return array('cgroup' => '0::/docker/'.$id($letter)."\n", 'mounts' => array_merge(array('90 80 0:94 / / rw - overlay overlay rw'), $mounts), 'open' => $open);
};
$in_vm = function($letter, $open) use ($uuid) { return array('comm' => "qemu-system-x86\n", 'cmdline' => implode("\0", array('/usr/bin/qemu-system-x86_64', '-name', 'guest=Debian,debug-threads=on', '-uuid', $uuid($letter), '')), 'open' => $open); };
$app_mount = '91 90 0:49 / /config rw - zfs tank/app rw';

// The server afresh, with $processes on it, each container (letter => its line in fixtures/docker) and VM (in fixtures/virsh) running.
$has = function($processes, $containers = array(), $vms = array()) use ($work, $proc, $server, $marks, $process, $id, $uuid) {
	exec('rm -rf '.implode(' ', array_map(function($folder) use ($work) { return escapeshellarg($work.'/'.$folder).'/*'; }, array('docker', 'vms', 'root/proc', 'state/convert'))).' '.escapeshellarg($work.'/titles').' '.escapeshellarg($work.'/notified'));
	mkdir($proc.'/self');
	file_put_contents($proc.'/self/mountinfo', implode("\n", $server)."\n");
	file_put_contents($work.'/pool/marks', $marks);
	foreach ($containers as $letter => $container) {
		file_put_contents($work.'/docker/'.$id($letter), $container."\n");
		touch($work.'/docker/'.$id($letter).'.up');
	}
	foreach ($vms as $letter => $vm) file_put_contents($work.'/vms/'.$uuid($letter), $vm."\n");
	foreach ($processes as $number => $one) $process($number, $one);
	$GLOBALS['zfsm_feed'] = array();
};
// As the one with $beside (its file in fixtures/docker or fixtures/virsh) ends, $script runs, then process $number is gone.
$ends = function($beside, $number, $script = '') use ($work, $proc, &$children) {
	$gone = $script.' rm -rf '.escapeshellarg($proc.'/'.(4194400 + $number)).';';
	$children[] = $child = proc_open(array('sh', '-c', 'trap '.escapeshellarg($gone.' exit').' TERM; echo ready; while :; do sleep 0.05; done'), array(1 => array('pipe', 'w')), $pipes);
	same("ready\n", fgets($pipes[1]), 'the process that ends it started');
	file_put_contents($work.'/'.$beside.'.pid', proc_get_status($child)['pid']."\n");
};
$log = function() use ($work) { return is_file($work.'/docker/log') ? file($work.'/docker/log', FILE_IGNORE_NEW_LINES) : array(); };
$left = function() use ($work) { return preg_replace('/\t.*/', '', file($work.'/pool/marks', FILE_IGNORE_NEW_LINES)); };
$all = array('tank/app@old', 'tank/app@new', 'tank/vm@old');
$back = array('tank/app@old', 'tank/vm@old');

// Who counts: only what uses the dataset itself, not one that is mounted inside its folder. $uses: text => what stops it.
$uses = function($dataset, $below = false) use ($proc) { return zfsmDatasetUserKinds($dataset, $proc, 10, true, $below); };
$db = 'false false bridge 2026-12-01T00:00:00Z db';
$has(array($in_container('a', array($app_mount))), array('a' => $db));
same(array('container db has it mounted' => $id('a')), $uses('tank/app'), 'a container that maps it');
same(array(), $uses('tank/app/db'), 'which does not use the one inside');
$has(array($in_container('a', array('91 90 0:50 / /config rw - zfs tank/app/db rw'))), array('a' => $db));
same(array(array(), array('container db has it mounted' => $id('a'))), array($uses('tank/app'), $uses('tank/app', true)), 'one that maps the one inside uses that alone, or both when those below count');
$opens = function($file, $comm = 'app') { return array('comm' => $comm."\n", 'open' => array($file)); };
$has(array($opens('/mnt/zfsm-pool/app/file')));
same(array('process app (pid 4194400) is using /mnt/zfsm-pool/app/file' => ''), $uses('tank/app'), 'a program with a file open in it');
same(array(), $uses('tank'), 'and not one in a dataset inside the pool\'s own');
$has(array($opens('/mnt/zfsm-pool/app/db/file'), $opens('/mnt/zfsm-pool/app/.zfs/snapshot/old/file'), $opens('/mnt/user/app/db/file', 'shfs')));
same(array(array(), 3), array($uses('tank/app'), count($uses('tank/app', true))), 'not one open in the dataset inside, by either path, or in a snapshot');
$has(array($opens('/mnt/user/app/file', 'shfs')));
same(array('/mnt/user/app/file is open through /mnt/user' => 'shfs'), $uses('tank/app'), 'one open through the share');
$shfs = function($share) use ($in_container) { return $in_container('a', array('91 90 0:52 '.$share.' /data rw - fuse.shfs shfs rw')); };
foreach (array('/app' => true, '/app/config' => true, '/app/db' => false, '/plain' => false, '/' => false) as $share => $counts) {
	$has(array($shfs($share)), array('a' => $db));
	same($counts ? array('container db may be using it through /mnt/user' => $id('a')) : array(), $uses('tank/app'), 'a container that maps /mnt/user'.$share);
	same($share === '/plain', $uses('tank') !== array(), 'and for the pool\'s own dataset');
}
$has(array($in_vm('c', array('/dev/zd0'))), array(), array('c' => 'yes running Debian'));
same(array('VM Debian is using /dev/zd0' => $uuid('c')), $uses('tank/vm'), 'a VM whose disk is the volume');
// libvirt gives a VM a copy of the server's mounts; one made outside /mnt, which nothing shares, is in it as a mount of its own.
$rooted = array_merge(array('45 1 0:2 / / rw - rootfs rootfs rw'), $server, array('65 45 0:53 / /zfsm-out rw - zfs tank/out rw'));
$copied = function($open) use ($in_vm, $rooted) { return array('mounts' => $rooted) + $in_vm('c', $open); };
foreach (array('/mnt/user/app/file' => true, '/mnt/user/app/db/file' => false, '/mnt/user/plain/file' => false, '/mnt/zfsm-pool/app/file' => true) as $file => $counts) {
	$has(array($copied(array($file))), array(), array('c' => 'yes running Debian'));
	file_put_contents($proc.'/self/mountinfo', implode("\n", $rooted)."\n");
	same($counts ? array('VM Debian is using '.$file => $uuid('c')) : array(), $uses('tank/app'), 'a VM with '.$file.' open');
	same(array(array(), array('VM Debian has it mounted' => $uuid('c'))), array($uses('tank/out'), $uses('tank/out', true)), 'which only has a copy of the mount of another, in the way of an unmount alone');
}
foreach (array('/data/app/file' => true, '/data/app/db/file' => false) as $file => $counts) {
	$has(array(array('open' => array($file)) + $shfs('/'), $opens('/mnt/user'.substr($file, 5), 'shfs')), array('a' => $db));
	same($counts ? array('container db is using '.$file => $id('a'), '/mnt/user/app/file is open through /mnt/user' => 'shfs') : array(), $uses('tank/app'), 'a container that maps all of /mnt/user, with '.$file.' open');
}
// Another dataset's share mapped over the place of a folder of this one, which is listed before the one with the open file.
mkdir('/mnt/zfsm-pool/extra');
$over = $in_container('a', array('91 90 0:52 / /data rw - fuse.shfs shfs rw', '92 91 0:52 /app /data/extra rw - fuse.shfs shfs rw'), array('/data/extra/file', '/data/plain/file'));
$has(array($over), array('a' => $db));
same(array('container db is using /data/plain/file' => $id('a')), $uses('tank'), 'a container that maps another dataset over one of its folders, with a file open in the next folder');
rmdir('/mnt/zfsm-pool/extra');
putenv('ZFSM_TEST_USERS_LIST_FAIL=1');
same(1, count(preg_grep('/^\(zfs could not list its mountpoints/', array_keys($uses('tank/app')))), 'zfs that does not answer is not nobody');
putenv('ZFSM_TEST_USERS_LIST_FAIL');
$has(array($opens('/mnt/zfsm-pool/app/file')));
unlink($proc.'/self/mountinfo');
same(array('(the mount list could not be read, so open files were not checked)' => ''), $uses('tank/app'), 'nor is a mount list that can not be read');
// A folder above it that follows the server's mounts, as Docker's Read/Write - Slave has it, uses it only by what is open.
foreach (array('/c/app/file' => true, '/c/app/db/file' => false) as $file => $counts) {
	$has(array($in_container('a', array('91 90 0:48 / /c rw master:16 - zfs tank rw', '92 91 0:49 / /c/app rw master:17 - zfs tank/app rw', '93 92 0:50 / /c/app/db rw master:18 - zfs tank/app/db rw'), array($file))), array('a' => $db));
	same($counts ? array('container db is using '.$file => $id('a')) : array(), $uses('tank/app'), 'a container that maps the folder above, with '.$file.' open');
}
$has(array());
$loop = $root.'/sys/class/block/loop7/loop';
mkdir($loop, 0755, true);
foreach (array('app/x.img' => true, 'app/db/x.img' => false) as $image => $counts) {
	file_put_contents($loop.'/backing_file', '/mnt/zfsm-pool/'.$image."\n");
	same($counts ? array('this server has a disk image mounted from /mnt/zfsm-pool/'.$image => '') : array(), $uses('tank/app'), 'the disk image '.$image);
}
unlink($loop.'/backing_file');

// The review: who uses it, and what stops for it. $shows: what the dialog has of that.
$shows = function($snapshot) { return array_intersect_key(zfsmRollbackReview($snapshot), array_flip(array('can_proceed', 'used', 'stop', 'vms', 'vm_seconds'))); };
$has(array());
same(array('can_proceed' => true, 'used' => '', 'stop' => array(), 'vms' => array(), 'vm_seconds' => 60), $shows('tank/app@old'), 'nobody');
$two = array('a' => $db, 'b' => 'false false container:'.$id('a').' 2026-12-01T00:00:01Z web');
$has(array($in_container('a', array($app_mount))), $two);
same(array('can_proceed' => true, 'used' => 'container db has it mounted', 'stop' => array($id('a') => 'db', $id('b') => 'web (on the network of db)'), 'vms' => array(), 'vm_seconds' => 60), $shows('tank/app@old'), 'a container, with the one on its network');
$has(array($in_container('a', array($app_mount)), $opens('/mnt/zfsm-pool/app/file')), $two);
same(array('container db has it mounted; process app (pid 4194401) is using /mnt/zfsm-pool/app/file', array()), array_values(array_intersect_key($shows('tank/app@old'), array('used' => 1, 'stop' => 1))), 'none stops while a program uses it too');
$has(array($in_vm('c', array('/dev/zd0'))), array(), array('c' => 'yes running Debian'));
same(array('can_proceed' => true, 'used' => 'VM Debian is using /dev/zd0', 'stop' => array(), 'vms' => array($uuid('c') => 'Debian'), 'vm_seconds' => 60), $shows('tank/vm@old'), 'a VM');
$has(array($in_container('a', array($app_mount))), $two);
same(array(false, '', array()), array_values(array_intersect_key($shows('tank/app@gone'), array('can_proceed' => 1, 'used' => 1, 'stop' => 1))), 'one that cannot go ahead offers to stop nothing');
$has(array($opens('/mnt/zfsm-pool/app/db/file')));
same('', $shows('tank/app@old')['used'], 'what uses the dataset inside is not in the way');

$token = function($snapshot = 'tank/app@old') { return zfsmRollbackPreview($snapshot)['token']; };
$rolls = function($stop = '', $in_use = false, $snapshot = 'tank/app@old') use ($token) { return zfsmRollbackReviewed($snapshot, '1', $token($snapshot), $stop, $in_use); };
$done = array('tank/app@old' => 0);
// Nobody uses it: as before, and nothing is told to Docker.
$has(array(), $two);
same(array($done, array(), $back, array()), array_merge(array_values(array_intersect_key($rolls(), array('succeeded' => 1, 'failed' => 1))), array($left(), $log())), 'a rollback nobody is in the way of');

// Containers stop first, the newest snapshot goes while they are off, and they start again after.
$has(array($in_container('a', array($app_mount))), $two);
$ends('docker/'.$id('a'), 0);
file_put_contents($work.'/docker/'.$id('a').'.run', 'cp '.escapeshellarg($work.'/pool/marks').' '.escapeshellarg($work.'/marks-at-start').'; cp '.escapeshellarg($work.'/state/convert').'/*.stopped '.escapeshellarg($work.'/kept')."\n");
$answer = $rolls($id('a').','.$id('b'));
same(array($done, array(), array('Containers running again' => 'db, web')), array($answer['succeeded'], $answer['failed'], $answer['said']), 'a rollback that stops them');
same(array(array('stop -t 10 web', 'stop -t 10 db', 'start db', 'start web'), $back), array($log(), $left()), 'in that order');
same($marks !== file_get_contents($work.'/marks-at-start'), true, 'rolled back before the first starts');
list($subject, $away, $dataset, $stops, $what) = json_decode(file_get_contents($work.'/kept'), true);
same(array('tank/app', '', 'tank/app', array('db', 'web'), 'rollback', array()), array($subject, $away, $dataset, array_column($stops, 'name'), $what, glob($work.'/state/convert/*.stopped')), 'what it stops is kept until they run again');

// Refused, with nothing stopped and nothing rolled back: what uses it is not what its review said it stops, or changed since.
$changed = 'Nothing was rolled back: what uses it has changed since you reviewed it, so please review it again. Using it now: ';
foreach (array('' => 'none ticked', $id('a') => 'one more on its network', $id('d') => 'another one') as $stop => $what) {
	$has(array($in_container('a', array($app_mount))), $two);
	same(array(array('tank/app@old' => $changed.'container db has it mounted'), array(), $all), array($rolls((string)$stop)['failed'], $log(), $left()), 'refused: '.$what);
}
$has(array($in_container('a', array($app_mount))), $two);
$stale = 'The snapshots this would remove have changed since you reviewed them. Nothing was rolled back; please review it again.';
same(array(array('tank/app@old' => $stale), array(), $all), array(zfsmRollbackReviewed('tank/app@old', '1', $token('tank/app@new'), $id('a').','.$id('b'))['failed'], $log(), $left()), 'refused: other snapshots than its review had');
$has(array($opens('/mnt/zfsm-pool/app/file')));
same(array('tank/app@old' => $changed.'process app (pid 4194400) is using /mnt/zfsm-pool/app/file'), $rolls()['failed'], 'a program that came after the review');
same($all, $left(), 'which keeps the snapshots');
same(array($done, $back), array($rolls('', true)['succeeded'], $left()), 'but one whose user accepted that it goes on is rolled back');

// One that only looks at it for a moment, as Cache Dirs does, is waited for.
$has(array($opens('/mnt/zfsm-pool/app/file')));
$children[] = proc_open(array('sh', '-c', 'sleep 1.5; rm -rf '.escapeshellarg($proc.'/4194400')), array(), $pipes);
same(array($done, $back), array($rolls()['succeeded'], $left()), 'one that lets go in time');

// One that did not let go, could not be stopped, or a snapshot taken meanwhile: nothing is rolled back, and what stopped starts again.
$again = array('Containers running again' => 'db');
$has(array($in_container('a', array($app_mount))), array('a' => $db));
$answer = $rolls($id('a'));
same(array(array('tank/app@old' => 'Nothing was rolled back: it is still in use. Using it now: container db has it mounted. Stop what uses it, then try again'), $again, array('stop -t 10 db', 'start db'), $all),
	array($answer['failed'], $answer['said'], $log(), $left()), 'one that still uses it');
$has(array($in_container('a', array($app_mount))), array('a' => $db));
file_put_contents($work.'/docker/'.$id('a').'.stop', 'permission denied');
$answer = $rolls($id('a'));
same(array(array('tank/app@old' => 'Nothing was rolled back: A container could not be stopped: Error response from daemon: cannot stop container: db: permission denied'), $all), array($answer['failed'], $left()), 'one that does not stop');
$has(array($in_container('a', array($app_mount))), array('a' => $db));
// What can't be written down is not stopped, as nothing would start it again if this run was killed.
mkdir($kept = zfsmStopsKept('tank/app'));
same(array(array('tank/app@old' => 'Nothing was rolled back: What it stops could not be written to '.dirname($kept).', so none was stopped'), array(), $all), array($rolls($id('a'))['failed'], $log(), $left()), 'one that can not be written down');
rmdir($kept);
$ends('docker/'.$id('a'), 0, 'printf "tank/app@auto\t4\t40\n" >> '.escapeshellarg($work.'/pool/marks').';');
$answer = $rolls($id('a'));
same(array(array('tank/app@old' => $stale), $again, array_merge($all, array('tank/app@auto'))),
	array($answer['failed'], $answer['said'], $left()), 'a snapshot that a schedule took as it stopped');

// A convert runs: neither stops anything. The array stops: what is off stays off, for Unraid to go on with.
$has(array($in_container('a', array($app_mount))), array('a' => $db));
$lock = zfsmJobLock(zfsmStopsLockFile(), true, LOCK_SH);
same(array(array('tank/app@old' => ZFSM_STOPS_TURN), array(), $all), array($rolls($id('a'))['failed'], $log(), $left()), 'while a convert runs');
zfsmJobUnlock($lock);
$ends('docker/'.$id('a'), 0, 'printf \'fsState="Stopping"\n\' > '.escapeshellarg($root.'/var/local/emhttp/var.ini').';');
$answer = $rolls($id('a'));
same(array(array('tank/app@old' => 'Nothing was rolled back: the array is stopping', 'container db' => 'It was stopped for the rollback and is not started again: The array is stopping'), array('stop -t 10 db'), $all),
	array($answer['failed'], $log(), $left()), 'an array stop meanwhile');
$array('Started');

// As the page asks for it: the review, then a VM that does not shut down in time, forced off and told of whatever came of the rollback.
$posts = function($post) use ($root) {
	$run = '(function($given) { list($GLOBALS["zfsm_root"], $GLOBALS["docroot"], $_POST) = $given; $docroot = $_SERVER["DOCUMENT_ROOT"] = getenv("ZFSM_TEST_DOCROOT"); require $docroot."/plugins/zfs.master/backend/ZFSMAdmin.php"; })(json_decode($argv[1], true));';
	$output = shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, '-n', '-r', $run, '--', json_encode(array($root, $GLOBALS['docroot'], $post))))));
	same(true, is_array($answer = json_decode((string)$output, true)), 'an answer that can be read: '.$output);
	return $answer;
};
mkdir($root.'/boot/config', 0700, true);
file_put_contents($root.'/boot/config/domain.cfg', "TIMEOUT=\"1\"\n");
$has(array($in_vm('c', array('/dev/zd0'))), array(), array('c' => 'yes running Debian'));
$ends('vms/'.$uuid('c'), 0);
file_put_contents($work.'/vms/'.$uuid('c').'.slow', "60\n");
$review = $posts(array('cmd' => 'previewrollback', 'snapshot' => 'tank/vm@old'));
same(array(array($uuid('c') => 'Debian'), 1), array($review['vms'], $review['vm_seconds']), 'the review the page gets');
$answer = $posts(array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/vm@old', 'destroy_newer' => '0', 'token' => $review['token'], 'stop' => $uuid('c')));
same(array(array('tank/vm@old' => 'Success'), array(), array(ZFSM_VMS_FORCED => 'Debian', 'VMs running again' => 'Debian')), array($answer['succeeded'], $answer['failed'], $answer['said']), 'what the page gets');
same(array('shutdown Debian', 'destroy Debian', 'start Debian'), $log(), 'the VM is off meanwhile');
same(array('warning: '.ZFSM_VMS_FORCED.': Debian', 'normal: Snapshot rolled back successfully: tank/vm@old'), file($work.'/notified', FILE_IGNORE_NEW_LINES), 'and what is notified');
// One that stops nothing is over at once: its dialog says it. in_use is what the page sends for the accepted risk.
$has(array($opens('/mnt/zfsm-pool/app/file')));
$post = array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/app@new', 'destroy_newer' => '0', 'token' => $token('tank/app@new'));
same(array(array(), array('tank/app@new' => 'Success'), false), array($posts($post)['succeeded'], $posts(array('in_use' => '1') + $post)['succeeded'], file_exists($work.'/notified')), 'a rollback under a program, not accepted and accepted');

// A rollback that was killed: the next run of any schedule starts what it stopped, and says so.
$has(array(), array('a' => $db));
unlink($work.'/docker/'.$id('a').'.up');
same('', zfsmStopsKeep(array('tank/app', '', 'tank/app'), 'rollback', array($id('a') => array('name' => 'db', 'level' => 0, 'place' => PHP_INT_MAX, 'wait' => 0, 'on' => '', 'keeps' => true, 'since' => ''))), 'what it stopped is kept');
$told = array();
zfsmScheduleConvertLeft('0a1b2c3d', function($title, $text, $type, $news, $notice) use (&$told) { $told[] = array($title, $text, $type, $news, $notice[1]); });
same(array(array('start db'), array(array('ZFS Snapshot Rollback', 'A rollback of tank/app was cut short with containers or VMs stopped.', 'now', true, array('Containers running again: db'))), array()),
	array($log(), $told, glob($work.'/state/convert/*.stopped')), 'and is started once');
echo "rollback use tests passed\n";
