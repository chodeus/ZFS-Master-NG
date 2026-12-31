<?php
// What a destroy or rollback would remove, read with dry runs, and who is keeping a dataset busy. Reads only.

// Binds a confirmation to the target, the mode and what the dialog showed: a change to any refuses the action.
function zfsmImpactToken($target, $mode, $objects, $others) {
	sort($objects, SORT_STRING);
	sort($others, SORT_STRING);
	return hash('sha256', serialize(array($target, $mode, $objects, $others)));
}

function zfsmValidDestroyTarget($target) {
	if (!is_string($target) || substr_count($target, '@') > 1) return false;
	if (strpos($target, '@') === false) return zfsmValidDatasetName($target);
	list($dataset, $names) = explode('@', $target, 2);
	if (!zfsmValidDatasetName($dataset)) return false;
	foreach (explode(',', $names) as $name) if (!zfsmValidSnapshotPart($name, $dataset)) return false;
	return true;
}

// Datasets outside $objects cloned from something in it; null when that can't be read.
function zfsmClonesOf($objects, $pool) {
	if (!$objects) return array();
	$result = runProcess('zfs', array('list', '-H', '-r', '-t', 'filesystem,volume', '-o', 'name,origin', $pool));
	if (($result['code'] ?? 1) !== 0) return null;
	$known = array_flip($objects);
	$clones = array();
	foreach (zfsmLines($result['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if (count($parts) === 2 && isset($known[$parts[1]]) && !isset($known[$parts[0]])) $clones[] = $parts[0].' (from '.$parts[1].')';
	}
	return $clones;
}

// Snapshots in $objects with a hold; null when that can't be read.
function zfsmHeldOf($objects, $dataset) {
	if (!array_filter($objects, function($name) { return strpos($name, '@') !== false; })) return array();
	$result = runProcess('zfs', array('list', '-H', '-p', '-r', '-t', 'snapshot', '-o', 'name,userrefs', $dataset));
	if (($result['code'] ?? 1) !== 0) return null;
	$known = array_flip($objects);
	$held = array();
	foreach (zfsmLines($result['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if (count($parts) === 2 && (int)$parts[1] > 0 && isset($known[$parts[0]])) $held[] = $parts[0];
	}
	return $held;
}

// ZFS only prints a reclaim figure for snapshots; null when this can't be read either.
function zfsmDatasetUsed($dataset) {
	$result = runProcess('zfs', array('list', '-H', '-p', '-o', 'used', $dataset));
	$used = trim($result['output'] ?? '');
	return ($result['code'] ?? 1) === 0 && ctype_digit($used) ? (float)$used : null;
}

// Why a destroy target can't be previewed; '' when it can. One dataset, or snapshots: ds@a,b, each dataset's on its own line, all of one pool.
function zfsmDestroyTargetRefusal($target) {
	$targets = is_string($target) ? explode("\n", $target) : array('');
	if (array_filter($targets, 'zfsmValidDestroyTarget') !== $targets) return 'Invalid dataset or snapshot name';
	if (count($targets) > 1) {
		$datasets = array_map(function($one) { return (string)strstr($one, '@', true); }, $targets);
		if (in_array('', $datasets, true) || array_unique($datasets) !== $datasets) return 'Invalid list of snapshots';
		if (zfsmCommonDataset($datasets) === '') return 'These snapshots are not all of one pool';
	}
	if (strpos($target, '@') === false && strpos($target, '/') === false) return 'A pool\'s root dataset cannot be destroyed here';
	return '';
}

// [what it would destroy, what it would reclaim or null, its other lines: why zfs refused] from `zfs destroy -n -v -p` output.
function zfsmDestroyDryRun($output) {
	$objects = array();
	$reclaim = null;
	$said = array();
	foreach (zfsmLines($output) as $row) {
		$parts = explode("\t", $row);
		if (count($parts) === 2 && $parts[0] === 'destroy') $objects[] = $parts[1];
		elseif (count($parts) === 2 && $parts[0] === 'reclaim') $reclaim = (float)$parts[1];
		else $said[] = $row;
	}
	return array($objects, $reclaim, $said);
}

// The clones, and the datasets below them, that made zfs refuse a destroy (destroy_check_dependent, zfs_main.c); array() for any other refusal.
function zfsmRefusedByClones($said) {
	return preg_grep('/ has dependent clones$/D', $said) ? array_values(array_unique(array_filter($said, 'zfsmValidDatasetName'))) : array();
}

// How Sanoid and Syncoid name snapshots; a Syncoid bookmark takes its snapshot's name. Snapshots Admin and every review use this rule.
function zfsmIsAutomaticSnapshot($name) {
	return preg_match('/[@#](?:autosnap_|syncoid_)/', (string)$name) === 1;
}

// The pool of the ZFS dataset mounted at /boot; '' when /boot is not ZFS; null when the mount list can't be read.
// Pool names hold nothing /proc/mounts escapes, so the source needs no unescaping before the first slash.
function zfsmBootPool($mounts = '/proc/self/mounts') {
	$lines = zfsmLines(@file_get_contents($mounts));
	if (!$lines) return null;
	foreach ($lines as $line) {
		$fields = explode(' ', $line);
		if (($fields[1] ?? '') === '/boot' && ($fields[2] ?? '') === 'zfs') return explode('/', $fields[0], 2)[0];
	}
	return '';
}

// The preview with its clones, holds, warnings and token; its error set instead when clones, holds or the mount list can't be read.
function zfsmPreviewFinish($preview, $target, $mode, $objects, $dataset) {
	$pool = explode('/', $dataset, 2)[0];
	$clones = zfsmClonesOf($objects, $pool);
	$held = zfsmHeldOf($objects, $dataset);
	if ($clones === null || $held === null) {
		$preview['error'] = 'Unable to check for clones and holds';
		return $preview;
	}
	$boot_pool = zfsmBootPool($GLOBALS['zfsm_mounts'] ?? '/proc/self/mounts');
	if ($boot_pool === null) {
		$preview['error'] = 'Unable to read the mount list';
		return $preview;
	}
	$preview['clones'] = $clones;
	$preview['held'] = $held;
	$preview['automatic'] = count(array_filter($objects, 'zfsmIsAutomaticSnapshot'));
	$preview['boot_pool'] = $pool === $boot_pool ? $pool : '';
	$preview['can_proceed'] = !$clones && !$held;
	$preview['token'] = zfsmImpactToken($target, $mode, $objects, array_merge($clones, $held));
	return $preview;
}

// The newest snapshot of each Read Only dataset, by dataset: if it is a copy, the next copy into it builds on that one (wiki Warnings,
// the copy changed after its newest snapshot). $children: those below too, else its own. null when that can't be read.
function zfsmCopyBases($zdataset, $children) {
	$result = runProcess('zfs', array_merge(array('list', '-H', '-p', '-o', 'name,readonly,createtxg', '-t', 'filesystem,volume,snapshot'), $children ? array('-r') : array('-d', '1'), array($zdataset)));
	if (($result['code'] ?? 1) !== 0) return null;
	$readonly = $newest = array();
	foreach (zfsmLines($result['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if (count($parts) !== 3) continue;
		$dataset = explode('@', $parts[0], 2)[0];
		if ($dataset === $parts[0]) $readonly[$dataset] = $parts[1] === 'on';
		elseif (!isset($newest[$dataset]) || zfsmTxgIsNewer($parts[2], $newest[$dataset][1])) $newest[$dataset] = array($parts[0], $parts[2]);
	}
	$bases = array();
	foreach ($newest as $dataset => $snapshot) if ($readonly[$dataset] ?? false) $bases[$dataset] = $snapshot[0];
	return $bases;
}

// $preview of deleting snapshots of $dataset, or with $children of those below it too, with 'copy_bases', those a copy may build on (zfsmCopyBases);
// its error set when unread.
function zfsmPreviewCopyBases($preview, $dataset, $children) {
	if ($preview['error'] !== '') return $preview;
	$bases = zfsmCopyBases($dataset, $children);
	if ($bases === null) return array_merge($preview, array('error' => 'Unable to check whether this deletes the newest snapshot of a copy', 'can_proceed' => false, 'token' => ''));
	$preview['copy_bases'] = array_values(array_intersect($bases, $preview['objects']));
	return $preview;
}

// The dataset at or above each of $datasets, the lowest; '' when they are not all of one pool.
function zfsmCommonDataset($datasets) {
	$common = explode('/', array_shift($datasets));
	foreach ($datasets as $dataset) {
		$parts = explode('/', $dataset);
		for ($same = 0; isset($common[$same], $parts[$same]) && $common[$same] === $parts[$same];) $same++;
		$common = array_slice($common, 0, $same);
	}
	return implode('/', $common);
}

// The dry run of $target, one dataset or one's snapshots: what it would destroy and reclaim (null: unknown), the clones that made zfs refuse it, or why it failed.
function zfsmDestroyDry($target, $force) {
	$result = runProcess('zfs', array_merge(array('destroy', '-n', '-v', '-p'), $force ? array('-r') : array(), array($target)));
	list($objects, $reclaim, $said) = zfsmDestroyDryRun($result['output'] ?? '');
	$dry = array('objects' => $objects, 'reclaim' => $reclaim, 'clones' => array(), 'error' => '');
	if (($result['code'] ?? 1) !== 0) {
		$dry['clones'] = zfsmRefusedByClones($said);
		if (!$dry['clones']) $dry['error'] = zfsmCommandError(array_merge($result, array('output' => implode("\n", $said))), 'ZFS refused the dry run');
	} elseif (!$objects) $dry['error'] = 'ZFS reported nothing to destroy';
	elseif ($reclaim === null) $dry['reclaim'] = zfsmDatasetUsed($target);
	return $dry;
}

// The review of $target (zfsmDestroyTargetRefusal says which it takes); $recursive '1' takes what is below it too.
function zfsmDestroyPreview($target, $recursive) {
	$preview = array('objects' => array(), 'reclaim' => null, 'clones' => array(), 'held' => array(), 'automatic' => 0, 'boot_pool' => '', 'copy_bases' => array(), 'error' => '', 'can_proceed' => false, 'token' => '');
	// A snapshot needs none: its review stops at its clones, and the aside is a clone of the one a switch went to.
	$preview['error'] = zfsmDestroyTargetRefusal($target) ?: (strpos($target, '@') === false ? zfsmSwitchDestroyWhy($target) : '');
	if ($preview['error'] !== '') return $preview;
	$force = (string)$recursive === '1';
	$targets = explode("\n", $target);
	$reclaims = array();
	foreach ($targets as $one) {
		$dry = zfsmDestroyDry($one, $force);
		if ($dry['error'] !== '') return array_merge($preview, array('error' => count($targets) > 1 ? 'The dry run of '.strstr($one, '@', true).' failed: '.$dry['error'] : $dry['error']));
		$preview['objects'] = array_merge($preview['objects'], $dry['objects']);
		$preview['clones'] = array_values(array_unique(array_merge($preview['clones'], $dry['clones'])));
		$reclaims[] = $dry['reclaim'];
	}
	// One dataset's clones block them all: the others' snapshots alone would read as all this deletes.
	if ($preview['clones']) return array_merge($preview, array('objects' => array()));
	$preview['reclaim'] = in_array(null, $reclaims, true) ? null : array_sum($reclaims);
	$dataset = zfsmCommonDataset(array_map(function($one) { return explode('@', $one, 2)[0]; }, $targets));
	// A leaf lists the same with or without force, but force also unmounts: the mode is part of what was reviewed.
	$preview = zfsmPreviewFinish($preview, $target, $force ? 'force' : 'plain', $preview['objects'], $dataset);
	return strpos($target, '@') === false ? $preview : zfsmPreviewCopyBases($preview, $dataset, count($targets) > 1);
}

// zfsmDestroyPreview with what the dialog offers to stop (zfsmStopsOffer), as it uses the dataset or one below it; in 'users' who does when something that
// can't stop does: ZFS can refuse the destroy for them, and has no force that gets past one.
function zfsmDestroyReview($target, $recursive) {
	$preview = zfsmDestroyPreview($target, $recursive);
	list($used, $stops) = $preview['can_proceed'] && strpos($target, '@') === false ? zfsmStopsUse(array($target)) : array('', array());
	// In brackets is what the look could not see, which names nobody.
	return $preview + array('users' => !$stops && preg_match('/(?:^|; )[^(]/', $used) === 1 ? $used : '') + zfsmStopsOffer($stops);
}

// createtxg is 64-bit, so compare it as a decimal string.
function zfsmTxgIsNewer($txg, $than) {
	return strlen($txg) === strlen($than) ? strcmp($txg, $than) > 0 : strlen($txg) > strlen($than);
}

function zfsmRollbackPreview($snapshot) {
	$preview = array('newer' => array(), 'clones' => array(), 'held' => array(), 'automatic' => 0, 'boot_pool' => '', 'error' => '', 'can_proceed' => false, 'token' => '');
	if (!zfsmValidSnapshotName($snapshot)) {
		$preview['error'] = 'Invalid snapshot name';
		return $preview;
	}
	$dataset = explode('@', $snapshot, 2)[0];
	$result = runProcess('zfs', array('list', '-H', '-p', '-d', '1', '-t', 'snapshot,bookmark', '-o', 'name,createtxg', $dataset));
	if (($result['code'] ?? 1) !== 0) {
		$preview['error'] = zfsmCommandError($result, 'Unable to list snapshots');
		return $preview;
	}
	$rows = array();
	foreach (zfsmLines($result['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if (count($parts) === 2 && ctype_digit($parts[1])) $rows[$parts[0]] = $parts[1];
	}
	if (!isset($rows[$snapshot])) {
		$preview['error'] = 'Snapshot no longer exists';
		return $preview;
	}
	// A folder copy's own bookmark goes unasked (zfsmFolderMarksDrop).
	foreach ($rows as $name => $txg) if (zfsmTxgIsNewer($txg, $rows[$snapshot]) && !zfsmFolderIsMark($name)) $preview['newer'][] = $name;
	return zfsmPreviewFinish($preview, $snapshot, 'rollback', $preview['newer'], $dataset);
}

// Why a confirmation can't go ahead; '' when it matches a review that still stands.
function zfsmReviewRefusal($preview, $token, $changed) {
	if ($preview['error'] !== '') return $preview['error'];
	if (!$preview['can_proceed']) return 'Clones or holds block this. Nothing was changed; please review it again.';
	return is_string($token) && hash_equals($preview['token'], $token) ? '' : $changed;
}

// Why $preview (zfsmDestroyPreview) can't be destroyed with its review's $token; '' when it can.
function zfsmDestroyRefusal($preview, $token) {
	return zfsmReviewRefusal($preview, $token, 'What this would destroy has changed since you reviewed it. Nothing was destroyed; please review it again.');
}

// zfsmDestroyRun, once the containers and VMs with the IDs in $stop, joined by commas, have stopped; '' stops none, and zfs refuses it when one is in the way.
function zfsmDestroyReviewed($dataset, $force, $token, $stop = '') {
	$destroy = function() use ($dataset, $force, $token) { return zfsmDestroyRun($dataset, $force, $token); };
	if ($stop === '') return $destroy();
	$why = zfsmDestroyRefusal(zfsmDestroyPreview($dataset, $force), $token);
	return $why === '' ? zfsmStopsReviewed($dataset, array($dataset), $stop, 'the destroy', 'Nothing was destroyed', $destroy) : zfsmFailure($dataset, $why);
}

// The destroy, while $token is still its review's.
function zfsmDestroyRun($dataset, $force, $token) {
	$preview = zfsmDestroyPreview($dataset, $force);
	$refusal = zfsmDestroyRefusal($preview, $token);
	if ($refusal !== '') return zfsmFailure($dataset, $refusal);
	$before = zfsmKeyRows($dataset);
	if (is_array($before)) $before = array_filter($before, function($row) use ($dataset) { return zfsmUnderAny($row['name'], array($dataset)); });
	elseif ($force) return zfsmFailure($dataset, 'Nothing was destroyed: what is mounted could not be read: '.$before);
	$held = $force ? zfsmDestroyHeld($dataset, $before) : '';
	$answer = $held === '' ? zfsmExplainBusy(destroyDataset($dataset, $force), $dataset) : zfsmFailure($dataset, 'Nothing was destroyed: '.$held);
	// Its schedules can fail after it is gone.
	if (!isset($answer['failed'][$dataset])) return $answer;
	$said = ($held === '' ? zfsmDestroyGone($dataset, $preview['objects']) : array()) + zfsmMountBack($dataset, $before, 'not destroyed');
	return $said ? $answer + array('said' => $said) : $answer;
}

// What holds $dataset, one of those below it or a volume there; when nothing does, '' with $rows (zfsmKeyRows), it and those below it, unmounted: zfs destroy -r
// destroys every snapshot of them all before it finds one in use.
function zfsmDestroyHeld($dataset, $rows) {
	$users = zfsmDatasetUsers($dataset, zfsmStatePath('/proc'), 30);
	// With a legacy one mounted, none is unmounted here, as that one could not be mounted again: each user counts then, not only those an unmount can't show.
	$legacy = array_filter($rows, function($row) { return $row['mounted'] === 'yes' && $row['mountpoint'] === 'legacy'; });
	$holders = preg_grep('~ has it mounted$|^/dev/zd[0-9p]+ is |'.($legacy ? ' is using |^/.* is open through | has a disk image (?:mounted|open for iSCSI) ' : ' is using /dev/zd[0-9p]+$').'~', $users);
	if ($holders) return 'it is in use. '.zfsmUsingNow($holders);
	$unread = preg_grep('/^\(/', $users);
	if ($unread) return 'whether something holds it could not be read '.reset($unread);
	$stuck = $legacy ? array() : zfsmUnmountEach($rows)['failed'];
	return $stuck ? zfsmBusyExplained(current($stuck), key($stuck)) : '';
}

// Which of $objects, all that a destroy of $dataset was to destroy, are gone since it failed, as an answer's said; none when nothing is.
function zfsmDestroyGone($dataset, $objects) {
	$left = runProcess('zfs', array('list', '-H', '-o', 'name', '-t', 'filesystem,volume,snapshot', '-r', $dataset));
	if (($left['code'] ?? 1) !== 0) return array('Whether anything was destroyed could not be read' => zfsmCommandError($left, 'zfs list failed'));
	$gone = array_diff($objects, zfsmLines($left['output']));
	// Its datasets first, as a snapshot's name has an @.
	usort($gone, function($a, $b) { return array(strpos($a, '@') !== false, $a) <=> array(strpos($b, '@') !== false, $b); });
	return $gone ? array('Destroyed before it failed' => zfsmKeepFirst($gone, ', ', 10)) : array();
}

// Snapshots only (ds@a or ds@a,b, each dataset's on its own line): the route's gate assumes no dataset can be destroyed through it. zfs deletes
// one dataset's all or none; when it refuses one's, the others' still go.
function zfsmDeleteSnapshotsReviewed($snapshots, $recursive, $token) {
	$refusal = zfsmReviewRefusal(zfsmDestroyPreview($snapshots, $recursive), $token, 'The snapshots this would delete have changed since you reviewed them. Nothing was deleted; please review them again.');
	$targets = explode("\n", $snapshots);
	if ($refusal !== '') return zfsmFailure(count($targets) > 1 ? 'Snapshots of '.count($targets).' datasets' : $snapshots, $refusal);
	$answers = array_map(function($one) use ($recursive) { return zfsmExplainBusy(deleteDatasetSnapshot($one, $recursive), explode('@', $one, 2)[0], false); }, $targets);
	return array_replace_recursive(...$answers);
}

function zfsmUnescapeMount($field) {
	return preg_replace_callback('/\\\\([0-7]{3})/', function($match) { return chr(octdec($match[1])); }, $field);
}

// [filesystem type, source, root inside that filesystem, mount point, device, the peer groups it shares mounts with or takes them from, its ID, the ID of the
// mount it is in] for each mountinfo line.
function zfsmMountinfoRows($mountinfo) {
	$rows = array();
	foreach (zfsmLines($mountinfo) as $line) {
		$sides = explode(' - ', $line, 2);
		$after = explode(' ', $sides[1] ?? '');
		$before = explode(' ', $sides[0]);
		preg_match_all('/ (?:shared|master):(\d+)/', $sides[0], $groups);
		if (isset($after[1])) $rows[] = array($after[0], zfsmUnescapeMount($after[1]), zfsmUnescapeMount($before[3] ?? ''), zfsmUnescapeMount($before[4] ?? ''), $before[2] ?? '', $groups[1], $before[0], $before[1] ?? '');
	}
	return $rows;
}

// The mounts of $dataset, and with $below of those below it and of their snapshots: [dataset, mount point, the peer groups of the mount it is in, its place in
// that one's filesystem] for each.
function zfsmDatasetMounts($mountinfo, $dataset, $below = true) {
	$rows = zfsmMountinfoRows($mountinfo);
	$by_id = array_column($rows, null, 6);
	$mounts = array();
	foreach ($rows as $row) {
		if ($row[0] !== 'zfs' || !($below ? zfsmUnderAny(explode('@', $row[1], 2)[0], array($dataset)) : $row[1] === $dataset)) continue;
		$in = $by_id[$row[7]] ?? null;
		$mounts[] = array($row[1], $row[3], $in[5] ?? array(), $in === null ? null : zfsmPathMoved($row[3], $in[3], $in[2]));
	}
	return $mounts;
}

// What is mounted inside one of $ats, and its /mnt/user view, each => null (zfsmUnderName): the files there are another dataset's.
function zfsmMountedInsideNames($mountinfo, $ats) {
	$inside = array_filter(array_column(zfsmMountinfoRows($mountinfo), 3), function($at) use ($ats) { return zfsmUnderAny($at, $ats) && !in_array($at, $ats, true); });
	return array_fill_keys(array_merge($inside, preg_filter('/^/', '/mnt/user', zfsmShareViews($inside))), null);
}

// One direction only: a container binding all of /mnt/user is not a user of every share. $but: of $shares, what is in another dataset.
function zfsmMountinfoHasShare($mountinfo, $shares, $but = array()) {
	foreach (zfsmMountinfoRows($mountinfo) as $row) if ($row[0] === 'fuse.shfs' && zfsmUnderAny($row[2], $shares) && !zfsmUnderAny($row[2], $but)) return true;
	return false;
}

// /mnt/<pool>/<share> as Unraid's user shares see it: '/<share>'. A snapshot preview's folder is none.
function zfsmShareViews($paths) {
	$shares = array();
	foreach ($paths as $path) if (!zfsmUnderAny($path, array(ZFSM_PREVIEW_ROOT)) && preg_match('~^/mnt/[^/]+(/.+)$~', $path, $match) === 1) $shares[] = $match[1];
	return $shares;
}

function zfsmContainerNames($ps_output) {
	$names = array();
	foreach (zfsmLines($ps_output) as $row) {
		$parts = explode(' ', $row, 2);
		if (count($parts) === 2) $names[$parts[0]] = $parts[1];
	}
	return $names;
}

function zfsmReadContainerNames() {
	$result = zfsmReadWithin(3, 'docker', array('ps', '--no-trunc', '--format', '{{.ID}} {{.Names}}'));
	return $result['code'] === 0 ? zfsmContainerNames($result['output'] ?? '') : array();
}

// The full ID of the container a process runs in, '' for none.
function zfsmProcessContainer($base) {
	return preg_match('~(?:/docker/|docker-)([a-f0-9]{64})~', (string)@file_get_contents($base.'/cgroup'), $match) === 1 ? $match[1] : '';
}

// Unraid's own process for /mnt/user, which opens each file there for the program that asked for it: never one to stop.
function zfsmProcessShfs($base) {
	return trim((string)@file_get_contents($base.'/comm')) === 'shfs';
}

// What stops a process that uses a folder (zfsmFolderUsers).
function zfsmProcessKind($base) {
	return zfsmProcessShfs($base) ? 'shfs' : (zfsmProcessContainer($base) ?: zfsmProcessVm($base)[0]);
}

// How a process that uses something is named: by its container, or the VM it runs. smbd names itself smbd[<address>, which Linux cuts to 15 characters: what is
// left can be another computer's address.
function zfsmProcessName($base) {
	static $containers = null;
	$container = zfsmProcessContainer($base);
	if ($container === '') {
		$vm = zfsmProcessVm($base)[1];
		if ($vm !== '') return 'VM '.zfsmSafeText($vm);
		$command = zfsmSafeText(trim((string)@file_get_contents($base.'/comm')));
		$pid = (int)basename($base);
		return zfsmStartsWith($command, 'smbd[') ? 'a computer on the network (process smbd, pid '.$pid.')' : 'process '.$command.' (pid '.$pid.')';
	}
	if ($containers === null) $containers = zfsmReadContainerNames();
	return 'container '.($containers[$container] ?? substr($container, 0, 12));
}

// Those of the server's $names (zfsmUnderName) that are in /mnt/user, as a namespace has them that has all of it mounted, or a folder above them.
function zfsmShareNames($mountinfo, $names) {
	$its = array();
	$rows = array_filter(zfsmMountinfoRows($mountinfo), function($row) { return $row[0] === 'fuse.shfs'; });
	foreach ($names as $name => $folder) foreach ($rows as $row) {
		$at = zfsmPathMoved($name, '/mnt/user'.$row[2], $row[3]);
		if ($at === null) continue;
		// To the end when it is there already: zfsmUnderName needs those that come with null last.
		unset($its[$at]);
		$its[$at] = $folder;
	}
	return $its;
}

// Whether a namespace began as a copy of the $server's, as a VM's and the Docker service's do: the same filesystem is at /.
function zfsmNamespaceCopied($mountinfo, $server) {
	$root = function($mounts) { return array_column(zfsmMountinfoRows($mounts), 4, 3)['/'] ?? null; };
	return $root($server) !== null && $root($mountinfo) === $root($server);
}

// How a namespace with $mounts of a dataset (zfsmDatasetMounts), $through: with its share too, uses it, '' when it only can, and its mount points there. An unmount
// on the server, $here there, takes those at the same place in a folder that follows the server's (Docker's Read/Write - Slave), unless a process there uses it.
function zfsmNamespaceUse($mounts, $here, $through) {
	$names = array();
	foreach ($mounts as list($name, $at, $groups, $place)) {
		$follows = array_filter($here, function($own) use ($name, $groups, $place) { return array($own[0], $own[3]) === array($name, $place) && array_intersect($own[2], $groups); });
		if (!$follows) return array('has it mounted', array());
		$names[] = $at;
	}
	return array($through ? 'may be using it through /mnt/user' : '', $names);
}

// The mountpoints under a dataset, or $mounted for it alone, plus their /mnt/user views, each => the folder it comes with (zfsmUnderName), the share views
// alone, and the devices of its volumes and of their partitions; null when zfs can't list them.
function zfsmDatasetPaths($dataset, $mounted = null) {
	$mounts = runProcess('zfs', array_merge(array('list', '-H'), $mounted === null ? array('-r') : array(), array('-t', 'filesystem,volume', '-o', 'name,mountpoint', $dataset)));
	if (($mounts['code'] ?? 1) !== 0) return null;
	$paths = $mounted ?? array();
	$views = $shares = $devices = array();
	foreach (zfsmLines($mounts['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if ($mounted === null && count($parts) === 2 && ($parts[1][0] ?? '') === '/' && $parts[1] !== '/') $paths[] = rtrim($parts[1], '/');
		// udev writes a + for a space there.
		$device = $parts[1] === '-' ? @readlink(zfsmStatePath('/dev/zvol/').strtr($parts[0], ' ', '+')) : false;
		if ($device === false) continue;
		$devices[] = '/dev/'.basename($device);
		foreach (glob(zfsmStatePath('/dev/').basename($device).'p*') ?: array() as $partition) $devices[] = '/dev/'.basename($partition);
	}
	// Each folder at a pool's root is a share.
	foreach ($paths as $path) if (dirname($path) === '/mnt') $paths = array_merge($paths, glob($path.'/*', GLOB_ONLYDIR) ?: array());
	foreach ($paths as $path) foreach (zfsmShareViews(array($path)) as $share) {
		$shares[] = $share;
		$views['/mnt/user'.$share] = $path;
	}
	return array(array_fill_keys($paths, '') + $views, $shares, $devices);
}

// Whether $at is under one of $names, and in the folder that name comes with, '' for none: through /mnt/user, a file of that name can be on another disk.
// Not when the deepest it is under comes with null, another dataset's: those are the last of $names.
function zfsmUnderName($at, $names) {
	$under = 0;
	foreach ($names as $name => $folder) {
		if ($folder === null && !$under) return false;
		$real = strlen($name) > $under ? zfsmPathMoved($at, $name, (string)$folder) : null;
		if ($real === null) continue;
		if ($folder === null) return false;
		if ($folder === '' || file_exists($real)) $under = strlen($name);
	}
	return $under > 0;
}

// A process whose working directory or an open file is under $names (zfsmUnderName), as its namespace has them, a volume first; '' when it has none.
function zfsmProcessUser($base, $names) {
	$links = array(@readlink($base.'/cwd'));
	foreach (glob($base.'/fd/*', GLOB_NOSORT) ?: array() as $fd) $links[] = @readlink($fd);
	foreach (array_merge(preg_grep('~^/dev/zd~', $links), $links) as $link) {
		if (!is_string($link) || !zfsmUnderName($link, $names)) continue;
		return zfsmProcessShfs($base) ? zfsmSafeText($link).' is open through /mnt/user' : zfsmProcessName($base).' is using '.zfsmSafeText($link);
	}
	return '';
}

// Each process but this one, its /proc folder => its mount namespace; a null when $seconds ran out before the last.
function zfsmProcesses($seconds, $proc) {
	$deadline = microtime(true) + $seconds;
	foreach (glob($proc.'/[0-9]*', GLOB_ONLYDIR) ?: array() as $base) {
		if (microtime(true) > $deadline) {
			yield $base => null;
			return;
		}
		$namespace = @readlink($base.'/ns/mnt');
		if ((int)basename($base) !== getmypid() && $namespace !== false) yield $base => $namespace;
	}
}

// What the kernel's iSCSI target has open, which no process or holder shows: [the device, or the path of the image file, its name there].
function zfsmTargetHolds() {
	$holds = array();
	foreach (glob(zfsmStatePath('/sys/kernel/config/target/core').'/*/*/info') ?: array() as $info) {
		if (preg_match('/^\s+(?:iBlock device: (\S+) |TCM FILEIO ID: \d+ +File: (.+)  Size: \d+  Mode: )/m', (string)@file_get_contents($info), $found) !== 1) continue;
		$at = $found[2] ?? '/dev/'.$found[1];
		// Its path is as its owner typed it; a volume can be given as a file too, by its link under /dev/zvol.
		if (strncmp($at, '/dev/', 5) !== 0) $at = realpath($at) ?: $at;
		elseif (($link = @readlink(zfsmStatePath($at))) !== false) $at = '/dev/'.basename($link);
		$holds[] = array($at, basename(dirname($info)));
	}
	return $holds;
}

// Which of $devices (zfsmDatasetPaths) are mounted, are open for iSCSI, or have a device made on them, as an encrypted disk does: no process shows it.
function zfsmVolumesHeld($mountinfo, $devices) {
	$held = array();
	foreach (zfsmMountinfoRows($mountinfo) as $row) if (in_array($row[1], $devices, true)) $held[] = $row[1].' is mounted at '.zfsmSafeText($row[3]);
	foreach (zfsmTargetHolds() as $hold) if (in_array($hold[0], $devices, true)) $held[] = $hold[0].' is open for iSCSI as '.zfsmSafeText($hold[1]);
	foreach ($devices as $device) foreach (glob(zfsmStatePath('/sys/class/block').'/'.basename($device).'/holders/*') ?: array() as $holder) {
		$name = trim((string)@file_get_contents($holder.'/dm/name'));
		$held[] = $device.' is open as /dev/'.zfsmSafeText($name === '' ? basename($holder) : 'mapper/'.$name);
	}
	return $held;
}

// Disk images below one of $names (zfsmUnderName) that are mounted, as Unraid mounts docker.img and libvirt.img, or open for iSCSI: no process has the file open.
function zfsmImagesHeld($names) {
	$users = array();
	foreach (glob(zfsmStatePath('/sys/class/block').'/loop*/loop/backing_file') ?: array() as $loop) {
		$image = rtrim((string)@file_get_contents($loop), "\n");
		if (zfsmUnderName($image, $names)) $users[] = 'this server has a disk image mounted from '.zfsmSafeText($image);
	}
	foreach (zfsmTargetHolds() as $hold) if (zfsmUnderName($hold[0], $names)) $users[] = 'this server has a disk image open for iSCSI from '.zfsmSafeText($hold[0]);
	return $users;
}

// Who is using a dataset or one below it (zfsmDatasetUserKinds).
function zfsmDatasetUsers($dataset, $proc = '/proc', $seconds = 3, $volumes = true) {
	return array_keys(zfsmDatasetUserKinds($dataset, $proc, $seconds, $volumes));
}

// Who is using a dataset, and with $below those below it: containers holding it, processes with a file open under it, disk images held in it (zfsmImagesHeld),
// and what has one of its volumes, unless $volumes is false. Text => what stops it, as zfsmFolderUsers has it. Best effort.
function zfsmDatasetUserKinds($dataset, $proc = '/proc', $seconds = 3, $volumes = true, $below = true) {
	$server = (string)@file_get_contents($proc.'/self/mountinfo');
	$here = zfsmDatasetMounts($server, $dataset, $below);
	$ats = array_column($here, 1);
	$listed = zfsmDatasetPaths($dataset, $below ? null : $ats);
	list($names, $shares, $devices) = $listed ?? array(array(), array(), array());
	if (!$volumes) $devices = array();
	// zfs lists no path for a legacy mountpoint.
	if ($listed !== null) $names += array_fill_keys($ats, '');
	$others = function($mountinfo, $ats) use ($below) { return $below ? array() : zfsmMountedInsideNames($mountinfo, $ats); };
	$not = $others($server, $ats);
	$names = array_diff_key($names, $not);
	// Each namespace => the names it can be used under there (zfsmUnderName).
	$disks = array_fill_keys($devices, '');
	$seen = array(@readlink('/proc/self/ns/mnt') => $names + $disks + $not);
	// Without $below, the server's mounts alone say where the dataset is.
	$unread = $listed === null ? 'zfs could not list its mountpoints' : (!$below && $server === '' ? 'the mount list could not be read' : '');
	$users = array_fill_keys($unread !== '' ? array('('.$unread.', so open files were not checked)') : array_merge(zfsmVolumesHeld($server, $devices), zfsmImagesHeld($names + $not)), '');
	foreach (zfsmProcesses($seconds, $proc) as $base => $namespace) {
		if ($namespace === null) {
			$users['(stopped looking after '.$seconds.' seconds, there may be more)'] = '';
			break;
		}
		if (!isset($seen[$namespace])) {
			$mountinfo = @file_get_contents($base.'/mountinfo');
			// A process that just exited leaves its namespace to the next one in it.
			if ($mountinfo === false) continue;
			$mounts = zfsmDatasetMounts($mountinfo, $dataset, $below);
			// A copy of the server's mounts is in the way of an unmount, not of a rollback: there only what is open counts.
			list($how, $its) = !$below && zfsmNamespaceCopied($mountinfo, $server) ? array('', array_column($mounts, 1))
				: zfsmNamespaceUse($mounts, $here, zfsmMountinfoHasShare($mountinfo, $shares, zfsmShareViews(array_keys($not))));
			$seen[$namespace] = array_fill_keys($its, '') + $disks + ($how === '' ? zfsmShareNames($mountinfo, $names + $not) : array()) + $others($mountinfo, $its);
			if ($how !== '') $users[zfsmProcessName($base).' '.$how] = zfsmProcessKind($base);
		}
		$user = $seen[$namespace] ? zfsmProcessUser($base, $seen[$namespace]) : '';
		if ($user !== '') $users[$user] = zfsmProcessKind($base);
	}
	return $users;
}

// $path as it is named where $from is $to; null when it is not at or below $from.
function zfsmPathMoved($path, $from, $to) {
	$from = rtrim($from, '/');
	return zfsmUnderAny($path, array($from)) ? rtrim($to, '/').substr($path, strlen($from)) : null;
}

// Where the folder $path is, as each mount table names it: its device => its path in that filesystem, and in the user shares when it can be in
// one; null when it could not be read. $mounts: this process's rows.
function zfsmMountPlace($path, $mounts) {
	$device = @stat($path)['dev'] ?? null;
	if ($device === null) return null;
	// Linux's own packing of major and minor (gnu_dev_major).
	$device = ((($device >> 8) & 0xfff) | (($device >> 32) & ~0xfff)).':'.(($device & 0xff) | (($device >> 12) & ~0xff));
	foreach ($mounts as $row) {
		$inside = $row[4] === $device ? zfsmPathMoved($path, $row[3], $row[2]) : null;
		if ($inside !== null) return array($device => $inside) + array_filter(array('fuse.shfs' => zfsmShareViews(array($path))[0] ?? ''));
	}
	return null;
}

// How the folder $path, which is at $place (zfsmMountPlace), shows among a namespace's $mounts: [each mount point that is it or part of it => how,
// its names below the others (zfsmUnderName), each of those others but the user shares => its peer groups].
function zfsmPlaceSeen($mounts, $place, $path) {
	$mounted = $names = $above = array();
	foreach ($mounts as $row) {
		$inside = $place[$row[4]] ?? $place[$row[0]] ?? null;
		if ($inside === null) continue;
		if (zfsmUnderAny($row[2], array($inside))) {
			$mounted[$row[3]] = $row[0] === 'fuse.shfs' ? 'may be using it through /mnt/user' : 'has it or part of it mounted';
			continue;
		}
		$below = zfsmPathMoved($inside, $row[2], $row[3]);
		if ($below === null) continue;
		$names[$below] = $row[0] === 'fuse.shfs' ? $path : '';
		if ($row[0] !== 'fuse.shfs') $above[$row[3]] = $row[5];
	}
	return array($mounted, $names, $above);
}

// Which of a namespace's mounts $above the folder (zfsmPlaceSeen) would not show a dataset made in its place, as Docker mounts a folder by default => how. They
// are in none of the peer groups of the server's own, $here; one just like the server's at the same place is a copy of it.
function zfsmPlaceApart($above, $here) {
	$groups = array_merge(array(), ...array_values($here));
	$apart = array_filter($above, function($its, $at) use ($here, $groups) { return $its !== ($here[$at] ?? null) && !array_intersect($its, $groups); }, ARRAY_FILTER_USE_BOTH);
	return array_fill_keys(array_keys($apart), 'has a folder above it mounted, and would find it empty');
}

// Who would lose the folder $path if a dataset took its place, by a mount, a disk image, an open file or a working directory: text => the full ID of the
// container it is, the UUID of the VM, 'shfs' for a file open through /mnt/user, '' for any other. null when none was found and not all could be read in $seconds.
function zfsmFolderUsers($path, $proc = '/proc', $seconds = 10) {
	$mounts = zfsmMountinfoRows((string)@file_get_contents($proc.'/self/mountinfo'));
	$place = zfsmMountPlace($path, $mounts);
	if ($place === null) return null;
	list($here, $names, $above) = zfsmPlaceSeen($mounts, $place, $path);
	$names += array_fill_keys(array_keys($here), '');
	$users = array_fill_keys(array_merge(array_map(function($at) { return 'this server has it or part of it mounted at '.zfsmSafeText($at); }, array_keys($here)), zfsmImagesHeld($names)), '');
	$self = @readlink('/proc/self/ns/mnt');
	$seen = array($self => $names);
	// A namespace that has the folder mounted is named once, whatever its processes have open.
	$named = array();
	foreach (zfsmProcesses($seconds, $proc) as $base => $namespace) {
		if ($namespace === null) return $users ? $users + array('(stopped looking after '.$seconds.' seconds, there may be more)' => '') : null;
		if (!isset($seen[$namespace])) {
			$mountinfo = @file_get_contents($base.'/mountinfo');
			if ($mountinfo === false) continue;
			list($mounted, $seen[$namespace], $its) = zfsmPlaceSeen(zfsmMountinfoRows($mountinfo), $place, $path);
			// A VM's namespace, and the Docker service's, starts as a copy of the server's, so what is mounted in both is not its own.
			$mounted = array_diff_key($mounted, $here) + zfsmPlaceApart($its, $above);
			if ($mounted) {
				$named[$namespace] = zfsmProcessName($base).' '.reset($mounted);
				$users[$named[$namespace]] = zfsmProcessKind($base);
			}
		}
		$user = isset($named[$namespace]) ? '' : zfsmProcessUser($base, $seen[$namespace]);
		if ($user === '') continue;
		$users[$user] = zfsmProcessKind($base);
		if ($namespace !== $self) $named[$namespace] = $user;
	}
	return $users;
}

function zfsmActionLogLines($title, $answer) {
	$lines = array();
	foreach ($answer['succeeded'] ?? array() as $subject => $value) $lines[] = $title.': '.$subject.' succeeded';
	foreach ($answer['failed'] ?? array() as $subject => $message) $lines[] = $title.': '.$subject.' failed: '.(is_scalar($message) ? $message : 'see the dialog');
	foreach ($answer['said'] ?? array() as $subject => $note) $lines[] = $title.': '.$subject.': '.$note;
	return $lines;
}

// Who uses each busy subject (zfsmBusyExplained): the subject when it names a dataset (Lock names the one that was busy), else $dataset.
function zfsmExplainBusy($answer, $dataset, $again = true) {
	foreach ($answer['failed'] ?? array() as $subject => $message) $answer['failed'][$subject] = zfsmBusyExplained($message, zfsmValidDatasetName($subject) ? $subject : $dataset, $again);
	return $answer;
}

function zfsmUsingNow($users, $again = true) {
	return 'Using it now: '.implode('; ', array_slice($users, 0, 10)).($again ? '. Stop what uses it, then try again' : '');
}

// $message, with who uses $dataset when zfs says 'dataset is busy' (libzfs_util.c, libzfs_mount.c) or a name it quotes 'is busy' (libzfs_crypto.c), else
// what may hold it. Give it zfs's words only: a dataset named in the plugin's may hold them. $again: whether the user can do the same again.
function zfsmBusyExplained($message, $dataset, $again = true) {
	$plain = is_string($message) ? preg_replace("/'[^']*'/", "''", $message) : '';
	if (preg_match("/\\bdataset is busy\\b|'' is busy\\b/", $plain) !== 1) return $message;
	$users = zfsmDatasetUsers($dataset);
	if ($users) return rtrim($message, '. ').'. '.zfsmUsingNow($users, $again);
	// Lock and a switch unmount each dataset using the key before zfs unload-key: what still holds it is likely an open volume.
	if (strpos($plain, "Key unload error: '' is busy") === 0) return rtrim($message, '. ').'. No process using its files could be found: a volume that uses its key may be open, such as a running VM\'s disk.';
	// Only an unmount: a held snapshot's destroy is busy too (dsl_destroy.c).
	$inside = preg_match("/cannot unmount '(.*?)': pool or dataset is busy/", $message, $busy) === 1 ? zfsmMountedInside($dataset, $busy[1]) : array();
	return rtrim($message, '. ').'. '.($inside ? $inside[0].' is mounted inside the folder of '.$inside[1].', but is not below it by name, so zfs leaves it mounted: move its mountpoint or unmount it first.' : 'No process using it could be found; a reboot may clear a stale mount.');
}

// Of the host's mounts, a dataset mounted in $folder, that of $dataset or one below it, but not below it by name, which zfs unmount leaves (zfs_unmountall
// takes those below by name) and so finds busy: array(it, the nearest whose folder holds it); array() when none, or the mounts could not be read.
function zfsmMountedInside($dataset, $folder) {
	$mountinfo = @file_get_contents(zfsmStatePath('/proc/self/mountinfo'));
	$rows = array_filter(zfsmMountinfoRows(is_string($mountinfo) ? $mountinfo : ''), function($row) { return $row[0] === 'zfs'; });
	$ours = array_filter($rows, function($row) use ($dataset) { return zfsmUnderAny(explode('@', $row[1], 2)[0], array($dataset)); });
	foreach (array_diff_key($rows, $ours) as $row) {
		if (!zfsmStartsWith($row[3], rtrim($folder, '/').'/')) continue;
		$holders = array_filter($ours, function($owner) use ($row) { return zfsmStartsWith($row[3], rtrim($owner[3], '/').'/'); });
		usort($holders, function($left, $right) { return strlen($right[3]) <=> strlen($left[3]); });
		if ($holders) return array($row[1], $holders[0][1]);
	}
	return array();
}

?>
