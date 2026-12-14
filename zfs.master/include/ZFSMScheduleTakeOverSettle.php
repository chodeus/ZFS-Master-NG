<?php
// Take Over's settings of a copy before it moves (include/ZFSMScheduleTakeOverMoves.php): unmounted and Read Only as copies made here are,
// and rolled back to its newest snapshot where it changed since.

// Runs zfsmTakeOverSettings on $copy, a copy of $source ($state, $changed: zfsmTakeOverMove's), until one fails: zfsmTakeOverMove's 'why', 'settled',
// 'unmounted', 'set' and 'rolled'.
function zfsmTakeOverSettle($copy, $source, $state, $changed, $cfg) {
	$done = array('why' => '', 'unmounted' => array(), 'set' => array(), 'rolled' => array());
	foreach (zfsmTakeOverSettings($state, $changed) as $args) {
		$ran = runProcess('zfs', $args);
		// Only rollbacks and the decrypted mark come after Read Only.
		if (($ran['code'] ?? 1) !== 0) return array('why' => zfsmTakeOverSettingWhy($copy, $args, $ran), 'settled' => $args[0] === 'rollback' || $args[1] === ZFSM_REPLICA_RAW.'=off') + $done;
		if ($args[0] === 'unmount') $done['unmounted'][] = $args[1];
		elseif ($args[0] === 'rollback') $done['rolled'][] = zfsmTakeOverRolled($copy, $source, $args[1], $changed, $cfg);
		else $done['set'][] = end($args);
	}
	return array('settled' => true) + $done;
}

// The zfs commands that make $state (zfsmTakeOverCopyState's) as copies made here are (zfsmReplicateReceiveArgs), in order, each of $changed (zfsmTakeOverChanged's)
// rolled back once unmounted and Read Only: one dataset to a set, as zfs sets each of several it can.
function zfsmTakeOverSettings($state, $changed = array()) {
	$settings = array();
	foreach (array_reverse($state, true) as $name => $row) if ($row['mounted']) $settings[] = array('unmount', $name);
	foreach ($state as $name => $row) $settings[] = array('set', $row['type'] === 'volume' ? 'volmode=none' : 'canmount=noauto', 'readonly=on', $name);
	// No -r: zfs then refuses one with a newer snapshot or bookmark, so nothing else goes.
	foreach ($changed as $name => list(, $snapshot)) $settings[] = array('rollback', $name.'@'.$snapshot);
	$decrypted = array_keys(array_filter($state, function($row) { return $row['decrypted']; }));
	if ($decrypted) $settings[] = array_merge(array('set', ZFSM_REPLICA_RAW.'=off'), $decrypted);
	return $settings;
}

// Why the zfs command $args, run on $copy or one below it as zfsmTakeOverSettings says, failed ($ran).
function zfsmTakeOverSettingWhy($copy, $args, $ran) {
	$why = zfsmCommandError($ran, 'zfs '.$args[0].' failed');
	if ($args[0] !== 'rollback') return $why;
	list($name, $snapshot) = explode('@', $args[1], 2);
	return zfsmTakeOverWho($name, $copy).' could not be rolled back to its newest snapshot, '.$snapshot.': '.$why;
}

// Logs the rollback of $snapshot, by zfsmTakeOverSettings, of a copy of $source, $copy or one below it with $changed (zfsmTakeOverChanged's); its dataset.
function zfsmTakeOverRolled($copy, $source, $snapshot, $changed, $cfg) {
	$name = explode('@', $snapshot, 2)[0];
	zfsmLog("Rolled back '".$name."' to '".$snapshot."', a copy of '".$source.substr($name, strlen($copy))."' that Syncoid made, dropping "
		.zfsmSize($changed[$name][0], $cfg['size_units'] ?? 'binary').' written after it', LOG_NOTICE);
	return $name;
}

// Of $state (zfsmTakeOverCopyState's), each written to since its newest snapshot (zfsmTakeOverSeen's, in $seen) => array(how much, that snapshot's name):
// Take Over rolls it back to that snapshot, as Syncoid's next receive into it would (its -F). Syncoid often leaves a copy with copies below it so.
function zfsmTakeOverChanged($state, $seen) {
	$changed = array();
	foreach ($state as $name => $row) if ($row['written'] !== 0) $changed[$name] = array($row['written'], $seen[$name]['snapshot']);
	return $changed;
}

// What the review says of each that $moves (zfsmTakeOverMovesPlan's) roll back: its name, and how much changed since its newest snapshot.
function zfsmTakeOverChangedSaid($moves, $cfg) {
	$said = array();
	foreach ($moves as $move) foreach ($move[5] as $name => list($written)) $said[] = $name.' ('.zfsmSize($written, $cfg['size_units'] ?? 'binary').')';
	return implode(', ', $said);
}

// Those zfsmTakeOverMove rolled back ($done) on a copy that stays, as its words end; '' for none.
function zfsmTakeOverRolledSaid($done) {
	return $done['rolled'] ? '. Rolled back already: '.zfsmKeepFirst(zfsmTakeOverQuoted($done['rolled']), ', ') : '';
}
