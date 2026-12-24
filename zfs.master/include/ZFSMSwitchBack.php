<?php
// Switch back: ends a switch to an older snapshot (ZFSMSwitch.php). The dataset switched gets back what its aside holds; what the switched
// datasets hold now is kept as a snapshot preview (ZFSMPreview.php). Its plan, review and run.

// Of $aside: 'dataset', the one switched, 'snapshot', its origin, 'preview' (zfsmPreviewFree), zfsmSwitchBackSets' less another switch's marks
// (zfsmSwitchBackTheirs), 'mounted' and zfsmSwitchKeyed's of both trees, 'key' and 'token' as zfsmSwitchPlan's; 'error' when it can't or either is in use.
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
	$theirs = zfsmSwitchBackTheirs($zdataset, $aside, $sets['unmark'], $away);
	if (isset($theirs['error'])) return $theirs;
	$sets['unmark'] = array_values(array_diff($sets['unmark'], $theirs));
	$why = zfsmSwitchBackClashWhy($zdataset, $aside, $sets['across'], $away);
	if ($why !== '') return array('error' => $why);
	$free = zfsmPreviewFree($snapshot);
	if (isset($free['error'])) return $free;
	$why = zfsmSwitchFits($zdataset, array_keys($now), $free['clone'], $sets['across']) ?: zfsmSwitchFits($aside, array_keys($away), $zdataset);
	// Those across move into the aside first (zfsmSwitchBackStepList).
	foreach ($sets['across'] as $child) $why = $why ?: zfsmSwitchFits($child, array_keys($now), zfsmSwitchMoved(array('dataset' => $zdataset, 'aside' => $aside), $child));
	if ($why !== '') return array('error' => $why);
	$key = zfsmSwitchBackKey($zdataset, $rows[$zdataset]);
	if ($key['error'] !== '') return $key;
	foreach (array($zdataset, $aside) as $top) {
		$why = zfsmSwitchUsersWhy($top, 'Switch back');
		if ($why !== '') return array('error' => $why);
	}
	$keyed = $key['key'] === '' ? array('keyed' => array(), 'sharing' => array()) : zfsmSwitchKeyed($zdataset, array($zdataset, $aside), 'Switch back');
	if (isset($keyed['error'])) return $keyed;
	$others = array_merge(array($snapshot, $free['clone']), $sets['across'], $keyed['sharing']);
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'aside' => $aside, 'preview' => $free['clone']) + $sets
		+ array('mounted' => zfsmSwitchMounted($rows), 'key' => $key['key']) + $keyed + array('token' => zfsmImpactToken($aside, 'switchback', $sets['switched'], $others));
}

// What the switch back's review shows of zfsmSwitchBackPlan: all but what only the run uses, the mountpoints it sets, the marks it drops, what is mounted
// and what in it uses the dataset's key.
function zfsmSwitchBackReview($aside) {
	return array_diff_key(zfsmSwitchBackPlan($aside), array('mountpoints' => true, 'unmark' => true, 'mounted' => true, 'keyed' => true));
}

// Switch back: zfsmSwitchBackPlan's steps (zfsmSwitchBackStepList) under zfsmScheduleCopiesHold's replication locks of the dataset and $aside,
// while $token is still the review's; the preview marked as made at $now. $passphrase as zfsmSwitchRun's, for $aside's key once it is the root again.
function zfsmSwitchBackRun($aside, $token, $now, $passphrase = '') {
	if (!zfsmValidDatasetName($aside)) return zfsmFailure($aside, 'Invalid dataset name');
	$found = zfsmSwitchBackFound($aside);
	if ($found['error'] !== '') return zfsmFailure($aside, 'Nothing was switched back: '.$found['error']);
	$held = array();
	try {
		$why = zfsmSwitchBackHold(array($found['dataset'], $aside), $held);
		if ($why !== '') return zfsmFailure($aside, 'Nothing was switched back: '.$why);
		$plan = zfsmSwitchBackPlan($aside);
		if ($plan['error'] !== '') return zfsmFailure($aside, 'Nothing was switched back: '.$plan['error']);
		if (!is_string($token) || !hash_equals($plan['token'], $token)) return zfsmFailure($aside, 'What this would switch back has changed since you reviewed it. Nothing was switched back; please review it again.');
		list($input, $why) = zfsmSwitchKeyCheck($plan, $passphrase, 'Switch back may have to load its key again');
		if ($why !== '') return zfsmFailure($aside, 'Nothing was switched back: '.$why);
		$mount = array_merge(array_map(function($name) use ($plan) { return zfsmSwitchBackNamed($plan, $name); }, $plan['mounted']), $plan['sharing']);
		sort($mount, SORT_STRING);
		$said = array();
		$why = zfsmSwitchSteps(zfsmSwitchBackStepList($plan, $now, $input), $mount,
			array('folders' => array(zfsmPreviewMountpoint($plan['preview'])), 'mounted' => array_merge($plan['mounted'], $plan['sharing']), 'back' => ' back'), $said);
		if ($why !== '') return zfsmFailure($aside, $why);
		zfsmSwitchBackTidy($plan, $mount);
		$where = zfsmPreviewUnmounted(array($plan['preview'])) === array(array(), '') ? ', at '.zfsmPreviewMountpoint($plan['preview']) : '';
		return array('succeeded' => array($aside => 'Switched '.$plan['dataset'].' back. What it held until now is in '.$plan['preview'].$where
			.', a snapshot preview: Keep as Dataset or Discard Preview on Main.'), 'failed' => array()) + ($said ? array('said' => array($aside => implode(' ', $said))) : array());
	} finally {
		array_map('zfsmJobUnlock', $held);
	}
}

// The steps of a switch back of $plan, as zfsmSwitchStepList's: unmounted, those across moved into the aside, the dataset's key unloaded, the aside's parts
// promoted back, its key loaded ($input) unless it is, those switched made the preview (marked at $now), the aside named the dataset, mountpoints back, marks dropped.
function zfsmSwitchBackStepList($plan, $now, $input) {
	list($zdataset, $aside, $preview) = array($plan['dataset'], $plan['aside'], $plan['preview']);
	$previewed = function($child) use ($plan) { return zfsmSwitchBackPreviewed($plan, $child); };
	$down = $plan['mounted'];
	rsort($down, SORT_STRING);
	$steps = array_map(function($name) { return array('run' => array('unmount', $name)); }, $down);
	// No -u, as zfsmSwitchStepList moves them. Into the aside before the key's unload, which removes the device nodes of volumes below the dataset.
	foreach ($plan['across'] as $child) {
		$steps[] = array('run' => array('rename', $child, zfsmSwitchMoved($plan, $child)), 'undo' => array('rename', zfsmSwitchMoved($plan, $child), $child), 'undo_first' => true);
	}
	// Left loaded under the dataset's dir, which becomes the preview, its key would open that at a promote by hand: unloaded while the dataset is the root.
	if ($plan['key'] !== '') {
		$using = array_merge(array_map(function($name) use ($plan) { return zfsmUnderAny($name, $plan['across']) ? zfsmSwitchMoved($plan, $name) : $name; }, $plan['keyed']), $plan['sharing']);
		$unload = zfsmSwitchUnloadSteps($zdataset, $using, $input, 'what it held until now');
		// Loaded again last in an undo, once those across are back below it: load-key makes their volumes' device nodes, which an undo's unload of the aside's key removes.
		$unload[count($unload) - 1]['undo_last'] = true;
		$steps = array_merge($steps, $unload);
	}
	foreach ($plan['switched'] as $child) $steps[] = array('run' => array('promote', zfsmSwitchMoved($plan, $child)), 'undo' => array('promote', $child));
	// The root again (dsl_crypt.c dsl_dataset_promote_crypt_sync), the aside has its key loaded only when the switch could not unload it (an open volume).
	if ($plan['key'] !== '') $steps[] = array('run' => array('load-key', $aside), 'input' => $input, 'skip' => array('keystatus', 'available'),
		'undo' => array('unload-key', $aside), 'undo_left' => zfsmSwitchKeyLeft($aside, 'what it holds'));
	// Set while it has the dataset's name, as zfsmSwitchStepList sets the aside's: one with its own mountpoint takes the preview's below it, but one
	// with none or legacy keeps it: inherited, zfs would mount it (cl_waslegacy), on OpenZFS 2.1 before the preview, which would hide it.
	$kept = array();
	foreach ($plan['mountpoints'] as $child => list($own)) {
		$undo = $own === null ? array('inherit', 'mountpoint', $child) : array('set', 'mountpoint='.$own, $child);
		if ($child === $zdataset) $steps[] = array('run' => array('set', 'mountpoint='.zfsmPreviewMountpoint($preview), $child), 'undo' => $undo, 'undo_first' => true);
		elseif (in_array($own, array('none', 'legacy'), true)) $kept[] = $child;
		// Below one kept so, inherit would give it none or legacy: its path below the preview is set.
		elseif ($own !== null) $steps[] = array('run' => zfsmUnderAny($child, $kept) ? array('set', 'mountpoint='.zfsmPreviewMountpoint(zfsmSwitchBackPreviewed($plan, $child)), $child)
			: array('inherit', 'mountpoint', $child), 'undo' => $undo, 'undo_first' => true);
	}
	$steps[] = array('run' => array('rename', '-u', $zdataset, $preview), 'undo' => array('rename', '-u', $preview, $zdataset));
	foreach ($plan['switched'] as $child) {
		$steps[] = array('run' => array('set', ZFSM_PREVIEW_MARK.'='.$now, $previewed($child)), 'undo' => array('inherit', ZFSM_PREVIEW_MARK, $previewed($child)));
		$steps[] = array('run' => array('inherit', ZFSM_SWITCH_MARK, $previewed($child)), 'undo' => array('set', ZFSM_SWITCH_MARK.'=to', $previewed($child)));
	}
	$steps[] = array('run' => array('rename', '-u', $aside, $zdataset), 'undo' => array('rename', '-u', $zdataset, $aside));
	$steps[] = array('run' => array('inherit', ZFSM_SWITCH_MARK, $zdataset), 'undo' => array('set', ZFSM_SWITCH_MARK.'=away', $zdataset));
	foreach ($plan['mountpoints'] as $child => list($own, $away)) {
		if ($own === $away) continue;
		$steps[] = array('run' => $own === null ? array('inherit', 'mountpoint', $child) : array('set', 'mountpoint='.$own, $child),
			'undo' => $away === null ? array('inherit', 'mountpoint', $child) : array('set', 'mountpoint='.$away, $child), 'undo_first' => true);
	}
	foreach ($plan['unmark'] as $child) $steps[] = array('run' => array('inherit', ZFSM_SWITCH_MARK, $child), 'undo' => array('set', ZFSM_SWITCH_MARK.'=to', $child));
	return $steps;
}

// Where $child, $plan's dataset or one below it, is once that is the preview.
function zfsmSwitchBackPreviewed($plan, $child) {
	return $plan['preview'].substr($child, strlen($plan['dataset']));
}

// What $name, in $plan's dataset or aside, is named once switched back: one switched is in the preview, one in the aside in the dataset.
function zfsmSwitchBackNamed($plan, $name) {
	if (in_array($name, $plan['switched'], true)) return zfsmSwitchBackPreviewed($plan, $name);
	return zfsmUnderAny($name, array($plan['aside'])) ? $plan['dataset'].substr($name, strlen($plan['aside'])) : $name;
}

// Once $plan is switched back, $mount mounted: the folders of the aside's mounts under its path, and the one zfs made in a parent's files there
// for a switched one with its own mountpoint (libzfs_mount.c mkdirp), now the dataset's. rmdir takes only an empty folder that nothing mounts on.
function zfsmSwitchBackTidy($plan, $mount) {
	$root = zfsmPreviewMountpoint($plan['aside']);
	$folders = array();
	foreach ($plan['mountpoints'] as $child => list($own, $away)) {
		if ($away !== zfsmPreviewMountpoint(zfsmSwitchMoved($plan, $child))) continue;
		$folders[] = $away;
		// A parent's folder only once it is mounted: the dataset's parent is in neither tree, and a mounted one's mountpoint is a path.
		$parent = substr($child, 0, strrpos($child, '/'));
		$path = in_array($parent, $mount, true) ? zfsmPreviewMarkOf($parent, 'mountpoint') : array('error' => 'not mounted');
		if ($path['error'] === '') $folders[] = $path['value'].'/'.basename($child);
	}
	rsort($folders, SORT_STRING);
	foreach (array_merge($folders, array($root)) as $folder) @rmdir($folder);
}

// zfsmScheduleCopiesHold's replication locks of each of $tops, onto $held, which the caller lets go; '' or why one could not be had.
function zfsmSwitchBackHold($tops, &$held) {
	foreach ($tops as $top) {
		// One inside another is in that one's tree, whose lock it took: a second flock of that file in this process fails.
		if (zfsmUnderAny($top, array_diff($tops, array($top)))) continue;
		$hold = zfsmScheduleCopiesHold($top);
		if (is_string($hold)) return $hold;
		$held = array_merge($held, array_values($hold[0]));
	}
	return '';
}

// Of $aside: 'dataset', 'snapshot' (zfsmSwitchBackPlan's), and 'now' and 'away', the zfsmPreviewProps of the dataset and of $aside; else 'error'.
function zfsmSwitchBackFound($aside) {
	$read = 'origin,mountpoint,'.ZFSM_SWITCH_MARK;
	$away = zfsmPreviewProps($aside, $read);
	if ($away['error'] !== '') return $away;
	$why = zfsmSwitchBackAwayWhy($aside, $away['props'][$aside]);
	if ($why !== '') return array('error' => $why);
	$snapshot = $away['props'][$aside]['origin'][0];
	$zdataset = explode('@', $snapshot, 2)[0];
	$why = zfsmSwitchBackNestedWhy($zdataset, $aside);
	if ($why !== '') return array('error' => $why);
	$now = zfsmPreviewProps($zdataset, $read);
	if ($now['error'] !== '') return $now;
	if (!zfsmSwitchBackMarked($now['props'][$zdataset])) return array('error' => zfsmSwitchBackNoneWhy($aside));
	return array('error' => '', 'dataset' => $zdataset, 'snapshot' => $snapshot, 'now' => $now['props'], 'away' => $away['props']);
}

// Why $aside, with $prop (zfsmPreviewProps'), is no aside that $what (Switch back, Make Permanent) can end; '' when it is.
function zfsmSwitchBackAwayWhy($aside, $prop, $what = 'Switch back') {
	list($mark, $source) = $prop[ZFSM_SWITCH_MARK] ?? array('-', '-');
	if ($mark === 'away' && strpos($source, 'inherited from ') === 0) {
		$top = substr($source, strlen('inherited from '));
		return $aside.' is inside '.$top.', set aside by a switch to an older snapshot: '.$what.' on '.$top;
	}
	if (array($mark, $source) !== array('away', 'local')) return $aside.' is not set aside by a switch to an older snapshot';
	return zfsmValidSnapshotName($prop['origin'][0] ?? '-') ? '' : zfsmSwitchBackNoneWhy($aside, $what);
}

// Why $what has nothing to end on $aside: the switch that set it aside did not finish.
function zfsmSwitchBackNoneWhy($aside, $what = 'Switch back') {
	return $aside.' is set aside, but no dataset was switched in its place, so there is nothing to '.strtolower($what);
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

// Of $zdataset's switch, $now and $away the zfsmPreviewProps of it and $aside: 'switched', each marked whose place in the aside holds a clone of it, parents first;
// 'across', each right below one switched that is not; 'unmark', the other marked ones; 'mountpoints', of each switched, array(now, aside's), null if not its own.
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
		return 'What '.$origin.' held before its switch is in '.$moved.', and their names no longer match: first rename '.$origin.' to '.$zdataset.substr($moved, strlen($aside)).$or;
	}
	return '';
}

// Of $marked, marked switched in $zdataset's tree, those whose place in $aside ($away: its zfsmPreviewProps) is no clone of them, but another aside or a
// part of one, outside $aside, is: renamed in while both were switched, that switch keeps their marks. 'error' when unread.
function zfsmSwitchBackTheirs($zdataset, $aside, $marked, $away) {
	$theirs = array();
	foreach ($marked as $name) {
		if (zfsmSwitchBackOrigin($away[zfsmSwitchMoved(array('dataset' => $zdataset, 'aside' => $aside), $name)] ?? array()) === $name) continue;
		$snapshots = zfsmPreviewSnapshots($name);
		if ($snapshots['error'] !== '') return $snapshots;
		$own = array_filter($snapshots['clones'], function($snapshot) use ($name) { return strpos($snapshot, $name.'@') === 0; }, ARRAY_FILTER_USE_KEY);
		foreach (array_merge(array(), ...array_values($own)) as $clone) {
			if (zfsmUnderAny($clone, array($aside))) continue;
			$mark = zfsmSwitchBackMarkOf($clone);
			if (isset($mark['error'])) return $mark;
			if ($mark[ZFSM_SWITCH_MARK][0] === 'away') $theirs[$name] = true;
		}
	}
	return array_keys($theirs);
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
