<?php
// Snapshot notes (include/ZFSMSnapshotNotes.php) through the real runProcess, on the fake zfs's pool (ZFSM_TEST_REPL_DIR): save, change
// and remove as the Note dialog does, what is refused, and Snapshots Admin's read, also of notes zfs prints with a tab or line break.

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

$work = sys_get_temp_dir().'/zfsm-notes-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/data\tfilesystem\ntank/data/child\tfilesystem\ntank/database\tfilesystem\n");
file_put_contents($work.'/pool/marks', "tank/data@a\t11\t10\ntank/data@b\t12\t20\ntank/data/child@c\t13\t10\ntank/database@d\t14\t10\n");
// A note on the dataset itself: each of its snapshots inherits it, but none of them set it.
file_put_contents($work.'/pool/props', "tank/data\tzfs.master:note\tSet on the dataset\n");
$saved = function($snapshot) use ($work) {
	foreach (file($work.'/pool/props', FILE_IGNORE_NEW_LINES) as $line) {
		$parts = explode("\t", $line, 3);
		if ($parts[0] === $snapshot && $parts[1] === ZFSM_SNAPSHOT_NOTE) return str_replace("\x1E", "\n", $parts[2]);
	}
	return null;
};
$ok = function($snapshot) { return array('succeeded' => array($snapshot => 0), 'failed' => array()); };
$refused = function($snapshot, $why) { return array('succeeded' => array(), 'failed' => array($snapshot => $why)); };

same(array(), zfsmSnapshotNotes('tank/data', false), 'a note its dataset passes down is no snapshot\'s own');
same($ok('tank/data@a'), zfsmSnapshotNoteSet('tank/data@a', "  Before the Nextcloud update \n"), 'a note is saved');
same('Before the Nextcloud update', $saved('tank/data@a'), 'trimmed, on that snapshot');
same(array('tank/data@a' => 'Before the Nextcloud update'), zfsmSnapshotNotes('tank/data', false), 'and read back');
same($ok('tank/data@a'), zfsmSnapshotNoteSet('tank/data@a', 'Last working state'), 'a note is changed');
same(array('tank/data@a' => 'Last working state'), zfsmSnapshotNotes('tank/data', false), 'to the new one');
same($ok('tank/data@a'), zfsmSnapshotNoteSet('tank/data@a', '  '), 'an empty note takes the note away');
same(array(null, array()), array($saved('tank/data@a'), zfsmSnapshotNotes('tank/data', false)), 'and none is left');
same($ok('tank/data@b'), zfsmSnapshotNoteSet('tank/data@b', ''), 'removing a note it does not have changes nothing, as zfs inherit does');
same('Set on the dataset', $saved('tank/data'), 'nor the dataset\'s');
$lines = "Before the update\n\n  Keep C:\\new until the new one works";
same($ok('tank/data@a'), zfsmSnapshotNoteSet('tank/data@a', "\n".$lines." \n"), 'a note with line breaks is saved');
same(array($lines, array('tank/data@a' => $lines)), array($saved('tank/data@a'), zfsmSnapshotNotes('tank/data', false)), 'with them, trimmed only at its ends, and read back so');

// 255 characters, not bytes: 255 four-byte ones are 1020 bytes, which zfs takes.
$longest = str_repeat("\u{1F4BE}", 255);
same($ok('tank/data@b'), zfsmSnapshotNoteSet('tank/data@b', $longest), '255 characters are saved');
same($longest, $saved('tank/data@b'), 'whole');
$broken = str_repeat("x\n", 127).'x';
same(array($ok('tank/data/child@c'), $broken), array(zfsmSnapshotNoteSet('tank/data/child@c', $broken), $saved('tank/data/child@c')), 'a line break is one of the 255');
zfsmSnapshotNoteSet('tank/data/child@c', '');
$plain = 'Nothing was changed: write the note as plain text, with no tabs or other control characters';
foreach (array('a 256th character' => array(str_repeat('x', 256), 'Nothing was changed: keep the note to 255 characters or fewer'),
	'a tab' => array("before\tafter", $plain), 'a carriage return' => array("line one\r\nline two", $plain), 'bytes that are not UTF-8' => array("caf\xE9", $plain)) as $what => list($note, $why)) {
	same($refused('tank/data@b', $why), zfsmSnapshotNoteSet('tank/data@b', $note), 'a note with '.$what.' is refused');
	same($longest, $saved('tank/data@b'), 'and the note it had stays, after '.$what);
}
same($refused('tank/data@gone', 'Snapshot does not exist'), zfsmSnapshotNoteSet('tank/data@gone', 'x'), 'a snapshot that is gone');
same($refused('tank/data', 'Snapshot does not exist'), zfsmSnapshotNoteSet('tank/data', 'x'), 'a dataset is no snapshot');
same('Set on the dataset', $saved('tank/data'), 'so its note is not touched');
putenv('ZFSM_TEST_SET_FAIL=1');
same($refused('tank/data@a', "cannot set property for 'tank/data@a': permission denied"), zfsmSnapshotNoteSet('tank/data@a', 'x'), 'zfs refusing it says why');
putenv('ZFSM_TEST_SET_FAIL');

// The read, alone or with the datasets below: never a dataset whose name only starts the same (tank/database).
zfsmSnapshotNoteSet('tank/data/child@c', 'On the child');
zfsmSnapshotNoteSet('tank/database@d', 'Another dataset');
same(array('tank/data@a' => $lines, 'tank/data@b' => $longest), zfsmSnapshotNotes('tank/data', false), 'the dataset\'s own snapshots alone');
same(array('tank/data@a' => $lines, 'tank/data@b' => $longest, 'tank/data/child@c' => 'On the child'), zfsmSnapshotNotes('tank/data', true), 'and with the datasets below');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
same(array(null, false), array(zfsmSnapshotNotes('-r', false), is_file($work.'/calls.log')), 'a name that is no dataset\'s is not sent to zfs');
putenv('ZFSM_TEST_CALL_LOG');
putenv('ZFSM_TEST_NOTES_FAIL=1');
same(null, zfsmSnapshotNotes('tank/data', false), 'a read that fails is no notes, not none');
putenv('ZFSM_TEST_NOTES_FAIL');

// zfs prints a note as it was set (checked on 2.4.4): a line of one set by another tool that names no snapshot of these goes on the note
// before it, even where it looks like a record. Line breaks stay, CRLF as one; a run of any other control character shows as one space.
file_put_contents($work.'/notes', "tank/data@a\tbefore\tafter a tab\ntank/data@b\tline one\nline two\r\ntank/data\tnamed as the dataset\ntank/data/child@c\tfirst\ntank/database@d\tnot a child\ntank/other@x\tlooks like a record\n");
putenv('ZFSM_TEST_NOTES='.$work.'/notes');
same(array('tank/data@a' => 'before after a tab', 'tank/data@b' => "line one\nline two\ntank/data named as the dataset", 'tank/data/child@c' => "first\ntank/database@d not a child\ntank/other@x looks like a record"), zfsmSnapshotNotes('tank/data', true),
	'a tab and line breaks inside a note; a line naming the dataset, or a snapshot of another dataset even one whose name starts the same, goes on the note before it');
same(array('tank/data@a' => 'before after a tab', 'tank/data@b' => "line one\nline two\ntank/data named as the dataset\ntank/data/child@c first\ntank/database@d not a child\ntank/other@x looks like a record"), zfsmSnapshotNotes('tank/data', false),
	'without the datasets below, a child\'s line is part of the note before it too');
putenv('ZFSM_TEST_NOTES');

echo "snapshot notes tests passed\n";
