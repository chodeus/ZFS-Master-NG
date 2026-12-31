<?php
// A turn of Convert: one folder, or a schedule's new ones in a row, and the containers and VMs stopped for them, each until the last folder that needs it is done.

define('ZFSM_CONVERT_AWAY', 'The folder is not in its place');

// Each of the folders $paths of $pool => the IDs of what to stop for it, a VM only with $vms: none for one that can't be converted.
function zfsmConvertNeeds($paths, $pool, $vms) {
	$needs = array();
	foreach ($paths as $path) $needs[$path] = is_array(zfsmConvertTarget($path, $pool)) ? array_keys(zfsmConvertUse($path, $vms)[1]) : array();
	return $needs;
}

// A turn for the folders of $needs (zfsmConvertNeeds), which stops VMs only with $vms, or why there is none. One that stops something is $alone
// (zfsmStopsLockFile). 'held': what is stopped now; 'stopped_for': for which folders.
function zfsmConvertTurn($alone, $needs = array(), $vms = true) {
	$lock = zfsmJobLock(zfsmStopsLockFile(), true, $alone ? LOCK_EX : LOCK_SH);
	if (!$lock) return $lock === false ? ZFSM_STOPS_TURN : ZFSM_STOPS_NO_LOCK;
	return (object)array('lock' => $lock, 'alone' => $alone, 'vms' => $vms, 'needs' => $needs, 'held' => array(), 'stopped_for' => array(), 'place' => array('', '', ''), 'kept' => '');
}

// The folder $turn comes to next, null when none is left: first one that needs what is stopped already, so that each starts again soon.
function zfsmConvertNext($turn) {
	foreach ($turn->needs as $path => $ids) if (array_intersect_key($turn->held, array_flip($ids))) return $path;
	return array_key_first($turn->needs);
}

// Ends $turn, and starts what is still stopped: for its last folder, or for one it did not come to.
function zfsmConvertTurnEnd($turn, &$ret) {
	$path = $turn->place[0];
	$turn->needs = array_intersect_key($turn->needs, array($path => 0));
	zfsmConvertRelease($turn, $path, $ret);
	zfsmJobUnlock($turn->lock);
}

// zfsmConvertFolder in $turn, or in one of its own when that is null; a text is why there is none.
function zfsmConvertInTurn($path, $dataset_name, $clone, $stops, $turn, &$ret) {
	$in = $turn ?? zfsmConvertTurn((bool)$stops, array($path => array_keys($stops)));
	if (is_string($in)) return $in;
	try {
		return zfsmConvertFolder($path, $dataset_name, $clone, $stops, $in, $ret);
	} finally {
		if ($turn === null) zfsmConvertTurnEnd($in, $ret);
	}
}

// Writes down, before $stops are stopped for the folder of $turn's place, that they and those held are; '' when it could.
function zfsmConvertKeep($turn, $stops) {
	if (!$stops && !$turn->held) return '';
	$why = zfsmStopsKeep($turn->place, 'the convert', $turn->held + $stops);
	if ($why !== '') return $why;
	// Only now, as it names those held, and before this folder leaves its place.
	if ($turn->kept !== '') @unlink($turn->kept);
	$turn->kept = zfsmStopsKept($turn->place[0]);
	return '';
}

// The folder of $turn's place was converted, or not, with $stopped for it (null: it came to no stop): held until zfsmConvertRelease.
function zfsmConvertHold($turn, $stopped) {
	if ($stopped === null) return;
	$path = $turn->place[0];
	$turn->needs[$path] = array_merge($turn->needs[$path] ?? array(), array_keys($stopped));
	$turn->held += $stopped;
	if (array_intersect_key($turn->held, array_flip($turn->needs[$path]))) $turn->stopped_for[$path] = true;
}

// The folder at $path is done: starts what is held that no folder to come needs, but none that uses it while it is away from its place.
function zfsmConvertRelease($turn, $path, &$ret) {
	$its = array_intersect_key($turn->held, array_flip($turn->needs[$path] ?? array()));
	unset($turn->needs[$path]);
	list($at, , $dataset_name) = $turn->place;
	if ($at === $path && zfsmConvertAway(...$turn->place)) {
		zfsmStopsStart($its, 'the convert', $dataset_name, ZFSM_CONVERT_AWAY, $ret);
		$turn->held = array_diff_key($turn->held, $its);
	}
	$start = array_diff_key($turn->held, array_flip(array_merge(array(), ...array_values($turn->needs))));
	zfsmStopsStart($start, 'the convert', $dataset_name, '', $ret);
	$turn->held = array_diff_key($turn->held, $start);
	if ($turn->held || $turn->kept === '') return;
	@unlink($turn->kept);
	$turn->kept = '';
}

// Whether the folder that was at $path is at $temp and nothing took its place yet: Docker would make an empty one there for a container that starts.
function zfsmConvertAway($path, $temp, $dataset_name) {
	return file_exists($temp) && !zfsmConvertMountedAt($dataset_name, $path);
}
