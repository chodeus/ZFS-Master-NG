<?php
// The containers and VMs that are stopped while something is done to the folder or dataset they use, and started again after: Convert's, Rollback's and a switch's.

define('ZFSM_STOPS_TURN', 'A convert, or something else that stops containers or VMs, runs now. Try again once that one is done');
define('ZFSM_STOPS_NO_LOCK', 'Its lock file could not be opened, so nothing was changed');

// Held alone by what stops something: what starts again would find a folder away that a convert has moved, and Docker makes an empty one there.
function zfsmStopsLockFile() {
	return zfsmJobDir('convert').'/containers.lock';
}

// The containers (zfsmContainersToStop) and, unless $vms is false, the VMs (zfsmVmsToStop) to stop for $users (zfsmFolderUsers, zfsmDatasetUserKinds) to let
// go, by ID; none when something else uses it too, or one would not come back as it was.
function zfsmStopsFor($users, $vms = true) {
	// A file open through /mnt/user may be open for one of them; who stops them looks again after.
	$kinds = array_unique(array_diff($users, array('shfs')));
	$uuids = preg_grep(ZFSM_VM_UUID, $kinds);
	$ids = array_diff($kinds, $uuids);
	if (in_array('', $ids, true) || ($uuids && !$vms)) return array();
	$containers = $ids ? zfsmContainersToStop($ids) : array();
	$its = $uuids ? zfsmVmsToStop($uuids) : array();
	return $containers === null || $its === null ? array() : $containers + $its;
}

// What a review offers to stop, of $stops (zfsmStopsFor), ID => name: containers in 'stop', VMs in 'vms', each forced off once 'vm_seconds' are over.
function zfsmStopsOffer($stops) {
	$vms = zfsmVmsOf($stops);
	return array('stop' => array_map(function($container) { return $container['name'].($container['on'] === '' ? '' : ' (on the network of '.$container['on'].')'); }, array_diff_key($stops, $vms)),
		'vms' => array_map(function($vm) { return $vm['name']; }, $vms), 'vm_seconds' => zfsmVmsSeconds());
}

// Runs $try until it returns true, up to 5 times in 4 seconds, and says whether it did: a program that lists each folder every few seconds, as Cache Dirs
// does, is soon gone.
function zfsmOutwait($try) {
	for ($left = 4; !($did = $try()) && $left-- > 0;) {
		sleep(1);
		if (zfsmArrayStopping()) break;
	}
	return $did;
}

// Stops $stops (zfsmStopsFor), shown on the row of $dataset_name; '' when all did. $stopped: those to start again. The VMs first, as one can take minutes
// to shut down, and the containers would be off all that time.
function zfsmStopsStop($stops, $dataset_name, &$stopped) {
	$say = function($text) use ($dataset_name) { zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => $text)); };
	$vms = zfsmVmsOf($stops);
	if ($vms) $say('Shutting down VMs…');
	$why = $vms ? zfsmVmsStop($vms, $stopped) : '';
	$containers = array_diff_key($stops, $vms);
	if ($why !== '' || !$containers || zfsmArrayStopping()) return $why;
	$say('Stopping containers…');
	$asked = array();
	$why = zfsmContainersStop($containers, $asked);
	$stopped += $asked;
	return $why;
}

// The mount points on this server of $datasets and those below them, but not of a snapshot, which comes and goes.
function zfsmStopsMounts($datasets) {
	$mountinfo = (string)@file_get_contents(zfsmStatePath('/proc/self/mountinfo'));
	$ats = array();
	foreach ($datasets as $dataset) foreach (zfsmDatasetMounts($mountinfo, $dataset) as list($name, $at)) if (strpos($name, '@') === false) $ats[] = $at;
	return $ats;
}

// Starts the containers and VMs $stopped for $what ('the convert', 'the rollback') again, but none for $not, nor a container whose folder is gone from
// $mounts (zfsmContainersLost), and says so in the answer $ret.
function zfsmStopsStart($stopped, $what, $dataset_name, $not, &$ret, $mounts = array()) {
	$vms = zfsmVmsOf($stopped);
	$forced = array_column(array_filter($vms, function($vm) { return isset($vm['forced']); }), 'name');
	if ($forced) $ret['said'][ZFSM_VMS_FORCED] = implode(', ', $forced);
	foreach (array('container' => zfsmContainersOrder(array_diff_key($stopped, $vms)), 'VM' => $vms) as $kind => $its) {
		if (!$its) continue;
		$many = $kind === 'VM' ? 'VMs' : 'containers';
		zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => 'Starting '.$many.'…'));
		$names = array_column($its, 'name');
		$failed = $not !== '' ? array_fill_keys($names, $not) : ($kind === 'VM' ? zfsmVmsStart($its) : zfsmContainersStart($its, zfsmContainersLost($its, $mounts)));
		foreach ($failed as $name => $why) $ret['failed'][$kind.' '.$name] = 'It was stopped for '.$what.' and is not started again: '.$why;
		$started = array_diff($names, array_keys($failed));
		if ($started) $ret['said'][ucfirst($many).' running again'] = implode(', ', $started);
	}
	if ($stopped) zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
}

// What is stopped for the folder or dataset $subject, in RAM until it was started: a run that is killed leaves it to zfsmStopsLeft.
function zfsmStopsKept($subject) {
	return zfsmJobDir('convert').'/'.md5($subject).'.stopped';
}

// Writes down, before $stops are stopped for $what, that they are; '' when it could. $place: the subject, where a convert has moved it ('' for none), its dataset;
// $mounts: zfsmStopsStart's.
function zfsmStopsKeep($place, $what, $stops, $mounts = array()) {
	$file = zfsmStopsKept($place[0]);
	return zfsmWriteFileAtomic($file, zfsmJson(array_merge($place, array($stops, $what, $mounts)))) ? '' : 'What it stops could not be written to '.dirname($file).', so none was stopped';
}

// Which containers and VMs run now, for $stops alone; null when Docker or virsh can't say, as while the array starts.
function zfsmStopsRunning($stops) {
	$vms = zfsmVmsOf($stops);
	$on = $vms ? zfsmVmsListed() : array();
	if ($on === null || count($vms) === count($stops)) return $on;
	return zfsmReadWithin(10, 'docker', array('ps', '-q', '--no-trunc'))['code'] === 0 ? $on + zfsmContainersRunning() : null;
}

// Starts what a run which was killed left stopped, as a schedule's run begins: by subject, array(what the run was, zfsmStopsStart's answer); a start that
// fails is told, not tried again. It waits for the next run while Docker or virsh can't say what runs, or something that stops them runs.
function zfsmStopsLeft() {
	$files = glob(zfsmJobDir('convert').'/*.stopped') ?: array();
	if (!$files) return array();
	$lock = zfsmJobLock(zfsmStopsLockFile(), false);
	if (!$lock) return array();
	$left = array();
	foreach ($files as $file) {
		$kept = json_decode((string)@file_get_contents($file), true);
		if (is_array($kept)) {
			list($subject, $away, $dataset_name, $stops, $what, $mounts) = $kept;
			$running = zfsmStopsRunning($stops);
			if ($running === null) continue;
			$answer = buildArrayRet();
			zfsmStopsStart(array_diff_key($stops, $running), $what, $dataset_name, zfsmConvertAway($subject, $away, $dataset_name) ? ZFSM_CONVERT_AWAY : '', $answer, $mounts);
			if ($answer['failed'] || !empty($answer['said'])) $left[$subject] = array($what, $answer);
		}
		@unlink($file);
	}
	zfsmJobUnlock($lock);
	return $left;
}

// $do's answer, with $stops (zfsmStopsFor) stopped for $what before and started again after. $subject fails, as $undone begins, when one could not be stopped
// or $uses still gives who uses $datasets, '' for nobody. The row of the first of them shows it.
function zfsmStopsAround($subject, $datasets, $what, $undone, $stops, $uses, $do) {
	$lock = zfsmJobLock(zfsmStopsLockFile());
	if (!$lock) return zfsmFailure($subject, $lock === false ? ZFSM_STOPS_TURN : ZFSM_STOPS_NO_LOCK);
	$stopped = $answer = array();
	$dataset_name = $datasets[0];
	$mounts = zfsmStopsMounts($datasets);
	try {
		$why = zfsmStopsKeep(array($dataset_name, '', $dataset_name), $what, $stops, $mounts);
		if ($why === '') $why = zfsmStopsStop($stops, $dataset_name, $stopped);
		if ($why === '' && !zfsmOutwait(function() use ($uses, &$used) { return ($used = $uses()) === ''; })) $why = 'it is still in use. '.zfsmUsingNow(array($used));
		if (zfsmArrayStopping()) $why = 'the array is stopping';
		$answer = $why === '' ? $do() : zfsmFailure($subject, $undone.': '.$why);
	} finally {
		zfsmStopsStart($stopped, $what, $dataset_name, '', $answer, $mounts);
		@unlink(zfsmStopsKept($dataset_name));
		zfsmJobUnlock($lock);
	}
	return $answer;
}
