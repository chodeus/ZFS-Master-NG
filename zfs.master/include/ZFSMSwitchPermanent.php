<?php
// Make Permanent: ends a switch to an older snapshot (ZFSMSwitch.php), keeping what the dataset switched holds now. The aside, all below it and their
// snapshots are destroyed, and the switch's marks go, so its ZFS copies are no longer held. Its plan and review.

// Of $aside: 'dataset' and 'snapshot' as zfsmSwitchBackPlan's; 'datasets', the aside and each below it, and 'snapshots', theirs, which it destroys;
// 'reclaim', the bytes that frees (null unread); 'unmark' (zfsmSwitchPermanentUnmark); 'release' (zfsmSwitchPermanentHolds); 'token'. 'error' when it can't.
function zfsmSwitchPermanentPlan($aside) {
	$away = zfsmPreviewProps($aside, 'origin,'.ZFSM_SWITCH_MARK);
	if ($away['error'] !== '') return $away;
	$why = zfsmSwitchBackAwayWhy($aside, $away['props'][$aside], 'Make Permanent');
	if ($why !== '') return array('error' => $why);
	$snapshot = $away['props'][$aside]['origin'][0];
	$zdataset = explode('@', $snapshot, 2)[0];
	$unmark = zfsmSwitchPermanentUnmark($zdataset, $aside, $away['props']);
	if (isset($unmark['error'])) return $unmark;
	$why = zfsmSwitchUsersWhy($aside, 'Make Permanent');
	if ($why !== '') return array('error' => $why);
	$snapshots = zfsmPreviewSnapshots($aside);
	if ($snapshots['error'] !== '') return $snapshots;
	$release = zfsmSwitchPermanentHolds($aside, $snapshots['held']);
	if (isset($release['error'])) return $release;
	$datasets = array_keys($away['props']);
	sort($datasets, SORT_STRING);
	$others = array_merge(array($snapshot), $unmark, array_map(function($hold) { return implode("\t", $hold); }, $release));
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'aside' => $aside, 'datasets' => $datasets, 'snapshots' => $snapshots['names'],
		'reclaim' => zfsmDatasetUsed($aside), 'unmark' => $unmark, 'release' => $release,
		'token' => zfsmImpactToken($aside, 'permanent', array_merge($datasets, $snapshots['names']), $others));
}

// What Make Permanent's review shows of zfsmSwitchPermanentPlan: all but the marks it drops and the holds it releases.
function zfsmSwitchPermanentReview($aside) {
	return array_diff_key(zfsmSwitchPermanentPlan($aside), array('unmark' => true, 'release' => true));
}

// Each marked switched ('to' set on itself) in $zdataset's tree; 'error' when unread, when a part of $aside ($away: its zfsmPreviewProps) is a clone
// of one marked elsewhere (zfsmSwitchBackPairWhy), or when $zdataset or one marked is inside the aside, which Make Permanent destroys.
function zfsmSwitchPermanentUnmark($zdataset, $aside, $away) {
	$read = zfsmPreviewProps($zdataset, ZFSM_SWITCH_MARK);
	if ($read['error'] !== '') return $read;
	$unmark = array_keys(array_filter($read['props'], 'zfsmSwitchBackMarked'));
	sort($unmark, SORT_STRING);
	$why = zfsmSwitchBackPairWhy($zdataset, $aside, $unmark, $read['props'], $away);
	if ($why !== '') return array('error' => $why);
	foreach (array_merge(array($zdataset), $unmark) as $name) {
		if (zfsmUnderAny($name, array($aside))) return array('error' => $name.' is inside '.$aside.', which Make Permanent destroys: rename '.$name.' out of it first');
	}
	return $unmark;
}

// Of $held, snapshots in $aside with a hold: each hold of a copy's stopped run (ZFSM_KEEP_HOLD), array(snapshot, tag), to release, as that run can't carry
// on once its snapshot is gone; 'error' when they can't be read, or another hold is on one: zfs destroys no held snapshot.
function zfsmSwitchPermanentHolds($aside, $held) {
	if (!$held) return array();
	$holds = zfsmKeepHolds($held);
	if (is_string($holds)) return array('error' => 'The holds on the snapshots of '.$aside.' could not be read: '.$holds);
	foreach ($holds as list($snapshot, $tag)) {
		if ($tag === ZFSM_HOLD) return array('error' => $snapshot.' is held, and Make Permanent destroys it: release its hold in Snapshots Admin first');
		if (strpos($tag, ZFSM_KEEP_HOLD) !== 0) return array('error' => $snapshot.' has another tool\'s hold, '.$tag.', and Make Permanent destroys it: release that hold first');
	}
	return $holds;
}

?>
