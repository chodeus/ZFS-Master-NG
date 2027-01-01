<?php
// A dataset rename's side of copies under a dataset: its checks (ZFSMOperations.php), and what its copies do after it.

// Why renaming $from to $to ($names: it and those below it) would leave a copy a schedule makes of one no room for the bookmark it
// keeps (zfsmReplicaBookmarkFits), where there was: under Copy Under, or a repeat's, at its dest once it follows (zfsmScheduleCopiesAfterMove); '' when none.
function zfsmScheduleCopiesFit($names, $from, $to, $cfg) {
	$read = zfsmScheduleRead();
	// The rename's follow-up says so.
	if ($read === null) return '';
	$snapshot = zfsmNewSnapshotName($cfg, time());
	// A dataset a run leaves out (zfsmScheduleSkipped), there and once moved, needs no room; one whose row could not be read is
	// checked. Read once a name is too long.
	$rows = $moving = null;
	$skipped = function($zdataset, $name, $copy) use (&$rows, &$moving, $cfg, $from, $to) {
		if ($rows === null) {
			$rows = zfsmScheduleListed(zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT, array('-r', $from)))[0];
			$moving = zfsmScheduleCopiesMoving($from, $to);
		}
		if (!isset($rows[$name])) return false;
		return zfsmScheduleSkipped($zdataset, zfsmScheduleSendsRow($copy, $zdataset === $name ? $rows[$name] : zfsmScheduleCopiesMovedRow($rows[$name], $name, $from, ...$moving))) !== '';
	};
	// A trusted server's area, part of a copy's name there, is not counted: only that server can say it, as it does to a run.
	$roomless = function($zdataset, $jobs, $name) use ($snapshot, $skipped) {
		return array_filter(zfsmScheduleCopiesBookmarked($zdataset, $jobs), function($copy) use ($zdataset, $snapshot, $skipped, $name) {
			return !zfsmReplicaBookmarkFits($zdataset, zfsmReplicaTargetMark($copy, $copy['dest']), $snapshot) && !$skipped($zdataset, $name, $copy);
		});
	};
	$after = zfsmScheduleCopiesAfterMove($read['valid'], zfsmScheduleOwnMoved($read['valid'], $from, $to), $from, $to);
	foreach ($names as $name) {
		$renamed = $to.substr($name, strlen($from));
		$now = $roomless($renamed, $after, $name);
		$lost = $now === array() ? array() : array_diff_key($now, $roomless($name, $read['valid'], $name));
		if ($lost === array()) continue;
		$copy = reset($lost);
		return 'the names of '.$renamed.' and its copy '.zfsmReplicaTargetWhere($copy, $copy['dest']).' would be too long for the bookmark a copy keeps; pick a shorter name';
	}
	return '';
}

// The copies of $zdataset that $jobs keep a bookmark on it for, each array('server', 'dest', 'sends'): its Copy Under's as 'under', unless no run
// makes it (None, in the pool, Leave Out, zfsmScheduleRootOut), and each repeat set in Replicate of it, by id.
function zfsmScheduleCopiesBookmarked($zdataset, $jobs) {
	$under = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	$copies = array();
	if ($under !== null && zfsmScheduleRepeats($under['every']) && !zfsmScheduleRootOut($under, $zdataset) && !zfsmScheduleCopiesInPool($under, $zdataset) && zfsmScheduleLeaveOutBy($under, $zdataset) === null) {
		$copies['under'] = array('server' => $under['server'], 'dest' => zfsmScheduleCopiesDest($under, $zdataset), 'sends' => $under['sends'] ?? '');
	}
	foreach ($jobs as $id => $job) {
		if (!zfsmScheduleCovers($job) && $job['dataset'] === $zdataset) $copies[$id] = array('server' => $job['server'], 'dest' => $job['dest'], 'sends' => $job['sends'] ?? '');
	}
	return $copies;
}

// $after (zfsmScheduleOwnMoved of $before) with the repeats that send into a copy of $from sending where it moves, as
// zfsmScheduleCopiesMove leaves them when each copy a schedule still makes there (zfsmScheduleCopiesKept) moves.
function zfsmScheduleCopiesAfterMove($before, $after, $from, $to) {
	foreach (array_filter($before, 'zfsmScheduleCopiesUnder') as $job) {
		if (zfsmScheduleCopiesKept($to, $job, $after)) $after = zfsmScheduleCopiesFollowTo($after, $to, zfsmScheduleCopiesDest($job, $from), zfsmScheduleCopiesDest($job, $to), $job['server']);
	}
	return $after;
}

// The row (zfsmScheduleListed) of $to's parent, and where readonly and mountpoint of $from and each below it come from, by name; each
// null when not read.
function zfsmScheduleCopiesMoving($from, $to) {
	$parent = substr($to, 0, (int)strrpos($to, '/'));
	$listed = runProcess('zfs', array_merge(ZFSM_SCHEDULE_COVERED, array($parent)));
	$row = ($listed['code'] ?? 1) === 0 ? zfsmScheduleListed(array('output' => $listed['output']))[0][$parent] ?? null : null;
	$read = runProcess('zfs', array('get', '-H', '-o', 'name,property,source', '-t', 'filesystem,volume', '-r', 'readonly,mountpoint', $from));
	if (($read['code'] ?? 1) !== 0) return array($row, null);
	$sources = array();
	foreach (zfsmLines($read['output']) as $line) {
		list($name, $property, $source) = explode("\t", $line, 3) + array('', '', '');
		$sources[$name][$property === 'readonly' ? 0 : 1] = $source;
	}
	return array($row, $sources);
}

// $row of $name, at or below $from, once moved under $parent (zfsmScheduleCopiesMoving): a value it inherits from above $from, or
// has by default, takes $parent's; one whose source or parent was not read gives no reason to leave it out.
function zfsmScheduleCopiesMovedRow($row, $name, $from, $parent, $sources) {
	foreach (array(0, 1) as $i) {
		$source = $sources[$name][$i] ?? null;
		$above = $source === 'default' || (strpos((string)$source, 'inherited from ') === 0 && !zfsmUnderAny(substr($source, 15), array($from)));
		if ($source === null || $above) $row[$i] = $source === null ? '' : ($parent[$i] ?? '');
	}
	return $row;
}

// The replication locks (zfsmJobLock, no command started holds them) of $zdataset and each dataset below it a run can copy, by
// name, and the names of all of them; why not when one is held or can't be had.
function zfsmScheduleCopiesHold($zdataset) {
	// Under a limit: Take Over holds the schedules lock meanwhile, which a hung pool would hold for good (ZFSMScheduleCover.php).
	$listed = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zfs', array('list', '-H', '-o', 'name,guid,mountpoint', '-t', 'filesystem,volume', '-r', $zdataset));
	$why = zfsmListUnread($listed, function($line) { return preg_match("/^([^\t]+)\t[0-9]+\t[^\t]*$/D", $line, $name) === 1 && zfsmValidDatasetName($name[1]); });
	if ($why !== '') return 'the datasets at and below '.$zdataset.' could not be read: '.$why;
	$read = zfsmScheduleRead();
	$repeats = array();
	foreach ($read === null ? array() : $read['valid'] as $job) if (!zfsmScheduleCovers($job)) $repeats[$job['dataset']] = true;
	$locks = $names = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($name, $guid, $mountpoint) = explode("\t", $line, 3) + array('', '', '');
		$names[] = $name;
		$file = zfsmJobGuidLock($guid, 'replicate');
		// Docker's legacy-mounted image layers below it, often thousands, which Copy Under skips: a lock each held could run out of open
		// files, so one no repeat copies is only checked, where a run made its lock.
		$check = $mountpoint === 'legacy' && !isset($repeats[$name]) && $name !== $zdataset;
		if ($check && ($file === null || !file_exists($file))) continue;
		$lock = $file === null ? null : zfsmJobLock($file, false);
		if (!is_resource($lock)) {
			array_map('zfsmJobUnlock', $locks);
			return $lock === false ? 'a replication of '.$name.' is running' : 'the replication lock of '.$name.' could not be opened';
		}
		if ($check) zfsmJobUnlock($lock);
		else $locks[$name] = $lock;
	}
	return array($locks, $names);
}

// After zfs renamed $from to $to and its own schedules followed ($before, $after, which repeats that follow a copy change): its copy
// under each dataset that copies go under, here or on a ZFS host, takes $to's name there (zfsmScheduleCopiesMoveOne). Each with a problem, with what.
function zfsmScheduleCopiesMove($from, $to, $before, &$after, $cfg) {
	$stayed = $hosts = array();
	foreach (zfsmScheduleCopiesOnServers($from, $before) as $server => $jobs) {
		if (zfsmScheduleCopiesHost(reset($jobs)) === false) $stayed += zfsmScheduleCopiesStay($from, $to, $jobs, 'a server with ZFS Master NG renames no copy');
		else $hosts[] = $server;
	}
	$stayed += zfsmScheduleCopiesMoveOn(array('server' => ''), $from, $to, $before, $after, $cfg);
	foreach ($hosts as $server) $stayed += zfsmScheduleCopiesMoveThere($server, $from, $to, $before, $after, $cfg);
	return $stayed;
}

// zfsmScheduleCopiesMove on $target: here, or a ZFS host opened for it.
function zfsmScheduleCopiesMoveOn($target, $from, $to, $before, &$after, $cfg) {
	$server = $target['server'];
	$under = array_filter($before, function($job) use ($server) { return zfsmScheduleCopiesUnder($job) && $job['server'] === $server; });
	$stayed = array();
	foreach (array_column($under, null, 'dest') as $dest => $job) {
		$named = false;
		$old = zfsmScheduleCopiesDest($job, $from);
		$why = $dest === '/' ? '' : zfsmScheduleCopiesMoveOne($target, $job, $from, $to, $after, $cfg, $named);
		$still = $why !== '' && array_filter($after, function($other) use ($to, $old, $server) { return zfsmScheduleCopiesFollows($other, $to, $old, $server); });
		$repeats = $named ? zfsmScheduleCopiesRepeatsFollow($to, $old, zfsmScheduleCopiesDest($job, $to), $after, $server) : ($still ? 'the repeats set in Replicate that send into it still do' : '');
		$why = implode('; ', array_filter(array($why, $repeats), 'strlen'));
		if ($why !== '') $stayed[zfsmReplicaTargetWhere($target, $old)] = $why;
	}
	return $stayed;
}

// zfsmScheduleCopiesMoveOn on the ZFS host $server; one that can't be asked keeps $from's copies there (zfsmScheduleCopiesStay).
function zfsmScheduleCopiesMoveThere($server, $from, $to, $before, &$after, $cfg) {
	$target = zfsmReplicaTargetOpen($server);
	try {
		if (isset($target['error'])) return zfsmScheduleCopiesStay($from, $to, zfsmScheduleCopiesOnServers($from, $before)[$server], $server.' could not be asked ('.rtrim($target['error'], '.').')');
		return zfsmScheduleCopiesMoveOn($target, $from, $to, $before, $after, $cfg);
	} finally {
		zfsmReplicaDisconnect($target);
	}
}

// The copies under a dataset on another server that $from or one below it follows ($before), but None, by server.
function zfsmScheduleCopiesOnServers($from, $before) {
	$followed = array_map(function($below) use ($from, $before) { return zfsmScheduleFollowed($from, $before, 'zfsmScheduleCopiesUnder', $below)['id'] ?? null; }, array(false, true));
	$on = array();
	foreach ($before as $job) {
		$covers = in_array($job['id'], $followed, true) || zfsmUnderAny($job['dataset'], array($from));
		if (zfsmScheduleCopiesUnder($job) && $job['server'] !== '' && $job['every'] !== 'none' && $covers) $on[$job['server']][] = $job;
	}
	return $on;
}

// $from's copy under each of $jobs on another server keeps its name, as $as says, said as zfsmScheduleCopiesMove says each. A stopped
// run's holds move to the copies due now, whose run takes them off once it lands.
function zfsmScheduleCopiesStay($from, $to, $jobs, $as) {
	$stayed = array();
	foreach ($jobs as $job) {
		$old = zfsmScheduleCopiesDest($job, $from);
		$held = zfsmScheduleCopiesHolds($old, zfsmScheduleCopiesDest($job, $to), $to, $job['server']);
		$stayed[zfsmReplicaTargetWhere(array('server' => $job['server']), $old)] = 'any copy there keeps its name, with those below it, as '.$as.'; a run that copies '
			.$to.' there may send everything'.($held !== '' ? ', and a stopped run\'s holds on its snapshots move to that copy, but '.$held : '');
	}
	return $stayed;
}

// Whether $job, a repeat set in Replicate of $to or below, sends into the copy at $old or below on $server ('' here); the same path
// elsewhere is another copy.
function zfsmScheduleCopiesFollows($job, $to, $old, $server = '') {
	return !zfsmScheduleCovers($job) && $job['server'] === $server && zfsmUnderAny($job['dataset'], array($to)) && zfsmUnderAny($job['dest'], array($old));
}

// $jobs with each repeat that follows $to's copy at $old on $server (zfsmScheduleCopiesFollows) sending to the same place below $new.
function zfsmScheduleCopiesFollowTo($jobs, $to, $old, $new, $server = '') {
	foreach ($jobs as $id => $job) if (zfsmScheduleCopiesFollows($job, $to, $old, $server)) $jobs[$id]['dest'] = $new.substr($job['dest'], strlen($old));
	return $jobs;
}

// Once $to's copy is due at $new, not $old, on $server: each repeat that follows it (zfsmScheduleCopiesFollowTo) sends there, in $after
// too once saved; what failed, '' for none.
function zfsmScheduleCopiesRepeatsFollow($to, $old, $new, &$after, $server = '') {
	$follow = function($jobs) use ($to, $old, $new, $server) { return zfsmScheduleCopiesFollowTo($jobs, $to, $old, $new, $server); };
	$read = zfsmScheduleRead();
	if ($read !== null && $follow($read['valid']) === $read['valid']) return '';
	$changed = zfsmScheduleChange($follow);
	if ($changed['saved']) $after = $follow($after);
	if ($changed['why'] === '') return '';
	return $changed['saved'] ? 'the repeats set in Replicate that send into it send to '.$new.' now, but '.$changed['why']
		: 'the repeats set in Replicate that send into it still send to '.$old.' ('.$changed['why'].'): set them again under Actions, Replicate';
}

// The copy of $from under $job's dest on $target, with its bookmarks, renamed to $to's when it is $to's or a holder and $after still copies
// there; '' when it moved or is not there (or not read where none copies it), else what went wrong. $named: whether $to's copy is due there now.
function zfsmScheduleCopiesMoveOne($target, $job, $from, $to, $after, $cfg, &$named) {
	$old = zfsmScheduleCopiesDest($job, $from);
	$new = zfsmScheduleCopiesDest($job, $to);
	// Reads only, under one limit, as zfsmScheduleCopiesRename's: the rename holds its locks meanwhile, which a hung pool would hold for good.
	try {
		$why = zfsmWithDeadline(ZFSM_SCHEDULE_COVER_WAIT, function() use ($target, $job, $old, $to, $after, &$named) { return zfsmScheduleCopiesMoveWhy($target, $job, $old, $to, $after, $named); });
	} catch (ZFSMTimeout $error) {
		$why = 'not renamed with it, as whether it can move could not be read: '.$error->getMessage();
	}
	if ($why === null) {
		$why = zfsmScheduleCopiesMoveIt($target, $job['dest'], $old, $new, $to, $after, $cfg, $named);
		if ($named) return $why;
	}
	// Unmoved, its stopped run's holds still take the new name, as its next run lands there; a repeat's when the repeat follows.
	$held = zfsmScheduleCopiesHolds($old, $new, $to, $target['server'], $named ? $after : array());
	return implode('; ', array_filter(array($why, $held === '' ? '' : 'a stopped run\'s holds on its snapshots move to '.$new.', but '.$held), 'strlen'));
}

// Why zfsmScheduleCopiesMoveOne leaves the copy at $old where it is ('' when it says nothing), or null when it moves.
function zfsmScheduleCopiesMoveWhy($target, $job, $old, $to, $after, &$named) {
	$new = zfsmScheduleCopiesDest($job, $to);
	$missing = zfsmScheduleCopiesMissing($target);
	$there = $missing($old);
	if (!zfsmScheduleCopiesKept($to, $job, $after)) return $there === false ? 'left where it is, as no schedule copies the renamed dataset or one below it there' : '';
	// zfs says the same of a copy in a pool not imported now.
	$pool = $there === true ? $missing(strtok($old, '/')) : false;
	if ($pool !== false) return 'not checked, as '.($pool ? 'its pool is not imported now' : 'whether its pool is imported could not be read').': if it is there, it keeps its old name, and the next copy of the renamed dataset is a full one';
	$named = $there === true;
	if ($named) return '';
	if ($there === null) return 'not renamed with it, as whether it is there could not be read';
	$whose = zfsmScheduleCopiesWhose($target, $old, $to);
	if ($whose !== '') return $whose;
	$free = $missing($new);
	if ($free !== true) return $free === null ? 'not renamed with it, as whether its new name is free could not be read' : 'left where it is, as a dataset already has its new name';
	$scheduled = zfsmScheduleCopiesScheduledWhy($target, $to, $old, $after);
	return $scheduled === '' ? null : 'left where it is, as '.$scheduled.', so the next copy of the renamed dataset is a full one';
}

// zfsmDatasetMissing on $target.
function zfsmScheduleCopiesMissing($target) {
	return function($zdataset) use ($target) { return zfsmReplicaTargetMissing($target, $zdataset)[0]; };
}

// The move of zfsmScheduleCopiesMoveOne, here under the replication locks of the copy and those below it (zfsmScheduleCopiesHold), so no
// Replicate of the copy runs under it: '' when done, else what went wrong. $named: whether it moved.
function zfsmScheduleCopiesMoveIt($target, $dest, $old, $new, $to, $after, $cfg, &$named) {
	$stays = '. It stays under its old name, so the next copy of the renamed dataset is a full one';
	$held = $target['server'] === '' ? zfsmScheduleCopiesHold($old) : array(array());
	if (is_string($held)) return 'not renamed with it, as '.$held.$stays;
	try {
		$why = zfsmScheduleCopiesRename($dest, $old, $new, $after, $cfg, array(), $target, $ran);
		$landed = $why === '' ? true : ($ran ? zfsmScheduleCopiesLanded($target, $old, $new) : false);
		if ($landed === null) return 'perhaps renamed with it: '.$why.'. Whether it has its old name or its new one could not be read: check which before its next copy';
		if (!$landed) return 'not renamed with it: '.$why.$stays;
	} finally {
		array_map('zfsmJobUnlock', $held[0]);
	}
	$named = true;
	$left = implode('; ', array_filter(array($why, zfsmScheduleCopiesMarks($old, $new, $to, $target), zfsmScheduleCopiesHolds($old, $new, $to, $target['server'], $after)), 'strlen'));
	return $left === '' ? '' : 'renamed with it, but '.$left;
}

// zfsmRenameLanded on $target, under one limit, as zfsmScheduleCopiesMoveOne's reads; null when it could not be told.
function zfsmScheduleCopiesLanded($target, $old, $new) {
	try {
		return zfsmWithDeadline(ZFSM_SCHEDULE_COVER_WAIT, function() use ($target, $old, $new) { return zfsmRenameLanded($old, $new, zfsmScheduleCopiesMissing($target)); });
	} catch (ZFSMTimeout $error) {
		return null;
	}
}

// Why $jobs stop the copy at $old on $target moving: one sends copies into it (zfsmScheduleCopiesInto), or here one is set for it or
// one below it, which would name a dataset gone; '' when none.
function zfsmScheduleCopiesScheduledWhy($target, $to, $old, $jobs) {
	$into = zfsmScheduleCopiesInto($to, $old, $jobs, $target['server']);
	if ($into !== '') return 'a schedule sends copies into it ('.$into.')';
	if ($target['server'] !== '') return '';
	foreach ($jobs as $job) {
		if (zfsmUnderAny($job['dataset'], array($old))) return 'a schedule is set for it or one below it ('.zfsmScheduleWhat($job).')';
	}
	return '';
}

// What of $jobs sends a copy to $old or below it on $server ('' here), which it would not find after a move; '' when none. A repeat set
// in Replicate of $to or below follows the copy (zfsmScheduleCopiesFollows).
function zfsmScheduleCopiesInto($to, $old, $jobs, $server = '') {
	foreach ($jobs as $job) {
		$dest = zfsmScheduleCopiesUnder($job) ? substr($job['dest'], 0, -1) : $job['dest'];
		if ($job['server'] === $server && $dest !== '' && zfsmUnderAny($dest, array($old)) && !zfsmScheduleCopiesFollows($job, $to, $old, $server)) return zfsmScheduleWhat($job);
	}
	return '';
}

// '' when the copy at $old on $target is $to's: its newest snapshot is on $to (as zfsmReplicaPlanOnto finds it), or an older one is and $to holds
// Make Permanent's mark for it (zfsmReplicaPlanRoll), or it is a holder; else why it stays.
function zfsmScheduleCopiesWhose($target, $old, $to) {
	list($held) = zfsmReplicaTargetSnapshots($target, $old);
	if ($held === null) return 'not renamed with it, as its snapshots could not be read';
	if (!$held) return zfsmReplicaHolder($target, $old) ? '' : 'left where it is, as it holds no snapshot of the renamed dataset';
	$marks = zfsmReplicaMarks($to);
	if ($marks === null) return 'not renamed with it, as the snapshots of the renamed dataset could not be read';
	$guids = array_column($marks, 'guid');
	if (in_array(end($held)['guid'], $guids, true)) return '';
	$roll = zfsmReplicaRollHeld($marks, $to, zfsmReplicaTargetMark($target, $old)) !== null;
	return $roll && array_intersect(array_column($held, 'guid'), $guids) ? '' : 'left where it is, as its newest snapshot is not on the renamed dataset';
}

// The bookmarks on $to and below, named for their copies on $target (zfsmReplicaMarkKey), Make Permanent's too: those of $old and below,
// a repeat's into it too, take $new's. '' or what went wrong.
function zfsmScheduleCopiesMarks($old, $new, $to, $target) {
	$listed = runProcess('zfs', array('list', '-H', '-o', 'name,guid', '-t', 'bookmark', '-r', $to));
	$why = zfsmListUnread($listed, function($line) { return zfsmListNumberLine($line, 'zfsmValidBookmarkName'); });
	if ($why !== '') return 'its bookmarks could not be read: '.$why;
	$failed = array();
	$from = zfsmReplicaTargetMark($target, $old);
	foreach (zfsmLines($listed['output']) as $line) {
		$mark = explode("\t", $line, 2)[0];
		$key = zfsmReplicaMarkKey($mark);
		if ($key === null || !zfsmUnderAny($key, array($from))) continue;
		$why = zfsmScheduleCopiesMarkMove($mark, zfsmReplicaMarkRenamed($mark, zfsmReplicaTargetMark($target, $new).substr($key, strlen($from))));
		if ($why !== '') $failed[] = $why;
	}
	return $failed ? 'not all its bookmarks were: '.zfsmKeepFirst($failed) : '';
}

// Bookmark $mark again as $name, then remove it; '' or what went wrong.
function zfsmScheduleCopiesMarkMove($mark, $name) {
	$made = runProcess('zfs', array('bookmark', $mark, $name));
	if (($made['code'] ?? 1) !== 0) return zfsmCommandError($made, 'zfs bookmark failed');
	$gone = runProcess('zfs', array('destroy', $mark));
	return ($gone['code'] ?? 1) === 0 ? '' : zfsmCommandError($gone, 'zfs destroy failed');
}

// The holds a stopped run put on $to's snapshots and below for the copies at $old and below, here or on $server (zfsmKeepHold), take
// $new's, so the run that carries it on, or lands there, takes them off; those of the repeats in $jobs that follow the copy too
// (zfsmScheduleCopiesFollows). '' or what went wrong.
function zfsmScheduleCopiesHolds($old, $new, $to, $server = '', $jobs = array()) {
	$listed = runProcess('zfs', array('list', '-H', '-o', 'name,userrefs', '-t', 'snapshot', '-r', $to));
	$why = zfsmListUnread($listed, function($line) { return zfsmListNumberLine($line, 'zfsmValidSnapshotName'); });
	if ($why !== '') return 'its holds could not be read: '.$why;
	$held = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($snapshot, $refs) = explode("\t", $line, 2) + array(1 => '0');
		if ($refs !== '0') $held[] = $snapshot;
	}
	$holds = $held ? zfsmKeepHolds($held) : array();
	if (is_string($holds)) return 'its holds could not be read: '.$holds;
	$failed = array();
	$follow = array_column(array_filter($jobs, function($job) use ($to, $old, $server) { return zfsmScheduleCopiesFollows($job, $to, $old, $server); }), 'dest');
	foreach ($holds as list($snapshot, $tag)) {
		$dests = array_merge(array($old.substr(strstr($snapshot, '@', true), strlen($to))), $follow);
		$dest = current(array_filter($dests, function($dest) use ($server, $tag) { return $tag === zfsmKeepHoldTag(zfsmKeepTag($server, $dest)); }));
		if ($dest === false) continue;
		$why = zfsmScheduleCopiesHoldMove($snapshot, $tag, zfsmKeepHoldTag(zfsmKeepTag($server, $new.substr($dest, strlen($old)))));
		if ($why !== '') $failed[] = $snapshot.' ('.$why.')';
	}
	return $failed ? 'not all its holds were: '.zfsmKeepFirst($failed) : '';
}

// Hold $snapshot as $to too, then release $from; '' or what went wrong.
function zfsmScheduleCopiesHoldMove($snapshot, $from, $to) {
	$why = zfsmKeepHoldOne($to, $snapshot);
	if ($why !== '') return $why;
	$released = runProcess('zfs', array('release', $from, $snapshot));
	return ($released['code'] ?? 1) === 0 ? '' : zfsmCommandError($released, 'zfs release failed');
}

// Whether a schedule in $jobs copies $zdataset, or one below it, where $job does; a default's Leave Out is not asked, so the copy
// of a dataset renamed into it follows the dataset.
function zfsmScheduleCopiesKept($zdataset, $job, $jobs) {
	foreach (array(false, true) as $below) if (zfsmScheduleCopiesSame($job, zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder', $below))) return true;
	foreach ($jobs as $other) {
		if (zfsmScheduleCopiesUnder($other) && zfsmScheduleCopiesSame($job, $other) && zfsmUnderAny($other['dataset'], array($zdataset))) return true;
	}
	return false;
}

// zfs rename of copy $old to $new under $dest on $target, after a holder is made where a level above $new is missing, as zfs rename needs
// its parent, unless that holder would stop a copy $jobs make there, $taken as Take Over marks them (zfsmScheduleCopiesBlocked). '' or why
// not; $ran: whether zfs rename ran.
function zfsmScheduleCopiesRename($dest, $old, $new, $jobs, $cfg, $taken = array(), $target = array('server' => ''), &$ran = null) {
	$ran = false;
	// Reads only, under one limit: callers hold locks meanwhile (Take Over the schedules', a rename its copies'), which a hung pool would hold for good.
	try {
		$checked = zfsmWithDeadline(ZFSM_SCHEDULE_COVER_WAIT, function() use ($dest, $new, $jobs, $cfg, $taken, $target) {
			$here = zfsmScheduleCopiesHere($dest, $new, array(), $target);
			return $here === null ? null : array($here, zfsmScheduleCopiesBlocked($dest, $new, $here, $jobs, $cfg, $taken, $target));
		});
	} catch (ZFSMTimeout $error) {
		return 'the datasets above its new name could not be read: '.$error->getMessage();
	}
	if ($checked === null) return 'the datasets above its new name could not be read';
	list($here, $blocked) = $checked;
	if ($blocked !== '') return $blocked;
	$why = zfsmScheduleCopiesPlace($dest, $new, array(), $here, null, $target);
	if ($why !== '') return $why;
	$ran = true;
	$renamed = zfsmReplicaTargetZfs($target, array('rename', $old, $new));
	return ($renamed['code'] ?? 1) === 0 ? '' : zfsmKeepError($renamed, 'zfs rename failed');
}

// The levels above $new, a copy under $dest on $target, that are there => true, or in $made => the copy landing there; null when one
// can't be read.
function zfsmScheduleCopiesHere($dest, $new, $made = array(), $target = array('server' => '')) {
	$here = array();
	foreach (zfsmScheduleCopiesLevels($dest, $new) as $level) {
		$missing = isset($made[$level]) ? false : zfsmReplicaTargetMissing($target, $level)[0];
		if ($missing === null) return null;
		if (!$missing) $here[$level] = $made[$level] ?? true;
	}
	return $here;
}

// Of the missing levels above $zdest, a copy under $dest on $target ($here: those there), why a holder at the first would stop a copy $jobs
// make there, $taken as Take Over marks them: zfs receives no raw copy over it, nor any over an encrypted one (zfsmReplicaPlanHolder). '' when none.
function zfsmScheduleCopiesBlocked($dest, $zdest, $here, $jobs, $cfg, $taken = array(), $target = array('server' => '')) {
	$above = substr($dest, 0, -1);
	foreach (zfsmScheduleCopiesLevels($dest, $zdest) as $level) {
		if (isset($here[$level])) {
			// A copy landing there keeps its encryption (zfs rename does): read it where it is now.
			$above = is_string($here[$level]) ? $here[$level] : $level;
			continue;
		}
		$due = zfsmScheduleCopiesTo($dest, $level, $jobs, $cfg, $target['server'], $taken);
		$unread = 'whether a dataset made at '.$level.' to hold this one would stop a copy due there could not be read';
		if ($due === null) return $unread;
		foreach ($due as $zdataset) {
			$crypt = array(getDatasetProperty('', $zdataset, 'encryption'), zfsmReplicaTargetCrypt($target, $above)[0]['encryption'] ?? null);
			if (in_array(null, $crypt, true)) return $unread;
			if ($crypt !== array('off', 'off')) return 'zfs could not receive the copy due at '.$level.' over the dataset made there to hold this one, as one of the two is encrypted';
		}
	}
	return '';
}
