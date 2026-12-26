<?php
// Folder copies' dated versions (include/ZFSMFolderVersions.php) through the real run, rsync and mounts, as folder_copy_test.php runs a mirror.
// Runs inside the private mount namespace of run_http_inventory_tests.sh, /proc/self/mounts faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/tmp');

// 'zfsm_on' runs at an op of a dataset, as Unraid's nchan gets it.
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

$work = sys_get_temp_dir().'/zfsm-versions-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) {
	exec('grep -o '.escapeshellarg(' '.$work.'/[^ ]*').' /proc/self/mounts | sort -r | xargs -r -n1 umount 2>/dev/null');
	exec('rm -rf --one-file-system '.escapeshellarg($work));
});
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_SNAPDIR=1');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
foreach (array('boot/config/plugins/zfs.master', 'proc/self', 'mnt/disk1/backup', 'mnt/disk2/b') as $folder) mkdir($root.'/'.$folder, 0755, true);
$real = realpath($root);
$live = $work.'/mnt/tank/app';
$mounts = "/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\n/dev/md2p1 $real/mnt/disk2 xfs rw 0 0\ntmpfs $real/mnt tmpfs rw 0 0\nrootfs / rootfs rw 0 0\n"
	."tank/app $live zfs rw 0 0\ntank/app/kid $live/kid zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);
foreach (array($live, $live.'/kid') as $path) {
	if (!is_dir($path)) mkdir($path, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($path), $out, $status);
	same(0, $status, 'the test mounts a tmpfs at '.$path);
}
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem"));
$pool('props', array("tank\tmountpoint\t$work/mnt/tank"));
$pool('marks', array());
$pool('holds', array());
mkdir($live.'/sub');
file_put_contents($live.'/a.txt', 'A');
file_put_contents($live.'/sub/b.txt', 'B');
file_put_contents($live.'/kid/k.txt', 'K');

$cfg = array('snap_prefix' => '', 'snap_pattern' => 'YmdHi', 'snap_utc' => 1);
$job = array('id' => '0f0f0f0f', 'dataset' => 'tank/app', 'dest' => '/mnt/disk1/backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0,
	'days' => range(0, 6), 'keep' => 0, 'folder' => 'versions');
$told = array();
// A run's notification (zfsmScheduleRunNotice): its short text, its lines.
$notice = null;
$run = function($now, $change = array(), $more = array()) use ($job, $cfg, &$told, &$notice) {
	file_put_contents(zfsmScheduleFile(), json_encode(array_merge(array($change + $job), $more)));
	$told = array();
	return zfsmScheduleRun($job['id'], $cfg, $now, 0, function($title, $text, $type, $news = false, $say = null) use (&$told, &$notice) { $told[] = $title.' '.$type.': '.$text; $notice = $say; });
};
$top = $real.'/mnt/disk1/backup/tank_app';
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };
$in = function() use ($top) { $names = scandir($top); return array_values(array_diff($names, array('.', '..'))); };
$head = 'ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied';
$t = array(1 => mktime(3, 0, 0, 1, 5, 2026));
foreach (range(2, 15) as $n) $t[$n] = $t[1] + 3600 * ($n - 1);
$name = function($n) use ($t) { return date('Y-m-d_Hi', $t[$n]); };

// The record: dated versions keep as Snapshots to keep; a mirror keeps none. Its row in Settings says which, and what it keeps.
same(array(true, true, false, false, false), array_map('zfsmScheduleValid', array($job, array('keep' => '7d 4w') + $job, array('keep' => 'x') + $job, array('keep' => -1) + $job,
	array('every' => 'none') + $job)), 'which records are dated versions');
same(array(array('Dated versions', 'keeps all'), array('Dated versions', 'keeps the newest 2'), array('Mirror')),
	array(zfsmScheduleCells($job)[4], zfsmScheduleCells(array('keep' => 2) + $job)[4], zfsmScheduleCells(array('folder' => 'mirror') + $job)[4]), 'its row says what it keeps');

// The first run: a version named by when it started, the datasets below inside it, no .part left.
same(array(0, array($head.'.')), array($run($t[1]), $told), 'the first run');
same(array(array($name(1)), 'A', 'B', 'K'), array($in(), $read($top.'/'.$name(1).'/a.txt'), $read($top.'/'.$name(1).'/sub/b.txt'), $read($top.'/'.$name(1).'/kid/k.txt')),
	'a version holds the dataset and those below');
// The next: a version of its own; an unchanged file, in the dataset or one below, is the version before's; the one before stays as it was.
unlink($live.'/a.txt');
file_put_contents($live.'/c.txt', 'C');
same(array(0, array($head.'.')), array($run($t[2]), $told), 'the next run');
$inode = function($n, $path) use ($top, $name) { return fileinode($top.'/'.$name($n).'/'.$path); };
same(array(array($name(1), $name(2)), 'A', null, 'C', true, true), array($in(), $read($top.'/'.$name(1).'/a.txt'), $read($top.'/'.$name(2).'/a.txt'), $read($top.'/'.$name(2).'/c.txt'),
	$inode(1, 'sub/b.txt') === $inode(2, 'sub/b.txt'), $inode(1, 'kid/k.txt') === $inode(2, 'kid/k.txt')), 'each version as the dataset was; unchanged files shared');
// Two runs in one minute: the second makes none, and that is no problem.
same(array(0, array('ZFS Folder Copies skipped: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. tank/app made no new version: one of '.$name(2).' is there already.'), array($name(1), $name(2))),
	array($run($t[2]), $told, $in()), 'a second run in one minute');
same(array('Folder copies of tank/app and below: 0 of 2 datasets copied. Skipped: tank/app and 1 more', array('tank/app made no new version: one of '.$name(2).' is there already')), $notice, 'and its notification');

// A run the array's stop ends leaves its version .part; the next carries it on under its own name. One below new since the version
// before has nothing there to share.
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() { $GLOBALS['zfsm_stopping'] = true; });
same(array(0, array('ZFS Folder Copies skipped: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. Version '.$name(3).' of tank/app is not complete: the next run carries it on. '
	.'tank/app/kid and the datasets after it were not copied: the array is stopping.'), array($name(1), $name(2), $name(3).'.part')), array($run($t[3]), $told, $in()), 'a run stopped');
$GLOBALS['zfsm_on'] = array();
$GLOBALS['zfsm_stopping'] = false;
exec('rm -rf '.escapeshellarg($top.'/'.$name(2).'/kid'));
same(array(0, array($head.'.'), array($name(1), $name(2), $name(4)), 'K'), array($run($t[4]), $told, $in(), $read($top.'/'.$name(4).'/kid/k.txt')), 'carried on');
// A version that can't be named stays .part for the next run; a stopped run's .part that can't be carried on stops this one.
file_put_contents($top.'/'.$name(5), 'F');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Version '.$name(5).' of tank/app could not be named: the next run carries it on.')),
	array($run($t[5]), $told), 'a version that can\'t be named');
same(array('Folder copies of tank/app and below: 2 of 2 datasets copied. Dated versions with a problem: tank/app', array('Version '.$name(5).' of tank/app could not be named: the next run carries it on')), $notice, 'and its notification');
unlink($top.'/'.$name(5));
mkdir($top.'/'.$name(6).'.part/x', 0755, true);
mkdir($top.'/2099-01-01_0000.part');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. tank/app and below were not copied: the version a stopped run left could not be carried on.')),
	array($run($t[6]), $told), 'a stopped run\'s version that can\'t be carried on');
same(array('Folder copies of tank/app and below: 0 of 2 datasets copied. Not copied: tank/app and 1 more',
	array('tank/app and below were not copied: the version a stopped run left could not be carried on')), $notice, 'and its notification');
exec('rm -rf '.escapeshellarg($top.'/'.$name(6).'.part').' '.escapeshellarg($top.'/2099-01-01_0000.part'));
same(array(0, array($head.'.'), array($name(1), $name(2), $name(4), $name(7))), array($run($t[7]), $told, $in()), 'and the one that couldn\'t be named is carried on');
// rsync's 23 or 24 (some file did not land) leaves the version .part for the next run, as a stop does: Versions to keep removes no
// older copy of a file it lacks.
mkdir($work.'/shim');
file_put_contents($work.'/shim/rsync', "#!/bin/sh\n".escapeshellarg(exec('command -v rsync'))." \"\$@\"\necho 'rsync: [sender] send_files failed to open \"x\": Permission denied (13)' >&2\nexit 23\n");
chmod($work.'/shim/rsync', 0755);
$path = getenv('PATH');
putenv('PATH='.$work.'/shim:'.$path);
$part = array(date('Y-m-d_Hi', $t[7] + 60), date('Y-m-d_Hi', $t[7] + 120));
$some = ' was copied, but not every file: rsync: [sender] send_files failed to open ?x?: Permission denied (13)';
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Version '.$part[0].' of tank/app is not complete: the next run carries it on. '
	.'tank/app'.$some.'; tank/app/kid'.$some.'.'), array($name(1), $name(2), $name(4), $name(7), $part[0].'.part')), array($run($t[7] + 60, array('keep' => 1)), $told, $in()),
	'a run rsync copied only some files of');
putenv('PATH='.$path);
same(array(0, array($head.'.'), array($name(1), $name(2), $name(4), $name(7), $part[1]), 'K'), array($run($t[7] + 120), $told, $in(), $read($top.'/'.$part[1].'/kid/k.txt')), 'carried on');
exec('rm -rf '.escapeshellarg($top.'/'.$part[1]));

// Versions to keep: the newest it keeps stay, oldest go first, at most 10 a run, none once the array stops; what is not a version
// stays, a link named as one too.
$old = array_map(function($n) { return sprintf('2025-01-%02d_0000', $n); }, range(1, 12));
foreach ($old as $version) mkdir($top.'/'.$version.'/x', 0755, true);
mkdir($work.'/outside');
file_put_contents($work.'/outside/o.txt', 'O');
symlink($work.'/outside', $top.'/2024-01-01_0000');
file_put_contents($top.'/notes.txt', 'N');
same(array(0, array($head.'. Versions to keep removed 10 version(s) of tank/app; 5 more at the next runs.')), array($run($t[8], array('keep' => 2)), $told), 'Versions to keep');
same(array_merge(array('2024-01-01_0000'), array_slice($old, 10), array($name(1), $name(2), $name(4), $name(7), $name(8), 'notes.txt')), $in(), 'the oldest 10 gone');
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app/kid' => function() { $GLOBALS['zfsm_stopping'] = true; });
same(array(0, array('ZFS Folder Copies skipped: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Versions to keep removes 6 more at the next runs.')), array($run($t[9], array('keep' => 2)), $told), 'none once the array stops');
$GLOBALS['zfsm_on'] = array();
$GLOBALS['zfsm_stopping'] = false;
same(array(0, array($head.'. Versions to keep removed 7 version(s) of tank/app.')), array($run($t[10], array('keep' => 2)), $told), 'the rest at the next run');
same(array(array('2024-01-01_0000', $name(9), $name(10), 'notes.txt'), 'O'), array($in(), $read($work.'/outside/o.txt')), 'the newest 2 stay, and what is no version');
// A place of a dataset below with its own copy there is no version, whatever its name.
same(array($name(9)), zfsmFolderVersions($top, array($name(10))), 'a place below');
// Its periods go by the time in each name: 2d keeps the newest of each of the last two days.
$days = $work.'/days';
foreach (array('2025-01-01_0000', '2025-01-01_1200', '2025-01-02_0000') as $version) mkdir($days.'/'.$version, 0755, true);
same(array(array('Versions to keep removed 1 version(s) of tank/x', array()), array('2025-01-01_1200', '2025-01-02_0000')),
	array(zfsmFolderVersionsPrune('tank/x', $days, '2d', array(), array()), array_values(array_diff(scandir($days), array('.', '..')))), 'periods by the time in each name');
// Each top's failed versions are one of the three problems the log's line has room for; the notification has a line for each version.
$ran = array('todo' => array('a', 'b'), 'done' => array('a', 'b'), 'wrong' => array(), 'held' => array(), 'none' => array(), 'odd' => array('a', 'b'), 'left' => array());
same(array('Folder copies of tank/app and below: 2 of 2 dataset(s) copied. c; a1; a2; b1; b2',
	array('Folder copies of tank/app and below: 2 of 2 datasets copied. Dated versions with a problem: a and 1 more', array('c', 'a1', 'a2', 'b1', 'b2'))),
	zfsmFolderMadeSaid($job, $ran, '', '', array(), array(array('c'), array(array('a1', 'a2'), array('b1', 'b2'))), ''), 'two tops with two failed versions each');
// Versions rm can't remove (a mount inside, here one the kernel's table does not list yet) stay, each named; the others still go.
$stuck = array('2025-02-01_0000', '2025-02-02_0000');
foreach ($stuck as $version) {
	mkdir($top.'/'.$version.'/x', 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($top.'/'.$version.'/x'));
}
// rm's own words differ by coreutils (Unraid 6.9.2's 8.32: Device or resource busy), and the longer ones are cut at 500 characters.
$rc = $run($t[11], array('keep' => 2));
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/app; 2 more at the next runs. '
	.'Version 2025-02-01_0000 of tank/app was not removed: rm: \''.$top.'/2025-02-01_0000/x\'; Version 2025-02-02_0000 of tank/app was not removed: rm: \''.$top.'/2025-02-02_0000/x\'.'),
	array_merge(array('2024-01-01_0000'), $stuck, array($name(10), $name(11), 'notes.txt'))),
	array($rc, preg_replace('/rm: [^;]*?(\'\/[^\']*\')[^;]*?(?=; |\.$)/', 'rm: $1', str_replace(' [...]', '.', $told)), $in()), 'versions rm can\'t remove');
same(array('Folder copies of tank/app and below: 2 of 2 datasets copied. Dated versions with a problem: tank/app',
	array('Version 2025-02-01_0000 of tank/app was not removed', 'Version 2025-02-02_0000 of tank/app was not removed', 'Versions to keep removed 1 version(s) of tank/app; 2 more at the next runs')),
	array($notice[0], preg_replace('/: rm: .*/', '', $notice[1])), 'and its notification: a line for each');
foreach ($stuck as $version) exec('umount '.escapeshellarg($top.'/'.$version.'/x').' && rm -rf '.escapeshellarg($top.'/'.$version));
// A version with another filesystem mounted at it or inside it stays whole, what is mounted there too: rm would empty one mounted at it.
$mounted = array('2025-03-01_0000', '2025-03-02_0000/x');
foreach ($mounted as $at) {
	mkdir($top.'/'.$at, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($top.'/'.$at));
	file_put_contents($top.'/'.$at.'/mine.txt', 'M');
	file_put_contents($root.'/proc/self/mounts', "pool/mine $top/$at zfs rw 0 0\n", FILE_APPEND);
}
file_put_contents($top.'/2025-03-02_0000/v.txt', 'V');
$why = ' of tank/app was not removed: another filesystem is mounted at or inside it: unmount that first';
$pruned = zfsmFolderVersionsPrune('tank/app', $top, '2', array(), array());
same(array(array('Version 2025-03-01_0000'.$why, 'Version 2025-03-02_0000'.$why), 'M', 'M', 'V'), array($pruned[1], $read($top.'/2025-03-01_0000/mine.txt'), $read($top.'/2025-03-02_0000/x/mine.txt'), $read($top.'/2025-03-02_0000/v.txt')),
	'versions with a filesystem mounted at or inside them');
foreach ($mounted as $at) exec('umount '.escapeshellarg($top.'/'.$at));
rename($root.'/proc/self/mounts', $root.'/proc/self/mounts.off');
same(array('what is mounted in it could not be read', true), array(zfsmFolderVersionRemove($top.'/2025-03-01_0000'), is_dir($top.'/2025-03-01_0000')), 'nor with the mounts unread');
file_put_contents($root.'/proc/self/mounts', $mounts);
// Behind a user share, one mounted on a pool below it reads as the share's own files.
$share = "shfs $real/mnt/user fuse.shfs rw 0 0\npool $real/mnt/pool zfs rw 0 0\npool/mine $real/mnt/pool/b/2025-03-01_0000 zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts.$share);
foreach (array('2025-03-01_0000', '2025-03-02_0000') as $version) mkdir($real.'/mnt/user/b/'.$version, 0755, true);
same(array('another filesystem is mounted at or inside it: unmount that first', '', array('2025-03-01_0000')), array(zfsmFolderVersionRemove($real.'/mnt/user/b/2025-03-01_0000'), zfsmFolderVersionRemove($real.'/mnt/user/b/2025-03-02_0000'),
	array_values(array_diff(scandir($real.'/mnt/user/b'), array('.', '..')))), 'nor behind a user share');
file_put_contents($root.'/proc/self/mounts', $mounts);
exec('rm -rf '.escapeshellarg($real.'/mnt/user').' '.escapeshellarg($top.'/2025-03-01_0000').' '.escapeshellarg($top.'/2025-03-02_0000'));

// Versions to keep never removes the newest copy of a dataset a run left out (not mounted: its key not loaded), nor of the top's own files.
$unmounted = function($line) use ($root, &$mounts) { file_put_contents($root.'/proc/self/mounts', str_replace($line."\n", '', $mounts)); };
$unmounted("tank/app/kid $live/kid zfs rw 0 0");
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Left out: tank/app/kid is not mounted. Versions to keep removed 1 version(s) of tank/app.'),
	array('2024-01-01_0000', $name(11), $name(13), 'notes.txt'), 'K'), array($run($t[13], array('keep' => 1)), $told, $in(), $read($top.'/'.$name(11).'/kid/k.txt')), 'one left out keeps its newest copy');
$unmounted("tank/app $live zfs rw 0 0");
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Left out: tank/app is not mounted. Versions to keep removed 1 version(s) of tank/app.'),
	array('2024-01-01_0000', $name(13), $name(14), 'notes.txt'), 'C', array('kid')),
	array($run($t[14], array('keep' => 1)), $told, $in(), $read($top.'/'.$name(13).'/c.txt'), array_values(array_diff(scandir($top.'/'.$name(14)), array('.', '..')))), 'and a top left out its own files');
file_put_contents($root.'/proc/self/mounts', $mounts);
// A version whose copy of one left out is there but can't be read may hold it, so it stays; read as nobody, as root reads any folder.
$held = sys_get_temp_dir().'/zfsm-held-'.getmypid();
mkdir($held.'/2025-01-01_0000/kid', 0755, true);
file_put_contents($held.'/2025-01-01_0000/kid/k.txt', 'K');
mkdir($held.'/2025-01-02_0000');
mkdir($held.'/2025-01-02_0000/kid', 0700);
$holding = 'posix_setgid(65534); posix_setuid(65534); require $argv[1]; echo json_encode(array_keys(zfsmFolderVersionsHolding($argv[2], array("2025-01-02_0000", "2025-01-01_0000"), '
	.'array("kid" => array()))));';
exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($holding).' '.escapeshellarg(__DIR__.'/../zfs.master/include/ZFSMFolderVersions.php').' '.escapeshellarg($held), $kept, $code);
exec('rm -rf '.escapeshellarg($held));
same(array(0, array('["2025-01-02_0000"]')), array($code, $kept), 'a copy of one left out that can\'t be read: that version held');
// A place a mirror can't read may hold a version, so it is refused; one not there yet holds none.
$unread = sys_get_temp_dir().'/zfsm-unread-'.getmypid();
mkdir($unread.'/place', 0700, true);
chmod($unread, 0755);
$mirror_held = 'posix_setgid(65534); posix_setuid(65534); require $argv[1]; echo json_encode(array(zfsmFolderMirrorHeld($argv[2]."/place", $argv[2]."/live"), '
	.'zfsmFolderMirrorHeld($argv[2]."/none", $argv[2]."/live")));';
exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($mirror_held).' '.escapeshellarg(__DIR__.'/../zfs.master/include/ZFSMFolderVersions.php').' '.escapeshellarg($unread), $refused, $code);
exec('rm -rf '.escapeshellarg($unread));
same(array(0, array('["could not be read, so it may hold dated versions a mirror could remove",""]')), array($code, $refused), 'a place a mirror can\'t read, and one not there');
// One below no longer copied by choice (a None for it) is not left out by the run: its versions go as Keep says.
$none = array('id' => '1e1e1e1e', 'dataset' => 'tank/app/kid', 'every' => 'none', 'folder' => 'none', 'keep' => 0) + $job;
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Versions to keep removed 2 version(s) of tank/app.'),
	array('2024-01-01_0000', $name(15), 'notes.txt')), array($run($t[15], array('keep' => 1), array($none)), $told, $in()), 'one below by choice not copied');

// A mirror copies none of a dataset into a folder holding a dated version the dataset does not have, such as the script's (Q3); its own
// dated folders are mirrored, and one it no longer has stays until it goes from the copy too.
$refused = array('ZFS Folder Copies warning: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. tank/app and below were not copied: its folder holds dated versions, '
	.'which a mirror could remove: pick Dated versions, or another Folder.');
same(array(1, $refused, array('2024-01-01_0000', $name(15), 'notes.txt')), array($run($t[12], array('folder' => 'mirror')), $told, $in()), 'a mirror into dated versions');
// A mirror's files left beside the versions (Mirror, then Dated versions) are no leave to remove them.
file_put_contents($top.'/c.txt', 'C');
same(array(1, $refused, array('2024-01-01_0000', $name(15), 'c.txt', 'notes.txt')), array($run($t[12], array('folder' => 'mirror')), $told, $in()), 'and with a mirror\'s files there');
unlink($top.'/c.txt');
// With tank/app not mounted, its datasets below go into their places all the same: a mirror of each removes nothing beside it.
$unmounted("tank/app $live zfs rw 0 0");
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Left out: tank/app is not mounted.'),
	array('2024-01-01_0000', $name(15), 'kid', 'notes.txt'), 'K'), array($run($t[12], array('folder' => 'mirror')), $told, $in(), $read($top.'/kid/k.txt')), 'a top not mounted');
file_put_contents($root.'/proc/self/mounts', $mounts);
same(array(1, $refused, array('2024-01-01_0000', $name(15), 'kid', 'notes.txt')), array($run($t[12], array('folder' => 'mirror')), $told, $in()), 'and then mounted');
mkdir($live.'/2026-02-02_0000');
$mirror = array('folder' => 'mirror', 'dest' => '/mnt/disk2/b');
same(array(0, 0, true), array($run($t[12], $mirror), $run($t[12], $mirror), is_dir($real.'/mnt/disk2/b/tank_app/2026-02-02_0000')), 'a mirror of a dataset holding one');
rmdir($live.'/2026-02-02_0000');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. tank/app and below were not copied: its folder holds dated versions, '
	.'which a mirror could remove: pick Dated versions, or another Folder.'), true), array($run($t[12], $mirror), $told, is_dir($real.'/mnt/disk2/b/tank_app/2026-02-02_0000')),
	'and of one removed from the dataset since');
// The place of one below holding a dated version it lacks, such as its own Dated versions copy left when moved: it and below not copied.
rmdir($real.'/mnt/disk2/b/tank_app/2026-02-02_0000');
mkdir($real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000.part');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. tank/app/kid and below were not copied: its folder holds dated '
	.'versions, which a mirror could remove: pick Dated versions, or another Folder.'), true), array($run($t[12], $mirror), $told, is_dir($real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000.part')),
	'a mirror into the place of one below holding a version a run did not complete');
rename($real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000.part', $real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. tank/app/kid and below were not copied: its folder holds dated '
	.'versions, which a mirror could remove: pick Dated versions, or another Folder.'), true), array($run($t[12], $mirror), $told, is_dir($real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000')),
	'a mirror into the place of one below holding dated versions');
mkdir($live.'/kid/2025-05-05_0000');
same(array(0, true), array($run($t[12], $mirror), is_dir($real.'/mnt/disk2/b/tank_app/kid/2025-05-05_0000')), 'and once that dataset holds it too');
rmdir($live.'/kid/2025-05-05_0000');

// A place a run makes to hold one below is no copy: with tank/app/kid left out and its tank/app/kid/grand copied, kid's last copy stays.
$grand = $live.'/kid/grand';
mkdir($grand);
exec('mount -t tmpfs tmpfs '.escapeshellarg($grand));
file_put_contents($grand.'/g.txt', 'G');
$mounts .= "tank/app/kid/grand $grand zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);
$datasets = array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/kid/grand\tfilesystem");
$pool('datasets', $datasets);
mkdir($real.'/mnt/disk2/c');
$c = array('dest' => '/mnt/disk2/c');
$at = function($path) use ($real) { return $real.'/mnt/disk2/c/tank_app/'.$path; };
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 3 of 3 dataset(s) copied.')), array($run($t[1], $c), $told), 'with one more below');
$unmounted("tank/app/kid $live/kid zfs rw 0 0");
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Left out: tank/app/kid is not mounted.'), array($name(1), $name(2)), 'K', 'G'),
	array($run($t[2], array('keep' => 1) + $c), $told, array_values(array_diff(scandir($at('')), array('.', '..'))), $read($at($name(1).'/kid/k.txt')), $read($at($name(2).'/kid/grand/g.txt'))),
	'a place made for one below is no copy');
file_put_contents($root.'/proc/self/mounts', $mounts);
// Those below one a mirror refuses are not copied either, as it says (its copy above still holds kid's 2025-05-05_0000).
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 3 dataset(s) copied. tank/app/kid and below were not copied: its folder holds dated '
	.'versions, which a mirror could remove: pick Dated versions, or another Folder.'), false), array($run($t[12], $mirror), $told, is_dir($real.'/mnt/disk2/b/tank_app/kid/grand')),
	'and those below it');

// A mirror of a dataset with one below named like a version: that place is its own, no version.
$days = $work.'/mnt/tank/days';
$day = '2025-01-01_0000';
foreach (array($days, $days.'/'.$day) as $path) {
	if (!is_dir($path)) mkdir($path, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($path));
}
file_put_contents($days.'/'.$day.'/f.txt', 'F');
$mounts .= "tank/days $days zfs rw 0 0\ntank/days/$day $days/$day zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);
$pool('datasets', array_merge($datasets, array("tank/days\tfilesystem", "tank/days/$day\tfilesystem")));
mkdir($real.'/mnt/disk2/d');
$d = array('dataset' => 'tank/days', 'dest' => '/mnt/disk2/d', 'folder' => 'mirror');
$ok = array('ZFS Folder Copies normal: Folder copies of tank/days and below: 2 of 2 dataset(s) copied.');
same(array(0, $ok, 0, $ok, 'F'), array($run($t[3], $d), $told, $run($t[4], $d), $told, $read($real.'/mnt/disk2/d/tank_days/'.$day.'/f.txt')), 'a mirror with one below named like a version');

// Dated versions at a place the dataset no longer has, such as one below it renamed or destroyed: a mirror keeps them, and says so each run. Where
// the dataset's own folder there still holds a dated version, one gone from it was removed there, so it goes; all else there goes too.
$gone = $work.'/mnt/tank/gone';
mkdir($gone, 0755, true);
exec('mount -t tmpfs tmpfs '.escapeshellarg($gone));
$mounts .= "tank/gone $gone zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);
$pool('datasets', array("tank\tfilesystem", "tank/gone\tfilesystem"));
$e = $real.'/mnt/disk2/e/tank_gone';
$put = function($files) { foreach ($files as $file) { if (!is_dir(dirname($file))) mkdir(dirname($file), 0755, true); file_put_contents($file, 'V'); } };
list($first, $second, $third, $jobs) = array('2026-01-01_0300', '2026-01-02_0300', '2026-01-03_0300', "jobs [1] \xc3\xa9");
$put(array("$gone/x/x.txt", "$gone/plain/p.txt", "$gone/$jobs/$second/j.txt", "$gone/$jobs/$third/j.txt", "$gone/late/$third.part/l.txt"));
mkdir($gone.'/empty');
$put(array("$e/kid/$first/sub/k.txt", "$e/kid/$second.part/k.txt", "$e/kid/loose.txt", "$e/x/kid/$first/k.txt", "$e/empty/$first/k.txt", "$e/plain/$first/k.txt",
	"$e/$jobs/$first/j.txt", "$e/$jobs/$first.part/j.txt", "$e/$jobs/$first/in/$first/j.txt", "$e/$jobs/$second/j.txt", "$e/late/$first/l.txt", "$e/of (x)/y/$first/k.txt", "$e/old/o.txt"));
$files = function() use ($e) { exec('cd '.escapeshellarg($e).' && find . -type f -print0', $out); $files = explode("\0", rtrim(implode("\n", $out), "\0")); sort($files, SORT_STRING); return $files; };
$g = array('dataset' => 'tank/gone', 'dest' => '/mnt/disk2/e', 'folder' => 'mirror');
$after = array("./empty/$first/k.txt", "./$jobs/$second/j.txt", "./$jobs/$third/j.txt", "./kid/$first/sub/k.txt", "./kid/$second.part/k.txt", "./late/$third.part/l.txt", "./of (x)/y/$first/k.txt", "./plain/$first/k.txt", './plain/p.txt', "./x/kid/$first/k.txt", './x/x.txt');
$stay = array('ZFS Folder Copies normal: Folder copies of tank/gone and below: 1 of 1 dataset(s) copied. Dated versions kept for you to remove in or below the folder(s) of '
	.'tank/gone; tank/gone/empty; tank/gone/kid; and 2 more.');
// With the snapshot's folders not read through, all of them stay.
mkdir($work.'/unread');
file_put_contents($work.'/unread/find', "#!/bin/sh\n".escapeshellarg(exec('command -v find'))." \"\$@\"\nexit 1\n");
chmod($work.'/unread/find', 0755);
$path = getenv('PATH');
putenv('PATH='.$work.'/unread:'.$path);
$run($t[4], $g);
same(array(true, true, true), array(is_dir("$e/$jobs/$first"), is_dir("$e/$jobs/$first.part"), is_dir("$e/late/$first")), 'a snapshot not read through');
// Those removed from the dataset go though some other file does not land.
putenv('PATH='.$work.'/shim:'.$path);
$rc = $run($t[4] + 60, $g);
putenv('PATH='.$path);
same(array(1, 1, $after), array($rc, count(preg_grep('/Dated versions kept .* was copied, but not every file: /', $told)), $files()), 'a copy not whole');
same(array(0, $after, $stay, 0, $after, $stay), array($run($t[5], $g), $files(), $told, $run($t[6], $g), $files(), $told), 'a mirror keeps the dated versions of what is gone, and removes those removed from the dataset');
// PHP 7.4's escapeshellarg drops the \xc3\xa9 of $jobs.
$quoted = function(...$paths) { return " '".implode("' '", $paths)."'"; };
// What is mounted at or inside one removed from the dataset stays; the version goes once it is unmounted.
$mounted = array("$e/$jobs/$first", "$e/$jobs/$first.part/x");
foreach ($mounted as $at) {
	mkdir($at, 0755, true);
	exec('mount -t tmpfs tmpfs'.$quoted($at));
	file_put_contents($at.'/mine.txt', 'M');
}
$run($t[7], $g);
same(array('M', 'M'), array($read($mounted[0].'/mine.txt'), $read($mounted[1].'/mine.txt')), 'versions removed from the dataset with a filesystem mounted at or inside them');
foreach ($mounted as $at) exec('umount'.$quoted($at));
same(array(0, $after, $stay), array($run($t[8], $g), $files(), $told), 'gone at the next run');
// One the dataset has as a link now: its copy is that link, and stays.
exec('rm -rf'.$quoted("$gone/$jobs/$second"));
symlink('/elsewhere', "$gone/$jobs/$second");
same(array(0, $stay, true), array($run($t[9], $g), $told, is_link("$e/$jobs/$second")), 'a dated folder that is a link now');
$put(array("$gone/$first/t.txt", "$gone/$second.part/t.txt"));
// A folder that is a link now, to one with a version of the same name: rsync can't put the link over the versions, so the run names where they stay.
exec('rm -rf'.$quoted("$gone/$jobs", "$e/of (x)", "$e/empty", "$e/kid"));
$put(array("$work/other/$first/o.txt", "$gone/docs/$first/d.txt", "$gone/more/$first/m.txt", "$gone/more/$second/m.txt"));
$run($t[10], $g);
exec('rm -rf '.escapeshellarg("$gone/docs"));
symlink("$work/other", "$gone/docs");
exec('rm -rf '.escapeshellarg("$gone/more/$first"));
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/gone and below: 1 of 1 dataset(s) copied. Dated versions kept for you to remove in or below the folder(s) of tank/gone; tank/gone/docs; tank/gone/plain; and 1 more. '
	.'tank/gone was copied, but not every file: could not make way for new symlink: docs.'), true, false, true), array($run($t[11], $g), $told, is_file("$e/docs/$first/d.txt"), is_dir("$e/more/$first"), is_dir("$e/more/$second")),
	'a folder of versions that is a link now, and one removed from another folder');

// A disk with room for as many versions as the dataset holds and no more: the one removed from the dataset goes before the new one is copied.
mkdir($real.'/mnt/disk2/full');
exec('mount -t tmpfs -o size=3500k tmpfs '.escapeshellarg($real.'/mnt/disk2/full'));
exec('rm -rf '.escapeshellarg("$gone/docs").' '.escapeshellarg("$gone/more"));
$version = function($name) use ($gone) { mkdir("$gone/jobs/$name", 0755, true); file_put_contents("$gone/jobs/$name/f.bin", random_bytes(1048576)); };
foreach (array($first, $second, $third) as $name) $version($name);
$f = array('dest' => '/mnt/disk2/full') + $g;
same(0, $run($t[12], $f), 'as many as the disk holds');
exec('rm -rf '.escapeshellarg("$gone/jobs/$first"));
$version('2026-01-04_0300');
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/gone and below: 1 of 1 dataset(s) copied.'), array($second, $third, '2026-01-04_0300')),
	array($run($t[13], $f), $told, array_values(array_diff(scandir($real.'/mnt/disk2/full/tank_gone/jobs'), array('.', '..')))), 'and one new, one removed, those at its top not named as kept');

// What is mounted in a mirror's copy where the dataset has no folder stays, and each run says so. Behind a user share it looks like the share's own files:
// the test's mounts there are binds of one filesystem, named to the run at the pool's path.
$open = $work.'/mnt/tank/open';
mkdir($open, 0755, true);
exec('mount -t tmpfs tmpfs '.escapeshellarg($open));
$put(array("$open/both/b.txt", "$open/in/i.txt"));
symlink('/elsewhere', $open.'/link');
// A dataset below, whose own copy says what is mounted in its place.
mkdir($open.'/sub');
exec('mount -t tmpfs tmpfs '.escapeshellarg($open.'/sub'));
$put(array("$open/sub/x/x.txt"));
$places = array('kid', 'in/deep', 'old/ex [1]*', 'both', 'link', 'sub/x', 'sub/y');
$listed = '';
foreach ($places as $n => $at) {
	$put(array("$work/mine/$n/mine.txt", "$real/mnt/user/s/tank_open/$at/under.txt"));
	exec('mount --bind '.escapeshellarg("$work/mine/$n").' '.escapeshellarg("$real/mnt/user/s/tank_open/$at"), $out, $status);
	same(array(0, true), array($status, stat("$real/mnt/user/s/tank_open/$at")['dev'] === stat("$real/mnt/user/s")['dev']), 'the test mounts '.$at.' as a user share shows it');
	$listed .= ($at === 'kid' ? 'me@nas:/kid ' : "pool/$n ").str_replace(' ', '\\040', "$real/mnt/pool/s/tank_open/$at").($at === 'kid' ? ' fuse.sshfs' : ' zfs')." rw 0 0\n";
}
$put(array("$real/mnt/user/s/tank_open/kidney/k.txt", "$real/mnt/user/s/tank_open/old/o.txt"));
$shared = $mounts."tank/open $open zfs rw 0 0\ntank/open/sub $open/sub zfs rw 0 0\nshfs $real/mnt/user fuse.shfs rw 0 0\npool $real/mnt/pool zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $shared
	."pool/s@old $real/mnt/pool/s/tank_open/.zfs/snapshot/old zfs ro 0 0\n".$listed);
$pool('datasets', array("tank\tfilesystem", "tank/open\tfilesystem", "tank/open/sub\tfilesystem"));
$o = array('dataset' => 'tank/open', 'dest' => '/mnt/user/s', 'folder' => 'mirror');
$left = function() use ($places, $read, $work) { return array_map(function($n) use ($read, $work) { return $read("$work/mine/$n/mine.txt"); }, array_keys($places)); };
$kept = 'Kept what is mounted in or below the folder(s) of tank/open/in/deep; tank/open/kid; tank/open/link; and 2 more.';
foreach (array(14, 15) as $n) {
	same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/open and below: 2 of 2 dataset(s) copied. '.$kept.' tank/open was copied, but not every file: could not make way for new symlink: link.')),
		array($run($t[$n], $o), $told), 'a mirror over what is mounted in it');
	same(array(array('V', 'V', 'V', null, 'V', null, 'V'), 'V', false, false), array($left(), $read("$real/mnt/user/s/tank_open/both/b.txt"), is_dir("$real/mnt/user/s/tank_open/kidney"), is_file("$real/mnt/user/s/tank_open/old/o.txt")),
		'what is mounted stays, but where the dataset has that folder; all else goes');
}
foreach ($places as $at) exec('umount '.escapeshellarg("$real/mnt/user/s/tank_open/$at"));
file_put_contents($root.'/proc/self/mounts', $shared);
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/open and below: 2 of 2 dataset(s) copied.'), array('both', 'in', 'link', 'sub')),
	array($run($t[15] + 3600, $o), $told, array_values(array_diff(scandir("$real/mnt/user/s/tank_open"), array('.', '..')))), 'and the folders go once nothing is mounted there');

echo "folder_versions_test passed\n";
