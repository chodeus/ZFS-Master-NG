<?php
// Kept as (Snapshots Admin): the rules that keep each snapshot now, by the code a run removes with (ZFSMKeep.php), and whose they are:
// those of the schedule whose tag it has; in a copy here, Copy Keeps or Keep Replicas, which count every snapshot.

// Of the datasets here that $names, snapshots, are of: each snapshot that a Keep with rules counts, as name => array('text', 'title').
// Null when the schedules, what their runs take or the snapshots can't be read.
function zfsmKeepShown($names, $cfg) {
	$read = zfsmScheduleRead();
	if ($read === null) return null;
	$areas = zfsmKeepShownAreas($cfg);
	$by = array();
	foreach (array_unique(array_map(function($name) { return (string)strstr($name, '@', true); }, $names)) as $zdataset) $by[$zdataset] = zfsmKeepShownOf($zdataset, $read['valid'], $cfg, $areas);
	$by = zfsmKeepShownTaken(array_filter($by), $read['valid'], $cfg);
	if ($by === null) return null;
	$snapshots = $by ? zfsmKeepSnapshotsOf(array_keys($by)) : array();
	if (is_string($snapshots)) return null;
	$shown = array();
	foreach ($by as $zdataset => $keeps) foreach ($keeps as $keep) $shown += zfsmKeepShownRules($snapshots[$zdataset], $keep);
	return $shown;
}

// The Keeps with rules that can count $zdataset's snapshots, a copy's first, as it counts every one: 'keep' and 'tag' (zfsmKeepCounted),
// 'whose', 'then' and 'twin' for the texts, 'job', whose runs of dataset 'from' remove by it (null: each receive). $areas: zfsmKeepShownAreas.
function zfsmKeepShownOf($zdataset, $jobs, $cfg, $areas) {
	$keeps = array();
	foreach ($jobs as $job) {
		$from = zfsmKeepShownCopied($job, $jobs, $zdataset);
		if ($from !== null) $keeps[] = array('keep' => $job['copy_keeps'], 'tag' => null, 'whose' => 'Snapshots to keep in '.($job['dataset'] === '' ? 'the copies of ' : '').zfsmScheduleWhat($job), 'then' => 'run', 'twin' => false, 'job' => $job, 'from' => $from);
	}
	if (zfsmUnderAny($zdataset, $areas) && !in_array($zdataset, $areas, true)) {
		$keeps[] = array('keep' => $cfg['replica_keep'], 'tag' => null, 'whose' => 'Keep Replicas', 'then' => 'receive', 'twin' => false, 'job' => null, 'from' => null);
	}
	foreach (zfsmScheduleTaking($jobs, $zdataset, false, zfsmNewSnapshotName($cfg, time())) as $job) {
		if (!zfsmKeepRules($job['keep'])) continue;
		// As the job's runs tag them: a copy's by its schedule's dest, copies under a dataset (zfsmScheduleCopiesOne) by the one they share.
		$tag = zfsmScheduleSnapshotsOnly($job) ? ZFSM_KEEP_SNAPSHOTS : zfsmKeepTag($job['server'], $job['dest']);
		$keeps[] = array('keep' => $job['keep'], 'tag' => $tag, 'whose' => zfsmScheduleKeepName($job).' of '.zfsmScheduleWhat($job), 'then' => 'run', 'twin' => zfsmKeepShownTwin($job), 'job' => $job, 'from' => $zdataset);
	}
	return $keeps;
}

// The dataset whose copy $job puts at $zdataset here and keeps by Copy Keeps with rules; null when none.
function zfsmKeepShownCopied($job, $jobs, $zdataset) {
	if ($job['server'] !== '' || !zfsmKeepRules($job['copy_keeps'] ?? 0)) return null;
	if (zfsmScheduleCopiesUnder($job)) return zfsmScheduleCopiesNamed($job, $jobs, $zdataset);
	return $job['dest'] === $zdataset ? $job['dataset'] : null;
}

// Whether a source of $job stays while its copy is held or has a clone (zfsmKeepPruneSource): a copy here or on a ZFS host, without Copy Keeps.
function zfsmKeepShownTwin($job) {
	if (zfsmScheduleSnapshotsOnly($job) || zfsmScheduleSendsKeeps($job) !== null) return false;
	return $job['server'] === '' || zfsmScheduleCopiesHost($job) === true;
}

// With rules in Keep Replicas, the areas (zfsmReplicaArea) of the servers whose keys may send copies here.
function zfsmKeepShownAreas($cfg) {
	if (!zfsmKeepRules($cfg['replica_keep'])) return array();
	$senders = array_column(zfsmReplicaKeys(zfsmStatePath('/boot/config/ssh/root/authorized_keys')), 'sender');
	return array_filter(array_map(function($sender) use ($cfg) { return zfsmReplicaArea($cfg['replica_accept'], $sender); }, $senders));
}

// $by (dataset => zfsmKeepShownOf's) without each Keep whose runs don't take its dataset now, so remove nothing (gone, Read Only, left
// to Sanoid, or for a copy switched to an older snapshot: zfsmSwitchHeld); null when that can't be read.
function zfsmKeepShownTaken($by, $jobs, $cfg) {
	$from = array_values(array_unique(array_filter(array_column(array_merge(...array_values($by)), 'from'))));
	if (!$from) return $by;
	$listed = zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COUNT_WAIT, array_merge(array('-d', '1'), $from));
	list($rows, $errors) = zfsmScheduleListed($listed);
	$unread = array_filter($errors, function($line) { return !zfsmDatasetMissingSaid($line); });
	list($switched, $unsure) = zfsmSwitchHeld($from, $rows);
	if ($unsure || (($listed['code'] ?? 1) !== 0 && ($unread || !$errors))) return null;
	$takes = function($keep) use ($rows, $jobs, $listed, $switched) {
		if ($keep['job'] === null) return true;
		if (!zfsmScheduleSnapshotsOnly($keep['job']) && in_array($keep['from'], $switched, true)) return false;
		$row = $rows[$keep['from']] ?? null;
		return $row !== null && zfsmScheduleLeftOut($keep['job'], $jobs, $keep['from'], $row, $listed['name']) === '';
	};
	return array_filter(array_map(function($keeps) use ($takes) { return array_filter($keeps, $takes); }, $by));
}

// Of $snapshots, one dataset's (zfsmKeepSnapshotsOf), each that $keep counts, as zfsmKeepShown gives it.
function zfsmKeepShownRules($snapshots, $keep) {
	$counted = zfsmKeepCounted($snapshots, $keep['tag']);
	$kept = zfsmKeepKept(array_reverse($counted), zfsmKeepRules($keep['keep']));
	$next = array_slice(array_column(zfsmKeepPast($snapshots, $keep['keep'], $keep['tag']), 'name'), 0, ZFSM_KEEP_PER_RUN);
	$shown = array();
	foreach ($counted as $snapshot) {
		$name = $snapshot['name'];
		$words = array_map(function($unit) { return $unit === '' ? 'newest' : ZFSM_KEEP_PERIODS[$unit][1]; }, $kept[$name] ?? array());
		list($text, $why) = $words ? array(implode(', ', $words), '') : zfsmKeepShownNone($snapshot, in_array($name, $next, true), $keep);
		$shown[$name] = array('text' => $text, 'title' => $keep['whose'].': '.zfsmKeepWords($keep['keep']).($why === '' ? '' : '. It is not among them, '.$why));
	}
	return $shown;
}

// What $snapshot, which no rule of $keep keeps, says, and why it stays or when it goes; $next: it is one of those the next run may remove.
function zfsmKeepShownNone($snapshot, $next, $keep) {
	// Its hold can be this plugin's own, for a copy that stopped partway: the run that finishes it takes that off (zfsmKeepRelease), then may remove it.
	if ($snapshot['held']) return array('none: held', 'but no '.$keep['then'].' removes it until its hold is off');
	if ($snapshot['cloned']) return array('none: has a clone', 'but no '.$keep['then'].' removes it while it has a clone');
	$unless = $keep['twin'] ? ', unless its copy is held or has a clone' : '';
	// The next one too, when it passes over an older one whose copy is held or has a clone: 'coming' covers both.
	if (!$next) return array('none: a coming '.$keep['then'].' removes it', 'so a coming '.$keep['then'].' removes it (each removes '.ZFSM_KEEP_PER_RUN.' at most, the oldest first)'.$unless);
	return array('none: next '.$keep['then'].' removes it', 'so the next '.$keep['then'].' removes it'.$unless);
}
