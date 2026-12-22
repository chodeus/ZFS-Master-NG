<?php
// Switch back: ends a switch to an older snapshot (ZFSMSwitch.php). The dataset switched gets back what its aside holds; what the switched
// datasets hold now is kept as a snapshot preview (ZFSMPreview.php). Its plan and review.

// Of $aside: 'dataset', the one switched, and 'snapshot', what it was switched to (the aside's origin); 'preview' (zfsmPreviewFree); zfsmSwitchBackSets';
// 'mounted' (both trees), 'key' and 'token' as zfsmSwitchPlan's. 'error' when it can't, or when anything uses either, as it unmounts them all.
function zfsmSwitchBackPlan($aside) {
	$away = zfsmPreviewProps($aside, 'origin,mountpoint,'.ZFSM_SWITCH_MARK);
	if ($away['error'] !== '') return $away;
	$why = zfsmSwitchBackAwayWhy($aside, $away['props'][$aside]);
	if ($why !== '') return array('error' => $why);
	$snapshot = $away['props'][$aside]['origin'][0];
	$zdataset = explode('@', $snapshot, 2)[0];
	$now = zfsmPreviewProps($zdataset, 'origin,mountpoint,'.ZFSM_SWITCH_MARK);
	if ($now['error'] !== '') return $now;
	if (($now['props'][$zdataset][ZFSM_SWITCH_MARK] ?? null) !== array('to', 'local')) return array('error' => zfsmSwitchBackNoneWhy($aside));
	$rows = array();
	foreach (array($zdataset, $aside) as $top) {
		$tree = zfsmSwitchRows($top);
		if (isset($tree['error'])) return $tree;
		$rows += $tree['rows'];
	}
	if ($rows[$zdataset][1] === 'unavailable') return array('error' => $zdataset.' is locked. Unlock it first');
	$sets = zfsmSwitchBackSets($snapshot, $aside, $now['props'], $away['props']);
	$why = zfsmSwitchBackClashWhy($zdataset, $aside, $sets['across'], $away['props']);
	if ($why !== '') return array('error' => $why);
	$free = zfsmPreviewFree($snapshot);
	if (isset($free['error'])) return $free;
	$why = zfsmSwitchFits($zdataset, array_keys($now['props']), $free['clone']);
	if ($why !== '') return array('error' => $why);
	$key = '';
	if ($rows[$zdataset][6] === $zdataset) {
		$location = zfsmPreviewMarkOf($zdataset, 'keylocation');
		if ($location['error'] !== '') return $location;
		$key = $location['value'] === 'prompt' ? 'prompt' : 'location';
	}
	foreach (array($zdataset, $aside) as $top) {
		$why = zfsmSwitchUsersWhy($top, 'Switch back');
		if ($why !== '') return array('error' => $why);
	}
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'aside' => $aside, 'preview' => $free['clone']) + $sets
		+ array('mounted' => zfsmSwitchMounted($rows), 'key' => $key, 'token' => zfsmImpactToken($aside, 'switchback', $sets['switched'], array_merge(array($snapshot, $free['clone']), $sets['across'])));
}

// Why one of $across can't move back into $zdataset: a dataset made in $aside (zfsmPreviewProps' $away) holds its place there; '' when none does.
function zfsmSwitchBackClashWhy($zdataset, $aside, $across, $away) {
	foreach ($across as $child) {
		$moved = zfsmSwitchMoved(array('dataset' => $zdataset, 'aside' => $aside), $child);
		if (isset($away[$moved])) return $child.' and '.$moved.' would both be named '.$child.' once switched back: rename or remove one of them first';
	}
	return '';
}

// What the switch back's review shows of zfsmSwitchBackPlan: all but the mountpoints it sets and what is mounted.
function zfsmSwitchBackReview($aside) {
	return array_diff_key(zfsmSwitchBackPlan($aside), array('mountpoints' => true, 'mounted' => true));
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

// Of a switch to $snapshot, with $now and $away the zfsmPreviewProps of the dataset and $aside: 'switched', each whose place in the aside holds a
// clone of it (parents first); 'across', each right below one switched that is not; 'mountpoints', each switched one's set on itself, array(now, aside's), else null.
function zfsmSwitchBackSets($snapshot, $aside, $now, $away) {
	list($zdataset, $name) = explode('@', $snapshot, 2);
	$own = function($prop) { return ($prop['mountpoint'][1] ?? '') === 'local' ? $prop['mountpoint'][0] : null; };
	$mountpoints = array();
	foreach ($away as $moved => $prop) {
		$child = $zdataset.substr($moved, strlen($aside));
		if (($prop['origin'][0] ?? '') === $child.'@'.$name) $mountpoints[$child] = array($own($now[$child] ?? array()), $own($prop));
	}
	ksort($mountpoints, SORT_STRING);
	$across = zfsmSwitchMovers(array_keys($now), array_keys($mountpoints));
	sort($across, SORT_STRING);
	return array('switched' => array_keys($mountpoints), 'across' => $across, 'mountpoints' => $mountpoints);
}

?>
