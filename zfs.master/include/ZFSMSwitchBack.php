<?php
// Switch back: ends a switch to an older snapshot (ZFSMSwitch.php). The dataset switched gets back what its aside holds; what the switched
// datasets hold now is kept as a snapshot preview (ZFSMPreview.php). Its plan and review.

// Of $aside: 'dataset', the one switched, and 'snapshot', what it was switched to (the aside's origin); 'preview' (zfsmPreviewFree); zfsmSwitchBackSets';
// 'mounted' (both trees), 'key' and 'token' as zfsmSwitchPlan's. 'error' when it can't, or when anything uses either, as it unmounts them all.
function zfsmSwitchBackPlan($aside) {
	$found = zfsmSwitchBackFound($aside);
	if ($found['error'] !== '') return $found;
	list($zdataset, $snapshot, $now, $away) = array($found['dataset'], $found['snapshot'], $found['now'], $found['away']);
	$rows = array();
	foreach (array($zdataset, $aside) as $top) {
		$tree = zfsmSwitchRows($top);
		if (isset($tree['error'])) return $tree;
		$rows += $tree['rows'];
	}
	if ($rows[$zdataset][1] === 'unavailable') return array('error' => zfsmLockedWhy($zdataset));
	$sets = zfsmSwitchBackSets($zdataset, $aside, $now, $away);
	$why = zfsmSwitchBackPairWhy($zdataset, $aside, $sets['switched'], $now, $away);
	if ($why !== '') return array('error' => $why);
	$why = zfsmSwitchBackClashWhy($zdataset, $aside, $sets['across'], $away);
	if ($why !== '') return array('error' => $why);
	$free = zfsmPreviewFree($snapshot);
	if (isset($free['error'])) return $free;
	$why = zfsmSwitchFits($zdataset, array_keys($now), $free['clone']);
	if ($why !== '') return array('error' => $why);
	$key = zfsmSwitchBackKey($zdataset, $rows[$zdataset]);
	if ($key['error'] !== '') return $key;
	foreach (array($zdataset, $aside) as $top) {
		$why = zfsmSwitchUsersWhy($top, 'Switch back');
		if ($why !== '') return array('error' => $why);
	}
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'aside' => $aside, 'preview' => $free['clone']) + $sets
		+ array('mounted' => zfsmSwitchMounted($rows), 'key' => $key['key'], 'token' => zfsmImpactToken($aside, 'switchback', $sets['switched'], array_merge(array($snapshot, $free['clone']), $sets['across'])));
}

// What the switch back's review shows of zfsmSwitchBackPlan: all but what only the run uses, the mountpoints it sets, the marks it drops and what is mounted.
function zfsmSwitchBackReview($aside) {
	return array_diff_key(zfsmSwitchBackPlan($aside), array('mountpoints' => true, 'unmark' => true, 'mounted' => true));
}

// Of $aside: 'dataset', 'snapshot' (zfsmSwitchBackPlan's), and 'now' and 'away', the zfsmPreviewProps of the dataset and of $aside; else 'error'.
function zfsmSwitchBackFound($aside) {
	$away = zfsmPreviewProps($aside, 'origin,mountpoint,'.ZFSM_SWITCH_MARK);
	if ($away['error'] !== '') return $away;
	$why = zfsmSwitchBackAwayWhy($aside, $away['props'][$aside]);
	if ($why !== '') return array('error' => $why);
	$snapshot = $away['props'][$aside]['origin'][0];
	$zdataset = explode('@', $snapshot, 2)[0];
	$why = zfsmSwitchBackNestedWhy($zdataset, $aside);
	if ($why !== '') return array('error' => $why);
	$now = zfsmPreviewProps($zdataset, 'origin,mountpoint,'.ZFSM_SWITCH_MARK);
	if ($now['error'] !== '') return $now;
	if (!zfsmSwitchBackMarked($now['props'][$zdataset])) return array('error' => zfsmSwitchBackNoneWhy($aside));
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'now' => $now['props'], 'away' => $away['props']);
}

// Why $aside, with $prop (zfsmPreviewProps'), is no aside a switch back can end; '' when it is.
function zfsmSwitchBackAwayWhy($aside, $prop) {
	list($mark, $source) = $prop[ZFSM_SWITCH_MARK] ?? array('-', '-');
	if ($mark === 'away' && strpos($source, 'inherited from ') === 0) {
		$top = substr($source, strlen('inherited from '));
		return $aside.' is inside '.$top.', set aside by a switch to an older snapshot: Switch back on '.$top;
	}
	if (array($mark, $source) !== array('away', 'local')) return $aside.' is not set aside by a switch to an older snapshot';
	return zfsmValidSnapshotName($prop['origin'][0] ?? '-') ? '' : zfsmSwitchBackNoneWhy($aside);
}

// Why $aside has nothing to switch back: the switch that set it aside did not finish.
function zfsmSwitchBackNoneWhy($aside) {
	return $aside.' is set aside, but no dataset was switched in its place, so there is nothing to switch back';
}

// Why $zdataset and its $aside can't swap names: one is inside the other; '' when neither is.
function zfsmSwitchBackNestedWhy($zdataset, $aside) {
	foreach (array(array($aside, $zdataset), array($zdataset, $aside)) as list($inner, $outer)) {
		if (zfsmUnderAny($inner, array($outer))) return $inner.' is inside '.$outer.', and Switch back renames both: rename '.$inner.' out of it first';
	}
	return '';
}

// Whether a dataset's $prop (zfsmPreviewProps') has the switch's mark 'to' set on itself: a switch switched it.
function zfsmSwitchBackMarked($prop) {
	return ($prop[ZFSM_SWITCH_MARK] ?? null) === array('to', 'local');
}

// Of the switch of $zdataset, with $now and $away the zfsmPreviewProps of it and of $aside: 'switched', each marked (zfsmSwitchBackMarked) whose
// place in the aside holds a clone of it, parents first; 'across', each right below one switched that is not; 'unmark', each marked that is not switched,
// its part of the aside gone from it; 'mountpoints', each switched one's set on itself, array(now, aside's), else null.
function zfsmSwitchBackSets($zdataset, $aside, $now, $away) {
	$own = function($prop) { return ($prop['mountpoint'][1] ?? '') === 'local' ? $prop['mountpoint'][0] : null; };
	$mountpoints = array();
	foreach ($away as $moved => $prop) {
		$child = $zdataset.substr($moved, strlen($aside));
		if (zfsmSwitchBackOrigin($prop) === $child && zfsmSwitchBackMarked($now[$child] ?? array())) $mountpoints[$child] = array($own($now[$child]), $own($prop));
	}
	ksort($mountpoints, SORT_STRING);
	$switched = array_keys($mountpoints);
	$across = zfsmSwitchMovers(array_keys($now), $switched);
	sort($across, SORT_STRING);
	$unmark = array_values(array_diff(array_keys(array_filter($now, 'zfsmSwitchBackMarked')), $switched));
	sort($unmark, SORT_STRING);
	return array('switched' => $switched, 'across' => $across, 'unmark' => $unmark, 'mountpoints' => $mountpoints);
}

// The dataset a dataset's $prop (zfsmPreviewProps') is a clone of, as zfs names it now; '-' when it is none.
function zfsmSwitchBackOrigin($prop) {
	return explode('@', $prop['origin'][0] ?? '-', 2)[0];
}

// Why a part of $aside is a clone of a marked one (in $now, else read) not among $switched: their places no longer match, as a rename of either
// while switched leaves them; '' when no part is.
function zfsmSwitchBackPairWhy($zdataset, $aside, $switched, $now, $away) {
	foreach ($away as $moved => $prop) {
		$origin = zfsmSwitchBackOrigin($prop);
		if ($origin === '-' || in_array($origin, $switched, true)) continue;
		$theirs = $now[$origin] ?? zfsmSwitchBackMarkOf($origin);
		if (isset($theirs['error'])) return $theirs['error'];
		if (!zfsmSwitchBackMarked($theirs)) continue;
		$or = isset($now[$origin]) ? ', or '.$moved.' to '.$aside.substr($origin, strlen($zdataset)) : '';
		return 'What '.$origin.' held before its switch is in '.$moved.', and their names no longer match: rename '.$origin.' to '.$zdataset.substr($moved, strlen($aside)).$or.' first';
	}
	return '';
}

// $zdataset's switch mark, as zfsmPreviewProps gives it; else 'error'.
function zfsmSwitchBackMarkOf($zdataset) {
	$read = zfsmPreviewMarkOf($zdataset, ZFSM_SWITCH_MARK);
	return $read['error'] !== '' ? $read : array(ZFSM_SWITCH_MARK => array($read['value'], $read['source']));
}

// Why one of $across can't move back into $zdataset: a dataset made in $aside (zfsmPreviewProps' $away) holds its place there; '' when none does.
function zfsmSwitchBackClashWhy($zdataset, $aside, $across, $away) {
	foreach ($across as $child) {
		$moved = zfsmSwitchMoved(array('dataset' => $zdataset, 'aside' => $aside), $child);
		if (isset($away[$moved])) return $child.' and '.$moved.' would both be named '.$child.' once switched back: rename one of them first';
	}
	return '';
}

// How zfs gets $zdataset's key, listed as $row (ZFSM_SWITCH_TREE's): 'key' as zfsmSwitchPlan's; else 'error'.
function zfsmSwitchBackKey($zdataset, $row) {
	if ($row[6] !== $zdataset) return array('error' => '', 'key' => '');
	$location = zfsmPreviewMarkOf($zdataset, 'keylocation');
	if ($location['error'] !== '') return $location;
	return array('error' => '', 'key' => $location['value'] === 'prompt' ? 'prompt' : 'location');
}

?>
