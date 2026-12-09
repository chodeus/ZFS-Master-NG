<?php
// Take Over's moves of the copies Syncoid made here (include/ZFSMScheduleTakeOver.php) to where the scheduled copies of their sources go.

// A copy and those below it: whether each is mounted, what it wrote since its newest snapshot, and whose key it uses.
define('ZFSM_TAKE_OVER_STATE', array('list', '-H', '-p', '-o', 'name,type,written,encryption,encryptionroot,mounted', '-t', 'filesystem,volume', '-r'));

// zfsmTakeOverMovesPlan's of $copies by the schedules saved now; why Take Over can't go on when a copy of one of $datasets is there and they
// can't be read.
function zfsmTakeOverMoving($copies, $seen, $rows, $datasets, $cfg) {
	if (!array_intersect($copies, $datasets)) return array(array(), array(), array());
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	return zfsmTakeOverMovesPlan($copies, $seen, $rows, $datasets, $read['valid'], $cfg);
}

// The copies in $copies (copy => source; $seen: zfsmTakeOverSeen's) of $datasets, listed as $rows, by where $jobs put their copies (zfsmTakeOverBelow's):
// array(each that moves => array(its source, where, Copy Under, the sources of those it takes along), each that stays => why, each taken along that
// sends in full => why).
function zfsmTakeOverMovesPlan($copies, $seen, $rows, $datasets, $jobs, $cfg) {
	$tops = array_filter($copies, function($source) use ($datasets) { return in_array($source, $datasets, true); });
	$name = zfsmNewSnapshotName($cfg, time());
	$moves = $stays = $below = array();
	foreach ($tops as $copy => $source) {
		$place = zfsmTakeOverMovePlace($copy, $source, $rows[$source], $jobs, $name);
		if (zfsmTakeOverCopyAbove($copy, $tops) !== null) {
			$below[$copy] = $place;
			continue;
		}
		$why = is_string($place) ? $place : zfsmTakeOverMoveWhy($copy, $source, $place[0], $copies, $seen, $jobs, $cfg);
		if ($why === '') $moves[$copy] = array($source, $place[0], $place[1], array());
		else $stays[$copy] = $why;
	}
	list($moves, $stays) = zfsmTakeOverNewest($moves, $stays, $seen);
	return zfsmTakeOverBelow($moves, $stays, $below, $tops, $seen);
}

// Where the scheduled copies of $source, listed as $row, go here once taken over: the copies job it follows, whose run then takes it with a
// snapshot named $name (zfsmScheduleTakes), or a repeat of its own sends there. Why $copy can't move there when none do, or in another pool.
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

// Why $copy, of $source, can't move to $target: zfsmTakeOverTargetWhy's reasons, its newest snapshot is not on $source, zfsmTakeOverStateWhy's
// reasons, or zfsmTakeOverScheduledWhy's; '' when it can.
function zfsmTakeOverMoveWhy($copy, $source, $target, $copies, $seen, $jobs, $cfg) {
	// One already there stays where it is, and scheduled copies go into it, whatever holds it.
	$why = $target === $copy ? '' : zfsmTakeOverTargetWhy($copy, $source, $target, $copies);
	if ($why !== '') return $why;
	$why = zfsmTakeOverNotOn($copy, $source, $seen);
	if ($why !== '') return $why;
	$state = zfsmTakeOverCopyState($copy);
	$why = is_string($state) ? $state : zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $seen, $cfg);
	return $why !== '' || $copy === $target ? $why : zfsmTakeOverScheduledWhy($copy, $jobs);
}

// Why $copy, of $source, can't move to $target, another name: it is below $copy, a dataset is there (or that can't be read), or
// zfsmTakeOverInside's reason; '' when none.
function zfsmTakeOverTargetWhy($copy, $source, $target, $copies) {
	if (zfsmUnderAny($target, array($copy))) return $target.' would be below it, and zfs can\'t move a dataset below itself';
	$free = zfsmDatasetMissing($target);
	if ($free !== true) return $free === null ? 'whether it can move could not be read: '.$target.' could not be read' : $target.' already exists';
	return zfsmTakeOverInside($target, $source, $copies);
}

// Why $jobs stop $copy moving: one sends copies into it, or one is set for it or one below it, which would name a dataset gone; '' when none.
function zfsmTakeOverScheduledWhy($copy, $jobs) {
	// '': a repeat set in Replicate that sends into it stops it too, as nothing here makes that repeat follow it.
	$into = zfsmScheduleCopiesInto('', $copy, $jobs);
	if ($into !== '') return 'a schedule sends copies into it ('.$into.')';
	foreach ($jobs as $job) {
		if (zfsmUnderAny($job['dataset'], array($copy))) return 'a schedule is set for it or one below it ('.zfsmScheduleWhat($job).')';
	}
	return '';
}

// Why $target, for a copy of $source, can't be inside another of $copies: zfs recv -F of that one's send -R replaces or destroys what is not
// a copy of the same dataset below its source; '' when none is.
function zfsmTakeOverInside($target, $source, $copies) {
	foreach ($copies as $other => $of) {
		if (strpos($target, $other.'/') === 0 && $of.substr($target, strlen($other)) !== $source) return $target.' would be inside '.$other.', a copy Syncoid made of '.$of;
	}
	return '';
}

// Why a scheduled copy of $source could not add to its copy $copy: the copy's newest snapshot is not on $source; '' when it is.
function zfsmTakeOverNotOn($copy, $source, $seen) {
	if (isset($seen[$source]['guids'][$seen[$copy]['newest']])) return '';
	return 'its newest snapshot, '.$seen[$copy]['snapshot'].', is not on '.$source.', so a scheduled copy could not add to it';
}

// Why $copy, of $source, can't move to $target, by $state (zfsmTakeOverCopyState): one below it is no copy of the same dataset below $source, it
// or one below it changed since its newest snapshot, or zfs would not rename it away from the key it uses (zfsmTakeOverKeyAbove). '' when none.
function zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $seen, $cfg) {
	foreach ($state as $name => $row) {
		$of = $source.substr($name, strlen($copy));
		if (($copies[$name] ?? '') !== $of) return $name.' is below it but is no copy of '.$of.': move it out first';
	}
	foreach ($state as $name => $row) {
		if ($row['written'] === 0) continue;
		$since = 'changed by '.zfsmSize($row['written'], $cfg['size_units'] ?? 'binary').' since its newest snapshot, '.$seen[$name]['snapshot'].': roll it back to that in Snapshots Admin first';
		return $name === $copy ? 'it '.$since : $name.' below it '.$since;
	}
	$root = $state[$copy]['root'];
	if ($root === '-' || $root === $copy) return '';
	return zfsmUnderAny($target, array($root)) ? zfsmTakeOverKeyAbove($target, $root) : 'it uses the key of '.$root.', and '.$target.' is not below '.$root;
}

// Why zfs would not rename a copy using $root's key, not its own, to $target below $root: the nearest dataset above $target uses another key or
// none, as zfs moves such a copy only under its own key (dsl_dir_rename_crypt_check); '' when it is $root's.
function zfsmTakeOverKeyAbove($target, $root) {
	$above = $target;
	while (($cut = strrpos($above, '/')) !== false) {
		$above = substr($above, 0, $cut);
		if ($above === $root) return '';
		$missing = zfsmDatasetMissing($above);
		if ($missing === null) return 'whether it can move could not be read: '.$above.' could not be read';
		if ($missing) continue;
		$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'encryptionroot', $above));
		$why = zfsmTakeOverUnread($read, function($line) { return $line === '-' || zfsmValidDatasetName($line); });
		$key = trim($read['output'] ?? '');
		if ($why !== '' || $key === '') return 'whether it can move could not be read: the key of '.$above.' could not be read'.($why !== '' ? ': '.$why : '');
		return $key === $root ? '' : 'it uses the key of '.$root.', and '.$above.', above where it would go, uses '.($key === '-' ? 'no key' : 'the key of '.$key);
	}
	return '';
}

// $copy and those below it, by name (ZFSM_TAKE_OVER_STATE): type, written, whose key it uses (- for none), whether it was received decrypted
// (a key above $copy), and whether it is mounted; else why not read.
function zfsmTakeOverCopyState($copy) {
	$listed = runProcess('zfs', array_merge(ZFSM_TAKE_OVER_STATE, array($copy)));
	$why = zfsmTakeOverUnread($listed, 'zfsmTakeOverStateLine');
	if ($why !== '') return 'whether it can move could not be read: '.$why;
	$state = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($name, $type, $written, $crypt, $root, $mounted) = explode("\t", $line);
		$state[$name] = array('type' => $type, 'written' => (int)$written, 'root' => $root, 'decrypted' => $crypt !== 'off' && !zfsmUnderAny($root, array($copy)), 'mounted' => $mounted === 'yes');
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
	return array($moves, $stays);
}

// Each of $below (copies in $tops below another => zfsmTakeOverMovePlace's) goes along where the one above it moves, there in place of a copy due
// to move there, else stays with it; then why its source's scheduled copies won't add to it, if so. array($moves, $stays, those taken along with a why).
function zfsmTakeOverBelow($moves, $stays, $below, $tops, $seen) {
	ksort($below, SORT_STRING);
	// The outermost: zfsmTakeOverCopiesRead sorts the copies by name.
	$top = function($copy) use ($tops) { return zfsmTakeOverCopyAbove($copy, $tops); };
	// First where each lands, as a copy it takes the place of stays, and so do those below that one.
	foreach (array_keys($below) as $copy) {
		if (!isset($moves[$top($copy)])) continue;
		$landing = $moves[$top($copy)][1].substr($copy, strlen($top($copy)));
		foreach ($moves as $other => $move) {
			if ($other !== $top($copy) && $move[1] === $landing) $stays[$other] = $copy.', below '.$top($copy).', moves there with it';
		}
		$moves = array_diff_key($moves, $stays);
	}
	$along = array();
	foreach ($below as $copy => $place) {
		$at = $top($copy);
		if (!isset($moves[$at])) {
			$stays[$copy] = 'below '.$at.', which stays';
			continue;
		}
		$moves[$at][3][] = $tops[$copy];
		$landing = $moves[$at][1].substr($copy, strlen($at));
		$why = is_string($place) ? '' : ($place[0] !== $landing ? 'the scheduled copies of '.$tops[$copy].' go to '.$place[0] : zfsmTakeOverNotOn($copy, $tops[$copy], $seen));
		if ($why !== '') $along[$copy] = $why;
	}
	ksort($stays, SORT_STRING);
	return array($moves, $stays, $along);
}

// Makes $copy and each below it as a copy made here is (zfsmReplicateReceiveArgs): unmounted, deepest first, canmount=noauto or volmode=none, Read
// Only, marked where received decrypted; then renames it to $target under $dest. array('' or why not, whether all that ran, those unmounted).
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
	$why = zfsmTakeOverStill($copy);
	if ($why !== '') return array($why, true, $unmounted);
	$why = zfsmScheduleCopiesRename($dest, $copy, $target, $jobs, $cfg);
	return array($why !== '' && !zfsmRenameLanded($copy, $target) ? $why : '', true, $unmounted);
}

// Why $copy, now unmounted and Read Only, can't move after all: it or one below it changed since the review, or that can't be read; '' when none did.
function zfsmTakeOverStill($copy) {
	$state = zfsmTakeOverCopyState($copy);
	if (is_string($state)) return $state;
	$changed = array_filter($state, function($row) { return $row['written'] !== 0; });
	return $changed ? 'it or one below it changed since its newest snapshot after the review: take over again to see what to roll back' : '';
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

// Moves each of $moving (zfsmTakeOverPreview's) by where it goes, a parent first, as one may go into another: array(those moved, as "<copy> to
// <where>", each that did not => array(the sources whose first scheduled copy then sends in full, what went wrong, whether it is unmounted and Read
// Only, those it unmounted)).
function zfsmTakeOverMoves($moving, $cfg) {
	$read = $moving ? zfsmScheduleRead() : null;
	uasort($moving, function($a, $b) { return strcmp($a[1], $b[1]); });
	$moved = $failed = array();
	foreach ($moving as $copy => list($source, $target, $dest, $along)) {
		list($why, $settled, $unmounted) = $read === null ? array(zfsmScheduleUnreadable(), false, array()) : zfsmTakeOverMove($copy, $target, $dest, $read['valid'], $cfg);
		// One there already is where the scheduled copies go, Read Only or not.
		$there = $copy === $target;
		$said = $there ? ', where the scheduled copies go already, was not set as copies made here are: '.$why : ' did not move: '.$why;
		if ($why !== '') $failed[$copy] = array($there ? array() : array_merge(array($source), $along), $said, $settled, $unmounted);
		if ($why !== '' || $copy === $target) continue;
		$moved[] = $copy.' to '.$target;
		zfsmLog('Moved '.$copy.' to '.$target.', a copy of '.$source.' that Syncoid made', LOG_NOTICE);
	}
	return array($moved, $failed);
}

// Each of $failed (zfsmTakeOverMoves'): what went wrong, and what it changed where it is.
function zfsmTakeOverDidNot($failed) {
	$each = array();
	foreach ($failed as $copy => list($sources, $said, $settled, $unmounted)) {
		$left = $unmounted ? '. Unmounted already: '.zfsmKeepFirst($unmounted, ', ') : '';
		$each[] = $copy.$said.($settled ? '. It is unmounted and Read Only where it was' : $left);
	}
	return implode('; ', $each);
}

// What Take Over of $zdataset says of $failed (zfsmTakeOverMoves'), '' when none: zfsmTakeOverDidNot, and the sources whose first scheduled copy
// is a full one.
function zfsmTakeOverUnmoved($zdataset, $failed) {
	if (!$failed) return '';
	$sources = array_merge(...array_column($failed, 0));
	$full = $sources ? '. The first scheduled copy of '.implode(', and of ', $sources).(count($sources) > 1 ? ',' : '').' sends in full' : '';
	return $zdataset.' taken over, but '.zfsmTakeOverDidNot($failed).$full;
}
