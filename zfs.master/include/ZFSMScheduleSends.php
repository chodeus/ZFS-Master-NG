<?php
// A copy schedule's Sends: what each run gives the copy. None saved: the snapshot it takes. 'all': each since the last copy too, oldest first.
// 'newest': the newest one there, taking none. zfsmReplicatePlan picks each one, zfsmReplicatePasses sends them.

// Only for a schedule that makes copies: one, or copies under a dataset.
function zfsmScheduleSendsValid($job) {
	if (!array_key_exists('sends', $job)) return true;
	return in_array($job['sends'], array('all', 'newest'), true) && !zfsmScheduleSnapshotsOnly($job) && !zfsmScheduleFolders($job) && zfsmScheduleRepeats($job['every']);
}

// $job with $sends, '' for a new snapshot, in place of any it had. 'newest' takes none, so none are its to keep in the source.
function zfsmScheduleSendsSet($job, $sends) {
	unset($job['sends']);
	return $sends === '' ? $job : array_replace($job, array('sends' => $sends), $sends === 'newest' ? array('keep' => 0) : array());
}

// $row (zfsmScheduleListed's) as $job's runs judge it: 'newest' adds no snapshot that Syncoid would copy (zfsmScheduleSkipReasons), so theirs don't count.
function zfsmScheduleSendsRow($job, $row) {
	return ($job['sends'] ?? '') === 'newest' ? zfsmTakeOverRow($row) : $row;
}

// The refusal of a 'newest' run to a copy at $dest that may be Syncoid's: it holds snapshots, no run here made or updated it (by $marks, $zdataset's, or $tag's hold),
// and theirs wait for Take Over. Snapshots to keep in the copy would delete Syncoid's there. Null when the run may go on, also to a copy as Take Over saw it.
function zfsmScheduleSendsOnto($target, $zdataset, $dest, $marks, $tag) {
	if (zfsmReplicaMadeBefore($marks, $zdataset, zfsmReplicaTargetMark($target, $dest))) return null;
	$where = zfsmReplicaTargetWhere($target, $dest);
	list($held, $why) = zfsmReplicaTargetSnapshots($target, $dest);
	if ($held === null) return zfsmReplicaRefusal(zfsmReplicaUnread($where, $why));
	if (!$held) return null;
	$repeat = zfsmScheduleRepeatRead($zdataset, zfsmSavedConfig(), ZFSM_SCHEDULE_COVER_WAIT);
	$row = $repeat['row'];
	$base = zfsmReplicaPlanBase($marks, end($held));
	if ($row !== null && ($row[2] === false || $row[5] && zfsmTakeOverSaw($zdataset, $base))) return null;
	$holds = $base !== null && strpos($base['name'], '@') !== false ? zfsmKeepHolds(array($base['name'])) : array();
	if (is_string($holds)) return zfsmReplicaRefusal('The holds of '.$base['name'].' could not be read, so whether '.$where.' was made here is not known: '.$holds);
	if (in_array(array($base['name'] ?? '', zfsmKeepHoldTag($tag)), $holds, true)) return null;
	if ($repeat['unread'] !== null) return zfsmReplicaRefusal(ucfirst($repeat['unread']));
	return zfsmReplicaRefusal($where.' was not made here, so it may be a backup Syncoid made. To add to it, open the Schedules of '.$zdataset.' and press Take Over; to leave it as it is, have this copy go to another place',
		$where.' may be a backup Syncoid made', 'Copies of the newest snapshot leave it as it is until '.$zdataset.' is taken over', 'sanoid-or-syncoid-snapshots');
}

// What the user fixes in $job's Sends, as zfsmScheduleWrong says it; '' when nothing.
function zfsmScheduleSendsWrong($job) {
	return in_array($job['sends'] ?? 'all', array('all', 'newest'), true) ? '' : 'Sends has no such choice now; reload the page and pick again';
}

// $keeps, what $job keeps here as zfsmScheduleKeepText says it, with what its Sends does before it, or in its place.
function zfsmScheduleSendsText($job, $keeps) {
	$whose = zfsmScheduleCopiesUnder($job) ? 'each dataset\'s' : 'its';
	return array('all' => 'sends every snapshot since the last copy and '.$keeps, 'newest' => 'sends '.$whose.' newest snapshot and takes none')[$job['sends'] ?? ''] ?? $keeps;
}

// The Copy Keeps $job's runs keep by. With Sends an empty one keeps every snapshot (0), as the copy has some its source's schedule did not take; but
// none (null) on a trusted server, whose Keep Replicas decides.
function zfsmScheduleSendsKeeps($job) {
	if (isset($job['copy_keeps']) || !isset($job['sends'])) return $job['copy_keeps'] ?? null;
	return $job['server'] !== '' && zfsmScheduleCopiesHost($job) === false ? null : 0;
}

// What a run of copies says of the datasets ($same) whose copy holds their newest snapshot; '' for none.
function zfsmScheduleSendsSame($same) {
	return $same ? 'Left out, as each copy already holds the newest snapshot of its dataset '.zfsmScheduleNamesSaid($same) : '';
}

// Logs and says which snapshots of $run (zfsmRunReplicate's) don't go, as the copy has others of their names ($twins).
function zfsmReplicaTwinsSaid($run, $twins) {
	$said = 'Replication of '.$run['dataset'].' to '.$run['to'].' leaves out, as the copy already holds another snapshot by the name of each '.zfsmScheduleNamesSaid($twins);
	zfsmLog($said, LOG_WARNING);
	return zfsmNotifyText($said);
}

// The name in $marks (zfsmReplicaMarks) of the newest snapshot; null when there is none.
function zfsmReplicaNewest($marks) {
	$snapshots = preg_grep('/@/', array_column($marks, 'name'));
	return $snapshots ? end($snapshots) : null;
}

// $plan (zfsmReplicaPlanOnto's, to send $snap) with the oldest snapshot due before $snap as the one to send: one after its base, or for a new copy any.
// Not one that $copy_keeps' rules would remove from the copy at once, as only newer snapshots decide that, nor one of a name the copy has ('twins'). Else why not.
function zfsmReplicaPlanNext($plan, $zdataset, $marks, $snap, $copy_keeps) {
	$snapshots = zfsmKeepSnapshots($zdataset);
	if ($snapshots === null) return zfsmReplicaUnread($zdataset, '');
	$since = $plan['base'] === null ? 0 : array_column($marks, 'txg', 'name')[$plan['base']];
	$due = array_filter($snapshots, function($snapshot) use ($since, $snap) { return $snapshot['txg'] > $since && $snapshot['txg'] < $snap['txg']; });
	$names = array_map(function($name) use ($zdataset) { return $zdataset.'@'.$name; }, $plan['names'] ?? array());
	$plan = array('twins' => array_values(array_intersect(array_column($due, 'name'), $names))) + array_diff_key($plan, array('names' => 0));
	$due = array_values(array_filter($due, function($snapshot) use ($plan) { return !in_array($snapshot['name'], $plan['twins'], true); }));
	$rules = zfsmKeepRules($copy_keeps ?? 0);
	if ($rules) {
		$taken = array('name' => '', 'creation' => time());
		foreach ($snapshots as $snapshot) if ($snapshot['name'] === $snap['name']) $taken = $snapshot;
		$kept = zfsmKeepKept(array_merge(array($taken), array_reverse($due)), $rules);
		$due = array_values(array_filter($due, function($snapshot) use ($kept) { return isset($kept[$snapshot['name']]); }));
	}
	if (!$due) return $plan;
	$next = $due[0]['name'];
	if (!zfsmReplicaBookmarkFits($zdataset, $plan['mark'], substr(strstr($next, '@'), 1))) return zfsmReplicaTooLong($next);
	return array_merge($plan, array('snapshot' => $next));
}
