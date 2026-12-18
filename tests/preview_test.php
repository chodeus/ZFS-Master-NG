<?php
// Snapshot Preview (include/ZFSMPreview.php): its clones, child datasets and undo, and the runs that skip a preview; through the real cover
// read and the fake zfs's small pool (ZFSM_TEST_REPL_DIR). tests/discard_preview_test.php covers Discard Preview and Promote.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// A folder is made where a preview would mount.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-preview-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$datasets = function() use ($read) { return array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')); };
$previews = function() use ($datasets) { return array_values(preg_grep('/-preview-/', $datasets())); };
$clones = function() use ($read) { return array_values(preg_grep('/^clone /', $read('calls.log'))); };
$colon = 'by-hand_01:00:01';
$long = str_repeat('x', 240);
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/data/kid/deep\tfilesystem", "tank/data/nob\tfilesystem",
	"tank/data/nob/under\tfilesystem", "tank/data/vol\tvolume", "tank/data/shut\tfilesystem", "tank/data/layer\tfilesystem", "tank/plain\tfilesystem", "backup\tfilesystem", "backup/copy\tfilesystem"));
$pool('marks', array("tank@b\t1\t1", "tank/data@b\t2\t2", "tank/data@$colon\t3\t3", "tank/data@$long\t4\t4", "tank/data/kid@b\t5\t5", "tank/data/kid/deep@b\t6\t6",
	"tank/data/nob/under@b\t7\t7", "tank/data/vol@b\t8\t8", "tank/data/shut@b\t10\t10", "tank/data/layer@b\t11\t11", "backup/copy@b\t9\t9"));
$pool('props', array("backup\treadonly\ton", "backup/copy\treadonly\ton", "tank/data/shut\tencryption\taes-256-gcm", "tank/data/shut\tkeystatus\tunavailable",
	"tank/data/layer\tmountpoint\tlegacy"));
$pool('holds', array());
$ready = function($clone) { return array($clone => 'Preview ready at /mnt/zfsm-preview/'.$clone.'. Discard it from Main when you are done.'); };

// One dataset: marked when made, mounted at its own name, writable; a second takes -2, and a colon becomes a hyphen.
same(array('succeeded' => $ready('tank/data-preview-b'), 'failed' => array(), 'path' => '/mnt/zfsm-preview/tank/data-preview-b', 'left' => array()),
	zfsmSnapshotPreview('tank/data@b', false, 1700000000), 'a preview of tank/data@b is ready at its path');
same(array('clone -o zfs.master:preview=1700000000 -o mountpoint=/mnt/zfsm-preview/tank/data-preview-b -o readonly=off tank/data@b tank/data-preview-b'), $clones(),
	'one zfs clone, its mark, mountpoint and Read Only off set as it is made');
same(array('tank/data-preview-b-2'), array_keys(zfsmSnapshotPreview('tank/data@b', true, 1700000001)['succeeded']), 'a name taken: -2');
// A renamed preview keeps its mountpoint: a path in use is taken too.
mkdir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b-3', 0700, true);
same($ready('tank/data-preview-b-4'), zfsmSnapshotPreview('tank/data@b', false, 1700000001)['succeeded'], 'a path in use: the next name');
rmdir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b-3');
same($ready('tank/data-preview-by-hand_01-00-01'), zfsmSnapshotPreview('tank/data@'.$colon, false, 1700000002)['succeeded'], 'no colon of the snapshot\'s name in its path, for Docker');
same($ready('tank/tank-preview-b'), zfsmSnapshotPreview('tank@b', false, 1700000003)['succeeded'], 'a pool\'s own dataset: its preview goes below it');
same($ready('backup/copy-preview-b'), zfsmSnapshotPreview('backup/copy@b', false, 1700000004)['succeeded'], 'a copy\'s preview, below a Read Only dataset');

// The runs skip every preview, by its own mark; a plain clone and the dataset it came from are still taken.
same('', cloneDatasetSnapshot('tank/data@b', 'tank/clone')['failed'] ? 'failed' : '', 'a plain clone by hand');
$listed = zfsmScheduleCoverRead(array('snap_prefix' => '', 'snap_pattern' => 'YmdHis'), 10);
$rows = zfsmScheduleListed($listed)[0];
same(array('off', false), array($rows['backup/copy-preview-b'][0], $rows['tank/clone'][3]), 'the copy\'s preview is writable; a plain clone is no preview');
same('tank/data-preview-b is a snapshot preview. Scheduled snapshots and copies skip it', zfsmScheduleSnapshotNot('tank/data-preview-b', $listed), 'a run skips a preview');
same(array('', ''), array(zfsmScheduleSnapshotNot('tank/clone', $listed), zfsmScheduleSnapshotNot('tank/data', $listed)), 'and takes a plain clone and its origin');
$every = array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 2);
same(array(), preg_grep('/-preview-/', zfsmScheduleCovered($listed, $every, array($every))[0]['tank'] ?? array()), 'Snapshot Every Dataset leaves tank\'s previews out');
same(true, in_array('tank/clone', zfsmScheduleCovered($listed, $every, array($every))[0]['tank'] ?? array(), true), 'and takes the plain clone');
same(array(false, true), array(zfsmTakeOverLifts('tank/x', array('off', '/mnt/tank/x', true, true)), zfsmTakeOverLifts('tank/x', array('off', '/mnt/tank/x', true, false))),
	'Take Over lifts Sanoid\'s snapshots, never a preview');

// What Preview made can go again: the undo's removal, deepest first. The folder zfs's mount made for one stands in for it.
mkdir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b', 0700, true);
same(array('stopped' => null, 'why' => ''), zfsmPreviewRemove($previews()), 'every preview removed');
same(array(), $previews(), 'nothing of them left');
same(false, is_dir(ZFSM_PREVIEW_ROOT.'/tank/data-preview-b'), 'nor the folder zfs leaves of a mountpoint set on it, so its name is free again');
same('tank/clone', zfsmTestProp($work, 'tank/data@b', 'clones'), 'their origin no longer lists them');

// Child datasets: each below with the snapshot whose datasets above it are in; the rest named.
@unlink($work.'/calls.log');
same(array('succeeded' => $ready('tank/data-preview-b'), 'failed' => array(), 'path' => '/mnt/zfsm-preview/tank/data-preview-b',
	'left' => array('tank/data/layer' => 'mounted legacy', 'tank/data/nob' => 'no snapshot b', 'tank/data/nob/under' => 'a dataset above it is left out', 'tank/data/shut' => 'locked',
	'tank/data/vol' => 'a volume')),
	zfsmSnapshotPreview('tank/data@b', true, 1700000005), 'the children that have b, the rest left out with why');
same(array('clone -o zfs.master:preview=1700000005 -o mountpoint=/mnt/zfsm-preview/tank/data-preview-b -o readonly=off tank/data@b tank/data-preview-b',
	'clone -o zfs.master:preview=1700000005 tank/data/kid@b tank/data-preview-b/kid', 'clone -o zfs.master:preview=1700000005 tank/data/kid/deep@b tank/data-preview-b/kid/deep'),
	$clones(), 'parents first; children mount inside the preview');
$rows = zfsmScheduleListed(zfsmScheduleCoverRead(array(), 10))[0];
same(array('/mnt/zfsm-preview/tank/data-preview-b/kid/deep', true), array($rows['tank/data-preview-b/kid/deep'][1], $rows['tank/data-preview-b/kid/deep'][3]), 'a child preview is skipped too');
zfsmPreviewRemove($previews());

// A clone that fails, or one that does not mount (zfs clone still exits 0), leaves nothing made.
putenv('ZFSM_TEST_CLONE_FAIL=tank/data-preview-b/kid/deep');
same(array('tank/data@b' => "tank/data-preview-b/kid/deep could not be set up: cannot create 'tank/data-preview-b/kid/deep': out of space. Nothing was kept"),
	zfsmSnapshotPreview('tank/data@b', true, 1700000006)['failed'], 'a failed clone undoes the set');
putenv('ZFSM_TEST_CLONE_FAIL');
same(array(), $previews(), 'nothing kept of a failed clone');
// One whose read after a failed clone fails is tried too; gone, it is no failure.
putenv('ZFSM_TEST_LIST_FAIL=tank/data-preview-b/kid/deep');
putenv('ZFSM_TEST_CLONE_FAIL=tank/data-preview-b/kid/deep');
@unlink($work.'/calls.log');
same(array('tank/data@b' => "tank/data-preview-b/kid/deep could not be set up: cannot create 'tank/data-preview-b/kid/deep': out of space. Nothing was kept"),
	zfsmSnapshotPreview('tank/data@b', true, 1700000006)['failed'], 'a clone not there, though unread');
same(array('destroy tank/data-preview-b/kid/deep', 'destroy tank/data-preview-b/kid', 'destroy tank/data-preview-b'), array_values(preg_grep('/^destroy /', $read('calls.log'))),
	'its destroy tried, then the rest');
putenv('ZFSM_TEST_CLONE_FAIL');
putenv('ZFSM_TEST_LIST_FAIL');
same(array(), $previews(), 'nothing kept of it');
putenv('ZFSM_TEST_CLONE_UNMOUNTED=tank/data-preview-b/kid');
same(array('tank/data@b' => "tank/data-preview-b/kid could not be mounted: cannot mount '/mnt/zfsm-preview/tank/data-preview-b/kid': directory is not empty; filesystem successfully created, but not mounted. Nothing was kept"),
	zfsmSnapshotPreview('tank/data@b', true, 1700000007)['failed'], 'one not mounted undoes the set');
same(array(), $previews(), 'nothing kept of an unmounted one');
// Before OpenZFS 2.4 zfs clone exits 1 then, its clone made: that goes too.
putenv('ZFSM_TEST_CLONE_OLD=1');
same(array('tank/data@b' => "tank/data-preview-b/kid could not be set up: cannot mount '/mnt/zfsm-preview/tank/data-preview-b/kid': directory is not empty; filesystem successfully created, but not mounted. Nothing was kept"),
	zfsmSnapshotPreview('tank/data@b', true, 1700000007)['failed'], 'one not mounted on an older OpenZFS undoes the set');
same(array(), $previews(), 'nothing kept of it');
putenv('ZFSM_TEST_CLONE_UNMOUNTED=tank/data-preview-b');
same(array('tank/data@b' => "tank/data-preview-b could not be set up: cannot mount '/mnt/zfsm-preview/tank/data-preview-b': directory is not empty; filesystem successfully created, but not mounted. Nothing was kept"),
	zfsmSnapshotPreview('tank/data@b', false, 1700000007)['failed'], 'the top not mounted on an older OpenZFS');
same(array(), $previews(), 'nothing kept of the top');
putenv('ZFSM_TEST_CLONE_OLD');
putenv('ZFSM_TEST_CLONE_UNMOUNTED');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=mounted');
same(array('tank/data@b' => 'Whether the preview is mounted could not be read: cannot get property: Input/output error. Nothing was kept'),
	zfsmSnapshotPreview('tank/data@b', false, 1700000007)['failed'], 'mounted unread undoes it');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
same(array(), $previews(), 'nothing kept when mounted is unread');
// A removal that fails stops the undo there, and names what stays.
putenv('ZFSM_TEST_CLONE_UNMOUNTED=tank/data-preview-b/kid');
putenv('ZFSM_TEST_DESTROY_FAIL=tank/data-preview-b/kid/deep');
same(array('tank/data@b' => "tank/data-preview-b/kid could not be mounted: cannot mount '/mnt/zfsm-preview/tank/data-preview-b/kid': directory is not empty; filesystem successfully created, but not mounted. "
	."tank/data-preview-b/kid/deep could not be removed (cannot destroy 'tank/data-preview-b/kid/deep': Input/output error): Discard Preview on Main removes it"),
	zfsmSnapshotPreview('tank/data@b', true, 1700000008)['failed'], 'what can\'t be undone is named');
same(array('tank/data-preview-b', 'tank/data-preview-b/kid', 'tank/data-preview-b/kid/deep'), $previews(), 'the undo stopped at it');
putenv('ZFSM_TEST_CLONE_UNMOUNTED');
putenv('ZFSM_TEST_DESTROY_FAIL');
zfsmPreviewRemove($previews());
// Refused before anything is made: a volume, a snapshot or dataset gone, a name past ZFS's 255.
@unlink($work.'/calls.log');
$why = function($snapshot) { return zfsmSnapshotPreview($snapshot, true, 1700000009)['failed'][$snapshot] ?? 'made'; };
same(array('tank/data/vol is a volume, with no files to look through. Clone copies a volume', 'tank/data@gone is gone', 'tank/none is gone',
	'The preview of tank/data@'.$long.' would be named tank/data-preview-'.$long.', longer than the 255 characters ZFS allows'),
	array($why('tank/data/vol@b'), $why('tank/data@gone'), $why('tank/none@b'), $why('tank/data@'.$long)), 'each refused, saying why');
same('Invalid snapshot name', $why('tank/data'), 'a name that is none');
runProcess('zfs', array('set', 'encryption=aes-256-gcm', 'tank/data'));
runProcess('zfs', array('set', 'keystatus=unavailable', 'tank/data'));
same('tank/data is locked. Unlock it first', $why('tank/data@b'), 'a locked dataset');
runProcess('zfs', array('inherit', 'keystatus', 'tank/data'));
runProcess('zfs', array('inherit', 'encryption', 'tank/data'));
putenv('ZFSM_TEST_TREE_PARTIAL=tank/data/kid');
same('tank/data could not be read: cannot iterate filesystems: Input/output error', $why('tank/data@b'), 'a child read cut short, though zfs exits 0');
putenv('ZFSM_TEST_TREE_PARTIAL');
file_put_contents($work.'/pool/unread', 'tank');
same("tank could not be read: cannot open 'tank': Input/output error", $why('tank/data@b'), 'the names beside it unread');
unlink($work.'/pool/unread');
// 99 names taken: the 100th is refused.
$beside = array_map(function($try) { return "tank/data-preview-b".($try === 1 ? '' : '-'.$try)."\tfilesystem"; }, range(1, 99));
file_put_contents($work.'/pool/datasets', implode("\n", $beside)."\n", FILE_APPEND);
same('Every preview name of tank/data@b is taken, up to -99. Discard some first', $why('tank/data@b'), 'every name taken');
file_put_contents($work.'/pool/datasets', implode("\n", array_diff($read('pool/datasets'), $beside))."\n");
file_put_contents($work.'/pool/unread', 'tank/data/kid@b');
same("The snapshots of tank/data could not be read: cannot open 'tank/data/kid@b': Input/output error", $why('tank/data@b'), 'a snapshot unread is no snapshot missing');
unlink($work.'/pool/unread');
same(array(), $clones(), 'and no clone run');
echo "preview tests passed\n";

// A property of $name in the fake pool, as it keeps it; '-' when unset.
function zfsmTestProp($work, $name, $property) {
	foreach (file($work.'/pool/props', FILE_IGNORE_NEW_LINES) as $line) {
		$parts = explode("\t", $line);
		if ($parts[0] === $name && $parts[1] === $property) return $parts[2];
	}
	return '-';
}
