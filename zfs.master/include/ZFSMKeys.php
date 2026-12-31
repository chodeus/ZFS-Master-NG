<?php
// Lock and Unlock: zfs keeps a key on its encryption root, so each acts on every dataset using that key, clones made elsewhere included, and
// those below them: Lock unmounts them before the key is unloaded; Unlock, once it loads, mounts again those zfs mount -a would (zfsmMountsAtUnlock).

// Each filesystem in $zdataset's pool, or each of $types, as zfs list -r gives them (parent first), by name: name, root (encryptionroot), canmount,
// mounted, key (keystatus), mountpoint (last, as a path can hold a tab); or why they could not be read.
function zfsmKeyRows($zdataset, $types = 'filesystem') {
	$read = runProcess('zfs', array('list', '-H', '-o', 'name,encryptionroot,canmount,mounted,keystatus,mountpoint', '-t', $types, '-r', explode('/', $zdataset, 2)[0]));
	$rows = array();
	foreach (zfsmLines($read['output'] ?? '') as $line) {
		$row = explode("\t", $line, 6);
		if (count($row) !== 6 || !zfsmValidDatasetName($row[0])) return $line;
		$rows[$row[0]] = array_combine(array('name', 'root', 'canmount', 'mounted', 'key', 'mountpoint'), $row);
	}
	return ($read['code'] ?? 1) === 0 ? $rows : zfsmCommandError($read, 'zfs list failed');
}

// Why $verb (lock or unlock) can't act on $zdataset, '' when it can: zfs keeps a key on its encryption root, refuses load-key on any
// other dataset, and passes over it in unload-key -r, saying nothing.
function zfsmKeyRootRefusal($zdataset, $verb, $rows) {
	$root = $rows[$zdataset]['root'] ?? '-';
	if ($root === '-') return "'".$zdataset."' is not encrypted";
	if ($root === $zdataset) return '';
	return "'".$zdataset."' uses the key of '".$root."': ".$verb." '".$root."', which ".$verb."s '".$zdataset."' and every dataset that uses that key";
}

// Of $rows (zfsmKeyRows, parent first), those Lock and Unlock of $zdataset act on: each using its key or the key of one below it, as a
// clone made elsewhere keeps its origin's key, and every one below those, as zfs unmount takes them.
function zfsmKeyUsers($rows, $zdataset) {
	$keys = array($zdataset);
	foreach ($rows as $name => $row) if ($row['root'] === $name && zfsmStartsWith($name, $zdataset.'/')) $keys[] = $name;
	$users = array();
	foreach ($rows as $name => $row) if (in_array($row['root'], $keys, true) || isset($users[dirname($name)])) $users[$name] = $row;
	return $users;
}

// Those of $types Lock of $zdataset acts on (zfsmKeyUsers), or why it can't.
function zfsmLockRows($zdataset, $types = 'filesystem') {
	if (!zfsmDatasetExists($zdataset, 'filesystem')) return 'Dataset does not exist';
	$rows = zfsmKeyRows($zdataset, $types);
	if (is_string($rows)) return 'which datasets use its key could not be read: '.$rows;
	$refusal = zfsmKeyRootRefusal($zdataset, 'lock', $rows);
	return $refusal !== '' ? $refusal : zfsmKeyUsers($rows, $zdataset);
}

// $zdataset and each other dataset or volume Lock acts on that is below none of them; none when it can't lock.
function zfsmLockTops($zdataset) {
	$rows = zfsmLockRows($zdataset, 'filesystem,volume');
	$names = is_string($rows) ? array() : array_keys($rows);
	$tops = array_filter($names, function($name) use ($names) { return !zfsmUnderAny($name, array_diff($names, array($name))); });
	return $tops ? array_values(array_unique(array_merge(array($zdataset), $tops))) : array();
}

// What Lock's dialog offers to stop (zfsmStopsOffer); nothing when Lock is refused, which then says why.
function zfsmLockReview($zdataset) {
	return zfsmStopsOffer(zfsmStopsUse(zfsmLockTops($zdataset))[1]);
}

// Lock, once the containers and VMs with the IDs in $stop, joined by commas, have stopped. They stay off after: each would find its folders empty.
function zfsmLockReviewed($zdataset, $stop) {
	$lock = function() use ($zdataset) { return zfsmExplainBusy(lockDataset($zdataset), $zdataset); };
	$tops = $stop === '' ? array() : zfsmLockTops($zdataset);
	return $tops ? zfsmStopsReviewed($zdataset, $tops, $stop, 'the lock', 'Nothing was locked', $lock, 'left off, to start after Unlock') : $lock();
}

function lockDataset($zdataset) {
	$rows = zfsmLockRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, $rows);
	$answer = zfsmUnmountEach($rows);
	if (!$answer['failed']) $answer = commandAnswer($zdataset, runProcess('zfs', array('unload-key', '-r', $zdataset)));
	$said = $answer['failed'] ? zfsmMountBack($zdataset, $rows, 'not locked') : array();
	return $said ? $answer + array('said' => $said) : $answer;
}

// Unmounts each mounted one of $rows (zfsmKeyRows), up to one that fails: a folder inside another's first, as one above it is busy until then. zfs unmount
// refuses one not mounted, and takes those mounted below the one it names, legacy ones aside.
function zfsmUnmountEach($rows) {
	$unmounted = array();
	uasort($rows, function($a, $b) { return strcmp($b['mountpoint'], $a['mountpoint']); });
	foreach ($rows as $name => $row) {
		if ($row['mounted'] !== 'yes' || zfsmUnderAny($name, $unmounted)) continue;
		$unmount = runProcess('zfs', array('unmount', '-f', $name));
		if (($unmount['code'] ?? 1) !== 0) return zfsmFailure($name, zfsmCommandError($unmount, 'zfs unmount failed'));
		$unmounted[] = $name;
	}
	return buildArrayRet();
}

// Mounts again those of $before (zfsmKeyRows, or why it could not be read) that an action on $zdataset unmounted before it failed. $done: what $zdataset
// is now ('not locked'). Name => why for each still unmounted whose key is loaded, as its folder looks empty.
function zfsmMountBack($zdataset, $before, $done) {
	$rows = is_string($before) ? $before : zfsmKeyRows($zdataset);
	if (is_string($rows)) return array($zdataset => $done.', but whether it is still mounted could not be read: '.$rows);
	$lost = array_filter($rows, function($row) use ($before) { return ($before[$row['name']]['mounted'] ?? '') === 'yes' && $row['mounted'] === 'no' && $row['key'] !== 'unavailable'; });
	$picked = array_filter($lost, function($row) { return zfsmStartsWith($row['mountpoint'], '/'); });
	$legacy = array_keys(array_diff_key($lost, $picked));
	$said = $legacy ? array('Unmounted, and not mounted again, as their mountpoint is legacy' => zfsmKeepFirst($legacy, ', ', 10)) : array();
	if (!$picked) return $said;
	// One mounted below a dataset that was locked before does not wait for that one.
	$open = array_filter($rows, function($row) use ($before) { return ($before[$row['name']]['key'] ?? 'unavailable') !== 'unavailable'; });
	$waits = array_filter(array_map(function($row) use ($open) { return zfsmLockedAbove($row['name'], $open); }, $picked));
	$answer = zfsmMountPicked($zdataset, $done, $rows, array_diff_key($picked, $waits), $waits);
	return $said + $answer['failed'] + array_filter($answer['succeeded'], 'is_string');
}

function unlockDataset($zdataset, $passphrase) {
	if (!zfsmDatasetExists($zdataset, 'filesystem') || !is_string($passphrase) || $passphrase === '') return zfsmFailure($zdataset, 'Invalid dataset or empty passphrase');
	$rows = zfsmKeyRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, 'which datasets use its key could not be read: '.$rows);
	$refusal = zfsmKeyRootRefusal($zdataset, 'unlock', $rows);
	if ($refusal !== '') return zfsmFailure($zdataset, $refusal);
	$load = runProcess('zfs', array('load-key', $zdataset), $passphrase."\n");
	if (($load['code'] ?? 1) !== 0) return commandAnswer($zdataset, $load);
	// Its key is loaded now, so Unlock can't be done again.
	return zfsmExplainBusy(zfsmMountUnlocked($zdataset), $zdataset, false);
}

// Whether Unlock of $zdataset mounts $row (zfsmKeyRows): as zfs mount -a would, and $zdataset also when noauto, as zfs mount <name> mounts it.
function zfsmMountsAtUnlock($row, $zdataset) {
	list('name' => $name, 'canmount' => $canmount, 'mounted' => $mounted, 'key' => $key, 'mountpoint' => $where) = $row;
	return $mounted === 'no' && $key !== 'unavailable' && $where !== 'none' && $where !== 'legacy' && ($canmount === 'on' || ($canmount === 'noauto' && $name === $zdataset));
}

// The key's dataset of the nearest locked one above $name in $rows (zfsmKeyRows), or null: $name waits for it, as that mount could hide $name's.
function zfsmLockedAbove($name, $rows) {
	while (($cut = strrpos($name, '/')) !== false) {
		$name = substr($name, 0, $cut);
		if (($rows[$name]['key'] ?? '') === 'unavailable') return $rows[$name]['root'];
	}
	return null;
}

// Unlock's mounts: those zfsmMountsAtUnlock picks, none below one still locked.
function zfsmMountUnlocked($zdataset) {
	$rows = zfsmKeyRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, 'unlocked, but which datasets to mount could not be read: '.$rows);
	list($picked, $waits) = zfsmUnlockPicks($rows, $zdataset);
	return zfsmMountPicked($zdataset, 'unlocked', $rows, $picked, $waits);
}

// Mounts $picked of $rows, parent mountpoint first, none over one in its folder that would not unmount or inside one that failed (zfs_foreach_mountpoint);
// and again those zfsmUnmountInside unmounted, where they were. $zdataset is $done already ('unlocked'); $waits: as zfsmUnlockPicks gives them.
function zfsmMountPicked($zdataset, $done, $rows, $picked, $waits) {
	$paths = array_column($picked, 'mountpoint');
	$rows = zfsmWithPoolsInside($rows, $paths);
	if (is_string($rows)) return zfsmFailure($zdataset, $done.', but which datasets are mounted in its folder could not be read: '.$rows);
	list($down, $stuck) = zfsmUnmountInside($paths, $rows);
	$busy = array_map(function($name) use ($rows) { return $rows[$name]['mountpoint']; }, array_keys($stuck));
	$order = array_intersect_key($rows, $picked + $waits + array_flip($down));
	uasort($order, function($a, $b) { return strcmp($a['mountpoint'], $b['mountpoint']); });
	$answer = array('succeeded' => array($zdataset => 0), 'failed' => $stuck);
	$failed = array();
	$lost = array();
	foreach ($order as $name => $row) {
		if (isset($waits[$name])) {
			$answer['succeeded'][$name] = ($name === $zdataset ? $done.'; ' : '')."not mounted while '".$waits[$name]."' is locked";
			continue;
		}
		$back = !isset($picked[$name]);
		$inside = array_filter($back ? $lost : $failed, function($path) use ($row) { return zfsmUnderAny($row['mountpoint'], array($path)); }, ARRAY_FILTER_USE_KEY);
		if ($inside) {
			$answer['failed'][$name] = $back ? 'unmounted, and not mounted again, as the one whose folder holds it could not be mounted' : "not mounted, as '".current($inside)."' could not be mounted";
			continue;
		}
		$held = !$back && array_filter($busy, function($path) use ($row) { return zfsmUnderAny($path, array($row['mountpoint'])); });
		$mount = $held ? null : runProcess('zfs', array('mount', $name));
		if ($mount !== null && ($mount['code'] ?? 1) === 0) {
			$answer['succeeded'][$name] = 0;
			continue;
		}
		$failed[$row['mountpoint']] = $name;
		if ($back) $lost[$row['mountpoint']] = $name;
		$answer['failed'][$name] = zfsmMountPickedWhy($name, $zdataset, $done, $back, $held, $mount);
	}
	if (isset($answer['failed'][$zdataset])) unset($answer['succeeded'][$zdataset]);
	return $answer;
}

// Of $rows (zfsmKeyRows), those Unlock of $zdataset mounts (zfsmMountsAtUnlock): array(each it mounts now, name => the key's dataset of the
// locked one above, for each that waits for it).
function zfsmUnlockPicks($rows, $zdataset) {
	$picked = array();
	$waits = array();
	foreach (zfsmKeyUsers($rows, $zdataset) as $name => $row) {
		if (!zfsmMountsAtUnlock($row, $zdataset)) continue;
		$locked = zfsmLockedAbove($name, $rows);
		if ($locked === null) $picked[$name] = $row;
		else $waits[$name] = $locked;
	}
	return array($picked, $waits);
}

// Why zfsmMountPicked left $name unmounted: one in its folder would not unmount ($held), else $mount failed; $back when zfsmUnmountInside unmounted it.
function zfsmMountPickedWhy($name, $zdataset, $done, $back, $held, $mount) {
	if ($held) $why = 'not mounted, as a dataset mounted in its folder could not be unmounted';
	else $why = ($back ? 'unmounted, but not mounted again: ' : ($name === $zdataset ? 'not mounted: ' : '')).zfsmCommandError($mount, 'zfs mount failed');
	return ($name === $zdataset ? $done.', but ' : '').$why;
}

// $rows (zfsmKeyRows) and those of each other pool the host's mounts show mounted in a folder below one of $paths, as a mountpoint set in Edit
// Dataset can put one there; or why they could not be read.
function zfsmWithPoolsInside($rows, $paths) {
	$mountinfo = @file_get_contents(zfsmStatePath('/proc/self/mountinfo'));
	if (!is_string($mountinfo)) return 'the mounts in /proc/self/mountinfo could not be read';
	foreach (zfsmMountinfoRows($mountinfo) as $mount) {
		$pool = explode('/', $mount[1], 2)[0];
		if ($mount[0] !== 'zfs' || isset($rows[$pool]) || !zfsmBelowAnyPath($mount[3], $paths)) continue;
		$more = zfsmKeyRows($pool);
		if (is_string($more)) return $more;
		$rows += $more;
	}
	return $rows;
}

// Whether path $where is in a folder below one of $paths.
function zfsmBelowAnyPath($where, $paths) {
	foreach ($paths as $path) if ($where !== $path && zfsmUnderAny($where, array($path))) return true;
	return false;
}

// Unmounts, deepest first, each of $rows (zfsmKeyRows) mounted in a folder below one of $paths, as a mount there would hide it: array(those now
// unmounted, those below them by name that zfs unmount takes along included; array(name => why) for each that would not unmount).
function zfsmUnmountInside($paths, $rows) {
	$mounted = array_filter($rows, function($row) { return $row['mounted'] === 'yes' && zfsmStartsWith($row['mountpoint'], '/'); });
	$inside = array_filter($mounted, function($row) use ($paths) { return zfsmBelowAnyPath($row['mountpoint'], $paths); });
	uasort($inside, function($a, $b) { return strcmp($b['mountpoint'], $a['mountpoint']); });
	$down = array();
	$stuck = array();
	foreach (array_keys($inside) as $name) {
		if (zfsmUnderAny($name, $down)) continue;
		$unmount = runProcess('zfs', array('unmount', $name));
		if (($unmount['code'] ?? 1) === 0) $down[] = $name;
		else $stuck[$name] = zfsmCommandError($unmount, 'zfs unmount failed');
	}
	return array(array_keys(array_filter($mounted, function($row) use ($down) { return zfsmUnderAny($row['name'], $down); })), $stuck);
}
