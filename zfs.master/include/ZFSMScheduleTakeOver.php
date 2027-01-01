<?php
// Take Over, under the Schedules dialog's warning: runs no longer skip a dataset that Sanoid's or Syncoid's snapshots left out, nor those below it,
// once no User Script runs either on its pool, but for copies Syncoid made (set Read Only); one of theirs taken after leaves it out again.

define('ZFSM_USER_SCRIPTS', '/boot/config/plugins/user.scripts');
// User Scripts' own names for its schedules.
define('ZFSM_USER_SCRIPTS_EVERY', array('hourly' => 'Scheduled Hourly', 'daily' => 'Scheduled Daily', 'weekly' => 'Scheduled Weekly', 'monthly' => 'Scheduled Monthly',
	'start' => 'At Startup of Array', 'stop' => 'At Stopping of Array', 'boot' => 'At First Array Start Only', 'custom' => 'Custom'));

// Whether Take Over has runs no longer skip $zdataset, listed as $row (zfsmScheduleListed): theirs are all that leave it out.
function zfsmTakeOverLifts($zdataset, $row) {
	return ($row[2] === true || $row[2] === 'again') && zfsmScheduleSkipped($zdataset, zfsmTakeOverRow($row)) === '';
}

// zfsmTakeOverLifts of $zdataset as $listed (zfsmScheduleCoverRead) lists it; false when it is not listed.
function zfsmTakeOverLiftsListed($zdataset, $listed) {
	$row = zfsmScheduleListed($listed)[0][$zdataset] ?? null;
	return $row !== null && zfsmTakeOverLifts($zdataset, $row);
}

// What to do about a dataset's own schedule whose runs skip it, as its run says it; $lifts: zfsmTakeOverLifts of it.
function zfsmTakeOverFix($lifts) {
	return ($lifts ? 'Take it over in its Schedules, or remove' : 'Remove').' its schedule in Settings';
}

// Whether $zdataset, listed as $row (zfsmScheduleListed), was taken over, itself or with one above it, and nothing leaves it out now.
function zfsmTakeOverTaken($zdataset, $row) {
	return $row[5] && zfsmScheduleSkipped($zdataset, $row) === '';
}

// Whether $zdataset was taken over after $base was taken, the one of its marks that a copy's newest snapshot came from (null: none): that copy is as Take Over saw it.
function zfsmTakeOverSaw($zdataset, $base) {
	if ($base === null) return false;
	$read = function($property, $name) {
		$result = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name));
		return ($result['code'] ?? 1) === 0 && ctype_digit(trim($result['output'])) ? (int)$result['output'] : null;
	};
	$taken = $read('creation', $base['name']);
	return $taken !== null && $taken <= ($read(ZFSM_TAKE_OVER_MARK, $zdataset) ?? 0);
}

// Whether Schedules offers Take Over again for $zdataset, listed as $row: it was taken over and a schedule copies it, so a copy Syncoid made may have
// stayed behind, or its snapshots in another Keep.
function zfsmTakeOverOffered($zdataset, $row, $jobs, $name) {
	return zfsmTakeOverTaken($zdataset, $row) && zfsmTakeOverCopiers($zdataset, $row, $jobs, $name) !== array();
}

// Where $jobs copy $zdataset, listed as $row, once taken over, with a snapshot named $name: array(server, where) when that is here or on a ZFS host,
// where Take Over can move a copy Syncoid made; null otherwise.
function zfsmTakeOverTo($zdataset, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	$place = $job === null ? null : zfsmTakeOverMovePlace($zdataset, $row, $jobs, $name, $job['server']);
	return is_array($place) && ($job['server'] === '' || zfsmScheduleCopiesHost($job) === true) ? array($job['server'], $place[0]) : null;
}

// Whether $zdataset, listed as $row, waits for Take Over under its own schedule $job (zfsmScheduleFollowed's): Take Over may move a copy Syncoid
// made here to that place, so a run here leaves it free (zfsmScheduleCopiesComing). Not one only a schedule above it covers, nor one $job copies now.
function zfsmTakeOverAwaited($zdataset, $row, $job) {
	return ($job['dataset'] ?? null) === $zdataset && !zfsmScheduleOutSelf($job, $zdataset) && zfsmTakeOverLifts($zdataset, zfsmScheduleSendsRow($job, $row));
}

// $row (zfsmScheduleListed's) as it lists once taken over: theirs no longer count (zfsmScheduleSendsRow's too).
function zfsmTakeOverRow($row) {
	return array_replace($row, array(2 => false));
}

// Take Over's review of $zdataset (zfsmTakeOverCopies, zfsmTakeOverKeep, zfsmTakeOverMoving), its moves by server ('moving'), with 'plan', a digest of
// all it changes; else 'error', as with nothing left to change 'again'. 'marks': those it sets the mark on. $leftovers: zfsmTakeOverKeep's tags, kept off the page for zfsmTakeOver.
function zfsmTakeOverPreview($zdataset, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT, &$leftovers = array()) {
	if (!zfsmValidDatasetName($zdataset)) return array('can_proceed' => false, 'error' => 'Invalid dataset name');
	$listed = zfsmScheduleCoverRead($cfg, $wait, array('-r', $zdataset));
	list($rows, $errors) = zfsmScheduleListed($listed);
	$row = $rows[$zdataset] ?? null;
	$again = $row !== null && zfsmTakeOverTaken($zdataset, $row);
	$not = zfsmTakeOverNot($zdataset, $row, $again, $errors, $listed);
	if ($not !== '') return array('can_proceed' => false, 'error' => $not);
	$found = zfsmTakeOverCopies($zdataset, $rows, zfsmScheduleOwnPrefix($listed), $wait);
	if (is_string($found)) return array('can_proceed' => false, 'error' => $found);
	list($copies, $all, $seen) = $found;
	list($below, $taken, $read_only) = zfsmTakeOverBelowOf($zdataset, $rows, $copies);
	$marks = array_merge(array($zdataset), $below);
	// The first time not those taken over before: a ZFS host only they use, off now, would refuse it.
	$datasets = $again ? array_merge($marks, $taken) : $marks;
	$keep = zfsmTakeOverKeep($listed, $rows, $datasets, zfsmTakeOverHeld($all, $seen));
	if (is_string($keep)) return array('can_proceed' => false, 'error' => $keep);
	list($leftovers, $keep) = $keep;
	$moving = zfsmTakeOverMoving($all, $seen, $rows, $datasets, $cfg, zfsmScheduleOwnPrefix($listed));
	if (is_string($moving)) return array('can_proceed' => false, 'error' => $moving);
	$moves = array_filter(array_map(function($plan) { return $plan[0]; }, $moving));
	$said = zfsmTakeOverPlansSaid($moving, $cfg);
	if ($again && !$below && !$read_only && !zfsmTakeOverStirs($moves)) {
		$elsewhere = zfsmTakeOverKeepElsewhere($leftovers);
		if ($elsewhere !== true) return array('can_proceed' => false, 'error' => $elsewhere ?: zfsmTakeOverNoneLeft($zdataset, $said));
	}
	return array('can_proceed' => true, 'again' => $again, 'below' => zfsmKeepFirst($below, ', '), 'datasets' => $datasets, 'marks' => $marks,
		'read_only' => zfsmKeepFirst(array_values($read_only), ', '), 'copies' => array_keys($read_only), 'keep' => $keep) + $said
		+ array('moving' => $moves, 'plan' => hash('sha256', serialize(array($datasets, $marks, array_keys($read_only), $moves, array_column($leftovers, 0)))));
}

// Why $zdataset, listed as $row, can't be taken over now, or not $again when it was before ($errors, $listed: zfsmTakeOverPreview's); '' when it can.
function zfsmTakeOverNot($zdataset, $row, $again, $errors, $listed) {
	if ($row === null) return zfsmScheduleSnapshotNot($zdataset, $listed);
	if (($listed['code'] ?? 1) !== 0) return $zdataset.' and the datasets below it could not all be read: '.zfsmScheduleUnreadWhy($errors, $listed);
	if (!$again && !zfsmTakeOverLifts($zdataset, $row)) return zfsmScheduleSkipped($zdataset, zfsmTakeOverRow($row)) ?: 'No Sanoid or Syncoid snapshots leave '.$zdataset.' out, so there is nothing to take over';
	return zfsmUserScriptsRunning(explode('/', $zdataset)[0]);
}

// Those below $zdataset, listed as $rows: array(those Take Over lifts, those taken over before, those of $copies (copy => source) => as the review names each).
function zfsmTakeOverBelowOf($zdataset, $rows, $copies) {
	$below = $taken = $read_only = array();
	foreach ($rows as $name => $row) {
		if ($name === $zdataset) continue;
		if (isset($copies[$name])) $read_only[$name] = $name.' (a copy of '.$copies[$name].')';
		elseif (zfsmTakeOverLifts($name, $row)) $below[] = $name;
		elseif (zfsmTakeOverTaken($name, $row)) $taken[] = $name;
	}
	return array($below, $taken, $read_only);
}

// Whether $moves (zfsmTakeOverPreview's 'moving') change a copy: one where the scheduled copies go already, unchanged, unmounted and Read Only, needs nothing.
function zfsmTakeOverStirs($moves) {
	foreach ($moves as $copies) foreach ($copies as $copy => $move) if ($copy !== $move[1] || $move[5] || $move[6]) return true;
	return false;
}

// Why $zdataset, taken over before, can't be again now: each copy that stays and why ($said: zfsmTakeOverPlansSaid's), or nothing is left to do.
function zfsmTakeOverNoneLeft($zdataset, $said) {
	if ($said['stays'] === '' && $said['unset'] === '') return 'No backup Syncoid made of '.$zdataset.' or those below it is left to move, and no Sanoid or Syncoid snapshot there has to join another Keep, so there is nothing to take over again';
	return 'Taking '.$zdataset.' over again would change nothing now'
		.($said['stays'] !== '' ? '. These stay where they are: '.$said['stays'] : '').($said['unset'] !== '' ? '. These stay until Replication copies their datasets: '.$said['unset'] : '');
}

// The copies Syncoid made below $zdataset (listed as $rows), not Read Only yet => source, with every copy read and zfsmTakeOverSeen's; or why not:
// the read fails, $zdataset is one, which of two is the copy is unclear, or Read Only would reach no copy (zfsmTakeOverCopiesRead).
function zfsmTakeOverCopies($zdataset, $rows, $own, $wait) {
	list($copies, $unclear, $why, $seen) = zfsmTakeOverCopiesRead(array_keys($rows), $own, $wait);
	if ($copies === null) return 'Whether Syncoid made copies on this server could not be read: '.$why;
	if (isset($copies[$zdataset])) return $zdataset.' is a copy Syncoid made of '.$copies[$zdataset].': take over '.$copies[$zdataset].' instead';
	$open = array_filter($rows, function($row) { return $row[0] !== 'on'; });
	$unclear = array_intersect_key($unclear, $open);
	if ($unclear) return zfsmTakeOverUnclear(key($unclear), current($unclear), $seen);
	$read_only = array_intersect_key($copies, $open);
	foreach (array_keys($rows) as $name) {
		$copy = isset($copies[$name]) ? null : zfsmTakeOverCopyAbove($name, $read_only);
		if ($copy !== null) return $name.' is below '.$copy.', a copy Syncoid made of '.$copies[$copy].', but is no copy itself: move it out first, as Take Over sets '.$copy.' Read Only';
	}
	return array($read_only, $copies, $seen);
}

// The first copy in $copies (copy => source) that $zdataset is below, the outermost when they are in name order; null when none.
function zfsmTakeOverCopyAbove($zdataset, $copies) {
	foreach ($copies as $copy => $source) if (strpos($zdataset, $copy.'/') === 0) return $copy;
	return null;
}

// Takes $zdataset over under the schedules' settings lock, its review (zfsmTakeOverPreview) read again and still $plan, its and its moving copies'
// replication locks held while they move (zfsmTakeOverMarked): those of it and below it stop runs to a ZFS host too. 'said' when it did, with 'error' when a copy did not move; else 'error' alone.
function zfsmTakeOver($zdataset, $plan, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	// Held to the end, so no schedule is saved unchecked meanwhile.
	$lock = zfsmScheduleSettingsLock();
	if (is_string($lock)) return array('said' => '', 'error' => $zdataset.' was not taken over: '.lcfirst($lock));
	try {
		$preview = zfsmTakeOverPreview($zdataset, $cfg, $wait, $leftovers);
		if ($preview['can_proceed'] !== true) return array('said' => '', 'error' => $preview['error']);
		// '': a page loaded before the plugin's update sends none.
		if ($plan === '') return array('said' => '', 'error' => $zdataset.' was not taken over: the page sent no review to hold it to. Reload the page, then take over again');
		if ($preview['plan'] !== $plan) return array('said' => '', 'error' => $zdataset.' was not taken over: what it would change is no longer what the review showed. Take over again to see it');
		$held = $preview['moving'] ? zfsmTakeOverHold(array_merge(array($zdataset), array_keys($preview['moving'][''] ?? array()))) : array();
		if (is_string($held)) return array('said' => '', 'error' => $zdataset.' could not be taken over: '.$held);
		try {
			return zfsmTakeOverMarked($zdataset, $preview, $leftovers, $cfg);
		} finally {
			array_map('zfsmJobUnlock', $held);
		}
	} finally {
		zfsmJobUnlock($lock);
	}
}

// The replication locks of each of $roots and those below it (zfsmScheduleCopiesHold), each once: a second lock of one file in this process
// would find it held. Why not when one is held or can't be had.
function zfsmTakeOverHold($roots) {
	$locks = array();
	foreach ($roots as $root) {
		if (zfsmUnderAny($root, array_diff($roots, array($root)))) continue;
		$held = zfsmScheduleCopiesHold($root);
		if (is_string($held)) {
			array_map('zfsmJobUnlock', $locks);
			return $held;
		}
		$locks = array_merge($locks, $held[0]);
	}
	return $locks;
}

// zfsmTakeOver's steps, in order: bookmarks and tags (a failure stops all), copies below Read Only (before the mark they inherit would have runs take them),
// moves (a failure goes on), then the mark.
function zfsmTakeOverMarked($zdataset, $preview, $leftovers, $cfg) {
	$untagged = zfsmTakeOverKeepSet($leftovers);
	if ($untagged !== '') {
		$error = $zdataset.' was not taken over: '.$untagged;
		zfsmLog($error);
		return array('said' => '', 'error' => $error);
	}
	list($read_only, $error) = zfsmTakeOverReadOnly($zdataset, $preview['copies']);
	list($moved, $failed) = $error === '' ? zfsmTakeOverMovesAll($preview['moving'], $preview['datasets'], $cfg) : array(array(), array());
	if ($error === '') {
		// zfs sets each it can, so some may be marked when it fails.
		$set = runProcess('zfs', array_merge(array('set', ZFSM_TAKE_OVER_MARK.'='.time()), $preview['marks']));
		if (($set['code'] ?? 1) !== 0) $error = $zdataset.' could not all be taken over: '.zfsmCommandError($set, 'zfs set failed');
	}
	if ($error !== '') {
		$error .= ($read_only ? '. Set Read Only already: '.zfsmKeepFirst(zfsmTakeOverQuoted($read_only), ', ') : '').($moved ? '; moved already: '.implode(', ', $moved) : '')
			.($failed ? '. '.zfsmTakeOverDidNot($failed) : '');
		zfsmLog($error);
		return array('said' => '', 'error' => $error);
	}
	$said = zfsmTakeOverSaid($zdataset, $preview, $leftovers, $moved, $failed);
	zfsmLog($said, LOG_NOTICE);
	$unmoved = zfsmTakeOverUnmoved($zdataset, $moved, $failed);
	if ($unmoved !== '') zfsmLog($unmoved, LOG_WARNING);
	return array('said' => $said, 'error' => $unmoved);
}

// What Take Over of $zdataset did, as its $preview said it would, with $moved the copies it moved; again, those it rolled back too, when none $failed.
function zfsmTakeOverSaid($zdataset, $preview, $leftovers, $moved, $failed) {
	$below = count($preview['marks']) - 1;
	$copies = count($preview['copies']);
	$tagged = count(array_merge(...array_column($leftovers, 1)));
	return $zdataset.' taken over from Sanoid and Syncoid'.($below ? ', with '.$below.' dataset(s) below it' : '')
		.($copies ? '; '.$copies.' '.($copies === 1 ? 'copy' : 'copies').' below it set Read Only' : '').($tagged ? '; '.$tagged.' of their snapshots '.($tagged === 1 ? 'joins' : 'join').' Keep' : '')
		.($preview['again'] && $moved ? '; moved '.implode(', ', $moved) : '').($preview['again'] && !$failed && $preview['rollbacks'] !== '' ? '; rolled back '.$preview['rollbacks'] : '');
}

// Sets each of $copies, copies Syncoid made below $zdataset, Read Only: array(those it set, '' when all, else why not at the first that fails).
function zfsmTakeOverReadOnly($zdataset, $copies) {
	$done = array();
	foreach ($copies as $copy) {
		$set = runProcess('zfs', array('set', 'readonly=on', $copy));
		if (($set['code'] ?? 1) !== 0) return array($done, $zdataset.' could not be taken over: '.$copy.' could not be set Read Only: '.zfsmCommandError($set, 'zfs set failed'));
		$done[] = $copy;
	}
	return array($done, '');
}

// Why a User Script may still run Sanoid or Syncoid on $pool (the first zfsmUserScriptRuns), or why its schedules can't be read; '' when
// none may, or User Scripts is not installed. Its runner reads /tmp's copy of the schedules, made from the flash's.
function zfsmUserScriptsRunning($pool) {
	if (!is_dir(zfsmStatePath('/usr/local/emhttp/plugins/user.scripts'))) return '';
	$file = zfsmStatePath('/tmp/user.scripts/schedule.json');
	if (!is_file($file)) $file = zfsmStatePath(ZFSM_USER_SCRIPTS.'/schedule.json');
	if (zfsmPathGone($file)) return '';
	$text = @file_get_contents($file);
	$schedules = $text === false ? null : json_decode($text, true);
	if (!is_array($schedules)) {
		$why = $text === false ? 'it could not be opened' : (json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'it holds no list of schedules');
		return 'User Scripts\' schedules could not be read, so whether a script there still runs Sanoid or Syncoid is not known: '.$file.': '.$why;
	}
	foreach ($schedules as $entry) {
		$runs = zfsmUserScriptRuns($entry, $pool);
		if ($runs !== '') return $runs;
	}
	return '';
}

// Why User Scripts' schedule $entry may still run Sanoid or Syncoid on $pool: its script names either and $pool, or is there but can't be
// read; '' when it is off, or its script is not in User Scripts' own folder, is gone, or does not name one of them and $pool.
function zfsmUserScriptRuns($entry, $pool) {
	$every = $entry['frequency'] ?? null;
	$folder = zfsmUserScriptFolder($entry['script'] ?? null);
	if (!is_string($every) || $every === 'disabled' || $folder === '') return '';
	$script = zfsmStatePath(ZFSM_USER_SCRIPTS.'/scripts/'.$folder.'/script');
	$text = zfsmPathGone($script) ? '' : zfsmReadWhole('file_get_contents', $script);
	if ($text !== false && (!preg_match('/\b(?:sanoid|syncoid)\b/i', $text) || !preg_match('/(?<![\w.:-])'.preg_quote($pool, '/').'(?![\w.:-])/', $text))) return '';
	$name = trim((string)@file_get_contents(zfsmStatePath(ZFSM_USER_SCRIPTS.'/scripts/'.$folder.'/name')));
	return 'User Scripts runs '.($name !== '' ? $name : $folder).' ('.(ZFSM_USER_SCRIPTS_EVERY[$every] ?? $every).')'
		.($text === false ? ', but its script could not be read, so whether it runs Sanoid or Syncoid is not known' : ', which runs Sanoid or Syncoid on '.$pool)
		.': set it to Schedule Disabled first';
}

// The folder of $path when it is a script User Scripts keeps (ZFSM_USER_SCRIPTS/scripts/<folder>/script); '' otherwise.
function zfsmUserScriptFolder($path) {
	$prefix = preg_quote(ZFSM_USER_SCRIPTS.'/scripts/', '#');
	if (!is_string($path) || !preg_match('#^'.$prefix.'([^/\x00]+)/script$#D', $path, $folder)) return '';
	return in_array($folder[1], array('.', '..'), true) ? '' : $folder[1];
}
