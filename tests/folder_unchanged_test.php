<?php
// Skip When Nothing Changed for folder copies (include/ZFSMFolder.php, ZFSMScheduleUnchanged.php), through the real run, rsync and mounts: the bookmark each copy
// leaves, and what makes a run go. Runs inside the private mount namespace of run_http_inventory_tests.sh, /proc/self/mounts faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/tmp');
function publish($channel, $message) {}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-funch-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array($work.'/pool', $root.'/boot/config/plugins/zfs.master', $root.'/proc/self', $root.'/dev', $root.'/mnt/disk1/backup', $root.'/mnt/user/backup', $root.'/sys/class/block/sda1', $root.'/sys/class/block/sdb1') as $folder) mkdir($folder, 0755, true);
register_shutdown_function(function() use ($work) {
	exec('grep -o '.escapeshellarg(' '.$work.'/[^ ]*').' /proc/self/mounts | sort -r | xargs -r -n1 umount 2>/dev/null');
	exec('rm -rf --one-file-system '.escapeshellarg($work));
});
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'CALL_LOG' => 'calls.log', 'SYS_BLOCK' => 'root/sys/class/block') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
putenv('ZFSM_TEST_SNAPDIR=1');
$GLOBALS['zfsm_root'] = $root;
$real = realpath($root);
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$lines = function($path) use ($work) { return is_file($work.'/'.$path) ? file($work.'/'.$path, FILE_IGNORE_NEW_LINES) : array(); };
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };

// Two pools, tank and cache, each on a disk of its own; tank/off is not mounted. The copies go to disk1, by its /dev node.
$mounts = "/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\ntmpfs $real/mnt tmpfs rw 0 0\nrootfs / rootfs rw 0 0\nshfs $real/mnt/user fuse.shfs rw 0 0\n";
foreach (array('tank/data' => 'A', 'tank/data/kid' => 'K', 'cache/a_b' => 'X', 'cache_a/b' => 'Y') as $zdataset => $text) {
	mkdir($work.'/mnt/'.$zdataset, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($work.'/mnt/'.$zdataset), $out, $status);
	same(0, $status, 'the test mounts a tmpfs for '.$zdataset);
	file_put_contents($work.'/mnt/'.$zdataset.'/f.txt', $text);
	$mounts .= "$zdataset $work/mnt/$zdataset zfs rw 0 0\n";
}
file_put_contents($root.'/proc/self/mounts', $mounts);
touch($root.'/dev/md1p1');
$datasets = array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/off\tfilesystem", "cache\tfilesystem", "cache/a_b\tfilesystem");
$disks = array("tank\tsda1\tsda1", "cache\tsdb1\tsdb1");
$pool('datasets', $datasets);
$pool('disks', $disks);
$pool('load', array('4242'));
$pool('props', array("tank\tmountpoint\t$work/mnt/tank", "cache\tmountpoint\t$work/mnt/cache", "cache_a\tmountpoint\t$work/mnt/cache_a"));
foreach (array('marks', 'holds', 'written') as $file) $pool($file, array());
foreach (array('sda1', 'sdb1') as $disk) file_put_contents($root.'/sys/class/block/'.$disk.'/stat', "     500        0     4000       10       50        0      100       20        0       30       30\n");

$cfg = loadConfig(array('general' => array('skip_unchanged' => '1')));
$every = array('id' => '0f0f0f0f', 'dataset' => '', 'dest' => '/mnt/disk1/backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror');
$t = 1800000000;
// One run, an hour after the last: its exit code, its result by its notification, its words, the datasets it copied, and what it asked zfs.
$run = function($job = null) use (&$t, &$cfg, $every, $work, $lines) {
	file_put_contents(zfsmScheduleFile(), json_encode(array($job ?? $every)));
	@unlink($work.'/calls.log');
	clearstatcache();
	$told = array('', '');
	$code = zfsmScheduleRun('0f0f0f0f', $cfg, $t += 3600, 0, function($title, $text, $type) use (&$told) { $told = array($type, $text); });
	$calls = $lines('calls.log');
	return array('code' => $code, 'type' => $told[0], 'text' => $told[1], 'took' => preg_replace('/^snapshot .* (\S+)@zfsm-folder-0f0f0f0f$/', '$1', array_values(preg_grep('/^snapshot /', $calls))),
		'zfs' => array_values(preg_grep('/^zpool /', $calls, PREG_GREP_INVERT)));
};
$write = function($zdataset) use ($work) { file_put_contents($work.'/pool/unsynced', $zdataset."\n", FILE_APPEND); };
$marks = function() use ($lines) { return array_map(function($line) { return explode("\t", $line)[0]; }, $lines('pool/marks')); };
$copy = $root.'/mnt/disk1/backup/';
$all = array('cache/a_b', 'tank/data', 'tank/data/kid');
$none = 'Folder copies of every dataset not made: no dataset it covers changed since its last ones.';

// Off, a copy leaves nothing on the dataset. On, a bookmark in its snapshot's place, which the next run asks zfs with; the one after it asks nothing.
$cfg['skip_unchanged'] = 0;
same(array($all, array()), array($run()['took'], $marks()), 'off, no bookmark');
$cfg['skip_unchanged'] = 1;
$made = $run();
same(array(0, 'normal', $all, array_map(function($zdataset) { return $zdataset.'#zfsm-folder-0f0f0f0f'; }, $all)), array($made['code'], $made['type'], $made['took'], $marks()), 'the first run, and its bookmarks');
$made = $run();
same(array(0, 'unchanged', $none, array(), array('get -H -p -o value written#zfsm-folder-0f0f0f0f tank/data tank/data/kid', 'get -H -p -o value written#zfsm-folder-0f0f0f0f cache/a_b')),
	array($made['code'], $made['type'], $made['text'], $made['took'], array_values(preg_grep('/written/', $made['zfs']))), 'the second leaves out both pools, but not for tank/off, which is not mounted');
$made = $run();
same(array('unchanged', array()), array($made['type'], $made['zfs']), 'the third asks zfs nothing');

// A write: that pool's copies alone, and its bookmarks made anew.
file_put_contents($work.'/mnt/tank/data/kid/f.txt', 'K2');
$write('tank/data/kid');
$before = $lines('pool/marks');
$made = $run();
same(array(array('tank/data', 'tank/data/kid'), 'K2', 'normal', array()), array($made['took'], $read($copy.'tank_data/kid/f.txt'), $made['type'], array_values(preg_grep('~cache~', $made['zfs']))), 'a write to tank/data/kid');
same('Folder copies of every dataset: 2 of 2 dataset(s) copied. Left out: tank/off is not mounted. Left out, as no dataset it covers there changed since its last ones (cache).', $made['text'], 'as it says');
same(array($before[0], 3), array($lines('pool/marks')[0], count($marks())), 'cache/a_b keeps its bookmark, and none is left over');
same(array(), $run()['took'], 'nothing since');

// A rollback to its newest snapshot, which zfs refuses past a bookmark: the bookmark goes first, and the next run copies what came back.
$pool('marks', array_merge(array("tank/data@mine\t900\t100"), $lines('pool/marks')));
same(false, empty(rollbackDatasetSnapshot('tank/data@mine')['succeeded']), 'a rollback');
$write('tank/data');
same(array('tank/data', 'tank/data/kid'), $run()['took'], 'the run after it');

// What it copies to, or what is mounted, changed: every pool goes, though nothing was written.
$goes = function($what, $job = null) use ($run, $all) {
	same($all, $run($job)['took'], $what);
	same(array(), $run($job)['took'], $what.', and nothing since');
};
sleep(1);
touch($root.'/dev/md1p1');
$goes('another disk connected in its place');
// Another disk, and a Parity-Check holds the run: the bookmarks of the copies on the old one count for nothing.
$check = function($on) use ($root) { file_put_contents($root.'/var/local/emhttp/var.ini', "fsState=\"Started\"\nmdResync=\"".($on ? 976762552 : 0)."\"\nmdResyncAction=\"check P\"\n"); };
@mkdir($root.'/var/local/emhttp', 0755, true);
sleep(1);
touch($root.'/dev/md1p1');
$check(true);
same(array('skipped', array()), array(($made = $run())['type'], $made['took']), 'another disk, held by a Parity-Check');
$check(false);
same($all, $run()['took'], 'the first run after the check');
same(array(), $run()['took'], 'and nothing since');
// A dataset mounted since: its pool alone, and again once it is unmounted. One it does not cover, or a snapshot looked into, is nothing.
file_put_contents($root.'/proc/self/mounts', $mounts."cache/docker/layer $work/mnt/layer zfs rw 0 0\ntank/data@mine $work/mnt/tank/data/.zfs/snapshot/mine zfs ro 0 0\n");
same(array(), $run()['took'], 'other mounts');
mkdir($work.'/mnt/tank/off');
exec('mount -t tmpfs tmpfs '.escapeshellarg($work.'/mnt/tank/off'));
file_put_contents($root.'/proc/self/mounts', $mounts."tank/off $work/mnt/tank/off zfs rw 0 0\n");
same(array('tank/data', 'tank/data/kid', 'tank/off'), $run()['took'], 'a dataset mounted since');
same(array(), $run()['took'], 'a dataset mounted since, and nothing since');
file_put_contents($root.'/proc/self/mounts', $mounts);
same(array('tank/data', 'tank/data/kid'), $run()['took'], 'a dataset unmounted since');
same(array(), $run()['took'], 'a dataset unmounted since, and nothing since');
// A user share: its files are on the disks and pools beside it.
$share = array('dest' => '/mnt/user/backup') + $every;
$goes('its folder in a user share', $share);
file_put_contents($root.'/proc/self/mounts', "/dev/md2p1 $real/mnt/disk2 xfs rw 0 0\n".$mounts);
$goes('another disk behind the user share', $share);
// A pool in its disk's place, then that pool connected again: it may be another of that name.
file_put_contents($root.'/proc/self/mounts', str_replace("/dev/md1p1 $real/mnt/disk1 xfs", "usb $real/mnt/disk1 zfs", $mounts));
$goes('its folder on a pool');
$pool('load', array('4343'));
$goes('that pool connected again');
file_put_contents($root.'/proc/self/mounts', $mounts);
$goes('its disk again');

// A pool with volumes alone: nothing to copy there is no problem beside a pool left out, and it is left out from its next run.
$volume = function($names) use ($pool, $datasets, $disks) {
	$pool('datasets', array_merge($datasets, array("vms\tfilesystem"), array_map(function($name) { return $name."\tvolume"; }, $names)));
	$pool('disks', array_merge($disks, array("vms\tsde1\tsde1")));
};
mkdir($root.'/sys/class/block/sde1');
copy($root.'/sys/class/block/sda1/stat', $root.'/sys/class/block/sde1/stat');
$volume(array('vms/one'));
$made = $run();
same(array(0, 'normal', array()), array($made['code'], $made['type'], $made['took']), 'a pool with a volume, made while the others did not change: '.$made['text']);
foreach (array('its next run', 'and the one after') as $what) same(array(0, 'unchanged', $none), array(($made = $run())['code'], $made['type'], $made['text']), 'a pool with a volume, '.$what);
$write('tank/data');
same(1, preg_match('~ changed since its last ones \(cache\)\.$~D', ($made = $run())['text']), 'a write to tank names cache alone as left out: '.$made['text']);
$volume(array('vms/one', 'vms/two'));
$write('vms');
same(array('normal', 'unchanged'), array($run()['type'], $run()['type']), 'a second volume there');
$pool('datasets', $datasets);
$pool('disks', $disks);
// One destroyed since: its pool goes, so a mirror drops its copy.
$pool('datasets', array_values(array_diff($datasets, array("tank/data/kid\tfilesystem"))));
$write('tank');
same(array('tank/data'), $run()['took'], 'a dataset destroyed since');
$pool('datasets', $datasets);
same(array('tank/data', 'tank/data/kid'), $run()['took'], 'and there again');

// A file that did not land: its pool goes again. (After a problem the plugin's own notifier told, every pool does: schedule_unchanged_test.php.)
$bin = $work.'/bin';
mkdir($bin);
file_put_contents($bin.'/rsync', "#!/bin/sh\necho 'rsync: [sender] send_files failed to open \"x\": Permission denied (13)' >&2\nexit 23\n");
chmod($bin.'/rsync', 0755);
$path = getenv('PATH');
putenv('PATH='.$bin.':'.$path);
$write('tank/data');
$wrote = $lines('pool/marks');
$made = $run();
putenv('PATH='.$path);
same(array(1, 'warning', array('tank/data', 'tank/data/kid')), array($made['code'], $made['type'], $made['took']), 'a file that did not land');
same($wrote, $lines('pool/marks'), 'a copy not whole leaves the bookmark of the last whole one');
same(array('tank/data', 'tank/data/kid'), $run()['took'], 'the run after it');

// Dated versions: a run that copies nothing makes none, so Versions To Keep counts only those with a change.
$dated = array('dest' => '/mnt/disk1/backup', 'folder' => 'versions') + $every;
mkdir($copy.'dated');
$dated['dest'] .= '/dated';
$versions = function($top) use ($copy) { return count(glob($copy.'dated/'.$top.'/*', GLOB_ONLYDIR)); };
$run($dated);
$run($dated);
$write('cache/a_b');
$run($dated);
same(array(1, 2), array($versions('tank_data'), $versions('cache_a_b')), 'dated versions');
// Versions To Keep removes some a run, and says the rest go at the next runs: those go on, though nothing changed.
foreach (range(1, 2 * ZFSM_FOLDER_VERSION_PRUNE) as $day) mkdir($copy.'dated/tank_data/'.date('Y-m-d_Hi', 1600000000 + $day * 86400));
$kept = array('keep' => 1) + $dated;
$ran = array_map(function() use ($run, $kept, $versions) { $made = $run($kept); return array($made['type'], $versions('tank_data')); }, range(1, 4));
same(array(array('normal', ZFSM_FOLDER_VERSION_PRUNE + 2), array('normal', 3), array('normal', 1), array('unchanged', 1)), $ran, 'versions left for the next runs to remove');

// A pool connected since, with a dataset whose copy would go into the folder of one left out: not copied into it.
$run();
$run();
$pool('datasets', array_merge($datasets, array("cache_a\tfilesystem", "cache_a/b\tfilesystem")));
$pool('disks', array_merge($disks, array("cache_a\tsdc1\tsdc1")));
mkdir($root.'/sys/class/block/sdc1');
copy($root.'/sys/class/block/sda1/stat', $root.'/sys/class/block/sdc1/stat');
$made = $run();
same(array('warning', array(), 'X'), array($made['type'], $made['took'], $read($copy.'cache_a_b/f.txt')), 'a clash with one left out');
same(1, preg_match('~cache_a/b and cache/a_b were not copied, as their copies would go into one folder~', $made['text']), 'told: '.$made['text']);

echo "folder_unchanged_test passed\n";
