<?php
// Keep: after a schedule's run lands, its snapshots that its Keep (zfsmKeepRules) doesn't keep go, and a copy's here by its Copy Keeps;
// a run holds what it sends until a run to the copy lands or none is left to carry on; zfsmReplicateSent says which hold stays longer.
// zfsmRunReplicate (ZFSMReplicate.php) prunes; zfsmReplicateSent holds and releases; zfsmServeReplica and zfsmScheduleSnapshotRun prune.
require_once __DIR__.'/ZFSMKeepRules.php';

define('ZFSM_KEEP_TAG', 'zfs.master:schedule');
// The tag on every snapshot a snapshot schedule takes: no copy's (16 hex), and one value for all, so a rename keeps counting them.
define('ZFSM_KEEP_SNAPSHOTS', 'snapshots');
define('ZFSM_KEEP_HOLD', 'zfsm-resume-');
// Snapshots Admin's Hold.
define('ZFSM_HOLD', 'zfsmaster');
// Between a copy's snapshot that stayed and its source, which stays with it (zfsmKeepRemove); zfsmKeepStayed counts such a line as two.
define('ZFSM_KEEP_TWIN', ', so its source stays too: ');
// A run or receive removes at most this many of a dataset's snapshots, oldest first, and their twins in a copy here; the next
// one removes more.
define('ZFSM_KEEP_PER_RUN', 50);

// Whether a Keep or Versions to keep left more for the next run to remove since this was last asked: that run isn't left out (zfsmUnchangedDid).
function zfsmKeepMore($more = false) {
	$had = $GLOBALS['zfsm_keep_more'] ?? false;
	$GLOBALS['zfsm_keep_more'] = $more;
	return $had;
}

// Why Keep removed a snapshot, as its log line says: $who keeps the others ("its schedule").
function zfsmKeepWhy($keep, $who) {
	return 'not among '.zfsmKeepWords($keep).' '.$who.' keeps';
}

// A copy's tag on its schedule's snapshots and in its holds: 16 hex of the copy's mark as the schedule names it, known before a
// server is asked. No name shows in diagnostics, and a schedule added again for the copy finds its snapshots.
function zfsmKeepTag($server, $zdest) {
	return substr(hash('sha256', zfsmReplicaTargetMark(array('server' => $server), $zdest)), 0, 16);
}

// The properties a run's snapshot is taken with: a schedule's run ($keep not null) tags it for the copy.
function zfsmKeepProps($keep, $tag) {
	return $keep === null ? array() : array(ZFSM_KEEP_TAG => $tag);
}

function zfsmKeepHoldTag($tag) {
	return ZFSM_KEEP_HOLD.$tag;
}

// $zdataset's snapshots, oldest first, with when each was taken, held, cloned and Keep's tag; null when they can't be read. A row
// that doesn't parse is left out, so Keep neither removes nor counts it and keeps more, never fewer. $target: where it lives.
function zfsmKeepSnapshots($zdataset, $target = array('server' => '')) {
	$by = zfsmKeepSnapshotsOf(array($zdataset), $target);
	return is_string($by) ? null : $by[$zdataset];
}

// zfsmKeepSnapshots of each of $datasets, in one zfs list where they live ($target: here or a ZFS host); why not when they can't be read.
function zfsmKeepSnapshotsOf($datasets, $target = array('server' => '')) {
	$extra = array('creation', 'userrefs', 'clones', ZFSM_KEEP_TAG);
	$columns = implode(',', array_merge(array('name', 'guid', 'createtxg'), $extra));
	// A host's list past 16 MiB fails, so Keep keeps all.
	$listed = zfsmReplicaTargetZfs($target, array_merge(array('list', '-H', '-p', '-d', '1', '-t', 'snapshot', '-o', $columns, '-s', 'createtxg'), $datasets), ZFSM_REPLICA_LIST_BYTES);
	if (($listed['code'] ?? 1) !== 0) return zfsmKeepError($listed, 'zfs list failed');
	$lines = array();
	foreach (zfsmLines($listed['output']) as $line) $lines[(string)strstr($line, '@', true)][] = $line;
	$by = array();
	foreach ($datasets as $zdataset) {
		$rows = array_map(function($mark) use ($target) { return zfsmKeepRow($mark, $target); }, zfsmReplicaMarksIn($zdataset, implode("\n", $lines[$zdataset] ?? array()), $extra));
		$by[$zdataset] = array_values(array_filter($rows));
	}
	return $by;
}

// A snapshot's row, with where it lives ('on'), where zfsmKeepRemove destroys it.
function zfsmKeepRow($mark, $target) {
	if (!preg_match('/^[0-9]+$/D', $mark['userrefs']) || !preg_match('/^[0-9]+$/D', $mark['creation'])) return null;
	return array('name' => $mark['name'], 'guid' => $mark['guid'], 'txg' => $mark['txg'], 'creation' => (int)$mark['creation'], 'held' => $mark['userrefs'] !== '0',
		'cloned' => $mark['clones'] !== '' && $mark['clones'] !== '-', 'tag' => $mark[ZFSM_KEEP_TAG], 'on' => $target);
}

// Why zfs failed, here (zfsmCommandError with $fallback) or on a ZFS host (zfsmReplicaAsk's error, which names ssh's own failures).
function zfsmKeepError($answer, $fallback) {
	return $answer['error'] ?? zfsmCommandError($answer, $fallback);
}

// The snapshots $tag marks ($tag null: every one) that $keep's rules don't keep (none without rules), oldest first, never one
// held or cloned; null when they can't be read. The caller takes ZFSM_KEEP_PER_RUN of those it can remove.
function zfsmKeepSurplus($zdataset, $keep, $tag, $target = array('server' => '')) {
	if (!zfsmKeepRules($keep)) return array();
	$snapshots = zfsmKeepSnapshots($zdataset, $target);
	return $snapshots === null ? null : zfsmKeepPast($snapshots, $keep, $tag);
}

// zfsmKeepSurplus of snapshots already read.
function zfsmKeepPast($snapshots, $keep, $tag) {
	$rules = zfsmKeepRules($keep);
	if (!$rules) return array();
	$counted = zfsmKeepCounted($snapshots, $tag);
	$kept = zfsmKeepKept(array_reverse($counted), $rules);
	return array_values(array_filter($counted, function($snapshot) use ($kept) { return !isset($kept[$snapshot['name']]) && !$snapshot['held'] && !$snapshot['cloned']; }));
}

// Those of $snapshots a Keep counts: $tag's, every one when it is null.
function zfsmKeepCounted($snapshots, $tag) {
	return array_values(array_filter($snapshots, function($snapshot) use ($tag) { return $tag === null || $snapshot['tag'] === $tag; }));
}

// The names (keys) of $newest, snapshots newest first (by txg), that $rules keep, each with those that do ('' or a ZFSM_KEEP_PERIODS
// letter): any one keeps it. Each period, named by when a snapshot was taken, keeps the first of it met.
function zfsmKeepKept($newest, $rules) {
	$kept = array_fill_keys(array_column(array_slice($newest, 0, $rules[''] ?? 0), 'name'), array(''));
	foreach (array_diff_key($rules, array('' => 0)) as $unit => $count) {
		$periods = array();
		foreach ($newest as $snapshot) {
			$period = date(ZFSM_KEEP_PERIODS[$unit][0], $snapshot['creation']);
			if (isset($periods[$period])) continue;
			if (count($periods) === $count) break;
			$periods[$period] = true;
			$kept[$snapshot['name']][] = $unit;
		}
	}
	return $kept;
}

// Destroys $snapshot where it lives ($target) only while it is still the one read ($guid), and logs it with $why: '' when it is gone,
// else why it stays.
function zfsmKeepDestroy($snapshot, $guid, $why, $target = array('server' => '')) {
	if (!zfsmValidSnapshotName($snapshot)) return 'it is no snapshot';
	$now = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'value', 'guid', $snapshot));
	if (($now['code'] ?? 1) !== 0) return zfsmDatasetMissingSaid($now['output'] ?? '') ? '' : zfsmKeepError($now, 'its guid could not be read');
	if (trim((string)$now['output']) !== $guid) return 'another snapshot has its name now';
	$destroyed = zfsmReplicaTargetZfs($target, array('destroy', $snapshot));
	if (($destroyed['code'] ?? 1) !== 0) return zfsmKeepError($destroyed, 'zfs destroy failed');
	zfsmLog('Removed '.zfsmReplicaTargetWhere($target, $snapshot).' ('.$why.')', LOG_NOTICE);
	return '';
}

// The snapshots of $plan's copy on $target by guid; none for a trusted server's copy, which keeps what that server decides; null when
// they can't be read.
function zfsmKeepCopies($plan, $target) {
	if (!zfsmReplicaTargetKept($target)) return array();
	$listed = zfsmKeepSnapshots($plan['dest'], $target);
	return $listed === null ? null : array_column($listed, null, 'guid');
}

// After a run to $plan's copy on $target landed: Keep (zfsmKeepPruneSource), then Copy Keeps (zfsmKeepCopyPrune), each on its own. ''
// or what stayed and why.
function zfsmKeepPrune($zdataset, $plan, $keep, $tag, $copy_keeps = null, $target = array('server' => '')) {
	return implode('. ', array_filter(array(zfsmKeepPruneSource($zdataset, $plan, $keep, $tag, $copy_keeps === null, $target), zfsmKeepCopyPrune($plan, $copy_keeps, $target)), 'strlen'));
}

// $zdataset's snapshots $tag marks that $keep doesn't keep go; with $twins, a copy's on $target first (by guid: here or on a ZFS host),
// and a source stays while its copy's is held, cloned or fails to go: Keep finds those only through it. '' or what stayed and why.
function zfsmKeepPruneSource($zdataset, $plan, $keep, $tag, $twins, $target) {
	$surplus = zfsmKeepSurplus($zdataset, $keep, $tag);
	if ($surplus === null) return 'Keep could not read the snapshots of '.$zdataset;
	$copies = $surplus && $twins ? zfsmKeepCopies($plan, $target) : array();
	if ($copies === null) return 'Keep could not read the snapshots of '.zfsmReplicaTargetWhere($target, $plan['dest']);
	// Not the one this run sent (the next one sends the changes since), nor one whose twin on the copy is held or cloned.
	$removable = array_filter($surplus, function($snapshot) use ($plan, $copies) {
		$copy = $copies[$snapshot['guid']] ?? null;
		return $snapshot['name'] !== $plan['snapshot'] && ($copy === null || (!$copy['held'] && !$copy['cloned']));
	});
	return zfsmKeepStayed('Keep', zfsmKeepRemove($removable, $copies, zfsmKeepWhy($keep, 'its schedule')), 'run');
}

// Copy Keeps ($copy_keeps; null: none, 0: all) of a copy here or on a ZFS host ($target), as Keep Replicas keeps on a server that
// receives copies but sparing the one this run sent. '' or what stayed and why.
function zfsmKeepCopyPrune($plan, $copy_keeps, $target) {
	// Never a trusted server's copy: a dataset here can have its name.
	if ($copy_keeps === null || !zfsmReplicaTargetKept($target)) return '';
	// The one this run sent stays even below a newer one: the source's next runs send from it.
	return zfsmKeepEvery($plan['dest'], $copy_keeps, 'Keep', zfsmKeepWhy($copy_keeps, 'its schedule').' in the copy', 'run', $plan['dest'].strstr($plan['snapshot'], '@'), $target);
}

// $zdataset's snapshots on $target that $keep doesn't keep go, every one counting, but $spare (a snapshot's name); $who keeps them, and
// $why (zfsmKeepWhy) is in each removal's log line. '' or what stayed and why.
function zfsmKeepEvery($zdataset, $keep, $who, $why, $then, $spare = '', $target = array('server' => '')) {
	$surplus = zfsmKeepSurplus($zdataset, $keep, null, $target);
	if ($surplus === null) return $who.' could not read the snapshots of '.zfsmReplicaTargetWhere($target, $zdataset);
	$removable = array_filter($surplus, function($snapshot) use ($spare) { return $snapshot['name'] !== $spare; });
	return zfsmKeepStayed($who, zfsmKeepRemove($removable, array(), $why), $then);
}

// Destroys the first ZFSM_KEEP_PER_RUN of $removable, each one's twin in $copies (by guid) first: a source stays while its twin
// does. Each that stayed, and why.
function zfsmKeepRemove($removable, $copies, $why) {
	$stayed = array();
	if (count($removable) > ZFSM_KEEP_PER_RUN) zfsmKeepMore(true);
	foreach (array_slice($removable, 0, ZFSM_KEEP_PER_RUN) as $snapshot) {
		$copy = $copies[$snapshot['guid']] ?? null;
		$failed = $copy === null ? '' : zfsmKeepDestroy($copy['name'], $copy['guid'], $why, $copy['on']);
		if ($failed !== '') {
			$stayed[] = zfsmReplicaTargetWhere($copy['on'], $copy['name']).' ('.$failed.')'.ZFSM_KEEP_TWIN.$snapshot['name'];
			continue;
		}
		$failed = zfsmKeepDestroy($snapshot['name'], $snapshot['guid'], $why, $snapshot['on']);
		if ($failed !== '') $stayed[] = zfsmReplicaTargetWhere($snapshot['on'], $snapshot['name']).' ('.$failed.')';
	}
	return $stayed;
}

// The log and notifications keep 500 characters of a line: the first few of $items, and how many more.
function zfsmKeepFirst($items, $join = '; ', $first = 3) {
	return implode($join, array_slice($items, 0, $first)).(count($items) > $first ? $join.'and '.(count($items) - $first).' more' : '');
}

// What $stayed (each a snapshot, or a pool's snapshots, and why) says in a log line or notification, '' when none; the next $then tries again.
function zfsmKeepStayed($who, $stayed, $then) {
	if (!$stayed) return '';
	// A snapshot's name comes before its " (why)"; a pool's snapshots (zfsmScheduleSnapshotKeep) and a copy's with its source are more than one.
	$one = count($stayed) === 1 && strpos((string)strstr($stayed[0], ' (', true), '@') !== false && strpos($stayed[0], ZFSM_KEEP_TWIN) === false;
	return $who.' could not remove '.zfsmKeepFirst($stayed).'. '.($one ? 'It stays' : 'They stay').', and the next '.$then.' tries again';
}

// After a receive into $zdataset here landed: its snapshots $keep doesn't keep (Settings, Keep Replicas; 0 keeps all) go, every
// one counting. A failure is logged and notified on this server; the receive's answer stays as it was.
function zfsmKeepReplica($from, $zdataset, $keep) {
	$kept = zfsmKeepEvery($zdataset, $keep, 'Keep Replicas', zfsmKeepWhy($keep, 'Keep Replicas'), 'receive');
	if ($kept === '') return;
	zfsmLog('Replication from '.$from.' into '.$zdataset.' received: '.$kept, LOG_WARNING);
	zfsnotify('ZFS Replication', 'Replication from '.$from.' into '.$zdataset.' received. '.zfsmNotifyText($kept).'.', '', 'warning');
}

// Before a send: its snapshot and the snapshot it sends the changes since are held for the copy, so nothing removes them before a
// run carries on one that stops (zfsmKeepRelease). One the copy's hold is on already counts. '' or why not. Not a clone's origin, which zfs keeps.
function zfsmKeepHold($plan, $tag) {
	$hold = zfsmKeepHoldTag($tag);
	$failed = array();
	foreach (array($plan['snapshot'], $plan['origin'] === null ? $plan['base'] : null) as $snapshot) {
		if ($snapshot === null || strpos($snapshot, '@') === false) continue;
		$why = zfsmKeepHoldOne($hold, $snapshot);
		if ($why !== '') $failed[] = $snapshot.' ('.$why.')';
	}
	return implode('; ', $failed);
}

// Puts hold $hold on $snapshot: '' when it is on, as it already was if zfs's closing diagnostic says the tag exists; else why not.
function zfsmKeepHoldOne($hold, $snapshot) {
	$held = runProcess('zfs', array('hold', $hold, $snapshot));
	return ($held['code'] ?? 1) === 0 || preg_match('/: tag already exists on this dataset\s*\z/', (string)($held['output'] ?? '')) === 1 ? '' : zfsmCommandError($held, 'zfs hold failed');
}

// The holds on $snapshots (zfs holds -H) as array(snapshot, tag) pairs; a string when they can't be read.
function zfsmKeepHolds($snapshots) {
	$holds = runProcess('zfs', array_merge(array('holds', '-H'), $snapshots));
	if (($holds['code'] ?? 1) !== 0) return zfsmCommandError($holds, 'zfs holds failed');
	$pairs = array();
	foreach (zfsmLines($holds['output']) as $line) {
		$parts = explode("\t", $line, 3);
		if (count($parts) === 3 && in_array($parts[0], $snapshots, true)) $pairs[] = array($parts[0], $parts[1]);
	}
	return $pairs;
}

// After a run to the copy landed, or stopped with nothing to carry on: the copy's holds (zfsmKeepHold) come off every snapshot of
// $zdataset but $stays, or of $only. '' or what its log line and notification say of those that may still have one.
function zfsmKeepRelease($zdataset, $tag, $stays = null, $only = null) {
	$hold = zfsmKeepHoldTag($tag);
	$by = zfsmKeepSnapshotsOf(array($zdataset));
	$held = is_string($by) ? array() : array_column(array_filter($by[$zdataset], function($snapshot) { return $snapshot['held']; }), 'name');
	$holds = is_string($by) ? $by : ($held ? zfsmKeepHolds($held) : array());
	if (is_string($holds)) return 'A hold for this copy may still be on its snapshots, as they or their holds could not be read: '.rtrim($holds, '.').'. They stay until a run that lands takes the hold off';
	$failed = array();
	foreach ($holds as list($snapshot, $on)) {
		if ($on !== $hold || $snapshot === $stays || ($only !== null && $snapshot !== $only)) continue;
		$released = runProcess('zfs', array('release', $hold, $snapshot));
		if (($released['code'] ?? 1) !== 0) $failed[] = $snapshot.' ('.zfsmCommandError($released, 'zfs release failed').')';
	}
	if (!$failed) return '';
	return 'A hold for this copy may still be on '.zfsmKeepFirst($failed).'. '.(count($failed) > 1 ? 'They stay' : 'It stays').' until a run that lands takes the hold off';
}

// A run that stopped: what it carries on from stays held ($held: zfsmKeepHold's answer); with nothing to carry on ($token ''), the
// copy's holds come off, or $only's (zfsmKeepRelease). '' or what its log line and notification add.
function zfsmKeepStopped($zdataset, $tag, $token, $held, $only = null) {
	$unheld = $held === '' ? '' : 'The snapshot it carries on from could not be held: '.$held.'. If Keep or a removal by hand takes it first, this copy cannot carry on';
	$note = $token === '' ? zfsmKeepRelease($zdataset, $tag, null, $only) : $unheld;
	return $note === '' ? '' : ' '.$note.'.';
}

// After a run to $target ends ($code 0: it landed), its Keep ($keep null: a run that is no schedule's) and Copy Keeps, logged and added
// to its notification's $text and $type.
function zfsmKeepAfter($code, $zdataset, $plan, $keep, $tag, $to, $text, $type, $copy_keeps = null, $target = array('server' => '')) {
	$kept = $code !== 0 || $keep === null ? '' : zfsmKeepPrune($zdataset, $plan, $keep, $tag, $copy_keeps, $target);
	if ($kept === '') return array($text, $type);
	zfsmLog('Replication of '.$zdataset.' to '.$to.': '.$kept);
	return array(rtrim($text, '.').'. '.zfsmNotifyText($kept).'.', 'warning');
}
