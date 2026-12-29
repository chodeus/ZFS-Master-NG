<?php
// Take Over's settings of a copy before it moves (include/ZFSMScheduleTakeOverMoves.php): unmounted and Read Only as copies made here are,
// and rolled back to its newest snapshot where it changed since.

// Runs zfsmTakeOverSettings for $state (zfsmTakeOverMove's) on $on until one fails: zfsmTakeOverMove's 'why', 'settled', 'unmounted' and 'set'.
function zfsmTakeOverSettle($state, $on) {
	$done = array('why' => '', 'unmounted' => array(), 'set' => array());
	foreach (zfsmTakeOverSettings($state) as $args) {
		$ran = zfsmReplicaTargetZfs($on, $args);
		// Only the decrypted mark comes after Read Only.
		if (($ran['code'] ?? 1) !== 0) return array('why' => zfsmKeepError($ran, 'zfs '.$args[0].' failed'), 'settled' => $args[1] === ZFSM_REPLICA_RAW.'=off') + $done;
		if ($args[0] === 'unmount') $done['unmounted'][] = $args[1];
		else $done['set'][] = end($args);
	}
	return array('settled' => true) + $done;
}

// The zfs commands that make $state (zfsmTakeOverCopyState's) as copies made here are (zfsmReplicateReceiveArgs), in order: one dataset to a set, as zfs sets each of several it can.
function zfsmTakeOverSettings($state) {
	$settings = array();
	foreach (array_reverse($state, true) as $name => $row) if ($row['mounted']) $settings[] = array('unmount', $name);
	foreach ($state as $name => $row) $settings[] = array('set', $row['type'] === 'volume' ? 'volmode=none' : 'canmount=noauto', 'readonly=on', $name);
	$decrypted = array_keys(array_filter($state, function($row) { return $row['decrypted']; }));
	if ($decrypted) $settings[] = array_merge(array('set', ZFSM_REPLICA_RAW.'=off'), $decrypted);
	return $settings;
}

// Rolls each of $changed (zfsmTakeOverChanged's) in $copy's tree on $on, a copy of $source, back to its newest snapshot, logging each, until one fails:
// zfsmTakeOverMove's 'why' and 'rolled'. zfs may leave a block written (its ZIL reset), which receives ignore: its exit code says it worked.
function zfsmTakeOverRollBack($copy, $source, $changed, $cfg, $on) {
	$rolled = array();
	foreach ($changed as $name => list($written, $snapshot)) {
		// No -r: zfs then refuses one with a newer snapshot or bookmark, so nothing else goes but a folder copy's own.
		if ($on['server'] === '') zfsmFolderMarksDrop($name);
		$ran = zfsmReplicaTargetZfs($on, array('rollback', $name.'@'.$snapshot));
		if (($ran['code'] ?? 1) !== 0) {
			return array('why' => zfsmTakeOverWho($name, $copy).' could not be rolled back to its newest snapshot, '.$snapshot.': '.zfsmKeepError($ran, 'zfs rollback failed'), 'rolled' => $rolled);
		}
		zfsmLog("Rolled back '".$name."' to '".$name.'@'.$snapshot."'".zfsmReplicaTargetOn($on).", a copy of '".$source.substr($name, strlen($copy))."' that Syncoid made, dropping "
			.zfsmSize($written, $cfg['size_units'] ?? 'binary').' written after it', LOG_NOTICE);
		$rolled[] = $name;
	}
	return array('why' => '', 'rolled' => $rolled);
}

// Of $state (zfsmTakeOverCopyState's), each written to since its newest snapshot (zfsmTakeOverSeen's, in $seen) => array(how much, that snapshot's name):
// Take Over rolls it back to that snapshot, as Syncoid's next receive into it would (its -F). Syncoid's first copy of one below it can leave it so.
function zfsmTakeOverChanged($state, $seen) {
	$changed = array();
	foreach ($state as $name => $row) if ($row['written'] !== 0) $changed[$name] = array($row['written'], $seen[$name]['snapshot']);
	return $changed;
}

// What the review saw written to each of $changed (zfsmTakeOverChanged's), as zfsmTakeOverStill takes it.
function zfsmTakeOverWrote($changed) {
	return array_map(function($one) { return $one[0]; }, $changed);
}

// What the review says of each that $moves (zfsmTakeOverMovesPlan's) roll back: its name with $on (zfsmReplicaTargetOn's), and how much changed since its newest snapshot.
function zfsmTakeOverChangedSaid($moves, $cfg, $on) {
	$said = array();
	foreach ($moves as $move) foreach ($move[5] as $name => list($written)) $said[] = $name.$on.' ('.zfsmSize($written, $cfg['size_units'] ?? 'binary').')';
	return $said;
}

// Those zfsmTakeOverMove rolled back ($done) on a copy that stays, as its words end; '' for none.
function zfsmTakeOverRolledSaid($done) {
	return $done['rolled'] ? '. Rolled back already: '.zfsmKeepFirst(zfsmTakeOverQuoted($done['rolled']), ', ') : '';
}
