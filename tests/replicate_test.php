<?php
// Replication through the real runProcess, zfs send piped to zfs receive and scripts/replicate.php, with the fake zfs's small pool (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

$GLOBALS['zfsm_feed'] = array();
function publish($channel, $message) {
	$GLOBALS['zfsm_feed'][] = json_decode($message, true)['op'];
}

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-replicate-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
putenv('ZFSM_TEST_NOTIFY_LINK_LOG='.$work.'/notify-link.log');
// The View link of the last notification sent (fixtures/unraid/notify): its importance and link, '-' for none.
$linked = function() use ($work) { $lines = @file($work.'/notify-link.log', FILE_IGNORE_NEW_LINES) ?: array(); return (string)end($lines); };
$wiki = 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#';

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$names = function($dataset, $types) { return array_column(zfsmReplicaMarks($dataset, $types) ?? array(), 'name'); };
// Real sends and receives, without the dry runs (-n) each plan makes for its estimate.
$calls = function($verb) use ($read) { return array_values(array_filter($read('calls.log'), function($line) use ($verb) { return strpos($line, $verb.' ') === 0 && strpos($line, ' -n ') === false; })); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log') as $name) @unlink($work.'/'.$name); $GLOBALS['zfsm_feed'] = array(); };
$fresh = function() use ($pool, $reset) {
	$reset();
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/vol\tvolume", "tank/enc\tfilesystem", "backup\tfilesystem", "backup/empty\tfilesystem"));
	$pool('marks', array("tank/data@a\t11\t10", "tank/data@b\t12\t20", "tank/vol@v\t31\t30", "tank/enc@e\t41\t40"));
	$pool('props', array("tank/enc\tencryption\taes-256-gcm"));
	$pool('holds', array());
	@unlink(getenv('ZFSM_TEST_REPL_DIR').'/txg');
};
$bookmark = function($dest, $snapshot) { return 'tank/data#'.zfsmReplicaBookmarkPrefix($dest).$snapshot; };
$cfg = array('snap_prefix' => 'repl-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);

// A first run sends in full, unmounted and read-only, and marks what the copy holds with a bookmark for that destination.
$fresh();
$plan = zfsmReplicatePlan('tank/data', 'b', 'backup/data');
same(array(true, 'full', null, false, 1000), array($plan['can_proceed'], $plan['mode'], $plan['base'], $plan['raw'], $plan['size']), 'a first run is a full send of its size');
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'it runs');
same(array('send -P -v -L tank/data@b'), $calls('send'), 'send streams the snapshot itself, with progress and -L');
same(array('send -P -v -n -L tank/data@b'), array_values(array_unique(preg_grep('/^send -P -v -n /', $read('calls.log')))), 'each estimate counts the same stream');
same(array('receive -s -u -o readonly=on -o canmount=noauto backup/data'), $calls('receive'), 'receive keeps it resumable, unmounted and read-only, with no -F into a new copy');
same(array('backup/data@b'), $names('backup/data', 'snapshot'), 'the copy holds b');
same(array($bookmark('backup/data', 'b')), $names('tank/data', 'bookmark'), 'and the dataset a bookmark for this destination at b');
same(array('replicate_start', 'replicate_stop'), array_values(array_unique($GLOBALS['zfsm_feed'])), 'the row shows the run');
same(array('normal: Replication of tank/data@b to backup/data finished (in full).'), $read('notify-detail.log'), 'and a notification says it finished');

// The next run sends only the changes, from the snapshot the copy last got; the bookmark moves on and the old one goes.
$reset();
runProcess('zfs', array('snapshot', 'tank/data@c'));
// A bookmark has its snapshot's createtxg, so a listing sorted by it may put the bookmark first.
$marks = array_values(array_filter($read('pool/marks'), function($line) { return strpos($line, 'tank/data#') !== 0; }));
array_splice($marks, array_search("tank/data@b\t", array_map(function($line) { return substr($line, 0, 12); }, $marks), true), 0, preg_grep('/^tank\/data#/', $read('pool/marks')));
$pool('marks', $marks);
same(array($bookmark('backup/data', 'b'), 'tank/data@b'), array_slice($names('tank/data', 'snapshot,bookmark'), 1, 2), 'with the bookmark of b listed before b');
$plan = zfsmReplicatePlan('tank/data', 'c', 'backup/data');
same(array('incremental', 'tank/data@b'), array($plan['mode'], $plan['base']), 'a snapshot is the base while it exists, even listed after its bookmark');
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/data'), 'it runs');
same(array('send -P -v -L -i tank/data@b tank/data@c'), $calls('send'), 'send streams the changes since b');
same(array($bookmark('backup/data', 'c')), $names('tank/data', 'bookmark'), 'the bookmark moves to c and the old one is removed');
same(array('normal: Replication of tank/data@c to backup/data finished (changes since b).'), $read('notify-detail.log'), 'the notification names the base by its snapshot');

// With c deleted, the bookmark keeps it incremental.
$reset();
runProcess('zfs', array('destroy', 'tank/data@c'));
runProcess('zfs', array('snapshot', 'tank/data@d'));
$plan = zfsmReplicatePlan('tank/data', 'd', 'backup/data');
same(array('incremental', $bookmark('backup/data', 'c')), array($plan['mode'], $plan['base']), 'after c is deleted, d goes from its bookmark');
same(0, zfsmRunReplicate('tank/data', 'd', 'backup/data'), 'it runs');
same(array('normal: Replication of tank/data@d to backup/data finished (changes since c).'), $read('notify-detail.log'), 'named by the snapshot the bookmark marks');

// Another destination has its own bookmark, so one never removes the other's base.
$reset();
same(0, zfsmRunReplicate('tank/data', 'd', 'backup/other'), 'a second destination runs');
same(array($bookmark('backup/data', 'd'), $bookmark('backup/other', 'd')), $names('tank/data', 'bookmark'), 'each destination keeps its own bookmark');
same(array('server' => '', 'dest' => 'backup/other'), zfsmReplicaLastDestination(zfsmReplicaMarks('tank/data')), 'the dialog offers the newest destination, on this server');
// A run with no lock to take sends nothing and says why: the dataset's guid unread, or its lock file not opened.
$reset();
putenv('ZFSM_TEST_PROP_FAIL=tank/data guid');
$unread = zfsmRunReplicate('tank/data', 'd', 'backup/data');
putenv('ZFSM_TEST_PROP_FAIL');
$lock_dir = zfsmJobLockFile('tank/data', 'replicate');
unlink($lock_dir);
mkdir($lock_dir);
$unopened = zfsmRunReplicate('tank/data', 'd', 'backup/data');
rmdir($lock_dir);
same(array(array(1, 1), array(), array('warning: Replication of tank/data to backup/data not started: its guid could not be read', 'warning: Replication of tank/data to backup/data not started: its lock file could not be opened')),
	array(array($unread, $unopened), $calls('send'), $read('notify-detail.log')), 'a run with no lock sends nothing, and says why');

// Nothing is ever destroyed at the copy: what it can't take is refused, with why.
$refuse = function($snapshot, $dest) { $plan = zfsmReplicatePlan('tank/data', $snapshot, $dest); return $plan['can_proceed'] ? 'proceeds' : $plan['error']; };
same('backup/data already holds tank/data@d', $refuse('d', 'backup/data'), 'a copy that holds the snapshot');
same('backup/data already holds tank/data@d, which is newer than tank/data@b', $refuse('b', 'backup/data'), 'a copy ahead of the snapshot');
same('backup/empty already exists and holds no snapshot, so it can\'t be updated without destroying it', $refuse('d', 'backup/empty'), 'an existing dataset without snapshots');
// The Replicate dialog's warning for a refusal the wiki explains; each guide is its heading on the Warnings page, as GitHub names it:
// change the page and these together.
// A plan's warning, once its notice (zfsmReplicateNotStarted) is checked to open the same section (View).
$guide = function($plan) {
	$refusal = $plan['refusal'] ?? null;
	if ($refusal !== null) same($refusal['guide'], zfsmNotifyGuide('ZFS Replication', 'Replication of tank/data not started: '.zfsmSafeText($plan['error'])), 'its notice links its section: '.$plan['error']);
	return $refusal;
};
$guided = function($snapshot, $dest, $with = array()) use ($guide) { return $guide(zfsmReplicatePlan('tank/data', $snapshot, $dest, $with)); };
$warning = function($fact, $impact, $guide) { return array('fact' => $fact, 'impact' => $impact, 'guide' => $guide); };
same(array(null, $warning('backup/data already holds d, which is newer than b', 'Replicate can\'t send an older snapshot to it', 'the-copy-holds-a-newer-snapshot'),
	$warning('backup/empty already exists and has no snapshots', 'Replicate can\'t put a copy there', 'the-name-is-taken')),
	array($guided('d', 'backup/data'), $guided('b', 'backup/data'), $guided('d', 'backup/empty')), 'a copy ahead of the snapshot, or a name taken, is a warning; one that holds it is not');
// The copy's newest snapshot came from another tool's bookmark here: the warning names the copy's snapshot, not the bookmark.
file_put_contents($work.'/pool/marks', "backup/data@hourly\t777\t900\ntank/data#foo\t777\t900\n", FILE_APPEND);
same(array('backup/data already holds tank/data#foo, which is newer than tank/data@b', 'backup/data already holds hourly, which is newer than b'),
	array($refuse('b', 'backup/data'), $guided('b', 'backup/data')['fact'] ?? null), 'a copy ahead by another tool\'s bookmark names its own snapshot');
file_put_contents($work.'/pool/marks', implode('', array_filter(file($work.'/pool/marks'), function($line) { return strpos($line, "backup/data@hourly\t") !== 0 && strpos($line, "tank/data#foo\t") !== 0; })));
file_put_contents($work.'/pool/marks', "backup/data@stray\t999\t500\n", FILE_APPEND);
same('backup/data@stray is not on this dataset, so backup/data can\'t be updated without destroying it', $refuse('d', 'backup/data'), 'a copy that went its own way');
same("The copy can't be the dataset itself, go inside it, or replace one of its parents", $refuse('d', 'tank/data/copy'), 'inside the dataset');
same(array($warning('backup/data no longer matches this dataset', 'Replicate can\'t add to it', 'the-copy-no-longer-matches'), null), array($guided('d', 'backup/data'), $guided('d', 'tank/data/copy')),
	'a copy that went its own way is a warning; a name that can\'t be a copy is not');
// A run that takes its snapshot first isn't planned or started with a name ZFS refuses; a picked snapshot's run is not named so.
$taking = function($snapshot, $name) { $plan = zfsmReplicatePlan('tank/data', $snapshot, 'backup/fresh', array('new_name' => $name)); return $plan['can_proceed'] ? 'proceeds' : $plan['error']; };
$untaken = 'Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses: a name may hold only letters, digits, spaces and _ . : -, and with its dataset and @ be up to 255 long';
same(array('proceeds', $untaken, 'proceeds', array('tank/data' => $untaken)), array($taking(null, 'repl-x'), $taking(null, 'repl/x'), $taking('d', 'repl/x'),
	zfsmStartReplicate('tank/data', '', 'backup/fresh', array('snap_prefix' => 'repl/', 'snap_pattern' => 'YmdHis'))['failed']), 'a new snapshot whose name ZFS refuses');
file_put_contents($work.'/pool/datasets', "tank/data/sub\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/data/sub@s\t51\t600\n", FILE_APPEND);
$parent = zfsmReplicatePlan('tank/data/sub', 's', 'tank/data');
same("The copy can't be the dataset itself, go inside it, or replace one of its parents", $parent['error'] ?? 'proceeds', 'a parent of it');
same('The copy goes inside nowhere, which doesn\'t exist', $refuse('d', 'nowhere/copy'), 'a missing parent');
same('The copy needs a dataset name inside a pool, such as backup/data', $refuse('d', 'backup'), 'a bare pool');
same('The snapshot tank/data@gone no longer exists', $refuse('gone', 'backup/new'), 'a snapshot that is gone');

// Replace a copy that no longer matches: it goes aside, named for the minute, and the dataset is sent in full; a send that leaves
// nothing at its name gives it back. Only a read-only copy here, not mounted and with no dataset below it, is replaced.
$fresh();
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a copy to replace');
// A run names the old copy for the minute it plans in: each check reads the name it gave, and takes any minute since $since.
$since = date('Ymd_Hi');
$minute = function($name, $dest) use ($since) {
	$stamp = (string)substr((string)$name, strlen($dest.'_replaced_'));
	return strpos((string)$name, $dest.'_replaced_') === 0 && preg_match('/^\d{8}_\d{4}$/D', $stamp) && $stamp >= $since && $stamp <= date('Ymd_Hi') ? $dest.'_replaced_<minute>' : $name;
};
$aside = function($dest = 'backup/data') use ($calls, $minute) {
	$to = (string)substr((string)($calls('rename')[0] ?? ''), strlen('rename '.$dest.' '));
	return $minute($to, $dest) === $dest.'_replaced_<minute>' ? $to : 'no rename of '.$dest.' aside: '.implode('; ', $calls('rename'));
};
$replacing = function($snapshot, $dest = 'backup/data', $zdataset = 'tank/data') use ($minute) {
	$plan = zfsmReplicatePlan($zdataset, $snapshot, $dest, array('replace' => true));
	return $plan['can_proceed'] ? array($plan['mode'], $minute($plan['replace'], $dest), $plan['newer']) : $plan['error'];
};
$replace = function($snapshot) { return zfsmRunReplicate('tank/data', $snapshot, 'backup/data', null, false, '', null, null, array('replace' => true)); };
$prop = function($line) use ($work) { file_put_contents($work.'/pool/props', $line."\n", FILE_APPEND); };
$ahead = 'backup/data already holds tank/data@b, which is newer than tank/data@a';
same(array('backup/data already holds tank/data@b', array('full', 'backup/data_replaced_<minute>', $ahead), 'backup/empty already exists and holds no snapshot, so it can\'t be updated without destroying it'),
	array($replacing('b'), $replacing('a'), $replacing('b', 'backup/empty')), 'one that holds the snapshot, or none, stays; one ahead of it is replaced, saying why');
same('', zfsmReplicateAside(zfsmReplicatePlan('tank/data', 'a', 'backup/data', array('replace' => true)), 'tank/data', array('server' => '')), 'and goes aside');
$to = $aside();
// Diagnostics masks this line's names by its words (diagnostics_bundle_test).
same(1, substr_count((string)@file_get_contents(zfsmLogFile()), 'Replication of tank/data to backup/data replaces the copy, which held a newer snapshot than the one sent; the old copy is now '.$to."\n"),
	'the log says why');
runProcess('zfs', array('rename', $to, 'backup/data'));
file_put_contents($work.'/pool/marks', "backup/data@stray\t999\t500\n", FILE_APPEND);
runProcess('zfs', array('snapshot', 'tank/data@c'));
$unmatched = 'backup/data@stray is not on this dataset, so backup/data can\'t be updated without destroying it';
$prop("backup/data\treadonly\toff");
$off = $replacing('c');
same(null, $guided('c', 'backup/data', array('replace' => true)), 'with Replace ticked, a copy it can\'t replace keeps its red line, which says why');
$prop("backup/data\treadonly\ton");
$prop("backup/data\tmounted\tyes");
$mounted = $replacing('c');
$prop("backup/data\tmounted\tno");
file_put_contents($work.'/pool/datasets', "backup/data/sub\tfilesystem\n", FILE_APPEND);
$below = $replacing('c');
file_put_contents($work.'/pool/datasets', "backup/data/vol\tvolume\n", FILE_APPEND);
$reset();
same(array(1, array(), array('warning: Replication of tank/data to backup/data not started: '.$unmatched.'; backup/data/sub and 1 more are below it, so it is not replaced: only a copy with nothing below it is')),
	array($replace('c'), $calls('rename'), $read('notify-detail.log')), 'a run that would take datasets below the copy renames nothing, and says so');
file_put_contents($work.'/pool/datasets', str_replace(array("backup/data/sub\tfilesystem\n", "backup/data/vol\tvolume\n"), '', file_get_contents($work.'/pool/datasets')));
putenv('ZFSM_TEST_PROP_FAIL=backup/data readonly');
$unread = $replacing('c');
putenv('ZFSM_TEST_PROP_FAIL');
putenv('ZFSM_TEST_MOUNTED_FAIL=1');
$unlisted = $replacing('c');
putenv('ZFSM_TEST_MOUNTED_FAIL');
same(array($unmatched, $unmatched.'; it is not read-only, so it is not replaced: only a read-only copy is', $unmatched.'; backup/data is mounted, so it is not replaced: unmount it first',
	$unmatched.'; backup/data/sub is below it, so it is not replaced: only a copy with nothing below it is', $unmatched."; whether it is read-only could not be read: cannot get property for 'backup/data': Input/output error",
	$unmatched."; whether it is mounted or has datasets below it could not be read: cannot open 'backup/data': Input/output error", array('full', 'backup/data_replaced_<minute>', '')),
	array($refuse('c', 'backup/data'), $off, $mounted, $below, $unread, $unlisted, $replacing('c')), 'one that went its own way is replaced only when asked, read-only, unmounted and with nothing below it');

$reset();
same(0, $replace('c'), 'a run replaces it');
$to = $aside();
same(array(array('rename backup/data '.$to), array('receive -s -u -o readonly=on -o canmount=noauto backup/data')), array($calls('rename'), $calls('receive')), 'renaming it aside, then receiving a new copy');
same(array(array('backup/data@c'), array($to.'@b', $to.'@stray')), array($names('backup/data', 'snapshot'), $names($to, 'snapshot')), 'the old copy keeps its snapshots');
same(array('normal: Replication of tank/data@c to backup/data finished (in full). The old copy is now '.$to.': destroy it when you no longer need it.'), $read('notify-detail.log'), 'the notification says where the old copy is');
// Diagnostics masks this line's names by its words (diagnostics_bundle_test).
same(1, substr_count((string)@file_get_contents(zfsmLogFile()), 'Replication of tank/data to backup/data replaces the copy, which no longer matched; the old copy is now '.$to."\n"), 'and the log says so');

runProcess('zfs', array('rename', $to, 'backup/old'));
file_put_contents($work.'/pool/marks', "backup/data@stray2\t998\t600\n", FILE_APPEND);
$stray = array('backup/data@c', 'backup/data@stray2');
$reset();
putenv('ZFSM_TEST_RENAME_FAIL=backup/data');
same(1, $replace('c'), 'a rename that fails fails the run');
$to = $aside();
putenv('ZFSM_TEST_RENAME_FAIL');
same(array(array('warning: Replication of tank/data to backup/data not started: backup/data could not be renamed to '.$to.', so it is not replaced: cannot rename \'backup/data\': dataset is busy'), array(), $stray),
	array($read('notify-detail.log'), $calls('send'), $names('backup/data', 'snapshot')), 'before it sends, and the copy stays as it was');
$reset();
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, $replace('c'), 'a send that fails');
$back = array($read('notify-detail.log'), $names('backup/data', 'snapshot'));
same(1, substr_count((string)@file_get_contents(zfsmLogFile()), "Replication of tank/data to backup/data failed, so the old copy is back at backup/data\n"), 'the log says the copy is back');
$reset();
putenv('ZFSM_TEST_RENAME_FAIL=backup/data_replaced_*');
same(1, $replace('c'), 'and one whose rename back fails too');
$to = $aside();
putenv('ZFSM_TEST_RENAME_FAIL');
putenv('ZFSM_TEST_SEND_FAIL');
$failed = 'warning: Replication of tank/data@c to backup/data failed: warning: cannot send \'tank/data@c\': Input/output error. ';
same(array(array(array($failed.'The old copy is back at backup/data.'), $stray), array($failed.'The old copy is now '.$to.', as renaming it back failed: cannot rename \''.$to.'\': dataset is busy.'), false, array($to.'@c', $to.'@stray2')),
	array($back, $read('notify-detail.log'), zfsmDatasetExists('backup/data'), $names($to, 'snapshot')), 'gives the copy its name back, or says where it is');
runProcess('zfs', array('rename', $to, 'backup/data'));
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $replace('c'), 'a send cut off part-way');
$to = $aside();
putenv('ZFSM_TEST_SEND_CUT');
same(array(true, array($to.'@c', $to.'@stray2'), 'resume'), array(substr($read('notify-detail.log')[0] ?? '', -strlen($cut = 'Replicate it again to carry on from where it stopped. The old copy is now '.$to.'.')) === $cut,
	$names($to, 'snapshot'), zfsmReplicatePlan('tank/data', 'c', 'backup/data')['mode']), 'leaves the new copy for the next run to carry on, and the old one aside: '.($read('notify-detail.log')[0] ?? ''));
// A volume's copy, and copies of another type than their dataset: each is checked as the copy it is.
same(0, zfsmRunReplicate('tank/vol', 'v', 'backup/vol'), 'a volume\'s copy');
file_put_contents($work.'/pool/marks', "backup/vol@stray\t997\t700\n", FILE_APPEND);
same(array('full', 'backup/vol_replaced_<minute>', ''), $replacing('v', 'backup/vol', 'tank/vol'), 'is replaced');
file_put_contents($work.'/pool/datasets', "backup/other\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "backup/other@x\t996\t800\n", FILE_APPEND);
$prop("backup/other\treadonly\ton");
$prop("backup/other\tmounted\tyes");
same(array(array('full', 'backup/vol_replaced_<minute>', ''), 'backup/other@x is not on this dataset, so backup/other can\'t be updated without destroying it; backup/other is mounted, so it is not replaced: unmount it first'),
	array($replacing('c', 'backup/vol'), $replacing('v', 'backup/other', 'tank/vol')), 'a filesystem\'s over a volume, and a volume\'s over a mounted filesystem');

// A stopped run leaves a token on the copy; the next one carries on from it, whatever snapshot is picked.
$fresh();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a run cut off part-way fails');
putenv('ZFSM_TEST_SEND_CUT');
same(true, strpos($read('notify-detail.log')[0] ?? '', 'failed: cannot receive incremental stream: checksum mismatch or incomplete stream. Replicate it again to carry on from where it stopped.') !== false, 'and says another run carries on: '.($read('notify-detail.log')[0] ?? ''));
same(array(), $names('tank/data', 'bookmark'), 'with no bookmark for what the copy lacks');
$reset();
$plan = zfsmReplicatePlan('tank/data', 'a', 'backup/data');
same(array('resume', 'tank/data@b', 'tok:tank/data@b', 1000), array($plan['mode'], $plan['snapshot'], $plan['token'], $plan['size']), 'the next plan resumes the stopped one');
same(0, zfsmRunReplicate('tank/data', 'a', 'backup/data'), 'and runs');
same(array('send -P -v -t tok:tank/data@b'), $calls('send'), 'from the token');
same(array('receive -s -u -o readonly=on -o canmount=noauto backup/data'), $calls('receive'), 'with the same receive options');
same(array(array('backup/data@b'), array($bookmark('backup/data', 'b'))), array($names('backup/data', 'snapshot'), $names('tank/data', 'bookmark')), 'the copy and the bookmark end at b');
same(array('normal: Replication of tank/data@b to backup/data finished (carried on from where it stopped).'), $read('notify-detail.log'), 'the notification says it carried on');
file_put_contents($work.'/pool/props', "backup/data\treceive_resume_token\ttok:tank/vol@v\n", FILE_APPEND);
same('backup/data holds a part-received replication of tank/vol@v, not of this dataset', $refuse('b', 'backup/data'), 'another dataset\'s token is not resumed');
same($warning('backup/data holds a stopped replication of tank/vol', 'Replicate can\'t send to it until that one is finished or discarded', 'a-stopped-replication-of-another-dataset'),
	$guided('b', 'backup/data'), 'and is a warning that names that dataset');
file_put_contents($work.'/pool/props', "backup/data\treceive_resume_token\ttok:tank/data@gone\n", FILE_APPEND);
same('backup/data holds a part-received replication that can\'t be resumed (cannot open \'tank/data@gone\': dataset does not exist); zfs receive -A on that dataset discards it',
	$refuse('b', 'backup/data'), 'a token zfs can\'t resume says how to discard it, naming no command to paste');
same($warning('backup/data holds a stopped replication that can\'t carry on', 'Replicate can\'t send to it until that is discarded', 'a-stopped-replication-that-cant-carry-on'),
	$guided('b', 'backup/data'), 'and is a warning');
// tank/data#zfsm_ plus the hex of backup/data (22) plus _ is 38: a snapshot named with 218 characters takes the bookmark past 255.
$tall = str_repeat('s', 218);
runProcess('zfs', array('snapshot', 'tank/data@'.$tall));
file_put_contents($work.'/pool/props', "backup/data\treceive_resume_token\ttok:tank/data@".$tall."\n", FILE_APPEND);
same(array('backup/data holds a stopped replication that can\'t carry on: the names are too long for the bookmark that keeps the next replication incremental',
	$warning('backup/data holds a stopped replication that can\'t carry on', 'Replicate can\'t send to it until that is discarded', 'a-stopped-replication-that-cant-carry-on')),
	array($refuse('b', 'backup/data'), $guided('b', 'backup/data')), 'a stopped run whose snapshot\'s bookmark would be too long is not carried on, and its warning says to discard it');
// zfs send -P -v -n -t as it prints after the source and the copy were renamed, values made up: toname still says src@b.
$dry = file_get_contents(__DIR__.'/fixtures/zfs_send_resume_renamed.txt');
same(array('tank/new@b', 12345678), array(zfsmReplicaResumeSnapshot($dry), zfsmReplicateSize($dry)), 'a dry run in the live shape, after a rename, gives the snapshot\'s name now and its size');

// The same snapshot again, after its copy was destroyed: the bookmark already there is this one, not a failure.
$fresh();
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a first run');
file_put_contents($work.'/pool/datasets', implode('', array_filter(file($work.'/pool/datasets'), function($line) { return strpos($line, "backup/data\t") !== 0; })));
file_put_contents($work.'/pool/marks', implode('', array_filter(file($work.'/pool/marks'), function($line) { return strpos($line, 'backup/data@') !== 0; })));
$reset();
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'runs again into a new copy');
same(array('normal: Replication of tank/data@b to backup/data finished (in full).'), $read('notify-detail.log'), 'and finishes without a bookmark warning');
same(array($bookmark('backup/data', 'b')), $names('tank/data', 'bookmark'), 'with its one bookmark');
// A bookmark that fails with no words is still a failure.
$fresh();
putenv('ZFSM_TEST_BOOKMARK_FAIL=quiet');
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a run whose bookmark fails still landed');
putenv('ZFSM_TEST_BOOKMARK_FAIL');
same(array(array(), array('warning: Replication of tank/data@b to backup/data finished (in full). The bookmark for the next run could not be made: zfs bookmark failed (exit 1). The next run needs the snapshot of this run to send only the changes.')),
	array($names('tank/data', 'bookmark'), $read('notify-detail.log')), 'no bookmark, and the notification says so');
same('', (string)@file_get_contents($work.'/pool/holds'), 'the run\'s own holds are off: only a copy of the newest snapshot keeps one then');
same('warning: '.$wiki.'no-bookmark-for-the-next-run', $linked(), 'with its View link');
same(1, substr_count((string)@file_get_contents(zfsmLogFile()), 'Replication of tank/data@b to backup/data finished (in full). The bookmark for the next run could not be made: zfs bookmark failed (exit 1). The next run needs the snapshot of this run to send only the changes.'."\n"),
	'as does the log');
file_put_contents($work.'/pool/marks', "tank/data@c\t13\t30\n", FILE_APPEND);
@unlink($work.'/notify-detail.log');
putenv('ZFSM_TEST_SEND_FAIL=1');
same(array(1, '', array('warning: Replication of tank/data@c to backup/data failed: warning: cannot send \'tank/data@c\': Input/output error.')), array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), (string)@file_get_contents($work.'/pool/holds'), $read('notify-detail.log')), 'nor does the next one that fails keep any');
putenv('ZFSM_TEST_SEND_FAIL');

// A copy whose newest snapshot was deleted there: Snapshots Admin marks that snapshot and Delete's review says so (zfsmCopyBases); the
// next run fails and says what to do (Warnings), by hand or scheduled; once the copy is back at its newest snapshot left, a run lands.
$fresh();
same(array(0, 0), array(zfsmRunReplicate('tank/data', 'a', 'backup/data'), zfsmRunReplicate('tank/data', 'b', 'backup/data')), 'a copy and its changes');
runProcess('zfs', array('snapshot', 'tank/data@c'));
same(array(array('backup/data' => 'backup/data@b'), array('backup/data' => 'backup/data@b'), array()), array(zfsmCopyBases('backup/data', false), zfsmCopyBases('backup', true), zfsmCopyBases('tank/data', false)),
	'the Read Only copy has its newest snapshot marked, read alone or from the pool down; the dataset, not Read Only, has none');
$deleting = zfsmDestroyPreview('backup/data@b', 0);
same(array(array(), array('backup/data@b'), true), array(zfsmDestroyPreview('backup/data@a', 0)['copy_bases'], $deleting['copy_bases'], $deleting['can_proceed']), 'only a review that deletes the newest names it, and may go ahead');
same(false, empty(zfsmDeleteSnapshotsReviewed('backup/data@b', 0, $deleting['token'])['succeeded']), 'deleted');
$reset();
same(1, zfsmRunReplicate('tank/data', 'c', 'backup/data'), 'the next run fails');
same(array('warning: Replication of tank/data@c to backup/data failed: cannot receive incremental stream: destination backup/data has been modified. The copy changed after its newest snapshot, usually because a newer one was deleted from it. Roll the copy back to its newest snapshot, then replicate again.'),
	$read('notify-detail.log'), 'and says what to do');
same('warning: '.$wiki.'the-copy-changed-after-its-newest-snapshot', $linked(), 'with its View link');
$told = array();
same(1, zfsmRunReplicate('tank/data', 'c', 'backup/data', null, false, '', array('notify' => function($title, $text, $type) use (&$told) { $told[] = $type.': '.$text; })), 'a scheduled run fails too');
same(array('warning: Replication of tank/data@c to backup/data failed: cannot receive incremental stream: destination backup/data has been modified. The copy changed after its newest snapshot, usually because a newer one was deleted from it. Roll the copy back to its newest snapshot, and the next run sends the changes.'),
	$told, 'and says its next run sends the changes');
same(false, empty(rollbackDatasetSnapshot('backup/data@a')['succeeded']), 'the copy rolled back to its newest snapshot left');
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/data'), 'and the next run lands');
same(array('backup/data@a', 'backup/data@c'), $names('backup/data', 'snapshot'), 'with the changes since that snapshot');

// Delete over several datasets: one review for all, which names each copy's newest; the one ZFS refuses stays, and the others still go.
$fresh();
foreach (array('backup/data', 'backup/two') as $copy) foreach (array('a', 'b') as $name) same(0, zfsmRunReplicate('tank/data', $name, $copy), "$copy has $name");
$both = "backup/data@b\nbackup/two@b";
$review = zfsmDestroyPreview($both, 0);
same(array(array('backup/data@b', 'backup/two@b'), array('backup/data@b', 'backup/two@b'), true), array($review['objects'], $review['copy_bases'], $review['can_proceed']), 'the newest of each copy is named');
same(array(), zfsmDestroyPreview("backup/data@a\nbackup/two@a", 0)['copy_bases'], 'not while a newer one stays in each');
putenv('ZFSM_TEST_DESTROY_FAIL=backup/data@b');
same(array('succeeded' => array('backup/two@b' => 0), 'failed' => array('backup/data@b' => "cannot destroy 'backup/data@b': Input/output error")), zfsmDeleteSnapshotsReviewed($both, 0, $review['token']), 'one refused: the answer says which stayed, and why');
putenv('ZFSM_TEST_DESTROY_FAIL');
same(array(array('backup/data@a', 'backup/data@b'), array('backup/two@a')), array($names('backup/data', 'snapshot'), $names('backup/two', 'snapshot')), 'and the other is gone');

// After Make Permanent: the copy's newest snapshot went with the aside, and the dataset's mark for that copy (zfsmReplicaRollName) lets its next run
// roll it back to the newest snapshot both hold, shown in the plan, told and logged; the mark then goes. Without the mark, today's refusal.
$permanent = function($marked = true) use ($fresh, $reset, $bookmark) {
	$fresh();
	same(array(0, 0), array(zfsmRunReplicate('tank/data', 'a', 'backup/data'), zfsmRunReplicate('tank/data', 'b', 'backup/data')), 'a copy and its changes');
	runProcess('zfs', array('snapshot', 'backup/data@byhand'));
	same(array(0, 0), array(runProcess('zfs', array('destroy', 'tank/data@b'))['code'], runProcess('zfs', array('destroy', $bookmark('backup/data', 'b')))['code']), 'b gone with the aside');
	if ($marked) same(0, runProcess('zfs', array('bookmark', 'tank/data@a', 'tank/data#zfsmr_'.bin2hex('backup/data')))['code'], 'Make Permanent\'s mark');
	runProcess('zfs', array('snapshot', 'tank/data@c'));
	$reset();
};
$permanent(false);
same('backup/data@byhand is not on this dataset, so backup/data can\'t be updated without destroying it', $refuse('c', 'backup/data'), 'no mark: the copy no longer matches');
$permanent();
$roll = 'tank/data#zfsmr_'.bin2hex('backup/data');
$plan = zfsmReplicatePlan('tank/data', 'c', 'backup/data');
same(array(true, 'incremental', 'tank/data@a', $roll, array('to' => 'a', 'guid' => '11', 'gone' => 'b, byhand')), array($plan['can_proceed'], $plan['mode'], $plan['base'], $plan['roll_mark'], $plan['rollback']),
	'the plan rolls the copy back to a, the newest snapshot both hold');
same(array(0, array('rollback -r backup/data@a'), array('send -P -v -L -i tank/data@a tank/data@c')), array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $calls('rollback'), $calls('send')), 'the run rolls back, then sends the changes');
same(array(array('backup/data@a', 'backup/data@c'), array('tank/data#'.zfsmReplicaBookmarkPrefix('backup/data').'c')), array($names('backup/data', 'snapshot'), $names('tank/data', 'bookmark')),
	'the copy holds a and c; the mark gone, the copy\'s bookmark at c');
same(array('normal: Replication of tank/data@c to backup/data finished (changes since a). The copy was first rolled back to a, destroying b, byhand.'), $read('notify-detail.log'), 'and told what went');
same(1, substr_count((string)file_get_contents(zfsmLogFile()), "Replication of tank/data to backup/data rolls the copy back to a, destroying b, byhand, which this dataset does not have\n"), 'and logged');
runProcess('zfs', array('snapshot', 'tank/data@d'));
same(array('incremental', null, null), array_values(array_intersect_key(zfsmReplicatePlan('tank/data', 'd', 'backup/data'), array('mode' => 1, 'roll_mark' => 1, 'rollback' => 1))), 'and nothing to roll back after');
// By hand, a rollback needs Destructive Mode (README), in the dialog and at the start; with Replace ticked the old copy goes aside instead.
$permanent();
$off = 'backup/data could not be rolled back to a: '.ZFSM_DESTRUCTIVE_OFF;
same(array($off, array('tank/data' => $off), array()), array(zfsmReplicatePreview('tank/data', 'c', 'backup/data', $cfg)['error'] ?? null, zfsmStartReplicate('tank/data', 'c', 'backup/data', $cfg)['failed'], $calls('rollback')),
	'Destructive Mode off: refused in the dialog and at the start, nothing rolled back');
$plan = zfsmReplicatePreview('tank/data', 'c', 'backup/data', $cfg, '', false, array('replace' => true));
same(array(true, true, null), array($plan['can_proceed'], is_string($plan['replace'] ?? null), $plan['rollback']), 'with Replace ticked: replaced instead');
same('a', zfsmReplicatePreview('tank/data', 'c', 'backup/data', array('destructive_mode' => 1) + $cfg)['rollback']['to'] ?? null, 'Destructive Mode on: the dialog rolls it back');
// A scheduled run tells it even while its schedule works (zfsmScheduleNotifier's news).
$permanent();
$told = array();
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/data', null, false, '', array('notify' => function($title, $text, $type, $news = false) use (&$told) { $told[] = array($type, $news); })), 'a scheduled run');
same(array(array('normal', true)), $told, 'news, told while its schedule works');
// A hold on a snapshot that would go (Snapshots Admin's Hold): zfs would destroy the others, then refuse; so nothing is rolled back or sent,
// and the snapshot the run took goes.
$permanent();
runProcess('zfs', array('hold', 'mine', 'backup/data@byhand'));
$held = 'backup/data could not be rolled back to a: backup/data@byhand is held, and the rollback would destroy it: release its hold first';
same($held, $refuse('c', 'backup/data'), 'the plan refuses it');
$plan = zfsmReplicatePlan('tank/data', 'c', 'backup/data', array('replace' => true));
same(array(true, true, null), array($plan['can_proceed'], is_string($plan['replace'] ?? null), array_key_exists('rollback', $plan) ? $plan['rollback'] : 'no key'), 'with Replace ticked: replaced, the old copy kept aside, not rolled back');
same(array(1, array(), array(), array('backup/data@a', 'backup/data@b', 'backup/data@byhand'), array('tank/data@a', 'tank/data@c')),
	array(zfsmRunReplicate('tank/data', 'repl-1', 'backup/data', null, true), $calls('rollback'), $calls('send'), $names('backup/data', 'snapshot'), $names('tank/data', 'snapshot')),
	'and so the run: nothing destroyed');
same(array("warning: Replication of tank/data to backup/data not started: $held"), $read('notify-detail.log'), 'says why');
runProcess('zfs', array('hold', 'mine', 'backup/data@b'));
same(array(1, array('backup/data@a', 'backup/data@b', 'backup/data@byhand'), array('tank/data@a', 'tank/data@c')),
	array(runProcess('zfs', array('rollback', '-r', 'backup/data@a'))['code'], $names('backup/data', 'snapshot'), $names('tank/data', 'snapshot')), 'the fake zfs, each newer one held: refused, every mark kept');
runProcess('zfs', array('release', 'mine', 'backup/data@b'));
putenv('ZFSM_TEST_HOLDS_READ_FAIL=1');
same("backup/data could not be rolled back to a: whether its newer snapshots are held could not be read: cannot get holds for 'backup/data@b': permission denied", $refuse('c', 'backup/data'), 'holds unread');
putenv('ZFSM_TEST_HOLDS_READ_FAIL');
same(array(0, array('backup/data@a', 'backup/data@c')), array((runProcess('zfs', array('release', 'mine', 'backup/data@byhand')) + array('code' => 1))['code'] === 0 ? zfsmRunReplicate('tank/data', 'c', 'backup/data') : -1,
	$names('backup/data', 'snapshot')), 'released, the next run rolls back and lands');
// A copy made writable (Edit's Read Only): a rollback would lose what was written to it, so none; nor when that can't be read.
$permanent();
runProcess('zfs', array('set', 'readonly=off', 'backup/data'));
same('backup/data could not be rolled back to a: it is not read-only, and a rollback would lose what was written to it', $refuse('c', 'backup/data'), 'a copy not read-only');
putenv('ZFSM_TEST_PROP_FAIL=backup/data readonly');
same("backup/data could not be rolled back to a: whether it is read-only could not be read: cannot get property for 'backup/data': Input/output error", $refuse('c', 'backup/data'), 'and one unread');
putenv('ZFSM_TEST_PROP_FAIL');
// A bookmark on the copy newer than a, as another tool's that copies it on: the rollback destroys it too, and says so; unread, none.
$permanent();
same(array(0, 0), array(runProcess('zfs', array('bookmark', 'backup/data@a', 'backup/data#old'))['code'], runProcess('zfs', array('bookmark', 'backup/data@byhand', 'backup/data#onward'))['code']), 'two bookmarks on the copy');
same('b, byhand, #onward', zfsmReplicatePlan('tank/data', 'c', 'backup/data')['rollback']['gone'] ?? null, 'the plan names the newer one it destroys');
putenv('ZFSM_TEST_BOOKMARK_LIST_FAIL=backup/data');
same("backup/data could not be rolled back to a: its bookmarks could not be read: cannot open 'backup/data': Input/output error", $refuse('c', 'backup/data'), 'bookmarks unread');
putenv('ZFSM_TEST_BOOKMARK_LIST_FAIL');
same(array(0, array('backup/data#old')), array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $names('backup/data', 'bookmark')), 'the run destroys it, not the older one');
same(array('normal: Replication of tank/data@c to backup/data finished (changes since a). The copy was first rolled back to a, destroying b, byhand, #onward.'), $read('notify-detail.log'), 'and says so');
// One whose snapshot there changed since the plan read it (by guid) is not rolled back.
$permanent();
$plan = zfsmReplicatePlan('tank/data', 'c', 'backup/data');
same(array('backup/data could not be rolled back to a: another snapshot has its name now', array()),
	array(zfsmReplicateRollBack(array('rollback' => array('guid' => '99') + $plan['rollback']) + $plan, 'tank/data', array('server' => '')), $calls('rollback')), 'another snapshot named so');
same("backup/data could not be rolled back to gone: cannot open 'backup/data@gone': dataset does not exist",
	zfsmReplicateRollBack(array('rollback' => array('to' => 'gone') + $plan['rollback']) + $plan, 'tank/data', array('server' => '')), 'and one gone');
// The mark, a bookmark of the snapshot switched to, keeps that one as the base once Keep removed it from the dataset.
runProcess('zfs', array('destroy', 'tank/data@a'));
$plan = zfsmReplicatePlan('tank/data', 'c', 'backup/data');
same(array($roll, 'a', 'a'), array($plan['base'] ?? $plan['error'], $plan['rollback']['to'] ?? null, $plan['since'] ?? null), 'a gone from the dataset: the mark is the base, the plan sends since a');
// No snapshot of the copy left on the dataset: the mark can't help, today's refusal.
runProcess('zfs', array('destroy', 'backup/data@a'));
same('backup/data@byhand is not on this dataset, so backup/data can\'t be updated without destroying it', $refuse('c', 'backup/data'), 'none shared: the copy no longer matches');
// A run from the mark says the snapshot it sends the changes since, not the mark's name.
$permanent();
runProcess('zfs', array('destroy', 'tank/data@a'));
same(array(0, array('normal: Replication of tank/data@c to backup/data finished (changes since a). The copy was first rolled back to a, destroying b, byhand.'), array('send -P -v -L -i '.$roll.' tank/data@c')),
	array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $read('notify-detail.log'), $calls('send')), 'the run from the mark says since a');
same(0, substr_count((string)file_get_contents(zfsmLogFile()), 'since zfsmr_'), 'and so does the log');
// Its copy back at a snapshot the dataset has (rolled back by hand): no rollback, and the mark goes once a run lands; one that can't go is told.
$permanent();
runProcess('zfs', array('rollback', '-r', 'backup/data@a'));
same(array(null, $roll), array(zfsmReplicatePlan('tank/data', 'c', 'backup/data')['rollback'], zfsmReplicatePlan('tank/data', 'c', 'backup/data')['roll_mark']), 'rolled back by hand: no rollback');
runProcess('zfs', array('destroy', 'tank/data@a'));
same(array($roll, null, 'a'), array_values(array_intersect_key(zfsmReplicatePlan('tank/data', 'c', 'backup/data'), array('base' => 1, 'rollback' => 1, 'since' => 1))), 'then a gone from the dataset: from the mark, since a');
runProcess('zfs', array('snapshot', 'tank/data@a'));
putenv('ZFSM_TEST_DESTROY_FAIL='.$roll);
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/data'), 'a run lands');
putenv('ZFSM_TEST_DESTROY_FAIL');
same(array("warning: Replication of tank/data@c to backup/data finished (changes since a). The mark that let this copy roll back could not be removed: cannot destroy '$roll': Input/output error."),
	$read('notify-detail.log'), 'the mark that stays is told');
same(0, zfsmRunReplicate('tank/data', 'd', 'backup/data', null, true), 'the next run');
same(array('tank/data#'.zfsmReplicaBookmarkPrefix('backup/data').'d'), $names('tank/data', 'bookmark'), 'takes the mark away');
// Of two snapshots both hold, the newest: only what the dataset does not have goes.
$fresh();
same(array(0, 0), array(zfsmRunReplicate('tank/data', 'a', 'backup/data'), zfsmRunReplicate('tank/data', 'b', 'backup/data')), 'a copy holding a and b');
runProcess('zfs', array('snapshot', 'backup/data@byhand'));
runProcess('zfs', array('bookmark', 'tank/data@b', $roll));
runProcess('zfs', array('snapshot', 'tank/data@c'));
same(array('tank/data@b', array('to' => 'b', 'guid' => '12', 'gone' => 'byhand')), array_values(array_intersect_key(zfsmReplicatePlan('tank/data', 'c', 'backup/data'), array('base' => 1, 'rollback' => 1))),
	'back to b, not a');
// The copy copied on (backup/data to tank/chain): its rollback destroys the mark there for tank/chain, so Make Permanent's mark at a takes its place
// first, and the next run to tank/chain rolls that one back too. One that can't be made stops the rollback: nothing destroyed, nothing sent.
$chain = 'backup/data#zfsmr_'.bin2hex('tank/chain');
$about = function($verb) use ($calls, $chain) { return count(array_filter($calls($verb), function($line) use ($chain) { return strpos($line, $chain) !== false; })); };
$chained = function() use ($permanent, $reset) {
	$permanent();
	same(array(0, 0), array(zfsmRunReplicate('backup/data', 'a', 'tank/chain'), zfsmRunReplicate('backup/data', 'byhand', 'tank/chain')), 'the copy copied on: a, then byhand');
	$reset();
};
$chained();
putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
same(array(1, array(), array('backup/data@a', 'backup/data@b', 'backup/data@byhand'), array('backup/data#'.zfsmReplicaBookmarkPrefix('tank/chain').'byhand')),
	array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $calls('send'), $names('backup/data', 'snapshot'), $names('backup/data', 'bookmark')), 'its mark not made: nothing rolled back or sent');
putenv('ZFSM_TEST_BOOKMARK_FAIL');
same(array("warning: Replication of tank/data to backup/data not started: backup/data could not be rolled back to a: cannot create bookmark '$chain': permission denied"),
	$read('notify-detail.log'), 'and says why');
$reset();
same(array(0, array('backup/data@a', 'backup/data@c'), array($chain)), array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $names('backup/data', 'snapshot'), $names('backup/data', 'bookmark')),
	'the copy rolls back to a: the mark for tank/chain there is Make Permanent\'s at a now');
same(array('normal: Replication of tank/data@c to backup/data finished (changes since a). The copy was first rolled back to a, destroying b, byhand, #'.zfsmReplicaBookmarkPrefix('tank/chain').'byhand.'),
	$read('notify-detail.log'), 'told with the mark it destroyed');
$reset();
same(array(0, array('rollback -r tank/chain@a'), array('tank/chain@a', 'tank/chain@c'), array('backup/data#'.zfsmReplicaBookmarkPrefix('tank/chain').'c')),
	array(zfsmRunReplicate('backup/data', 'c', 'tank/chain'), $calls('rollback'), $names('tank/chain', 'snapshot'), $names('backup/data', 'bookmark')), 'tank/chain rolls back to a in turn, and its mark goes');
// One of Make Permanent's for tank/chain already there, newer than a: it goes first, then is made again at a; one that can't go stops the rollback.
$chained();
runProcess('zfs', array('bookmark', 'backup/data@byhand', $chain));
putenv('ZFSM_TEST_DESTROY_FAIL='.$chain);
same("backup/data could not be rolled back to a: cannot destroy '$chain': Input/output error", zfsmReplicateRollBack(zfsmReplicatePlan('tank/data', 'c', 'backup/data'), 'tank/data', array('server' => '')),
	'the older one not removed: no rollback');
putenv('ZFSM_TEST_DESTROY_FAIL');
$reset();
same(array(0, array($chain => '11'), 1, 1), array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), array_column(zfsmReplicaMarks('backup/data', 'bookmark') ?? array(), 'guid', 'name'), $about('destroy'), $about('bookmark')),
	'then made again at a, by one destroy and one bookmark');
// Marks the rollback leaves are not carried: another copy's at a, and one of Make Permanent's for tank/chain already at a, which stays as it is.
$chained();
same(array(0, 0), array(zfsmRunReplicate('backup/data', 'a', 'tank/other'), runProcess('zfs', array('bookmark', 'backup/data@a', $chain))['code']), 'a copy at a, and the mark for tank/chain at a');
$reset();
same(array(0, array('backup/data#'.zfsmReplicaBookmarkPrefix('tank/other').'a', $chain), 0, 0),
	array(zfsmRunReplicate('tank/data', 'c', 'backup/data'), $names('backup/data', 'bookmark'), $about('bookmark'), $about('destroy')), 'none made or destroyed for them');
// Its reads: a list that fails, and the snapshot gone since the plan read it.
putenv('ZFSM_TEST_MARKS_FAIL=backup/data');
same('its snapshots and bookmarks could not be read', zfsmReplicateRollCarry('backup/data', 'a'), 'the copy\'s marks unread');
putenv('ZFSM_TEST_MARKS_FAIL');
same('backup/data@gone is gone', zfsmReplicateRollCarry('backup/data', 'gone'), 'and its snapshot gone');
// A schedule's run, with the copy gone: Make Permanent's mark, the only one left for it, says this dataset made a copy there before.
$permanent();
same(0, runProcess('zfs', array('destroy', '-r', 'backup/data'))['code'], 'the copy destroyed');
same('backup/data is gone, though this dataset made a copy there before; this schedule sends only changes, so replicate it once by hand to make a new copy',
	zfsmReplicatePlan('tank/data', 'c', 'backup/data', array('scheduled' => true))['error'] ?? 'proceeds', 'a schedule sends it in full no more');
same('full', zfsmReplicatePlan('tank/data', 'c', 'backup/data')['mode'] ?? null, 'by hand it does');

// When one side fails the other does too; the notification gives the side that failed first.
$fresh();
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a send that fails fails the run');
putenv('ZFSM_TEST_SEND_FAIL');
same(true, strpos($read('notify-detail.log')[0] ?? '', "failed: warning: cannot send 'tank/data@b': Input/output error.") !== false, 'with send\'s error, not receive\'s short stream: '.($read('notify-detail.log')[0] ?? ''));
$reset();
putenv('ZFSM_TEST_RECV_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a receive that fails fails the run');
putenv('ZFSM_TEST_RECV_FAIL');
same(true, strpos($read('notify-detail.log')[0] ?? '', 'failed: cannot receive new filesystem stream: out of space') !== false, 'with receive\'s error: '.($read('notify-detail.log')[0] ?? ''));
// Only send and receive hold the pipe between them: once receive stops, a send with more to write fails on it at once.
$reset();
putenv('ZFSM_TEST_RECV_FAIL=early');
putenv('ZFSM_TEST_SEND_PAD=1000000');
$began = microtime(true);
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a receive that stops before a long stream ends');
$took = microtime(true) - $began;
putenv('ZFSM_TEST_SEND_PAD');
putenv('ZFSM_TEST_RECV_FAIL');
same(array(true, true), array($took < 5, strpos($read('notify-detail.log')[0] ?? '', 'failed: cannot receive new filesystem stream: out of space') !== false), 'ends the send at once, with receive\'s reason: '.round($took, 1).'s');
$fresh();
putenv('ZFSM_TEST_SEND_FAIL_PART=1');
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a send that fails part-way fails the run');
putenv('ZFSM_TEST_SEND_FAIL_PART');
same(true, strpos($read('notify-detail.log')[0] ?? '', "failed: warning: cannot send 'tank/data@b': Input/output error.") !== false, 'with send\'s error, not receive\'s incomplete stream: '.($read('notify-detail.log')[0] ?? ''));
// A snapshot the run took for itself goes when nothing can carry the run on, and stays while a stopped run needs it.
$fresh();
putenv('ZFSM_TEST_RECV_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'repl-9', 'backup/data', null, true), 'a run that took its snapshot and failed');
putenv('ZFSM_TEST_RECV_FAIL');
same(false, in_array('tank/data@repl-9', $names('tank/data', 'snapshot'), true), 'leaves no snapshot behind');
$fresh();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/data', 'repl-10', 'backup/data', null, true), 'a run that took its snapshot and was cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(true, in_array('tank/data@repl-10', $names('tank/data', 'snapshot'), true), 'keeps it for the run that carries on');
// A token that can't be read may still be there: the snapshot stays, and the plan refuses rather than guess.
$fresh();
putenv('ZFSM_TEST_SEND_CUT=1');
putenv('ZFSM_TEST_TOKEN_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'repl-11', 'backup/data', null, true), 'a cut-off run whose token can\'t be read');
putenv('ZFSM_TEST_SEND_CUT');
same(true, in_array('tank/data@repl-11', $names('tank/data', 'snapshot'), true), 'keeps the snapshot it took');
same(true, strpos($read('notify-detail.log')[0] ?? '', 'incomplete stream. Whether it can carry on from where it stopped could not be read. The snapshot it took stays for the next try.') !== false, 'and says so: '.($read('notify-detail.log')[0] ?? ''));
same('warning: '.$wiki.'a-stopped-replication-that-cant-carry-on', $linked(), 'with its View link');
same('Could not check whether backup/data holds a part-received replication', $refuse('repl-11', 'backup/data'), 'the next plan refuses while the token can\'t be read');
putenv('ZFSM_TEST_TOKEN_FAIL');

// An encrypted dataset goes raw, so the copy stays locked with its key; a volume's copy takes volmode=none, not canmount, on every run.
$reset();
same(0, zfsmRunReplicate('tank/enc', 'e', 'backup/enc'), 'an encrypted dataset runs');
same(array('send -P -v -w tank/enc@e'), $calls('send'), 'sent raw (-w), without -L');
same(array(array('encryption' => 'aes-256-gcm', 'root' => 'backup/enc', 'keystatus' => 'unavailable', 'decrypted' => false), ''), zfsmReplicaTargetCrypt(array('server' => ''), 'backup/enc'),
	'read here, the copy is encrypted, its key not loaded, and unmarked');
putenv('ZFSM_TEST_CRYPT_FAIL=backup/enc');
same(array(null, "cannot get property for 'backup/enc': permission denied"), zfsmReplicaTargetCrypt(array('server' => ''), 'backup/enc'), 'a read that fails says why');
putenv('ZFSM_TEST_CRYPT_FAIL');
// Send: a new copy goes as picked, Decrypted with -L and marked (into a plain parent here, so the copy is plain); an existing copy goes
// as it was made, whatever is picked: decrypted when plain or marked, else raw.
$crypt = function($name) { return zfsmReplicaTargetCrypt(array('server' => ''), $name)[0]; };
$enc = function($snapshot, $dest, $decrypt) { $plan = zfsmReplicatePlan('tank/enc', $snapshot, $dest, array('decrypt' => $decrypt)); return $plan['can_proceed'] ? array($plan['raw'], $plan['how']) : $plan['error']; };
$decrypted = function($snapshot, $dest) { return zfsmRunReplicate('tank/enc', $snapshot, $dest, null, false, '', null, null, array('decrypt' => true)); };
$reset();
same(array(array(false, 'choice'), 0), array($enc('e', 'backup/dec', true), $decrypted('e', 'backup/dec')), 'Decrypted picked for a new copy plans it so, and runs');
same(array(array('send -P -v -L tank/enc@e'), array('receive -s -u -o readonly=on -o canmount=noauto -o zfs.master:raw=off backup/dec')), array($calls('send'), $calls('receive')),
	'sent with -L, without -w, and received marked');
same(array('encryption' => 'off', 'root' => '-', 'keystatus' => '-', 'decrypted' => true), $crypt('backup/dec'), 'that copy is plain and marked');
runProcess('zfs', array('snapshot', 'tank/enc@f'));
same(array(array(true, 'copy'), array(false, 'copy')), array($enc('f', 'backup/enc', true), $enc('f', 'backup/dec', false)), 'each existing copy goes as it was made, whatever is picked');
$reset();
same(array(0, 0), array($decrypted('f', 'backup/enc'), zfsmRunReplicate('tank/enc', 'f', 'backup/dec')), 'and both run');
same(array('send -P -v -w -i tank/enc@e tank/enc@f', 'send -P -v -L -i tank/enc@e tank/enc@f'), $calls('send'), 'the raw copy raw, the plain one decrypted');
// A decrypted send needs the dataset's key loaded, though zfs send -n passes without it: refused before anything is sent. Raw needs none.
file_put_contents($work.'/pool/props', "tank/enc\tkeystatus\tunavailable\n", FILE_APPEND);
runProcess('zfs', array('snapshot', 'tank/enc@g'));
same(array('The key of tank/enc is not loaded, so only Raw can send it: unlock it first', array(true, 'copy')), array($enc('g', 'backup/new', true), $enc('g', 'backup/enc', true)), 'a new copy picked Decrypted is refused; the raw copy goes');
$reset();
same(1, zfsmRunReplicate('tank/enc', 'g', 'backup/dec'), 'a run into the plain copy');
same(array(array(), array('warning: Replication of tank/enc to backup/dec not started: The key of tank/enc is not loaded, and backup/dec was made decrypted, so it takes only that: unlock it first')),
	array($calls('send'), $read('notify-detail.log')), 'sends nothing and says why');
same(array(0, array('send -P -v -w -i tank/enc@f tank/enc@g')), array(zfsmRunReplicate('tank/enc', 'g', 'backup/enc'), $calls('send')), 'the raw copy is sent with the key not loaded');
// A decrypted copy inside an encrypted dataset takes its key, marked; a raw one there keeps its own.
file_put_contents($work.'/pool/datasets', "backup/locked\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/enc\tkeystatus\tavailable\nbackup/locked\tencryption\taes-256-gcm\n", FILE_APPEND);
same(array(0, 0), array($decrypted('g', 'backup/locked/dec'), zfsmRunReplicate('tank/enc', 'g', 'backup/locked/raw')), 'a decrypted copy and a raw one into an encrypted dataset');
same(array('encryption' => 'aes-256-gcm', 'root' => 'backup/locked', 'keystatus' => 'available', 'decrypted' => true), $crypt('backup/locked/dec'), 'the decrypted one takes its key');
// One another tool made decrypted has no mark, so it goes raw, which zfs refuses; zfs set zfs.master:raw=off adopts it.
runProcess('zfs', array('inherit', 'zfs.master:raw', 'backup/locked/dec'));
runProcess('zfs', array('snapshot', 'tank/enc@h'));
$reset();
same(array(array(true, 'copy'), 1), array($enc('h', 'backup/locked/dec', false), zfsmRunReplicate('tank/enc', 'h', 'backup/locked/dec')), 'unmarked, it goes raw');
same(1, preg_match('/^warning: Replication of tank\/enc@h to backup\/locked\/dec failed: cannot receive incremental stream: IV set guid mismatch/', $read('notify-detail.log')[0] ?? ''), 'and fails with zfs\'s reason');
file_put_contents($work.'/pool/props', "backup/locked/dec\tzfs.master:raw\toff\n", FILE_APPEND);
same(array(false, 'copy'), $enc('h', 'backup/locked/dec', false), 'marked by hand, it goes decrypted');
// While that dataset's key is not loaded nothing decrypted goes into it, nor a new copy beside it; Raw can still make a new copy there.
file_put_contents($work.'/pool/props', "backup/locked\tkeystatus\tunavailable\n", FILE_APPEND);
same(array('The key of backup/locked/dec is not loaded, so nothing decrypted can be received into it: unlock it there first',
	'The key of backup/locked is not loaded, so a decrypted copy can\'t be received into it: unlock it there, or pick Raw', array(true, 'choice')),
	array($enc('h', 'backup/locked/dec', false), $enc('h', 'backup/locked/new', true), $enc('h', 'backup/locked/new', false)), 'the copy and a new decrypted one are refused, naming the dataset asked about');
// A raw copy whose key moved to its parent (zfs change-key -i) is no longer its own encryption root, but still takes raw with every key
// unloaded (OpenZFS 2.4.4): unmarked, it goes raw.
file_put_contents($work.'/pool/props', "backup/locked/raw\tencryptionroot\tbackup/locked\n", FILE_APPEND);
$reset();
same(array(array(true, 'copy'), 0, array('send -P -v -w -i tank/enc@g tank/enc@h')), array($enc('h', 'backup/locked/raw', true), $decrypted('h', 'backup/locked/raw'), $calls('send')),
	'Decrypted picked for it plans and sends raw');
// A stopped run carries on as it went, whatever is picked: raw from its token (rawok).
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(array(1, 1), array(zfsmRunReplicate('tank/enc', 'h', 'backup/cutraw'), $decrypted('g', 'backup/cutdec')), 'a raw run and a decrypted one cut off part-way');
putenv('ZFSM_TEST_SEND_CUT');
same(array(array(true, 'token'), array(false, 'token')), array($enc('e', 'backup/cutraw', true), $enc('e', 'backup/cutdec', false)), 'each carries on as it went');
file_put_contents($work.'/pool/props', "tank/enc\tkeystatus\tunavailable\n", FILE_APPEND);
same('The key of tank/enc is not loaded, and the run that stopped at backup/cutdec was decrypted, so only that carries it on: unlock it first', $enc('e', 'backup/cutdec', true), 'the decrypted one needs the key');
$reset();
same(array(0, array('send -P -v -t tok:tank/enc@h')), array(zfsmRunReplicate('tank/enc', 'e', 'backup/cutraw'), $calls('send')), 'the raw one carries on without it');
// A holder takes only a plain stream over it: Decrypted replaces it, marked, and Raw is still refused.
file_put_contents($work.'/pool/datasets', "backup/hold\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/enc\tkeystatus\tavailable\nbackup/hold\tzfs.master:holder\ton\n", FILE_APPEND);
same('backup/hold is an empty dataset that holds the copies below it. zfs cannot receive the raw copy of an encrypted dataset over it. Pick Decrypted under Send in Replicate', $enc('h', 'backup/hold', false), 'Raw onto a holder is refused');
$reset();
same(0, $decrypted('h', 'backup/hold'), 'Decrypted onto it runs');
same(array(array('receive -s -u -o readonly=on -F -o canmount=noauto -o zfs.master:raw=off backup/hold'), array('backup/hold@h'), array('encryption' => 'off', 'root' => '-', 'keystatus' => '-', 'decrypted' => true)),
	array($calls('receive'), $names('backup/hold', 'snapshot'), $crypt('backup/hold')), 'over it with -F, plain and marked');
$reset();
same(0, zfsmRunReplicate('tank/vol', 'v', 'backup/vol'), 'a volume runs');
same(array('receive -s -u -o readonly=on -o volmode=none backup/vol'), $calls('receive'), 'received read-only, without canmount, and not as a block device');
file_put_contents($work.'/pool/marks', "tank/vol@w\t32\t35\n", FILE_APPEND);
$reset();
same('incremental', zfsmReplicatePlan('tank/vol', 'w', 'backup/vol')['mode'], 'a volume\'s next run is incremental');
same(0, zfsmRunReplicate('tank/vol', 'w', 'backup/vol'), 'and runs');
same(array('receive -s -u -o readonly=on -o volmode=none backup/vol'), $calls('receive'), 'an incremental takes volmode=none too');
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/vol', 'v', 'backup/vol2'), 'a volume\'s first run cut off part-way');
putenv('ZFSM_TEST_SEND_CUT');
$reset();
same('resume', zfsmReplicatePlan('tank/vol', 'v', 'backup/vol2')['mode'], 'the next plan resumes it');
same(0, zfsmRunReplicate('tank/vol', 'v', 'backup/vol2'), 'and runs');
same(array('receive -s -u -o readonly=on -o volmode=none backup/vol2'), $calls('receive'), 'a resumed run takes volmode=none too');

// A snapshot's note goes with it to the copy, line breaks kept, as it is then; a copy of one with none gets none.
$fresh();
runProcess('zfs', array('set', "zfs.master:note=Before the update\nsecond line", 'tank/data@a'));
same(0, zfsmRunReplicate('tank/data', 'a', 'backup/data'), 'a snapshot with a note');
same(array('backup/data@a' => "Before the update\nsecond line"), zfsmSnapshotNotes('backup/data', false), 'its copy has the note, line breaks kept');
same(array('normal: Replication of tank/data@a to backup/data finished (in full).'), $read('notify-detail.log'), 'and the run says nothing more');
$reset();
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'the next, of a snapshot with none');
same(array(array('backup/data@a' => "Before the update\nsecond line"), array()), array(zfsmSnapshotNotes('backup/data', false), array_values(preg_grep('/^set /', $read('calls.log')))), 'sets none');
// A note changed later stays as it was on the copy: a run carries only the note of the snapshot it sends.
runProcess('zfs', array('set', 'zfs.master:note=Changed', 'tank/data@a'));
runProcess('zfs', array('snapshot', 'tank/data@c'));
runProcess('zfs', array('set', 'zfs.master:note=After', 'tank/data@c'));
$reset();
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/data'), 'an incremental run');
same(array('backup/data@a' => "Before the update\nsecond line", 'backup/data@c' => 'After'), zfsmSnapshotNotes('backup/data', false), 'gives c its note, and a keeps the one it had');
// The copy lands whatever happens to the note, and the run says why the copy has none.
$noted = function($snapshot, $note, $env) use ($reset, $read) {
	runProcess('zfs', array('snapshot', 'tank/data@'.$snapshot));
	if ($note !== '') runProcess('zfs', array('set', 'zfs.master:note='.$note, 'tank/data@'.$snapshot));
	$reset();
	putenv($env);
	$code = zfsmRunReplicate('tank/data', $snapshot, 'backup/data');
	putenv(strtok($env, '='));
	return array($code, $read('notify-detail.log'), zfsmSnapshotNotes('backup/data', false)['backup/data@'.$snapshot] ?? null);
};
same(array(0, array('warning: Replication of tank/data@d to backup/data finished (changes since c). The note of the snapshot could not be put on the copy: cannot set property for \'backup/data@d\': permission denied.'), null),
	$noted('d', 'Kept here', 'ZFSM_TEST_SET_FAIL_PROP=zfs.master:note'), 'a note zfs set refuses');
same(array(0, array('warning: Replication of tank/data@e to backup/data finished (changes since d). The notes of tank/data could not be read, so the copy has no note.'), null),
	$noted('e', 'Kept here', 'ZFSM_TEST_NOTES_FAIL=1'), 'notes that could not be read');
same(array(0, array('warning: Replication of tank/data@f to backup/data finished (changes since e). The note of the snapshot could not be put on the copy: keep the note to 255 characters or fewer.'), null),
	$noted('f', str_repeat('n', 256), 'ZFSM_TEST_UNUSED=1'), 'a note set at a shell past what a note may hold');
// The note goes as it was when the send started: one changed during the send stays on the source only.
$fake_zfs = zfsmCommandPath('zfs');
mkdir($work.'/editbin');
file_put_contents($work.'/editbin/zfs', "#!/bin/sh\nif [ \"\$1\" = send ] && [ \"\$4\" != -n ]; then ".escapeshellarg($fake_zfs)." set 'zfs.master:note=Changed during the send' tank/data@g; fi\nexec ".escapeshellarg($fake_zfs)." \"\$@\"\n");
chmod($work.'/editbin/zfs', 0755);
copy(dirname($fake_zfs).'/zpool', $work.'/editbin/zpool') && chmod($work.'/editbin/zpool', 0755);
runProcess('zfs', array('snapshot', 'tank/data@g'));
runProcess('zfs', array('set', 'zfs.master:note=Before the send', 'tank/data@g'));
$reset();
putenv('ZFSM_TEST_BIN_DIR='.$work.'/editbin');
$edited = zfsmRunReplicate('tank/data', 'g', 'backup/data');
putenv('ZFSM_TEST_BIN_DIR='.dirname($fake_zfs));
same(array(0, 'Before the send', 'Changed during the send'), array($edited, zfsmSnapshotNotes('backup/data', false)['backup/data@g'] ?? null, zfsmSnapshotNotes('tank/data', false)['tank/data@g'] ?? null), 'a note changed during the send');

// One run per dataset: while another holds the lock, a second neither plans nor runs.
$fresh();
$lock_file = zfsmJobLockFile('tank/data', 'replicate');
@mkdir(dirname($lock_file), 0700, true);
$held = fopen($lock_file, 'c');
flock($held, LOCK_EX);
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/data'), 'a second run steps aside');
same(array(), $calls('send'), 'and sends nothing');
same('A replication of this dataset is already running', zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg)['error'], 'the dialog says one is running');
$props = is_file($work.'/pool/props') ? file_get_contents($work.'/pool/props') : '';
file_put_contents($work.'/pool/props', $props."tank/data\tmountpoint\tlegacy\n");
$opened = zfsmReplicatePreview('tank/data', '', '', $cfg, '', true);
file_put_contents($work.'/pool/props', $props);
same(array('A replication of this dataset is already running', 'tank/data is mounted legacy'), array($opened['error'], $opened['warning']['fact'] ?? null), 'and opened then, it still warns');
flock($held, LOCK_UN);
fclose($held);

// The dialog: snapshots newest first; with a snapshot taken now the size isn't known yet.
$preview = zfsmReplicatePreview('tank/data', '', '', $cfg);
same(array(array('b', 'a'), null, array(), false), array($preview['snapshots'], $preview['last_destination'], $preview['servers'], $preview['can_proceed']), 'snapshots newest first, no servers to send to, and nothing to plan without a destination');
$preview = zfsmReplicatePreview('tank/data', '', 'backup/data', $cfg);
same(array(true, 'full', null), array($preview['can_proceed'], $preview['mode'], $preview['size']), 'a snapshot taken now: planned, size unknown');
$send = function($zdataset) use ($cfg) { return zfsmReplicatePreview($zdataset, '', '', $cfg, '', true)['encrypted'] ?? null; };
$shown = array($send('tank/data'), $send('tank/enc'));
putenv('ZFSM_TEST_CRYPT_FAIL=tank/data');
$shown[] = $send('tank/data');
putenv('ZFSM_TEST_CRYPT_FAIL');
same(array(false, true, true), $shown, 'Send shows for an encrypted dataset, and for one whose encryption is unread, as the plan reads it again');
// Opening, it warns of a dataset repeats leave out, such as one made Read Only; a plan, with a destination or not yet, has none.
$props = is_file($work.'/pool/props') ? file_get_contents($work.'/pool/props') : '';
$opened = zfsmReplicatePreview('tank/data', '', '', $cfg, '', true)['warning'];
file_put_contents($work.'/pool/props', $props."tank/data\treadonly\ton\n");
same(array(null, array('fact' => 'tank/data is Read Only', 'impact' => 'Scheduled snapshots and copies skip it', 'guide' => 'read-only'), false, false),
	array($opened, zfsmReplicatePreview('tank/data', '', '', $cfg, '', true)['warning'], array_key_exists('warning', zfsmReplicatePreview('tank/data', '', '', $cfg)),
		array_key_exists('warning', zfsmReplicatePreview('tank/data', '', 'backup/data', $cfg))),
	'none for a dataset a repeat copies; one when it is Read Only; none in a plan');
file_put_contents($work.'/pool/props', $props);

// The dialog reads the dataset's snapshots once per change, and a start plans without the size estimate, which the job makes.
$reset();
zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg);
same(1, count(array_filter($read('calls.log'), function($line) { return strpos($line, 'list -H -p -d 1 -t snapshot,bookmark') === 0 && substr($line, -10) === ' tank/data'; })), 'one listing of the dataset\'s snapshots per preview');
$reset();
same(null, zfsmReplicatePlan('tank/data', 'b', 'backup/data', array('estimate' => false))['size'], 'a plan without its estimate');
same(array(), array_values(array_filter($read('calls.log'), function($line) { return strpos($line, 'send ') === 0; })), 'runs no zfs send at all');

// A snapshot taken now is named before the run, so the bookmark it needs is checked as well; and only the plugin's own bookmarks name a destination.
// tank/data#zfsm_ plus the hex of this name (2 x 117) plus _ is 250, which fits; the new snapshot's repl-<14 digits> takes it past ZFS's 255.
$long = 'backup/'.str_repeat('x', 110);
same('The names are too long for the bookmark that keeps the next replication incremental', zfsmReplicatePreview('tank/data', '', $long, $cfg)['error'], 'a new snapshot whose bookmark would be too long');
same($warning('The names are too long for this copy\'s bookmark', 'Replicate can\'t send it', 'names-too-long'), $guide(zfsmReplicatePreview('tank/data', '', $long, $cfg)), 'is a warning in the dialog');
$other = function($named) { return array('name' => 'tank/data#zfsm_'.bin2hex($named).'_daily', 'guid' => '1', 'txg' => 1); };
same(array(null, null, null), array_map('zfsmReplicaLastDestination', array(array(array('name' => 'tank/data#zfsm_ab_daily', 'guid' => '1', 'txg' => 1)), array($other('a@b@c/d')), array($other('bad name@pool/copy')))), 'another tool\'s zfsm_ bookmark names no destination');
same(array('server' => '', 'dest' => 'backup/rolled'), zfsmReplicaLastDestination(array($other('backup/other'), array('name' => zfsmReplicaRollName('tank/data', 'backup/rolled'), 'guid' => '2', 'txg' => 2))),
	'Make Permanent\'s mark, newest, names its copy: after a switch made permanent, the dialog still offers the copy that got the newer snapshots');

// The job takes a new snapshot under its lock: none while another run holds it, and none left behind when the run can't go ahead.
$lock_file = zfsmJobLockFile('tank/data', 'replicate');
$held = fopen($lock_file, 'c');
flock($held, LOCK_EX);
same(0, zfsmRunReplicate('tank/data', 'repl-1', 'backup/data', null, true), 'with another run holding the lock, a second steps aside');
same(false, in_array('tank/data@repl-1', $names('tank/data', 'snapshot'), true), 'without taking its snapshot');
flock($held, LOCK_UN);
fclose($held);
$reset();
same(1, zfsmRunReplicate('tank/data', 'repl-2', 'nowhere/data', null, true), 'a run whose copy has nowhere to go does not start');
same(false, in_array('tank/data@repl-2', $names('tank/data', 'snapshot'), true), 'and removes the snapshot it took');
same(array('warning: Replication of tank/data to nowhere/data not started: The copy goes inside nowhere, which doesn\'t exist'), $read('notify-detail.log'), 'saying why');

// A start takes the snapshot, runs scripts/replicate.php in a session of its own and answers once it holds the lock.
$docroot = getenv('ZFSM_TEST_DOCROOT');
if (is_string($docroot) && is_file($docroot.'/plugins/zfs.master/scripts/replicate.php')) {
	$reset();
	$GLOBALS['docroot'] = $docroot;
	$GLOBALS['zfsm_php'] = PHP_BINARY;
	$answer = zfsmStartReplicate('tank/data', '', 'backup/data', array('snap_prefix' => 'repl-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1));
	same(array('tank/data' => 'Replication to backup/data started; a notification says when it is done'), $answer['succeeded'], 'a start with a snapshot taken now says it started');
	$background_lock = zfsmJobLockFile('tank/data', 'replicate');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	same(false, zfsmJobRunning($background_lock), 'and finishes, letting go of its lock');
	same(1, preg_match('/^backup\/data@repl-[0-9]{14}$/', $names('backup/data', 'snapshot')[0] ?? ''), 'the copy holds the snapshot it took');
	// A copy with a stopped run carries that run on, and the start says so instead of naming the snapshot picked.
	file_put_contents($work.'/pool/props', "backup/data\treceive_resume_token\ttok:tank/data@b\n", FILE_APPEND);
	$answer = zfsmStartReplicate('tank/data', 'a', 'backup/data', $cfg);
	same(array('tank/data' => 'Replication of tank/data@b to backup/data carries on from where it stopped; replicate again afterwards for newer snapshots; a notification says when it is done'), $answer['succeeded'], 'a resumed start says what it carries on');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	// The job's reason not to start reaches the page too: here its new snapshot's name is taken already.
	runProcess('zfs', array('snapshot', 'tank/data@repl-fixed'));
	$failed = zfsmStartReplicate('tank/data', '', 'backup/fresh', array('snap_prefix' => 'repl-', 'snap_pattern' => '\\f\\i\\x\\e\\d'))['failed']['tank/data'] ?? '';
	same("The replication could not be started: cannot create snapshot 'tank/data@repl-fixed': dataset already exists", $failed, 'a run refused in the job says why on the page');
	// Replace reaches the job: a start to a copy that went its own way renames it aside there.
	file_put_contents($work.'/pool/marks', "backup/data@stray3\t996\t800\n", FILE_APPEND);
	$reset();
	same(array('tank/data' => 'Replication to backup/data started; a notification says when it is done'), zfsmStartReplicate('tank/data', 'b', 'backup/data', $cfg, '', null, array('replace' => true))['succeeded'] ?? null, 'a start that replaces the copy');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	$to = $aside();
	same(array(array('backup/data@b'), true), array($names('backup/data', 'snapshot'), in_array($to.'@stray3', $names($to, 'snapshot'), true)), 'and the job renames it aside, then sends b in full');
	// Destructive Mode off, Replace ticked, a copy Make Permanent lets roll back: the job replaces it, as the dialog said, and rolls nothing back.
	$permanent();
	same(array('tank/data' => 'Replication to backup/data started; a notification says when it is done'), zfsmStartReplicate('tank/data', 'c', 'backup/data', $cfg, '', null, array('replace' => true))['succeeded'] ?? null,
		'a start by hand with Replace, Destructive Mode off');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	$to = $aside();
	same(array(array(), array('backup/data@c'), true), array($calls('rollback'), $names('backup/data', 'snapshot'), in_array($to.'@byhand', $names($to, 'snapshot'), true)), 'the job replaces it, nothing rolled back');
	$GLOBALS['docroot'] = $work.'/docroot';
} else {
	fwrite(STDERR, "FAILED: the background start needs ZFSM_TEST_DOCROOT with the plugin, as run_http_inventory_tests.sh sets it\n");
	exit(1);
}

// To a trusted server: the fake ssh (fixtures/fake_ssh) runs the real checker on the same fake pool, as a server sending to itself does.
mkdir($work.'/bin', 0700);
foreach (array('zfs', 'zpool') as $fake) copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_SSH_LOG='.$work.'/ssh.log');
putenv('ZFSM_TEST_PHP='.PHP_BINARY);
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
putenv('ZFSM_TEST_SENDER=tower');
putenv('ZFSM_TEST_FLASH_KEY='.$work.'/flash/ssh/id_ed25519');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same(true, isset(zfsmReplicaKeyMake()['key']), 'this server has its key, made by the real ssh-keygen');
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), 'and trusts nas');
$ssh = function() use ($read, $work) { $lines = $read('ssh.log'); @unlink($work.'/ssh.log'); return $lines; };
$logins = function($lines) { return array(count(array_keys($lines, 'login', true)), count(array_keys($lines, 'on the connection', true)), count(array_keys($lines, 'connection ends', true))); };
$left = function() use ($work) { return glob($work.'/state/replica-send/ssh-*') ?: array(); };
$fresh();
file_put_contents($work.'/pool/datasets', "backup/replicas\tfilesystem\n", FILE_APPEND);
$ssh();
$remote_mark = function($snapshot) { return 'tank/data#'.zfsmReplicaBookmarkPrefix('nas@backup/replicas/tower/data').$snapshot; };

// The dialog lists the servers; picking one shows its area, and a name with a / is refused there.
$preview = zfsmReplicatePreview('tank/data', '', '', $cfg);
same(array(array('nas'), null), array($preview['servers'], $preview['area']), 'the dialog offers nas, and asks it nothing until it is picked');
same(array(), $ssh(), 'so no ssh runs');
same('', zfsmReplicaRemoteAdd('2024', '10.0.20.12', 22, $host_key, zfsmKeyFingerprint($host_key)), 'a server named with digits only');
same('["nas","2024"]', json_encode(zfsmReplicatePreview('tank/data', '', '', $cfg)['servers']), 'is offered by its name, as the dialog compares names');
same('', zfsmReplicaRemoteRemove('2024'), 'and removed again');
$preview = zfsmReplicatePreview('tank/data', '', '', $cfg, 'nas');
same(array('backup/replicas/tower', '', false), array($preview['area'], $preview['error'], $preview['can_proceed']), 'picking nas shows its area');
$preview = zfsmReplicatePreview('tank/data', 'b', 'copies/data', $cfg, 'nas');
same('On nas the copy goes inside backup/replicas/tower, so give it one name with no slash, such as data', $preview['error'] ?? 'proceeds', 'a name with a / is refused there');
same(array(2, 0, 2), $logins($ssh()), 'one login each preview, ended after it');
same('No server or host here is named gone', zfsmReplicatePreview('tank/data', 'b', 'data', $cfg, 'gone')['error'], 'a server no longer trusted is refused');

// A first run sends in full into the area; later runs send the changes; the bookmark names the server, so a copy here keeps its own.
$target = zfsmReplicaTargetOpen('nas');
$plan = zfsmReplicatePlan('tank/data', 'b', 'data', array('target' => $target));
zfsmReplicaDisconnect($target);
same(array(true, 'full', 'backup/replicas/tower/data', 'nas'), array($plan['can_proceed'], $plan['mode'] ?? $plan['error'], $plan['dest'] ?? null, $plan['server'] ?? null), 'a first copy there is a full send: the checker says it doesn\'t exist');
$ssh();
same(0, zfsmRunReplicate('tank/data', 'b', 'data', null, false, 'nas'), 'it runs');
same(array('backup/replicas/tower/data@b'), $names('backup/replicas/tower/data', 'snapshot'), 'the copy there holds b');
same(array('receive -s -u -o readonly=on -x mountpoint -x volmode -x setuid -x devices -x exec -x sharenfs -x sharesmb -x snapdev -o zfs.master:raw=off backup/replicas/tower/data'), $calls('receive'), 'by the checker\'s receive: read-only, keeping the area\'s properties, marked as not raw');
same(array($remote_mark('b')), $names('tank/data', 'bookmark'), 'and the dataset a bookmark for nas\'s copy');
same(array('normal: Replication of tank/data@b to backup/replicas/tower/data on server nas finished (in full).'), $read('notify-detail.log'), 'the notification names the server');
same(array(1, 2, 1), $logins($ssh()), 'one login for the run: hello, then exists and the stream on that connection, which it ends');
same(array(), $left(), 'and the key\'s RAM copy is gone');
same(array('server' => 'nas', 'dest' => 'backup/replicas/tower/data'), zfsmReplicaLastDestination(zfsmReplicaMarks('tank/data')), 'the dialog offers nas\'s copy next');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@c'));
same(0, zfsmRunReplicate('tank/data', 'c', 'data', null, false, 'nas'), 'the next run');
same(array('send -P -v -L -i tank/data@b tank/data@c'), $calls('send'), 'sends the changes since b');
same(array($remote_mark('c')), $names('tank/data', 'bookmark'), 'and the bookmark moves to c');
same(array(1, 4, 1), $logins($ssh()), 'still one login: exists, token, snapshots and the stream ride it');
same(array('backup/replicas/tower/data on server nas already holds tank/data@c'), array(zfsmReplicatePreview('tank/data', 'c', 'data', $cfg, 'nas')['error']), 'the copy there is read back through the checker');
same(array('failed' => array('tank/data' => 'backup/replicas/tower/data on server nas already holds tank/data@c'), 'held' => true), array_diff_key(zfsmStartReplicate('tank/data', '', 'data', $cfg, 'nas', null, array('sends' => 'newest')), array('succeeded' => 1)),
	'a schedule that sends the newest is told so of a server too (zfsmScheduleAdd saves it)');
$marks_before = file_get_contents($work.'/pool/marks');
file_put_contents($work.'/pool/marks', preg_replace('/^tank\/data#.*\n/m', '', $marks_before)."tank/data@autosnap_2026-12-01_00:00:00_daily\t991\t991\n");
same(array('fact' => 'backup/replicas/tower/data on server nas may be a backup Syncoid made', 'impact' => 'Copies of the newest snapshot leave it as it is until tank/data is taken over', 'guide' => 'sanoid-or-syncoid-snapshots'),
	zfsmReplicatePreview('tank/data', '', 'data', $cfg, 'nas', false, array('sends' => 'newest'))['refusal'] ?? null, 'nor does it go into one there that no run here made, while the dataset has Syncoid\'s');
file_put_contents($work.'/pool/marks', $marks_before);
same('backup/replicas/tower/data on server nas already holds tank/data@c, which is newer than tank/data@b; only a copy on this server or a host is replaced',
	zfsmReplicatePreview('tank/data', 'b', 'data', $cfg, 'nas', false, array('replace' => true))['error'], 'and one there is never replaced');
same($warning('backup/replicas/tower/data on server nas already holds c, which is newer than b', 'Replicate can\'t send an older snapshot to it', 'the-copy-holds-a-newer-snapshot'),
	$guide(zfsmReplicatePreview('tank/data', 'b', 'data', $cfg, 'nas')), 'a copy there ahead of the snapshot is a warning');
file_put_contents($work.'/pool/datasets', "backup/replicas/tower/empty\tfilesystem\n", FILE_APPEND);
same($warning('backup/replicas/tower/empty on server nas already exists and has no snapshots', 'Replicate can\'t put a copy there', 'the-name-is-taken'),
	$guide(zfsmReplicatePreview('tank/data', 'b', 'empty', $cfg, 'nas')), 'and so is a name taken there');
file_put_contents($work.'/pool/datasets', implode('', array_filter(file($work.'/pool/datasets'), function($line) { return strpos($line, "backup/replicas/tower/empty\t") !== 0; })));
// A trusted server's checker rolls nothing back: with Make Permanent's mark, a copy there that no longer matches is refused with what to roll it
// back to there, in the dialog, at the start and in the run's notice, whatever Destructive Mode and Replace say; without the mark, as before.
$server_roll = zfsmReplicaRollName('tank/data', 'nas@backup/replicas/tower/data');
runProcess('zfs', array('snapshot', 'backup/replicas/tower/data@byhand'));
same('backup/replicas/tower/data@byhand is not on this dataset, so backup/replicas/tower/data on server nas can\'t be updated without destroying it',
	zfsmReplicatePreview('tank/data', 'c', 'data', $cfg, 'nas')['error'], 'no mark: the copy no longer matches');
runProcess('zfs', array('bookmark', 'tank/data@c', $server_roll));
$there = 'backup/replicas/tower/data on server nas could not be rolled back to c: a server with ZFS Master NG rolls back nothing it is sent, so roll it back there, destroying byhand, and the next replication adds to it';
same(array($there, $warning('backup/replicas/tower/data on server nas holds snapshots this dataset does not have: byhand', 'Replicate can\'t add to it until it is rolled back to c on nas', 'roll-a-copy-back-on-its-server')),
	array(zfsmReplicatePreview('tank/data', 'c', 'data', $cfg, 'nas')['error'], $guide(zfsmReplicatePreview('tank/data', 'c', 'data', $cfg, 'nas'))), 'the dialog: roll it back to c on nas');
same(array($there, array('tank/data' => 'Replication to data on server nas not started: '.$there)), array(zfsmReplicatePreview('tank/data', 'c', 'data', array('destructive_mode' => 1) + $cfg, 'nas', false, array('replace' => true))['error'],
	zfsmStartReplicate('tank/data', 'c', 'data', $cfg, 'nas')['failed']), 'with Destructive Mode and Replace too, and at the start');
$reset();
same(array(1, array(), array("warning: Replication of tank/data to data on server nas not started: $there"), 'warning: '.$wiki.'roll-a-copy-back-on-its-server'),
	array(zfsmRunReplicate('tank/data', 'c', 'data', null, false, 'nas'), $calls('receive'), $read('notify-detail.log'), $linked()), 'a run: nothing sent, its notice links the section');
runProcess('zfs', array('rollback', '-r', 'backup/replicas/tower/data@c'));
runProcess('zfs', array('snapshot', 'tank/data@d'));
$reset();
same(array(0, array('send -P -v -L -i tank/data@c tank/data@d'), array($remote_mark('d'))), array(zfsmRunReplicate('tank/data', 'd', 'data', null, false, 'nas'), $calls('send'), $names('tank/data', 'bookmark')),
	'rolled back there by hand: the next run adds to it, and the mark goes');
same(array(0, 0, 0, 0), array(runProcess('zfs', array('rollback', '-r', 'backup/replicas/tower/data@c'))['code'], runProcess('zfs', array('destroy', 'tank/data@d'))['code'],
	runProcess('zfs', array('destroy', $remote_mark('d')))['code'], runProcess('zfs', array('bookmark', 'tank/data@c', $remote_mark('c')))['code']), 'all set back to c');
// What stops the plan at nas's hello, or at this server's key before it: the error as the log has it, and the warning.
$hello = function() use ($cfg, $guide) { $plan = zfsmReplicatePreview('tank/data', 'c', 'data', $cfg, 'nas'); return array($plan['error'], $guide($plan)); };
putenv('ZFSM_TEST_ACCEPT=');
same(array('This server does not accept replicas from this key', $warning('nas doesn\'t accept copies from this server', 'Replicate can\'t send to it', 'copies-not-accepted')), $hello(), 'nas accepting nothing');
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
$prop("backup/replicas/tower\texec\ton");
same(array('backup/replicas/tower must keep mountpoint=none, volmode=none, setuid=off, devices=off, exec=off, so nothing replicated into it mounts or runs',
	$warning('A setting of backup/replicas/tower on nas was changed', 'nas refuses every copy into it', 'the-copies-dataset-was-changed')), $hello(), 'a property of the area there changed');
$prop("backup/replicas/tower\texec\toff");
$key = file_get_contents($work.'/flash/ssh/id_ed25519');
file_put_contents($work.'/flash/ssh/id_ed25519', '');
same(array('This server has no key yet, or its RAM copy could not be made', $warning('This server\'s key could not be used', 'Replicate can\'t send to another server', 'no-key-or-the-key-could-not-be-used')),
	$hello(), 'a key that could not be copied into memory');
file_put_contents($work.'/flash/ssh/id_ed25519', $key);
rename($work.'/flash/ssh/id_ed25519', $work.'/flash/id_aside');
same(array('This server has no key yet, or its RAM copy could not be made', $warning('This server has no key yet', 'Replicate can\'t send to another server', 'no-key-or-the-key-could-not-be-used')),
	$hello(), 'no key yet, with nas still trusted');
rename($work.'/flash/id_aside', $work.'/flash/ssh/id_ed25519');
same(array('backup/replicas/tower/data on server nas already holds tank/data@c', null), $hello(), 'with all set back, nas answers again');
same(null, zfsmReplicatePreview('tank/data', 'b', 'data', $cfg, 'gone')['refusal'] ?? null, 'any other reason a server can\'t be asked stays a red line');
// Only the answer this version's checker gives: one naming other properties, as another version might, is shown as it came.
same(array('backup/replicas/tower', null, null), array(zfsmReplicaAreaChangedIn(zfsmReplicaAreaChanged('backup/replicas/tower')),
	zfsmReplicaAreaChangedIn('backup/replicas/tower must keep exec=off, so nothing replicated into it mounts or runs'), zfsmReplicaAreaChangedIn(ZFSM_REPLICA_UNACCEPTED)), 'the area is read back only from that answer');
$ssh();

// A cut-off stream leaves a token there; the next run carries on from it. Keep Replicas 1 there, from its settings, removes nothing
// until a receive lands.
$reset();
runProcess('zfs', array('snapshot', 'tank/data@d'));
putenv('ZFSM_TEST_SEND_CUT=1');
putenv('ZFSM_TEST_REPLICA_KEEP=1');
same(1, zfsmRunReplicate('tank/data', 'd', 'data', null, false, 'nas'), 'a run cut off part-way fails');
putenv('ZFSM_TEST_SEND_CUT');
same(array('backup/replicas/tower/data@b', 'backup/replicas/tower/data@c'), $names('backup/replicas/tower/data', 'snapshot'), 'and the copy there loses nothing');
same(array('warning: Replication of tank/data@d to backup/replicas/tower/data on server nas failed: cannot receive incremental stream: checksum mismatch or incomplete stream. Replicate it again to carry on from where it stopped.'),
	$read('notify-detail.log'), 'with receive\'s first line only, and the token read there');
$reset();
same(0, zfsmRunReplicate('tank/data', 'b', 'data', null, false, 'nas'), 'the next run');
same(array('send -P -v -t tok:tank/data@d'), $calls('send'), 'carries on from the token there');
same(array($remote_mark('d')), $names('tank/data', 'bookmark'), 'and ends at d');
same(array('backup/replicas/tower/data@d'), $names('backup/replicas/tower/data', 'snapshot'), 'which alone stays there');
putenv('ZFSM_TEST_REPLICA_KEEP');
$ssh();

// Why a run fails: the checker's refusal, even after send's own error; send's error when the checker only saw no stream.
$reset();
$slots = array();
for ($slot = 0; $slot < 4; $slot++) $slots[] = zfsmReplicaReceiveSlot('backup/replicas/tower');
runProcess('zfs', array('snapshot', 'tank/data@e'));
putenv('ZFSM_TEST_SEND_FAIL_PART=1');
same(1, zfsmRunReplicate('tank/data', 'e', 'data', null, false, 'nas'), 'a receive the checker refuses fails the run');
putenv('ZFSM_TEST_SEND_FAIL_PART');
array_map('zfsmJobUnlock', $slots);
same(true, strpos($read('notify-detail.log')[0] ?? '', 'failed: No receive into backup/replicas/tower can start while four are running.') !== false, 'with the checker\'s reason: '.($read('notify-detail.log')[0] ?? ''));
$reset();
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'e', 'data', null, false, 'nas'), 'a send that fails at once');
putenv('ZFSM_TEST_SEND_FAIL');
same(true, strpos($read('notify-detail.log')[0] ?? '', "failed: warning: cannot send 'tank/data@e': Input/output error.") !== false, 'says send\'s error, not that the checker got no stream: '.($read('notify-detail.log')[0] ?? ''));
$reset();
putenv('ZFSM_TEST_SSH_DROP=100');
same(1, zfsmRunReplicate('tank/data', 'e', 'data', null, false, 'nas'), 'a connection that drops part-way');
putenv('ZFSM_TEST_SSH_DROP');
same(true, strpos($read('notify-detail.log')[0] ?? '', 'failed: The connection to nas dropped') !== false, 'says so: '.($read('notify-detail.log')[0] ?? ''));
$ssh();

// A server ssh can't reach is not asked again for a while, by any run or dialog; then it is.
$reset();
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.11 port 22: Connection refused');
same(1, zfsmRunReplicate('tank/data', 'e', 'data', null, false, 'nas'), 'a server that refuses the connection');
$refused = 'Nothing answers SSH at 10.0.20.11 port 22: turn SSH on there (Settings, Management Access, Use SSH), or check the port. ssh said: ssh: connect to host 10.0.20.11 port 22: Connection refused';
same(array('warning: Replication of tank/data to data on server nas not started: '.$refused), $read('notify-detail.log'), 'says what to do');
same(array(1, 0, 0), $logins(array_map(function($line) { return strpos($line, 'known ') === 0 ? 'login' : $line; }, $ssh())), 'after one try');
same(1, preg_match('/^'.preg_quote($refused, '/').'\. It can be tried again in (?:29|30) seconds$/D', zfsmReplicatePreview('tank/data', 'e', 'data', $cfg, 'nas')['error']), 'the dialog says when it is tried again');
same(1, preg_match('/^'.preg_quote($refused, '/').'\. It can be tried again in (?:29|30) seconds$/D', zfsmReplicaHello(zfsmReplicaRemote('nas'))['error'] ?? ''), 'and so does Settings\' Test');
same(array(), $ssh(), 'without trying');
putenv('ZFSM_TEST_SSH_FAIL');
touch(zfsmReplicaDownFile('nas'), time() - ZFSM_REPLICA_RETRY);
same(0, zfsmRunReplicate('tank/data', 'e', 'data', null, false, 'nas'), 'later it is tried again');
same(false, file_exists(zfsmReplicaDownFile('nas')), 'and the wait is over once it answers');
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.11 port 22: Connection refused');
same(true, isset(zfsmReplicaHello(zfsmReplicaRemote('nas'))['error']), 'a Test that fails starts the wait again');
putenv('ZFSM_TEST_SSH_FAIL');
$nas = zfsmReplicaRemote('nas');
same(array('', ''), array(zfsmReplicaRemoteRemove('nas'), zfsmReplicaRemoteAdd('nas', $nas['host'], $nas['port'], $nas['key'], zfsmKeyFingerprint($nas['key']))), 'nas removed and added again');
same(array('area' => 'backup/replicas/tower'), zfsmReplicaHello(zfsmReplicaRemote('nas')), 'is tried at once');
putenv('ZFSM_TEST_SSH_LOST=hello');
same(array('error' => 'The connection to nas dropped'), zfsmReplicaHello(zfsmReplicaRemote('nas')), 'a hello whose end there is lost after its answer is no answer');
putenv('ZFSM_TEST_SSH_LOST');
same(1, preg_match('/^The connection to nas dropped\. It can be tried again in (?:29|30) seconds$/D', zfsmReplicaHello(zfsmReplicaRemote('nas'))['error'] ?? ''), 'and the wait says so');
touch(zfsmReplicaDownFile('nas'), time() - ZFSM_REPLICA_RETRY);
putenv('ZFSM_TEST_SSH_FAIL=root@10.0.20.11: Permission denied (publickey,password,keyboard-interactive).');
zfsmReplicaHello(zfsmReplicaRemote('nas'));
putenv('ZFSM_TEST_SSH_FAIL');
$waited = zfsmReplicaHello(zfsmReplicaRemote('nas'))['error'] ?? '';
same(1, preg_match('/ssh said: root@10\.0\.20\.11: Permission denied \(publickey,password,keyboard-interactive\)\. It can be tried again in (?:29|30) seconds$/D', $waited), 'a wait after ssh\'s own sentence ends it once: '.$waited);
touch(zfsmReplicaDownFile('nas'), time() - ZFSM_REPLICA_RETRY);
// Past the dialog's read limit: a connection being made or ended leaves no key file behind, and ending one doesn't throw.
$timed_out = function($read) { try { zfsmWithDeadline(0, $read); return 'no throw'; } catch (ZFSMTimeout $timeout) { return $timeout->getMessage(); } };
$ssh();
same('ssh timed out before it started', $timed_out(function() { zfsmReplicaTargetOpen('nas'); }), 'the hello past the limit throws');
same(array(), $left(), 'with the key\'s RAM copy already gone');
$target = zfsmReplicaTargetOpen('nas');
same(array('no throw', array()), array($timed_out(function() use ($target) { zfsmReplicaDisconnect($target); }), $left()), 'ending one past the limit keeps what was read, and its key files go');
same(true, in_array('connection ends', $ssh(), true), 'and the connection ends all the same, as one whose command hangs there would outlive ControlPersist');
same(array(), $left(), 'every connection\'s key files are gone');
same(array('tank/data' => 'Replication to data on server gone not started: No server or host here is named gone'), zfsmStartReplicate('tank/data', 'e', 'data', $cfg, 'gone')['failed'], 'a start that fails names its server as a run does');
same(array('tank/data' => 'Replication on server gone not started: No server or host here is named gone'), zfsmStartReplicate('tank/data', 'e', "<b>\n", $cfg, 'gone')['failed'], 'with only the names that are valid');
same(array('tank/data' => 'A server\'s name is '.ZFSM_REPLICA_NAME_RULE), zfsmStartReplicate('tank/data', 'e', 'data', $cfg, "x\ny")['failed'], 'and none it was given that is not');

// A connection lost just as the receive ends there: the copy may hold the snapshot the run took, so the run keeps it as the next one's base.
$reset();
putenv('ZFSM_TEST_SSH_LOST=receive');
same(1, zfsmRunReplicate('tank/data', 'f', 'data', null, true, 'nas'), 'a run whose end there is lost');
putenv('ZFSM_TEST_SSH_LOST');
same(array(true, true), array(in_array('backup/replicas/tower/data@f', $names('backup/replicas/tower/data', 'snapshot'), true), in_array('tank/data@f', $names('tank/data', 'snapshot'), true)), 'the copy holds the snapshot it took, and so does the dataset');
same(true, strpos($read('notify-detail.log')[0] ?? '', 'failed: The connection to nas dropped; the copy there may hold it already, so the snapshot it took is kept.') !== false, 'says so: '.($read('notify-detail.log')[0] ?? ''));
runProcess('zfs', array('snapshot', 'tank/data@g'));
$target = zfsmReplicaTargetOpen('nas');
$plan = zfsmReplicatePlan('tank/data', 'g', 'data', array('target' => $target, 'estimate' => false));
zfsmReplicaDisconnect($target);
same(array('incremental', 'tank/data@f'), array($plan['mode'] ?? $plan['error'], $plan['base'] ?? null), 'and the next run there is incremental from it');
// Lost as an older one goes (Sends 'all'): the one the run took was not sent, so it goes, and nothing says it is kept.
$reset();
putenv('ZFSM_TEST_SSH_LOST=receive');
$notes = array();
same(1, zfsmRunReplicate('tank/data', 'g2', 'data', null, true, 'nas', array('notify' => function($title, $text, $type) use (&$notes) { $notes[] = $type.': '.$text; }), null, array('sends' => 'all')), 'a run whose end there is lost before its own');
putenv('ZFSM_TEST_SSH_LOST');
same(array(array('warning: Replication of tank/data@g to backup/replicas/tower/data on server nas failed: The connection to nas dropped.'), false, true), array($notes, in_array('tank/data@g2', $names('tank/data', 'snapshot'), true), in_array('tank/data@g', $names('tank/data', 'snapshot'), true)),
	'the snapshot it took goes, not the one it sent');
$ssh();
// A scheduled run there whose copy is gone sends it in full no more than one here does (tests/schedule_test.php): it notifies through its schedule.
$reset();
foreach (array('datasets', 'marks') as $file) file_put_contents($work.'/pool/'.$file, implode('', preg_grep('~^backup/replicas/tower/data[@\t]~', file($work.'/pool/'.$file), PREG_GREP_INVERT)));
$notes = array();
same(1, zfsmRunReplicate('tank/data', 'h', 'data', null, true, 'nas', array('notify' => function($title, $text, $type) use (&$notes) { $notes[] = $type.': '.$text; })), 'a scheduled run to nas whose copy is gone');
same(array('warning: Replication of tank/data to data on server nas not started: backup/replicas/tower/data on server nas is gone, though this dataset made a copy there before; this schedule sends only changes, so replicate it once by hand to make a new copy'),
	$notes, 'is refused, and says so through its schedule');
same(array(array(), false, array()), array($read('notify-detail.log'), in_array('tank/data@h', $names('tank/data', 'snapshot'), true), $calls('send')), 'with no other notification, no send, and without the snapshot it took');
$ssh();

// zstd: a run whose server has it too asks exists of the area there, which says so (zfsmServeReplica), and the stream goes through
// the real zstd at both ends; nas gets its own tools (fixtures/fake_ssh_serve.php). Without it at either end the stream goes as it is.
$zstd = trim((string)shell_exec('command -v zstd'));
same(true, $zstd !== '', 'zstd is installed, as tests/ci_php.sh installs it');
symlink($zstd, $work.'/bin/zstd');
mkdir($work.'/nasbin');
foreach (array('zfs', 'zpool') as $fake) copy($work.'/bin/'.$fake, $work.'/nasbin/'.$fake) && chmod($work.'/nasbin/'.$fake, 0755);
putenv('ZFSM_TEST_SERVE_BIN_DIR='.$work.'/nasbin');
$asked = function() use ($ssh) {
	return array_values(array_map(function($line) {
		preg_match('/zfsm-replica 1 ([a-z-]+)(?: ([0-9a-f]+))?(?: ([0-9a-f]+))?$/', $line, $match);
		return $match[1].(isset($match[2]) ? ' '.hex2bin($match[2]) : '').(isset($match[3]) ? ' '.hex2bin($match[3]) : '');
	}, preg_grep('/zfsm-replica 1 /', $ssh())));
};
$started = function() { preg_match_all('/ started: (.*)$/m', (string)@file_get_contents(zfsmLogFile()), $lines); return end($lines[1]); };
$z = 'backup/replicas/tower/zdata';
$reset();
same(0, zfsmRunReplicate('tank/data', 'g', 'zdata', null, false, 'nas'), 'a run to nas, which has no zstd');
same(array('hello', 'exists backup/replicas/tower', 'exists '.$z, 'receive '.$z), $asked(), 'asks the area, then sends as it is');
same(array($z.'@g'), $names($z, 'snapshot'), 'and the copy there holds g');
symlink($zstd, $work.'/nasbin/zstd');
symlink(trim((string)shell_exec('command -v prlimit')), $work.'/nasbin/prlimit');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z1'));
same(0, zfsmRunReplicate('tank/data', 'z1', 'zdata', null, false, 'nas'), 'once nas has zstd too');
same(array('hello', 'exists backup/replicas/tower', 'exists '.$z, 'token '.$z, 'snapshots '.$z, 'receive-zstd '.$z), $asked(), 'the stream goes through it');
same('zfs send -P -v -L -i tank/data@g tank/data@z1 | zstd -q -c -3 -T0 | ssh 10.0.20.11 zfsm-replica 1 receive-zstd '.bin2hex($z), $started(), 'as the log says');
$guid = function($snapshot) { return array_column(zfsmReplicaMarks(explode('@', $snapshot)[0], 'snapshot') ?? array(), 'guid', 'name')[$snapshot] ?? null; };
same(array(array($z.'@g', $z.'@z1'), $guid('tank/data@z1')), array($names($z, 'snapshot'), $guid($z.'@z1')), 'and lands whole, with the guid z1 has here');
same(array('normal: Replication of tank/data@z1 to '.$z.' on server nas finished (changes since g).'), $read('notify-detail.log'), 'saying so');
$reset();
same(0, zfsmRunReplicate('tank/enc', 'e', 'enc', null, false, 'nas'), 'an encrypted dataset to nas');
same(array('hello', 'exists backup/replicas/tower', 'exists backup/replicas/tower/enc', 'receive backup/replicas/tower/enc'), $asked(), 'goes raw as it is: zstd can\'t shrink it');
// The checker marks a copy whose stream isn't raw, and crypt reads only a copy's own mark: a raw copy received inside a marked one
// inherits it. An older checker has no crypt; a failed read or one that leaves a line out says why.
file_put_contents($work.'/pool/datasets', $z."/enc\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/props', $z."/enc\tencryption\taes-256-gcm\n".$z."/enc\tkeystatus\tunavailable\n", FILE_APPEND);
same(array("zfs.master:raw\toff\tinherited from ".$z), array_values(preg_grep('/^zfs\.master:raw\t/', zfsmLines(runProcess('zfs', zfsmReplicaCryptArgs($z.'/enc'))['output']))), 'a raw copy inside the plain one on nas inherits its mark');
$target = zfsmReplicaTargetOpen('nas');
$raw = function($root) { return array(array('encryption' => 'aes-256-gcm', 'root' => $root, 'keystatus' => 'unavailable', 'decrypted' => false), ''); };
same(array($raw('backup/replicas/tower/enc'), array(array('encryption' => 'off', 'root' => '-', 'keystatus' => '-', 'decrypted' => true), ''), $raw($z.'/enc')),
	array(zfsmReplicaTargetCrypt($target, 'backup/replicas/tower/enc'), zfsmReplicaTargetCrypt($target, $z), zfsmReplicaTargetCrypt($target, $z.'/enc')), 'there the raw copies read unmarked, the plain one marked');
same(array(null, "cannot open 'backup/replicas/tower/none': dataset does not exist"), zfsmReplicaTargetCrypt($target, 'backup/replicas/tower/none'), 'a read there that fails says why');
zfsmReplicaDisconnect($target);
file_put_contents($work.'/old_serve.php', '<?php
$command = (string)getenv("SSH_ORIGINAL_COMMAND");
if (strpos($command, "zfsm-replica 1 crypt ") === 0) { fwrite(STDERR, "Not a replication request\n"); exit(1); }
exec(escapeshellarg(PHP_BINARY)." -n ".escapeshellarg('.var_export(__DIR__.'/fixtures/fake_ssh_serve.php', true).'), $out, $code);
foreach ($out as $line) if ($line !== "crypt") echo $line, "\n";
exit($code);
');
putenv('ZFSM_TEST_SERVE='.$work.'/old_serve.php');
$target = zfsmReplicaTargetOpen('nas');
same(array(false, ''), zfsmReplicaTargetCrypt($target, $z), 'an older nas has no crypt');
zfsmReplicaDisconnect($target);
file_put_contents($work.'/part_serve.php', '<?php
exec(escapeshellarg(PHP_BINARY)." -n ".escapeshellarg('.var_export(__DIR__.'/fixtures/fake_ssh_serve.php', true).'), $out, $code);
foreach ($out as $line) if (strpos($line, "zfs.master:raw\t") !== 0) echo $line, "\n";
exit($code);
');
putenv('ZFSM_TEST_SERVE='.$work.'/part_serve.php');
$target = zfsmReplicaTargetOpen('nas');
same(array(null, 'the answer left part out'), zfsmReplicaTargetCrypt($target, $z), 'an answer without the mark is not read');
zfsmReplicaDisconnect($target);
same(array('hello', 'exists backup/replicas/tower', 'crypt backup/replicas/tower/enc', 'exists backup/replicas/tower', 'crypt '.$z, 'exists backup/replicas/tower', 'crypt '.$z.'/enc', 'exists backup/replicas/tower',
	'crypt backup/replicas/tower/none', 'hello', 'exists backup/replicas/tower', 'hello', 'exists backup/replicas/tower', 'crypt '.$z), $asked(), 'so it is asked only of the newer one');
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
// A run that asks the area for zstd keeps its answer for its plans (zfsmReplicaTargetZstd), but not a lost one.
$target = zfsmReplicaTargetOpen('nas');
putenv('ZFSM_TEST_SSH_LOST=exists');
$target = zfsmReplicaTargetZstd($target);
putenv('ZFSM_TEST_SSH_LOST');
same(array(null, false, array(array('encryption' => 'off', 'root' => '-', 'keystatus' => '-', 'decrypted' => true), ''), array('hello', 'exists backup/replicas/tower', 'exists backup/replicas/tower', 'crypt '.$z)),
	array($target['zstd'], isset($target['can']), zfsmReplicaTargetCrypt($target, $z), $asked()), 'after a lost answer, the next read asks the area again');
zfsmReplicaDisconnect($target);
@unlink(zfsmReplicaDownFile('nas'));
// There the copy decides too: the raw copy stays raw though Decrypted is picked. A decrypted new copy goes through zstd once the area it
// goes into is read as unlocked, and nas marks it, so a later run sends it decrypted though Raw is picked.
runProcess('zfs', array('snapshot', 'tank/enc@i'));
$e = 'backup/replicas/tower/enc';
$reset();
same(0, zfsmRunReplicate('tank/enc', 'i', 'enc', null, false, 'nas', null, null, array('decrypt' => true)), 'Decrypted picked for the raw copy on nas');
same(array(array('hello', 'exists backup/replicas/tower', 'exists '.$e, 'token '.$e, 'snapshots '.$e, 'crypt '.$e, 'receive '.$e), array('send -P -v -w -i tank/enc@e tank/enc@i')),
	array($asked(), $calls('send')), 'asks how it was made, and sends raw');
$reset();
same(0, zfsmRunReplicate('tank/enc', 'i', 'encdec', null, false, 'nas', null, null, array('decrypt' => true)), 'a new copy there, Decrypted');
same(array(array('hello', 'exists backup/replicas/tower', 'exists '.$e.'dec', 'crypt backup/replicas/tower', 'receive-zstd '.$e.'dec'), array('send -P -v -L tank/enc@i')),
	array($asked(), $calls('send')), 'reads the area, then sends decrypted through zstd');
runProcess('zfs', array('snapshot', 'tank/enc@j'));
$reset();
same(array(0, array('send -P -v -L -i tank/enc@i tank/enc@j')), array(zfsmRunReplicate('tank/enc', 'j', 'encdec', null, false, 'nas'), $calls('send')), 'Raw picked for it next: sent decrypted');
// An older nas can't mark a decrypted copy, so Decrypted makes no new copy there; an existing one goes as picked, and zfs refuses the wrong one.
putenv('ZFSM_TEST_SERVE='.$work.'/old_serve.php');
runProcess('zfs', array('snapshot', 'tank/enc@k'));
$target = zfsmReplicaTargetOpen('nas');
$old = function($zdest, $decrypt) use ($target) { $plan = zfsmReplicatePlan('tank/enc', 'k', $zdest, array('target' => $target, 'decrypt' => $decrypt)); return $plan['can_proceed'] ? array($plan['raw'], $plan['how']) : $plan['error']; };
same(array('nas runs an older ZFS Master NG, which can\'t mark a decrypted copy: update it there, or pick Raw', array(true, 'choice'), array(true, 'old')),
	array($old('encnew', true), $old('encnew', false), $old('encdec', false)), 'an older nas: a new copy only Raw; an existing one as picked');
zfsmReplicaDisconnect($target);
$reset();
same(1, zfsmRunReplicate('tank/enc', 'k', 'encdec', null, false, 'nas'), 'so a raw run into the plain copy');
same(array('warning: Replication of tank/enc@k to '.$e.'dec on server nas failed: cannot receive incremental stream: cannot perform raw receive on top of existing unencrypted dataset.'), $read('notify-detail.log'), 'fails with zfs\'s reason');
same(0, zfsmRunReplicate('tank/enc', 'k', 'encdec', null, false, 'nas', null, null, array('decrypt' => true)), 'and Decrypted runs');
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
$ssh();
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z2'));
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/data', 'z2', 'zdata', null, false, 'nas'), 'a stream cut off part-way');
putenv('ZFSM_TEST_SEND_CUT');
same(array('warning: Replication of tank/data@z2 to '.$z.' on server nas failed: cannot receive incremental stream: checksum mismatch or incomplete stream. Replicate it again to carry on from where it stopped.'),
	$read('notify-detail.log'), 'fails with receive\'s reason, through both zstd');
$reset();
same(0, zfsmRunReplicate('tank/data', 'z1', 'zdata', null, false, 'nas'), 'and the next run');
same(array('send -P -v -t tok:tank/data@z2'), $calls('send'), 'carries on from the token there');
same(array($z.'@g', $z.'@z1', $z.'@z2'), $names($z, 'snapshot'), 'through zstd again');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z3'));
putenv('ZFSM_TEST_SSH_DROP=100');
same(1, zfsmRunReplicate('tank/data', 'z3', 'zdata', null, false, 'nas'), 'a connection that drops part-way through a compressed stream');
putenv('ZFSM_TEST_SSH_DROP');
same(array('warning: Replication of tank/data@z3 to '.$z.' on server nas failed: The connection to nas dropped.'), $read('notify-detail.log'), 'says so, not zstd\'s reason');
$ssh();
// zstd failing here: its own line says why, as send saw only the pipe close.
unlink($work.'/bin/zstd');
file_put_contents($work.'/bin/zstd', "#!/bin/sh\nhead -c 1 > /dev/null\necho 'zstd: error 11 : Allocation error : not enough memory' >&2\nexit 11\n");
chmod($work.'/bin/zstd', 0755);
$reset();
same(1, zfsmRunReplicate('tank/data', 'z3', 'zdata', null, false, 'nas'), 'a run whose zstd fails here');
same(array('warning: Replication of tank/data@z3 to '.$z.' on server nas failed: zstd: error 11 : Allocation error : not enough memory.'), $read('notify-detail.log'), 'says zstd\'s reason');
same(array($z.'@g', $z.'@z1', $z.'@z2'), $names($z, 'snapshot'), 'and the copy there gains nothing');
unlink($work.'/bin/zstd');
$ssh();
$reset();
same(0, zfsmRunReplicate('tank/data', 'z3', 'zdata', null, false, 'nas'), 'with no zstd here');
same(array('hello', 'exists '.$z, 'token '.$z, 'snapshots '.$z, 'receive '.$z), $asked(), 'nas is not asked about it, and the stream goes as it is');
same(array($z.'@g', $z.'@z1', $z.'@z2', $z.'@z3'), $names($z, 'snapshot'), 'and lands');
// A note goes to nas too, once nas says it takes them; an older nas is never sent one, and the run says the copy has none.
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z4'));
runProcess('zfs', array('set', "zfs.master:note=Off site\nweekly", 'tank/data@z4'));
same(0, zfsmRunReplicate('tank/data', 'z4', 'zdata', null, false, 'nas'), 'a snapshot with a note to nas');
same(array('hello', 'exists '.$z, 'token '.$z, 'snapshots '.$z, 'receive '.$z, 'exists backup/replicas/tower', 'note '.$z."@z4 Off site\nweekly"), $asked(), 'asks what nas does, then gives the copy the note');
same(array(array($z.'@z4' => "Off site\nweekly"), array('normal: Replication of tank/data@z4 to '.$z.' on server nas finished (changes since z3).')),
	array(zfsmSnapshotNotes($z, false), $read('notify-detail.log')), 'which the copy there now has');
file_put_contents($work.'/old_note_serve.php', '<?php
$command = (string)getenv("SSH_ORIGINAL_COMMAND");
if (strpos($command, "zfsm-replica 1 note ") === 0) { fwrite(STDERR, "Not a replication request\n"); exit(1); }
exec(escapeshellarg(PHP_BINARY)." -n ".escapeshellarg('.var_export(__DIR__.'/fixtures/fake_ssh_serve.php', true).'), $out, $code);
foreach ($out as $line) if ($line !== "note") echo $line, "\n";
exit($code);
');
putenv('ZFSM_TEST_SERVE='.$work.'/old_note_serve.php');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z5'));
runProcess('zfs', array('set', 'zfs.master:note=Off site', 'tank/data@z5'));
same(0, zfsmRunReplicate('tank/data', 'z5', 'zdata', null, false, 'nas'), 'to an older nas');
same(array(array('hello', 'exists '.$z, 'token '.$z, 'snapshots '.$z, 'receive '.$z, 'exists backup/replicas/tower'), array($z.'@z4' => "Off site\nweekly")), array($asked(), zfsmSnapshotNotes($z, false)), 'which is never sent the note');
same(array('warning: Replication of tank/data@z5 to '.$z.' on server nas finished (changes since z4). nas runs an older ZFS Master NG, which takes no snapshot notes from Replicate, so the copy has none: update it there.'), $read('notify-detail.log'), 'and the run says so');
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@z6'));
runProcess('zfs', array('set', 'zfs.master:note=Off site', 'tank/data@z6'));
putenv('ZFSM_TEST_SET_FAIL_PROP=zfs.master:note');
same(0, zfsmRunReplicate('tank/data', 'z6', 'zdata', null, false, 'nas'), 'nas whose zfs set fails');
putenv('ZFSM_TEST_SET_FAIL_PROP');
same(array('warning: Replication of tank/data@z6 to '.$z.' on server nas finished (changes since z5). The note of the snapshot could not be put on the copy: cannot set property for \''.$z.'@z6\': permission denied.'), $read('notify-detail.log'), 'says the reason nas gave');
$ssh();
$target = zfsmReplicaTargetOpen('nas');
file_put_contents($work.'/unread_serve.php', '<?php fwrite(STDERR, "cannot open backup/replicas/tower: Input/output error\n"); exit(1);');
putenv('ZFSM_TEST_SERVE='.$work.'/unread_serve.php');
$unread = zfsmReplicaTargetNote($target, $z.'@z6', 'Off site');
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
zfsmReplicaDisconnect($target);
same(array('The note of the snapshot could not be put on the copy: cannot open backup/replicas/tower: Input/output error', array('hello', 'exists backup/replicas/tower')), array($unread, $asked()), 'and why what nas does could not be read');
putenv('ZFSM_TEST_SERVE_BIN_DIR');

// A start in the background passes the server to the job, with a snapshot it takes or one picked. The job finds the key, the
// servers and this server's name where Unraid keeps them: here the tmpfs run_http_inventory_tests.sh mounts on /boot/config.
zfsmTestScratch('/boot/config');
@mkdir('/boot/config/plugins/zfs.master', 0700, true);
exec('cp -R '.escapeshellarg($work.'/flash/ssh').' /boot/config/plugins/zfs.master/ssh && cp '.escapeshellarg($work.'/ident.cfg').' /boot/config/ident.cfg');
register_shutdown_function(function() { exec('rm -rf /boot/config/plugins/zfs.master/ssh /boot/config/ident.cfg'); });
$GLOBALS['docroot'] = getenv('ZFSM_TEST_DOCROOT');
foreach (array('' => 'fresh', 'e' => 'picked') as $snapshot => $name) {
	$reset();
	$answer = zfsmStartReplicate('tank/data', (string)$snapshot, $name, $cfg, 'nas');
	same(array('tank/data' => 'Replication to backup/replicas/tower/'.$name.' on server nas started; a notification says when it is done'), $answer['succeeded'], 'a start to nas says where the copy goes');
	for ($wait = 0; $wait < 100 && zfsmJobRunning($background_lock); $wait++) usleep(50000);
	same(1, preg_match('/^backup\/replicas\/tower\/'.$name.'@'.($snapshot === '' ? 'repl-[0-9]{14}' : 'e').'$/D', $names('backup/replicas/tower/'.$name, 'snapshot')[0] ?? ''), 'and the copy there holds the snapshot: '.$name);
}
$GLOBALS['docroot'] = $work.'/docroot';

echo "replication tests passed\n";
