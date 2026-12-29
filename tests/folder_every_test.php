<?php
// Copy Every Dataset to a Folder (a folder copy with dataset '') through the real run, rsync and mounts over three pools. Must run inside
// run_http_inventory_tests.sh's private mount namespace; /proc/self/mounts is faked under $GLOBALS['zfsm_root'].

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

$work = sys_get_temp_dir().'/zfsm-every-'.getmypid().'-'.bin2hex(random_bytes(4));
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
foreach (array('boot/config/plugins/zfs.master', 'proc/self', 'mnt/disk1/backup', 'mnt/disk2/b', 'usr/local/sbin') as $folder) mkdir($root.'/'.$folder, 0755, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
$real = realpath($root);
// Three pools: tank and cache_a mounted outside the folders, cache under /mnt as Unraid mounts a pool; each dataset a filesystem of its own.
$at = array('tank/app' => "$work/mnt/tank/app", 'tank/app/kid' => "$work/mnt/tank/app/kid", 'tank/ro' => "$work/mnt/tank/ro", 'tank/web' => "$work/mnt/tank/web", 'cache/a_b' => "$real/mnt/cache/a_b",
	'cache/appdata' => "$real/mnt/cache/appdata", 'cache/appdata/deep' => "$real/mnt/cache/appdata/deep", 'cache/system' => "$real/mnt/cache/system", 'cache_a/b' => "$work/mnt/cache_a/b");
$mounts = "/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\n/dev/md2p1 $real/mnt/disk2 xfs rw 0 0\ntmpfs $real/mnt tmpfs rw 0 0\nrootfs / rootfs rw 0 0\n";
foreach ($at as $zdataset => $path) {
	mkdir($path, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($path), $out, $status);
	same(0, $status, 'the test mounts a tmpfs at '.$path);
	$mounts .= "$zdataset $path zfs rw 0 0\n";
}
file_put_contents($root.'/proc/self/mounts', $mounts);
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$datasets = array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/ro\tfilesystem", "tank/vol\tvolume", "tank/web\tfilesystem", "tank/web/old\tfilesystem", "cache\tfilesystem", "cache/a_b\tfilesystem",
	"cache/appdata\tfilesystem", "cache/appdata/deep\tfilesystem", "cache/system\tfilesystem", "cache_a\tfilesystem", "cache_a/b\tfilesystem", "ro\tfilesystem");
$pool('datasets', $datasets);
// Read Only: one every schedule skips; one Leave Out leaves out anyway and a pool's own, which no run names.
$props = array("tank/ro\treadonly\ton", "tank/web/old\treadonly\ton", "ro\treadonly\ton", "tank\tmountpoint\t$work/mnt/tank", "cache\tmountpoint\t$real/mnt/cache", "cache_a\tmountpoint\t$work/mnt/cache_a");
$pool('props', $props);
$pool('marks', array());
$pool('holds', array());
foreach (array('tank/app' => 'a.txt', 'tank/app/kid' => 'k.txt', 'tank/web' => 'w.txt', 'cache/a_b' => 'x.txt', 'cache/appdata' => 'n.txt', 'cache/appdata/deep' => 'd.txt',
	'cache/system' => 's.txt', 'cache_a/b' => 'x.txt') as $zdataset => $file) file_put_contents($at[$zdataset].'/'.$file, $zdataset);

$cfg = array('snap_prefix' => '', 'snap_pattern' => 'YmdHi', 'snap_utc' => 1);
$every = array('id' => 'e0e0e0e0', 'dataset' => '', 'dest' => '/mnt/disk1/backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6),
	'keep' => 0, 'folder' => 'mirror', 'leave_out' => array('web'));
$base = array_diff_key($every, array('leave_out' => 0));
// Its own into the same folder, deep below the dataset at the top of its pool; another's own into another folder.
$deep = array('id' => 'd0d0d0d0', 'dataset' => 'cache/appdata/deep') + $base;
$system = array('id' => 'c0c0c0c0', 'dataset' => 'cache/system', 'dest' => '/mnt/disk2/b') + $base;
$told = array();
// A run's notification (zfsmScheduleRunNotice): its short text, its lines.
$notice = null;
$runOf = function($records, $id, $now = null) use ($cfg, &$told, &$notice) {
	file_put_contents(zfsmScheduleFile(), json_encode($records));
	$told = array();
	return zfsmScheduleRun($id, $cfg, $now ?? time(), 0, function($title, $text, $type, $news = false, $say = null) use (&$told, &$notice) { $told[] = $title.' '.$type.': '.$text; $notice = $say; });
};
$copy = $real.'/mnt/disk1/backup/';
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };

// The record: a repeat with Leave Out or without, never a None; Leave Out on no dataset's own.
same(array(true, true, false, false), array_map('zfsmScheduleValid', array($every, $base, array('every' => 'none', 'folder' => 'none') + $base, array('leave_out' => array('web')) + $deep)),
	'which records are Copy Every Dataset to a Folder');
same(false, zfsmScheduleCopyValid($every), 'an older version reads it as a copy to a dataset that can\'t be, and runs none');
$kind = zfsmScheduleKindOf($every);
same(array(true, false, true), array($kind($deep), $kind($system), zfsmScheduleCovers($every)), 'its kind is the folder copies into its folder');
same('<tbody><tr><td><span class="zfsm-sched-what">Folder copies</span></td><td>Every dataset<div class="zfsm-sched-note">Leaves out web</div></td><td>/<wbr>mnt/<wbr>disk1/<wbr>backup</td>'
	.'<td>every hour at :00</td><td><div>Not since the server started</div></td><td><div>Mirror</div></td><td class="zfsm-sched-buttons"><div><span class="zfsm-sched-icon"><button type="button" value="Run Now" aria-label="Run Now" data-id="e0e0e0e0" data-dataset="Every dataset" '
	.'data-what="Copy Every Dataset to a Folder into /mnt/disk1/backup, every hour at :00" onclick="zfsmScheduleRunDialog(this)"><i class="fa fa-play" aria-hidden="true"></i></button><small aria-hidden="true">Run Now</small></span><span class="zfsm-sched-icon"><button type="button" value="Edit" aria-label="Edit" data-fields="zfsm-foldersched" onclick="zfsmScheduleEdit(this)"><i class="fa fa-pencil" aria-hidden="true"></i></button><small aria-hidden="true">Edit</small></span></div></td></tr></tbody>', zfsmScheduleRowHtml($every, array($every), $cfg, time()),
	'its row in Settings: Edit goes to its fields there; no Remove, as they turn it off');

// A run: each dataset of every pool but each pool's own into <folder>/<pool>_<dataset>, those below inside; Leave Out's left out and counted.
// Two whose folders get one name are not copied: each mirror would remove the other's files.
$records = array($every, $deep, $system);
$clash = 'cache/a_b and cache_a/b were not copied, as their copies would go into one folder: rename one, or leave one out';
same(array(1, array('ZFS Folder Copies warning: Folder copies of every dataset: 4 of 6 dataset(s) copied, 1 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files. '.$clash.'.')),
	array($runOf($records, $every['id']), $told), 'the first run, and what it says');
same(array('Folder copies of every dataset: 4 of 6 datasets copied, 1 left out by Leave Out. Not copied: cache/a_b and 1 more. Left out: tank/ro and 1 more',
	array($clash, 'Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files')), $notice, 'and its notification');
putenv('ZFSM_TEST_COVER_FAIL=tank/vol');
same(array(1, array('Folder copies of every dataset: 4 of 6 datasets copied, 1 left out by Leave Out. Not every dataset could be read. Not copied: cache/a_b and 1 more. Left out: tank/ro',
	array($clash, 'Left out: tank/ro is Read Only', 'Not every dataset could be read: cannot open \'tank/vol\': Input/output error'))), array($runOf($records, $every['id']), $notice), 'one it could not read');
putenv('ZFSM_TEST_COVER_FAIL');
same(array('tank/app', 'tank/app/kid', 'cache/appdata', 'cache/system', false, false, false, false, false, false),
	array($read($copy.'tank_app/a.txt'), $read($copy.'tank_app/kid/k.txt'), $read($copy.'cache_appdata/n.txt'), $read($copy.'cache_system/s.txt'), file_exists($copy.'tank_web'),
	file_exists($copy.'tank'), file_exists($copy.'cache'), file_exists($copy.'cache_a_b'), file_exists($copy.'tank_vol'), file_exists($copy.'cache_appdata/deep')),
	'each copied at its place; Leave Out\'s, the pools\' own, the clash, the volume, the one Read Only and one with its own into the folder not');
same(array(array(), array()), array(array_values(preg_grep('/@zfsm-folder-/', file($work.'/pool/marks', FILE_IGNORE_NEW_LINES))), glob($real.'/mnt/cache/appdata/.zfs/snapshot/*')),
	'its snapshots are gone');
// Its own deep below takes its place there, at its own times; the next run of every dataset leaves it.
same(array(0, array('ZFS Folder Copies normal: Folder copies of cache/appdata/deep and below: 1 of 1 dataset(s) copied.'), 'cache/appdata/deep'),
	array($runOf($records, $deep['id']), $told, $read($copy.'cache_appdata/deep/d.txt')), 'its own fills its place');
file_put_contents($at['cache/appdata'].'/n.txt', 'changed');
file_put_contents($at['cache/appdata/deep'].'/d.txt', 'changed too');
same(array(1, 'changed', 'cache/appdata/deep'), array($runOf($records, $every['id']), $read($copy.'cache_appdata/n.txt'), $read($copy.'cache_appdata/deep/d.txt')),
	'the next run copies the dataset above, and leaves the place of the one below with its own');
// Its own into another folder does not take it out of this one: both copy it.
same(array(0, 'cache/system', 'cache/system'), array($runOf($records, $system['id']), $read($real.'/mnt/disk2/b/cache_system/s.txt'), $read($copy.'cache_system/s.txt')),
	'one with its own into another folder is copied by both');
// Dated versions: each dataset at the top of a pool gets its own, those below inside it.
mkdir($root.'/mnt/disk2/v');
same(array(1, array('ZFS Folder Copies warning: Folder copies of every dataset: 5 of 7 dataset(s) copied, 1 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files. '
	.$clash.'.')), array($runOf(array(array('dest' => '/mnt/disk2/v', 'folder' => 'versions') + $every, $deep, $system), $every['id']), $told), 'a run of dated versions');
$version = function($top) use ($real) { $in = glob($real.'/mnt/disk2/v/'.$top.'/*'); return count($in) === 1 && preg_match(ZFSM_FOLDER_VERSION, basename($in[0])) === 1 ? $in[0] : ''; };
same(array('tank/app', 'tank/app/kid', 'changed', 'changed too', 'cache/system'), array($read($version('tank_app').'/a.txt'), $read($version('tank_app').'/kid/k.txt'),
	$read($version('cache_appdata').'/n.txt'), $read($version('cache_appdata').'/deep/d.txt'), $read($version('cache_system').'/s.txt')),
	'each at the top of its pool in a version of its own, those below inside');
// A run stopped after tank/app: its top's version waits for tank/app/kid, the others are done.
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() { $GLOBALS['zfsm_stopping'] = true; });
$when = time() + 120;
$rc = $runOf(array(array('dest' => '/mnt/disk2/v', 'folder' => 'versions') + $every, $deep, $system), $every['id'], $when);
$GLOBALS['zfsm_on'] = array();
$GLOBALS['zfsm_stopping'] = false;
$in = function($top) use ($real) { $names = array_map('basename', glob($real.'/mnt/disk2/v/'.$top.'/*')); return array(count($names), end($names)); };
$name = date('Y-m-d_Hi', $when);
same(array(0, array('ZFS Folder Copies skipped: Folder copies of every dataset: 4 of 7 dataset(s) copied, 1 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files. '
	.'Version '.$name.' of tank/app is not complete: the next run carries it on. '.$clash.'; tank/app/kid and the datasets after it were not copied: the array is stopping.'),
	array(2, $name), array(2, $name), array(2, $name.'.part')), array($rc, $told, $in('cache_appdata'), $in('cache_system'), $in('tank_app')), 'one top waits for its own only');
file_put_contents(zfsmScheduleFile(), json_encode($records));
// The dialog says why no run copies one that clashes, unless the other is one a run leaves out.
$red = function($zdataset) use ($cfg) { return array_column(zfsmScheduleDialogPreview($zdataset, $cfg)['folders']['above'], 'skipped', 'folder'); };
same(array(array('/mnt/disk1/backup' => 'cache/a_b and cache_a/b would go into one folder: rename one, or leave one out'),
	array('/mnt/disk1/backup' => 'cache/a_b and cache_a/b would go into one folder: rename one, or leave one out'), array('/mnt/disk1/backup' => '')),
	array($red('cache/a_b'), $red('cache_a/b'), $red('tank/app')), 'the dialog of each that clashes says why no run copies it');
$pool('props', array_merge($props, array("cache/a_b\treadonly\ton")));
same(array('/mnt/disk1/backup' => 'cache/a_b is Read Only'), $red('cache/a_b'), 'one left out says that first');
$pool('props', array_merge($props, array("cache_a/b\treadonly\ton")));
$readOnly = $red('cache/a_b');
$pool('props', $props);
file_put_contents($root.'/proc/self/mounts', str_replace("cache_a/b $work/mnt/cache_a/b zfs rw 0 0\n", '', $mounts));
$unmounted = $red('cache/a_b');
// The other not mounted, but one below it is: the run copies that one into the other's place, so they clash still.
$pool('datasets', array_merge($datasets, array("cache_a/b/c\tfilesystem")));
file_put_contents($root.'/proc/self/mounts', str_replace("cache_a/b $work/mnt/cache_a/b zfs", "cache_a/b/c $work/mnt/cache_a/b/c zfs", $mounts));
$below = $red('cache/a_b');
$pool('datasets', $datasets);
file_put_contents($root.'/proc/self/mounts', $mounts);
same(array('/mnt/disk1/backup' => 'cache/a_b and cache_a/b would go into one folder: rename one, or leave one out'), $below, 'and when the other is not mounted, but one below it is');
// The other has Sanoid's snapshots, which every run leaves: no clash.
$pool('marks', array("cache_a/b@autosnap_2026-11-17_00:00:01_hourly\t13\t30"));
$sanoid = $red('cache/a_b');
$pool('marks', array());
same(array('/mnt/disk1/backup' => ''), $sanoid, 'nor when every run leaves the other for its Sanoid snapshots');
// It reads no pool but those of what holds it and of each other whose copy could get that one's name: one that hangs stalls no other.
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls');
$red('tank/app/kid');
putenv('ZFSM_TEST_CALL_LOG');
same(array('-d 1 tank/app/kid', '-r tank/app'), array_values(preg_replace('/^list -H -o name,readonly,zfs\.master:takeover,zfs\.master:preview,zfs\.master:switch,mountpoint -t filesystem,volume /', '',
	preg_grep('/^list -H -o name,readonly,/', file($work.'/calls', FILE_IGNORE_NEW_LINES)))), 'its dialog reads only the pools of those it names');
putenv('ZFSM_TEST_COVER_FAIL=tank/app');
$topUnread = $red('tank/app/kid');
putenv('ZFSM_TEST_COVER_FAIL');
same(array('/mnt/disk1/backup' => "tank/app could not be read: cannot open 'tank/app': Input/output error"), $topUnread, 'and says when the one that holds it could not be read');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('leave_out' => array('b')) + $every)));
same(array_fill(0, 3, array('/mnt/disk1/backup' => '')), array($readOnly, $unmounted, $red('cache/a_b')), 'but not when the other is Read Only, not mounted, or left out by Leave Out');
// A None into its folder: its run names nothing of that one.
$roNone = array('id' => 'a2a2a2a2', 'dataset' => 'tank/ro', 'every' => 'none', 'folder' => 'none') + $base;
same(array(1, array('ZFS Folder Copies warning: Folder copies of every dataset: 4 of 6 dataset(s) copied, 1 left out by Leave Out. Left out: tank/vol is a volume, which holds no files. '.$clash.'.')),
	array($runOf(array_merge($records, array($roNone)), $every['id']), $told), 'one left out by its None is not named as Read Only');
same(array(array('folder' => '/mnt/disk1/backup', 'server' => '', 'left_out' => $roNone['id'], 'settings' => false, 'text' => 'Left out of Copy Every Dataset to a Folder into /mnt/disk1/backup',
	'skipped' => 'tank/ro is Read Only')), zfsmScheduleDialogPreview('tank/ro', $cfg)['folders']['above'], 'but its dialog says why Put Back would not copy it');

// A dataset's own into the folder whose copy gets the name of one at the top of a pool: that one is not copied, the own one is.
$own = array('id' => 'b0b0b0b0', 'dataset' => 'cache_a/b') + $base;
$records = array($every, $deep, $system, $own);
same(array(1, array('ZFS Folder Copies warning: Folder copies of every dataset: 4 of 5 dataset(s) copied, 1 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files. '
	.'cache/a_b was not copied, as the folder copy of cache_a/b goes into the same folder: rename one, or leave cache/a_b out.')), array($runOf($records, $every['id']), $told),
	'one clashing with a dataset\'s own: not copied');
same(array('/mnt/disk1/backup' => 'cache/a_b and the folder copy of cache_a/b would go into one folder: rename one, or leave cache/a_b out'), $red('cache/a_b'), 'and its dialog says why');
same(array(0, 'cache_a/b', 1, 'cache_a/b'), array($runOf($records, $own['id']), $read($copy.'cache_a_b/x.txt'), $runOf($records, $every['id']), $read($copy.'cache_a_b/x.txt')),
	'the own one is copied, and stays');
same(array('cache/a_b' => array(array('cache/a_b'), 'cache_a/b/z')),
	zfsmFolderClashes($every, array('cache/a_b', 'cache/appdata'), array($every, $deep, array('id' => 'b1b1b1b1', 'dataset' => 'cache_a/b/z') + $base)), 'and one whose own goes inside its copy');
same(array(), zfsmFolderClashes($every, array('cache/a_b'), array($every, array('id' => 'b1b1b1b1', 'dataset' => 'cache_a/b', 'dest' => '/mnt/disk1/other') + $base)),
	'but not one whose own goes into another folder');
exec('rm -rf '.escapeshellarg($copy.'cache_a_b'));

// No dataset to copy: no problem, as for Snapshot Every Dataset.
$pool('datasets', array("tank\tfilesystem", "cache\tfilesystem"));
same(array(0, array('ZFS Folder Copies skipped: Folder copies of every dataset not made: no pool has a dataset it copies.')), array($runOf(array($every), $every['id']), $told), 'nothing to copy');
$pool('datasets', $datasets);

// Its folder inside a dataset it copies: each run leaves the folder out of that dataset's copy, a copy left from before and the user's files there too.
$inside = array('dest' => '/mnt/cache/appdata/bk', 'leave_out' => array('web', 'a_b', 'b')) + $every;
mkdir($at['cache/appdata'].'/bk/tank_gone', 0755, true);
file_put_contents($at['cache/appdata'].'/bk/mine.txt', 'mine');
file_put_contents($at['cache/appdata'].'/bk/tank_gone/g.txt', 'gone');
$bk = $at['cache/appdata'].'/bk/cache_appdata';
$runs = array($runOf(array($inside), $inside['id']), $told, $runOf(array($inside), $inside['id']));
same(array(0, array('ZFS Folder Copies normal: Folder copies of every dataset: 5 of 5 dataset(s) copied, 3 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files.'), 0),
	$runs, 'two runs into a folder inside a dataset they copy');
same(array('changed', false, 'cache/system'), array($read($bk.'/n.txt'), file_exists($bk.'/bk'), $read($at['cache/appdata'].'/bk/cache_system/s.txt')), 'no copy holds the folder');
exec('rm -rf '.escapeshellarg($at['cache/appdata'].'/bk'));
// Its folder a dataset it copies: that dataset's copy holds none of it.
$on = array('dest' => '/mnt/cache/system') + $inside;
mkdir($at['cache/system'].'/tank_gone');
file_put_contents($at['cache/system'].'/tank_gone/g.txt', 'gone');
$sys = $at['cache/system'].'/cache_system';
$runs = array($runOf(array($on), $on['id']), $told, $runOf(array($on), $on['id']));
same(array(array(0, array('ZFS Folder Copies normal: Folder copies of every dataset: 5 of 5 dataset(s) copied, 3 left out by Leave Out. Left out: tank/ro is Read Only; tank/vol is a volume, which holds no files.'), 0),
	array('.', '..'), 'tank/app'), array($runs, scandir($sys), $read($at['cache/system'].'/tank_app/a.txt')), 'two runs into a folder that is a dataset they copy');
foreach (array('tank_gone', 'tank_app', 'cache_appdata', 'cache_system') as $made) exec('rm -rf '.escapeshellarg($at['cache/system'].'/'.$made));

// A rename of a dataset at the top of a pool: where it copies now, and that the copy of the old name stays; with Leave Out's line when that
// changes too. A rename below one at the top changes no place: the copy above follows it at its next run.
putenv('ZFSM_TEST_MOUNTS='.$root.'/proc/self/mounts');
$said = function($from, $to) use ($cfg) {
	$answer = renameDataset($from, $to, 0, $cfg);
	same(array(), $answer['failed'], 'nothing failed renaming '.$from);
	$said = $answer['said'] ?? array();
	ksort($said);
	return $said;
};
file_put_contents(zfsmScheduleFile(), json_encode(array($every, $system)));
same(array('Copy Every Dataset to a Folder' => 'copies into /mnt/disk1/backup/cache_sys from its next run; the copy of the old name stays as it was until you remove it: /mnt/disk1/backup/cache_system',
	'the folder copies of cache/sys and below' => 'copies into /mnt/disk2/b/cache_sys from its next run; the copy of the old name stays as it was until you remove it: /mnt/disk2/b/cache_system'),
	$said('cache/system', 'cache/sys'), 'a rename says where each folder copy of it goes');
same(array('Copy Every Dataset to a Folder' => 'its Leave Out (web) matched only the old name, so it no longer leaves out tank/www; copies into /mnt/disk1/backup/tank_www from its next run'),
	$said('tank/web', 'tank/www'), 'and Leave Out\'s line with it');
same(array('Copy Every Dataset to a Folder' => 'its Leave Out (web) matches the new name, so it now leaves out tank/web'), $said('tank/www', 'tank/web'), 'and nothing of where it copies when Leave Out now leaves it out');
same(array(), $said('tank/app/kid', 'tank/app/kid2'), 'nothing of one below the top of a pool');
// A new name whose copy clashes: it says its next run copies none of it, and why.
$said('cache/a_b', 'cache/ab');
same(array('Copy Every Dataset to a Folder' => 'its next run copies none of cache/a_b, as cache/a_b and cache_a/b would go into one folder: rename one, or leave one out'),
	$said('cache/ab', 'cache/a_b'), 'a rename into a clash');
$said('cache/a_b', 'cache/ab');
$pool('props', array_merge($props, array("cache/a_b\treadonly\ton")));
$readOnly = $said('cache/ab', 'cache/a_b');
$pool('props', $props);
same(array('Copy Every Dataset to a Folder' => 'its next run copies none of cache/a_b, as cache/a_b is Read Only'), $readOnly, 'a rename into one the run leaves out says why, and no clash');
file_put_contents(zfsmScheduleFile(), json_encode(array($every, $system, $own)));
$said('cache/a_b', 'cache/ab');
same(array('Copy Every Dataset to a Folder' => 'its next run copies none of cache/a_b, as cache/a_b and the folder copy of cache_a/b would go into one folder: rename one, or leave cache/a_b out'),
	$said('cache/ab', 'cache/a_b'), 'and into one with a dataset\'s own');
file_put_contents(zfsmScheduleFile(), json_encode(array($every, $system)));
// A new name whose place holds dated versions, as a dataset's own copy once left there: the Mirror copies none of it.
mkdir($root.'/mnt/disk1/backup/cache_ab/2024-01-01_0000', 0755, true);
$held = $said('cache/a_b', 'cache/ab');
exec('rm -rf '.escapeshellarg($root.'/mnt/disk1/backup/cache_ab'));
$said('cache/ab', 'cache/a_b');
same(array('Copy Every Dataset to a Folder' => 'its next run copies none of cache/ab, as the folder of cache/ab holds dated versions, which a mirror could remove'), $held, 'a rename into a place that holds dated versions');
// The mounts unread: none of the others counts as mounted, so no clash is said.
rename($root.'/proc/self/mounts', $root.'/proc/self/mounts.off');
$said('cache/a_b', 'cache/ab');
$unread = $said('cache/ab', 'cache/a_b');
rename($root.'/proc/self/mounts.off', $root.'/proc/self/mounts');
same(array('Copy Every Dataset to a Folder' => 'copies into /mnt/disk1/backup/cache_a_b from its next run'), $unread, 'with the mounts unread, a rename says no clash');
file_put_contents(zfsmScheduleFile(), json_encode(array($every, array('id' => 'a1a1a1a1', 'dataset' => 'tank/app') + $base)));
same(array('the folder copies of tank/apps and below' => 'copies into /mnt/disk1/backup/tank_apps from its next run; the copy of the old name stays as it was until you remove it: '
	.'/mnt/disk1/backup/tank_app'), $said('tank/app', 'tank/apps'), 'nor of one at the top with its own into the folder: that one says it');
// A rename to tank/app9, whose place, or that of tank/app9/kid2 below it, holds dated versions: what a Mirror's run refuses there, and all of what
// Dated versions copy. A dataset not mounted is left out, those below it copied.
$renamed = function($record, $at, $mounted = true) use ($root, $every, $said) {
	$table = file_get_contents($root.'/proc/self/mounts');
	if (!$mounted) file_put_contents($root.'/proc/self/mounts', preg_replace('/^tank\/apps .*\n/m', '', $table, -1, $gone));
	same($mounted ? null : 1, $gone ?? null, 'the mount table as the case needs it');
	file_put_contents(zfsmScheduleFile(), json_encode($record === null ? array($every) : array($every, $record)));
	mkdir($root.'/mnt/disk1/backup/tank_app9'.$at.'/2024-01-01_0000', 0755, true);
	$told = $said('tank/apps', 'tank/app9');
	exec('rm -rf '.escapeshellarg($root.'/mnt/disk1/backup/tank_app9'));
	$said('tank/app9', 'tank/apps');
	file_put_contents($root.'/proc/self/mounts', $table);
	return $told;
};
$apps = array('id' => 'a1a1a1a1', 'dataset' => 'tank/apps') + $base;
$dated = array('folder' => 'versions') + $apps;
$app9 = 'the folder copies of tank/app9 and below';
$copies = 'copies into /mnt/disk1/backup/tank_app9 from its next run';
same(array(array($app9 => 'its next run copies none of tank/app9, as the folder of tank/app9 holds dated versions, which a mirror could remove'), array($app9 => $copies), array($app9 => $copies)),
	array($renamed($apps, ''), $renamed($dated, ''), $renamed($apps, '', false)), 'its own, renamed into a place that holds dated versions');
$not = $copies.', but not tank/app9/kid2 and below, as the folder of tank/app9/kid2 holds dated versions, which a mirror could remove';
same(array(array($app9 => $not), array($app9 => $copies), array($app9 => $not), array('Copy Every Dataset to a Folder' => $not)),
	array($renamed($apps, '/kid2'), $renamed($dated, '/kid2'), $renamed($apps, '/kid2', false), $renamed(null, '/kid2')), 'and the place of one below it');
// One renamed to below another: nothing of the place of one beside it there.
file_put_contents(zfsmScheduleFile(), json_encode(array($every)));
mkdir($copy.'cache_appdata/deep/2024-01-01_0000', 0755, true);
$beside = $said('cache/a_b', 'cache/appdata/a_b');
$there = zfsmFolderPlanRefused($every, zfsmScheduleRead()['valid'], zfsmScheduleCoverRead($cfg, 5), zfsmFolderMounts());
rmdir($copy.'cache_appdata/deep/2024-01-01_0000');
$said('cache/appdata/a_b', 'cache/a_b');
same(array(array('Copy Every Dataset to a Folder' => 'copies into /mnt/disk1/backup/cache_appdata/a_b from its next run'), array('cache/appdata/deep' => ZFSM_FOLDER_MIRROR_NOT)), array($beside, $there), 'a rename to below another');
// One with its own into the folder, at its place in the copy above: that copy's next run removes the copy of the old name.
file_put_contents(zfsmScheduleFile(), json_encode(array($every, $deep)));
same(array('the folder copies of cache/deep and below' => 'copies into /mnt/disk1/backup/cache_deep from its next run'), $said('cache/appdata/deep', 'cache/deep'),
	'its own says where it goes, and not that its old copy stays');
// The copy above copies nothing there: a None, or Leave Out, keeps the copy of the old name.
mkdir($copy.'tank_apps/kid2', 0755, true);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('id' => 'f1f1f1f1', 'dataset' => 'tank/apps', 'every' => 'none', 'folder' => 'none') + $base, array('id' => 'f2f2f2f2', 'dataset' => 'tank/apps/kid2') + $base)));
same(array('the folder copies of tank/apps/kid3 and below' => 'copies into /mnt/disk1/backup/tank_apps/kid3 from its next run; the copy of the old name stays as it was until you remove it: '
	.'/mnt/disk1/backup/tank_apps/kid2'), $said('tank/apps/kid2', 'tank/apps/kid3'), 'one below a None says its old copy stays');
mkdir($copy.'tank_apps/kid3');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('leave_out' => array('apps')) + $every, array('id' => 'f2f2f2f2', 'dataset' => 'tank/apps/kid3') + $base)));
same(array('the folder copies of tank/apps/kid4 and below' => 'copies into /mnt/disk1/backup/tank_apps/kid4 from its next run; the copy of the old name stays as it was until you remove it: '
	.'/mnt/disk1/backup/tank_apps/kid3'), $said('tank/apps/kid3', 'tank/apps/kid4'), 'and one below Leave Out');

// Its own Dated versions at its place in the copy above: a mirror's runs leave them there, and one above of Dated versions leaves all.
$kid = array('id' => 'f2f2f2f2', 'folder' => 'versions') + $base;
$place = '/mnt/disk1/backup/tank_apps/';
foreach (array('mirror' => array('kid4', 'kid5', 'the dated versions of the old name were kept for you to remove'), 'versions' => array('kid5', 'kid6', 'the copy of the old name stays as it was until you remove it')) as $above => list($old, $new, $stays)) {
	mkdir($root.$place.$old.'/2026-01-01_0300', 0755, true);
	file_put_contents(zfsmScheduleFile(), json_encode(array(array('folder' => $above) + $every, array('dataset' => 'tank/apps/'.$old) + $kid)));
	same(array('the folder copies of tank/apps/'.$new.' and below' => 'copies into '.$place.$new.' from its next run; '.$stays.': '.$place.$old), $said('tank/apps/'.$old, 'tank/apps/'.$new), 'a rename below a copy above of '.$above);
}
// Destroyed: where its dated versions, complete or not, stay; nothing of a mirror, or of none made.
$destroyed = function($folder, $made) use ($root, $place, $every, $kid, $pool, $datasets) {
	exec('rm -rf '.escapeshellarg($root.$place.'kid7'));
	if ($made !== '') mkdir($root.$place.'kid7/'.$made, 0755, true);
	$pool('datasets', array_merge($datasets, array("tank/apps\tfilesystem", "tank/apps/kid7\tfilesystem")));
	file_put_contents(zfsmScheduleFile(), json_encode(array($every, array('dataset' => 'tank/apps/kid7', 'folder' => $folder) + $kid)));
	$answer = destroyDataset('tank/apps/kid7', 0);
	same(array(array(), array($every['id'])), array($answer['failed'], array_column(zfsmScheduleRead()['valid'], 'id')), 'destroyed, and its schedule removed');
	return $answer['said'] ?? null;
};
$stay = array('the folder copies of tank/apps/kid7 and below' => 'the dated versions of tank/apps/kid7 were kept for you to remove: '.$place.'kid7');
same(array($stay, $stay, null, null), array($destroyed('versions', '2026-01-01_0300'), $destroyed('versions', '2026-01-01_0300.part'), $destroyed('versions', ''), $destroyed('mirror', 'sub')), 'a destroy');
// Both folders of one with two; and Copy Every Dataset to a Folder's, but not for one below the top of a pool.
$gone = function($zdataset, $jobs) use ($pool, $datasets) {
	$pool('datasets', array_merge($datasets, array("tank/apps\tfilesystem", "tank/apps/kid7\tfilesystem", "tank/late\tfilesystem")));
	file_put_contents(zfsmScheduleFile(), json_encode($jobs));
	$answer = destroyDataset($zdataset, 0);
	same(array(), $answer['failed'], 'destroyed '.$zdataset);
	return $answer['said'] ?? null;
};
foreach (array($place.'kid7', '/mnt/disk2/b/tank_apps/kid7', '/mnt/disk2/b/tank_late') as $made) if (!is_dir($root.$made.'/2026-01-01_0300')) mkdir($root.$made.'/2026-01-01_0300', 0755, true);
$dated = array('dest' => '/mnt/disk2/b', 'folder' => 'versions') + $every;
$two = array(array('dataset' => 'tank/late') + $kid, array('id' => 'f3f3f3f3', 'dataset' => 'tank/late', 'dest' => '/mnt/disk2/b') + $kid);
mkdir($root.'/mnt/disk1/backup/tank_late/2026-01-01_0300', 0755, true);
$late = 'the dated versions of tank/late were kept for you to remove: ';
same(array(array('the folder copies of tank/late and below' => $late.'/mnt/disk1/backup/tank_late; '.$late.'/mnt/disk2/b/tank_late'), array('Copy Every Dataset to a Folder' => $late.'/mnt/disk2/b/tank_late'),
	array('the folder copies of tank/late and below' => $late.'/mnt/disk2/b/tank_late'), null),
	array($gone('tank/late', $two), $gone('tank/late', array($dated)), $gone('tank/late', array($two[1], $dated)), $gone('tank/apps/kid7', array($dated))), 'a destroy of one with two folders, in a copy of every dataset, or with both in one folder');

echo "folder_every_test passed\n";
