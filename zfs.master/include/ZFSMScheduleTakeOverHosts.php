<?php
// Take Over's moves by server (include/ZFSMScheduleTakeOver.php): the copies Syncoid made here, by the server they are on ('' here).

// zfsmTakeOverMovesPlan's of $datasets' copies here ($copies, $seen: zfsmTakeOverCopiesRead's), by the schedules saved now: server ('' here) =>
// array(moves, stays, along), none when no copy is there; or why Take Over can't go on.
function zfsmTakeOverMoving($copies, $seen, $rows, $datasets, $cfg) {
	if (!array_intersect($copies, $datasets)) return array();
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	$jobs = $read['valid'];
	$here = zfsmTakeOverRead(function() use ($copies, $seen, $rows, $datasets, $jobs, $cfg) { return zfsmTakeOverMovesPlan($copies, $seen, $seen, $rows, $datasets, $jobs, $cfg); },
		'Where this dataset\'s copies can move could not be read');
	return is_string($here) ? $here : array('' => $here);
}

// The review's words of $plans (zfsmTakeOverMoving's): moves, rollbacks, stays and along, each copy on another server named with its server.
function zfsmTakeOverPlansSaid($plans, $cfg) {
	$said = array_fill_keys(array('moves', 'rollbacks', 'stays', 'along'), array());
	$why = function($items, $on) { return array_map(function($copy, $why) use ($on) { return $copy.$on.($why === '' ? '' : ': '.$why); }, array_keys($items), $items); };
	foreach ($plans as $server => list($moves, $stays, $along)) {
		$on = zfsmReplicaTargetOn(array('server' => (string)$server));
		foreach ($moves as $copy => $move) $said['moves'][] = $copy === $move[1] ? $copy.$on.' (there already)' : $copy.' to '.$move[1].$on;
		$said['rollbacks'] = array_merge($said['rollbacks'], zfsmTakeOverChangedSaid($moves, $cfg, $on));
		$said['stays'] = array_merge($said['stays'], $why($stays, $on));
		$said['along'] = array_merge($said['along'], $why($along, $on));
	}
	// Moves, stays and those taken along in full, not zfsmKeepFirst: the owner confirms each move, and each other carries its own why.
	return array('moves' => implode(', ', $said['moves']), 'rollbacks' => implode(', ', $said['rollbacks']), 'stays' => implode('; ', $said['stays']),
		'along' => implode('; ', $said['along']));
}

// zfsmTakeOverMoves of $moving (zfsmTakeOverPreview's, by server), each server's on one connection: array(those moved, server => those not).
function zfsmTakeOverMovesAll($moving, $taken, $cfg) {
	$moved = $failed = array();
	foreach ($moving as $server => $moves) {
		$on = zfsmReplicaTargetOpen((string)$server);
		try {
			$done = zfsmTakeOverMoves($moves, $taken, $cfg, $on);
		} finally {
			zfsmReplicaDisconnect($on);
		}
		$moved = array_merge($moved, $done[0]);
		if ($done[1]) $failed[$server] = $done[1];
	}
	return array($moved, $failed);
}
