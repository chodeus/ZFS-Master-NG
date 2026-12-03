<?php
// Snapshot notes (issue #134): a snapshot's own zfs.master:note, given at Take Snapshot (zfsmSnapshotByHand) or in Snapshots Admin.

define('ZFSM_SNAPSHOT_NOTE', 'zfs.master:note');

// Why $note (trimmed, as it is saved) can't be a snapshot's note; '' when it can. Keep tabs out: with none, no line of a note
// can pass for another snapshot's in zfsmSnapshotNotes.
function zfsmSnapshotNoteWhy($note) {
	if (preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $note) === 1 || preg_match('//u', $note) !== 1) return 'write the note as plain text, with no tabs or other control characters';
	return preg_match('/^.{0,255}$/su', $note) === 1 ? '' : 'keep the note to 255 characters or fewer';
}

// Gives $snapshot the note $note, or takes its note away when $note is empty.
function zfsmSnapshotNoteSet($snapshot, $note) {
	$note = trim((string)$note);
	if (!zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Snapshot does not exist');
	$why = zfsmSnapshotNoteWhy($note);
	if ($why !== '') return zfsmFailure($snapshot, 'Nothing was changed: '.$why);
	$args = $note === '' ? array('inherit', ZFSM_SNAPSHOT_NOTE, $snapshot) : array('set', ZFSM_SNAPSHOT_NOTE.'='.$note, $snapshot);
	return commandAnswer($snapshot, runProcess('zfs', $args));
}

// The notes set on the snapshots of $zdataset ($children: and of each dataset below it) by snapshot name, not one its dataset passes
// down; null when they could not be read. zfs prints a note as set, so a line that starts no snapshot of these goes on the note before it.
function zfsmSnapshotNotes($zdataset, $children) {
	if (!zfsmValidDatasetName($zdataset)) return null;
	$depth = $children ? array('-r') : array('-d', '1');
	$result = runProcess('zfs', array_merge(array('get', '-H', '-p', '-s', 'local,received', '-o', 'name,value', '-t', 'snapshot'), $depth, array(ZFSM_SNAPSHOT_NOTE, $zdataset)));
	if (($result['code'] ?? 1) !== 0) return null;
	$notes = array();
	$name = null;
	foreach (explode("\n", (string)($result['output'] ?? '')) as $line) {
		$parts = explode("\t", $line, 2);
		$dataset = explode('@', $parts[0], 2)[0];
		if (count($parts) === 2 && zfsmValidSnapshotName($parts[0]) && ($dataset === $zdataset || ($children && zfsmStartsWith($dataset, $zdataset.'/')))) {
			$name = $parts[0];
			$notes[$name] = $parts[1];
		} elseif ($name !== null) {
			$notes[$name] .= "\n".$line;
		}
	}
	// Line breaks stay (CRLF as one); any other control character shows as a space.
	return array_map(function($note) { return trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/', ' ', str_replace("\r\n", "\n", $note))); }, $notes);
}
