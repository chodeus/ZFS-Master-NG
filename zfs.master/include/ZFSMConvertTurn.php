<?php
// A turn of Convert: one folder, or a schedule's new ones in a row, and the containers and VMs stopped for them, each until the last folder that needs it is done.

define('ZFSM_CONVERT_TURN', 'Another folder is being converted now. A convert that stops containers or VMs runs by itself, so try again once that one is done');
define('ZFSM_CONVERT_AWAY', 'The folder is not in its place');

function zfsmConvertTurnFile() {
	return zfsmJobDir('convert').'/containers.lock';
}

// Each of the folders $paths of $pool => the IDs of what to stop for it, a VM only with $vms: none for one that can't be converted.
function zfsmConvertNeeds($paths, $pool, $vms) {
	$needs = array();
	foreach ($paths as $path) $needs[$path] = is_array(zfsmConvertTarget($path, $pool)) ? array_keys(zfsmConvertUse($path, $vms)[1]) : array();
	return $needs;
}

// A turn for the folders of $needs (zfsmConvertNeeds), which stops VMs only with $vms, or why there is none. One that stops something is $alone: what starts
// again would find another convert's folder away, and Docker makes an empty one there. 'held': what is stopped now; 'stopped_for': for which folders.
function zfsmConvertTurn($alone, $needs = array(), $vms = true) {
	$lock = zfsmJobLock(zfsmConvertTurnFile(), true, $alone ? LOCK_EX : LOCK_SH);
	if (!$lock) return $lock === false ? ZFSM_CONVERT_TURN : ZFSM_CONVERT_NO_LOCK;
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

// Which containers and VMs are stopped while the folder at $path is converted, in RAM until they were started: a turn that is killed leaves them to zfsmConvertLeft.
function zfsmConvertKept($path) {
	return zfsmJobDir('convert').'/'.md5($path).'.stopped';
}

// Writes down, before $stops are stopped for the folder of $turn's place, that they and those held are; '' when it could.
function zfsmConvertKeep($turn, $stops) {
	if (!$stops && !$turn->held) return '';
	$file = zfsmConvertKept($turn->place[0]);
	if (!zfsmWriteFileAtomic($file, zfsmJson(array_merge($turn->place, array($turn->held + $stops))))) return 'What it stops could not be written to '.dirname($file).', so none was stopped';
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

// The folder at $path is done: starts what is held that no folder to come needs, but none that uses it while it is away from its place.
function zfsmConvertRelease($turn, $path, &$ret) {
	$its = array_intersect_key($turn->held, array_flip($turn->needs[$path] ?? array()));
	unset($turn->needs[$path]);
	list($at, , $dataset_name) = $turn->place;
	if ($at === $path && zfsmConvertAway(...$turn->place)) {
		zfsmConvertStart($dataset_name, $its, ZFSM_CONVERT_AWAY, $ret);
		$turn->held = array_diff_key($turn->held, $its);
	}
	$start = array_diff_key($turn->held, array_flip(array_merge(array(), ...array_values($turn->needs))));
	zfsmConvertStart($dataset_name, $start, '', $ret);
	$turn->held = array_diff_key($turn->held, $start);
	if ($turn->held || $turn->kept === '') return;
	@unlink($turn->kept);
	$turn->kept = '';
}

// Whether the folder that was at $path is at $temp and nothing took its place yet: Docker would make an empty one there for a container that starts.
function zfsmConvertAway($path, $temp, $dataset_name) {
	return file_exists($temp) && !zfsmConvertMountedAt($dataset_name, $path);
}

// Which containers and VMs run now, for $stops alone; null when Docker or virsh can't say, as while the array starts.
function zfsmConvertRunning($stops) {
	$vms = zfsmVmsOf($stops);
	$on = $vms ? zfsmVmsListed() : array();
	if ($on === null || count($vms) === count($stops)) return $on;
	return zfsmReadWithin(10, 'docker', array('ps', '-q', '--no-trunc'))['code'] === 0 ? $on + zfsmContainersRunning() : null;
}

// Starts what a convert which was killed left stopped, as a schedule's run begins: zfsmConvertStart's answer, by folder; a start that fails is told, not tried
// again. It waits for the next run while Docker or virsh can't say what runs, or any convert runs.
function zfsmConvertLeft() {
	$files = glob(zfsmJobDir('convert').'/*.stopped') ?: array();
	if (!$files) return array();
	$lock = zfsmJobLock(zfsmConvertTurnFile(), false);
	if (!$lock) return array();
	$left = array();
	foreach ($files as $file) {
		$kept = json_decode((string)@file_get_contents($file), true);
		if (is_array($kept)) {
			list($path, $temp, $dataset_name, $stops) = $kept;
			$running = zfsmConvertRunning($stops);
			if ($running === null) continue;
			$left[$path] = buildArrayRet();
			$not = zfsmConvertAway($path, $temp, $dataset_name) ? ZFSM_CONVERT_AWAY : '';
			zfsmConvertStart($dataset_name, array_diff_key($stops, $running), $not, $left[$path]);
		}
		@unlink($file);
	}
	zfsmJobUnlock($lock);
	return array_filter($left, function($answer) { return $answer['failed'] || !empty($answer['said']); });
}

// Starts the $stopped containers and VMs again, or none for $not, and says so in the answer $ret.
function zfsmConvertStart($dataset_name, $stopped, $not, &$ret) {
	$vms = zfsmVmsOf($stopped);
	$forced = array_column(array_filter($vms, function($vm) { return isset($vm['forced']); }), 'name');
	if ($forced) $ret['said'][ZFSM_VMS_FORCED] = implode(', ', $forced);
	foreach (array('container' => zfsmContainersOrder(array_diff_key($stopped, $vms)), 'VM' => $vms) as $kind => $its) {
		if (!$its) continue;
		$many = $kind === 'VM' ? 'VMs' : 'containers';
		zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => 'Starting '.$many.'…'));
		$names = array_column($its, 'name');
		$failed = $not !== '' ? array_fill_keys($names, $not) : ($kind === 'VM' ? zfsmVmsStart($its) : zfsmContainersStart($its));
		foreach ($failed as $name => $why) $ret['failed'][$kind.' '.$name] = 'It was stopped for the convert and is not started again: '.$why;
		$started = array_diff($names, array_keys($failed));
		if ($started) $ret['said'][ucfirst($many).' running again'] = implode(', ', $started);
	}
	if ($stopped) zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
}
