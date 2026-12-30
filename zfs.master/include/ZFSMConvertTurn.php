<?php
// A turn of Convert: one folder, or a schedule's new ones in a row, and the containers stopped for them, each until the last folder that needs it is done.

define('ZFSM_CONVERT_TURN', 'Another folder is being converted now. A convert that stops containers runs by itself, so try again once that one is done');
define('ZFSM_CONVERT_AWAY', 'The folder is not in its place');

function zfsmConvertTurnFile() {
	return zfsmJobDir('convert').'/containers.lock';
}

// Each of the folders $paths of $pool => the IDs of the containers to stop for it: none for one that can't be converted.
function zfsmConvertNeeds($paths, $pool) {
	$needs = array();
	foreach ($paths as $path) $needs[$path] = is_array(zfsmConvertTarget($path, $pool)) ? array_keys(zfsmConvertUse($path)[1]) : array();
	return $needs;
}

// A turn for the folders of $needs (zfsmConvertNeeds), or why there is none. One that stops containers is $alone: one that starts again would find the folder
// of another convert away from its place, and Docker makes an empty one there. 'held': the containers stopped now; 'stopped_for': for which folders.
function zfsmConvertTurn($alone, $needs = array()) {
	$lock = zfsmJobLock(zfsmConvertTurnFile(), true, $alone ? LOCK_EX : LOCK_SH);
	if (!$lock) return $lock === false ? ZFSM_CONVERT_TURN : ZFSM_CONVERT_NO_LOCK;
	return (object)array('lock' => $lock, 'alone' => $alone, 'needs' => $needs, 'held' => array(), 'stopped_for' => array(), 'place' => array('', '', ''), 'kept' => '');
}

// The folder $turn comes to next, null when none is left: first one that needs a container stopped already, so that each starts again soon.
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
function zfsmConvertInTurn($path, $dataset_name, $clone, $containers, $turn, &$ret) {
	$in = $turn ?? zfsmConvertTurn((bool)$containers, array($path => array_keys($containers)));
	if (is_string($in)) return $in;
	try {
		return zfsmConvertFolder($path, $dataset_name, $clone, $containers, $in, $ret);
	} finally {
		if ($turn === null) zfsmConvertTurnEnd($in, $ret);
	}
}

// Which containers are stopped while the folder at $path is converted, in RAM until they were started: a turn that is killed leaves them to zfsmConvertLeft.
function zfsmConvertKept($path) {
	return zfsmJobDir('convert').'/'.md5($path).'.stopped';
}

// Writes down, before $containers are stopped for the folder of $turn's place, that they and those held are; '' when it could.
function zfsmConvertKeep($turn, $containers) {
	if (!$containers && !$turn->held) return '';
	$file = zfsmConvertKept($turn->place[0]);
	$all = zfsmContainersOrder($turn->held + $containers);
	if (!zfsmWriteFileAtomic($file, zfsmJson(array_merge($turn->place, array($all))))) return 'Which containers it stops could not be written to '.dirname($file).', so none was stopped';
	// Only now, as it names those held, and before this folder leaves its place.
	if ($turn->kept !== '') @unlink($turn->kept);
	$turn->kept = $file;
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

// The folder at $path is done: starts the containers held that no folder to come needs, but none that uses it while it is away from its place.
function zfsmConvertRelease($turn, $path, &$ret) {
	$its = array_intersect_key($turn->held, array_flip($turn->needs[$path] ?? array()));
	unset($turn->needs[$path]);
	list($at, , $dataset_name) = $turn->place;
	if ($at === $path && zfsmConvertAway(...$turn->place)) {
		zfsmConvertStart($dataset_name, $its, ZFSM_CONVERT_AWAY, $ret);
		$turn->held = array_diff_key($turn->held, $its);
	}
	$start = array_diff_key($turn->held, array_flip(array_merge(array(), ...array_values($turn->needs))));
	zfsmConvertStart($dataset_name, zfsmContainersOrder($start), '', $ret);
	$turn->held = array_diff_key($turn->held, $start);
	if ($turn->held || $turn->kept === '') return;
	@unlink($turn->kept);
	$turn->kept = '';
}

// Whether the folder that was at $path is at $temp and nothing took its place yet: Docker would make an empty one there for a container that starts.
function zfsmConvertAway($path, $temp, $dataset_name) {
	return file_exists($temp) && !zfsmConvertMountedAt($dataset_name, $path);
}

// Starts the containers that a convert which was killed left stopped, as a schedule's run begins: zfsmConvertStart's answer, by folder.
function zfsmConvertLeft() {
	$files = glob(zfsmJobDir('convert').'/*.stopped') ?: array();
	// Docker starts after the array: then the next run looks again, and so it does while any convert runs.
	if (!$files || zfsmReadWithin(10, 'docker', array('ps', '-q', '--no-trunc'))['code'] !== 0) return array();
	$lock = zfsmJobLock(zfsmConvertTurnFile(), false);
	if (!$lock) return array();
	$left = array();
	foreach ($files as $file) {
		$kept = json_decode((string)@file_get_contents($file), true);
		if (is_array($kept)) {
			list($path, $temp, $dataset_name, $containers) = $kept;
			$left[$path] = buildArrayRet();
			$not = zfsmConvertAway($path, $temp, $dataset_name) ? ZFSM_CONVERT_AWAY : '';
			zfsmConvertStart($dataset_name, array_diff_key($containers, zfsmContainersRunning()), $not, $left[$path]);
		}
		@unlink($file);
	}
	zfsmJobUnlock($lock);
	return array_filter($left, function($answer) { return $answer['failed'] || !empty($answer['said']); });
}

// Starts the $stopped containers again, or none for $not, and says so in the answer $ret.
function zfsmConvertStart($dataset_name, $stopped, $not, &$ret) {
	if (!$stopped) return;
	zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => 'Starting containers…'));
	$names = array_column($stopped, 'name');
	$failed = $not === '' ? zfsmContainersStart($stopped) : array_fill_keys($names, $not);
	foreach ($failed as $name => $why) $ret['failed']['container '.$name] = 'It was stopped for the convert and is not started again: '.$why;
	$started = array_diff($names, array_keys($failed));
	if ($started) $ret['said']['Containers running again'] = implode(', ', $started);
	zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
}
