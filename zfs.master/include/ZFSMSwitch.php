<?php
// Switch to a snapshot (zfs-promote(8) Example 1): its plan, review, run and mark. Runs skip the aside, where what a switched dataset held goes
// (zfsmScheduleSkipReasons), and hold the switched datasets' ZFS copies (zfsmSwitchCopyWaits); Promote refuses an aside, Destroy it and a switched one.

// 'away' on the aside, 'to' on each dataset switched; those below each inherit it.
define('ZFSM_SWITCH_MARK', 'zfs.master:switch');
// The end of a refusal that either end of a switch lifts: Switch Back, or Make Permanent on the aside; only Switch Back when Make Permanent
// would destroy what was asked for, or refuses.
define('ZFSM_SWITCH_END_FIRST', 'Switch Back or Make Permanent first');
define('ZFSM_SWITCH_BACK_FIRST', 'Switch back first');
// Mountpoint last, as it may hold a tab.
define('ZFSM_SWITCH_TREE', array('list', '-H', '-r', '-t', 'filesystem,volume', '-o', 'name,type,keystatus,readonly,'.ZFSM_PREVIEW_MARK.','.ZFSM_SWITCH_MARK.',mounted,encryptionroot,mountpoint'));

// A switch to $snapshot on $now's day: 'dataset', 'aside', 'switched' (parents first), 'across' (with why), 'props' (zfsmSwitchCarried), 'mounted'
// (those ZFS mounts, parents first), 'key' ('' when it is no encryption root, else 'prompt' when zfs asks for its key, or 'location'), 'token';
// 'error' when it can't, or when anything uses it (zfsmDatasetUsers), as the switch unmounts it all.
function zfsmSwitchPlan($snapshot, $now) {
	if (!zfsmValidSnapshotName($snapshot)) return array('error' => 'Invalid snapshot name');
	list($zdataset, $name) = explode('@', $snapshot, 2);
	if (strpos($zdataset, '/') === false) return array('error' => $zdataset.' is a pool\'s own dataset, which can\'t be moved aside');
	$tree = zfsmSwitchTree($zdataset);
	if (isset($tree['error'])) return $tree;
	$types = array_map(function($row) { return array($row[0], $row[1], $row[7]); }, $tree['rows']);
	$have = zfsmPreviewHave($zdataset, $name, $types);
	if ($have['error'] !== '') return $have;
	if (!isset($have['have'][$snapshot])) return array('error' => $snapshot.' is gone');
	$aside = zfsmSwitchAside($zdataset, array_keys($types), $now);
	if (isset($aside['error'])) return $aside;
	list($clones, $across) = zfsmPreviewChildren($snapshot, $aside['name'], $types, $have['have'], function($child) use ($tree) { return zfsmSwitchChildWhy($child, $tree['rows'][$child]); });
	$switched = array_map(function($pair) { return explode('@', $pair[0], 2)[0]; }, $clones);
	$carried = zfsmSwitchCarried($zdataset, $switched);
	if (isset($carried['error'])) return $carried;
	$key = $tree['rows'][$zdataset][6] !== $zdataset ? '' : ($carried['keylocation'] === 'prompt' ? 'prompt' : 'location');
	$why = zfsmSwitchUsersWhy($zdataset, 'a switch');
	if ($why !== '') return array('error' => $why);
	$keyed = $key === '' ? array('keyed' => array(), 'sharing' => array()) : zfsmSwitchKeyed($zdataset, array($zdataset), 'a switch');
	if (isset($keyed['error'])) return $keyed;
	$others = array_merge(array($aside['name']), array_map(function($child) use ($across) { return $child.': '.$across[$child]; }, array_keys($across)), $keyed['sharing']);
	return array('error' => '', 'dataset' => $zdataset, 'aside' => $aside['name'], 'switched' => $switched, 'across' => $across, 'props' => $carried['props'],
		'mounted' => zfsmSwitchMounted($tree['rows']), 'key' => $key) + $keyed + array('token' => zfsmImpactToken($snapshot, 'switch', $switched, $others));
}

// Of $root's key, which $what unloads: 'keyed', each filesystem in the trees of $tops using it; 'sharing', each mounted elsewhere using it or below one of
// those, parents first. 'error' when unread, one elsewhere is in use (zfsmSwitchUsersWhy), or one using it, or elsewhere below one, is mounted legacy.
function zfsmSwitchKeyed($root, $tops, $what) {
	$rows = zfsmKeyRows($root);
	if (is_string($rows)) return array('error' => 'Which datasets use the key of '.$root.' could not be read: '.$rows);
	$keyed = $sharing = array();
	foreach ($rows as $name => $row) {
		$uses = $row['root'] === $root;
		$mine = zfsmUnderAny($name, $tops);
		if ($mine && $uses) $keyed[] = $name;
		$above = $mine ? array() : array_values(array_filter($sharing, function($user) use ($name) { return zfsmUnderAny($name, array($user)); }));
		if ($row['mounted'] !== 'yes' || (!$uses && !$above)) continue;
		$legacy = $row['mountpoint'] === 'legacy';
		if ($legacy && $uses) return array('error' => $name.' uses the key of '.$root.', which '.$what.' unloads, and is mounted with a legacy mountpoint, which zfs can\'t unmount: unmount it first');
		if ($legacy) return array('error' => $name.', below '.$above[0].', is mounted with a legacy mountpoint, which zfs can\'t unmount, and '.$above[0].' uses the key of '.$root.', which '.$what.' unloads: unmount it first');
		if (!$mine) $sharing[] = $name;
	}
	foreach ($sharing as $name) {
		$why = zfsmSwitchUsersWhy($name, $what);
		if ($why !== '') return array('error' => $name.' uses the key of '.$root.', which '.$what.' unloads. '.$why);
	}
	return array('keyed' => $keyed, 'sharing' => $sharing);
}

// Why $what can't unmount $zdataset and each below it: who uses it (zfsmDatasetUsers), but its volumes, which move in use; '' when nobody does.
function zfsmSwitchUsersWhy($zdataset, $what) {
	$users = zfsmDatasetUsers($zdataset, '/proc', 3, false);
	return $users ? $zdataset.' is in use, and '.$what.' unmounts it and each below it. Using it now: '.implode('; ', array_slice($users, 0, 10)).'. Stop them first' : '';
}

// Of $rows (ZFSM_SWITCH_TREE's), the names of those ZFS mounts: legacy ones are mount(8)'s; a volume's mounted is -.
function zfsmSwitchMounted($rows) {
	return array_keys(array_filter($rows, function($row) { return $row[5] === 'yes' && $row[7] !== 'legacy'; }));
}

// What the switch's review shows of zfsmSwitchPlan: all but the properties it carries, what is mounted and what in it uses its key.
function zfsmSwitchReview($snapshot, $now) {
	return array_diff_key(zfsmSwitchPlan($snapshot, $now), array('props' => true, 'mounted' => true, 'keyed' => true));
}

// Switch: zfsmSwitchPlan's steps (zfsmSwitchSteps) under zfsmScheduleCopiesHold's replication locks, while $token is still the review's;
// $passphrase loads the key of a dataset that is an encryption root again, when zfs asks for one.
function zfsmSwitchRun($snapshot, $token, $now, $passphrase = '') {
	if (!zfsmValidSnapshotName($snapshot)) return zfsmFailure($snapshot, 'Invalid snapshot name');
	$held = zfsmScheduleCopiesHold(explode('@', $snapshot, 2)[0]);
	if (is_string($held)) return zfsmFailure($snapshot, 'Nothing was switched: '.$held);
	try {
		$plan = zfsmSwitchPlan($snapshot, $now);
		if ($plan['error'] !== '') return zfsmFailure($snapshot, 'Nothing was switched: '.$plan['error']);
		if (!is_string($token) || !hash_equals($plan['token'], $token)) return zfsmFailure($snapshot, 'What this would switch has changed since you reviewed it. Nothing was switched; please review it again.');
		list($input, $why) = zfsmSwitchKeyCheck($plan, $passphrase, 'a switch must load its key again');
		if ($why !== '') return zfsmFailure($snapshot, 'Nothing was switched: '.$why);
		$said = array();
		$why = zfsmSwitchSteps(zfsmSwitchStepList($snapshot, $plan, $input), zfsmSwitchAfter($plan),
			array('folders' => array(zfsmPreviewMountpoint($plan['aside'])), 'mounted' => array_merge($plan['mounted'], $plan['sharing']), 'back' => ''), $said);
		if ($why !== '') return zfsmFailure($snapshot, $why);
		// Its path only where it is mounted: one that was not (canmount off, or noauto) is not mounted aside either.
		$where = zfsmPreviewUnmounted(array($plan['aside'])) === array(array(), '') ? ', at '.zfsmPreviewMountpoint($plan['aside']) : '';
		return array('succeeded' => array($snapshot => 'Switched to '.$snapshot.'. What '.$plan['dataset'].' held until now is in '.$plan['aside'].$where
			.'. Scheduled ZFS copies of each dataset switched wait until it is switched back or made permanent.'), 'failed' => array()) + ($said ? array('said' => array($snapshot => implode(' ', $said))) : array());
	} finally {
		array_map('zfsmJobUnlock', $held[0]);
	}
}

// What a switch mounts once its steps ran: each $plan had mounted, and the aside of each switched one, where the answer says it is: zfs set may not
// have mounted it (OpenZFS 2.1, canmount noauto), and from 2.2 exits 0 when that fails; and each mounted elsewhere that its key's unload unmounted.
function zfsmSwitchAfter($plan) {
	return array_merge($plan['mounted'], array_map(function($child) use ($plan) { return zfsmSwitchMoved($plan, $child); }, array_values(array_intersect($plan['switched'], $plan['mounted']))), $plan['sharing']);
}

// zfs-promote(8) Example 1's steps for $plan, each keyed as zfsmSwitchStep and zfsmSwitchSteps read it: unmounted, set aside, cloned back, those across
// moved back, its key unloaded, promoted, loaded again.
function zfsmSwitchStepList($snapshot, $plan, $input) {
	$name = explode('@', $snapshot, 2)[1];
	$zdataset = $plan['dataset'];
	$moved = function($child) use ($plan) { return zfsmSwitchMoved($plan, $child); };
	$down = $plan['mounted'];
	rsort($down, SORT_STRING);
	$steps = array_map(function($child) { return array('run' => array('unmount', $child)); }, $down);
	foreach ($plan['switched'] as $child) {
		$own = $plan['props'][$child]['mountpoint'] ?? null;
		// One whose mountpoint is none keeps it, aside too: set, zfs would mount what was never mounted (cl_waslegacy), on OpenZFS 2.1 before the aside.
		if (($child !== $zdataset && $own === null) || $own === 'none') continue;
		// From OpenZFS 2.2 zfs set mounts it there, canmount on (libzfs_changelist.c changelist_postfix); 2.1 only one mounted or shared. set -u is 2.2's.
		$steps[] = array('run' => array('set', 'mountpoint='.zfsmPreviewMountpoint($moved($child)), $child),
			'undo' => $own === null ? array('inherit', 'mountpoint', $child) : array('set', 'mountpoint='.$own, $child), 'undo_first' => true);
	}
	$steps[] = array('run' => array('rename', '-u', $zdataset, $plan['aside']), 'undo' => array('rename', '-u', $plan['aside'], $zdataset));
	$steps[] = array('run' => array('set', ZFSM_SWITCH_MARK.'=away', $plan['aside']), 'undo' => array('inherit', ZFSM_SWITCH_MARK, $plan['aside']));
	foreach ($plan['switched'] as $child) {
		$props = array();
		foreach ($plan['props'][$child] as $property => $value) array_push($props, '-o', $property.'='.$value);
		$steps[] = array('run' => array_merge(array('clone'), $props, array('-o', ZFSM_SWITCH_MARK.'=to', $moved($child).'@'.$name, $child)), 'undo' => array('destroy', $child), 'undo_first' => true);
	}
	// No -u: zfs moves its mount, if it has one, to its path here. Before the key's unload, which removes the device nodes of volumes below the
	// aside that a rename only renames (dsl_crypt.c spa_keystore_unload_wkey); promote re-roots them all the same.
	foreach (zfsmSwitchMovers(array_keys($plan['across']), $plan['switched']) as $child) {
		$steps[] = array('run' => array('rename', $moved($child), $child), 'undo' => array('rename', $child, $moved($child)), 'undo_first' => true);
	}
	// Promote keeps the aside's key loaded under its own dir (dsl_crypt.c spa_keystore), where a promote back by hand would find it: unloaded while the aside is
	// the root, each using it unmounted first; after the clones, as before OpenZFS 2.4 zfs clone exits 1 when its mount fails (zfs_do_clone).
	if ($plan['key'] !== '') {
		$using = array_merge($plan['switched'], array_map(function($child) use ($plan, $moved) { return isset($plan['across'][$child]) ? $child : $moved($child); }, $plan['keyed']), $plan['sharing']);
		$steps = array_merge($steps, zfsmSwitchUnloadSteps($plan['aside'], $using, $input, 'what it holds'));
	}
	foreach ($plan['switched'] as $child) $steps[] = array('run' => array('promote', $child), 'undo' => array('promote', $moved($child)));
	// Promote leaves the new encryption root's key unloaded (dsl_crypt.c dsl_dataset_promote_crypt_sync).
	if ($plan['key'] !== '') $steps[] = array('run' => array('load-key', $zdataset), 'input' => $input);
	return $steps;
}

// Of $names, those a move across renames: each right below one of $switched and not one of them; those below one move with it.
function zfsmSwitchMovers($names, $switched) {
	return array_values(array_filter($names, function($child) use ($switched) {
		return !in_array($child, $switched, true) && in_array(substr($child, 0, (int)strrpos($child, '/')), $switched, true);
	}));
}

// Where $child, $plan's dataset or one below it, is once set aside.
function zfsmSwitchMoved($plan, $child) {
	return $plan['aside'].substr($child, strlen($plan['dataset']));
}

// zfsmSwitchRows of $zdataset; 'error' when it can't be read or switched.
function zfsmSwitchTree($zdataset) {
	$tree = zfsmSwitchRows($zdataset);
	if (isset($tree['error'])) return $tree;
	$why = zfsmSwitchTopWhy($zdataset, $tree['rows'][$zdataset]) ?: zfsmSwitchMarkWhy($zdataset, $tree['rows']);
	return $why !== '' ? array('error' => $why) : $tree;
}

// 'rows': $zdataset and each below it, parents first, as ZFSM_SWITCH_TREE lists them; 'error' when they can't all be read.
function zfsmSwitchRows($zdataset) {
	$read = runProcess('zfs', array_merge(ZFSM_SWITCH_TREE, array($zdataset)));
	$listed = zfsmPreviewListed($read, 9);
	if ($listed['why'] !== '' || !isset($listed['rows'][$zdataset])) return array('error' => zfsmPreviewUnread($zdataset, $read, $listed['why']));
	$rows = $listed['rows'];
	ksort($rows, SORT_STRING);
	return array('rows' => $rows);
}

// Why a switch can't take $zdataset, listed as $row (ZFSM_SWITCH_TREE's); '' when it can.
function zfsmSwitchTopWhy($zdataset, $row) {
	if ($row[0] !== 'filesystem') return $zdataset.' is a volume; Rollback takes a volume back';
	if ($row[1] === 'unavailable') return zfsmLockedWhy($zdataset);
	if ($row[2] === 'on') return $zdataset.' is Read Only, as each copy is, and only a writable dataset can be switched';
	if ($row[3] !== '-') return $zdataset.' is a snapshot preview, or inside one: Keep as Dataset first';
	if ($row[7] === 'legacy' || $row[7] === 'none') return 'The mountpoint of '.$zdataset.' is '.$row[7].', and only a dataset ZFS mounts can be switched';
	return '';
}

// Why $child, listed as $row (ZFSM_SWITCH_TREE's), moves across as it is, besides Preview's reasons (zfsmPreviewLeftWhy); '' when it is switched.
// One that is its own encryption root keeps its key so: switched, it would need its own passphrase too.
function zfsmSwitchChildWhy($child, $row) {
	if ($row[2] === 'on') return 'Read Only';
	if ($row[3] !== '-') return 'a snapshot preview';
	return $row[6] === $child ? 'an encryption root' : '';
}

// What zfs load-key reads after the promote (zfsmSwitchSteps), which moves the key of $plan's dataset: $passphrase when zfs asks for it, else null; and
// why that could not load it, as load-key -n checks it before any change, '' when it can or it is no encryption root. $need: why the passphrase is asked.
function zfsmSwitchKeyCheck($plan, $passphrase, $need) {
	if ($plan['key'] === '') return array(null, '');
	$input = $plan['key'] === 'prompt' ? (is_string($passphrase) ? $passphrase : '')."\n" : null;
	if ($input === "\n") return array($input, $plan['dataset'].' is an encryption root, and '.$need.': enter its passphrase');
	$check = runProcess('zfs', array('load-key', '-n', $plan['dataset']), $input);
	if (($check['code'] ?? 1) === 0) return array($input, '');
	// Its count of keys checked, a line of its own, says nothing more.
	$check['output'] = implode("\n", preg_grep('/^\d+ \/ \d+ key\(s\) successfully verified$/', zfsmLines($check['output'] ?? ''), PREG_GREP_INVERT));
	return array($input, zfsmCommandError($check, 'zfs load-key failed'));
}

// Why a switch already holds $zdataset or one below it, of $rows (ZFSM_SWITCH_TREE's); '' when none.
function zfsmSwitchMarkWhy($zdataset, $rows) {
	foreach ($rows as $name => $row) {
		if ($row[4] === '-') continue;
		// An aside, or inside one, is what Make Permanent destroys; one below $zdataset it takes away.
		return zfsmSwitchPartWhy($name, $zdataset, $name === $zdataset && $row[4] === 'away' ? ZFSM_SWITCH_BACK_FIRST : ZFSM_SWITCH_END_FIRST);
	}
	return '';
}

// Why $name, $zdataset or one below it, holds up what was asked of $zdataset: a switch needs it, until $end. ZFSM_DIAG_SWITCH knows these words.
function zfsmSwitchPartWhy($name, $zdataset, $end = ZFSM_SWITCH_END_FIRST) {
	return ($name === $zdataset ? $zdataset : $name.', below '.$zdataset.',').' is part of a switch to an older snapshot: '.$end;
}

// 'name': where what $zdataset (and $tree, it and each below it) holds now moves, beside it and named for $now's day (zfsmPreviewFirstFree);
// 'error' when none is free, or it does not fit (zfsmSwitchFits).
function zfsmSwitchAside($zdataset, $tree, $now) {
	$taken = zfsmPreviewTaken(substr($zdataset, 0, strrpos($zdataset, '/')));
	if (isset($taken['error'])) return $taken;
	$base = $zdataset.'-switched-'.date('Y-m-d', $now);
	$aside = zfsmPreviewFirstFree($base, $taken['names']);
	if ($aside === null) return array('error' => 'Every name from '.$base.' to -'.ZFSM_PREVIEW_TRIES.' is taken');
	$why = zfsmSwitchFits($zdataset, $tree, $aside);
	return $why === '' ? array('name' => $aside) : array('error' => $why);
}

// Why $zdataset, with those of $tree in it, can't be renamed $to: a name in it would not fit ZFS's 255, as a rename checks its snapshots' too
// (dsl_dir.c dsl_valid_rename), or its snapshots can't be read; '' when it can. Those under one of $apart, moved out first, don't count.
function zfsmSwitchFits($zdataset, $tree, $to, $apart = array()) {
	$read = runProcess('zfs', array_merge(ZFSM_SCHEDULE_SNAPSHOTS, array('-r', $zdataset)));
	$why = zfsmListUnread($read, 'zfsmValidSnapshotName');
	if ($why !== '') return 'The snapshots of '.$zdataset.' could not be read: '.$why;
	$moved = array_filter(array_merge($tree, zfsmLines($read['output'] ?? '')), function($name) use ($zdataset, $apart) {
		$dataset = explode('@', $name, 2)[0];
		return zfsmUnderAny($dataset, array($zdataset)) && !zfsmUnderAny($dataset, $apart);
	});
	$longest = max(array_map('strlen', $moved));
	if ($longest - strlen($zdataset) + strlen($to) <= 255) return '';
	return 'What '.$zdataset.' holds now would move to '.$to.', and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows';
}

// 'props': each of $switched (in $zdataset) by name, its local and received properties (zfs get -p), which a clone does not get from its
// origin (zfs_ioctl.c zfs_ioc_clone); 'keylocation', $zdataset's, which only an encryption root sets. 'error' when they can't be read.
function zfsmSwitchCarried($zdataset, $switched) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-r', '-s', 'local,received', '-t', 'filesystem', '-o', 'name,property,value', 'all', $zdataset));
	$valid = function($line) {
		$parts = explode("\t", $line, 3);
		return count($parts) === 3 && zfsmValidDatasetName($parts[0]);
	};
	$why = zfsmListUnread($read, $valid);
	if ($why !== '') return array('error' => 'The properties of '.$zdataset.' could not be read: '.$why);
	$props = array_fill_keys($switched, array());
	$location = '';
	foreach (array_filter(zfsmLines($read['output'] ?? ''), $valid) as $line) {
		list($name, $property, $value) = explode("\t", $line, 3);
		// Promote hands it to the clone (dsl_crypt.c dsl_dataset_promote_crypt_sync).
		if ($property === 'keylocation') $location = $name === $zdataset ? $value : $location;
		elseif (isset($props[$name])) $props[$name][$property] = $value;
	}
	return array('props' => $props, 'keylocation' => $location);
}

// Why the ZFS copy a schedule makes of $zdataset, listed as $row (zfsmScheduleListed), waits (zfsmSwitchHeld), and whether that is a problem;
// array('', null) when it can go.
function zfsmSwitchCopyWaits($zdataset, $row) {
	list($held, $unread, $why) = zfsmSwitchHeld(array($zdataset), array($zdataset => $row));
	if ($unread) return array('whether '.$zdataset.' is part of a switch to an older snapshot could not be read: '.$why, true);
	return array($held ? $zdataset.' is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back or made permanent' : '', null);
}

// Of $datasets, listed as $rows (zfsmScheduleListed), those a switch holds: each with 'to' set on itself, as zfs gives its source (one below
// only inherits it, and copies on). array(held, those not read, why not).
function zfsmSwitchHeld($datasets, $rows) {
	$marked = array_values(array_filter($datasets, function($zdataset) use ($rows) { return ($rows[$zdataset][4] ?? '-') === 'to'; }));
	if (!$marked) return array(array(), array(), '');
	$read = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zfs', array_merge(array('get', '-H', '-o', 'name,source', ZFSM_SWITCH_MARK), $marked));
	$sources = zfsmPreviewListed($read, 2);
	$held = $unread = array();
	foreach ($marked as $zdataset) {
		$source = $sources['rows'][$zdataset][0] ?? null;
		if ($source === 'local') $held[] = $zdataset;
		elseif ($source === null) $unread[] = $zdataset;
	}
	return array($held, $unread, $sources['why']);
}

// Of $waiting, copies whose parent's copy is missing, those below one of $switched (zfsmSwitchHeld): that copy is made once it is switched back or made permanent.
function zfsmSwitchWaitsWith($waiting, $switched) {
	return array_values(array_filter($waiting, function($zdataset) use ($switched) { return zfsmUnderAny($zdataset, $switched); }));
}

// Why $zdataset can't be promoted: it is the aside of a switch, or inside one, whose older snapshots the switched dataset holds, or a clone of a
// snapshot of either or of a switched one, whose snapshots up to it promote would move; '' when it can.
function zfsmSwitchPromoteWhy($zdataset) {
	$mark = zfsmPreviewMarkOf($zdataset, ZFSM_SWITCH_MARK);
	if ($mark['error'] !== '') return $mark['error'];
	if ($mark['value'] === 'away') return $zdataset.' is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched';
	$origin = zfsmPreviewMarkOf($zdataset, 'origin');
	if ($origin['error'] !== '' || !zfsmValidSnapshotName($origin['value'])) return $origin['error'];
	$from = explode('@', $origin['value'], 2)[0];
	$held = zfsmPreviewMarkOf($from, ZFSM_SWITCH_MARK);
	if ($held['error'] !== '') return $held['error'];
	if ($held['value'] !== 'away' && array($held['value'], $held['source']) !== array('to', 'local')) return '';
	// Make Permanent refuses while a clone of the aside's snapshot is there (zfsmPreviewClonedWhy).
	$end = $held['value'] === 'away' ? ZFSM_SWITCH_BACK_FIRST : ZFSM_SWITCH_END_FIRST;
	return $zdataset.' is a clone of '.$origin['value'].', and '.$from.' is part of a switch to an older snapshot: promoting it would move snapshots the switch needs into it. '.$end;
}

// Why Destroy can't take $zdataset: it or one below it is switched ('to' set on itself), or an aside or inside one, which Switch back needs;
// '' when none is. One that only inherits 'to' (moved across, or made while switched) can go.
function zfsmSwitchDestroyWhy($zdataset) {
	$read = zfsmPreviewProps($zdataset, ZFSM_SWITCH_MARK);
	if ($read['error'] !== '') return $read['error'];
	foreach ($read['props'] as $name => $prop) {
		if (($prop[ZFSM_SWITCH_MARK][0] ?? '-') !== 'away' && !zfsmSwitchBackMarked($prop)) continue;
		return zfsmSwitchPartWhy($name, $zdataset);
	}
	return '';
}

?>
