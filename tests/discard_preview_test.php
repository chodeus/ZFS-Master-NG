<?php
// Discard Preview, Keep as Dataset and Promote's refusal on snapshot previews (include/ZFSMPreview.php), made by Preview on the fake zfs's
// small pool (ZFSM_TEST_REPL_DIR); tests/preview_test.php covers Preview itself.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
// A process is started in a preview's folder below it.
zfsmTestScratch(ZFSM_PREVIEW_ROOT);

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-discard-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$previews = function() use ($read) { return array_values(preg_grep('/-preview-/', array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')))); };
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/kid\tfilesystem", "tank/plain\tfilesystem"));
$pool('marks', array("tank/data@b\t2\t2", "tank/data/kid@b\t5\t5"));
$pool('props', array());
$pool('holds', array());
// Schedules, on a root of the test's own; update_cron does nothing.
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/root/usr/local/sbin', 0700, true);
file_put_contents($work.'/root/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($work.'/root/usr/local/sbin/update_cron', 0755);
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
require_once __DIR__.'/fixtures/schedules_stored.php';
$schedule = function($id, $zdataset) { return array('id' => $id, 'dataset' => $zdataset, 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 2); };
$made = function($children) { return array_keys(zfsmSnapshotPreview('tank/data@b', $children, 1700000000)['succeeded']); };
$refused = function($zdataset) { $answer = zfsmDiscardPreview($zdataset); return $answer['succeeded'] ? 'discarded' : current($answer['failed']); };

// Promote: refused for a preview, which would take its origin's older snapshots; a plain clone can be.
same(array('tank/data-preview-b'), $made(false), 'a preview');
same(array(), cloneDatasetSnapshot('tank/data@b', 'tank/clone')['failed'], 'a plain clone by hand');
same(array('tank/data-preview-b' => 'Nothing was promoted: tank/data-preview-b is a snapshot preview: promoting it would move the older snapshots of its origin into it'),
	promoteDataset('tank/data-preview-b')['failed'], 'Promote refuses a preview');
same('', zfsmPreviewPromoteWhy('tank/clone'), 'and not a plain clone');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=1');
same(array('tank/clone' => "Nothing was promoted: tank/clone could not be read: cannot get property for 'tank/clone': Input/output error"), promoteDataset('tank/clone')['failed'],
	'an unread mark is no plain clone');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');

// Discard: only a preview's own set and its snapshots, once nothing uses them; each alone, deepest first.
same(array('tank/data-preview-b' => 0), zfsmDiscardPreview('tank/data-preview-b')['succeeded'], 'Discard removes a preview');
same(array(), $previews(), 'and nothing of it is left');
same('tank/clone', zfsmTestProp($work, 'tank/data@b', 'clones'), 'its origin lists only the clone made by hand now');
same(array('Nothing was discarded: tank/clone is not a snapshot preview', 'Nothing was discarded: tank/plain is not a snapshot preview', 'Nothing was discarded: tank/gone is gone',
	'Nothing was discarded: Invalid dataset name'), array($refused('tank/clone'), $refused('tank/plain'), $refused('tank/gone'), $refused('tank/bad name!')),
	'a plain clone, a dataset, one gone and a name that is none stay');
same(array('tank/data-preview-b'), $made(true), 'a preview with its child');
// Something of its own below keeps the set; Destroy is the way then.
runProcess('zfs', array('create', 'tank/data-preview-b/kid/mine'));
same('Nothing was discarded: tank/data-preview-b/kid/mine is below it, and Preview did not make it. Destroy removes them all', $refused('tank/data-preview-b'), 'a dataset made in a preview');
runProcess('zfs', array('destroy', 'tank/data-preview-b/kid/mine'));
// A clone made by hand inside it only inherits the mark.
runProcess('zfs', array('clone', 'tank/data@b', 'tank/data-preview-b/kid/hand'));
same('Nothing was discarded: tank/data-preview-b/kid/hand is below it, and Preview did not make it. Destroy removes them all', $refused('tank/data-preview-b'), 'a clone made by hand in a preview');
runProcess('zfs', array('destroy', 'tank/data-preview-b/kid/hand'));
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=1');
same("Nothing was discarded: tank/data-preview-b could not be read: cannot get property for 'tank/data-preview-b': Input/output error", $refused('tank/data-preview-b'), 'an unread set stays');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=partial');
same('Nothing was discarded: tank/data-preview-b could not be read: cannot iterate filesystems: Input/output error', $refused('tank/data-preview-b'), 'a read cut short stays');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
// Its snapshots (a recursive Take Snapshot makes them) go with it, unless one is held or cloned.
runProcess('zfs', array('snapshot', 'tank/data-preview-b/kid@mine'));
runProcess('zfs', array('hold', 'keep', 'tank/data-preview-b/kid@mine'));
same('Nothing was discarded: tank/data-preview-b/kid@mine is held, so it can\'t be removed', $refused('tank/data-preview-b'), 'a held snapshot in a preview');
runProcess('zfs', array('release', 'keep', 'tank/data-preview-b/kid@mine'));
runProcess('zfs', array('clone', 'tank/data-preview-b/kid@mine', 'tank/other'));
same('Nothing was discarded: tank/data-preview-b/kid@mine has a clone, tank/other; discard or destroy that first', $refused('tank/data-preview-b'), 'a cloned snapshot in a preview');
runProcess('zfs', array('destroy', 'tank/other'));
putenv('ZFSM_TEST_HELD_FAIL=1');
same("Nothing was discarded: The snapshots of tank/data-preview-b could not be read: cannot open 'tank/data-preview-b': Input/output error", $refused('tank/data-preview-b'), 'its snapshots unread');
putenv('ZFSM_TEST_HELD_FAIL');
// One in use stops the rest, named with what uses it; zfs decides, as a container that only sees the mount doesn't hold it.
$kid = ZFSM_PREVIEW_ROOT.'/tank/data-preview-b/kid';
mkdir($kid, 0700, true);
$sleeper = proc_open(array('sleep', '30'), array(), $pipes, $kid);
$pid = proc_get_status($sleeper)['pid'];
putenv('ZFSM_TEST_DESTROY_INUSE=tank/data-preview-b/kid');
same("cannot unmount '$kid': pool or dataset is busy. Using it now: process sleep (pid $pid) is using $kid. Stop what uses it, then try again. Discard Preview again removes what is left", $refused('tank/data-preview-b'), 'a process in the preview keeps it');
putenv('ZFSM_TEST_DESTROY_INUSE');
proc_terminate($sleeper);
proc_close($sleeper);
// Held by what the server can't see: zfs unmounts it first, so it is mounted again.
mkdir($work.'/root/proc/self', 0700, true);
file_put_contents($work.'/root/proc/self/mountinfo', '');
putenv('ZFSM_TEST_DESTROY_HELD=tank/data-preview-b/kid');
same(array("cannot destroy 'tank/data-preview-b/kid': dataset is busy. No process using it could be found; a reboot may clear a stale mount. Discard Preview again removes what is left", 'yes'),
	array($refused('tank/data-preview-b'), zfsmTestProp($work, 'tank/data-preview-b/kid', 'mounted')), 'one zfs unmounted and could not destroy is mounted again');
putenv('ZFSM_TEST_MOUNT_FAIL=tank/data-preview-b/kid');
same(array('tank/data-preview-b/kid' => "cannot mount '/mnt/tank/data-preview-b/kid': directory is not empty"), zfsmDiscardPreview('tank/data-preview-b')['said'] ?? null, 'or is said');
putenv('ZFSM_TEST_MOUNT_FAIL');
putenv('ZFSM_TEST_DESTROY_HELD');
// The child's folder, which zfs removes with it as its mountpoint is inherited; the top's is Discard's to remove.
rmdir($kid);
same(array('tank/data-preview-b', 'tank/data-preview-b/kid'), $previews(), 'its snapshot went first; the rest stays a preview');
// A destroy that fails stops there, and says how to finish.
runProcess('zfs', array('snapshot', 'tank/data-preview-b@two'));
@unlink($work.'/calls.log');
putenv('ZFSM_TEST_DESTROY_FAIL=tank/data-preview-b');
same("cannot destroy 'tank/data-preview-b': Input/output error. Discard Preview again removes what is left", $refused('tank/data-preview-b'), 'a failed destroy says what to do');
putenv('ZFSM_TEST_DESTROY_FAIL');
same(array('destroy tank/data-preview-b@two', 'destroy tank/data-preview-b/kid', 'destroy tank/data-preview-b'), array_values(preg_grep('/^destroy /', $read('calls.log'))),
	'each alone, a dataset\'s snapshots and the deepest first, no -r');
file_put_contents(zfsmScheduleFile(), json_encode(array($schedule('0a0a0a0a', 'tank/data-preview-b'), $schedule('0b0b0b0b', 'tank/data-preview-b/kid'), $schedule('0c0c0c0c', 'tank/plain'))));
same('discarded', $refused('tank/data-preview-b'), 'Discard again finishes it');
same(array('.', '..'), scandir(ZFSM_PREVIEW_ROOT), 'with the folder zfs keeps of the mountpoint set on it, so the next preview takes this name again, and the empty ones above it');
same(array('tank/plain'), array_column(zfsmTestStored(), 'dataset'), 'and the schedules of the set go with it');
same(array(), $previews(), 'nothing of the set left');

// A preview Preview could not undo: Discard removes it, as its words say.
putenv('ZFSM_TEST_CLONE_UNMOUNTED=tank/data-preview-b');
putenv('ZFSM_TEST_DESTROY_FAIL=tank/data-preview-b');
same(array('tank/data@b' => "tank/data-preview-b could not be mounted: cannot mount '/mnt/zfsm-preview/tank/data-preview-b': directory is not empty; filesystem successfully created, but not mounted. "
	."tank/data-preview-b could not be removed (cannot destroy 'tank/data-preview-b': Input/output error): Discard Preview on Main removes it"),
	zfsmSnapshotPreview('tank/data@b', false, 1700000001)['failed'], 'what can\'t be undone is named');
putenv('ZFSM_TEST_CLONE_UNMOUNTED');
putenv('ZFSM_TEST_DESTROY_FAIL');
same('discarded', $refused('tank/data-preview-b'), 'and Discard removes it');

// A mark set by hand on a dataset that is no clone: never discarded.
runProcess('zfs', array('set', 'zfs.master:preview=1', 'tank/plain'));
same('Nothing was discarded: tank/plain is not a snapshot preview', $refused('tank/plain'), 'a dataset of its own with the mark');

// Keep as Dataset: the mark off the preview and each below it with its own, deepest first and the top last; it stays mounted where it is,
// a clone of its snapshot, and the runs take it and what is below it.
$kept = function($zdataset) { $answer = zfsmKeepPreview($zdataset); return $answer['succeeded'] ? current($answer['succeeded']) : current($answer['failed']); };
$runsSay = function($zdataset) { return zfsmScheduleSnapshotNot($zdataset, zfsmScheduleCoverRead(array('snap_prefix' => '', 'snap_pattern' => 'YmdHis'), 10)); };
same(array('tank/data-preview-b'), $made(true), 'a preview with its child, to keep');
runProcess('zfs', array('create', 'tank/data-preview-b/kid/mine'));
same('tank/data-preview-b/kid/mine is a snapshot preview. Scheduled snapshots and copies skip it', $runsSay('tank/data-preview-b/kid/mine'), 'one made by hand in it is skipped too, by the mark it inherits');
@unlink($work.'/calls.log');
same('Kept as a regular dataset; its mountpoint stays /mnt/zfsm-preview/tank/data-preview-b. Schedules and Replicate no longer leave it out. '
	.'Snapshots to keep can\'t remove the snapshot it was made from, tank/data@b, while it is there.', $kept('tank/data-preview-b'), 'Keep says where it stays and which snapshot stays');
same(array('inherit zfs.master:preview tank/data-preview-b/kid', 'inherit zfs.master:preview tank/data-preview-b'), array_values(preg_grep('/^inherit /', $read('calls.log'))),
	'each that has its own mark, the deepest first');
same(array('-', '-', '/mnt/zfsm-preview/tank/data-preview-b', 'tank/data@b'), array(zfsmTestProp($work, 'tank/data-preview-b', 'zfs.master:preview'),
	zfsmTestProp($work, 'tank/data-preview-b/kid', 'zfs.master:preview'), zfsmTestProp($work, 'tank/data-preview-b', 'mountpoint'), zfsmTestProp($work, 'tank/data-preview-b', 'origin')),
	'no mark left; its mountpoint and origin stay');
same(array('', '', ''), array($runsSay('tank/data-preview-b'), $runsSay('tank/data-preview-b/kid'), $runsSay('tank/data-preview-b/kid/mine')), 'the runs take it and all below it');
same(array('Nothing was discarded: tank/data-preview-b is not a snapshot preview', '', 'Nothing was kept: tank/data-preview-b is not a snapshot preview'),
	array($refused('tank/data-preview-b'), zfsmPreviewPromoteWhy('tank/data-preview-b'), $kept('tank/data-preview-b')), 'kept, it is no preview: no Discard, Promote can, no second Keep');
same(array('Nothing was kept: tank/clone is not a snapshot preview', 'Nothing was kept: tank/plain is not a snapshot preview', 'Nothing was kept: tank/gone is gone',
	'Nothing was kept: Invalid dataset name'), array($kept('tank/clone'), $kept('tank/plain'), $kept('tank/gone'), $kept('tank/bad name!')),
	'a plain clone, a dataset with the mark set by hand, one gone and a name that is none');
same('1', zfsmTestProp($work, 'tank/plain', 'zfs.master:preview'), 'and the refused keep their mark');
// One that fails stops there, the top still marked, so its menu still offers Keep; Keep again finishes it.
same(array('tank/data-preview-b-2'), $made(true), 'another preview with its child');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=1');
same("Nothing was kept: tank/data-preview-b-2 could not be read: cannot get property for 'tank/data-preview-b-2': Input/output error", $kept('tank/data-preview-b-2'), 'an unread set keeps nothing');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=partial');
same('Nothing was kept: tank/data-preview-b-2 could not be read: cannot iterate filesystems: Input/output error', $kept('tank/data-preview-b-2'), 'nor one read cut short');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL=mark');
same("Nothing was kept: tank could not be read: cannot get property for 'tank': Input/output error", $kept('tank/data-preview-b-2'), 'nor one whose mark above is unread');
putenv('ZFSM_TEST_PREVIEW_GET_FAIL');
// Inside another preview it would inherit that one's mark: the runs would still skip it, and Discard of the top would refuse it.
same('Nothing was kept: tank/data-preview-b-2/kid is inside a snapshot preview. Keep as Dataset on the preview at the top keeps it with the rest', $kept('tank/data-preview-b-2/kid'),
	'a preview inside another keeps nothing');
putenv('ZFSM_TEST_INHERIT_FAIL=tank/data-preview-b-2/kid');
same(array('tank/data-preview-b-2/kid' => "cannot inherit zfs.master:preview for 'tank/data-preview-b-2/kid': permission denied. Keep as Dataset again finishes it"),
	zfsmKeepPreview('tank/data-preview-b-2')['failed'], 'a failed one is named, with how to finish');
putenv('ZFSM_TEST_INHERIT_FAIL');
same(array('1700000000', '1700000000'), array(zfsmTestProp($work, 'tank/data-preview-b-2', 'zfs.master:preview'), zfsmTestProp($work, 'tank/data-preview-b-2/kid', 'zfs.master:preview')),
	'and nothing after it lost its mark');
same(true, strpos($kept('tank/data-preview-b-2'), 'Kept as a regular dataset') === 0, 'Keep again finishes it');
same(array('-', '-'), array(zfsmTestProp($work, 'tank/data-preview-b-2', 'zfs.master:preview'), zfsmTestProp($work, 'tank/data-preview-b-2/kid', 'zfs.master:preview')), 'no mark left');

// Destroy, as Discard's refusal says to: a folder stands in for the one zfs keeps of the mountpoint set on it.
$folder = ZFSM_PREVIEW_ROOT.'/tank/data-preview-b-2';
mkdir($folder, 0700, true);
putenv('ZFSM_TEST_DESTROY_FAIL=tank/data-preview-b-2');
same(array(1, true), array(count(destroyDataset('tank/data-preview-b-2', 1)['failed']), is_dir($folder)), 'a Destroy that fails leaves its folder');
putenv('ZFSM_TEST_DESTROY_FAIL');
same(array(array(), array('.', '..')), array(destroyDataset('tank/data-preview-b-2', 1)['failed'], scandir(ZFSM_PREVIEW_ROOT)), 'one that works takes it, and the empty one above it');

// A folder in the files of a kept preview stays when a dataset of its name below it goes: one mounted nowhere, or one only inheriting its path.
$folder = ZFSM_PREVIEW_ROOT.'/tank/data-preview-b/cache';
foreach (array('mountpoint=none', 'canmount=off') as $set) {
	@mkdir($folder, 0700, true);
	runProcess('zfs', array('create', 'tank/data-preview-b/cache'));
	runProcess('zfs', array('set', $set, 'tank/data-preview-b/cache'));
	same(array(array(), true), array(destroyDataset('tank/data-preview-b/cache', 0)['failed'], is_dir($folder)), 'the folder stays, the dataset with '.$set.' gone');
}
exec('rm -r '.escapeshellarg(ZFSM_PREVIEW_ROOT.'/tank'));
// A link on the way is not followed out of the root.
mkdir($work.'/elsewhere/empty', 0700, true);
symlink($work.'/elsewhere', ZFSM_PREVIEW_ROOT.'/link');
zfsmPreviewTidy(ZFSM_PREVIEW_ROOT.'/link/empty');
same(true, is_dir($work.'/elsewhere/empty'), 'a folder reached over a link stays');
unlink(ZFSM_PREVIEW_ROOT.'/link');

// The root goes too where it is a plain folder, as on a server (here it is a mount): in a process of its own, with the root in $work.
$tidied = function($folders) use ($work) {
	foreach ($folders as $folder) mkdir($work.'/mnt/root/'.$folder, 0700, true);
	exec(escapeshellarg(PHP_BINARY).' -d display_errors=0 -r '.escapeshellarg('define("ZFSM_PREVIEW_ROOT", $argv[1]); require $argv[2]; zfsmPreviewTidy(zfsmPreviewMountpoint("tank/a"));')
		.' '.escapeshellarg($work.'/mnt/root').' '.escapeshellarg(realpath(__DIR__.'/../zfs.master/backend/ZFSMOperations.php')).' 2>/dev/null');
	exec('cd '.escapeshellarg($work).' && find mnt | sort', $left);
	return $left;
};
same(array('mnt', 'mnt/root', 'mnt/root/tank', 'mnt/root/tank/b'), $tidied(array('tank/a', 'tank/b')), 'another preview\'s folder stays, with those above it');
rmdir($work.'/mnt/root/tank/b');
same(array('mnt'), $tidied(array('tank/a')), 'the last one\'s takes the pool\'s and the root, and nothing above the root');

echo "discard preview tests passed\n";

// A property of $name in the fake pool, as it keeps it; '-' when unset.
function zfsmTestProp($work, $name, $property) {
	foreach (file($work.'/pool/props', FILE_IGNORE_NEW_LINES) as $line) {
		$parts = explode("\t", $line);
		if ($parts[0] === $name && $parts[1] === $property) return $parts[2];
	}
	return '-';
}
