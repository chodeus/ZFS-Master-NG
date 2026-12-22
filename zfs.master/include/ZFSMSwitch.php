<?php
// Switch to a snapshot (zfs-promote(8) Example 1): its plan, review, run and mark. Runs skip the aside, where what a switched dataset held goes
// (zfsmScheduleSkipReasons), and hold the switched datasets' ZFS copies (zfsmSwitchCopyWaits); Promote refuses an aside.

// 'away' on the aside, 'to' on each dataset switched; those below each inherit it.
define('ZFSM_SWITCH_MARK', 'zfs.master:switch');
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
	$others = array_merge(array($aside['name']), array_map(function($child) use ($across) { return $child.': '.$across[$child]; }, array_keys($across)));
	return array('error' => '', 'dataset' => $zdataset, 'aside' => $aside['name'], 'switched' => $switched, 'across' => $across, 'props' => $carried['props'],
		'mounted' => zfsmSwitchMounted($tree['rows']), 'key' => $key, 'token' => zfsmImpactToken($snapshot, 'switch', $switched, $others));
}

// Why $what can't unmount $zdataset and each below it: who uses it (zfsmDatasetUsers); '' when nobody does.
function zfsmSwitchUsersWhy($zdataset, $what) {
	$users = zfsmDatasetUsers($zdataset);
	return $users ? $zdataset.' is in use, and '.$what.' unmounts it and each below it. Using it now: '.implode('; ', array_slice($users, 0, 10)).'. Stop them first' : '';
}

// Of $rows (ZFSM_SWITCH_TREE's), the names of those ZFS mounts: legacy ones are mount(8)'s; a volume's mounted is -.
function zfsmSwitchMounted($rows) {
	return array_keys(array_filter($rows, function($row) { return $row[5] === 'yes' && $row[7] !== 'legacy'; }));
}

// What the switch's review shows of zfsmSwitchPlan: all but the properties it carries and what is mounted.
function zfsmSwitchReview($snapshot, $now) {
	return array_diff_key(zfsmSwitchPlan($snapshot, $now), array('props' => true, 'mounted' => true));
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
		$input = $plan['key'] === 'prompt' ? (is_string($passphrase) ? $passphrase : '')."\n" : null;
		$why = zfsmSwitchKeyCheck($plan, $input);
		if ($why !== '') return zfsmFailure($snapshot, 'Nothing was switched: '.$why);
		$why = zfsmSwitchSteps($snapshot, $plan, $input);
		if ($why !== '') return zfsmFailure($snapshot, $why);
		// Its path only where it is mounted: one that was not (canmount off, or noauto) is not mounted aside either.
		$where = zfsmPreviewUnmounted(array($plan['aside'])) === array(array(), '') ? ', at '.zfsmPreviewMountpoint($plan['aside']) : '';
		return array('succeeded' => array($snapshot => 'Switched to '.$snapshot.'. What '.$plan['dataset'].' held until now is in '.$plan['aside'].$where
			.'. Scheduled ZFS copies of each dataset switched wait until it is switched back.'), 'failed' => array());
	} finally {
		array_map('zfsmJobUnlock', $held[0]);
	}
}

// Takes $plan's datasets back to $snapshot: zfsmSwitchStepList's steps, then each mounted again. $input: the passphrase load-key reads, or null.
// '' when all went, else zfsmSwitchUndo's why.
function zfsmSwitchSteps($snapshot, $plan, $input) {
	$done = array();
	foreach (zfsmSwitchStepList($snapshot, $plan, $input) as $step) {
		$why = zfsmSwitchStep($step, $done);
		if ($why !== '') return zfsmSwitchUndo($done, zfsmBusyExplained($why, $plan['dataset']), $plan);
	}
	// The aside's too, where the answer says it is: zfs set may not have mounted it (OpenZFS 2.1, canmount noauto), and from 2.2 exits 0 when that fails.
	$asides = array_map(function($child) use ($plan) { return zfsmSwitchMoved($plan, $child); }, array_values(array_intersect($plan['switched'], $plan['mounted'])));
	$why = zfsmSwitchMount(array_merge($plan['mounted'], $asides));
	return $why === '' ? '' : zfsmSwitchUndo($done, $why, $plan);
}

// The steps of zfs-promote(8) Example 1 for $plan: unmounted, set aside under ZFSM_PREVIEW_ROOT, cloned back, promoted, its key loaded again, those across moved back.
// Each a zfs command, its undo, whether the undo goes first (for one that can half happen), and what zfs reads (zfsmSwitchStep).
function zfsmSwitchStepList($snapshot, $plan, $input) {
	$name = explode('@', $snapshot, 2)[1];
	$zdataset = $plan['dataset'];
	$moved = function($child) use ($plan) { return zfsmSwitchMoved($plan, $child); };
	$down = $plan['mounted'];
	rsort($down, SORT_STRING);
	$steps = array_map(function($child) { return array(array('unmount', $child), null); }, $down);
	foreach ($plan['switched'] as $child) {
		$own = $plan['props'][$child]['mountpoint'] ?? null;
		if ($child !== $zdataset && $own === null) continue;
		// From OpenZFS 2.2 zfs set mounts it there, canmount on (libzfs_changelist.c changelist_postfix); 2.1 only one mounted or shared. set -u is 2.2's.
		$steps[] = array(array('set', 'mountpoint='.zfsmPreviewMountpoint($moved($child)), $child), $own === null ? array('inherit', 'mountpoint', $child) : array('set', 'mountpoint='.$own, $child), true);
	}
	$steps[] = array(array('rename', '-u', $zdataset, $plan['aside']), array('rename', '-u', $plan['aside'], $zdataset));
	$steps[] = array(array('set', ZFSM_SWITCH_MARK.'=away', $plan['aside']), array('inherit', ZFSM_SWITCH_MARK, $plan['aside']));
	foreach ($plan['switched'] as $child) {
		$props = array();
		foreach ($plan['props'][$child] as $property => $value) array_push($props, '-o', $property.'='.$value);
		$steps[] = array(array_merge(array('clone'), $props, array('-o', ZFSM_SWITCH_MARK.'=to', $moved($child).'@'.$name, $child)), array('destroy', $child), true);
	}
	foreach ($plan['switched'] as $child) $steps[] = array(array('promote', $child), array('promote', $moved($child)));
	// Promote leaves the new encryption root's key unloaded (dsl_crypt.c dsl_dataset_promote_crypt_sync); those moved across mount with it.
	if ($plan['key'] !== '') $steps[] = array(array('load-key', $zdataset), null, false, $input);
	// No -u: zfs moves its mount, if it has one, to its path here.
	foreach (zfsmSwitchMovers(array_keys($plan['across']), $plan['switched']) as $child) $steps[] = array(array('rename', $moved($child), $child), array('rename', $child, $moved($child)), true);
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

// Runs $step's zfs command, with its input; its undo goes on $done once it ran, or before when zfs can make the change and still exit 1 as its mount failed
// (clone before OpenZFS 2.4, zfs_do_clone; set and rename before 2.2, libzfs_changelist.c changelist_postfix). '' or why not.
function zfsmSwitchStep($step, &$done) {
	$first = $step[2] ?? false;
	if ($first) $done[] = $step[1];
	$result = runProcess('zfs', $step[0], $step[3] ?? null);
	if (($result['code'] ?? 1) !== 0) return zfsmCommandError($result, 'zfs '.$step[0][0].' failed');
	if (!$first && $step[1] !== null) $done[] = $step[1];
	return '';
}

// $why, once each undo of $done ran, newest first, and those $plan had mounted are mounted again. The first undo that fails stops the rest,
// and is named; one whose dataset a step never made (a clone, a move across) is done.
function zfsmSwitchUndo($done, $why, $plan) {
	$why = rtrim($why, '.');
	foreach (array_reverse($done) as $undo) {
		$result = runProcess('zfs', $undo);
		if (($result['code'] ?? 1) === 0 || zfsmDatasetMissingSaid($result['output'] ?? '')) continue;
		$at = $undo[0] === 'rename' ? $undo[count($undo) - 2] : end($undo);
		return $why.'. Undoing it stopped at '.$at.' (zfs '.$undo[0].': '.zfsmCommandError($result, 'failed').'), and what the switch did before that is not undone';
	}
	// zfs leaves the folder of a mountpoint it set: left, the next aside's name would move on to -2.
	@rmdir(zfsmPreviewMountpoint($plan['aside']));
	$left = zfsmSwitchMount($plan['mounted']);
	return $why.'. Nothing was switched'.($left !== '' ? ', but '.$left : '');
}

// Mounts each of $names (parents first) that is not mounted: '' when then each is, else why not.
function zfsmSwitchMount($names) {
	list($unmounted, $why) = zfsmPreviewUnmounted($names);
	$said = $left = array();
	if ($why === '') {
		foreach ($unmounted as $name) {
			$result = runProcess('zfs', array('mount', $name));
			if (($result['code'] ?? 1) !== 0) $said[$name] = zfsmCommandError($result, 'zfs mount failed');
		}
		list($left, $why) = zfsmPreviewUnmounted($unmounted);
	}
	if ($why !== '') return 'whether each is mounted could not be read: '.$why;
	return $left ? $left[0].' could not be mounted'.(isset($said[$left[0]]) ? ': '.$said[$left[0]] : '') : '';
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

// Why the key of $plan's dataset, an encryption root, could not be loaded again after the promote (zfsmSwitchSteps), as load-key -n checks it
// with $input before any change; '' when it can, or when it is no encryption root.
function zfsmSwitchKeyCheck($plan, $input) {
	if ($plan['key'] === '') return '';
	if ($input === "\n") return $plan['dataset'].' is an encryption root, and a switch must load its key again: enter its passphrase';
	$check = runProcess('zfs', array('load-key', '-n', $plan['dataset']), $input);
	if (($check['code'] ?? 1) === 0) return '';
	// Its count of keys checked, a line of its own, says nothing more.
	$check['output'] = implode("\n", preg_grep('/^\d+ \/ \d+ key\(s\) successfully verified$/', zfsmLines($check['output'] ?? ''), PREG_GREP_INVERT));
	return zfsmCommandError($check, 'zfs load-key failed');
}

// Why a switch already holds $zdataset or one below it, of $rows (ZFSM_SWITCH_TREE's); '' when none.
function zfsmSwitchMarkWhy($zdataset, $rows) {
	foreach ($rows as $name => $row) {
		if ($row[4] === '-') continue;
		return ($name === $zdataset ? $zdataset : $name.', below '.$zdataset.',').' is part of a switch to an older snapshot: Switch back first';
	}
	return '';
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

// Why $zdataset, with $tree (it and each below it), can't be renamed $to: a name in it would not fit ZFS's 255, as a rename checks its
// snapshots' too (dsl_dir.c dsl_valid_rename), or its snapshots can't be read; '' when it can.
function zfsmSwitchFits($zdataset, $tree, $to) {
	$read = runProcess('zfs', array_merge(ZFSM_SCHEDULE_SNAPSHOTS, array('-r', $zdataset)));
	$why = zfsmListUnread($read, 'zfsmValidSnapshotName');
	if ($why !== '') return 'The snapshots of '.$zdataset.' could not be read: '.$why;
	$longest = max(array_map('strlen', array_merge($tree, zfsmLines($read['output'] ?? ''))));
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
	return array($held ? $zdataset.' is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back' : '', null);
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

// Of $waiting, copies whose parent's copy is missing, those below one of $switched (zfsmSwitchHeld): that copy is made once it is switched back.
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
	return $zdataset.' is a clone of '.$origin['value'].', and '.$from.' is part of a switch to an older snapshot: promoting it would move snapshots the switch needs into it. Switch back first';
}

?>
