<?php
// zfs rewrite through the real runProcess and scripts/rewrite.php, with the fake zfs, zpool and notify.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

// The progress feed the row reads.
$GLOBALS['zfsm_feed'] = array();
function publish($channel, $message) {
	$sent = json_decode($message, true);
	// An array stop's SIGUSR1, as it lands with this message, when a test arms it.
	if ($sent['op'] === ($GLOBALS['zfsm_stop_at'] ?? '')) $GLOBALS['zfsm_stopping'] = true;
	if ($sent['op'] === 'rewrite_progress') list($GLOBALS['zfsm_kept_then'], $GLOBALS['zfsm_told']) = array(zfsmRewriteLast(zfsmJobLockFile('tank/data', 'rewrite'), 'tank/data'), $sent['data']);
	if ($sent['op'] === 'rewrite_start' && isset($GLOBALS['zfsm_at_start'])) $GLOBALS['zfsm_at_start']($sent['data']['dataset']);
	$GLOBALS['zfsm_feed'][] = $sent['op'].(isset($sent['data']['files']) ? ' '.$sent['data']['files'] : '');
}

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-rewrite-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work, 0700);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
mkdir($work.'/data');
putenv('ZFSM_TEST_DATASET_MOUNT='.$work.'/data');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
// The fakes beside this system's own stdbuf, which the rewrite runs zfs through.
mkdir($work.'/bin');
foreach (array('zfs', 'zpool') as $name) {
	copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$name, $work.'/bin/'.$name);
	chmod($work.'/bin/'.$name, 0755);
}
symlink('/usr/bin/stdbuf', $work.'/bin/stdbuf');
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
// zfsnotify runs <docroot>/plugins/dynamix/scripts/notify: point it at the fake.
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
putenv('ZFSM_TEST_REWRITE_LOG='.$work.'/rewrite.log');
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'rewrite.log') as $name) @unlink($work.'/'.$name); $GLOBALS['zfsm_feed'] = array(); };

// One time limit for every command in it: a sooner one already set stays, and nothing is left set afterwards.
$left = function() { return $GLOBALS['zfsm_inventory_deadline'] - microtime(true); };
$inner = zfsmWithDeadline(60, function() use ($left) { return zfsmWithDeadline(5, $left); });
$outer = zfsmWithDeadline(1, function() use ($left) { return zfsmWithDeadline(60, $left); });
same(array(true, true, false), array($inner > 4 && $inner <= 5, $outer <= 1, isset($GLOBALS['zfsm_inventory_deadline'])), 'the sooner limit wins, and none is left set');
// A stuck zfs times out instead of holding up its caller; the Main page reads that as no Rewrite Files (unraid_compat_check).
putenv('ZFSM_TEST_REWRITE_HANG=1');
$began = microtime(true);
try {
	$probe = zfsmWithDeadline(1, 'zfsmRewriteAvailable') ? 'available' : 'unavailable';
} catch (RuntimeException $error) {
	$probe = $error->getMessage();
}
same(array('zfs timed out', true), array($probe, microtime(true) - $began < 4), 'a stuck probe gives up after its limit');
putenv('ZFSM_TEST_REWRITE_HANG');

// Only OpenZFS 2.4+ has the command; older ones answer "unrecognized command".
same(true, zfsmRewriteAvailable(), 'OpenZFS 2.4 has zfs rewrite');
putenv('ZFSM_TEST_NO_REWRITE=1');
same(false, zfsmRewriteAvailable(), 'an older OpenZFS has no zfs rewrite');
same(array('can_proceed' => false, 'error' => 'zfs rewrite needs OpenZFS 2.4 or later', 'last' => null), zfsmRewritePreview('tank/data'), 'the dialog says why it can\'t run');
putenv('ZFSM_TEST_NO_REWRITE');

// Files are reached through the mountpoint: a volume, an unmounted dataset or a missing folder has none to rewrite.
same(array('tank/data', $work.'/data'), zfsmRewriteTarget('tank/data'), 'a mounted filesystem rewrites its mountpoint');
same('Only an existing filesystem dataset has files to rewrite', zfsmRewriteTarget('tank/vol'), 'a volume has no files');
same('Only an existing filesystem dataset has files to rewrite', zfsmRewriteTarget('../tank'), 'an invalid name is refused');
putenv('ZFSM_TEST_MOUNTED=no');
same("The dataset is not mounted, so its files can't be reached", zfsmRewriteTarget('tank/data'), 'an unmounted dataset is refused');
putenv('ZFSM_TEST_MOUNTED');
putenv('ZFSM_TEST_READONLY=on');
same(array('can_proceed' => false, 'error' => "The dataset is Read Only, so its files can't be rewritten", 'last' => null), zfsmRewritePreview('tank/data'), 'a Read Only dataset is refused before it starts');
putenv('ZFSM_TEST_READONLY');
putenv('ZFSM_TEST_DATASET_MOUNT='.$work.'/gone');
same('The dataset has no mountpoint to reach its files', zfsmRewriteTarget('tank/data'), 'a mountpoint that is not there is refused');
putenv('ZFSM_TEST_DATASET_MOUNT='.$work.'/data');

// -P needs the pool's physical_rewrite feature; its state tells the dialog whether a first -P would turn it on for good.
foreach (array('enabled' => 'enabled', 'active' => 'active', 'disabled' => '', '' => '') as $feature => $state) {
	putenv('ZFSM_TEST_PHYSICAL'.($feature === '' ? '' : '='.$feature));
	same($state, zfsmRewriteFeature('tank'), 'physical_rewrite '.($feature === '' ? 'unknown' : $feature));
}
putenv('ZFSM_TEST_USEDBYSNAPSHOTS=1073741824');
putenv('ZFSM_TEST_PHYSICAL=enabled');
same(array('can_proceed' => true, 'dataset' => 'tank/data', 'folder' => false, 'physical_feature' => 'enabled', 'snapshot_space' => 1073741824, 'last' => null), zfsmRewritePreview('tank/data'), 'the dialog gets the snapshot space and the feature\'s state, and no last rewrite before the first');
putenv('ZFSM_TEST_USEDBYSNAPSHOTS=fail');
same(null, zfsmRewritePreview('tank/data')['snapshot_space'], 'a snapshot space that could not be read is not shown as 0 B');
putenv('ZFSM_TEST_USEDBYSNAPSHOTS=1073741824');

// A run: the dataset's own files (-r -x), each counted (-v), -P only when asked; progress on the row and a notification at the end.
$reset();
putenv('ZFSM_TEST_REWRITE_FILES=5');
putenv('ZFSM_TEST_AVAILABLE=1319413953331 1539316278886');
putenv('ZFSM_TEST_SYNCED='.$work.'/synced');
same(0, zfsmRunRewrite('tank/data', true), 'a rewrite that worked returns 0');
same(array('rewrite -r -x -v -P '.$work.'/data'), $read('rewrite.log'), 'asked for, -P is used where the pool has the feature');
same(array('rewrite_start', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'the row hears when it starts and stops');
same(array('normal: Rewrite of tank/data finished: 5 files rewritten. Free space: 1.2 TiB before, 1.4 TiB now'), $read('notify-detail.log'), 'the notification says how many files, and the free space once the pool has written it all');
$last = function() { return zfsmRewritePreview('tank/data')['last']; };
$kept = $last();
same(array('at_text' => zfsmTime($kept['at']), 'at' => $kept['at'], 'ended' => 'finished', 'files' => 5, 'failed' => 0, 'list' => array(), 'why' => '', 'free' => array(1319413953331, 1539316278886)), $kept, 'the dialog can show it again');
same(true, abs(time() - $kept['at']) < 10, 'with its time');
// In Unraid's units when Settings picks them; one that can't be read after the run says nothing.
$GLOBALS['zfsm_root'] = $work.'/settings';
mkdir($work.'/settings/boot/config/plugins/zfs.master', 0700, true);
mkdir($work.'/settings/var/log', 0700, true);
file_put_contents($work.'/settings/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\nsize_units=\"decimal\"\n");
$reset();
unlink($work.'/synced');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_SYNC_FAIL=1');
unlink($work.'/synced');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_SYNC_FAIL');
unset($GLOBALS['zfsm_root']);
same(array('normal: Rewrite of tank/data finished: 5 files rewritten. Free space: 1.32 TB before, 1.54 TB now', 'normal: Rewrite of tank/data finished: 5 files rewritten'), $read('notify-detail.log'), 'the free space in Settings\' units, and none that the pool has yet to write');
same(null, $last()['free'], 'nor in the dialog');
putenv('ZFSM_TEST_AVAILABLE');
putenv('ZFSM_TEST_SYNCED');
same(false, zfsmJobRunning(zfsmJobLockFile('tank/data', 'rewrite')), 'a finished run releases its lock');
same(true, is_file(zfsmJobLockFile('tank/data', 'rewrite')), 'and keeps its lock file, so a later run locks the same one');
$reset();
zfsmRunRewrite('tank/data', false);
same(array('rewrite -r -x -v '.$work.'/data'), $read('rewrite.log'), 'not asked for, no -P even where the pool has the feature');

// A long run tells the row every 2 seconds how many files are done.
$reset();
putenv('ZFSM_TEST_REWRITE_PAUSE=3');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_PAUSE');
same(array('rewrite_start', 'rewrite_progress 1', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'a run longer than 2 seconds reports the files done so far, though zfs holds its lines back in a pipe');
same(null, $GLOBALS['zfsm_kept_then'], 'and the run before it is no longer kept, so one that is killed leaves no old list');

// Its files are counted first, as zfs rewrite goes through them: hidden ones and folders' too, no link, .zfs or what is mounted there.
$put = function($name, $bytes) use ($work) { @mkdir(dirname($work.'/data/'.$name), 0700, true); ftruncate(fopen($work.'/data/'.$name, 'w'), $bytes); };
foreach (array('file0' => 40 << 20, 'a b/.hidden' => 59 << 20, "file1" => 1 << 20, '.zfs/snapshot/x' => 7 << 20) as $name => $bytes) $put($name, $bytes);
symlink('file0', $work.'/data/link');
mkdir($work.'/data/mounted');
exec('mount -t tmpfs tmpfs '.escapeshellarg($work.'/data/mounted'), $none, $mounted);
same(0, $mounted, 'a file system mounted in the folder');
$put('mounted/other', 5 << 20);
$total = zfsmRewriteTotal($work.'/data', 'tank/data');
exec('umount '.escapeshellarg($work.'/data/mounted'));
same(array('bytes' => 100 << 20, 'big' => array()), $total, 'the bytes to rewrite');
// The row then has the bytes: of each file done its size, and of the one in work what zfs has read since.
$reset();
$GLOBALS['zfsm_root'] = $work.'/progress';
mkdir($work.'/progress/var/log', 0700, true);
putenv('ZFSM_TEST_PROC='.$work.'/progress/proc');
putenv('ZFSM_TEST_REWRITE_READS='.(41 << 20).' '.(56 << 20));
putenv('ZFSM_TEST_REWRITE_PAUSE=2');
zfsmRunRewrite('tank/data', false);
same(array('rewrite_start', 'rewrite_progress 1', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'one report');
putenv('ZFSM_TEST_REWRITE_READS');
$row = $GLOBALS['zfsm_told'];
same(array('dataset' => 'tank/data', 'files' => 1, 'bytes' => 55 << 20, 'total' => 100 << 20, 'percent' => 55, 'left' => null), $row, '40 MiB done and 15 MiB of the next file, too soon to say how long');
// One that failed halfway is behind it as well: what zfs had read of it is not of the next file.
$reset();
putenv('ZFSM_TEST_REWRITE_READS='.(41 << 20).' '.(56 << 20));
putenv('ZFSM_TEST_REWRITE_LATE=file1');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_READS');
putenv('ZFSM_TEST_REWRITE_LATE');
unset($GLOBALS['zfsm_root']);
same(41 << 20, $GLOBALS['zfsm_told']['bytes'], '40 MiB done and 1 MiB not');
// A big file counts with the space it takes, in the total and once it is done, whatever that is by then.
$put('file0', 3 << 30);
file_put_contents($work.'/data/file0', str_repeat('x', 8 << 20), FILE_APPEND);
$total = zfsmRewriteTotal($work.'/data', 'tank/data');
same(array($work.'/data/file0'), array_keys($total['big']), 'the one file that is big');
$taken = $total['big'][$work.'/data/file0'];
same(array(true, $taken + (60 << 20)), array($taken >= 8 << 20 && $taken < 9 << 20, $total['bytes']), 'with the 8 MiB that are in it');
$reset();
putenv('ZFSM_TEST_REWRITE_PAUSE=3');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_PAUSE=2');
same($taken, $GLOBALS['zfsm_told']['bytes'], 'and that much of the total once it is done');
$put('file0', 40 << 20);
// A file it could not do is behind it too.
$reset();
rename($work.'/data/file1', $work.'/data/busy1');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
putenv('ZFSM_TEST_REWRITE_PAUSE');
same(41 << 20, $GLOBALS['zfsm_told']['bytes'], 'one left out counts as gone through');
// Its speed so far says how long is left; what grew since the count never makes it more than all, and only the end is 100%.
$run = array('files' => 9, 'bytes' => 300);
same(array('files' => 9, 'bytes' => 400, 'total' => 1000, 'percent' => 40, 'left' => 90), zfsmRewriteProgress($run, 100, 1000, 60), '400 of 1000 bytes in a minute: 90 seconds left');
same(array('files' => 9, 'bytes' => 350, 'total' => 350, 'percent' => 99, 'left' => null), zfsmRewriteProgress($run, 100, 350, 60), 'more than were counted: nobody knows how much is left');
same(array(null, null), array(zfsmRewriteProgress($run, 0, 1000, 29)['left'], zfsmRewriteProgress(array('files' => 0, 'bytes' => 0), 0, 1000, 60)['left']), 'no time left before 30 seconds, nor with nothing done');
exec('rm -rf '.escapeshellarg($work.'/data').'/* '.escapeshellarg($work.'/data/.zfs'));
// A count that did not go well leaves the number of files alone on the row; a long one says how far it is, and an array stop ends it.
$find = function($script) use ($work) { file_put_contents($work.'/bin/find', "#!/bin/sh\nprintf '5 1 a\\0006 1 b\\000'\n".$script."\n"); chmod($work.'/bin/find', 0755); };
$find('exit 1');
same(0, zfsmRewriteTotal($work.'/data', 'tank/data')['bytes'], 'a folder find could not read leaves no total');
$find("printf 4; sleep 0.3; printf '2 1 c\\000'");
same(53, zfsmRewriteTotal($work.'/data', 'tank/data')['bytes'], 'a size that came in two parts is one size');
// The free space before is that of when the rewrite starts, not of when the count did.
putenv('ZFSM_TEST_AVAILABLE=100 200');
putenv('ZFSM_TEST_SYNCED='.$work.'/counted');
$find('touch '.$work.'/counted');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_AVAILABLE');
putenv('ZFSM_TEST_SYNCED');
same(array(200, 200), $last()['free'], 'read after the count');
$find('exec sleep 30');
$GLOBALS['zfsm_stop_at'] = 'rewrite_count';
$reset();
$began = microtime(true);
same(array(1, true, array()), array(zfsmRunRewrite('tank/data', false), microtime(true) - $began < 10, $read('rewrite.log')), 'a stop as it counts ends it, and zfs rewrite does not start');
same(array('rewrite_start', 'rewrite_count 2', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'the row said how many files it had counted');
same(array('warning: Rewrite of tank/data stopped: the array is stopping. Start it again once the array is up: it begins with the first file'), $read('notify-detail.log'), 'and the notification that it stopped');
$GLOBALS['zfsm_stop_at'] = '';
$GLOBALS['zfsm_stopping'] = false;
unlink($work.'/bin/find');

// A run that can't start says why, as the start promised a notification.
$reset();
putenv('ZFSM_TEST_PHYSICAL=disabled');
same(1, zfsmRunRewrite('tank/data', true), '-P on a pool without the feature does not run');
same(array(), $read('rewrite.log'), 'and never runs zfs rewrite');
same(array("warning: Rewrite of tank/data not started: the pool's physical_rewrite feature is not enabled"), $read('notify-detail.log'), 'and says why');
$reset();
putenv('ZFSM_TEST_MOUNTED=no');
same(1, zfsmRunRewrite('tank/data', false), 'a dataset unmounted since the start does not run');
putenv('ZFSM_TEST_MOUNTED');
same(array("warning: Rewrite of tank/data not started: The dataset is not mounted, so its files can't be reached"), $read('notify-detail.log'), 'and says why');
$reset();
putenv('ZFSM_TEST_GUID=fail');
same(array('can_proceed' => false, 'error' => "The dataset's guid could not be read", 'last' => null), zfsmRewritePreview('tank/data'), 'without a guid there is no lock, so no rewrite');
same(1, zfsmRunRewrite('tank/data', false), 'nor a run');
putenv('ZFSM_TEST_GUID');

// zfs goes on past what it can't rewrite, so the run finished: the warning counts it and names the first, and the dialog has each.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=2');
same(1, zfsmRunRewrite('tank/data', false), 'a rewrite that left files out returns 1');
same(array('warning: Rewrite of tank/data finished: 5 files rewritten, 2 files or folders not. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$work.'/data/busy1'), $read('notify-detail.log'), 'the warning counts the files left out and names the first');
same(array('rewrite_start', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'and the row clears');
same(array('finished', 5, 2, array(array($work.'/data/busy1', 'Text file busy'), array($work.'/data/busy2', 'Text file busy'))), array($last()['ended'], $last()['files'], $last()['failed'], $last()['list']), 'the dialog has each with why');
// Read Only again since, or not mounted: the notification sent the user here, so the list is under the refusal.
putenv('ZFSM_TEST_READONLY=on');
$shown = zfsmRewritePreview('tank/data');
putenv('ZFSM_TEST_READONLY');
same(array(false, "The dataset is Read Only, so its files can't be rewritten", 2), array($shown['can_proceed'], $shown['error'], count($shown['last']['list'])), 'also when no rewrite can start now');
// More than one read of the pipe holds: each is listed whole.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=3000');
zfsmRunRewrite('tank/data', false);
same(array(3000, array_map(function($number) use ($work) { return array($work.'/data/busy'.$number, 'Text file busy'); }, range(1, 3000))), array($last()['failed'], $last()['list']), 'a long list is whole');
putenv('ZFSM_TEST_REWRITE_FAIL');
// A folder it can't read, a path with a colon and one too long are left out; a file gone since zfs read its folder is not.
$reset();
putenv("ZFSM_TEST_REWRITE_ERRORS=failed to open /mnt/t/gone.tmp: No such file or directory\nfailed to opendir /mnt/t/locked: Permission denied\nfailed to rewrite /mnt/t/Film: Part 2.mkv: Input/output error\npath too long /mnt/t/deep/x\nfailed to stat /mnt/t/odd: Input/output error");
same(1, zfsmRunRewrite('tank/data', false), 'errors of each kind');
same(array(4, array(array('/mnt/t/locked', 'Permission denied, so nothing in this folder was rewritten'), array('/mnt/t/Film: Part 2.mkv', 'Input/output error'), array('/mnt/t/deep/x', 'The path is too long'), array('/mnt/t/odd', 'Input/output error'))),
	array($last()['failed'], $last()['list']), 'each with its path and why');
$reset();
putenv("ZFSM_TEST_REWRITE_ERRORS=failed to open /mnt/t/gone.tmp: No such file or directory\n");
same(array(0, array('normal: Rewrite of tank/data finished: 5 files rewritten')), array(zfsmRunRewrite('tank/data', false), $read('notify-detail.log')), 'only files that are gone: a good rewrite, though zfs exits with an error');
putenv('ZFSM_TEST_REWRITE_ERRORS');
// The list ends at ZFSM_REWRITE_LIST bytes, and the count does not.
$run = array('errors' => '', 'gone' => 0, 'bytes' => 0, 'failed' => 0, 'listed' => 0, 'list' => array());
$line = 'failed to open /'.str_repeat('x', 1009).': Text file busy';
same('failed to op', zfsmRewriteErrors(str_repeat($line."\n", 1030).'failed to op', $run), 'the part of a line is kept for the next read');
same(array(1030, 1024), array($run['failed'], count($run['list'])), 'a list of 1 MiB, and a whole count');
// A list that can't be kept is not promised.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=1');
$last_file = zfsmRewriteLastFile(zfsmJobLockFile('tank/data', 'rewrite'), 'tank/data');
@unlink($last_file);
mkdir($last_file);
zfsmRunRewrite('tank/data', false);
rmdir($last_file);
same(array('warning: Rewrite of tank/data finished: 5 files rewritten, 1 file or folder not. The list of them could not be kept. First not rewritten (Text file busy): '.$work.'/data/busy1'), $read('notify-detail.log'), 'the warning says so');
// None rewritten is no finished rewrite.
$reset();
putenv('ZFSM_TEST_REWRITE_FILES=0');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
same(array('warning: Rewrite of tank/data failed after 0 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$work.'/data/busy1'), $read('notify-detail.log'), 'a rewrite of no file at all failed');
same(array('failed', ''), array($last()['ended'], $last()['why']), 'and so does the dialog');
// One that ends early, which no file's error explains, says how far it got.
$reset();
putenv('ZFSM_TEST_REWRITE_FILES=5');
putenv('ZFSM_TEST_REWRITE_DIES=1');
same(1, zfsmRunRewrite('tank/data', false), 'a zfs that ends early returns 1');
putenv('ZFSM_TEST_REWRITE_ERRORS=failed to allocate memory');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_DIES');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
putenv('ZFSM_TEST_REWRITE_ERRORS');
same(array('warning: Rewrite of tank/data failed after 5 files rewritten: zfs rewrite exit code 9', 'warning: Rewrite of tank/data failed after 5 files rewritten: failed to allocate memory',
	'warning: Rewrite of tank/data failed after 5 files rewritten, 1 file or folder not: failed to allocate memory. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$work.'/data/busy1'), $read('notify-detail.log'), 'the warning says after how many files, and why');
same(array('failed', 'failed to allocate memory'), array($last()['ended'], $last()['why']), 'and the dialog');
// Killed after a file it could not rewrite: that file doesn't make it a finished run.
$reset();
putenv('ZFSM_TEST_REWRITE_DIES=kill');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_DIES');
same(array('warning: Rewrite of tank/data failed after 5 files rewritten, 1 file or folder not: signal 9 ended zfs rewrite. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$work.'/data/busy1',
	'warning: Rewrite of tank/data failed after 5 files rewritten: signal 9 ended zfs rewrite'), $read('notify-detail.log'), 'a killed rewrite failed, whatever it left out before');

// One an array stop ends (array_checks_test.php ends a real one) is told, as nothing carries it on. After a stop that came first zfs rewrite does not start.
$GLOBALS['zfsm_stop_at'] = 'rewrite_start';
$reset();
same(array(1, array()), array(zfsmRunRewrite('tank/data', false), $read('rewrite.log')), 'a stop before zfs rewrite starts returns 1 without it');
$unused = function() {};
same(null, zfsmRewriteCommand(array('/bin/true'), $unused, $unused), 'zfsmRewriteCommand starts nothing once the array stops');
$stopped = 'warning: Rewrite of tank/data stopped: the array is stopping. Start it again once the array is up: it begins with the first file';
same(array(array($stopped), false), array($read('notify-detail.log'), zfsmJobRunning(zfsmJobLockFile('tank/data', 'rewrite'))), 'the warning says what to do, its lock free');
// What it could not do before the stop is told too; the free space is not, as the stop waits for the run.
$GLOBALS['zfsm_stop_at'] = 'rewrite_progress';
$GLOBALS['zfsm_stopping'] = false;
$reset();
putenv('ZFSM_TEST_REWRITE_PAUSE=30');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
putenv('ZFSM_TEST_AVAILABLE=1319413953331 1539316278886');
same(array(1, array($stopped.'. Before the stop: 1 file rewritten, 1 file or folder not. Rewrite Files on its row shows which until a reboot. First not rewritten (Text file busy): '.$work.'/data/busy1')), array(zfsmRunRewrite('tank/data', false), $read('notify-detail.log')), 'what failed before the stop');
same(array('stopped', 1, 1, null), array($last()['ended'], $last()['files'], $last()['failed'], $last()['free']), 'and the dialog');
putenv('ZFSM_TEST_REWRITE_PAUSE');
putenv('ZFSM_TEST_REWRITE_FAIL');
putenv('ZFSM_TEST_AVAILABLE');
// One that zfs had ended by itself as the stop came finished, with files left out or without.
same(array('finished', 'finished', 'stopped'), array_map(function($run) { return zfsmRewriteEnded($run + array('signal' => 0, 'files' => 5, 'errors' => '', 'failed' => 0, 'gone' => 0)); }, array(array('code' => 0), array('code' => 26, 'failed' => 1), array('code' => -1, 'signal' => 10))), 'done as the stop came: finished');
// One that waits for the pool keeps its row, and a stop ends the wait: what it did is told, without the free space.
$GLOBALS['zfsm_stopping'] = false;
$reset();
putenv('ZFSM_TEST_AVAILABLE=1319413953331 1539316278886');
putenv('ZFSM_TEST_SYNC_HANG=1');
$began = microtime(true);
same(array(0, true), array(zfsmRunRewrite('tank/data', false), microtime(true) - $began < 10), 'a stop while the pool writes what is in memory does not wait for it');
putenv('ZFSM_TEST_SYNC_HANG');
putenv('ZFSM_TEST_AVAILABLE');
same(array(array('rewrite_start', 'rewrite_progress 5', 'rewrite_stop'), array('normal: Rewrite of tank/data finished: 5 files rewritten'), 'finished', null), array($GLOBALS['zfsm_feed'], $read('notify-detail.log'), $last()['ended'], $last()['free']), 'its row reports until then, and the finished rewrite is told');
same(true, $GLOBALS['zfsm_told']['settling'], 'the report says what it waits for');
$GLOBALS['zfsm_stop_at'] = '';
$GLOBALS['zfsm_stopping'] = false;
// Started as the array stops: it gives its lock back, unused.
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/var/local/emhttp', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
file_put_contents($work.'/root/var/local/emhttp/var.ini', "fsState=\"Stopping\"\n");
$reset();
same(1, zfsmRunRewrite('tank/data', false), 'one while the array is stopping does not run');
same(array(array(), array('warning: Rewrite of tank/data not started: the array is stopping'), false), array($read('rewrite.log'), $read('notify-detail.log'), zfsmJobRunning(zfsmJobLockFile('tank/data', 'rewrite'))), 'says why, its lock free');
unset($GLOBALS['zfsm_root'], $GLOBALS['zfsm_stopping']);

// A long name still runs: the lock file is named by the guid.
$reset();
$long = 'tank/'.trim(str_repeat('long name ', 24));
same(0, zfsmRunRewrite($long, false), 'a long dataset name still rewrites');
same(1, count($read('rewrite.log')), 'and runs zfs rewrite once');

// A folder in a dataset: its files alone, named in all that is said of it, with the dataset's own lock and checks.
$reset();
putenv('ZFSM_TEST_FILESYSTEM_MOUNT='.$work.'/data');
$folder = $work.'/data/Films 2026';
mkdir($folder);
mkdir($work.'/data/mounted');
symlink($folder, $work.'/data/link');
putenv("ZFSM_TEST_UNMOUNTED=backup/tank\t".$work.'/data');
same(array('tank', $folder), zfsmRewriteTarget($folder), 'a folder, and the dataset it is in, not a copy of that which has its mountpoint and is not mounted');
putenv("ZFSM_TEST_UNMOUNTED=tank/box\t".$folder);
mkdir($folder.'/old');
same(array('tank', $folder.'/old'), zfsmRewriteTarget($folder.'/old'), 'a folder of a dataset that is not mounted is in the one above it');
rmdir($folder.'/old');
putenv("ZFSM_TEST_UNMOUNTED=backup\t".$work);
same('Directory is outside a mounted ZFS filesystem', zfsmRewriteTarget($work.'/bin'), 'and in none where that is not mounted either');
putenv('ZFSM_TEST_UNMOUNTED');
same('Only a real folder can be changed here; this one is a link to '.$folder, zfsmRewriteTarget($work.'/data/link'), 'not a link, which zfs rewrite passes over without a word');
same('Directory is outside a mounted ZFS filesystem', zfsmRewriteTarget('/etc'), 'nor a folder in no dataset');
exec('mount -t tmpfs tmpfs '.escapeshellarg($work.'/data/mounted'), $none, $mounted);
same(array(0, 'Another file system is mounted at this folder, so its files are not the dataset\'s'), array($mounted, zfsmRewriteTarget($work.'/data/mounted')), 'nor one something is mounted at');
exec('umount '.escapeshellarg($work.'/data/mounted'));
putenv('ZFSM_TEST_READONLY=on');
same("The dataset is Read Only, so its files can't be rewritten", zfsmRewriteTarget($folder), 'nor one in a Read Only dataset');
putenv('ZFSM_TEST_READONLY');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
$GLOBALS['zfsm_at_start'] = function($row) { $GLOBALS['zfsm_busy'] = array($row, zfsmRewritePreview('tank')['error'] ?? '', reset(zfsmStartRewrite($GLOBALS['zfsm_folder'], false)['failed'])); };
$GLOBALS['zfsm_folder'] = $folder;
zfsmRunRewrite('tank', false);
$whole = zfsmRewritePreview('tank')['last'];
$reset();
// The rewrite before it left a longer name in the lock.
file_put_contents(zfsmJobLockFile('tank', 'rewrite'), $folder.' and more');
same(1, zfsmRunRewrite($folder, false), 'a rewrite of a folder with a file left out');
unset($GLOBALS['zfsm_at_start']);
putenv('ZFSM_TEST_REWRITE_FAIL');
same(array('rewrite -r -x -v '.$folder), $read('rewrite.log'), 'zfs gets the folder, not the dataset');
same(array($folder, 'A rewrite of '.$folder.' is already running', 'A rewrite of '.$folder.' is already running'), $GLOBALS['zfsm_busy'], 'its own row tells of it, and one more in the dataset is refused with its name');
same(array('warning: Rewrite of '.$folder.' finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$folder.'/busy1'), $read('notify-detail.log'), 'the notification names the folder');
$shown = zfsmRewritePreview($folder);
same(array(true, 'tank', true, array(array($folder.'/busy1', 'Text file busy'))), array($shown['can_proceed'], $shown['dataset'], $shown['folder'], $shown['last']['list']), 'and its dialog lists the file');
same(array($whole, 1, null), array(zfsmRewritePreview('tank')['last'], $whole['failed'], zfsmRewritePreview($work.'/data/other')['last']), 'the dataset\'s own list stays, and another folder has none');
putenv('ZFSM_TEST_READONLY=on');
same(array('can_proceed' => false, 'error' => "The dataset is Read Only, so its files can't be rewritten", 'last' => $shown['last']), zfsmRewritePreview($folder), 'and the folder\'s when no rewrite can start now');
putenv('ZFSM_TEST_READONLY');

// One run per dataset, whatever its name: while another holds the lock, a second neither runs nor starts.
$reset();
putenv('ZFSM_TEST_PHYSICAL=enabled');
putenv('ZFSM_TEST_GUID=4711');
$lock_file = zfsmJobLockFile('tank/data', 'rewrite');
@mkdir(dirname($lock_file), 0700, true);
$held = fopen($lock_file, 'c');
flock($held, LOCK_EX);
same(true, zfsmJobRunning($lock_file), 'a held lock is a running rewrite');
same(0, zfsmRunRewrite('tank/data', false), 'a second run steps aside');
same(array(), $read('rewrite.log'), 'and never runs zfs rewrite');
same(array('can_proceed' => false, 'error' => 'A rewrite of this dataset is already running', 'last' => null), zfsmRewritePreview('tank/data'), 'the dialog says one is running');
same(array('can_proceed' => false, 'error' => 'A rewrite of this dataset is already running', 'last' => null), zfsmRewritePreview('tank/renamed'), 'the same dataset under a new name is the same rewrite');
same(array('succeeded' => array(), 'failed' => array('tank/data' => 'A rewrite of this dataset is already running')), zfsmStartRewrite('tank/data', false), 'and none starts');
flock($held, LOCK_UN);
fclose($held);
putenv('ZFSM_TEST_GUID');
putenv('ZFSM_TEST_PHYSICAL=disabled');
same(array('succeeded' => array(), 'failed' => array('tank/data' => "The pool's physical_rewrite feature is not enabled, so birth times can't be kept")), zfsmStartRewrite('tank/data', true), '-P can\'t be asked for where the pool lacks the feature');
putenv('ZFSM_TEST_PHYSICAL=enabled');

// A start runs scripts/rewrite.php in a session of its own and answers once it holds the lock, while the rewrite goes on; -P goes through when asked for.
$reset();
$docroot = getenv('ZFSM_TEST_DOCROOT');
if (is_string($docroot) && is_file($docroot.'/plugins/zfs.master/scripts/rewrite.php')) {
	$GLOBALS['docroot'] = $docroot;
	$GLOBALS['zfsm_php'] = PHP_BINARY;
	putenv('ZFSM_TEST_REWRITE_PAUSE=2');
	$began = microtime(true);
	same(array('succeeded' => array('tank/data' => 'Rewrite started; a notification says when it is done'), 'failed' => array()), zfsmStartRewrite('tank/data', true), 'a start says it started');
	same(true, microtime(true) - $began < 1.5, 'and answers while the rewrite is still running');
	// The script inherits ZFSM_TEST_JOB_DIR, so it locks inside this test's folder.
	$background_lock = zfsmJobLockFile('tank/data', 'rewrite');
	same(0, strpos($background_lock, $work.'/state/'), 'the lock stays in the test folder');
	same(true, zfsmJobRunning($background_lock), 'which holds the dataset\'s lock by then');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	putenv('ZFSM_TEST_REWRITE_PAUSE');
	same(false, zfsmJobRunning($background_lock), 'and finishes, letting go of it');
	same(array('rewrite -r -x -v -P '.$work.'/data'), $read('rewrite.log'), 'the background script ran the rewrite, with -P as asked');
	$reset();
	same(array('succeeded' => array($folder => 'Rewrite started; a notification says when it is done'), 'failed' => array()), zfsmStartRewrite($folder, false), 'a folder\'s start');
	for ($wait = 0; $wait < 100 && zfsmJobRunning(zfsmJobLockFile('tank', 'rewrite')); $wait++) usleep(50000);
	same(array('rewrite -r -x -v '.$folder), $read('rewrite.log'), 'and the background script gets the folder');
	// A start that never got going says so, with what it printed, instead of promising a notification.
	$reset();
	$GLOBALS['zfsm_php'] = $work.'/no-such-php';
	$failed = zfsmStartRewrite('tank/data', false)['failed']['tank/data'] ?? '';
	same(true, strpos($failed, 'The rewrite could not be started: ') === 0 && strpos($failed, 'no-such-php') !== false, 'a PHP that is not there fails the start: '.$failed);
	$GLOBALS['zfsm_php'] = PHP_BINARY;
	putenv('ZFSM_TEST_DOCROOT='.$work.'/missing');
	$failed = zfsmStartRewrite('tank/data', false)['failed']['tank/data'] ?? '';
	putenv('ZFSM_TEST_DOCROOT='.$docroot);
	same(true, strpos($failed, 'The rewrite could not be started: ') === 0 && strpos($failed, 'Helpers.php') !== false, 'a script that dies as it loads fails the start, saying why: '.$failed);
	same(array(), $read('rewrite.log'), 'and neither ran zfs rewrite');
} else {
	fwrite(STDERR, "FAILED: the background start needs ZFSM_TEST_DOCROOT with the plugin, as run_http_inventory_tests.sh sets it\n");
	exit(1);
}

echo "rewrite tests passed\n";
