<?php
// Notifications' View links (ZFSMNotify.php): each problem's section of the wiki's Warnings page, through the real zfsnotify and a fake notify.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

// Each problem as its notification words it (the tests of each send the real one), and its section.
$notices = array(
	array('ZFS pool cache is not imported', 'Unraid lists cache as a ZFS pool, but ZFS has not imported it since the array started. Nothing on it can be read or written.', 'pool-not-imported'),
	array('ZFS pool cache has errors', 'nvme0n1p1: 0 read, 0 write, 3 checksum errors. Until this is fixed, data on it may be at risk.', 'pool-has-errors'),
	array('ZFS pool cache is DEGRADED', 'sdb: UNAVAIL corrupted data. Until this is fixed, data on it may be at risk.', 'pool-has-errors'),
	array('Snapshots are out of date', '1 dataset(s) have no snapshot in the last 30 days: tank/a. Changes made since their newest snapshot can\'t be rolled back.', 'snapshots-are-out-of-date'),
	array('ZFS Master NG could not read pool health', 'zpool timed out. New pool problems are not reported until a check can read them again.', 'pool-health-could-not-be-read'),
	array('ZFS Master NG could not read snapshots', 'zfs timed out. New out-of-date snapshots are not reported until a check can read them again.', 'pool-health-could-not-be-read'),
	array('ZFS Dataset Rewrite', 'Rewrite of tank/data finished: 1229 files rewritten, 5 files or folders not. Rewrite Files on its row shows which. First not rewritten (Text file busy): /mnt/tank/data/x', 'files-not-rewritten'),
	array('ZFS Dataset Rewrite', 'Rewrite of tank/data failed after 5 files rewritten, 1 file or folder not: signal 9 ended zfs rewrite. Rewrite Files on its row shows which. First not rewritten (Text file busy): /mnt/tank/data/x', 'files-not-rewritten'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: another replication of this dataset was still running after this run waited 55 minute(s) for it. Nothing was sent. The next run tries again', 'another-replication-was-still-running'),
	array('ZFS Snapshot', 'Scheduled snapshots not taken: the run before is still going, 2 hour(s) after it started. This run was skipped.', 'the-run-before-is-still-going'),
	array('ZFS Replication', 'Replication of tank/data@a to backup/data finished (in full). The bookmark for the next run could not be made: I/O error. The next run needs the snapshot of this run to send only the changes.', 'no-bookmark-for-the-next-run'),
	array('ZFS Replication', 'Replication of tank/data@a to backup/data finished (in full). The copy still has the mark of the empty dataset it replaced: permission denied. If the copy ever loses all its snapshots, a run could write over it.', 'the-copy-still-has-the-holder-mark'),
	array('ZFS Replication', 'Replication of tank/data@a to backup/data failed: cut. The snapshot it carries on from could not be held: tank/data@a (permission denied). If Keep or a removal by hand takes it first, this copy cannot carry on.', 'a-stopped-replication-that-cant-carry-on'),
	array('ZFS Replication', 'Replication of tank/data@a to backup/data failed: cut. Whether it can carry on from where it stopped could not be read.', 'a-stopped-replication-that-cant-carry-on'),
	array('ZFS Snapshot', 'Scheduled snapshots of 2 of 2 dataset(s) taken. Keep could not remove tank/a@x (dataset is busy). It stays, and the next run tries again.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication from nas into backup/a received. Keep Replicas could not remove backup/a@x (dataset is busy). It stays, and the next receive tries again.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication of tank/a@y to backup/a finished (in full). Copy Keeps could not remove backup/a@x (dataset is busy). It stays, and the next run tries again.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication of tank/a@y to backup/a finished (changes since tank/a@x). Keep could not read the snapshots of tank/a.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication of tank/a@y to backup/a finished (in full). Copy Keeps could not read the snapshots of backup/a.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication of tank/a@y to backup/a finished (in full). Keep could not read the snapshots of backup/a.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication from nas into backup/a received. Keep Replicas could not read the snapshots of backup/a.', 'keep-could-not-remove-a-snapshot'),
	array('ZFS Replication', 'Replication of tank/a@y to backup/a finished (in full). A hold for this copy may still be on tank/a@x (permission denied). It stays until a run that lands takes the hold off.', 'a-hold-is-still-on-snapshots'),
	array('ZFS Replication', 'Scheduled copies under backup: 4 of 6 dataset(s) copied. Not copied yet, because the copy of the dataset above each is missing (tank/a/b). Replication of tank/a to backup/tank/a failed: cut', 'scheduled-copies'),
	array('ZFS Replication', 'Scheduled copies under backup: 1 of 3 dataset(s) copied, 2 left out by Leave Out. tank/c is gone, so it was not copied', 'scheduled-copies'),
	array('ZFS Schedule', 'Scheduled run not started: /boot/config/plugins/zfs.master/schedules.json could not be read as a list of schedules. No schedule runs until it is fixed or removed', 'the-schedules-file-cant-be-read'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data is an empty dataset that holds the copies below it. It is encrypted, so zfs cannot receive this copy over it', 'an-empty-dataset-holds-the-copies-below-it'),
	array('ZFS Replication', 'Replication of tank/data to data on server nas not started: This server has no key yet, or its RAM copy could not be made', 'no-key-or-the-key-could-not-be-used'),
	array('ZFS Replication', 'Replication of tank/data to data on server nas not started: This server does not accept replicas from this key', 'copies-not-accepted'),
	array('ZFS Replication', 'Replication of tank/data to data on server nas not started: backup/replicas/tower must keep mountpoint=none, exec=off, so nothing replicated into it mounts or runs', 'the-copies-dataset-was-changed'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: The names are too long for the bookmark that keeps the next replication incremental', 'names-too-long'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data holds a part-received replication of tank/vol@v, not of this dataset', 'a-stopped-replication-of-another-dataset'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data holds a part-received replication that can?t be resumed (no such snapshot); zfs receive -A on that dataset discards it', 'a-stopped-replication-that-cant-carry-on'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data holds a stopped replication that can?t carry on: the names are too long for the bookmark that keeps the next replication incremental', 'a-stopped-replication-that-cant-carry-on'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data@x is not on this dataset, so backup/data can?t be updated without destroying it', 'the-copy-no-longer-matches'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data already holds tank/data@d, which is newer than tank/data@b', 'the-copy-holds-a-newer-snapshot'),
	array('ZFS Replication', 'Replication of tank/data@c to backup/data failed: cannot receive incremental stream: destination backup/data has been modified. The copy changed after its newest snapshot, usually because a newer one was deleted from it. Roll the copy back to its newest snapshot, then replicate again.', 'the-copy-changed-after-its-newest-snapshot'),
	array('ZFS Replication', 'Scheduled copies under backup: 1 of 2 dataset(s) copied. Replication of tank/my data@c to backup/my data failed: cannot receive incremental stream: destination backup/my data has been modified. The copy changed after its newest snapshot, usually because a newer one was deleted from it. Roll the copy back to its newest snapshot, and the next run sends the changes', 'scheduled-copies'),
	array('ZFS Replication', 'Replication of tank/my data to backup/my data not started: backup/my data already holds tank/my data@d, which is newer than tank/my data@b', 'the-copy-holds-a-newer-snapshot'),
	array('ZFS Replication', 'Replication of tank/my data to backup/my data not started: backup/my data holds a part-received replication of tank/my vol@v, not of this dataset', 'a-stopped-replication-of-another-dataset'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: backup/data already exists and holds no snapshot, so it can?t be updated without destroying it', 'the-name-is-taken'),
	array('ZFS Replication', 'Replication of tank/data to data on server nas not started: backup/replicas/tower/data on server nas could not be rolled back to c: a server with ZFS Master NG rolls back nothing it is sent, so roll it back there, destroying byhand, and the next replication adds to it', 'roll-a-copy-back-on-its-server'),
);
$covered = array();
foreach ($notices as list($subject, $description, $section)) {
	same($section, zfsmNotifyGuide($subject, $description), $subject.': '.$description);
	$covered[$section] = true;
}
same(array(), array_values(array_diff(array_unique(array_values(ZFSM_NOTIFY_GUIDES)), array_keys($covered))), 'every section has a notice above');

// A run's line names its own problem first (zfsmReplicateTold): that one's section, wherever its row is.
same('keep-could-not-remove-a-snapshot', zfsmNotifyGuide('ZFS Replication', 'Replication of tank/a@y to backup/a finished (in full). Keep could not remove tank/a@x (dataset is busy). It stays, and the next run tries again. Before it: Replication of tank/a to backup/a not started: another replication of this dataset was still running after this run waited 1 minute(s) for it. Nothing was sent. The next run tries again'),
	'the problem named first');

// No problem, no link.
foreach (array(
	array('Resolved: ZFS pool tank has errors', 'No longer found at the last check.'),
	array('Resolved: ZFS pool secure is not imported', 'No longer found at the last check.'),
	array('Resolved: Snapshots are out of date', 'No longer found at the last check.'),
	array('Resolved: ZFS Master NG could not read pool health', 'No longer found at the last check.'),
	array('ZFS Snapshot', 'Scheduled snapshots not taken: the run before is still going'),
	array('ZFS Replication', 'Replication of tank/data to backup/data not started: the run before is still going'),
	array('ZFS Snapshot', 'Scheduled snapshots of 4 of 4 dataset(s) taken'),
	array('ZFS Dataset Rewrite', 'Rewrite of tank/data finished: 5 files rewritten. Free space: 1.2 TiB before, 1.4 TiB now'),
	array('ZFS Dataset Rewrite', 'Rewrite of tank/data failed after 5 files rewritten: zfs rewrite exit code 9'),
	array('ZFS Replication', 'Scheduled copies under backup: 6 of 6 dataset(s) copied'),
	array('ZFS Replication', 'Scheduled copies under backup: 4 of 4 dataset(s) copied, 2 left out by Leave Out'),
) as list($subject, $description)) same('', zfsmNotifyGuide($subject, $description), 'no link: '.$subject.': '.$description);

// zfsnotify adds -l only for a problem in a warning or alert, to Unraid's notify script (faked here).
$tmp = sys_get_temp_dir().'/zfsm-notify-guide-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($tmp.'/docroot/plugins/dynamix/scripts', 0755, true);
register_shutdown_function(function() use ($tmp) { exec('rm -rf '.escapeshellarg($tmp)); });
copy(__DIR__.'/fixtures/unraid/notify', $tmp.'/docroot/plugins/dynamix/scripts/notify');
chmod($tmp.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $tmp.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$tmp.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_LINK_LOG='.$tmp.'/link.log');
same(array(true, true), array(zfsnotify('ZFS pool tank has errors', 'sda: 0 read, 0 write, 2 checksum errors. Until this is fixed, data on it may be at risk.', '', 'alert'),
	zfsnotify('Resolved: ZFS pool tank has errors', 'No longer found at the last check.', '', 'normal')), 'both sent');
// Every run's line that names no problem, held by a parity check or once it works again: a part, but normal, so no link.
foreach (array('Scheduled copies under backup: 6 of 6 dataset(s) copied. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/data)',
	'Scheduled copies under backup: 1 of 1 dataset(s) copied. Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/data). It works again after 1 run(s) with a problem.') as $text) {
	same(array('scheduled-copies', true), array(zfsmNotifyGuide('ZFS Replication', $text), zfsnotify('ZFS Replication', $text, '', 'normal')), 'its words alone link, but it is normal: '.$text);
}
same(array(array('alert: ZFS pool tank has errors', 'normal: Resolved: ZFS pool tank has errors', 'normal: ZFS Replication', 'normal: ZFS Replication'), array('alert: https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#pool-has-errors', 'normal: -', 'normal: -', 'normal: -')),
	array(file($tmp.'/notify.log', FILE_IGNORE_NEW_LINES), file($tmp.'/link.log', FILE_IGNORE_NEW_LINES)), 'a View link to its section for the problem, none once resolved nor for a normal one');

// zfs's words keep their apostrophes, and a text over 500 characters ends at a word, inside one only when it is a single word.
same(array("cannot open 'tank/data': ?no?", str_repeat('word ', 99).'words', str_repeat('word ', 98).'word [...]', 'An '.str_repeat('word ', 97).'word [...]', str_repeat('x', 494).' [...]',
		str_repeat('word ', 90).'word zfs [...]'),
	array(zfsmNotifyText("cannot open 'tank/data': <no>"), zfsmNotifyText(str_repeat('word ', 99).'words'), zfsmNotifyText(str_repeat('word ', 101)),
		zfsmNotifyText('An '.str_repeat('word ', 101)), zfsmNotifyText(str_repeat('x', 600)), zfsmNotifyText(str_repeat('word ', 91).'zfs '.zfsmReplicaHostTyped('backup/my films of '.str_repeat('x', 60)))),
	'a notification\'s text');

// Discord's agent from before Unraid 7.2, which an upgrade keeps: the description, a blank line and the message, put in JSON as they are in up to three
// parts of 1024 characters. What Discord shows of the notification zfsnotify sent, or null when a part breaks the JSON, as Discord then drops it all.
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$tmp.'/detail.log');
putenv('ZFSM_TEST_NOTIFY_MESSAGE_LOG='.$tmp.'/message.log');
$discord = function($description, $message) use ($tmp) {
	@unlink($tmp.'/detail.log');
	@unlink($tmp.'/message.log');
	same(true, zfsnotify('ZFS Replication', $description, $message, 'warning'), 'sent');
	$said = substr(file_get_contents($tmp.'/detail.log'), strlen('warning: '), -1);
	$message = substr(file_get_contents($tmp.'/message.log'), 0, -1);
	$parts = array_map(function($part) { return json_decode('"'.$part.'"'); }, str_split(substr($message === '' ? $said : $said.'\n\n'.$message, 0, 3072), 1024));
	return in_array(null, $parts, true) ? null : implode('', $parts);
};
same("errors: 2 data errors.\n\n  pool: tank\n state: DEGRADED\nconfig:\n\n NAME  STATE\n   sda 'x' ?y", $discord('errors: 2 data errors.', "  pool: tank\n state: DEGRADED\nconfig:\n\n\tNAME  STATE\n\t  sda \"x\" \\y"),
	'a pool\'s status keeps its lines');
same("Run zfs allow backup mount 'backup/my films', then zfs unmount 'backup/my films/a b'.", $discord('Run zfs allow backup mount '.zfsmReplicaHostTyped('backup/my films').', then zfs unmount '.zfsmReplicaHostTyped('backup/my films/a b').'.', ''),
	'a name to type at a shell goes in quotes');
foreach (array(1024, 2048, 3072) as $cut) foreach (range(0, 3) as $before) {
	$line = str_repeat('x', $cut - strlen('Said.\n\n') - $before);
	$said = (string)$discord('Said.', $line."\nlast");
	same(array(true, $cut < 3072), array(strpos($said, "Said.\n\n".$line) === 0, substr($said, -5) === "\nlast"), 'a line break '.$before.' before the cut at '.$cut);
}
// The blank line before the message on a cut, and a break in the description, with a message and without one: a space at most is added.
$shown = function($description, $message) use ($discord) { return str_replace(' ', '', (string)$discord($description, $message)); };
foreach (range(1018, 1025) as $length) {
	$x = str_repeat('x', $length);
	same(array("$x\n\nlast", "$x\ny\n\nlast", "$x\ny"), array($shown($x, 'last'), $shown("$x\ny", 'last'), $shown("$x\ny", '')), 'a description of '.$length.' characters');
}

echo "notify guide tests passed\n";
