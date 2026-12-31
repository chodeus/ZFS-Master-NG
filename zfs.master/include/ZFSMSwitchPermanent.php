<?php
// Make Permanent's plan, review and run, on a switch's aside (ZFSMSwitch.php); the aside and mark helpers are Switch Back's (ZFSMSwitchBack.php).

// Of $aside: 'dataset' and 'snapshot' as zfsmSwitchBackPlan's; 'datasets', the aside and each below it, and 'snapshots', theirs, which it destroys;
// 'reclaim', the bytes that frees (null unread); 'unmark' (zfsmSwitchPermanentUnmark); 'release' (zfsmSwitchPermanentHolds); 'marks', 'copies' and
// 'by_hand' (zfsmSwitchPermanentMarks); zfsmSwitchUse's; 'token'. 'error' when it can't.
function zfsmSwitchPermanentPlan($aside) {
	$found = zfsmSwitchPermanentFound($aside);
	if ($found['error'] !== '') return $found;
	list($zdataset, $snapshot, $away) = array($found['dataset'], $found['snapshot'], $found['away']);
	$unmark = zfsmSwitchPermanentUnmark($zdataset, $aside, $away);
	if (isset($unmark['error'])) return $unmark;
	$use = zfsmSwitchUse(array($aside), 'Make Permanent');
	if (isset($use['error'])) return $use;
	$snapshots = zfsmPreviewSnapshots($aside);
	if ($snapshots['error'] !== '') return $snapshots;
	$why = zfsmPreviewClonedWhy($snapshots);
	if ($why !== '') return array('error' => $why);
	$release = zfsmSwitchPermanentHolds($aside, $snapshots['held']);
	if (isset($release['error'])) return $release;
	$marks = zfsmSwitchPermanentMarks($zdataset, $aside, $away);
	if (isset($marks['error'])) return $marks;
	$datasets = array_keys($away);
	sort($datasets, SORT_STRING);
	$pairs = function($pair) { return implode("\t", $pair); };
	// zfsmImpactToken sorts these: a tab, in no name, keeps a copy that moves between the two lists from hashing the same.
	$by_hand = array_map(function($where) { return "\t".$where; }, $marks['by_hand']);
	$others = array_merge(array($snapshot), $unmark, array_map($pairs, $release), array_map($pairs, $marks['marks']), $marks['copies'], $by_hand);
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'aside' => $aside, 'datasets' => $datasets, 'snapshots' => $snapshots['names'],
		'reclaim' => zfsmDatasetUsed($aside), 'unmark' => $unmark, 'release' => $release, 'marks' => $marks['marks'], 'copies' => $marks['copies'],
		'by_hand' => $marks['by_hand']) + $use + array('token' => zfsmImpactToken($aside, 'permanent', array_merge($datasets, $snapshots['names']), $others));
}

// What Make Permanent's review shows of zfsmSwitchPermanentPlan: all but the switch marks it drops, the holds it releases and the copies' marks it makes.
function zfsmSwitchPermanentReview($aside) {
	return zfsmSwitchShown(zfsmSwitchPermanentPlan($aside), array('unmark', 'release', 'marks'));
}

// Of $aside: 'dataset', the one switched, 'snapshot', its origin, and 'away', the zfsmPreviewProps of $aside; 'error' when unread or no aside to make permanent.
function zfsmSwitchPermanentFound($aside) {
	$away = zfsmPreviewProps($aside, 'origin,'.ZFSM_SWITCH_MARK);
	if ($away['error'] !== '') return $away;
	$why = zfsmSwitchBackAwayWhy($aside, $away['props'][$aside], 'Make Permanent');
	if ($why !== '') return array('error' => $why);
	$snapshot = $away['props'][$aside]['origin'][0];
	return array('error' => '', 'dataset' => explode('@', $snapshot, 2)[0], 'snapshot' => $snapshot, 'away' => $away['props']);
}

// Make Permanent: zfsmSwitchPermanentSteps, as zfsmSwitchReviewed runs them with $token and $stop; then the schedules of $aside go, as Destroy's do.
function zfsmSwitchPermanentRun($aside, $token, $stop = '') {
	$found = zfsmSwitchPermanentFound($aside);
	if ($found['error'] !== '') return zfsmFailure($aside, 'Nothing was made permanent: '.$found['error']);
	$words = array('what' => 'Make Permanent', 'undone' => 'Nothing was made permanent', 'would' => 'Make Permanent would do');
	return zfsmSwitchReviewed($aside, array($found['dataset'], $aside), function() use ($aside) { return zfsmSwitchPermanentPlan($aside); }, $token, $stop, $words, function($plan) use ($aside) {
		// Only once the aside is gone: a failed answer keeps them (zfsmScheduleOwnFollow).
		return zfsmScheduleOwnFollow(zfsmSwitchPermanentSteps($plan), $aside, '');
	});
}

// $plan's holds released, its copies' marks made, its switch marks dropped deepest first, then its aside destroyed deepest first (zfsmPreviewRemove).
// A destroy has no undo, so the first step that fails stops the rest, named; Make Permanent again plans what is left. The answer, as zfsmFailure's.
function zfsmSwitchPermanentSteps($plan) {
	$again = '. Make Permanent again finishes it';
	foreach ($plan['release'] as list($snapshot, $tag)) {
		$result = runProcess('zfs', array('release', $tag, $snapshot));
		if (($result['code'] ?? 1) !== 0) return zfsmFailure($snapshot, zfsmCommandError($result, 'zfs release failed').$again);
	}
	foreach ($plan['marks'] as list($snapshot, $mark)) {
		$result = runProcess('zfs', array('bookmark', $snapshot, $mark));
		if (($result['code'] ?? 1) !== 0) return zfsmFailure(strstr($mark, '#', true), zfsmCommandError($result, 'zfs bookmark failed').$again);
	}
	$unmark = $plan['unmark'];
	rsort($unmark, SORT_STRING);
	foreach ($unmark as $name) {
		$result = runProcess('zfs', array('inherit', ZFSM_SWITCH_MARK, $name));
		if (($result['code'] ?? 1) !== 0) return zfsmFailure($name, zfsmCommandError($result, 'zfs inherit failed').$again);
	}
	$stopped = zfsmPreviewRemoveWhy($plan['aside'], array_merge($plan['datasets'], $plan['snapshots']), $again, 'not destroyed');
	return $stopped ?? array('succeeded' => array($plan['aside'] => 'Made the switch to '.$plan['snapshot'].' permanent: '.$plan['aside'].' is destroyed, '
		.'and with it what '.$plan['dataset'].' held before the switch.'), 'failed' => array());
}

// Each marked switched ('to' set on itself) in $zdataset's tree, less another switch's (zfsmSwitchBackTheirs); 'error' when unread, when a part of $aside
// ($away: its zfsmPreviewProps) is a clone of one marked elsewhere (zfsmSwitchBackPairWhy), or when $zdataset or one marked is inside the aside.
function zfsmSwitchPermanentUnmark($zdataset, $aside, $away) {
	$read = zfsmPreviewProps($zdataset, ZFSM_SWITCH_MARK);
	if ($read['error'] !== '') return $read;
	$marked = array_keys(array_filter($read['props'], 'zfsmSwitchBackMarked'));
	$why = zfsmSwitchBackPairWhy($zdataset, $aside, $marked, $read['props'], $away);
	if ($why !== '') return array('error' => $why);
	$theirs = zfsmSwitchBackTheirs($zdataset, $aside, $marked, $away);
	if (isset($theirs['error'])) return $theirs;
	$inside = array_keys(array_filter($away, 'zfsmSwitchBackMarked'));
	if (zfsmUnderAny($zdataset, array($aside))) array_unshift($inside, $zdataset);
	if ($inside) return array('error' => $inside[0].' is inside '.$aside.', which Make Permanent destroys: rename '.$inside[0].' out of it first');
	$unmark = array_values(array_diff($marked, $theirs));
	sort($unmark, SORT_STRING);
	return $unmark;
}

// Per copy a zfsm_ bookmark, or an earlier Make Permanent's (zfsmReplicaMarkKey), of a part of $aside ($away, zfsmPreviewProps with origin) names,
// at the part's pair under $zdataset: 'marks', each array(its origin, zfsmReplicaRollName) not there yet; where each copy is, 'by_hand' when on a
// trusted server (zfsmSwitchPermanentByHand), else 'copies'. 'error': unread.
function zfsmSwitchPermanentMarks($zdataset, $aside, $away) {
	$listed = runProcess('zfs', array('list', '-H', '-o', 'name,guid', '-t', 'bookmark', '-r', $aside, $zdataset));
	$why = zfsmListUnread($listed, function($line) { return zfsmListNumberLine($line, 'zfsmValidBookmarkName'); });
	if ($why !== '') return array('error' => 'The bookmarks of '.$aside.' and '.$zdataset.' could not be read: '.$why);
	$names = array_map(function($line) { return explode("\t", $line, 2)[0]; }, zfsmLines($listed['output']));
	$marks = array();
	$copies = array('copies' => array(), 'by_hand' => array());
	foreach ($names as $name) {
		$part = strstr($name, '#', true);
		$origin = $away[$part]['origin'][0] ?? '-';
		$pair = explode('@', $origin, 2)[0];
		$key = zfsmReplicaMarkKey($name);
		$copy = $key === null ? null : zfsmReplicaMarkTarget($key);
		if ($copy === null || $pair !== $zdataset.substr($part, strlen($aside))) continue;
		$copies[zfsmSwitchPermanentByHand($copy) ? 'by_hand' : 'copies'][] = zfsmReplicaTargetWhere($copy, $copy['dest']);
		$mark = zfsmReplicaRollName($pair, $key);
		if (!in_array($mark, $names, true)) $marks[$mark] = array($origin, $mark);
	}
	$tidy = function($where) {
		$where = array_values(array_unique($where));
		sort($where, SORT_STRING);
		return $where;
	};
	return array('marks' => array_values($marks), 'copies' => $tidy($copies['copies']), 'by_hand' => $tidy($copies['by_hand']));
}

// Whether $copy (zfsmReplicaMarkTarget) is on a trusted server, which rolls back nothing it is sent (zfsmReplicaRollThere); a list that can't be
// read, or names no such server, tells nothing.
function zfsmSwitchPermanentByHand($copy) {
	if ($copy['server'] === '') return false;
	$remote = zfsmReplicaRemoteNamed($copy['server']);
	return is_array($remote) && !zfsmReplicaIsHost($remote);
}

// Of $held, snapshots in $aside with a hold: each hold of a copy's stopped run (ZFSM_KEEP_HOLD), array(snapshot, tag), to release, as that run can't carry
// on once its snapshot is gone; 'error' when they can't be read, or another hold is on one: zfs destroys no held snapshot.
function zfsmSwitchPermanentHolds($aside, $held) {
	if (!$held) return array();
	$holds = zfsmKeepHolds($held);
	if (is_string($holds)) return array('error' => 'The holds on the snapshots of '.$aside.' could not be read: '.$holds);
	foreach ($holds as list($snapshot, $tag)) {
		if ($tag === ZFSM_HOLD) return array('error' => $snapshot.' is held, and Make Permanent destroys it: release its hold in Snapshots Admin first');
		if (strpos($tag, ZFSM_KEEP_HOLD) !== 0) return array('error' => $snapshot.' has a hold of another tool, '.$tag.', and Make Permanent destroys it: release that hold first');
	}
	return $holds;
}

?>
