<?php
// What a destroy or rollback would remove, read with dry runs, then the destroy that was reviewed. Who keeps a dataset busy: ZFSMUsers.php.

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

function zfsmActionLogLines($title, $answer) {
	$lines = array();
	foreach ($answer['succeeded'] ?? array() as $subject => $value) $lines[] = $title.': '.$subject.' succeeded';
	foreach ($answer['failed'] ?? array() as $subject => $message) $lines[] = $title.': '.$subject.' failed: '.(is_scalar($message) ? $message : 'see the dialog');
	foreach ($answer['said'] ?? array() as $subject => $note) $lines[] = $title.': '.$subject.': '.$note;
	return $lines;
}

?>
