<?php
// Replication's decisions: what a destination holds, what a run would send, and the zfs send and receive for it. The run: ZFSMReplicate.php.

// What a destination already holds is marked on the source by a bookmark for that destination, so the next run stays incremental after the snapshot is gone.
// The destination (zfsmReplicaTargetMark) is hex in the name, because dataset names may hold every character a bookmark name can.
function zfsmReplicaBookmarkPrefix($mark) {
	return 'zfsm_'.bin2hex($mark).'_';
}

// Of a bookmark named with zfsmReplicaBookmarkPrefix: array(its mark, its snapshot's name); null for another's.
function zfsmReplicaBookmarkSplit($mark) {
	return preg_match('/#zfsm_((?:[0-9a-f]{2})+)_(.+)$/', $mark, $match) ? array(hex2bin($match[1]), $match[2]) : null;
}

// The copy a mark (zfsmReplicaTargetMark) names: array('server' => '' for this one, 'dest'); null when it names none, as another tool's zfsm_ab_daily.
function zfsmReplicaMarkTarget($mark) {
	$named = explode('@', $mark);
	$copy = count($named) === 2 ? array('server' => $named[0], 'dest' => $named[1]) : array('server' => '', 'dest' => $named[0]);
	return count($named) <= 2 && zfsmValidDatasetName($copy['dest']) && ($copy['server'] === '' || zfsmReplicaSenderName($copy['server'])) ? $copy : null;
}

// Make Permanent's bookmark on $zdataset (ZFSMSwitchPermanent.php) for the copy $mark names: that copy's next run may roll it back (zfsmReplicaPlanRoll).
// Shorter than the copy's own bookmark there (zfsmReplicaBookmarkPrefix), so it fits wherever that one does.
function zfsmReplicaRollName($zdataset, $mark) {
	return $zdataset.'#zfsmr_'.bin2hex($mark);
}

// That bookmark (zfsmReplicaRollName) when $marks, $zdataset's, hold it; else null.
function zfsmReplicaRollHeld($marks, $zdataset, $mark) {
	$roll = zfsmReplicaRollName($zdataset, $mark);
	return in_array($roll, array_column($marks, 'name'), true) ? $roll : null;
}

// Whether a run here made or updated the copy $mark names: $marks, $zdataset's, hold its bookmark (zfsmReplicaBookmarkPrefix) or Make Permanent's.
function zfsmReplicaMadeBefore($marks, $zdataset, $mark) {
	$prefix = $zdataset.'#'.zfsmReplicaBookmarkPrefix($mark);
	foreach ($marks as $held) if (strncmp($held['name'], $prefix, strlen($prefix)) === 0) return true;
	return zfsmReplicaRollHeld($marks, $zdataset, $mark) !== null;
}

// The copy's mark (zfsmReplicaTargetMark) that Make Permanent's bookmark $name names (zfsmReplicaRollName); null for any other.
function zfsmReplicaRollSplit($name) {
	return preg_match('/#zfsmr_((?:[0-9a-f]{2})+)$/D', $name, $match) ? hex2bin($match[1]) : null;
}

// The copy's mark that a bookmark $name of this plugin names, a run's (zfsmReplicaBookmarkSplit) or Make Permanent's (zfsmReplicaRollSplit); null for another's.
function zfsmReplicaMarkKey($name) {
	$split = zfsmReplicaBookmarkSplit($name);
	return $split === null ? zfsmReplicaRollSplit($name) : $split[0];
}

// That bookmark $name (zfsmReplicaMarkKey) as it is named for the copy $key.
function zfsmReplicaMarkRenamed($name, $key) {
	$zdataset = strstr($name, '#', true);
	$split = zfsmReplicaBookmarkSplit($name);
	return $split === null ? zfsmReplicaRollName($zdataset, $key) : $zdataset.'#'.zfsmReplicaBookmarkPrefix($key).$split[1];
}

// The dataset's snapshots (and bookmarks), oldest first, with their guid, createtxg and the $extra properties by name; null when
// they can't be read.
function zfsmReplicaMarks($zdataset, $types = 'snapshot,bookmark', $extra = array()) {
	$columns = implode(',', array_merge(array('name', 'guid', 'createtxg'), $extra));
	$result = runProcess('zfs', array('list', '-H', '-p', '-d', '1', '-t', $types, '-o', $columns, '-s', 'createtxg', $zdataset));
	return ($result['code'] ?? 1) === 0 ? zfsmReplicaMarksIn($zdataset, $result['output'], $extra) : null;
}

// That list's lines, as this server's zfs or the checker's (zfsmReplicaTargetSnapshots) prints them.
function zfsmReplicaMarksIn($zdataset, $output, $extra = array()) {
	$marks = array();
	$count = 3 + count($extra);
	foreach (preg_split('/\R/', trim((string)$output), -1, PREG_SPLIT_NO_EMPTY) as $line) {
		$parts = explode("\t", $line, $count);
		if (count($parts) !== $count || !preg_match('/^[0-9]+$/D', $parts[1]) || !preg_match('/^[0-9]+$/D', $parts[2])) continue;
		$own = strncmp($parts[0], $zdataset.'@', strlen($zdataset) + 1) === 0 || strncmp($parts[0], $zdataset.'#', strlen($zdataset) + 1) === 0;
		// guids are 64-bit, past PHP's integers: compared as text.
		if ($own) $marks[] = array('name' => $parts[0], 'guid' => $parts[1], 'txg' => (int)$parts[2]) + ($extra ? array_combine($extra, array_slice($parts, 3)) : array());
	}
	return $marks;
}

// The newest destination this dataset was replicated to, from its newest bookmark that names a copy (zfsmReplicaMarkKey), Make Permanent's too:
// array('server' => '' for this one, 'dest'); null when none.
function zfsmReplicaLastDestination($marks) {
	foreach (array_reverse($marks) as $mark) {
		$key = zfsmReplicaMarkKey($mark['name']);
		$last = $key === null ? null : zfsmReplicaMarkTarget($key);
		if ($last !== null) return $last;
	}
	return null;
}

// A snapshot or bookmark as a notification names it: the snapshot's own name, also for this plugin's bookmarks.
function zfsmReplicaShortName($zdataset, $mark) {
	return zfsmReplicaBookmarkSplit($mark)[1] ?? substr($mark, strlen($zdataset) + 1);
}

// The send for a plan: progress on stderr (-v -P), raw as zfsmReplicatePlan decides, incremental from the plan's base, or resumed from its token.
// Records over 128K go whole (-L; raw keeps them too). Keep it on: a copy holding one refuses a later stream without -L.
function zfsmReplicateSendArgs($plan, $dry_run = false) {
	$args = array_merge(array('send', '-P', '-v'), $dry_run ? array('-n') : array());
	if ($plan['mode'] === 'resume') return array_merge($args, array('-t', $plan['token']));
	if ($plan['raw']) $args[] = '-w';
	else $args[] = '-L';
	if ($plan['base'] !== null) array_push($args, '-i', $plan['base']);
	$args[] = $plan['snapshot'];
	return $args;
}

// -s: a stopped run resumes. -u and canmount=noauto keep a filesystem's copy unmounted, even after a reboot; volmode=none keeps a volume's
// copy from being a second block device of the same data. Resumed and incremental receives apply them too. -F only onto a holder. No -s: zfsmReplicaCloneTwin.
function zfsmReplicateReceiveArgs($plan) {
	$args = array_merge(array('receive'), $plan['restart'] ? array() : array('-s'), array('-u', '-o', 'readonly=on'));
	if ($plan['holder']) $args[] = '-F';
	array_push($args, '-o', $plan['type'] === 'filesystem' ? 'canmount=noauto' : 'volmode=none');
	// An encrypted dataset's copy received decrypted is marked so, as a server's checker marks one (zfsmReplicaReceiveMarked).
	if ($plan['how'] !== '' && !$plan['raw']) array_push($args, '-o', ZFSM_REPLICA_RAW.'=off');
	if ($plan['origin'] !== null) array_push($args, '-o', 'origin='.$plan['origin']);
	$args[] = $plan['dest'];
	return $args;
}

function zfsmReplicateSize($output) {
	return preg_match('/^size\s+([0-9]+)\s*$/m', (string)$output, $match) ? (int)$match[1] : null;
}

// What a plan sends, from zfs send -n; null when it can't be estimated.
function zfsmReplicateEstimate($plan) {
	$estimate = runProcess('zfs', zfsmReplicateSendArgs($plan, true));
	return ($estimate['code'] ?? 1) === 0 ? zfsmReplicateSize($estimate['output']) : null;
}

// A plan's refusal: $why for the log, the notification and the dialog's red line. With $fact, $impact and $guide (its section of the
// wiki's Warnings page) the dialog shows those instead, as a warning (zfsmWarningHtml).
function zfsmReplicaRefusal($why, $fact = '', $impact = '', $guide = '') {
	$refused = array('can_proceed' => false, 'error' => $why);
	if ($fact !== '') $refused['refusal'] = array('fact' => $fact, 'impact' => $impact, 'guide' => $guide);
	return $refused;
}

// $answer, a step's plan or why not (a string or a zfsmReplicaRefusal), as the refusal the plan answers; null for a plan that goes on.
function zfsmReplicaRefusalIn($answer) {
	if (is_string($answer)) return zfsmReplicaRefusal($answer);
	return $answer['can_proceed'] === true ? null : $answer;
}

// Why $target could not open (zfsmReplicaTargetOpen): a refusal the dialog guides when this server's key is missing or unusable, or
// the other server takes nothing from it or its area changed; else one with only its red line.
function zfsmReplicaTargetRefusal($target) {
	$why = $target['error'];
	if ($why === ZFSM_REPLICA_NO_KEY) {
		$fact = is_file(zfsmReplicaSshDir().'/id_ed25519') ? 'This server\'s key could not be used' : 'This server has no key yet';
		return zfsmReplicaRefusal($why, $fact, 'Replicate can\'t send to another server', 'no-key-or-the-key-could-not-be-used');
	}
	if ($why === ZFSM_REPLICA_UNACCEPTED) return zfsmReplicaRefusal($why, $target['server'].' doesn\'t accept copies from this server', 'Replicate can\'t send to it', 'copies-not-accepted');
	$area = zfsmReplicaAreaChangedIn($why);
	if ($area === null) return zfsmReplicaRefusal($why);
	return zfsmReplicaRefusal($why, 'A setting of '.$area.' on '.$target['server'].' was changed', $target['server'].' refuses every copy into it', 'the-copies-dataset-was-changed');
}

define('ZFSM_REPLICA_TOO_LONG', 'The names are too long for the bookmark that keeps the next replication incremental');

// $snapshot: the one that doesn't fit, when nobody picked it.
function zfsmReplicaTooLong($snapshot = '') {
	return zfsmReplicaRefusal(ZFSM_REPLICA_TOO_LONG.($snapshot === '' ? '' : ': '.$snapshot), 'The names are too long for this copy\'s bookmark', 'Replicate can\'t send it', 'names-too-long');
}

function zfsmReplicaBookmarkFits($zdataset, $mark, $snapshot) {
	return strlen($zdataset.'#'.zfsmReplicaBookmarkPrefix($mark).$snapshot) <= 255;
}

// What a run from $snapshot to $zdest would do, or why it can't: mode 'full', 'clone' (zfsmReplicaPlanClone), 'incremental' (from 'base') or 'resume' (from 'token'), with an estimated size.
// A null $snapshot is one the run takes first, named $with['new_name']: newer than all the others, its size unknown until then.
// $with['marks'] passes the dataset's marks already read; $with['estimate'] false skips the zfs send -n; $with['target'] is where the copy lives (zfsmReplicaTargetDest), $with['under'] a copy under a dataset; $with['decrypt'] true sends a new copy decrypted (zfsmReplicaPlanCrypt); $with['replace'] true replaces a copy here or on a ZFS host that no longer matches (zfsmReplicaPlanReplace).
// $with['sends']: a schedule's Sends (ZFSMScheduleSends.php), 'all' with its 'copy_keeps'. The plan's 'own' is the snapshot the run is for, 'snapshot' the one it sends now.
function zfsmReplicatePlan($zdataset, $snapshot, $zdest, $with = array()) {
	$target = $with['target'] ?? array('server' => '');
	if (isset($target['error'])) return zfsmReplicaTargetRefusal($target);
	if (!isset($with['marks']) && !zfsmDatasetExists($zdataset)) return zfsmReplicaRefusal('Only an existing dataset can be replicated');
	$sends = $with['sends'] ?? '';
	$from = $snapshot === null || $sends === 'newest' ? null : $zdataset.'@'.$snapshot;
	if ($from !== null && !zfsmValidSnapshotName($from)) return zfsmReplicaRefusal('Pick one of the dataset\'s snapshots');
	list($named, $why) = zfsmReplicaTargetDest($target, $zdataset, $zdest, $with['under'] ?? false);
	if ($named === null) return zfsmReplicaRefusal($why);
	$tag = zfsmKeepTag($target['server'], $zdest);
	$zdest = $named;
	$marks = $with['marks'] ?? zfsmReplicaMarks($zdataset);
	if ($marks === null) return zfsmReplicaRefusal('The dataset\'s snapshots could not be read');
	if ($sends === 'newest') {
		$from = zfsmReplicaNewest($marks);
		if ($from === null) return zfsmReplicaRefusal('The dataset has no snapshot to send');
		$snapshot = substr(strstr($from, '@'), 1);
	}
	$pool = explode('/', $zdataset, 2)[0];
	$encryption = getDatasetProperty($pool, $zdataset, 'encryption');
	$type = getDatasetProperty($pool, $zdataset, 'type');
	if (!is_string($encryption) || !in_array($type, array('filesystem', 'volume'), true)) return zfsmReplicaRefusal('The dataset\'s properties could not be read');
	$where = zfsmReplicaTargetWhere($target, $zdest);
	$because = function($why) { return $why !== '' ? ': '.$why : ''; };
	list($missing, $why) = zfsmReplicaTargetMissing($target, $zdest);
	if ($missing === null) return zfsmReplicaRefusal('Could not check whether '.$where.' exists'.$because($why));
	$key = zfsmReplicaTargetMark($target, $zdest);
	$refused = $sends === 'newest' && !$missing ? zfsmScheduleSendsOnto($target, $zdataset, $zdest, $marks, $tag) : null;
	if ($refused !== null) return $refused;
	$plan = array('can_proceed' => true, 'mode' => 'full', 'snapshot' => $from, 'own' => $from, 'dest' => $zdest, 'server' => $target['server'], 'mark' => $key, 'raw' => $encryption !== 'off' && !($with['decrypt'] ?? false),
		'how' => $encryption !== 'off' ? 'choice' : '', 'type' => $type, 'base' => null, 'origin' => null, 'restart' => false, 'token' => null, 'holder' => false, 'replace' => null,
		'marked' => zfsmReplicaMadeBefore($marks, $zdataset, $key), 'roll_mark' => zfsmReplicaRollHeld($marks, $zdataset, $key), 'rollback' => null, 'may_roll' => $with['may_roll'] ?? true);
	list($token, $why) = $missing ? array('', '') : zfsmReplicaTargetToken($target, $zdest);
	if ($token === null) return zfsmReplicaRefusal('Could not check whether '.$where.' holds a part-received replication'.$because($why));
	if ($token !== '') {
		$plan = zfsmReplicaPlanResume($plan, $target, $zdataset, $token);
		if (zfsmReplicaRefusalIn($plan) === null) $plan = zfsmReplicaPlanCrypt($plan, $target, $zdataset);
		return zfsmReplicaRefusalIn($plan) ?? $plan;
	}
	$snap = $from === null ? array('name' => null, 'guid' => '', 'txg' => PHP_INT_MAX) : null;
	foreach ($marks as $mark) if ($from !== null && $mark['name'] === $from) $snap = $mark;
	if ($snap === null) return zfsmReplicaRefusal('The snapshot '.$from.' no longer exists');
	$untaken = $from === null ? zfsmNewSnapshotNameWhy($with['new_name'] ?? '') : '';
	if ($untaken !== '') return zfsmReplicaRefusal($untaken);
	if (!zfsmReplicaBookmarkFits($zdataset, $key, $from !== null ? $snapshot : ($with['new_name'] ?? ''))) return zfsmReplicaTooLong($sends === 'newest' ? $from : '');
	if (!$missing) $plan = zfsmReplicaPlanOnto($plan, $target, $zdataset, $marks, $snap, $with['replace'] ?? false, $sends);
	$refused = zfsmReplicaRefusalIn($plan);
	if ($refused !== null) return $refused;
	// A bookmark for this copy means a run made it before: a schedule's full send there, or onto a holder made there since, would
	// refill what someone removed.
	if (($missing || $plan['holder']) && ($with['scheduled'] ?? false) && $plan['marked']) {
		$now = $missing ? $where.' is gone' : zfsmReplicaHolderSaid($where);
		return zfsmReplicaRefusal($now.', though this dataset made a copy there before; this schedule sends only changes, so replicate it once by hand to make a new copy');
	}
	if ($sends === 'all') $plan = zfsmReplicaPlanNext($plan, $zdataset, $marks, $snap, zfsmReplicaTargetKept($target) ? $with['copy_keeps'] ?? null : null);
	$refused = zfsmReplicaRefusalIn($plan);
	if ($refused !== null) return $refused;
	$plan = zfsmReplicaPlanCrypt($plan, $target, $zdataset);
	if ($missing && !is_string($plan)) $plan = zfsmReplicaPlanClone($plan, $target, $zdataset);
	if (is_string($plan)) return zfsmReplicaRefusal($plan);
	return array_merge($plan, array('size' => $from === null || ($with['estimate'] ?? true) === false ? null : zfsmReplicateEstimate($plan)));
}

// $plan carrying on the run that stopped part-way and left $token on the copy (zfs send -t), whatever snapshot is picked now, raw
// when it was (the token says rawok); onto a holder with -F again, which zfs asks for there. Else why not.
function zfsmReplicaPlanResume($plan, $target, $zdataset, $token) {
	$zdest = $plan['dest'];
	$where = zfsmReplicaTargetWhere($target, $zdest);
	$stuck = function($why) use ($where) {
		return zfsmReplicaRefusal($why, $where.' holds a stopped replication that can\'t carry on', 'Replicate can\'t send to it until that is discarded', 'a-stopped-replication-that-cant-carry-on');
	};
	$info = runProcess('zfs', array('send', '-P', '-v', '-n', '-t', $token));
	$snapshot = ($info['code'] ?? 1) === 0 ? zfsmReplicaResumeSnapshot($info['output']) : null;
	if ($snapshot === null) return $stuck($where.' holds a part-received replication that can\'t be resumed ('.zfsmOneLine($info['output'] ?? '').'); zfs receive -A on that dataset discards it');
	if (strncmp($snapshot, $zdataset.'@', strlen($zdataset) + 1) !== 0) {
		return zfsmReplicaRefusal($where.' holds a part-received replication of '.$snapshot.', not of this dataset', $where.' holds a stopped replication of '.explode('@', $snapshot, 2)[0],
			'Replicate can\'t send to it until that one is finished or discarded', 'a-stopped-replication-of-another-dataset');
	}
	// A new pick or a shorter prefix can't help: the run carries on its own snapshot.
	if (!zfsmReplicaBookmarkFits($zdataset, $plan['mark'], substr($snapshot, strlen($zdataset) + 1))) return $stuck($where.' holds a stopped replication that can\'t carry on: '.lcfirst(ZFSM_REPLICA_TOO_LONG));
	$holder = false;
	list($marked, $unread) = zfsmReplicaHolderRead($target, $zdest);
	if ($marked === null) return $where.' holds a stopped replication, and whether it is an empty dataset that holds the copies below it could not be read: '.$unread;
	if ($marked) {
		list($held, $why) = zfsmReplicaTargetSnapshots($target, $zdest);
		if ($held === null) return zfsmReplicaUnread($where, $why);
		$holder = $held === array();
		$mounted = $holder ? zfsmReplicaHolderMounted($target, $zdest) : '';
		if ($mounted !== '') return zfsmReplicaHolderSaid($where).', and '.$mounted;
	}
	return array_merge($plan, array('mode' => 'resume', 'snapshot' => $snapshot, 'token' => $token, 'size' => zfsmReplicateSize($info['output']), 'holder' => $holder,
		'raw' => preg_match('/^\s*rawok = 1\s*$/m', (string)$info['output']) === 1, 'how' => $plan['how'] === '' ? '' : 'token'));
}

// How $plan sends an encrypted dataset, or why it can't: into a copy as it was made (zfsmReplicaPlanMade), else as picked or as the
// stopped run went (zfsmReplicaPlanResume); decrypted once its keys are loaded (zfsmReplicaPlanKeys), and a new copy only where it is marked.
function zfsmReplicaPlanCrypt($plan, $target, $zdataset) {
	if ($plan['how'] === '') return $plan;
	$into = $plan['mode'] === 'full' ? substr($plan['dest'], 0, strrpos($plan['dest'], '/')) : $plan['dest'];
	$crypt = false;
	if ($plan['mode'] === 'incremental' || !$plan['raw']) {
		list($crypt, $why) = zfsmReplicaTargetCrypt($target, $into);
		if ($crypt === null) return zfsmReplicaCryptUnread($target, $into, $why);
	}
	if ($plan['mode'] === 'incremental') $plan = zfsmReplicaPlanMade($plan, $crypt);
	if ($plan['raw']) return $plan;
	if ($crypt === false && $plan['mode'] === 'full') return $target['server'].' runs an older ZFS Master NG, which can\'t mark a decrypted copy: update it there, or pick Raw';
	return zfsmReplicaPlanKeys($plan, $target, $zdataset, $crypt, $into);
}

// $plan into a copy that is there, as it was made: decrypted when it is plain or marked so (ZFSM_REPLICA_RAW), else raw. As picked
// when $crypt is false: an older checker can't say.
function zfsmReplicaPlanMade($plan, $crypt) {
	if ($crypt === false) return array_merge($plan, array('how' => 'old'));
	return array_merge($plan, array('how' => 'copy', 'raw' => $crypt['encryption'] !== 'off' && !$crypt['decrypted']));
}

// Decrypted $plan once $zdataset's key is loaded, and there the key of $into, which the copy takes ($crypt: zfsmReplicaTargetCrypt's,
// false unread); else why not.
function zfsmReplicaPlanKeys($plan, $target, $zdataset, $crypt, $into) {
	$key = getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'keystatus');
	if ($key === null) return 'Whether the key of '.$zdataset.' is loaded could not be read';
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	$made = array('copy' => ', and '.$where.' was made decrypted, so it takes only that', 'token' => ', and the run that stopped at '.$where.' was decrypted, so only that carries it on');
	if ($key !== 'available') return 'The key of '.$zdataset.' is not loaded'.($made[$plan['how']] ?? ', so only Raw can send it').': unlock it first';
	if (!is_array($crypt) || $crypt['encryption'] === 'off' || $crypt['keystatus'] === 'available') return $plan;
	$locked = 'The key of '.zfsmReplicaTargetWhere($target, $into).' is not loaded, so ';
	return $locked.($into === $plan['dest'] ? 'nothing decrypted can be received into it: unlock it there first' : 'a decrypted copy can\'t be received into it: unlock it there, or pick Raw');
}

// The snapshot zfs send -P -v -n -t $token sends, by the name zfs finds it under by guid; the token's toname keeps the one it had
// before a rename. Null when $output names none.
function zfsmReplicaResumeSnapshot($output) {
	return preg_match('/^(?:full|incremental\t[^\t\n]+)\t([^\t\n]+)\t[0-9]+\s*$/m', (string)$output, $match) ? $match[1] : null;
}

// $plan into a copy that is there: the changes since the mark its newest snapshot, or one it rolls back to, came from (zfsmReplicaPlanFrom),
// else in full onto a holder (zfsmReplicaPlanHolder), or in place of one that no longer matches when $replace; or why not. $snap: the mark it sends; with
// $sends (ZFSMScheduleSends.php) 'newest', a copy that holds it, or one the dataset had since, has nothing to get ('held').
function zfsmReplicaPlanOnto($plan, $target, $zdataset, $marks, $snap, $replace = false, $sends = '') {
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	list($held, $why) = zfsmReplicaTargetSnapshots($target, $plan['dest']);
	if ($held === null) return zfsmReplicaUnread($where, $why);
	if (!$held) return zfsmReplicaPlanHolder($plan, $target);
	$newest = end($held);
	$from = zfsmReplicaPlanFrom($plan, $target, $marks, $held);
	if (isset($from['can_proceed'])) return $from;
	// A rollback refused leaves Replace, which keeps the old copy aside, as one held asks.
	if (is_string($from) && !$replace) return zfsmReplicaRefusal($from);
	list($base, $rollback) = is_string($from) ? array(null, null) : $from;
	$since = $rollback['to'] ?? substr(strrchr($newest['name'], '@'), 1);
	if ($base !== null && $base['guid'] === $snap['guid']) return zfsmReplicaRefusal($where.' already holds '.$snap['name']) + ($sends === 'newest' ? array('held' => true) : array());
	if ($sends === 'newest' && $base !== null && $base['txg'] > $snap['txg']) return zfsmReplicaRefusal($where.' already holds '.$zdataset.'@'.$since) + array('held' => true);
	$newer = $base !== null && $base['txg'] > $snap['txg'] ? $where.' already holds '.$base['name'].', which is newer than '.$snap['name'] : '';
	$unmatched = $base === null ? $newest['name'].' is not on this dataset, so '.$where.' can\'t be updated without destroying it' : $newer;
	if ($unmatched === '') return zfsmReplicaPlanTwins(array_merge($plan, array('mode' => 'incremental', 'base' => $base['name'], 'since' => $since, 'rollback' => $rollback)), $held, $snap, $sends, $where);
	if ($replace) return zfsmReplicaPlanReplace($plan, $target, $zdataset, $unmatched, $newer);
	if ($newer === '') return zfsmReplicaRefusal($unmatched, $where.' no longer matches this dataset', 'Replicate can\'t add to it', 'the-copy-no-longer-matches');
	// By short names: the copy's own, as $base may be another tool's bookmark, and the one picked, as the Snapshot list shows it.
	$fact = $where.' already holds '.substr(strrchr($newest['name'], '@'), 1).', which is newer than '.zfsmReplicaShortName($zdataset, $snap['name']);
	return zfsmReplicaRefusal($newer, $fact, 'Replicate can\'t send an older snapshot to it', 'the-copy-holds-a-newer-snapshot');
}

// $plan to add $snap to a copy that holds $held, less those its rollback destroys; or why not: zfs receives no second snapshot of a name. With $sends
// 'all', the names there go in 'names' (zfsmReplicaPlanNext).
function zfsmReplicaPlanTwins($plan, $held, $snap, $sends, $where) {
	$names = array_map(function($mark) { return substr(strrchr($mark['name'], '@'), 1); }, $held);
	if ($plan['rollback'] !== null) $names = array_slice($names, 0, (int)array_search($plan['rollback']['to'], $names, true) + 1);
	if ($snap['name'] !== null && in_array(substr(strrchr($snap['name'], '@'), 1), $names, true)) return zfsmReplicaRefusal($where.' already holds another snapshot by the name of '.$snap['name'].'; rename or destroy one of the two');
	return $sends === 'all' ? $plan + array('names' => $names) : $plan;
}

// The mark in $marks that $newest, the copy's newest snapshot, came from: a snapshot first, as older OpenZFS can't send raw from some
// bookmarks; null when none.
function zfsmReplicaPlanBase($marks, $newest) {
	$base = null;
	foreach ($marks as $mark) if ($mark['guid'] === $newest['guid'] && ($base === null || strpos($mark['name'], '@') !== false)) $base = $mark;
	return $base;
}

// array(the mark in $marks that the newest of $held, the copy's snapshots, came from, null), else one older Make Permanent's mark lets the copy
// roll back to and that rollback (zfsmReplicaPlanRoll), else array(null, null); or why not, or a trusted server's refusal (zfsmReplicaRollThere).
function zfsmReplicaPlanFrom($plan, $target, $marks, $held) {
	$base = zfsmReplicaPlanBase($marks, end($held));
	return $base !== null ? array($base, null) : (zfsmReplicaPlanRoll($plan, $target, $marks, $held) ?? array(null, null));
}

// With Make Permanent's mark ('roll_mark'), here or on a ZFS host: array(the mark the newest of $held on this dataset came from, the rollback:
// 'to' and 'guid' of that one there, 'gone' naming those newer (zfsmKeepFirst)); else null, why not (zfsmReplicaRollWhyNot), or a trusted server's refusal (zfsmReplicaRollThere).
function zfsmReplicaPlanRoll($plan, $target, $marks, $held) {
	if ($plan['roll_mark'] === null) return null;
	$short = function($snapshot) { return substr(strrchr($snapshot['name'], '@'), 1); };
	for ($i = count($held) - 1; $i >= 0; $i--) {
		$base = zfsmReplicaPlanBase($marks, $held[$i]);
		if ($base === null) continue;
		$newer = array_slice($held, $i + 1);
		if (!zfsmReplicaTargetKept($target)) return zfsmReplicaRollThere($target, $plan['dest'], $short($held[$i]), array_map($short, $newer));
		$gone = $plan['may_roll'] ? zfsmReplicaRollGone($target, $plan['dest'], $held[$i], $newer) : ZFSM_DESTRUCTIVE_OFF;
		$why = is_string($gone) ? $gone : zfsmReplicaRollWhyNot($target, $plan['dest'], $newer);
		if ($why !== '') return zfsmReplicaTargetWhere($target, $plan['dest']).' could not be rolled back to '.$short($held[$i]).': '.$why;
		return array($base, array('to' => $short($held[$i]), 'guid' => $held[$i]['guid'], 'gone' => zfsmKeepFirst($gone, ', ')));
	}
	return null;
}

// The refusal for a copy on a trusted server, whose checker rolls nothing back, that holds $gone newer than $to, its newest snapshot on this dataset.
function zfsmReplicaRollThere($target, $zdest, $to, $gone) {
	$where = zfsmReplicaTargetWhere($target, $zdest);
	return zfsmReplicaRefusal($where.' could not be rolled back to '.$to.': a server with ZFS Master NG rolls back nothing it is sent, so roll it back there, destroying '
		.zfsmKeepFirst($gone, ', ').', and the next replication adds to it', $where.' holds snapshots this dataset does not have: '.zfsmKeepFirst($gone, ', '),
		'Replicate can\'t add to it until it is rolled back to '.$to.' on '.$target['server'], 'roll-a-copy-back-on-its-server');
}

// What rolling the copy $zdest on $target back to $to destroys, by short name: $newer, its snapshots, then its bookmarks as new, which libzfs
// zfs_rollback destroys too (a bookmark's name keeps its #); or why those could not be read.
function zfsmReplicaRollGone($target, $zdest, $to, $newer) {
	$listed = zfsmReplicaTargetZfs($target, array('list', '-H', '-p', '-d', '1', '-t', 'bookmark', '-o', 'name,guid,createtxg', '-s', 'createtxg', $zdest), ZFSM_REPLICA_LIST_BYTES);
	if (($listed['code'] ?? 1) !== 0) return 'its bookmarks could not be read: '.zfsmKeepError($listed, 'zfs list failed');
	$marks = array_filter(zfsmReplicaMarksIn($zdest, $listed['output']), function($mark) use ($to) { return $mark['txg'] > $to['txg']; });
	return array_map(function($mark) use ($zdest) { return ltrim(substr($mark['name'], strlen($zdest)), '@'); }, array_merge($newer, $marks));
}

// Why the copy $zdest on $target is not rolled back, destroying $newer (its snapshots): not read-only, one of those held, which zfs keeps
// once it destroyed the others (libzfs rollback_destroy), or cloned, as a clone's copy is (zfsmReplicaPlanClone), or one unread; '' when it can be.
function zfsmReplicaRollWhyNot($target, $zdest, $newer) {
	$readonly = zfsmReplicaReadOnly($target, $zdest);
	if ($readonly === false) return 'it is not read-only, and a rollback would lose what was written to it';
	if ($readonly !== true) return 'whether it is read-only could not be read: '.$readonly;
	$holds = zfsmReplicaTargetZfs($target, array_merge(array('holds', '-H'), array_column($newer, 'name')));
	if (($holds['code'] ?? 1) !== 0) return 'whether its newer snapshots are held could not be read: '.zfsmKeepError($holds, 'zfs holds failed');
	$held = zfsmLines($holds['output']);
	if ($held !== array()) return zfsmReplicaTargetWhere($target, explode("\t", $held[0])[0]).' is held, and the rollback would destroy it: release its hold first';
	$clones = zfsmReplicaTargetZfs($target, array_merge(array('get', '-H', '-p', '-o', 'name,value', 'clones'), array_column($newer, 'name')), ZFSM_REPLICA_LIST_BYTES);
	if (($clones['code'] ?? 1) !== 0) return 'whether its newer snapshots have clones could not be read: '.zfsmKeepError($clones, 'zfs get failed');
	foreach (zfsmLines($clones['output']) as $line) {
		list($snapshot, $clone) = array_pad(explode("\t", $line, 2), 2, '');
		if (trim($clone, "- \t") !== '') return zfsmReplicaTargetWhere($target, $snapshot).' has a clone, '.str_replace(',', ', ', $clone).', and the rollback would destroy it: delete that first';
	}
	return '';
}

// $plan to send in full once the run renames aside the copy that no longer matches on $target (zfsmReplicateAside), with $newer when the
// copy is only ahead of the snapshot; else $unmatched and why it stays. A trusted server's checker renames nothing.
function zfsmReplicaPlanReplace($plan, $target, $zdataset, $unmatched, $newer) {
	if (!zfsmReplicaTargetKept($target)) return $unmatched.'; only a copy on this server or a host is replaced';
	$readonly = zfsmReplicaReadOnly($target, $plan['dest']);
	if (is_string($readonly)) return $unmatched.'; whether it is read-only could not be read: '.$readonly;
	if (!$readonly) return $unmatched.'; it is not read-only, so it is not replaced: only a read-only copy is';
	list($listed, $why) = zfsmReplicaListed($target, $plan['dest']);
	if ($listed === null) return $unmatched.'; whether it is mounted or has datasets below it could not be read: '.$why;
	// The rename would take a dataset below it, which may be another schedule's copy.
	$below = array_values(array_diff(array_keys($listed), array($plan['dest'])));
	if ($below !== array()) return $unmatched.'; '.$below[0].(count($below) > 1 ? ' and '.(count($below) - 1).' more are' : ' is').' below it, so it is not replaced: only a copy with nothing below it is';
	if (($listed[$plan['dest']] ?? '') === 'yes') return $unmatched.'; '.zfsmReplicaTargetWhere($target, $plan['dest']).' is mounted, so it is not replaced: unmount it first';
	$read = zfsmScheduleRead();
	if ($read === null) return $unmatched.'; it is not replaced, as '.zfsmScheduleUnreadable();
	$by = zfsmScheduleCopyOf($read['valid'], $zdataset, $plan['dest'], $target['server']);
	if ($by !== null) return $unmatched.'; it has the name a schedule gives '.zfsmScheduleCopyText($by[0], $by[1], '', ', so it is not replaced: give this copy another name');
	return array_merge($plan, array('replace' => $plan['dest'].'_replaced_'.date('Ymd_Hi'), 'newer' => $newer));
}

// A holder (zfsmReplicaHolder) as each refusal over it names it.
function zfsmReplicaHolderSaid($where) {
	return $where.' is an empty dataset that holds the copies below it';
}

// Why the snapshots of the copy at $where (zfsmReplicaTargetSnapshots) could not be read.
function zfsmReplicaUnread($where, $why) {
	return 'The snapshots of '.$where.' could not be read'.($why !== '' ? ': '.$why : '');
}

// The refusal when whether $zdest on $target is encrypted (zfsmReplicaTargetCrypt) could not be read.
function zfsmReplicaCryptUnread($target, $zdest, $why) {
	return 'The encryption of '.zfsmReplicaTargetWhere($target, $zdest).' could not be read'.($why !== '' ? ': '.$why : '');
}

// $plan into a copy that holds no snapshot: in full with -F when it is a holder here or on a ZFS host, which keeps the copies below
// it; zfs refuses a raw stream there, and any stream onto an encrypted holder. Else (and on a trusted server) why not.
function zfsmReplicaPlanHolder($plan, $target) {
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	$taken = function($why) use ($where) { return zfsmReplicaRefusal($why, $where.' already exists and has no snapshots', 'Replicate can\'t put a copy there', 'the-name-is-taken'); };
	if (!zfsmReplicaTargetKept($target)) return $taken($where.' already exists and holds no snapshot, such as an empty dataset made to hold the copies below it; nothing is received over a dataset on another server');
	list($marked, $unread) = zfsmReplicaHolderRead($target, $plan['dest']);
	if ($marked === null) return $where.' already exists and holds no snapshot, and whether it is an empty dataset that holds the copies below it could not be read: '.$unread;
	if (!$marked) return $taken($where.' already exists and holds no snapshot, so it can\'t be updated without destroying it');
	$fact = zfsmReplicaHolderSaid($where);
	$holder = function($why, $impact = 'Replicate can\'t put a copy there') use ($fact) {
		return zfsmReplicaRefusal($fact.'. '.$why, $fact, $impact, 'an-empty-dataset-holds-the-copies-below-it');
	};
	list($crypt) = zfsmReplicaTargetCrypt($target, $plan['dest']);
	if (!is_array($crypt)) return $fact.', and whether it is encrypted could not be read';
	if ($crypt['encryption'] !== 'off') return $holder('It is encrypted, so zfs cannot receive this copy over it');
	if ($plan['raw']) return $holder('zfs cannot receive the raw copy of an encrypted dataset over it. Pick Decrypted under Send in Replicate', 'Replicate can\'t put a raw copy there. Pick Decrypted under Send');
	$mounted = zfsmReplicaHolderMounted($target, $plan['dest']);
	return $mounted === '' ? array_merge($plan, array('holder' => true)) : $fact.', and '.$mounted;
}

// The ticks of $choices (zfsmPostChoices) a plan takes in its $with: 'decrypt' (zfsmReplicaPlanCrypt), 'replace' (zfsmReplicaPlanReplace), 'sends' and 'copy_keeps' (zfsmReplicaPlanNext), and
// 'may_roll', false only from a run by hand without Destructive Mode (zfsmStartReplicate), which refuses a rollback (zfsmReplicaPlanRoll).
function zfsmReplicateTicks($choices) {
	return array('decrypt' => ($choices['decrypt'] ?? false) === true, 'replace' => ($choices['replace'] ?? false) === true, 'sends' => $choices['sends'] ?? '', 'copy_keeps' => $choices['copy_keeps'] ?? null, 'may_roll' => ($choices['may_roll'] ?? true) !== false);
}

// What the Replicate dialog shows: snapshots newest first, the last destination, the trusted servers and ZFS hosts, on $opening the warning if a repeat
// leaves it out and whether Send shows, and the plan once a destination is given ($choices: Replicate's ticks, zfsmPostChoices); for a
// server also its area, or why not.
function zfsmReplicatePreview($zdataset, $snapshot, $zdest, $cfg, $server = '', $opening = false, $choices = array()) {
	if (!zfsmDatasetExists($zdataset)) return array('can_proceed' => false, 'error' => 'Only an existing dataset can be replicated');
	$marks = zfsmReplicaMarks($zdataset);
	if ($marks === null) return array('can_proceed' => false, 'error' => 'The dataset\'s snapshots could not be read');
	$snapshots = array();
	foreach (array_reverse($marks) as $mark) if (strpos($mark['name'], '@') !== false) $snapshots[] = substr($mark['name'], strlen($zdataset) + 1);
	$lists = zfsmReplicaServerLists('');
	// A ZFS host's copy is a full dataset name there, as one here is ('hosts').
	$options = array('snapshots' => $snapshots, 'last_destination' => zfsmReplicaLastDestination($marks), 'servers' => $lists['servers'], 'hosts' => $lists['hosts'],
		'server' => $server, 'area' => null) + $lists;
	if ($opening) $options['warning'] = zfsmScheduleRepeatRead($zdataset, $cfg, ZFSM_SCHEDULE_COUNT_WAIT)['warning'];
	// The dialog builds Send's row once, from this answer; an unread encryption offers it too, as the plan reads it again.
	if ($opening) $options['encrypted'] = getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'encryption') !== 'off';
	$lock_file = zfsmJobLockFile($zdataset, 'replicate');
	if ($lock_file !== null && zfsmJobRunning($lock_file)) return array_merge($options, array('can_proceed' => false, 'error' => 'A replication of this dataset is already running'));
	if ($zdest === '' && $server === '') return array_merge($options, array('can_proceed' => false, 'error' => ''));
	$target = zfsmReplicaTargetOpen($server);
	try {
		$options['area'] = $target['area'] ?? null;
		if ($zdest === '' && !isset($target['error'])) return array_merge($options, array('can_proceed' => false, 'error' => ''));
		// No snapshot picked means the run takes one first (zfsmStartReplicate).
		return array_merge($options, zfsmReplicatePlan($zdataset, $snapshot !== '' ? $snapshot : null, $zdest, array('marks' => $marks, 'new_name' => zfsmNewSnapshotName($cfg, time()), 'target' => $target)
			+ zfsmReplicateTicks(array('may_roll' => zfsmDestructiveMode($cfg)) + $choices)));
	} finally {
		zfsmReplicaDisconnect($target);
	}
}
