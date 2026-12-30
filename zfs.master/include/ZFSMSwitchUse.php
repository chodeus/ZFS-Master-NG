<?php
// Who uses what a switch, a Switch Back or a Make Permanent unmounts, and the run of each: once what uses it has stopped, under the replication locks, and only
// while it is what its review said.

// Each one's title, by what it says that it stops something for.
define('ZFSM_SWITCH_TITLES', array('the switch' => 'ZFS Snapshot Switch', 'the switch back' => 'ZFS Snapshot Switch Back', 'Make Permanent' => 'ZFS Make Permanent'));

// Who uses $zdataset and each below it, as zfsmDatasetUserKinds, but its volumes, which move in use.
function zfsmSwitchUsers($zdataset) {
	return zfsmDatasetUserKinds($zdataset, zfsmStatePath('/proc'), 3, false);
}

// $users (zfsmSwitchUsers) as text: the first 10, and how many more.
function zfsmSwitchUsed($users) {
	return zfsmKeepFirst(array_keys($users), '; ', 10);
}

// Why $what can't unmount $zdataset and each below it: its $users (zfsmSwitchUsers); '' when it has none.
function zfsmSwitchUsersWhy($zdataset, $what, $users) {
	return $users ? $zdataset.' is in use, and '.$what.' unmounts it and each below it. Using it now: '.zfsmSwitchUsed($users).'. Stop them first' : '';
}

// For a plan of $what: 'tops', the $tops it unmounts with each below them, 'used', who uses them ('' for nobody), and 'stops', what to stop for that
// (zfsmStopsFor); 'error' (zfsmSwitchUsersWhy), with 'busy', when something that does not stop uses one.
function zfsmSwitchUse($tops, $what) {
	$used = $stops = array();
	foreach ($tops as $top) {
		$users = zfsmSwitchUsers($top);
		if (!$users) continue;
		$used += $users;
		// Of all so far together, as one can be on the network of another.
		$stops = zfsmStopsFor($used);
		if (!$stops) return array('error' => zfsmSwitchUsersWhy($top, $what, $users), 'busy' => true);
	}
	return array('tops' => $tops, 'used' => zfsmSwitchUsed($used), 'stops' => $stops);
}

// What a review shows of $plan: all but its $hidden and zfsmSwitchUse's, with what the dialog offers to stop (zfsmStopsOffer).
function zfsmSwitchShown($plan, $hidden) {
	return array_diff_key($plan, array_fill_keys(array_merge($hidden, array('tops', 'used', 'stops', 'busy')), true)) + zfsmStopsOffer($plan['stops'] ?? array());
}

// The answer of $do($plan, $input) under the locks of $hold (zfsmSwitchHold), while $plan() is what the review with $token said, and once what uses it, if
// $stop names it all, has stopped. $words: 'what' that is for, 'undone' and 'would', for a refusal, and 'key', why it needs one (zfsmSwitchKeyCheck).
function zfsmSwitchReviewed($subject, $hold, $plan, $token, $stop, $words, $do, $passphrase = '') {
	$run = function(&$use, &$busy = false) use ($subject, $hold, $plan, $token, $words, $do, $passphrase) {
		$held = array();
		try {
			$why = zfsmSwitchHold($hold, $held);
			$now = $why === '' ? $plan() : array('error' => $why);
			$busy = isset($now['busy']);
			if ($now['error'] !== '') return zfsmFailure($subject, $words['undone'].': '.$now['error']);
			if (!is_string($token) || !hash_equals($now['token'], $token)) return zfsmFailure($subject, 'What '.$words['would'].' has changed since you reviewed it. '.$words['undone'].'; please review it again.');
			list($input, $why) = isset($words['key']) ? zfsmSwitchKeyCheck($now, $passphrase, $words['key']) : array(null, '');
			if ($why !== '') return zfsmFailure($subject, $words['undone'].': '.$why);
			if (!$now['stops']) return $do($now, $input);
			$use = $now;
			return zfsmFailure($subject, $words['undone'].': what uses it has changed since you reviewed it, so please review it again. '.zfsmUsingNow(array($now['used']), false));
		} finally {
			array_map('zfsmJobUnlock', $held);
		}
	};
	$again = function() use ($run) {
		zfsmOutwait(function() use ($run, &$answer) {
			$answer = $run($use, $busy);
			return !$busy;
		});
		return $answer;
	};
	$answer = $run($use);
	if ($use === null || array_diff(array_keys($use['stops']), explode(',', $stop))) return $answer;
	return zfsmStopsAround($subject, $use['tops'], $words['what'], $words['undone'], $use['stops'], function() use ($use) { return zfsmSwitchUsed(array_merge(...array_map('zfsmSwitchUsers', $use['tops']))); }, $again);
}

// zfsmScheduleCopiesHold's replication locks of each of $tops, onto $held, which the caller lets go; '' or why one could not be had.
function zfsmSwitchHold($tops, &$held) {
	foreach ($tops as $top) {
		// One inside another is in that one's tree, whose lock it took: a second flock of that file in this process fails.
		if (zfsmUnderAny($top, array_diff($tops, array($top)))) continue;
		$hold = zfsmScheduleCopiesHold($top);
		if (is_string($hold)) return $hold;
		$held = array_merge($held, array_values($hold[0]));
	}
	return '';
}
