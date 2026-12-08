<?php
// Take Over's moves of the copies Syncoid made here (include/ZFSMScheduleTakeOver.php) to where the scheduled copies of their sources go.

// A copy and those below it: whether each is mounted, what it wrote since its newest snapshot, and whose key it uses.
define('ZFSM_TAKE_OVER_STATE', array('list', '-H', '-p', '-o', 'name,type,written,encryption,encryptionroot,mounted', '-t', 'filesystem,volume', '-r'));

// zfsmTakeOverMovesPlan's of $copies by the schedules saved now; why Take Over can't go on when a copy of one of $datasets is there and they
// can't be read.
function zfsmTakeOverMoving($copies, $seen, $rows, $datasets, $cfg) {
	if (!array_intersect($copies, $datasets)) return array(array(), array());
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	return zfsmTakeOverMovesPlan($copies, $seen, $rows, $datasets, $read['valid'], $cfg);
}

// The copies in $copies (copy => source; $seen: zfsmTakeOverSeen's) of $datasets, those Take Over marks (listed as $rows), each with those below
// it, by where $jobs put their copies: array(each that moves => array(its source, where, Copy Under), each that stays => why).
function zfsmTakeOverMovesPlan($copies, $seen, $rows, $datasets, $jobs, $cfg) {
	$tops = array_filter($copies, function($source) use ($datasets) { return in_array($source, $datasets, true); });
	$name = zfsmNewSnapshotName($cfg, time());
	$moves = $stays = array();
	foreach ($tops as $copy => $source) {
		if (zfsmTakeOverCopyAbove($copy, $tops) !== null) continue;
		$place = zfsmTakeOverMovePlace($copy, $source, $rows[$source], $jobs, $name);
		$why = is_string($place) ? $place : zfsmTakeOverMoveWhy($copy, $source, $place[0], $copies, $seen, $jobs, $cfg);
		if ($why === '') $moves[$copy] = array($source, $place[0], $place[1]);
		else $stays[$copy] = $why;
	}
	return zfsmTakeOverNewest($moves, $stays, $seen);
}

// Where the scheduled copies of $source, listed as $row, go here once taken over: the copies job it follows, whose run then takes it with a
// snapshot named $name (zfsmScheduleTakes), or a repeat of its own sends there; with Copy Under. Why $copy can't move there when none go
// here, or they go into another pool.
function zfsmTakeOverMovePlace($copy, $source, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($source, $jobs, 'zfsmScheduleCopiesUnder');
	$own = function($other) use ($job, $source) { return zfsmScheduleCopiesOwnRepeat($job, $other, $source); };
	$takes = $job !== null && (zfsmScheduleTakes($job, $jobs, $source, zfsmTakeOverRow($row), $name) || array_filter($jobs, $own));
	if (!$takes || $job['server'] !== '' || !zfsmScheduleRepeats($job['every'])) {
		return 'no scheduled copies of '.$source.' go under a dataset on this server yet: to move it, Cancel, set Replication first, then Take Over';
	}
	$pool = explode('/', $job['dest'])[0];
	if ($pool !== explode('/', $copy)[0]) return $source.'\'s copies go into pool '.$pool.', and a copy can\'t move to another pool';
	return array(zfsmScheduleCopiesDest($job, $source), $job['dest']);
}

// Why $copy, of $source, can't move to $target: a dataset is there (or that can't be read), its newest snapshot is not on $source,
// zfsmTakeOverStateWhy's reasons, or a schedule sends copies into it; '' when it can.
function zfsmTakeOverMoveWhy($copy, $source, $target, $copies, $seen, $jobs, $cfg) {
	$free = $copy === $target ? true : zfsmDatasetMissing($target);
	if ($free !== true) return $free === null ? 'whether it can move could not be read: '.$target.' could not be read' : $target.' already exists';
	if (!isset($seen[$source]['guids'][$seen[$copy]['newest']])) return 'its newest snapshot, '.$seen[$copy]['snapshot'].', is not on '.$source.', so a scheduled copy could not add to it';
	$state = zfsmTakeOverCopyState($copy);
	$why = is_string($state) ? $state : zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $seen, $cfg);
	if ($why !== '' || $copy === $target) return $why;
	// '': a repeat set in Replicate that sends into it stops it too, as nothing here makes that repeat follow it.
	$into = zfsmScheduleCopiesInto('', $copy, $jobs);
	return $into === '' ? '' : 'a schedule sends copies into it ('.$into.')';
}

// Why $copy, of $source, can't move to $target, by $state (zfsmTakeOverCopyState): one below it is no copy of one below $source, it or one below
// it changed since its newest snapshot, or zfs would not rename it out from under the key it uses. '' when none.
function zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $seen, $cfg) {
	foreach ($state as $name => $row) {
		if ($name !== $copy && !zfsmUnderAny($copies[$name] ?? '', array($source))) return $name.' is below it but is no copy of a dataset below '.$source.': move it out first';
	}
	foreach ($state as $name => $row) {
		if ($row['written'] === 0) continue;
		$since = 'changed by '.zfsmSize($row['written'], $cfg['size_units'] ?? 'binary').' since its newest snapshot, '.$seen[$name]['snapshot'].': roll it back to that in Snapshots Admin first';
		return $name === $copy ? 'it '.$since : $name.' below it '.$since;
	}
	$root = $state[$copy]['root'];
	return $root === '-' || $root === $copy || zfsmUnderAny($target, array($root)) ? '' : 'it uses the key of '.$root.', and '.$target.' is not below '.$root;
}

// $copy and those below it, by name (ZFSM_TAKE_OVER_STATE): type, written, whose key it uses (- for none), whether it was received decrypted
// (a key above it), and whether it is mounted; else why not read.
function zfsmTakeOverCopyState($copy) {
	$listed = runProcess('zfs', array_merge(ZFSM_TAKE_OVER_STATE, array($copy)));
	$why = zfsmTakeOverUnread($listed, 'zfsmTakeOverStateLine');
	if ($why !== '') return 'whether it can move could not be read: '.$why;
	$state = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($name, $type, $written, $crypt, $root, $mounted) = explode("\t", $line);
		$state[$name] = array('type' => $type, 'written' => (int)$written, 'root' => $root, 'decrypted' => $crypt !== 'off' && $root !== $name, 'mounted' => $mounted === 'yes');
	}
	return $state;
}

// Whether $line is one of ZFSM_TAKE_OVER_STATE's.
function zfsmTakeOverStateLine($line) {
	return preg_match("/^([^\t]+)\t(?:filesystem|volume)\t[0-9]+\t[^\t]+\t([^\t]+)\t(?:yes|no|-)$/D", $line, $name) === 1 && zfsmValidDatasetName($name[1]) && ($name[2] === '-' || zfsmValidDatasetName($name[2]));
}

// Of $moves (zfsmTakeOverMovesPlan's), the newest of each source's moves: its newest snapshot is the latest on the source (the first by name
// of those as new); each other stays, in $stays, saying so. array($moves, $stays).
function zfsmTakeOverNewest($moves, $stays, $seen) {
	ksort($moves, SORT_STRING);
	$first = array();
	foreach ($moves as $copy => list($source)) {
		$at = $seen[$source]['guids'][$seen[$copy]['newest']];
		if (!isset($first[$source]) || $at > $first[$source][1]) $first[$source] = array($copy, $at);
	}
	foreach ($moves as $copy => list($source)) {
		if ($first[$source][0] === $copy) continue;
		$as = $seen[$source]['guids'][$seen[$copy]['newest']] === $first[$source][1];
		$stays[$copy] = $first[$source][0].', a '.($as ? 'copy of '.$source.' as new' : 'newer copy of '.$source).', moves instead';
		unset($moves[$copy]);
	}
	ksort($stays, SORT_STRING);
	return array($moves, $stays);
}

// Makes $copy and each below it as a copy made here is (zfsmReplicateReceiveArgs): unmounted, deepest first, canmount=noauto or a volume's
// volmode=none, Read Only, and marked decrypted where it was received so; then renames it to $target under $dest, unless it is there.
// array('' or why not, whether each is unmounted and Read Only by then, those it unmounted).
function zfsmTakeOverMove($copy, $target, $dest, $jobs, $cfg) {
	$state = zfsmTakeOverCopyState($copy);
	if (is_string($state)) return array($state, false, array());
	$unmounted = array();
	foreach (zfsmTakeOverSettings($state) as $args) {
		$done = runProcess('zfs', $args);
		// Only the decrypted mark comes after Read Only.
		if (($done['code'] ?? 1) !== 0) return array(zfsmCommandError($done, 'zfs '.$args[0].' failed'), $args[1] === ZFSM_REPLICA_RAW.'=off', $unmounted);
		if ($args[0] === 'unmount') $unmounted[] = $args[1];
	}
	if ($copy === $target) return array('', false, array());
	$why = zfsmScheduleCopiesRename($dest, $copy, $target, $jobs, $cfg);
	return array($why !== '' && !zfsmRenameLanded($copy, $target) ? $why : '', true, $unmounted);
}

// The zfs commands zfsmTakeOverMove runs on $state (zfsmTakeOverCopyState's), in order.
function zfsmTakeOverSettings($state) {
	$unmount = $set = array();
	foreach (array_reverse($state, true) as $name => $row) if ($row['mounted']) $unmount[] = array('unmount', $name);
	foreach ($state as $name => $row) $set[$row['type'] === 'volume' ? 'volmode=none' : 'canmount=noauto'][] = $name;
	$decrypted = array_keys(array_filter($state, function($row) { return $row['decrypted']; }));
	$settings = $unmount;
	foreach ($set as $how => $names) $settings[] = array_merge(array('set', $how, 'readonly=on'), $names);
	if ($decrypted) $settings[] = array_merge(array('set', ZFSM_REPLICA_RAW.'=off'), $decrypted);
	return $settings;
}

// Moves each of $moving (zfsmTakeOverPreview's) by zfsmTakeOverMove, logging each: array(those moved, as "<copy> to <where>", each that did not
// => array(its source, why, whether it is unmounted and Read Only, those it unmounted)).
function zfsmTakeOverMoves($moving, $cfg) {
	$read = $moving ? zfsmScheduleRead() : null;
	$moved = $failed = array();
	foreach ($moving as $copy => list($source, $target, $dest)) {
		list($why, $settled, $unmounted) = $read === null ? array(zfsmScheduleUnreadable(), false, array()) : zfsmTakeOverMove($copy, $target, $dest, $read['valid'], $cfg);
		if ($why !== '') $failed[$copy] = array($source, $why, $settled, $unmounted);
		if ($why !== '' || $copy === $target) continue;
		$moved[] = $copy.' to '.$target;
		zfsmLog('Moved '.$copy.' to '.$target.', a copy of '.$source.' that Syncoid made', LOG_NOTICE);
	}
	return array($moved, $failed);
}

// What Take Over of $zdataset says of $failed (zfsmTakeOverMoves'), '' when none: each, what it changed there, and that the first scheduled copy
// of its source is a full one.
function zfsmTakeOverUnmoved($zdataset, $failed) {
	if (!$failed) return '';
	$each = array();
	foreach ($failed as $copy => list($source, $why, $settled, $unmounted)) {
		$left = $unmounted ? '. Unmounted already: '.zfsmKeepFirst($unmounted, ', ') : '';
		$each[] = $copy.' did not move: '.$why.($settled ? '. It is unmounted and Read Only where it was' : $left);
	}
	return $zdataset.' taken over, but '.implode('; ', $each).'. The first scheduled copy of '.implode(', and of ', array_column($failed, 0)).(count($failed) > 1 ? ',' : '').' sends in full';
}
