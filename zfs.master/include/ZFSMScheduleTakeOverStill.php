<?php
// Take Over's reads before a copy moves (include/ZFSMScheduleTakeOverMoves.php): whether it is still as its review saw it, and the limit those reads run under.

// zfsmTakeOverStill's state of $copy on $on when it can still move as $move says ($bases: zfsmTakeOverMove's), each it rolls back written to as much as the review
// saw: its Copy Under there (zfsmTakeOverUnderWhy), and no key in the way, as a copy moved before may now be above where it goes (zfsmTakeOverKeyWhy). Else why not. Reads only.
function zfsmTakeOverReady($copy, $move, $bases, $on) {
	list($source, $target, $dest, , $newest, $changed) = $move;
	$why = $copy === $target ? '' : zfsmTakeOverUnderWhy($dest, $source, $on);
	if ($why !== '') return $why;
	$state = zfsmTakeOverStill($copy, $newest, $bases, zfsmTakeOverWrote($changed), $on);
	if (is_string($state) || $copy === $target) return $state;
	$why = zfsmTakeOverKeyWhy($copy, $target, $state[$copy]['root'], array(), $on);
	return $why === '' ? $state : $why;
}

// $read(), checks that only read, each read under one limit: the schedules lock is held meanwhile, and a hung pool would hold it for good
// (ZFSMScheduleCover.php). Its answer, else $unread and why when a read ran past the limit.
function zfsmTakeOverRead($read, $unread = 'whether it can move could not be read') {
	try {
		return zfsmWithDeadline(ZFSM_TAKE_OVER_GUIDS_WAIT, $read);
	} catch (ZFSMTimeout $error) {
		return $unread.': '.$error->getMessage();
	}
}

// $copy on $on and each below it (zfsmTakeOverCopyState's) when all are as the review saw them ($newest, each one's newest snapshot; written to as $wrote says, name => bytes, else 0),
// and each of $bases' (=> its source here) newest still on its source as a snapshot or bookmark; else why not: one changed or gone since, or that can't be read.
function zfsmTakeOverStill($copy, $newest, $bases, $wrote = array(), $on = array('server' => '')) {
	$state = zfsmTakeOverCopyState($copy, $on);
	if (is_string($state)) return $state;
	$sources = zfsmTakeOverGuidsOn(array('server' => ''), array_values($bases));
	if (is_string($sources)) return $sources;
	$seen = zfsmTakeOverGuidsOn($on, array_keys($state));
	if (is_string($seen)) return $seen;
	$all = $state + $newest;
	ksort($all, SORT_STRING);
	foreach (array_keys($all) as $name) {
		$why = zfsmTakeOverStillWhy($name, $copy, $state, $newest, $seen, $wrote);
		if ($why !== '') return $why;
	}
	foreach ($bases as $name => $of) {
		if (!isset($sources[$of]['bases'][$newest[$name]])) return 'the newest snapshot of '.zfsmTakeOverWho($name, $copy)." is no longer on '".$of."', so a scheduled copy could not add to it";
	}
	return $state;
}

// zfsmTakeOverSeen's of $names on $on and those directly below them (ZFSM_TAKE_OVER_GUIDS), else why not read.
function zfsmTakeOverGuidsOn($on, $names) {
	$lines = zfsmTakeOverGuidsLines($on, $names);
	return is_string($lines) ? 'whether it can move could not be read: '.$lines : zfsmTakeOverSeen($lines);
}

// ZFSM_TAKE_OVER_GUIDS's lines of $names on $on and those directly below them, else why not read.
function zfsmTakeOverGuidsLines($on, $names) {
	$listed = zfsmReplicaTargetZfs($on, array_merge(ZFSM_TAKE_OVER_GUIDS, $names), ZFSM_REPLICA_LIST_BYTES);
	$why = zfsmListUnread($listed, 'zfsmTakeOverGuidLine');
	return $why === '' ? zfsmLines($listed['output']) : $why;
}

// Why $name, in $copy's tree, is not as the review saw it (zfsmTakeOverStill's $state, $newest, $seen, $wrote); '' when it is.
function zfsmTakeOverStillWhy($name, $copy, $state, $newest, $seen, $wrote) {
	// A schedule's own copy, below one there already (zfsmTakeOverMoveWhy): a run may add to it meanwhile.
	if (array_key_exists($name, $newest) && $newest[$name] === null) return '';
	$now = $seen[$name]['newest'] ?? null;
	$differs = isset($state[$name]) && $state[$name]['written'] !== ($wrote[$name] ?? 0);
	if (isset($state[$name], $newest[$name], $now) && !$differs && $now === $newest[$name]) return '';
	$changed = !isset($newest[$name]) || (isset($now) && $now !== $newest[$name]) || $differs;
	return $changed ? zfsmTakeOverWho($name, $copy).' changed after the review' : 'the newest snapshot the review saw of '.zfsmTakeOverWho($name, $copy).' could not be found again';
}

// How Take Over's words of $copy name $name, it or one below it.
function zfsmTakeOverWho($name, $copy) {
	return $name === $copy ? 'it' : "'".$name."' below it";
}
