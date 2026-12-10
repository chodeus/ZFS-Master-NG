<?php
// Lock and Unlock: zfs keeps a key on its encryption root, so each acts on every dataset using that key, clones made elsewhere included, and
// those below them: Lock unmounts them before the key is unloaded; Unlock, once it loads, mounts again those zfs mount -a would (zfsmMountsAtUnlock).

// Each filesystem in $zdataset's pool as zfs list -r gives them (parent first), by name: name, root (encryptionroot), canmount, mounted,
// key (keystatus), mountpoint (last, as a path can hold a tab); or why they could not be read.
function zfsmKeyRows($zdataset) {
	$read = runProcess('zfs', array('list', '-H', '-o', 'name,encryptionroot,canmount,mounted,keystatus,mountpoint', '-t', 'filesystem', '-r', explode('/', $zdataset, 2)[0]));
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

function lockDataset($zdataset) {
	if (!zfsmDatasetExists($zdataset, 'filesystem')) return zfsmFailure($zdataset, 'Dataset does not exist');
	$rows = zfsmKeyRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, 'which datasets use its key could not be read: '.$rows);
	$refusal = zfsmKeyRootRefusal($zdataset, 'lock', $rows);
	if ($refusal !== '') return zfsmFailure($zdataset, $refusal);
	// zfs unmount refuses one not mounted and takes those mounted below the one it names, legacy ones aside: each one not below one unmounted here.
	$unmounted = array();
	foreach (zfsmKeyUsers($rows, $zdataset) as $name => $row) {
		if ($row['mounted'] !== 'yes' || zfsmUnderAny($name, $unmounted)) continue;
		$unmount = runProcess('zfs', array('unmount', '-f', $name));
		if (($unmount['code'] ?? 1) !== 0) return commandAnswer($name, $unmount);
		$unmounted[] = $name;
	}
	return commandAnswer($zdataset, runProcess('zfs', array('unload-key', '-r', $zdataset)));
}

function unlockDataset($zdataset, $passphrase) {
	if (!zfsmDatasetExists($zdataset, 'filesystem') || !is_string($passphrase) || $passphrase === '') return zfsmFailure($zdataset, 'Invalid dataset or empty passphrase');
	$rows = zfsmKeyRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, 'which datasets use its key could not be read: '.$rows);
	$refusal = zfsmKeyRootRefusal($zdataset, 'unlock', $rows);
	if ($refusal !== '') return zfsmFailure($zdataset, $refusal);
	$load = runProcess('zfs', array('load-key', $zdataset), $passphrase."\n");
	if (($load['code'] ?? 1) !== 0) return commandAnswer($zdataset, $load);
	return zfsmMountUnlocked($zdataset);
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

// Unlock's mounts, as Lock unmounted them all and zfs mount mounts only the one it names: those zfsmMountsAtUnlock picks, parent mountpoint
// first, none inside one that failed (zfs_foreach_mountpoint) and none below one still locked.
function zfsmMountUnlocked($zdataset) {
	$rows = zfsmKeyRows($zdataset);
	if (is_string($rows)) return zfsmFailure($zdataset, 'unlocked, but which datasets to mount could not be read: '.$rows);
	$users = zfsmKeyUsers($rows, $zdataset);
	uasort($users, function($a, $b) { return strcmp($a['mountpoint'], $b['mountpoint']); });
	$answer = array('succeeded' => array($zdataset => 0), 'failed' => array());
	$failed = array();
	foreach ($users as $name => $row) {
		if (!zfsmMountsAtUnlock($row, $zdataset)) continue;
		$locked = zfsmLockedAbove($name, $rows);
		if ($locked !== null) {
			$answer['succeeded'][$name] = ($name === $zdataset ? 'unlocked; ' : '')."not mounted while '".$locked."' is locked";
			continue;
		}
		$inside = array_filter($failed, function($path) use ($row) { return zfsmUnderAny($row['mountpoint'], array($path)); }, ARRAY_FILTER_USE_KEY);
		if ($inside) {
			$answer['failed'][$name] = "not mounted, as '".current($inside)."' could not be mounted";
			continue;
		}
		$mount = runProcess('zfs', array('mount', $name));
		if (($mount['code'] ?? 1) === 0) {
			$answer['succeeded'][$name] = 0;
			continue;
		}
		$failed[$row['mountpoint']] = $name;
		$answer['failed'][$name] = ($name === $zdataset ? 'unlocked, but not mounted: ' : '').zfsmCommandError($mount, 'zfs mount failed');
	}
	if (isset($answer['failed'][$zdataset])) unset($answer['succeeded'][$zdataset]);
	return $answer;
}
