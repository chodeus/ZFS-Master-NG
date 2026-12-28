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
$run = function($change = array(), $others = array(), $now = null) use ($job, &$cfg, $work, $head) {
	file_put_contents(zfsmScheduleFile(), json_encode(array_merge(array($change + $job), $others)));
	foreach (array('ssh.log', 'sudo.log') as $log) @unlink($work.'/'.$log);
	$told = '';
	$code = zfsmScheduleRun($job['id'], $cfg, $now ?? time(), 0, function($title, $text) use (&$told) { $told .= $text; });
	return array($code, zfsmStartsWith($told, $head) ? substr($told, strlen($head)) : $told);
};
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };
$log = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$both = ': 2 of 2 dataset(s) copied.';

// The record: any full path on a host but /, a mirror, dated versions or a None; a path outside /mnt is none here.
$records = array($job, array('dest' => '/srv/b') + $job, array('dest' => '/') + $job, array('dest' => '/srv/../b') + $job, array('server' => '') + $job, array('server' => 'a b') + $job, array('server' => null) + $job,
	array('folder' => 'versions', 'keep' => '7d') + $job, array('folder' => 'versions', 'on' => null) + $job, array('every' => 'none', 'folder' => 'none', 'on' => null) + $job, array('dataset' => '') + $job, array('on' => null) + $job, array('on' => '/mnt/usb') + $job);
same(array(true, true, false, false, false, false, false, true, false, true, true, false, true), array_map('zfsmScheduleValid', $records), 'which records are folder copies on a host');

// The first run: the copy is there, a hard link one file, by one login as root through sudo, and nothing of the connection is left.
same(array(0, $both), $run(), 'the first run');
same(array('A', 'K', true, 'M', false), array($read($copy.'/a.txt'), $read($copy.'/kid/k.txt'), fileinode($copy.'/h') === fileinode($copy.'/a.txt'), $read($beside.'/tank_app/mine.txt'), file_exists($beside.'/tank_app/a.txt')),
	'the copy is in its folder, and the one beside it that a wildcard would match is as it was');
same(array(1, 1, array()), array(count(preg_grep('/^login$/', $log('ssh.log'))), count(preg_grep('/^connection ends$/', $log('ssh.log'))), glob($work.'/state/replica-send/ssh-*')), 'one login for all of it, ended after');
same(array('-n sh'), array_values(array_unique($log('sudo.log'))), 'all of it through sudo\'s sh');

// Owners go by number: box has this server's nobody under another number, as an Unraid's 99 is most hosts' 65534.
chown($live.'/a.txt', 'nobody');
clearstatcache();
$nobody = fileowner($live.'/a.txt');
file_put_contents($work.'/passwd', "root:x:0:0::/:/bin/sh\nnobody:x:4321:4321::/:/bin/sh\n");
$tool('hostbin/rsync', "exec unshare --mount --propagation private sh -c 'mount --bind \"\$0\" /etc/passwd && exec /usr/bin/rsync \"\$@\"' ".escapeshellarg($work.'/passwd')." \"\$@\"\n");
same(array(array(0, $both), $nobody), array($run(), fileowner($copy.'/a.txt')), 'a file of nobody here keeps its number there, not the number of box\'s nobody');
unlink($work.'/hostbin/rsync');
chown($live.'/a.txt', 0);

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
// rsync says it in its own words when ssh has not ended yet as it does.
list($code, $text) = $run();
same(array(1, ': 0 of 2 dataset(s) copied. tank/app'.$lost.'; tank/app/kid'.$lost.'.'), array($code, str_replace('rsync: connection unexpectedly closed (0 bytes received so far) [sender]', 'The connection to box dropped', $text)),
	'a connection that drops as rsync runs');
// Not back: the run ends there.
$GLOBALS['zfsm_on'] = array('replicate_start tank/app' => function() { putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: No route to host'); });
$unreached = '10.0.20.12 port 22 can\'t be reached: check the address, and that the server is on. ssh said: ssh: connect to host 10.0.20.12 port 22: No route to host';
// Its last sentence is past what a notification shows of a reason (zfsmNotifyText).
same(array(1, ': 0 of 2 dataset(s) copied. tank/app was not copied all through: '.$unreached.'; tank/app/kid and the datasets after it were not copied: '.$unreached.'. It can be tried [...]'),
	$run(), 'a host that is gone');
$GLOBALS['zfsm_on'] = array();
putenv('ZFSM_TEST_SSH_FAIL');
unlink($down);
foreach (array('echo missing' => array(' not made: the folder could not be read: The connection to box dropped. Folder: '.$disk.'.', false),
	'echo read; i=0; for p in' => array(': 0 of 2 dataset(s) copied. tank/app/kid and the datasets after it were not copied: The connection to box dropped. It can be tried again in N seconds; '
		.'tank/app and below were not copied: its folder could not be read: The connection to box dropped.', false),
	'echo link' => array(': 0 of 2 dataset(s) copied. tank/app was not copied: the folder of its copy could not be made: The connection to box dropped; '
		.'tank/app/kid and the datasets after it were not copied: The connection to box dropped. It can be tried again in N seconds.', false)) as $line => $said) {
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

// Dated versions there: one a stopped run left is carried on, the next shares its unchanged files, and only then does Versions to keep remove.
$dated = $work.'/srv/ver[1] o\'n $x';
$vtop = $dated.'/tank_app';
mkdir($vtop.'/2026-03-01_0000.part/old', 0755, true);
$day = function($day) { return strtotime(sprintf('2026-03-%02d 00:00:00', $day)); };
$versions = array('folder' => 'versions', 'dest' => $dated, 'keep' => '2');
$in = function() use ($vtop) { return array_values(array_diff(scandir($vtop), array('.', '..'))); };
$named = function($days) { return array_map(function($day) { return sprintf('2026-03-%02d_0000', $day); }, $days); };
file_put_contents($live.'/a.txt', 'A');
same(array(array(0, $both), $named(array(2)), 'K', false), array($run($versions, array(), $day(2)), $in(), $read($vtop.'/2026-03-02_0000/kid/k.txt'), file_exists($vtop.'/2026-03-02_0000/old')), 'a version a stopped run left');
file_put_contents($live.'/kid/new.txt', 'N');
same(array(array(0, $both), $named(array(2, 3))), array($run($versions, array(), $day(3)), $in()), 'the next version');
$files = function($name) use ($vtop) { return array_map(function($day) use ($vtop, $name) { return @fileinode($vtop.'/2026-03-0'.$day.'_0000/'.$name); }, array(2, 3)); };
same(array(1, 1, false), array(count(array_unique($files('a.txt'))), count(array_unique($files('kid/k.txt'))), $files('kid/new.txt')[0]), 'unchanged files are shared, by its folder as named');
same(array(0, ': 0 of 2 dataset(s) copied. tank/app made no new version: one of 2026-03-03_0000 is there already.'), $run($versions, array(), $day(3)), 'two in one minute');
same(array(array(0, $both.' Versions to keep removed 1 version(s) of tank/app.'), $named(array(3, 4))), array($run($versions, array(), $day(4)), $in()), 'Versions to keep there');

// What is mounted there, and there alone, keeps a version whole; its mounts unread, or not told, remove none.
$vat = strtr($vtop, array(' ' => '\\040'));
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $vat/2026-03-03_0000/kid ext4 rw 0 0\n");
file_put_contents($root.'/proc/self/mounts', $here."/dev/md1p1 $vat/2026-03-04_0000/kid xfs rw 0 0\n");
$stays = function($day, $why, $more = 1) use ($both) { return array(1, $both.' Versions to keep removes '.$more.' more at the next runs. Version 2026-03-0'.$day.'_0000 of tank/app was not removed: '.$why.'.'); };
same(array($stays(3, 'another filesystem is mounted at or inside it: unmount that first'), $named(array(3, 4, 5))), array($run($versions, array(), $day(5)), $in()), 'a version with something mounted in it there');
file_put_contents($work.'/box.mounts', $there);
same(array(array(0, $both.' Versions to keep removed 2 version(s) of tank/app.'), $named(array(5, 6))), array($run($versions, array(), $day(6)), $in()), 'what only this server has mounted at that path keeps none');
file_put_contents($root.'/proc/self/mounts', $here);
$unread = 'what is mounted in it could not be read';
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app/kid' => function() use ($work) { unlink($work.'/box.mounts'); });
same(array($stays(5, $unread), $named(array(5, 6, 7))), array($run($versions, array(), $day(7)), $in()), 'its mounts unread');
$GLOBALS['zfsm_on'] = array();
file_put_contents($work.'/box.mounts', $there);
putenv('ZFSM_TEST_HOST_DROP_AT=m=$(cat /proc/self/mounts');
same(array($stays(5, $unread.': The connection to box dropped', 2), $named(array(5, 6, 7, 8))), array($run($versions, array(), $day(8)), $in()), 'a connection that drops as its mounts are read');
unlink($down);
// Any other line that drops: nothing is removed, the version is there or its .part is carried on, and the run says which.
$drops = 'The connection to box dropped';
foreach (array('.part; do' => array(': 0 of 2 dataset(s) copied. tank/app/kid and the datasets after it were not copied: '.$drops.'. It can be tried again in N seconds; '
		.'tank/app and below were not copied: its folder could not be read: '.$drops.'.', array(5, 6, 7, 8)),
	'mv "$2"' => array($both.' Version 2026-03-09_0000 of tank/app could not be named: the next run carries it on ('.$drops.').', array(5, 6, 7, 8, 9))) as $line => $case) {
	putenv('ZFSM_TEST_HOST_DROP_AT='.$line);
	list($code, $text) = $run($versions, array(), $day(9));
	same(array(array(1, $case[0]), $named($case[1])), array(array($code, preg_replace('/ \d+ seconds/', ' N seconds', $text)), $in()), 'a connection that drops at '.$line);
	unlink($down);
}
putenv('ZFSM_TEST_HOST_DROP_AT');
// What box says when a version can't be renamed, read or removed.
$tool('hostbin/mv', "echo \"mv: cannot move '\$1' to '\$2': Permission denied\" >&2\nexit 1\n");
same(array(1, $both.' Version 2026-03-10_0000 of tank/app could not be named: the next run carries it on (Permission denied).'), $run($versions, array(), $day(10)), 'a version that can\'t be named there');
same(array(1, ': 0 of 2 dataset(s) copied. tank/app and below were not copied: the version a stopped run left could not be carried on (Permission denied).'), $run($versions, array(), $day(11)), 'nor carried on');
unlink($work.'/hostbin/mv');
$tool('hostbin/ls', "exit 2\n");
same(array(1, ': 0 of 2 dataset(s) copied. tank/app and below were not copied: its folder could not be read.'), $run($versions, array(), $day(11)), 'a folder of versions that can\'t be read');
unlink($work.'/hostbin/ls');
$tool('hostbin/rm', "[ \"\$1\" = --help ] && exec /bin/rm --help\necho \"rm: cannot remove '\$3/x': Read-only file system\" >&2\nexit 1\n");
same(array(array(1, $both.' Versions to keep removes 4 more at the next runs. '.implode('; ', array_map(function($day) { return 'Version 2026-03-0'.$day.'_0000 of tank/app was not removed: Read-only file system'; }, array(5, 6, 7))).'; and 1 more.'),
	$named(array(5, 6, 7, 8, 9, 11))), array($run($versions, array(), $day(11)), $in()), 'versions that can\'t be removed there');
$tool('hostbin/rm', "[ \"\$1\" = --help ] && exec /bin/rm --help\n[ \"\$LC_ALL\" = C ] || exit 1\necho \"rm: skipping '\$3/x', since it's on a different device\" >&2\nexit 1\n");
same(1, preg_match('/Version 2026-03-05_0000 of tank\/app was not removed: another filesystem is mounted at or inside it: unmount that first; /', $run($versions, array(), $day(11) + 60)[1]), 'one mounted in it that its mounts don\'t show');
exec('rm -rf '.escapeshellarg($vtop.'/2026-03-11_0001'));
// As a login that is not root: rm can't empty a folder it may not write to.
chmod($vtop.'/2026-03-05_0000/kid', 0555);
$tool('hostbin/rm', "for last; do :; done\n[ \"\$last\" = --help ] || [ -z \"\$(find \"\$last\" -type d ! -perm -200)\" ] || { echo \"rm: cannot remove '\$last/kid/k.txt': Permission denied\" >&2; exit 1; }\nexec /bin/rm \"\$@\"\n");
same(array(array(0, $both.' Versions to keep removed 5 version(s) of tank/app.'), $named(array(11, 12))), array($run($versions, array(), $day(12)), $in()), 'and once they can, one with a read-only folder too');
unlink($work.'/hostbin/rm');

// The newest copy there of a dataset a run leaves out stays: a place made for the one below it is no copy. When that can't be told, none goes.
$mount($live.'/kid/grand');
file_put_contents($live.'/kid/grand/g.txt', 'G');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/kid/grand\tfilesystem"));
file_put_contents($root.'/proc/self/mounts', "rootfs / rootfs rw 0 0\ntank/app $live zfs rw 0 0\ntank/app/kid/grand $live/kid/grand zfs rw 0 0\n");
$versions['keep'] = '1';
$left = $both.' Left out: tank/app/kid is not mounted.';
same(array(array(0, $left.' Versions to keep removed 1 version(s) of tank/app.'), $named(array(12, 13)), 'K', array('grand')),
	array($run($versions, array(), $day(13)), $in(), $read($vtop.'/2026-03-12_0000/kid/k.txt'), array_values(array_diff(scandir($vtop.'/2026-03-13_0000/kid'), array('.', '..')))), 'one left out keeps its newest copy there');
putenv('ZFSM_TEST_HOST_DROP_AT=grep -qvxF');
same(array(array(1, $left.' Versions to keep removed none: the folder of tank/app could not be read: '.$drops.'.'), $named(array(12, 13, 14))), array($run($versions, array(), $day(14)), $in()), 'a connection that drops as that is asked');
putenv('ZFSM_TEST_HOST_DROP_AT');
unlink($down);
// It reads its input first: else printf's own error on the closed pipe can come before "unread".
$tool('hostbin/grep', "[ \"\$1\" = -qvxF ] && { cat > /dev/null; exit 2; }\nexec /bin/grep \"\$@\"\n");
same(array(array(1, $left.' Versions to keep removed none: the folder of tank/app could not be read.'), $named(array(12, 13, 14, 15))), array($run($versions, array(), $day(15)), $in()), 'a grep there that fails');
unlink($work.'/hostbin/grep');
exec('rm -rf '.escapeshellarg($vtop.'/2026-03-15_0000'));
same(array(array(0, $left.' Versions to keep removed 2 version(s) of tank/app.'), $named(array(12, 15))), array($run($versions, array(), $day(15)), $in()), 'and once it is told');
file_put_contents($root.'/proc/self/mounts', $here);
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem"));
exec('umount '.escapeshellarg($live.'/kid/grand').' && rmdir '.escapeshellarg($live.'/kid/grand'));
// A first version makes its folder there. A link in the place of a version's name is not followed: mv would put the version in the folder it leads to.
$fresh = array('dest' => $work.'/srv/fresh') + $versions;
mkdir($fresh['dest']);
$ftop = $fresh['dest'].'/tank_app';
same(array(array(0, $both), 'K'), array($run($fresh, array(), $day(20)), $read($ftop.'/2026-03-20_0000/kid/k.txt')), 'the first version there');
symlink($beside.'/tank_app', $ftop.'/2026-03-21_0000');
same(array(array(1, $both.' Version 2026-03-21_0000 of tank/app could not be named: the next run carries it on (File exists).'), array('mine.txt'), true),
	array($run($fresh, array(), $day(21)), array_values(array_diff(scandir($beside.'/tank_app'), array('.', '..'))), is_dir($ftop.'/2026-03-21_0000.part')), 'a link in the place of its name');
// With two datasets' versions to name, one login: a host that just dropped is not asked for the second.
$mount($root.'/mnt/tank/web');
file_put_contents($root.'/mnt/tank/web/w.txt', 'W');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/web\tfilesystem"));
file_put_contents($root.'/proc/self/mounts', $here."tank/web $root/mnt/tank/web zfs rw 0 0\n");
mkdir($work.'/srv/two');
putenv('ZFSM_TEST_HOST_DROP_AT=mv "$2"');
list($code, $text) = $run(array('dataset' => '', 'dest' => $work.'/srv/two') + $versions, array(), $day(22));
same(array(1, 1, 1), array($code, count(preg_grep('/^login$/', $log('ssh.log'))),
	preg_match('/Version 2026-03-22_0000 of tank\/app could not be named: the next run carries it on \(The connection to box dropped\)[;.] Version 2026-03-22_0000 of tank\/web could not be named: .* dropped\. It can be tried again in \d+ seconds\)/', $text)), 'a drop as two are named: '.$text);
putenv('ZFSM_TEST_HOST_DROP_AT');
unlink($down);
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem"));
file_put_contents($root.'/proc/self/mounts', $here);
exec('umount '.escapeshellarg($root.'/mnt/tank/web').' && rmdir '.escapeshellarg($root.'/mnt/tank/web'));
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

// Save asks box for the folder, in one login: what it is on there goes in the record, and a run goes by it.
$cfg['skip_unchanged'] = 0;
file_put_contents($root.'/proc/self/mounts', $here);
mkdir($root.'/usr/local/sbin', 0755, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n") && chmod($root.'/usr/local/sbin/update_cron', 0755);
$save = function($folder, $server, $copy = 'mirror', $id = '') use ($cfg, $work) {
	@unlink($work.'/ssh.log');
	$saved = zfsmScheduleFolderSave('tank/app', $id, 'days', $folder, '03:00', '0,1,2,3,4,5,6', $copy, 0, $cfg, 10, $server);
	return $saved['saved'] ? $saved['said'].$saved['why'] : $saved['why'];
};
$stored = function() { return array_values(array_map(function($job) { return array($job['dataset'], $job['server'], $job['dest'], $job['on'] ?? null); }, zfsmScheduleRead()['valid'])); };
$logins = function() use ($log, $work) { return array(count(preg_grep('/^login$/', $log('ssh.log'))), count(preg_grep('/^connection ends$/', $log('ssh.log'))), glob($work.'/state/replica-send/ssh-*')); };
file_put_contents(zfsmScheduleFile(), '[]');
$saved = function($folder, $what = 'a mirror') { return "Saved: $what of each of 2 dataset(s) (tank/app and below) in $folder/tank_app on server box every day at 03:00"; };
$system = '. The folder is on the system disk of box: if it belongs on another disk, mount that there and save again';
same(array($saved($disk).$system, array(array('tank/app', 'box', $disk, '/')), array(1, 1, array())), array($save($disk, 'box'), $stored(), $logins()), 'saved on box, on its system disk');
$id = array_values(zfsmScheduleRead()['valid'])[0]['id'];
$onUsb = strtr($work.'/srv', array(' ' => '\\040'));
file_put_contents($work.'/box.mounts', $there."/dev/sdb1 $onUsb ext4 rw 0 0\n");
same(array($saved($disk, 'dated versions').'; it keeps all versions', array(array('tank/app', 'box', $disk, $work.'/srv'))), array($save($disk, 'box', 'versions', $id), $stored()), 'an edit once a disk is mounted there');
$told = '';
$ran = function() use ($id, &$cfg, &$told) { $told = ''; return zfsmScheduleRun($id, $cfg, time(), 0, function($title, $text) use (&$told) { $told .= $text; }); };
same(array(0, 1), array($ran(), count(preg_grep('/^\d{4}-\d\d-\d\d_\d{4}$/', scandir($copy)))), 'its run copies there: '.$told);
file_put_contents($work.'/box.mounts', $there);
same(array(1, true), array($ran(), strpos($told, 'the folder is not on the disk or pool it was on when it was saved: is that mounted there?') !== false), 'its run with that disk gone: '.$told);
// Saved again with it gone and the disk above it still mounted: it is saved, still for that disk alone, so its run copies nothing onto the one above.
$above = strtr($work, array(' ' => '\\040'));
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $above ext4 rw 0 0\n");
$uncovered = ". The folder is not on $work/srv there now, as when it was saved: no run copies until it is. If it moved for good, remove this folder copy and save a new one";
same(array($saved($disk, 'dated versions').'; it keeps all versions'.$uncovered, $work.'/srv'), array($save($disk, 'box', 'versions', $id), $stored()[0][3]), 'an edit with that disk gone');
$versions = scandir($copy);
same(array(1, $versions), array($ran(), scandir($copy)), 'and its run then: '.$told);
// The folder it is saved in needs no answer from box: a new time while box is off. Another folder does.
$down = zfsmReplicaDownFile('box');
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: Connection refused');
$off = $save($disk, 'box', 'versions', $id);
same(array(true, true, $work.'/srv'), array(zfsmStartsWith($off, $saved($disk, 'dated versions').'; it keeps all versions. The folder on box can\'t be used now, so a run copies nothing: '),
	zfsmStartsWith($save($work.'/srv/other', 'box', 'versions', $id), 'Nothing was saved: '), $stored()[0][3]), 'an edit with box off: '.$off);
putenv('ZFSM_TEST_SSH_FAIL');
unlink($down);
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $above ext4 rw 0 0\n/dev/sdb1 $onUsb ext4 rw 0 0\n");
same(array($saved($disk, 'dated versions').'; it keeps all versions', 0), array($save($disk, 'box', 'versions', $id), $ran()), 'and with it back: '.$told);
// A mirror where dated versions are, there as here: refused, in the one login, as an edit, as a new one and as Settings'; its runs would copy none of it.
$record = file_get_contents(zfsmScheduleFile());
$holds = function($place, $why = 'holds dated versions, which a mirror could remove: pick Dated versions, or another Folder') { return "Nothing was saved: $place on server box $why"; };
$saveEvery = function() use ($disk, $cfg) { $every = zfsmScheduleFoldersSave($disk, 'days', '03:00', '1', 'mirror', 0, $cfg, 10, array(), 'box'); return $every['saved'] ? $every['said'] : $every['why']; };
same(array($holds($copy), array(1, 1, array()), $record), array($save($disk, 'box', 'mirror', $id), $logins(), file_get_contents(zfsmScheduleFile())), 'an edit to a mirror over its dated versions');
file_put_contents(zfsmScheduleFile(), '[]');
same(array($holds($copy), $holds($copy), array()), array($save($disk, 'box'), $saveEvery(), $stored()), 'a new mirror over them, and Settings\'');
// Those of a dataset below, in its own place; one its dataset has too is a folder of its files.
mkdir($work.'/srv/below/tank_app/kid/2026-01-02_0300.part', 0755, true);
same($holds($work.'/srv/below/tank_app/kid'), $save($work.'/srv/below', 'box'), 'over a stopped version of the dataset below');
mkdir($live.'/kid/2026-01-02_0300.part');
same($saved($work.'/srv/below'), $save($work.'/srv/below', 'box'), 'over a folder so named that the dataset has');
rmdir($live.'/kid/2026-01-02_0300.part');
file_put_contents(zfsmScheduleFile(), '[]');
// A place that can't be read may hold some.
$tool('hostbin/ls', "exit 2\n");
same($holds($copy, 'could not be read, so it may hold dated versions a mirror could remove'), $save($disk, 'box'), 'over a place that can\'t be read');
unlink($work.'/hostbin/ls');
putenv('ZFSM_TEST_HOST_DROP_AT=echo read; i=0; for p in');
same(true, zfsmStartsWith($dropped = $save($disk, 'box'), 'Nothing was saved: whether dated versions are in the folder could not be read: The connection to box dropped'), 'a connection that drops as that is asked: '.$dropped);
putenv('ZFSM_TEST_HOST_DROP_AT');
unlink($down);
// A dataset's own dated versions there are not in the way of the mirror of the others, which leaves it out.
same(array(true, true), array(zfsmStartsWith($save($disk, 'box', 'versions'), 'Saved: '), zfsmStartsWith($everySaid = $saveEvery(), 'Saved: a mirror')), 'Settings\' mirror beside a dataset\'s own dated versions: '.$everySaid);
// Two whose copies would go into one folder: neither is copied, so nothing is refused; one left out there, the other is.
file_put_contents(zfsmScheduleFile(), '[]');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/a_b\tfilesystem", "tank_a\tfilesystem", "tank_a/b\tfilesystem"));
$pool('props', array("tank\tmountpoint\t$root/mnt/tank", "tank_a\tmountpoint\t$root/mnt/tank_a"));
file_put_contents($root.'/proc/self/mounts', $here."tank/a_b $root/mnt/tank/a_b zfs rw 0 0\ntank_a/b $root/mnt/tank_a/b zfs rw 0 0\n");
mkdir(($clash = $work.'/srv/clash').'/tank_a_b/2026-01-02_0300', 0755, true);
$clashing = function() use ($clash, $cfg) { $every = zfsmScheduleFoldersSave($clash, 'days', '03:00', '1', 'mirror', 0, $cfg, 10, array(), 'box'); return $every['saved'] ? 'Saved' : $every['why']; };
same(array('Saved', true, $holds($clash.'/tank_a_b')), array($clashing(), zfsmScheduleFolderLeaveOut('tank_a/b', $clash, $cfg, 'box')['saved'], $clashing()), 'Settings\' mirror once Leave Out ends a clash of names');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem"));
$pool('props', array("tank\tmountpoint\t$root/mnt/tank"));
file_put_contents($root.'/proc/self/mounts', $here);
// Past one ask's places: each answer goes with its own.
$far = zfsmFolderHostOpen($job);
$places = array_map(function($i) use ($work) { return $work.'/srv/none'.$i; }, range(0, 249));
$places[3] = $places[203] = $copy;
$dated = zfsmFolderHostDatedAt($far, $places);
zfsmReplicaDisconnect($far);
same(array(250, array(3, 203), $dated[3]), array(count($dated), array_keys(array_filter($dated)), $dated[203]), 'the places of more datasets than one ask takes');
file_put_contents(zfsmScheduleFile(), $record);
// Saved with box off, it is not known what is there: said, and its run refuses.
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: Connection refused');
$off = $save($disk, 'box', 'mirror', $id);
putenv('ZFSM_TEST_SSH_FAIL');
unlink($down);
$held = '. Where dated versions are still there, a run makes no mirror: remove them there, or pick Dated versions';
same(array(true, $held, 1), array(zfsmStartsWith($off, $saved($disk).'. The folder on box can\'t be used now'), substr($off, -strlen($held)), $ran()), 'an edit to a mirror with box off: '.$off.' '.$told);
file_put_contents(zfsmScheduleFile(), $record);
// Nor with its disk not mounted there: what is at that path then is on the disk above.
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $above ext4 rw 0 0\n");
same($saved($disk).$uncovered.$held, $save($disk, 'box', 'mirror', $id), 'an edit to a mirror with its disk gone');
file_put_contents(zfsmScheduleFile(), $record);
file_put_contents($work.'/box.mounts', $there);
// Moved here, it is a copy here, with nothing left of box's.
mkdir($root.'/mnt/disk1/b', 0755, true);
file_put_contents($root.'/proc/self/mounts', $here.'/dev/md1p1 '.realpath($root)."/mnt/disk1 xfs rw 0 0\n");
same(array(true, array(array('tank/app', '', '/mnt/disk1/b', null)), array()), array(zfsmStartsWith($save('/mnt/disk1/b', '', 'mirror', $id), 'Saved: a mirror'), $stored(), $log('ssh.log')), 'an edit moves it here');
file_put_contents($root.'/proc/self/mounts', $here);
// Settings' too, and with no sudo there, whose the files will be.
file_put_contents(zfsmScheduleFile(), '[]');
mkdir($bare = $work.'/srv/bare');
putenv('ZFSM_TEST_HOST_SUDO=rsync');
file_put_contents($work.'/box.mounts', $there."/dev/sdb1 $onUsb ext4 rw 0 0\n");
$every = zfsmScheduleFoldersSave($bare, 'days', '03:00', '1', 'mirror', 0, $cfg, 10, array(), 'box');
same(array(true, true, array(array('', 'box', $bare, $work.'/srv'))), array($every['saved'],
	strpos($every['said'], '. It copies as backup without sudo (sudo -n sh said: sudo: a password is required): the files there will belong to backup') !== false, $stored()), 'Copy Every Dataset to a Folder: '.$every['said']);
file_put_contents($work.'/box.mounts', $there."/dev/sdc1 $above ext4 rw 0 0\n");
$every = zfsmScheduleFoldersSave($bare, 'days', '03:00', '1', 'mirror', 0, $cfg, 10, array(), 'box');
same(true, substr($every['said'], -strlen($uncovered)) === $uncovered, 'saved again with its disk gone: '.$every['said']);
// A folder its login there may not write in: Save says so, as its runs do.
$tool('hostbin/sh', "[ \"\$(/usr/bin/id -u)\" = 0 ] || exec /bin/sh \"\$@\"\nexec setpriv --reuid=65534 --regid=65534 --clear-groups /bin/sh \"\$@\"\n");
$kept = $work.'/srv/kept';
mkdir($kept, 0755);
$unwritten = '. backup can\'t write in the folder now: no run can make a dataset\'s folder there until it can';
$ownRun = function() use ($cfg) { $told = ''; return array(zfsmScheduleRun(array_values(zfsmScheduleRead()['valid'])[0]['id'], $cfg, time(), 0, function($title, $text) use (&$told) { $told .= $text; }), $told); };
file_put_contents(zfsmScheduleFile(), '[]');
$said = $save($kept, 'box');
same(true, zfsmStartsWith($said, 'Saved: ') && substr($said, -strlen($unwritten)) === $unwritten, 'a folder its login may not write in: '.$said);
list($code, $told) = $ownRun();
same(array(1, true), array($code, strpos($told, ' could not be made: Permission denied') !== false), 'its run: '.$told);
// Through sudo it is root that can't.
putenv('ZFSM_TEST_HOST_SUDO');
touch($work.'/sudo.log') && chmod($work.'/sudo.log', 0666);
file_put_contents(zfsmScheduleFile(), '[]');
$said = $save($kept, 'box');
same(true, strpos($said, '. root can\'t write in the folder now: ') !== false, 'a folder root can\'t write in: '.$said);
putenv('ZFSM_TEST_HOST_SUDO=rsync');
chmod($kept, 0777);
file_put_contents(zfsmScheduleFile(), '[]');
$said = $save($kept, 'box');
list($code, $told) = $ownRun();
same(array(false, 0), array(strpos($said, 't write'), $code), 'and one it may: '.$said.' '.$told);
unlink($work.'/hostbin/sh');
file_put_contents(zfsmScheduleFile(), '[]');
putenv('ZFSM_TEST_HOST_SUDO');
file_put_contents($work.'/box.mounts', $there);
// Refused, each with why, and nothing saved.
$before = file_get_contents(zfsmScheduleFile());
$none = 'Nothing was saved: ';
same($none.'the folder is not there, or its login there may not open it: is the disk or pool it is on mounted? Folder: '.$work.'/srv/gone', $save($work.'/srv/gone', 'box'), 'a folder that is not there');
same($none.'under Folder, give its full path on box, such as /srv/backup', $save('backup', 'box'), 'no full path');
same(true, zfsmStartsWith($save($disk, 'gone'), $none) && $log('ssh.log') === array(), 'a host that is not set up');
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: Connection refused');
same(true, zfsmStartsWith($save($disk, 'box'), $none) && zfsmStartsWith(zfsmScheduleFoldersSave($disk, 'days', '03:00', '1', 'mirror', 0, $cfg, 10, array(), 'box')['why'], $none), 'a host that is off');
putenv('ZFSM_TEST_SSH_FAIL');
unlink($down);
$tool('hostbin/cat', "[ \"\$1\" = /proc/self/mounts ] && sleep 20\nexec /bin/cat \"\$@\"\n");
@unlink($work.'/ssh.log');
same(array(array(null, 'no answer from box in time (ssh timed out)'), array(1, 1, array())),
	array(zfsmWithDeadline(2, function() use ($job) { return zfsmFolderHostSaved($job, array(), array()); }), $logins()), 'a host that hangs, its connection ended');
same($before, file_get_contents(zfsmScheduleFile()), 'nothing was saved by any of them');
unlink($work.'/hostbin/cat');
// Servers to pick for a folder copy are the hosts alone, the saved one kept: a server with ZFS Master NG takes none.
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), 'it has the server nas');
$offered = function() use ($cfg) { return array_slice(zfsmScheduleDialogPreview('tank/app', $cfg)['folders'], 2); };
same(array('servers' => array('box', 'six'), 'hosts' => array('box', 'six')), $offered(), 'the dialog\'s');
same('<option value="box" data-host>box</option><option value="six" data-host>six</option><option value="gone" selected>gone</option>', zfsmReplicaServerOptions('gone', array('hosts')), 'Settings\'');
file_put_contents(zfsmReplicaSshDir().'/remotes.json', '{');
same(array('servers' => array('box', 'six'), 'hosts' => array('box', 'six')), $offered(), 'whatever is wrong with the list of servers');
file_put_contents(zfsmReplicaSshDir().'/hosts.json', '{');
same(array('servers' => array(), 'hosts' => array(), 'servers_error' => zfsmReplicaRemotesUnreadable('hosts')), $offered(), 'a list of hosts that can\'t be read');
echo "folder host tests passed\n";
