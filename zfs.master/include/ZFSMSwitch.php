<?php
// Switch to a snapshot (zfs-promote(8) Example 1): its plan, review and mark. Runs skip the aside, where what a switched dataset held goes
// (zfsmScheduleSkipReasons), and hold the switched datasets' ZFS copies (zfsmSwitchCopyWaits); Promote refuses an aside.

// 'away' on the aside, 'to' on each dataset switched; those below each inherit it.
define('ZFSM_SWITCH_MARK', 'zfs.master:switch');
// Mountpoint last, as it may hold a tab.
define('ZFSM_SWITCH_TREE', array('list', '-H', '-r', '-t', 'filesystem,volume', '-o', 'name,type,keystatus,readonly,'.ZFSM_PREVIEW_MARK.','.ZFSM_SWITCH_MARK.',mountpoint'));

// A switch to $snapshot on $now's day: 'dataset', 'aside', 'switched' (parents first), 'across' (with why), 'props' (zfsmSwitchCarried), 'token';
// 'error' when it can't, or when anything uses it (zfsmDatasetUsers), as the switch unmounts it all.
function zfsmSwitchPlan($snapshot, $now) {
	if (!zfsmValidSnapshotName($snapshot)) return array('error' => 'Invalid snapshot name');
	list($zdataset, $name) = explode('@', $snapshot, 2);
	if (strpos($zdataset, '/') === false) return array('error' => $zdataset.' is a pool\'s own dataset, which can\'t be moved aside');
	$tree = zfsmSwitchTree($zdataset);
	if (isset($tree['error'])) return $tree;
	$types = array_map(function($row) { return array($row[0], $row[1], $row[5]); }, $tree['rows']);
	$have = zfsmPreviewHave($zdataset, $name, $types);
	if ($have['error'] !== '') return $have;
	if (!isset($have['have'][$snapshot])) return array('error' => $snapshot.' is gone');
	$aside = zfsmSwitchAside($zdataset, array_keys($types), $now);
	if (isset($aside['error'])) return $aside;
	list($clones, $across) = zfsmPreviewChildren($snapshot, $aside['name'], $types, $have['have'], function($child) use ($tree) { return zfsmSwitchChildWhy($tree['rows'][$child]); });
	$switched = array_map(function($pair) { return explode('@', $pair[0], 2)[0]; }, $clones);
	$props = zfsmSwitchCarried($zdataset, $switched);
	if (isset($props['error'])) return $props;
	$users = zfsmDatasetUsers($zdataset);
	if ($users) return array('error' => $zdataset.' is in use, and a switch unmounts it and each below it. Using it now: '.implode('; ', array_slice($users, 0, 10)).'. Stop them first');
	$others = array_merge(array($aside['name']), array_map(function($child) use ($across) { return $child.': '.$across[$child]; }, array_keys($across)));
	return array('error' => '', 'dataset' => $zdataset, 'aside' => $aside['name'], 'switched' => $switched, 'across' => $across, 'props' => $props['props'],
		'token' => zfsmImpactToken($snapshot, 'switch', $switched, $others));
}

// What the switch's review shows of zfsmSwitchPlan: all but the properties it carries.
function zfsmSwitchReview($snapshot, $now) {
	return array_diff_key(zfsmSwitchPlan($snapshot, $now), array('props' => true));
}

// 'rows': $zdataset and each below it, parents first, as ZFSM_SWITCH_TREE lists them; 'error' when it can't be read or switched.
function zfsmSwitchTree($zdataset) {
	$read = runProcess('zfs', array_merge(ZFSM_SWITCH_TREE, array($zdataset)));
	$listed = zfsmPreviewListed($read, 7);
	if ($listed['why'] !== '' || !isset($listed['rows'][$zdataset])) return array('error' => zfsmPreviewUnread($zdataset, $read, $listed['why']));
	$rows = $listed['rows'];
	ksort($rows, SORT_STRING);
	$why = zfsmSwitchTopWhy($zdataset, $rows[$zdataset]) ?: zfsmSwitchMarkWhy($zdataset, $rows);
	return $why !== '' ? array('error' => $why) : array('rows' => $rows);
}

// Why a switch can't take $zdataset, listed as $row (ZFSM_SWITCH_TREE's); '' when it can.
function zfsmSwitchTopWhy($zdataset, $row) {
	if ($row[0] !== 'filesystem') return $zdataset.' is a volume; Rollback takes a volume back';
	if ($row[1] === 'unavailable') return $zdataset.' is locked. Unlock it first';
	if ($row[2] === 'on') return $zdataset.' is Read Only, as each copy is, and only a writable dataset can be switched';
	if ($row[3] !== '-') return $zdataset.' is a snapshot preview, or inside one: Keep as Dataset first';
	if ($row[5] === 'legacy' || $row[5] === 'none') return 'The mountpoint of '.$zdataset.' is '.$row[5].', and only a dataset ZFS mounts can be switched';
	return '';
}

// Why a child listed as $row (ZFSM_SWITCH_TREE's) moves across as it is, besides Preview's reasons (zfsmPreviewLeftWhy); '' when it is switched.
function zfsmSwitchChildWhy($row) {
	if ($row[2] === 'on') return 'Read Only';
	return $row[3] !== '-' ? 'a snapshot preview' : '';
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
// 'error' when none is free, or a name in it would not fit ZFS's 255: a rename checks its snapshots' too (dsl_dir.c dsl_valid_rename).
function zfsmSwitchAside($zdataset, $tree, $now) {
	$taken = zfsmPreviewTaken(substr($zdataset, 0, strrpos($zdataset, '/')));
	if (isset($taken['error'])) return $taken;
	$base = $zdataset.'-switched-'.date('Y-m-d', $now);
	$aside = zfsmPreviewFirstFree($base, $taken['names']);
	if ($aside === null) return array('error' => 'Every name from '.$base.' to -'.ZFSM_PREVIEW_TRIES.' is taken');
	$read = runProcess('zfs', array_merge(ZFSM_SCHEDULE_SNAPSHOTS, array('-r', $zdataset)));
	$why = zfsmListUnread($read, 'zfsmValidSnapshotName');
	if ($why !== '') return array('error' => 'The snapshots of '.$zdataset.' could not be read: '.$why);
	$longest = max(array_map('strlen', array_merge($tree, zfsmLines($read['output'] ?? ''))));
	if ($longest - strlen($zdataset) + strlen($aside) <= 255) return array('name' => $aside);
	return array('error' => 'What '.$zdataset.' holds now would move to '.$aside.', and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows');
}

// 'props': each of $switched (in $zdataset) by name, its local and received properties (zfs get -p), which a clone does not get from its
// origin (zfs_ioctl.c zfs_ioc_clone). 'error' when they can't be read.
function zfsmSwitchCarried($zdataset, $switched) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-r', '-s', 'local,received', '-t', 'filesystem', '-o', 'name,property,value', 'all', $zdataset));
	$valid = function($line) {
		$parts = explode("\t", $line, 3);
		return count($parts) === 3 && zfsmValidDatasetName($parts[0]);
	};
	$why = zfsmListUnread($read, $valid);
	if ($why !== '') return array('error' => 'The properties of '.$zdataset.' could not be read: '.$why);
	$props = array_fill_keys($switched, array());
	foreach (array_filter(zfsmLines($read['output'] ?? ''), $valid) as $line) {
		list($name, $property, $value) = explode("\t", $line, 3);
		// An encryption root's keylocation: only a root takes one, and promote hands it to the clone (dsl_crypt.c dsl_dataset_promote_crypt_sync).
		if (isset($props[$name]) && $property !== 'keylocation') $props[$name][$property] = $value;
	}
	return array('props' => $props);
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
	return array_values(array_filter($waiting, function($zdataset) use ($switched) {
		foreach ($switched as $held) if (strpos($zdataset, $held.'/') === 0) return true;
		return false;
	}));
}

// Why $zdataset can't be promoted: it is the aside of a switch, or inside one, whose older snapshots the switched dataset holds; '' when it can.
function zfsmSwitchPromoteWhy($zdataset) {
	$mark = zfsmPreviewMarkOf($zdataset, ZFSM_SWITCH_MARK);
	if ($mark['error'] !== '') return $mark['error'];
	return $mark['value'] === 'away' ? $zdataset.' is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched' : '';
}

?>
