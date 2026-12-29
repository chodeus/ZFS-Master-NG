<?php
// Take Over's moves by server (include/ZFSMScheduleTakeOver.php): the copies Syncoid made here and on each ZFS host the scheduled copies go to.

// What Take Over runs as a host's user without sudo needs on the dataset that holds the script's copies there (live, OpenZFS 2.4.4): rename
// needs mount too. volmode and userprop serve a volume and a decrypted copy.
define('ZFSM_TAKE_OVER_ALLOW', 'mount,canmount,volmode,readonly,userprop,rollback,rename');

// zfsmTakeOverMovesPlan's of $datasets' copies here ($copies, $seen: zfsmTakeOverCopiesRead's) and on each ZFS host their scheduled copies go to,
// with $own (zfsmScheduleOwnPrefix): server ('' here) => array(moves, stays, along, zfsmTakeOverAllow's), a host with no copies left out; or why Take Over can't go on.
function zfsmTakeOverMoving($copies, $seen, $rows, $datasets, $cfg, $own = '') {
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	$jobs = $read['valid'];
	$hosts = zfsmTakeOverHostNames($datasets, $jobs);
	if (is_string($hosts)) return $hosts;
	$plans = array();
	$copies = zfsmTakeOverUnused($copies, $seen, $rows, $jobs, $own);
	$unread = 'Where this dataset\'s copies can move could not be read';
	if (array_intersect($copies, $datasets)) {
		$here = zfsmTakeOverRead(function() use ($copies, $seen, $rows, $datasets, $jobs, $cfg) { return zfsmTakeOverMovesPlan($copies, $seen, $seen, $rows, $datasets, $jobs, $cfg); }, $unread);
		if (is_string($here)) return $here;
		$plans[''] = array_merge($here, array(''));
	}
	if (!$hosts) return $plans;
	$sources = zfsmTakeOverRead(function() use ($datasets, $own, $unread) { return zfsmTakeOverSourcesRead($datasets, $own, $unread); }, $unread);
	if (is_string($sources)) return $sources;
	foreach ($hosts as $server) {
		$unread = 'Whether Syncoid made copies on server '.$server.' could not be read';
		$plan = zfsmTakeOverRead(function() use ($server, $sources, $rows, $datasets, $jobs, $cfg, $own, $unread) { return zfsmTakeOverHostPlan($server, $sources, $rows, $datasets, $jobs, $cfg, $own, $unread); }, $unread);
		if (is_string($plan)) return $plan;
		if ($plan[0] || $plan[1] || $plan[2]) $plans[$server] = $plan;
	}
	return $plans;
}

// $copies (copy => source, on $server) but those a scheduled copy went into since $rows' Take Over: where $jobs put it, its newest snapshot ($seen) neither
// Sanoid's nor Syncoid's ($own: zfsmScheduleOwnPrefix). Taking over again has nothing to do for those.
function zfsmTakeOverUnused($copies, $seen, $rows, $jobs, $own, $server = '') {
	return array_filter($copies, function($source, $copy) use ($seen, $rows, $jobs, $own, $server) {
		$job = ($rows[$source][5] ?? false) ? zfsmScheduleFollowed($source, $jobs, 'zfsmScheduleCopiesUnder') : null;
		return $job === null || $job['server'] !== $server || zfsmScheduleCopiesDest($job, $source) !== $copy || zfsmScheduleTheirs($copy.'@'.$seen[$copy]['snapshot'], $copy, $own);
	}, ARRAY_FILTER_USE_BOTH);
}

// The ZFS hosts $jobs send $datasets' scheduled copies to, by name; or why one can't be told from the lists (gone from them, or one unread).
function zfsmTakeOverHostNames($datasets, $jobs) {
	$hosts = $asked = array();
	foreach ($datasets as $zdataset) {
		$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
		if ($job === null || !zfsmScheduleRepeats($job['every']) || in_array($job['server'], $asked, true)) continue;
		$asked[] = $job['server'];
		$host = zfsmScheduleCopiesHost($job);
		if ($host === null) return 'Whether Syncoid made copies on server '.$job['server'].' could not be read: '.zfsmScheduleCopiesServerNot($job);
		if ($host) $hosts[] = $job['server'];
	}
	sort($hosts, SORT_STRING);
	return $hosts;
}

// $datasets as they are here (zfsmTakeOverSeen's, with those directly below them), and the short names of their Sanoid and Syncoid snapshots
// and bookmarks (zfsmScheduleTheirs, by $own) => true; or $unread and why not.
function zfsmTakeOverSourcesRead($datasets, $own, $unread) {
	$lines = zfsmTakeOverGuidsLines(array('server' => ''), $datasets);
	if (is_string($lines)) return $unread.': '.$lines;
	$theirs = array();
	foreach ($lines as $line) {
		$name = explode("\t", $line, 2)[0];
		$at = strcspn($name, '@#');
		$of = substr($name, 0, $at);
		if ($at < strlen($name) && in_array($of, $datasets, true) && zfsmScheduleTheirs($of.'@'.substr($name, $at + 1), $of, $own)) $theirs[substr($name, $at + 1)] = true;
	}
	return array(zfsmTakeOverSeen($lines), $theirs);
}

// zfsmTakeOverMovesPlan's of the copies Syncoid made of $datasets on the ZFS host $server ($sources: zfsmTakeOverSourcesRead's), one sharing snapshots
// with two staying, and zfsmTakeOverAllow's; or $unread and why not, on one connection.
function zfsmTakeOverHostPlan($server, $sources, $rows, $datasets, $jobs, $cfg, $own, $unread) {
	$target = zfsmReplicaTargetOpen($server);
	try {
		$found = isset($target['error']) ? $target['error'] : zfsmTakeOverHostCopies($target, array_intersect_key($sources[0], array_flip($datasets)), $sources[1]);
		if (is_string($found)) return $unread.': '.$found;
		list($copies, $unclear, $seen) = $found;
		$copies = zfsmTakeOverUnused($copies, $seen, $rows, $jobs, $own, $server);
		list($moves, $stays, $along) = zfsmTakeOverMovesPlan($copies, $seen, $sources[0], $rows, $datasets, $jobs, $cfg, $target, $unclear);
		$stays += $unclear;
		ksort($stays, SORT_STRING);
		return array($moves, $stays, $along, zfsmTakeOverAllow($target, $moves));
	} finally {
		zfsmReplicaDisconnect($target);
	}
}

// The review's words for $target when its user runs zfs without sudo and $moves (zfsmTakeOverMovesPlan's) move there: the zfs allow line each
// dataset holding one of them needs; '' otherwise.
function zfsmTakeOverAllow($target, $moves) {
	if (($target['run'] ?? '') !== 'allow' || !$moves) return '';
	$user = $target['remote']['user'];
	$parents = array();
	foreach (array_keys($moves) as $copy) $parents[substr($copy, 0, strrpos($copy, '/'))] = true;
	ksort($parents, SORT_STRING);
	$lines = array_map(function($parent) use ($user) { return 'zfs allow '.$user.' '.ZFSM_TAKE_OVER_ALLOW.' '.zfsmReplicaHostTyped($parent); }, array_keys($parents));
	return 'On server '.$target['server'].', '.$user.' runs zfs without sudo, so zfs refuses each step of Take Over that '.$user.' has no zfs allow for, and that copy '
		.'stays where it is. If you have not yet, Cancel and run '.(count($lines) === 1 ? 'this' : 'these').' there as root: '.implode('; ', $lines);
}

// The review's words of $plans (zfsmTakeOverMoving's): moves, rollbacks, stays, unset (those that stay as no scheduled copies of their source go anywhere,
// not named in stays, nor are those below them), along, and allow (one per host), each copy on a ZFS host named with its server.
function zfsmTakeOverPlansSaid($plans, $cfg) {
	$said = array_fill_keys(array('moves', 'rollbacks', 'stays', 'unset', 'along', 'allow'), array());
	$why = function($items, $on) { return array_map(function($copy, $why) use ($on) { return $copy.$on.($why === '' ? '' : ': '.$why); }, array_keys($items), $items); };
	foreach ($plans as $server => list($moves, $stays, $along, $allow)) {
		$on = zfsmReplicaTargetOn(array('server' => (string)$server));
		foreach ($moves as $copy => $move) $said['moves'][] = $copy === $move[1] ? $copy.$on.' (there already)' : $copy.' to '.$move[1].$on;
		$said['rollbacks'] = array_merge($said['rollbacks'], zfsmTakeOverChangedSaid($moves, $cfg, $on));
		$unset = array_filter($stays, 'is_array');
		foreach ($unset as $copy => list($source)) $said['unset'][] = $copy.$on.' (a copy of '.$source.')';
		$said['stays'] = array_merge($said['stays'], $why(array_filter($stays, function($copy) use ($unset) { return !zfsmUnderAny($copy, array_keys($unset)); }, ARRAY_FILTER_USE_KEY), $on));
		$said['along'] = array_merge($said['along'], $why($along, $on));
		if ($allow !== '') $said['allow'][] = $allow;
	}
	// Moves, stays and those taken along in full, not zfsmKeepFirst: the owner confirms each move, and each other carries its own why.
	return array('moves' => implode(', ', $said['moves']), 'rollbacks' => implode(', ', $said['rollbacks']), 'stays' => implode('; ', $said['stays']),
		'unset' => implode(', ', $said['unset']), 'along' => implode('; ', $said['along']), 'allow' => $said['allow']);
}

// zfsmTakeOverMoves of $moving (zfsmTakeOverPreview's, by server), each ZFS host on one connection: array(those moved, server => those not). A host
// not reached leaves each of its copies where it is, saying why.
function zfsmTakeOverMovesAll($moving, $taken, $cfg) {
	$moved = $failed = array();
	foreach ($moving as $server => $moves) {
		$on = zfsmReplicaTargetOpen((string)$server);
		try {
			$done = isset($on['error']) ? array(array(), zfsmTakeOverUnreached($moves, $on['error'])) : zfsmTakeOverMoves($moves, $taken, $cfg, $on);
		} finally {
			zfsmReplicaDisconnect($on);
		}
		$moved = array_merge($moved, $done[0]);
		if ($done[1]) $failed[$server] = $done[1];
	}
	return array($moved, $failed);
}

// zfsmTakeOverMoves' entries for each of $moves on a host not reached, as $why says.
function zfsmTakeOverUnreached($moves, $why) {
	$failed = array();
	foreach ($moves as $copy => $move) $failed[$copy] = zfsmTakeOverFailed($copy, $move, array('why' => $why) + ZFSM_TAKE_OVER_UNDONE);
	return $failed;
}
