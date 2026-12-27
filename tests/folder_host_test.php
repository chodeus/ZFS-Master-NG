<?php
// Folder copies on a host (include/ZFSMFolderHost.php) through the real run, with real rsync at both ends: fixtures/fake_ssh runs each line in sh as the host's login shell would,
// with the host's own id, sudo and mounts. Runs inside the private mount namespace of run_http_inventory_tests.sh.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/tmp');

// 'zfsm_on': what runs at an op of a dataset.
function publish($channel, $message) {
	$data = json_decode($message, true);
	$at = $data['op'].' '.$data['data']['dataset'];
	if (isset($GLOBALS['zfsm_on'][$at])) $GLOBALS['zfsm_on'][$at]();
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-folderhost-'.getmypid().'-'.bin2hex(random_bytes(4));
foreach (array('pool', 'bin', 'hostbin', 'root/boot/config/plugins/zfs.master', 'root/proc/self', 'root/var/log', 'root/var/local/emhttp', 'srv') as $folder) mkdir($work.'/'.$folder, 0755, true);
register_shutdown_function(function() use ($work) {
	exec('grep -o '.escapeshellarg(' '.$work.'/[^ ]*').' /proc/self/mounts | sort -r | xargs -r -n1 umount 2>/dev/null');
	exec('rm -rf --one-file-system '.escapeshellarg($work));
});
$mount = function($path, $options = '') {
	if (!is_dir($path)) mkdir($path, 0755, true);
	exec('mount -t tmpfs '.$options.' tmpfs '.escapeshellarg($path), $out, $status);
	same(0, $status, 'the test mounts a tmpfs at '.$path);
};
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
foreach (array('ZFSM_TEST_REPL_DIR' => 'pool', 'ZFSM_TEST_JOB_DIR' => 'state', 'ZFSM_TEST_BIN_DIR' => 'bin', 'ZFSM_TEST_HOST_BIN' => 'hostbin', 'ZFSM_TEST_HOST_MOUNTS' => 'box.mounts', 'ZFSM_TEST_HOST_CALLS' => 'sudo.log',
	'ZFSM_TEST_SSH_LOG' => 'ssh.log', 'ZFSM_TEST_FLASH_KEY' => 'flash/ssh/id_ed25519') as $name => $path) putenv($name.'='.$work.'/'.$path);
putenv('ZFSM_TEST_SNAPDIR=1');
$tool = function($path, $body) use ($work) { file_put_contents($work.'/'.$path, "#!/bin/sh\n".$body) && chmod($work.'/'.$path, 0755); };
foreach (array('zfs', 'zpool') as $fake) copy(__DIR__.'/fixtures/bin/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
// box: its user is not root; its sudo warns of itself on each run; ZFSM_TEST_HOST_SUDO=rsync lets it run rsync alone. Its rsync is the real one.
$tool('hostbin/id', "echo 1000\n");
$tool('hostbin/cat', "[ \"\$1\" = /proc/self/mounts ] && exec /bin/cat \"\$ZFSM_TEST_HOST_MOUNTS\"\nexec /bin/cat \"\$@\"\n");
$tool('hostbin/sudo', "echo \"\$1 \$2\" >> \"\$ZFSM_TEST_HOST_CALLS\"\n[ \"\${ZFSM_TEST_HOST_SUDO:-}\" = rsync ] && [ \"\$2\" != rsync ] && { echo 'sudo: a password is required' >&2; exit 1; }\n"
	."echo 'sudo: unable to resolve host box: Name or service not known' >&2\nshift\nexec \"\$@\"\n");
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same(true, isset(zfsmReplicaKeyMake()['key']), 'this server has its key');
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
$add = function($name, $address) use ($host_key) { return zfsmReplicaHostAdd($name, $address, 22, 'backup', $host_key, zfsmKeyFingerprint($host_key)); };
same(array('', ''), array($add('box', '10.0.20.12'), $add('six', 'fd12::12')), 'it has the hosts box and six');

// tank/app and the child in it, here. On box: a disk whose name rsync would read as a wildcard for disk1's, beside it.
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem"));
$pool('props', array("tank\tmountpoint\t$root/mnt/tank"));
$pool('marks', array());
$pool('holds', array());
$live = $root.'/mnt/tank/app';
$mount($live);
$mount($live.'/kid');
file_put_contents($live.'/a.txt', 'A');
link($live.'/a.txt', $live.'/h');
file_put_contents($live.'/kid/k.txt', 'K');
$here = "rootfs / rootfs rw 0 0\ntank/app $live zfs rw 0 0\ntank/app/kid $live/kid zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $here);
$there = "/dev/sda1 / ext4 rw 0 0\n";
file_put_contents($work.'/box.mounts', $there);
$disk = $work.'/srv/disk[1] o\'n $x';
$beside = $work.'/srv/disk1 o\'n $x';
mkdir($disk);
mkdir($beside.'/tank_app', 0755, true);
file_put_contents($beside.'/tank_app/mine.txt', 'M');
$copy = $disk.'/tank_app';

$cfg = array('snap_prefix' => '', 'snap_pattern' => 'YmdHi', 'snap_utc' => 1, 'snap_max_days_alert' => 30);
$job = array('id' => '0f0f0f0f', 'dataset' => 'tank/app', 'dest' => $disk, 'server' => 'box', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror', 'on' => '/');
// One run: its exit code, and its notification's text past its head.
$head = 'Folder copies of tank/app and below on server box';
$run = function($change = array(), $others = array()) use ($job, &$cfg, $work, $head) {
	file_put_contents(zfsmScheduleFile(), json_encode(array_merge(array($change + $job), $others)));
	foreach (array('ssh.log', 'sudo.log') as $log) @unlink($work.'/'.$log);
	$told = '';
	$code = zfsmScheduleRun($job['id'], $cfg, time(), 0, function($title, $text) use (&$told) { $told .= $text; });
	return array($code, zfsmStartsWith($told, $head) ? substr($told, strlen($head)) : $told);
};
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };
$log = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$both = ': 2 of 2 dataset(s) copied.';

// The record: any full path on a host but /, a mirror or a None; a path outside /mnt is none here.
$records = array($job, array('dest' => '/srv/b') + $job, array('dest' => '/') + $job, array('dest' => '/srv/../b') + $job, array('server' => '') + $job, array('server' => 'a b') + $job, array('server' => null) + $job,
	array('folder' => 'versions') + $job, array('every' => 'none', 'folder' => 'none', 'on' => null) + $job, array('dataset' => '') + $job, array('on' => null) + $job, array('on' => '/mnt/usb') + $job);
same(array(true, true, false, false, false, false, false, false, true, true, false, true), array_map('zfsmScheduleValid', $records), 'which records are folder copies on a host');

// The first run: the copy is there, a hard link one file, by one login as root through sudo, and nothing of the connection is left.
same(array(0, $both), $run(), 'the first run');
same(array('A', 'K', true, 'M', false), array($read($copy.'/a.txt'), $read($copy.'/kid/k.txt'), fileinode($copy.'/h') === fileinode($copy.'/a.txt'), $read($beside.'/tank_app/mine.txt'), file_exists($beside.'/tank_app/a.txt')),
	'the copy is in its folder, and the one beside it that a wildcard would match is as it was');
same(array(1, 1, array()), array(count(preg_grep('/^login$/', $log('ssh.log'))), count(preg_grep('/^connection ends$/', $log('ssh.log'))), glob($work.'/state/replica-send/ssh-*')), 'one login for all of it, ended after');
same(array('-n sh'), array_values(array_unique($log('sudo.log'))), 'all of it through sudo\'s sh');

// A mirror by box's mounts, not this server's: what is mounted there stays, what only this server has mounted at that path goes, and dated versions below the top stay.
unlink($live.'/a.txt');
foreach (array('/gone', '/mounted', '/sub/2026-01-02_0304') as $folder) mkdir($copy.$folder, 0755, true) && file_put_contents($copy.$folder.'/f', 'F');
$at = strtr($copy, array(' ' => '\\040'));
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $at/mounted ext4 rw 0 0\n");
file_put_contents($root.'/proc/self/mounts', $here."/dev/md1p1 $at/gone xfs rw 0 0\n");
same(array(0, $both.' Dated versions kept for you to remove in or below the folder(s) of tank/app/sub; Kept what is mounted in or below the folder(s) of tank/app/mounted.'), $run(), 'a mirror');
same(array(null, null, 'F', 'F'), array($read($copy.'/a.txt'), $read($copy.'/gone/f'), $read($copy.'/mounted/f'), $read($copy.'/sub/2026-01-02_0304/f')), 'what goes and what stays there');
exec('rm -rf '.escapeshellarg($copy.'/sub').' '.escapeshellarg($copy.'/mounted'));
file_put_contents($work.'/box.mounts', $there);
file_put_contents($root.'/proc/self/mounts', $here);

// A dated version at the top there, or a folder there that can't be read: no mirror goes over it.
mkdir($copy.'/2026-01-02_0304.part');
$not = ': 0 of 2 dataset(s) copied. tank/app and below were not copied: its folder ';
same(array(1, $not.'holds dated versions, which a mirror could remove: pick Dated versions, or another Folder.'), $run(), 'a dated version there');
rmdir($copy.'/2026-01-02_0304.part');
$tool('hostbin/ls', "exit 2\n");
same(array(1, $not.'could not be read, so it may hold dated versions a mirror could remove.'), $run(), 'a folder there that can\'t be read');
unlink($work.'/hostbin/ls');

// The folder there: gone, in RAM, or on what can't be read; and this server's own mounts unread.
$no = function($why, $dest) { return array(1, ' not made: '.$why.' Folder: '.$dest.'.'); };
$gone = $work.'/srv/gone';
same($no('the folder is not there, or its login there may not open it: is the disk or pool it is on mounted?', $gone), $run(array('dest' => $gone)), 'a folder that is not there');
foreach (array('tmpfs', 'ramfs', 'rootfs') as $type) {
	file_put_contents($work.'/box.mounts', "none / $type rw 0 0\n");
	same($no("the folder is in RAM ($type), not on a disk or pool: is the disk or pool it should be on mounted?", $disk), $run(), "a folder in RAM: $type");
}
unlink($work.'/box.mounts');
same($no('what the folder is on could not be read from /proc/self/mounts.', $disk), $run(), 'its mounts unread');
file_put_contents($work.'/box.mounts', $there);
rename($root.'/proc/self/mounts', $root.'/mounts');
same(array(1, ' not made: what is mounted on this server could not be read from /proc/self/mounts.'), $run(), 'this server\'s mounts unread');
rename($root.'/mounts', $root.'/proc/self/mounts');
same(array(1, 'Folder copies of tank/app and below on server gone not made: No host here is named gone.'), $run(array('server' => 'gone')), 'a host removed since');

// What is in the way of the copy's folder there.
$ways = array(
	'a link is in the place of its copy or a folder above it' => function($place) use ($beside) { symlink($beside, $place); },
	'the folder of its copy could not be made: File exists' => function($place) { file_put_contents($place, 'x'); },
	'the folder of its copy is on another disk or pool than the folder' => $mount);
foreach (array_keys($ways) as $number => $why) {
	mkdir($work.'/srv/way'.$number);
	$ways[$why]($work.'/srv/way'.$number.'/tank_app');
	same(array(1, ": 0 of 2 dataset(s) copied. tank/app was not copied: $why; tank/app/kid was not copied: $why."), $run(array('dest' => $work.'/srv/way'.$number)), $why);
}
$tool('hostbin/stat', "exit 1\n");
$why = 'the folder of its copy could not be read';
same(array(1, ": 0 of 2 dataset(s) copied. tank/app was not copied: $why; tank/app/kid was not copied: $why."), $run(), $why);
unlink($work.'/hostbin/stat');
// Its disk goes while the first dataset is copied.
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() use ($work) { file_put_contents($work.'/box.mounts', "rootfs / rootfs rw 0 0\n"); });
same(array(1, ': 1 of 2 dataset(s) copied. tank/app/kid was not copied: the folder is no longer on a disk or pool.'), $run(), 'a disk unmounted there during a run');
$GLOBALS['zfsm_on'] = array();
// A disk there that is not mounted leaves an empty folder on the host's own disk: a run is refused at its start, and its next dataset once it goes.
$off = 'the folder is not on the disk or pool it was on when it was saved';
$usb = $work.'/srv/usb';
mkdir($usb);
file_put_contents($work.'/box.mounts', $there);
same(array(array(1, ' not made: '.$off.': is that mounted there? Folder: '.$usb.'.'), array('.', '..')), array($run(array('dest' => $usb, 'on' => $usb)), scandir($usb)), 'a disk not mounted there');
file_put_contents($work.'/box.mounts', $there."/dev/sdb1 $usb ext4 rw 0 0\n");
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() use ($work, $there) { file_put_contents($work.'/box.mounts', $there); });
same(array(1, ': 1 of 2 dataset(s) copied. tank/app/kid was not copied: '.$off.'.'), $run(array('dest' => $usb, 'on' => $usb)), 'a disk unmounted there between two datasets');
$GLOBALS['zfsm_on'] = array();
file_put_contents($work.'/box.mounts', $there);

// The connection drops at one line and is back for the next: that dataset's copy says so and the next goes on.
$down = zfsmReplicaDownFile('box');
putenv('ZFSM_TEST_HOST_DROP_AT=exec rsync');
$lost = ' was not copied all through: The connection to box dropped';
same(array(1, ': 0 of 2 dataset(s) copied. tank/app'.$lost.'; tank/app/kid'.$lost.'.'), $run(), 'a connection that drops as rsync runs');
// Not back: the run ends there.
$GLOBALS['zfsm_on'] = array('replicate_start tank/app' => function() { putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: No route to host'); });
$unreached = '10.0.20.12 port 22 can\'t be reached: check the address, and that the server is on. ssh said: ssh: connect to host 10.0.20.12 port 22: No route to host';
// Its last sentence is past what a notification shows of a reason (zfsmNotifyText).
same(array(1, ': 0 of 2 dataset(s) copied. tank/app was not copied all through: '.$unreached.'; tank/app/kid and the datasets after it were not copied: '.$unreached.'. It is tried again in [...]'),
	$run(), 'a host that is gone');
$GLOBALS['zfsm_on'] = array();
putenv('ZFSM_TEST_SSH_FAIL');
unlink($down);
foreach (array('echo missing' => array(' not made: the folder could not be read: The connection to box dropped. Folder: '.$disk.'.', false),
	'echo unread; exit 0; }; echo read' => array(': 0 of 2 dataset(s) copied. tank/app/kid and the datasets after it were not copied: The connection to box dropped. It is tried again in N seconds; '
		.'tank/app and below were not copied: its folder could not be read: The connection to box dropped.', false),
	'echo link' => array(': 0 of 2 dataset(s) copied. tank/app was not copied: the folder of its copy could not be made: The connection to box dropped; '
		.'tank/app/kid and the datasets after it were not copied: The connection to box dropped. It is tried again in N seconds.', false)) as $line => $said) {
	putenv('ZFSM_TEST_HOST_DROP_AT='.$line);
	list($code, $text) = $run();
	same(array(1, $said[0]), array($code, preg_replace('/ \d+ seconds/', ' N seconds', $text)), 'a connection that drops at '.$line);
	unlink($down);
}
putenv('ZFSM_TEST_HOST_DROP_AT');

// A full disk there, in rsync's own words, not sudo's.
$mount($work.'/srv/small', '-o size=64k');
file_put_contents($live.'/big', random_bytes(300000));
list($code, $text) = $run(array('dest' => $work.'/srv/small'));
same(array(1, 1), array($code, preg_match('/^: \d of 2 dataset\(s\) copied\. tank\/app was not copied all through: rsync: .*No space left on device \(28\)/', $text)), 'a full disk there: '.$text);
unlink($live.'/big');

// An array stop as the first copy starts: it ends, and the next is not begun.
$GLOBALS['zfsm_on'] = array('replicate_start tank/app' => function() { $GLOBALS['zfsm_stopping'] = true; });
file_put_contents($live.'/late.txt', 'L');
$stop = 'the array is stopping';
same(array(0, ": 0 of 2 dataset(s) copied. tank/app was not copied all through: $stop; tank/app/kid and the datasets after it were not copied: $stop."), $run(), 'an array stop');
$GLOBALS['zfsm_on'] = array();
$GLOBALS['zfsm_stopping'] = false;

// A sudo that runs rsync alone is none for a run: all of it goes as the user.
putenv('ZFSM_TEST_HOST_SUDO=rsync');
same(array(array(0, $both), 'L', array('-n sh')), array($run(), $read($copy.'/late.txt'), $log('sudo.log')), 'a sudo that runs rsync alone is asked once');
putenv('ZFSM_TEST_HOST_SUDO');
// An IPv6 address, which rsync takes in [].
mkdir($work.'/srv/six');
same(array(0, 'Folder copies of tank/app and below on server six'.$both, 'K'), array_merge($run(array('server' => 'six', 'dest' => $work.'/srv/six')), array($read($work.'/srv/six/tank_app/kid/k.txt'))), 'a host by its IPv6 address');

// A folder there with the path of one in the dataset here: this server's files at that path are no copy, and go too. Another's folder copy on a host leaves none out either.
foreach (array('tank_app', 'tank_app/kid') as $folder) mkdir($live.'/in/'.$folder, 0755, true) && file_put_contents($live.'/in/'.$folder.'/mine.txt', 'M');
$other = array('id' => '0e0e0e0e', 'dataset' => 'tank/app/kid', 'dest' => '/mnt/tank/app/in') + $job;
same(array(0, 'M'), array($run(array(), array($other))[0], $read($copy.'/in/tank_app/kid/mine.txt')), 'a folder on a host is not that path here');
same(array(0, 'M'), array($run(array('dest' => $live.'/in'))[0], $read($live.'/in/tank_app/in/tank_app/mine.txt')), 'its own neither');
exec('rm -rf '.escapeshellarg($live.'/in'));
// A None leaves its dataset out of the copies into its own folder only: that path on another host is another folder.
$none = array('id' => '0e0e0e0e', 'dataset' => 'tank/app/kid', 'every' => 'none', 'folder' => 'none', 'on' => null) + $job;
same(array($both, ': 1 of 1 dataset(s) copied.'), array($run(array(), array(array('server' => 'nas') + $none))[1], $run(array(), array($none))[1]), 'a None at that path on another host, and on this one');

// A Parity-Check here holds no copy into a folder there, though that path is on an array disk here.
mkdir($work.'/srv/disk1');
file_put_contents($root.'/proc/self/mounts', $here."/dev/md1p1 $work/srv/disk1 xfs rw 0 0\n");
file_put_contents($root.'/var/local/emhttp/var.ini', "fsState=\"Started\"\nmdResync=\"976762552\"\nmdResyncAction=\"check P\"\n");
same(array(0, $both), $run(array('dest' => $work.'/srv/disk1')), 'a Parity-Check here');
unlink($root.'/var/local/emhttp/var.ini');
file_put_contents($root.'/proc/self/mounts', $here);

// Skip When Nothing Changed: box is not asked when nothing was written here since, whatever is mounted here at its folder's path.
mkdir($root.'/sys/class/block/sda1', 0755, true);
file_put_contents($root.'/sys/class/block/sda1/stat', "     500        0     4000       10       50        0      100       20        0       30       30\n");
putenv('ZFSM_TEST_SYS_BLOCK='.$root.'/sys/class/block');
foreach (array('disks' => array("tank\tsda1\tsda1"), 'load' => array('4242'), 'written' => array()) as $file => $lines) $pool($file, $lines);
$cfg['skip_unchanged'] = 1;
same(array(0, $both), $run(), 'the first run with it on');
file_put_contents($root.'/proc/self/mounts', $here."/dev/sdd1 ".$root.strtr($disk, array(' ' => '\\040'))." ext4 rw 0 0\n");
same(array(array(0, ' not made: no dataset it covers changed since its last ones.'), array()), array($run(), $log('ssh.log')), 'the next asks box nothing');
echo "folder host tests passed\n";
