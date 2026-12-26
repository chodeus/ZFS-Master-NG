<?php
// Kept as (Snapshots Admin): the rules that keep each snapshot now, by the code a run removes with (ZFSMKeep.php), and whose they are:
// those of the schedule that took it, by its tag; in a copy here, Copy Keeps or Keep Replicas, which count every snapshot.

// Of $names, snapshots here, each that a Keep with rules counts: name => array('text', 'title'). Null when the schedules, what their runs
// take or the snapshots can't be read.
function zfsmKeepShown($names, $cfg) {
	$read = zfsmScheduleRead();
	if ($read === null) return null;
	$by = array();
	foreach (array_unique(array_map(function($name) { return (string)strstr($name, '@', true); }, $names)) as $zdataset) $by[$zdataset] = zfsmKeepShownOf($zdataset, $read['valid'], $cfg);
	$by = zfsmKeepShownTaken(array_filter($by), $read['valid'], $cfg);
	if ($by === null) return null;
	$snapshots = $by ? zfsmKeepSnapshotsOf(array_keys($by)) : array();
	if (is_string($snapshots)) return null;
	$shown = array();
	foreach ($by as $zdataset => $keeps) foreach ($keeps as $keep) $shown += zfsmKeepShownRules($snapshots[$zdataset], $keep);
	return $shown;
}

// The Keeps with rules that can count $zdataset's snapshots, those of a copy first, as they count every one: 'keep' and 'tag'
// (zfsmKeepCounted), 'whose' and 'then' for the texts, and 'job', whose runs of dataset 'from' remove by it (null: each receive does).
function zfsmKeepShownOf($zdataset, $jobs, $cfg) {
	$keeps = array();
	foreach ($jobs as $job) {
		if ($job['server'] !== '' || !zfsmScheduleRepeats($job['every']) || !zfsmKeepRules($job['copy_keeps'] ?? 0)) continue;
		$from = zfsmScheduleCopiesUnder($job) ? zfsmScheduleCopiesNamed($job, $jobs, $zdataset) : ($job['dest'] === $zdataset ? $job['dataset'] : null);
		if ($from !== null) $keeps[] = array('keep' => $job['copy_keeps'], 'tag' => null, 'whose' => 'Copy Keeps of '.zfsmScheduleWhat($job), 'then' => 'run', 'job' => $job, 'from' => $from);
	}
	if (zfsmKeepRules($cfg['replica_keep']) && zfsmKeepShownReceived($zdataset, $cfg['replica_accept'])) {
		$keeps[] = array('keep' => $cfg['replica_keep'], 'tag' => null, 'whose' => 'Keep Replicas', 'then' => 'receive', 'job' => null, 'from' => null);
	}
	foreach (zfsmScheduleTaking($jobs, $zdataset, false, zfsmNewSnapshotName($cfg, time())) as $job) {
		if (!zfsmKeepRules($job['keep'])) continue;
		$dest = zfsmScheduleCopiesUnder($job) ? zfsmScheduleCopiesDest($job, $zdataset) : $job['dest'];
		$keeps[] = array('keep' => $job['keep'], 'tag' => zfsmScheduleSnapshotsOnly($job) ? ZFSM_KEEP_SNAPSHOTS : zfsmKeepTag($job['server'], $dest),
			'whose' => 'Snapshots to keep of '.zfsmScheduleWhat($job), 'then' => 'run', 'job' => $job, 'from' => $zdataset);
	}
	return $keeps;
}

// Whether $zdataset is inside the area of a server that sends copies here (zfsmReplicaArea), under Accept Replicas Into ($accept).
function zfsmKeepShownReceived($zdataset, $accept) {
	$in = zfsmStartsWith($zdataset, $accept.'/') ? explode('/', substr($zdataset, strlen($accept) + 1), 2) : array();
	return count($in) === 2 && zfsmReplicaArea($accept, $in[0]) !== null;
}

// $by (dataset => zfsmKeepShownOf's) without each Keep whose runs don't take its dataset now, so remove nothing (gone, Read Only, left
// to Sanoid); null when that can't be read.
function zfsmKeepShownTaken($by, $jobs, $cfg) {
	$from = array_values(array_unique(array_filter(array_column(array_merge(...array_values($by)), 'from'))));
	if (!$from) return $by;
	$listed = zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COUNT_WAIT, array_merge(array('-d', '1'), $from));
	list($rows, $errors) = zfsmScheduleListed($listed);
	$unread = array_filter($errors, function($line) { return !zfsmDatasetMissingSaid($line); });
	if (($listed['code'] ?? 1) !== 0 && ($unread || !$errors)) return null;
	$takes = function($keep) use ($rows, $jobs, $listed) {
		if ($keep['job'] === null) return true;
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

// What $snapshot, which no rule of $keep keeps, says, and why it stays or when it goes; $next: it is one of those the next run removes.
function zfsmKeepShownNone($snapshot, $next, $keep) {
	if ($snapshot['held']) return array('none: held', 'but a hold keeps it');
	if ($snapshot['cloned']) return array('none: has a clone', 'but its clone keeps it');
	if (!$next) return array('none: a later '.$keep['then'].' removes it', 'and each '.$keep['then'].' removes '.ZFSM_KEEP_PER_RUN.' at most, the oldest first');
	// zfsmKeepPruneSource: without Copy Keeps, a source stays with its twin.
	$twin = $keep['tag'] !== null && $keep['tag'] !== ZFSM_KEEP_SNAPSHOTS && zfsmScheduleCopyKept($keep['job']) && ($keep['job']['copy_keeps'] ?? null) === null;
	return array('none: next '.$keep['then'].' removes it', 'so the next '.$keep['then'].' removes it'.($twin ? ', unless its copy is held or has a clone' : ''));
}
