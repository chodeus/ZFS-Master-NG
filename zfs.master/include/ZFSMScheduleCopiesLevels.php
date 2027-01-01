<?php
// The levels above a copy under a dataset (ZFSMScheduleCopies.php): which are there, which a run makes as holders, and which a
// schedule's run takes there first.

// The datasets above $zdest, a copy under $dest, top first: those below $dest's dataset, or with $whole (on another server: a trusted
// one's run makes Copy Under too) all of them.
function zfsmScheduleCopiesLevels($dest, $zdest, $whole = false) {
	$parts = explode('/', $zdest);
	$levels = array();
	for ($i = 1; $i < count($parts); $i++) $levels[] = implode('/', array_slice($parts, 0, $i));
	return $whole ? $levels : array_slice($levels, substr_count($dest, '/'));
}

// The levels above $zdest, a copy under $dest on $target: '' when each is there or made a holder, null to wait where a copy is $coming
// or (given $cfg) due by the schedules saved now, but one $coming has as false; else why not, such as a dataset gone since or not read ($gone ends either). $here gains each.
function zfsmScheduleCopiesPlace($dest, $zdest, $coming, &$here, $cfg = null, $target = array('server' => ''), $gone = ', so no dataset was made to hold its copy') {
	$zdataset = substr($zdest, strlen($dest));
	$missing = null;
	foreach (zfsmScheduleCopiesLevels($dest, $zdest, $target['server'] !== '') as $level) {
		if (isset($here[$level])) continue;
		if ($coming[$level] ?? false) return null;
		// Read again, as a run takes hours: another may have made it since, or a schedule been saved to copy there.
		$there = zfsmReplicaTargetName($target, $level);
		$held = zfsmScheduleCopiesThere($zdataset, $target, $there, $missing, $gone);
		if (is_string($held)) return $held;
		if (!$held) {
			if ($cfg !== null && !isset($coming[$level]) && zfsmScheduleCopiesDueNow($dest, $level, $cfg, $target['server'])) return null;
			$why = (string)zfsmReplicaHolderMake($target, $there);
			if ($why !== '') return $why;
		}
		$here[$level] = true;
	}
	return '';
}

// Whether $zdataset's copy could still be received where a holder stands at $zdest on $target (zfsmReplicaPlanHolder), whose place is there: not on
// a trusted server, nor when either is encrypted. False when that could not be read.
function zfsmScheduleCopiesHolderFits($zdataset, $target, $zdest) {
	if (!zfsmReplicaTargetKept($target) || getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'encryption') !== 'off') return false;
	list($crypt) = zfsmReplicaTargetCrypt($target, dirname($zdest));
	return is_array($crypt) && $crypt['encryption'] === 'off';
}

// Whether $there on $target is a filesystem, once $zdataset is still here ($missing keeps that read); else why not. Reads only, under one limit:
// Take Over or a run holds locks meanwhile, which a hung pool would hold for good (ZFSMScheduleCover.php). A holder is made after, under none.
function zfsmScheduleCopiesThere($zdataset, $target, $there, &$missing, $gone) {
	$where = null;
	$read = function() use ($zdataset, $target, $there, &$missing, $gone, &$where) {
		$missing = $missing ?? zfsmDatasetMissing($zdataset);
		if ($missing !== false) return ($missing ? $zdataset.' is gone' : 'whether '.$zdataset.' is still there could not be read').$gone;
		$where = zfsmReplicaTargetWhere($target, $there);
		list($held, $unread) = zfsmReplicaTargetFilesystem($target, $there);
		return $held ?? 'whether '.$where.' is there could not be read: '.$unread;
	};
	try {
		return zfsmWithDeadline(ZFSM_SCHEDULE_COVER_WAIT, $read);
	} catch (ZFSMTimeout $error) {
		// $gone only on the source's read: by a level's, a holder above that level may be made.
		return $where !== null ? 'whether '.$where.' is there could not be read: '.$error->getMessage()
			: 'whether '.$zdataset.' is still there could not be read: '.$error->getMessage().$gone;
	}
}

// Whether the schedules saved now copy a dataset to $level under $dest here or on $server (zfsmScheduleCopiesTo), or that could not be read.
function zfsmScheduleCopiesDueNow($dest, $level, $cfg, $server = '') {
	$read = zfsmScheduleRead();
	return $read === null || zfsmScheduleCopiesTo($dest, $level, $read['valid'], $cfg, $server) !== array();
}

// The datasets $jobs copy to $level under $dest here or on $server, as zfsmScheduleCopiesComing reads a run's: its own where a run takes it
// there ($taken as Take Over marks them), and each a repeat set in Replicate sends there; null when whether a run takes it could not be read.
function zfsmScheduleCopiesTo($dest, $level, $jobs, $cfg, $server = '', $taken = array()) {
	$repeats = zfsmScheduleCopiesRepeatsTo($jobs, $server)[$level] ?? array();
	// Copy Under and above, made on a server: no copy under it lands there.
	if (strncmp($level, $dest, strlen($dest)) !== 0) return $repeats;
	$zdataset = substr($level, strlen($dest));
	$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	if (!zfsmScheduleCopiesSame(array('dest' => $dest, 'server' => $server), $job) || zfsmScheduleRootOut($job, $zdataset)) return $repeats;
	$listed = zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT, array('-d', '1', $zdataset));
	$row = zfsmScheduleListed($listed)[0][$zdataset] ?? null;
	if ($row === null || zfsmScheduleSendsRow($job, $row)[2] === null) return null;
	// zfsmTakeOverRow: Sanoid's and Syncoid's snapshots no longer leave one taken over out.
	if (in_array($zdataset, $taken, true)) $row[2] = false;
	return zfsmScheduleLeftOut($job, $jobs, $zdataset, $row, $listed['name']) === '' ? array_merge(array($zdataset), $repeats) : $repeats;
}
