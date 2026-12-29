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
same(array('can_proceed' => false, 'error' => 'zfs rewrite needs OpenZFS 2.4 or later'), zfsmRewritePreview('tank/data'), 'the dialog says why it can\'t run');
putenv('ZFSM_TEST_NO_REWRITE');

// Files are reached through the mountpoint: a volume, an unmounted dataset or a missing folder has none to rewrite.
same(array($work.'/data'), zfsmRewriteTarget('tank/data'), 'a mounted filesystem rewrites its mountpoint');
same('Only an existing filesystem dataset has files to rewrite', zfsmRewriteTarget('tank/vol'), 'a volume has no files');
same('Only an existing filesystem dataset has files to rewrite', zfsmRewriteTarget('../tank'), 'an invalid name is refused');
putenv('ZFSM_TEST_MOUNTED=no');
same("The dataset is not mounted, so its files can't be reached", zfsmRewriteTarget('tank/data'), 'an unmounted dataset is refused');
putenv('ZFSM_TEST_MOUNTED');
putenv('ZFSM_TEST_READONLY=on');
same(array('can_proceed' => false, 'error' => "The dataset is Read Only, so its files can't be rewritten"), zfsmRewritePreview('tank/data'), 'a Read Only dataset is refused before it starts');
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
same(array('can_proceed' => true, 'physical_feature' => 'enabled', 'snapshot_space' => 1073741824), zfsmRewritePreview('tank/data'), 'the dialog gets the snapshot space and the feature\'s state');
putenv('ZFSM_TEST_USEDBYSNAPSHOTS=fail');
same(null, zfsmRewritePreview('tank/data')['snapshot_space'], 'a snapshot space that could not be read is not shown as 0 B');
putenv('ZFSM_TEST_USEDBYSNAPSHOTS=1073741824');

// A run: the dataset's own files (-r -x), each counted (-v), -P only when asked; progress on the row and a notification at the end.
$reset();
putenv('ZFSM_TEST_REWRITE_FILES=5');
same(0, zfsmRunRewrite('tank/data', true), 'a rewrite that worked returns 0');
same(array('rewrite -r -x -v -P '.$work.'/data'), $read('rewrite.log'), 'asked for, -P is used where the pool has the feature');
same(array('rewrite_start', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'the row hears when it starts and stops');
same(array('normal: Rewrite of tank/data finished: 5 files rewritten'), $read('notify-detail.log'), 'the notification says how many files');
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
same(array('can_proceed' => false, 'error' => "The dataset's guid could not be read"), zfsmRewritePreview('tank/data'), 'without a guid there is no lock, so no rewrite');
same(1, zfsmRunRewrite('tank/data', false), 'nor a run');
putenv('ZFSM_TEST_GUID');

// zfs goes on past a file it can't rewrite, so the run finished: the warning counts those files and says why.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=2');
same(1, zfsmRunRewrite('tank/data', false), 'a rewrite that left files out returns 1');
same(array('warning: Rewrite of tank/data finished: 5 files rewritten, 2 files or folders not: failed to open '.$work.'/data/busy1: Text file busy; failed to open '.$work.'/data/busy2: Text file busy'), $read('notify-detail.log'), 'the warning counts the files left out and names them');
same(array('rewrite_start', 'rewrite_stop'), $GLOBALS['zfsm_feed'], 'and the row clears');
// Every failed file counts, past the errors that are kept.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=300');
zfsmRunRewrite('tank/data', false);
same(1, preg_match('~^warning: Rewrite of tank/data finished: 5 files rewritten, 300 files or folders not: failed to open \S+/busy1: .* \[\.\.\.\]$~', $read('notify-detail.log')[0]), 'more errors than a notification holds are counted in full');
// A folder it could not read is one line, whatever is in it; after a line that names no path the run is not called finished.
$reset();
putenv("ZFSM_TEST_REWRITE_FAIL=0");
putenv("ZFSM_TEST_REWRITE_ERRORS=failed to opendir $work/data/films: Input/output error\npath too long $work/data/deep\n");
zfsmRunRewrite('tank/data', false);
putenv("ZFSM_TEST_REWRITE_ERRORS=failed to stat $work/data/films: Input/output error\nfailed to allocate memory\n");
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_ERRORS');
same(array("warning: Rewrite of tank/data finished: 5 files rewritten, 2 files or folders not: failed to opendir $work/data/films: Input/output error; path too long $work/data/deep",
	"warning: Rewrite of tank/data failed after 5 files rewritten, 1 file or folder not: failed to stat $work/data/films: Input/output error; failed to allocate memory"), $read('notify-detail.log'), 'the count says it can be folders, and an error with no path is not a finished run');
// None rewritten is no finished rewrite.
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=1');
putenv('ZFSM_TEST_REWRITE_FILES=0');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
same(array('warning: Rewrite of tank/data failed: 0 files rewritten, 1 file or folder not: failed to open '.$work.'/data/busy1: Text file busy'), $read('notify-detail.log'), 'a rewrite of no file at all failed');
// One that ends early, which no file's error explains, says how far it got.
$reset();
putenv('ZFSM_TEST_REWRITE_FILES=5');
putenv('ZFSM_TEST_REWRITE_DIES=1');
same(1, zfsmRunRewrite('tank/data', false), 'a zfs that ends early returns 1');
putenv('ZFSM_TEST_REWRITE_DIES');
same(array('warning: Rewrite of tank/data failed after 5 files rewritten: zfs rewrite exit code 9'), $read('notify-detail.log'), 'the warning says after how many files');
// Killed after a file it could not rewrite: that file doesn't make it a finished run.
$reset();
putenv('ZFSM_TEST_REWRITE_DIES=kill');
putenv('ZFSM_TEST_REWRITE_FAIL=1');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_FAIL');
zfsmRunRewrite('tank/data', false);
putenv('ZFSM_TEST_REWRITE_DIES');
same(array('warning: Rewrite of tank/data failed after 5 files rewritten, 1 file or folder not: signal 9 ended zfs rewrite. failed to open '.$work.'/data/busy1: Text file busy',
	'warning: Rewrite of tank/data failed after 5 files rewritten: signal 9 ended zfs rewrite'), $read('notify-detail.log'), 'a killed rewrite failed, whatever it left out before');

// One an array stop ends (array_checks_test.php ends a real one) is told, as nothing carries it on: a stop that came before zfs started, which it ends too.
$GLOBALS['zfsm_stop_at'] = 'rewrite_start';
$reset();
putenv('ZFSM_TEST_REWRITE_PAUSE=30');
$began = microtime(true);
same(array(1, true), array(zfsmRunRewrite('tank/data', false), microtime(true) - $began < 10), 'a stopped rewrite returns 1, and its zfs ends');
putenv('ZFSM_TEST_REWRITE_PAUSE');
$stopped = 'warning: Rewrite of tank/data stopped: the array is stopping. Start it again once the array is up: it begins with the first file';
same(array(array($stopped), false), array($read('notify-detail.log'), zfsmJobRunning(zfsmJobLockFile('tank/data', 'rewrite'))), 'the warning says what to do, its lock free');
// One that failed as the stop came says that too; one that was done by then finished.
$GLOBALS['zfsm_stop_at'] = 'rewrite_stop';
$GLOBALS['zfsm_stopping'] = false;
$reset();
putenv('ZFSM_TEST_REWRITE_FAIL=1');
same(array(1, array($stopped.". Before the stop: failed to open ".$work."/data/busy1: Text file busy")), array(zfsmRunRewrite('tank/data', false), $read('notify-detail.log')), 'what failed before the stop');
putenv('ZFSM_TEST_REWRITE_FAIL');
$GLOBALS['zfsm_stopping'] = false;
$reset();
same(array(0, array('normal: Rewrite of tank/data finished: 5 files rewritten')), array(zfsmRunRewrite('tank/data', false), $read('notify-detail.log')), 'done as the stop came: finished, and told');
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
same(array('can_proceed' => false, 'error' => 'A rewrite of this dataset is already running'), zfsmRewritePreview('tank/data'), 'the dialog says one is running');
same(array('can_proceed' => false, 'error' => 'A rewrite of this dataset is already running'), zfsmRewritePreview('tank/renamed'), 'the same dataset under a new name is the same rewrite');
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
