<?php
// Snapshot previews: a writable clone of a snapshot, with its child datasets' when asked, mounted under ZFSM_PREVIEW_ROOT, outside the
// shares. Runs skip one (zfsmScheduleSkipReasons); Discard Preview removes it and Keep as Dataset makes it a regular dataset.

// When Preview made the dataset: a time, set on each clone of the set, so a dataset made by hand below one only inherits it.
define('ZFSM_PREVIEW_MARK', 'zfs.master:preview');
// On /mnt, which shfs doesn't merge, so never a share; Unraid's file browser opens it.
define('ZFSM_PREVIEW_ROOT', '/mnt/zfsm-preview');
define('ZFSM_PREVIEW_TRIES', 99);

// A preview's name beside its dataset (below a pool's own), as zfsmPreviewFirstFree gives it of those $taken.
// A colon in the snapshot's name becomes a hyphen: the name is its path, and Docker's -v splits at colons.
function zfsmPreviewName($snapshot, $taken) {
	list($zdataset, $name) = explode('@', $snapshot, 2);
	return zfsmPreviewFirstFree((strpos($zdataset, '/') === false ? $zdataset.'/'.$zdataset : $zdataset).'-preview-'.str_replace(':', '-', $name), $taken);
}

// $base, -2 on past those $taken or whose path (zfsmPreviewMountpoint) is in use; null when all are.
function zfsmPreviewFirstFree($base, $taken) {
	for ($try = 1; $try <= ZFSM_PREVIEW_TRIES; $try++) {
		$clone = $try === 1 ? $base : $base.'-'.$try;
		if (!in_array($clone, $taken, true) && @lstat(zfsmPreviewMountpoint($clone)) === false) return $clone;
	}
	return null;
}

// Where the preview $clone mounts: its whole name, so no two previews share a path.
function zfsmPreviewMountpoint($clone) {
	return ZFSM_PREVIEW_ROOT.'/'.$clone;
}

// Why zfs's $result did not read $zdataset whole: it is gone, or $why (zfsmPreviewListed's).
function zfsmPreviewUnread($zdataset, $result, $why) {
	return zfsmDatasetMissingSaid($result['output'] ?? '') ? $zdataset.' is gone' : $zdataset.' could not be read: '.$why;
}

// zfs's $result as 'rows', name => its other values, of each line of $columns values with a dataset first (the last may hold a tab, as a
// path can); 'why' it is not whole, '' when it is: zfs can exit 0 past one it could not read.
function zfsmPreviewListed($result, $columns) {
	$valid = function($line) use ($columns) {
		$parts = explode("\t", $line, $columns);
		return count($parts) === $columns && zfsmValidDatasetName($parts[0]);
	};
	$rows = array();
	foreach (array_filter(zfsmLines($result['output'] ?? ''), $valid) as $line) {
		$parts = explode("\t", $line, $columns);
		$rows[array_shift($parts)] = $parts;
	}
	return array('why' => zfsmListUnread($result, $valid), 'rows' => $rows);
}

// What a preview of $snapshot makes: 'clones', each array(snapshot, clone), parents first. With $children each filesystem below that
// zfsmPreviewLeftWhy keeps; 'left' the others, with why. 'error' instead when it can't.
function zfsmPreviewSet($snapshot, $children) {
	if (!zfsmValidSnapshotName($snapshot)) return array('error' => 'Invalid snapshot name');
	list($zdataset, $name) = explode('@', $snapshot, 2);
	$read = runProcess('zfs', array_merge(array('list', '-H', '-o', 'name,type,keystatus,mountpoint', '-t', 'filesystem,volume'), $children ? array('-r') : array('-d', '0'), array($zdataset)));
	$listed = zfsmPreviewListed($read, 4);
	$types = $listed['rows'];
	if ($listed['why'] !== '' || !isset($types[$zdataset])) return array('error' => zfsmPreviewUnread($zdataset, $read, $listed['why']));
	if ($types[$zdataset][0] !== 'filesystem') return array('error' => $zdataset.' is a volume, with no files to look through. Clone copies a volume');
	if ($types[$zdataset][1] === 'unavailable') return array('error' => zfsmLockedWhy($zdataset));
	ksort($types, SORT_STRING);
	$have = zfsmPreviewHave($zdataset, $name, $types);
	if ($have['error'] !== '') return $have;
	if (!isset($have['have'][$snapshot])) return array('error' => $snapshot.' is gone');
	$free = zfsmPreviewFree($snapshot);
	if (isset($free['error'])) return $free;
	list($clones, $left) = zfsmPreviewChildren($snapshot, $free['clone'], $types, $have['have']);
	foreach ($clones as $pair) {
		if (strlen($pair[1]) > 255) return array('error' => 'The preview of '.$pair[0].' would be named '.$pair[1].', longer than the 255 characters ZFS allows');
	}
	return array('error' => '', 'clones' => $clones, 'left' => $left);
}

// 'have': which filesystems of $types (zfsmPreviewSet's) have snapshot $name, as snapshot => true; 'error' when that can't be read.
function zfsmPreviewHave($zdataset, $name, $types) {
	$wanted = array_map(function($child) use ($name) { return $child.'@'.$name; }, array_keys(array_filter($types, function($row) { return $row[0] === 'filesystem'; })));
	$found = runProcess('zfs', array_merge(array('list', '-H', '-o', 'name', '-t', 'snapshot'), $wanted));
	$lines = zfsmLines($found['output'] ?? '');
	$have = array_fill_keys(array_intersect($lines, $wanted), true);
	// One it can't read is no missing snapshot: zfs says "dataset does not exist" for each missing one.
	$unread = array_values(array_filter($lines, function($line) use ($have) { return !isset($have[$line]) && !zfsmDatasetMissingSaid($line); }));
	if ($unread || (!$lines && ($found['code'] ?? 1) !== 0)) return array('error' => 'The snapshots of '.$zdataset.' could not be read: '.($unread ? zfsmKeepFirst($unread) : zfsmCommandError($found, 'zfs list failed')));
	return array('error' => '', 'have' => $have);
}

// A preview name of $snapshot that no dataset beside it has, nor anything at its path: 'clone', or 'error'.
function zfsmPreviewFree($snapshot) {
	$zdataset = explode('@', $snapshot, 2)[0];
	$parent = strpos($zdataset, '/') === false ? $zdataset : substr($zdataset, 0, strrpos($zdataset, '/'));
	$taken = zfsmPreviewTaken($parent);
	if (isset($taken['error'])) return $taken;
	$clone = zfsmPreviewName($snapshot, $taken['names']);
	return $clone !== null ? array('clone' => $clone) : array('error' => 'Every preview name of '.$snapshot.' is taken, up to -'.ZFSM_PREVIEW_TRIES.'. Discard some first');
}

// 'names' of the datasets directly in $parent, or 'error'.
function zfsmPreviewTaken($parent) {
	$read = runProcess('zfs', array('list', '-H', '-o', 'name', '-t', 'filesystem,volume', '-d', '1', $parent));
	$taken = zfsmPreviewListed($read, 1);
	return $taken['why'] !== '' ? array('error' => zfsmPreviewUnread($parent, $read, $taken['why'])) : array('names' => array_keys($taken['rows']));
}

// The clones of $snapshot as $clone, and below it each of $types (zfsmPreviewSet's, parents first) that zfsmPreviewLeftWhy, then $also
// (a child's name to a why, '' to keep it), keeps; array(clones, left with why).
function zfsmPreviewChildren($snapshot, $clone, $types, $have, $also = null) {
	list($zdataset, $name) = explode('@', $snapshot, 2);
	$clones = array(array($snapshot, $clone));
	$in = array($zdataset => true);
	$left = array();
	foreach ($types as $child => $row) {
		if ($child === $zdataset) continue;
		$why = zfsmPreviewLeftWhy($row, $child.'@'.$name, $have, isset($in[substr($child, 0, strrpos($child, '/'))])) ?: ($also ? $also($child) : '');
		if ($why !== '') {
			$left[$child] = $why;
			continue;
		}
		$in[$child] = true;
		$clones[] = array($child.'@'.$name, $clone.substr($child, strlen($zdataset)));
	}
	return array($clones, $left);
}

// Why a child dataset ($row: type, keystatus, mountpoint) is left out of a preview of its $snapshot, given those that $have it and whether
// the dataset above it is in; '' when it is in. Mounted legacy, as Docker's thousands of layers are, as runs leave it out.
function zfsmPreviewLeftWhy($row, $snapshot, $have, $above) {
	if (!$above) return 'a dataset above it is left out';
	if ($row[0] !== 'filesystem') return 'a volume';
	if ($row[2] === 'legacy') return 'mounted legacy';
	if ($row[1] === 'unavailable') return 'locked';
	return isset($have[$snapshot]) ? '' : 'no snapshot '.explode('@', $snapshot, 2)[1];
}

// Makes $clones (zfsmPreviewSet's), marked as made at $now, and checks each is mounted: zfs clone exits 0 when its mount fails (1 before
// OpenZFS 2.4, its clone made all the same). '' when all are; else why, with what it made removed again.
function zfsmPreviewMake($clones, $now) {
	$made = array();
	foreach ($clones as $index => $pair) {
		$props = array('-o', ZFSM_PREVIEW_MARK.'='.$now);
		// Children inherit both: a copy's preview sits below a Read Only dataset.
		if ($index === 0) array_push($props, '-o', 'mountpoint='.zfsmPreviewMountpoint($pair[1]), '-o', 'readonly=off');
		$result = runProcess('zfs', array_merge(array('clone'), $props, $pair));
		if (($result['code'] ?? 1) !== 0) return zfsmPreviewUndo(zfsmPreviewMadeAnyway($made, $pair[1], $result), $pair[1].' could not be set up: '.zfsmCommandError($result, 'zfs clone failed'));
		$made[$pair[1]] = zfsmOneLine($result['output'] ?? '');
	}
	list($unmounted, $why) = zfsmPreviewUnmounted(array_keys($made));
	if ($why !== '') return zfsmPreviewUndo($made, 'Whether the preview is mounted could not be read: '.$why);
	if (!$unmounted) return '';
	$said = $made[$unmounted[0]];
	return zfsmPreviewUndo($made, $unmounted[0].' could not be mounted'.($said !== '' ? ': '.$said : ''));
}

// Of $names, those zfs says are not mounted, in their order; and why that could not be read, '' when it could.
function zfsmPreviewUnmounted($names) {
	if (!$names) return array(array(), '');
	$read = runProcess('zfs', array_merge(array('get', '-H', '-o', 'name,value', 'mounted'), $names));
	$mounted = zfsmPreviewListed($read, 2);
	return array(array_values(array_filter($names, function($name) use ($mounted) { return ($mounted['rows'][$name][0] ?? '') !== 'yes'; })), $mounted['why']);
}

// $made, with $clone too unless zfs says it is not there: a zfs clone that failed may have made it.
function zfsmPreviewMadeAnyway($made, $clone, $result) {
	$there = runProcess('zfs', array('list', '-H', '-o', 'name', $clone));
	if (!zfsmDatasetMissingSaid($there['output'] ?? '')) $made[$clone] = zfsmOneLine($result['output'] ?? '');
	return $made;
}

// $why, once $made (clone => anything) is removed again; the first that could not be removed is named for Discard Preview.
function zfsmPreviewUndo($made, $why) {
	$removed = zfsmPreviewRemove(array_keys($made));
	if ($removed['stopped'] === null) return $why.'. Nothing was kept';
	return $why.'. '.$removed['stopped'].' could not be removed ('.$removed['why'].'): Discard Preview on Main removes it';
}

// Destroys $names deepest first (a dataset's snapshots before it), each alone (no -r), until one fails: 'stopped' names it (null when
// none did), 'why' says why. One gone already is no failure.
function zfsmPreviewRemove($names) {
	rsort($names, SORT_STRING);
	foreach ($names as $name) {
		$result = runProcess('zfs', array('destroy', $name));
		if (($result['code'] ?? 1) !== 0 && !zfsmDatasetMissingSaid($result['output'] ?? '')) return array('stopped' => $name, 'why' => zfsmCommandError($result, 'zfs destroy failed'));
		zfsmPreviewTidy(zfsmPreviewMountpoint($name));
	}
	return array('stopped' => null, 'why' => '');
}

// zfsmPreviewRemove of $names, $zdataset and those below it: null when all went, else the answer: who uses the one that stopped it, then $again, and each
// zfs unmounted first is mounted again ($done: as zfsmMountBack's).
function zfsmPreviewRemoveWhy($zdataset, $names, $again, $done) {
	$before = zfsmKeyRows($zdataset);
	list('stopped' => $stopped, 'why' => $why) = zfsmPreviewRemove($names);
	if ($stopped === null) return null;
	// zfs's words only, for who uses it (zfsmBusyExplained).
	$answer = zfsmFailure($stopped, rtrim(zfsmBusyExplained($why, explode('@', $stopped, 2)[0]), '. ').$again);
	$said = zfsmMountBack($zdataset, is_array($before) ? array_intersect_key($before, array_flip($names)) : $before, $done);
	return $said ? $answer + array('said' => $said) : $answer;
}

// zfs keeps the folder of a mountpoint set on the dataset itself (the top's): left, the next preview's name would move on to -2. The folders
// above it, ZFSM_PREVIEW_ROOT the last, go too once empty: File Manager would offer them as a place to copy to.
function zfsmPreviewTidy($folder) {
	for (; zfsmUnderAny($folder, array(ZFSM_PREVIEW_ROOT)); $folder = dirname($folder)) {
		if (is_dir($folder) && (realpath($folder) !== $folder || !@rmdir($folder))) return;
	}
}

// The mountpoint set on $zdataset itself, read before a Destroy for zfsmPreviewTidy; '' when it has none of its own or it can't be read. Its name
// won't do: one mounted elsewhere, or nowhere, can share its name with a folder in the files of the dataset above it.
function zfsmPreviewOwnFolder($zdataset) {
	$read = zfsmPreviewMarkOf($zdataset, 'mountpoint');
	return $read['error'] === '' && $read['source'] === 'local' ? $read['value'] : '';
}

// 'props': $zdataset and each dataset below it, name => property => array(value, source), of $properties (origin, mountpoint and the mark
// unless named); else 'error'.
function zfsmPreviewProps($zdataset, $properties = 'origin,mountpoint,'.ZFSM_PREVIEW_MARK) {
	if (!zfsmValidDatasetName($zdataset)) return array('error' => 'Invalid dataset name');
	$read = runProcess('zfs', array('get', '-H', '-r', '-t', 'filesystem,volume', '-o', 'name,property,value,source', $properties, $zdataset));
	// The value may hold a tab, as a path can; the name, the property and the source can't.
	$split = function($line) {
		$parts = explode("\t", $line);
		if (count($parts) < 4 || !zfsmValidDatasetName($parts[0])) return null;
		$source = array_pop($parts);
		return array($parts[0], $parts[1], implode("\t", array_slice($parts, 2)), $source);
	};
	$valid = function($line) use ($split) { return $split($line) !== null; };
	$props = array();
	foreach (array_filter(array_map($split, zfsmLines($read['output'] ?? ''))) as $parts) $props[$parts[0]][$parts[1]] = array($parts[2], $parts[3]);
	// A read cut short is no set: what it missed would stay.
	$why = zfsmListUnread($read, $valid);
	if ($why !== '' || !isset($props[$zdataset])) return array('error' => zfsmPreviewUnread($zdataset, $read, $why));
	return array('error' => '', 'props' => $props);
}

// Why a locked $zdataset can't be used.
function zfsmLockedWhy($zdataset) {
	return $zdataset.' is locked. Unlock it first';
}

// Whether a dataset's $prop (zfsmPreviewProps') has the mark set on it, not inherited.
function zfsmPreviewMarkedHere($prop) {
	return ($prop[ZFSM_PREVIEW_MARK][1] ?? '') === 'local';
}

// Whether a dataset's $prop (zfsmPreviewProps') is a clone Preview made: marked here, and a clone.
function zfsmPreviewIsOwn($prop) {
	return zfsmPreviewMarkedHere($prop) && ($prop['origin'][0] ?? '-') !== '-';
}

// 'names': $zdataset, the datasets below it and their snapshots, when each dataset is a clone marked here (a preview's own) and no snapshot
// is held or cloned; else 'error'.
function zfsmPreviewOwnSet($zdataset) {
	$read = zfsmPreviewProps($zdataset);
	if ($read['error'] !== '') return $read;
	foreach ($read['props'] as $name => $prop) {
		if (zfsmPreviewIsOwn($prop)) continue;
		return array('error' => $name === $zdataset ? $zdataset.' is not a snapshot preview' : $name.' is below it, and Preview did not make it. Destroy removes them all');
	}
	$snapshots = zfsmPreviewSnapshots($zdataset);
	if ($snapshots['error'] !== '') return $snapshots;
	$why = zfsmPreviewClonedWhy($snapshots);
	if ($why !== '') return array('error' => $why);
	if ($snapshots['held']) return array('error' => $snapshots['held'][0].' is held, so it can\'t be removed');
	return array('error' => '', 'names' => array_merge(array_keys($read['props']), $snapshots['names']));
}

// 'names': the snapshots in $zdataset and below (a recursive Take Snapshot makes them); 'held', those with a hold; 'clones', of each with one,
// its clones. Else 'error'.
function zfsmPreviewSnapshots($zdataset) {
	$read = runProcess('zfs', array('list', '-H', '-o', 'name,userrefs,clones', '-t', 'snapshot', '-r', $zdataset));
	$valid = function($line) {
		$parts = explode("\t", $line);
		return count($parts) === 3 && zfsmValidSnapshotName($parts[0]);
	};
	$why = zfsmListUnread($read, $valid);
	if ($why !== '') return array('error' => 'The snapshots of '.$zdataset.' could not be read: '.$why);
	$names = $held = $clones = array();
	foreach (zfsmLines($read['output'] ?? '') as $line) {
		list($name, $holds, $cloned) = explode("\t", $line);
		$names[] = $name;
		if ($holds !== '0') $held[] = $name;
		if ($cloned !== '' && $cloned !== '-') $clones[$name] = explode(',', $cloned);
	}
	return array('error' => '', 'names' => $names, 'held' => $held, 'clones' => $clones);
}

// Why the snapshots in $snapshots (zfsmPreviewSnapshots') can't be removed: one has a clone; '' when none has.
function zfsmPreviewClonedWhy($snapshots) {
	foreach ($snapshots['clones'] as $name => $clones) return $name.' has a clone, '.implode(',', $clones).'; discard or destroy that first';
	return '';
}

// Snapshot Preview: zfsmPreviewSet of $snapshot made at $now; the answer has its 'path' and the child datasets 'left' out.
function zfsmSnapshotPreview($snapshot, $children, $now) {
	$set = zfsmPreviewSet($snapshot, $children);
	if ($set['error'] !== '') return zfsmFailure($snapshot, $set['error']);
	$why = zfsmPreviewMake($set['clones'], $now);
	if ($why !== '') return zfsmFailure($snapshot, $why);
	$clone = $set['clones'][0][1];
	$path = zfsmPreviewMountpoint($clone);
	return array('succeeded' => array($clone => 'Preview ready at '.$path.'. Discard it from Main when you are done.'), 'failed' => array(), 'path' => $path, 'left' => $set['left']);
}

// Discard Preview: $zdataset's own set (zfsmPreviewOwnSet) destroyed, and its schedules with it, as Destroy's go; zfs refuses a dataset in
// use, which is then named.
function zfsmDiscardPreview($zdataset) {
	$set = zfsmPreviewOwnSet($zdataset);
	if ($set['error'] !== '') return zfsmFailure($zdataset, 'Nothing was discarded: '.$set['error']);
	$stopped = zfsmPreviewRemoveWhy($zdataset, $set['names'], '. Discard Preview again removes what is left', 'not discarded');
	return $stopped ?? zfsmScheduleOwnFollow(array('succeeded' => array($zdataset => 0), 'failed' => array()), $zdataset, '');
}

// Keep as Dataset: the mark off $zdataset, a preview, and each below it that has its own, deepest first, so runs take them; mounts, origins
// and snapshots stay. One that fails stops the rest with the top still marked, so Keep as Dataset again finishes it.
function zfsmKeepPreview($zdataset) {
	$read = zfsmPreviewProps($zdataset);
	if ($read['error'] !== '') return zfsmFailure($zdataset, 'Nothing was kept: '.$read['error']);
	$top = $read['props'][$zdataset];
	if (!zfsmPreviewIsOwn($top)) return zfsmFailure($zdataset, 'Nothing was kept: '.$zdataset.' is not a snapshot preview');
	// Inside another preview it would only inherit that one's mark, and the runs would still skip it.
	$above = zfsmPreviewMarkOf(substr($zdataset, 0, strrpos($zdataset, '/')));
	if ($above['error'] !== '') return zfsmFailure($zdataset, 'Nothing was kept: '.$above['error']);
	if ($above['value'] !== '-') return zfsmFailure($zdataset, 'Nothing was kept: '.$zdataset.' is inside a snapshot preview. Keep as Dataset on the preview at the top keeps it with the rest');
	$marked = array_keys(array_filter($read['props'], 'zfsmPreviewMarkedHere'));
	rsort($marked, SORT_STRING);
	foreach ($marked as $name) {
		$result = runProcess('zfs', array('inherit', ZFSM_PREVIEW_MARK, $name));
		if (($result['code'] ?? 1) !== 0) return zfsmFailure($name, zfsmCommandError($result, 'zfs inherit failed').'. Keep as Dataset again finishes it');
	}
	return array('succeeded' => array($zdataset => 'Kept as a regular dataset; its mountpoint stays '.($top['mountpoint'][0] ?? '-').'. Schedules and Replicate no longer leave it out. '
		.'Snapshots to keep can\'t remove the snapshot it was made from, '.$top['origin'][0].', while it is there.'), 'failed' => array());
}

// $zdataset's $mark, Preview's unless named: its 'value' ('-' when none) and 'source'; else 'error'.
function zfsmPreviewMarkOf($zdataset, $mark = ZFSM_PREVIEW_MARK) {
	$read = runProcess('zfs', array('get', '-H', '-o', 'value,source', $mark, $zdataset));
	if (($read['code'] ?? 1) !== 0) return array('error' => zfsmPreviewUnread($zdataset, $read, zfsmCommandError($read, 'zfs get failed')));
	$parts = explode("\t", trim($read['output'] ?? ''));
	return array('error' => '', 'value' => $parts[0], 'source' => $parts[1] ?? '');
}

// Why $zdataset can't be promoted: Preview made it; '' when it can be.
function zfsmPreviewPromoteWhy($zdataset) {
	$mark = zfsmPreviewMarkOf($zdataset);
	if ($mark['error'] !== '') return $mark['error'];
	return $mark['source'] === 'local' ? $zdataset.' is a snapshot preview: promoting it would move the older snapshots of its origin into it' : '';
}

// Drops the mark from each row of $datasets (name => row) that only inherits it, as a clone made by hand in a preview does: zfs list
// can't tell. One the read doesn't answer for keeps it; Discard and Promote read the mark's source again.
function zfsmPreviewOwnMarks(&$datasets) {
	$marked = array_keys(array_filter($datasets, function($row) { return isset($row[ZFSM_PREVIEW_MARK]); }));
	if (!$marked) return;
	$read = runProcess('zfs', array_merge(array('get', '-H', '-o', 'name,source', ZFSM_PREVIEW_MARK), $marked));
	foreach (zfsmLines($read['output'] ?? '') as $line) {
		$parts = explode("\t", $line);
		if (count($parts) === 2 && isset($datasets[$parts[0]]) && $parts[1] !== 'local') unset($datasets[$parts[0]][ZFSM_PREVIEW_MARK]);
	}
}

?>
