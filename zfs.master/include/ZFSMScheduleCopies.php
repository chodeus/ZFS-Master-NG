<?php
// Copies under a dataset, here, on a ZFS host or in a trusted server's area: dest, a dataset and '/', holds each covered dataset's copy (backup/ and
// cache/appdata: backup/cache/appdata). Dataset '' is Replicate Every Dataset; None is dest '/'. Coverage: zfsmScheduleFollowed.

// For copies and a copy's repeat, a start while the run before still goes is no problem for a day (zfsmScheduleLockedSkip): a first
// run sends in full.
define('ZFSM_SCHEDULE_COPIES_GRACE', 86400);

function zfsmScheduleCopiesUnder($job) {
	return is_string($job['dest'] ?? null) && substr($job['dest'], -1) === '/';
}

// As a snapshot schedule's dataset and Repeat (zfsmScheduleSnapshotValid, which takes no server), with a dataset to copy under, here
// or on a server; None has neither.
function zfsmScheduleCopiesValid($job) {
	$under = substr($job['dest'], 0, -1);
	$server = $job['server'] ?? null;
	if (!zfsmScheduleSnapshotValid(array('server' => '') + $job)) return false;
	return $job['every'] === 'none' ? $under === '' && $server === '' : zfsmScheduleCopiesUnderValid($under, $server) && ($server === '' || zfsmReplicaSenderName($server));
}

// Whether $under names a dataset to copy under: here one in a pool; on $server a path inside its area, whose first part is no pool,
// or one in a pool on a ZFS host, which only the lists tell apart (zfsmScheduleCopiesWrong).
function zfsmScheduleCopiesUnderValid($under, $server) {
	return zfsmValidDatasetName($server === '' ? $under : 'p/'.$under);
}

function zfsmScheduleCopiesDest($job, $zdataset) {
	return $job['dest'].$zdataset;
}

// zfsmScheduleCopiesNamed's dataset, unless ZFS says it doesn't exist; null when none.
function zfsmScheduleCopiesOf($job, $jobs, $zdest, $below = false) {
	$zdataset = zfsmScheduleCopiesNamed($job, $jobs, $zdest, $below);
	return $zdataset === null || zfsmDatasetMissing($zdataset) === true ? null : $zdataset;
}

// The dataset, there or not, whose copy $job, beside $jobs (zfsmScheduleFollowed), may put at $zdest (Leave Out is not asked), with $below the one it
// copies those below of; null when none.
function zfsmScheduleCopiesNamed($job, $jobs, $zdest, $below = false) {
	if (strpos($zdest, $job['dest']) !== 0) return null;
	$zdataset = substr($zdest, strlen($job['dest']));
	if (!zfsmValidDatasetName($zdataset) || zfsmScheduleCopiesInPool($job, $zdataset)) return null;
	return (zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder', $below)['id'] ?? null) === $job['id'] ? $zdataset : null;
}

// Why $job, copies under a dataset, can't be beside $other, a repeat on its server, in $jobs: where their copies first meet (each one's
// own dataset's copy, or a copy's name), they are of two datasets; or zfsmScheduleCopiesInside. '' when neither.
function zfsmScheduleCopiesMeet($job, $other, $jobs) {
	foreach (zfsmScheduleCopiesUnder($other) ? array($other['dest'].$other['dataset'], $job['dest'].$job['dataset']) : array($other['dest']) as $zdest) {
		$mine = zfsmScheduleCopiesOf($job, $jobs, $zdest);
		$theirs = zfsmScheduleCopyAt($other, $jobs, $zdest);
		if ($mine === null || $theirs === null || $mine === $theirs) continue;
		$what = zfsmScheduleCopiesUnder($other) ? zfsmScheduleWhat($other).', ' : '';
		$mine = zfsmScheduleCopyText($job, $mine, '', '; remove that schedule in Settings first, or pick another Copy Under');
		return zfsmScheduleCopyText($other, $theirs, ' ('.$what.zfsmScheduleWhen($other).')', ' has the name this would give '.$mine);
	}
	return zfsmScheduleCopiesMeetBelow($job, $other, $jobs) ?: zfsmScheduleCopiesInside($job, $other, $jobs);
}

// zfsmScheduleCopiesMeet's answer where their copies first meet below a dataset that takes This dataset only, in $jobs. '' when they don't.
function zfsmScheduleCopiesMeetBelow($job, $other, $jobs) {
	if (!zfsmScheduleCopiesUnder($other)) return '';
	foreach ($jobs as $only) {
		if (!zfsmScheduleCopiesUnder($only) || zfsmScheduleOutPart($only) !== 'below') continue;
		foreach (array($job['dest'], $other['dest']) as $dest) {
			$mine = zfsmScheduleCopiesOf($job, $jobs, $dest.$only['dataset'], true);
			$theirs = zfsmScheduleCopiesOf($other, $jobs, $dest.$only['dataset'], true);
			if ($mine !== null && $theirs !== null) return 'copies of datasets below '.$theirs.' ('.zfsmScheduleWhat($other).', '.zfsmScheduleWhen($other).') have the names this would give those of datasets below '.$mine.'; remove that schedule in Settings first, or pick another Copy Under';
		}
	}
	return '';
}

// Why Replicate Every Dataset, $job or $other in $jobs, can't copy under the copy the other makes of a dataset: the dataset there
// that holds the copies of the datasets in a pool could get the name of the copy of a dataset in it. '' when it doesn't.
function zfsmScheduleCopiesInside($job, $other, $jobs) {
	$clash = function($in) { return ', so the dataset there that holds the copies of the datasets in a pool could get the name of the copy of a dataset in '.$in; };
	$in = $job['dataset'] === '' ? zfsmScheduleCopiesOf($other, $jobs, substr($job['dest'], 0, -1), true) : null;
	if ($in !== null) return 'Copy Under '.zfsmScheduleCopiesUnderText($job).' is '.zfsmScheduleCopyText($other, $in, ' ('.zfsmScheduleWhat($other).', '.zfsmScheduleWhen($other).')', $clash($in).'; pick another Copy Under');
	$in = $other['dataset'] === '' ? zfsmScheduleCopiesOf($job, $jobs, substr($other['dest'], 0, -1), true) : null;
	if ($in === null) return '';
	return 'Replicate Every Dataset copies under '.zfsmScheduleCopiesUnderText($other).' ('.zfsmScheduleWhen($other).'), which is the copy this would make of '.$in
		.zfsmScheduleCopyUntil($job, $in, $clash($in).'; change it in Settings first, or pick another Copy Under');
}

// Whether $other (null: none) puts its copies where $job does: under the same Copy Under, on the same server.
function zfsmScheduleCopiesSame($job, $other) {
	return ($other['dest'] ?? null) === $job['dest'] && ($other['server'] ?? null) === $job['server'];
}

// Whether $zdataset is in the pool here $job copies into, which a run of it leaves out (zfsmScheduleCopiesNot).
function zfsmScheduleCopiesInPool($job, $zdataset) {
	return $job['server'] === '' && explode('/', $zdataset)[0] === explode('/', $job['dest'])[0];
}

// Where $job puts its copies, as its texts name it: Copy Under, and the server.
function zfsmScheduleCopiesUnderText($job) {
	return zfsmReplicaTargetWhere(array('server' => $job['server']), substr($job['dest'], 0, -1));
}

// Why $job never copies $zdataset, listed as $row (zfsmScheduleListed), besides zfsmScheduleSkipped's reasons; $name: a new
// snapshot's. '' when it copies it, or those below its own dataset alone (zfsmScheduleOutSelf), whose copies its pool stops too.
function zfsmScheduleCopiesNot($job, $jobs, $zdataset, $row, $name) {
	if (zfsmScheduleCopiesInPool($job, $zdataset)) return $zdataset.' is in pool '.explode('/', $job['dest'])[0].', where its copy would go';
	if (zfsmScheduleOutSelf($job, $zdataset)) return '';
	if (zfsmScheduleSendsRow($job, $row)[2] === null) return zfsmScheduleNamesUnreadText($zdataset);
	$dest = zfsmScheduleCopiesDest($job, $zdataset);
	if (zfsmSchedulePatterned($job) && !zfsmReplicaBookmarkFits($zdataset, zfsmReplicaTargetMark(array('server' => $job['server']), $dest), $name)) return 'the names of '.$zdataset.' and its copy are too long for the bookmark a copy keeps';
	foreach ($jobs as $other) {
		if (zfsmScheduleCopiesOwnRepeat($job, $other, $zdataset)) return $zdataset.' has a schedule of its own for that copy';
	}
	return '';
}

// Whether $other, a repeat set in Replicate, makes the copy of $zdataset that $job, copies under a dataset, would make.
function zfsmScheduleCopiesOwnRepeat($job, $other, $zdataset) {
	return zfsmScheduleCopiesUnder($job) && $other['dataset'] === $zdataset && $other['dest'] === zfsmScheduleCopiesDest($job, $zdataset) && $other['server'] === $job['server'];
}

// The record Save makes of copies under $under, here or on $server: Settings' Replicate Every Dataset ($zdataset ''), or a dataset's
// own; None has neither, nor Copy Keeps ($copy_keeps: zfsmCopyKeepsParse's) or Sends.
function zfsmScheduleCopiesRecord($zdataset, $every, $under, $time, $days, $keep, $copy_keeps = null, $server = '', $sends = '') {
	$job = zfsmScheduleSnapshotRecord($zdataset, $every, $time, $days, $keep);
	$job['dest'] = ($every === 'none' ? '' : $under).'/';
	$job['server'] = $every === 'none' ? '' : $server;
	return zfsmScheduleSendsSet(zfsmScheduleCopyKeepsSet($job, $every === 'none' ? null : $copy_keeps), $every === 'none' ? '' : $sends);
}

// Whether $job's server is a ZFS host, by the lists now (null when in neither, or unread: zfsmScheduleCopiesServerNot says so): a record of
// copies under a dataset looks the same on a trusted server.
function zfsmScheduleCopiesHost($job) {
	if ($job['server'] === '') return false;
	$remote = zfsmReplicaRemoteNamed($job['server']);
	return is_array($remote) ? zfsmReplicaIsHost($remote) : null;
}

// What the user fixes for Save to make $job, copies under a dataset (or $remove it), as zfsmScheduleSnapshotWrong says it.
function zfsmScheduleCopiesWrong($job, $remove) {
	if ($remove || !zfsmScheduleRepeats($job['every'])) return zfsmScheduleSnapshotWrong($job, $remove);
	$under = substr($job['dest'], 0, -1);
	$host = zfsmScheduleCopiesHost($job);
	$where = $job['server'] === '' ? 'on this server' : ($host ? 'on '.$job['server'].' by its full name' : 'to hold them inside the area '.$job['server'].' gives this server');
	if (!($host ? zfsmValidDatasetName($under) : zfsmScheduleCopiesUnderValid($under, $job['server']))) return 'under Copy Under, name a dataset '.$where.', such as backup';
	return zfsmScheduleSnapshotWrong($job, $remove);
}

// What following $job, copies under a dataset, means for $zdataset ($below: for those below it), for the dialog's Default and Datasets, and Save's answer.
function zfsmScheduleCopiesFollowedText($job, $zdataset, $below = false) {
	if ($job === null) return 'Replicate Every Dataset, which is off: no scheduled copies';
	$out = zfsmScheduleDefaultOutFollowed($job, $zdataset, 'no scheduled copies', $below);
	if ($out !== '') return $out;
	$whose = zfsmScheduleWhat($job);
	if ($job['every'] === 'none') return $whose.', None: no scheduled copies';
	if (zfsmScheduleCopiesInPool($job, $zdataset)) return $whose.', which leaves out pool '.explode('/', $zdataset)[0].', where its copies go: no scheduled copies';
	return $whose.', under '.zfsmScheduleCopiesUnderText($job).' '.zfsmScheduleWhen($job).'; it '.zfsmScheduleKeepText($job).zfsmScheduleLeaveOutBelow($job, $zdataset);
}

// Why $job's copies can't go under its Copy Under here, from $listed (zfsmScheduleCoverRead): it is no dataset or a volume, or wasn't
// read; '' when they can, and on another server: a run reads a ZFS host's (zfsmScheduleCopiesUnderThere), and makes a trusted server's.
function zfsmScheduleCopiesUnderNot($job, $listed) {
	if ($job['server'] !== '') return '';
	$under = substr($job['dest'], 0, -1);
	list($rows, $errors) = zfsmScheduleListed($listed);
	if (!isset($rows[$under])) return ($listed['code'] ?? 1) === 0 ? $under.' does not exist on this server' : $under.' could not be read: '.zfsmScheduleUnreadWhy($errors, $listed);
	return $rows[$under][1] === '-' ? $under.' is a volume, which holds no datasets' : '';
}

// Why no run copies $job to its server: one in neither list (servers, ZFS hosts), or a list unread; '' here or for one there.
function zfsmScheduleCopiesServerNot($job) {
	$remote = $job['server'] === '' ? null : zfsmReplicaRemoteNamed($job['server']);
	return is_string($remote) ? $remote : '';
}

// Saves Replicate Every Dataset in place (zfsmScheduleSnapshotPut), copying under $under here or on $server, one in Replicate To
// Other Servers, which is not asked now, with $leave_out (zfsmLeaveOutParse's); 'off' removes it. Nothing is copied now. As
// zfsmScheduleChange answers, and 'said'.
function zfsmScheduleCopiesSave($under, $every, $time, $days, $keep, $cfg, $copy_keeps = null, $server = '', $wait = ZFSM_SCHEDULE_COUNT_WAIT, $leave_out = array(), $sends = '') {
	$remove = $every === 'off';
	$job = zfsmScheduleLeaveOutSet(zfsmScheduleCopiesRecord('', $every, $under, $time, $days, $keep, $copy_keeps, $server, $sends), $remove ? array() : $leave_out);
	$untrusted = $remove ? '' : zfsmScheduleCopiesServerNot($job);
	if ($untrusted !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$untrusted, 'said' => '');
	$wrong = zfsmScheduleCopiesWrong($job, $remove);
	if ($wrong !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$wrong, 'said' => '');
	// One zfsmScheduleCoverRead: Copy Under must be there, and the answer counts what a run copies.
	$listed = $remove ? null : zfsmScheduleCoverRead($cfg, $wait);
	$not = $remove ? '' : zfsmScheduleCopiesUnderNot($job, $listed);
	if ($not !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$not, 'said' => '');
	$after = array();
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$job, $remove, $cfg) { return zfsmScheduleSnapshotPut($all, $job, $remove, $cfg); }, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	return $changed + array('said' => $remove ? 'Replicate Every Dataset is off; the copies it made and their snapshots stay' : zfsmScheduleCopiesSaved($job, $listed, $after, zfsmScheduleSavedNow($changed)));
}

// Save's answer for $job: what a run copies, counted from $listed (zfsmScheduleCoverRead) with the schedules saved, $after; a cron
// line's next run from $now.
function zfsmScheduleCopiesSaved($job, $listed, $after, $now) {
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $after);
	$count = $unread !== '' && !$pools ? 'each dataset' : 'each of '.array_sum(array_map('count', $pools)).' dataset(s)';
	$leave = zfsmScheduleLeaveOutSaid($job, $after, $listed);
	return 'Saved: a copy of '.$count.($job['dataset'] !== '' ? ' ('.zfsmScheduleWhose($job).')' : '').' under '.zfsmScheduleCopiesUnderText($job).' '.zfsmScheduleWhenNext($job, $now).'; it '.zfsmScheduleKeepText($job)
		.($unread !== '' ? '; not every dataset could be read: '.$unread : '').($leave !== '' ? '. '.$leave : '');
}

// Why Save refuses $job, a dataset's own copies under a dataset, from $listed (zfsmScheduleCoverRead) and $jobs: its server
// (zfsmScheduleCopiesServerNot), Copy Under or the dataset not there or not read, or one it leaves out (zfsmScheduleDialogNot, zfsmScheduleCopiesNot); '' when none.
function zfsmScheduleCopiesOwnNot($job, $jobs, $listed) {
	$not = zfsmScheduleCopiesServerNot($job);
	if ($not === '') $not = zfsmScheduleCopiesUnderNot($job, $listed);
	if ($not === '') $not = zfsmScheduleDialogNot($job, $listed);
	return $not !== '' ? $not : zfsmScheduleCopiesNot($job, $jobs, $job['dataset'], zfsmScheduleListed($listed)[0][$job['dataset']], $listed['name']);
}

// The dialog Save's answer for $job, a dataset's own copies under a dataset ($remove: gone), with $jobs as saved; one that runs is
// counted in $listed, a cron line's next run from $now.
function zfsmScheduleCopiesOwnSaid($job, $remove, $jobs, $listed, $now) {
	if ($remove) return 'Saved: the copies of '.$job['dataset'].' follow '.zfsmScheduleCopiesFollowedText(zfsmScheduleFollowed($job['dataset'], $jobs, 'zfsmScheduleCopiesUnder'), $job['dataset']);
	if ($job['every'] === 'none') return 'Saved: no scheduled copies of '.$job['dataset'].' and below, but for datasets with their own and repeats set in Replicate; the copies made stay';
	// Copies as saved aren't checked again (zfsmScheduleDialogSave), so a server removed since is said here.
	$server = zfsmScheduleCopiesServerNot($job);
	$down = $server !== '' ? lcfirst($server) : zfsmScheduleCopiesUnderNot($job, $listed);
	$below = zfsmScheduleOutSaid($job, zfsmScheduleCopiesFollowedText(zfsmScheduleFollowed($job['dataset'], $jobs, 'zfsmScheduleCopiesUnder', true), $job['dataset'], true));
	return zfsmScheduleCopiesSaved($job, $listed, $jobs, $now).($down !== '' ? '; no run copies while '.$down : '').$below;
}

// Cron's run of copies under a dataset: each dataset it covers, parents first, sent to its copy as a copy's schedule sends it
// (zfsmRunReplicate, with its Keep as saved when that copy starts); one notification for the run. 0, or 1 after a problem.
function zfsmScheduleCopiesRun($job, $jobs, $cfg, $now, $notify, $wait = ZFSM_SCHEDULE_WAIT) {
	return zfsmScheduleLockedRun($job, 'ZFS Replication', 'Scheduled copies not made: ', $notify, function() use ($job, $jobs, $cfg, $now, $notify, $wait) {
		zfsmScheduleConvertRun($job, $notify);
		$made = zfsmScheduleCopiesMade($job, $jobs, $cfg, $now, $wait, $notify);
		return zfsmScheduleSnapshotTell($job, $made[0], $made[1], $notify, 'ZFS Replication', $made[2] ?? false, $made[3] ?? null);
	}, ZFSM_SCHEDULE_COPIES_GRACE, $now);
}

// What a run copied, whether it had a problem (null when zfs read every pool and none had a dataset to copy, or it only left out:
// zfsmScheduleTakenBeforeProblem; zfsmUnchangedAll's), whether a run was news (zfsmReplicatePasses), its notification (zfsmScheduleRunNotice).
// Its waits for a dataset's other replications share $wait. $notify: the run's, which one with commands needs.
function zfsmScheduleCopiesMade($job, $jobs, $cfg, $now, $wait, $notify = null) {
	$untaken = zfsmSchedulePatterned($job) ? zfsmNewSnapshotNameWhy(zfsmNewSnapshotName($cfg, $now)) : '';
	if ($untaken !== '') return array('Scheduled copies not made: '.$untaken, true);
	$covered = zfsmUnchangedCovered($job, $jobs, $cfg, $now, ZFSM_SCHEDULE_COVER_WAIT);
	list(, $pools, $unread, $unchanged) = $covered;
	$all = zfsmUnchangedAll($job, $jobs, $cfg, $pools, $unread, $unchanged, 'Scheduled copies'.($job['dataset'] === '' ? '' : ' of '.$job['dataset']).' not made: ');
	if ($all !== null) return $all;
	// Its own connection, for the levels above each copy (zfsmScheduleCopiesPlace); each copy's run opens another.
	$target = zfsmReplicaTargetOpen($job['server']);
	try {
		return zfsmScheduleCopiesMadeOn($target, $job, $jobs, $cfg, $now, $wait, $notify, $covered);
	} finally {
		zfsmReplicaDisconnect($target);
	}
}

// zfsmScheduleCopiesMade with $target open, of what the run covers (zfsmUnchangedCovered).
function zfsmScheduleCopiesMadeOn($target, $job, $jobs, $cfg, $now, $wait, $notify, $covered) {
	$name = zfsmNewSnapshotName($cfg, $now);
	list($listed, $pools, $unread, $unchanged) = $covered;
	$none = zfsmScheduleCopiesNone($job, $listed, $pools, $unread);
	if ($none !== null) return $none;
	$cannot = zfsmReplicaTargetHolders($target) ?: zfsmScheduleCopiesUnderThere($target, $job);
	if ($cannot !== '') return array('Scheduled copies not made: '.$cannot, true);
	$datasets = array_merge(...array_values($pools));
	// By name: a dataset's parents come before it.
	sort($datasets, SORT_STRING);
	$takes = zfsmSchedulePatterned($job);
	$again = $takes ? zfsmScheduleTakenBefore($cfg, $now, $datasets, $listed) : array();
	list($switched, $unsure, $why) = zfsmSwitchHeld($datasets, zfsmScheduleListed($listed)[0]);
	if ($unsure) $unread = ($unread !== '' ? $unread.'; ' : '').'whether each of '.zfsmScheduleNamesSaid($unsure).' is part of a switch to an older snapshot: '.$why;
	$datasets = array_values(array_diff($datasets, $again, $switched, $unsure));
	$long = $takes ? zfsmScheduleCopiesTooLong($target, $job, $datasets, $name) : array();
	$datasets = array_values(array_diff($datasets, $long));
	list($ran, $gone, $waiting, $held, $awaited, $failed, $same) = zfsmScheduleCopiesEach($target, $job, $jobs, $cfg, $datasets, $listed, $name, $wait, $notify);
	if ($same && $unread === '' && !array_diff(array_merge(...array_values($pools)), $same, $gone)) return array('Scheduled copies not made: each copy already holds the newest snapshot of its dataset', 'unchanged');
	list($copied, $wrong, $rolled, $problems, $news, $lines) = zfsmScheduleCopiesTold($ran);
	zfsmUnchangedKeep($job, $jobs, $cfg, $unchanged + zfsmUnchangedDid($pools, $copied, $now, '@'.$name));
	$with = zfsmSwitchWaitsWith($waiting, $switched);
	$waiting = array_values(array_diff($waiting, $with));
	$due = array_diff($datasets, $gone, $with, $same);
	$made = count($copied).' of '.count($due);
	$switched = array_merge($switched, $with);
	sort($switched, SORT_STRING);
	$under = zfsmScheduleCopiesUnderText($job);
	$left = zfsmScheduleLeaveOutRan($listed, $job, $jobs).zfsmScheduleCommandsSaid($failed);
	$reasons = array_merge(array_filter(array(zfsmUnchangedSaid($unchanged), zfsmScheduleSendsSame($same))), zfsmScheduleCopiesReasons($again, $long, $waiting, $awaited, $held, $unread, $switched, $takes));
	$named = array('Not copied' => array_diff($due, $copied, $held), 'Copied, but with a problem' => $wrong, 'Copy rolled back first' => $rolled, 'Skipped' => array_merge($again, $long, $switched));
	$problem = $waiting || $unread !== '' || $problems;
	return array(zfsmScheduleCopiesSaid($under, $made, $left, $reasons, $problems, $news),
		zfsmScheduleTakenBeforeProblem(array_merge($again, $held, $switched), count($copied), $problem || $failed), $news !== array(),
		zfsmScheduleCommandsNotice($failed, $problem, $made.' datasets copied to '.$under.$left, $named, count($held), $unread !== '', $lines, $reasons));
}

// The copies of $datasets, parents first, for zfsmScheduleCopiesMadeOn's list(): each that ran or could not (zfsmScheduleCopiesTold), those no longer
// due, those waiting for their parent's copy, those a check held, the Take Overs waited for, the commands that failed, those with nothing to send (zfsmReplicateNothing).
function zfsmScheduleCopiesEach($target, $job, $jobs, $cfg, $datasets, $listed, $name, $wait, $notify = null) {
	$rows = zfsmScheduleListed($listed)[0];
	list($here, $coming) = zfsmScheduleCopiesKnown($job, $jobs, $listed, $rows);
	$ran = $gone = $waiting = $held = $awaited = $failed = $same = array();
	$taken = null;
	$takes = zfsmScheduleCommandsTaker($job, $name, $notify, $datasets, $taken, $failed);
	$running = '';
	// A copy's check (zfsmArrayHold), before its run and in it: one that held it holds the run's later ones on an array disk too.
	$hold = function($zdataset, $zdest) use ($job, &$running) {
		$check = zfsmArrayHold($zdataset, $zdest, $job['server'], $running);
		$running = $check !== '' ? $check : $running;
		return $check;
	};
	$stopped = function($zdataset, $why) use (&$ran) {
		$said = $zdataset.' and the datasets after it were not copied: '.$why;
		$ran[] = array($zdataset, false, array($said, 'warning', false), $said);
	};
	while (($zdataset = array_shift($datasets)) !== null) {
		$saved = zfsmScheduleCopiesStill($job, $zdataset, $rows[$zdataset], $listed['name']);
		if ($saved === false) {
			$gone[] = $zdataset;
			continue;
		}
		$ends = zfsmScheduleCopiesEnds($job, $saved);
		if ($ends !== '') {
			$stopped($zdataset, $ends);
			break;
		}
		$zdest = zfsmScheduleCopiesDest($job, $zdataset);
		// A held copy sends nothing (zfsmReplicateHeld), so it needs no level above it: no child waits for a parent it held.
		$check = $hold($zdataset, $zdest);
		$place = $check !== '' ? '' : zfsmScheduleCopiesPlace($job['dest'], $zdest, $coming, $here, $cfg, $target, ', so it was not copied');
		if ($place === null) {
			$waiting[] = $zdataset;
			$on = zfsmScheduleCopiesWaitsOn($job['dest'], $zdest, $coming, $here, $target);
			if ($on !== null) $awaited[$on] = true;
		}
		if ($place !== '') {
			if ($place !== null) $ran[] = array($zdataset, false, array($place, 'warning', false), zfsmScheduleCopiesLine($place, $zdataset, $target, $zdest));
			continue;
		}
		list($code, $said) = zfsmScheduleCopiesOne($saved, $zdataset, $zdest, $name, $wait, function() use ($hold, $zdataset, $zdest) { return $hold($zdataset, $zdest); }, $takes);
		if ($said[1] === 'skipped') {
			$held[] = $zdataset;
			continue;
		}
		if ($code === 0) $here[$zdest] = true;
		if ($said[1] === 'unchanged') {
			$same[] = $zdataset;
			continue;
		}
		// Its runs take no snapshot, so no copy of it is coming: a holder takes its place for those below, where one can.
		if ($code !== 0 && ($job['sends'] ?? '') === 'newest' && zfsmKeepSnapshots($zdataset) === array() && zfsmScheduleCopiesHolderFits($zdataset, $target, $zdest)) $coming[$zdest] = false;
		$ran[] = array($zdataset, $code === 0, $said, zfsmScheduleCopiesLine($said[0], $zdataset, $target, $zdest));
	}
	zfsmScheduleCommandsDrop($taken, $name);
	return array($ran, $gone, $waiting, $held, array_keys($awaited), $failed, $same);
}

// Why a run makes no more copies: an array stop, the schedules saved now not read ($saved null: zfsmScheduleCopiesStill), or its server left
// alone since ssh to it failed (none here, as only zfsmReplicaAsk writes one); '' when it goes on.
function zfsmScheduleCopiesEnds($job, $saved) {
	if (zfsmJobStopping()) return ZFSM_JOBS_STOP_WHY;
	return $saved === null ? zfsmScheduleUnreadable() : (string)zfsmReplicaDown($job['server']);
}

// The dataset whose Take Over the copy $zdest waits for: the first level above it not $here, when $coming says so (zfsmScheduleCopiesComing).
function zfsmScheduleCopiesWaitsOn($dest, $zdest, $coming, $here, $target) {
	foreach (zfsmScheduleCopiesLevels($dest, $zdest, $target['server'] !== '') as $level) if (!isset($here[$level])) return is_string($coming[$level] ?? null) ? $coming[$level] : null;
	return null;
}

// What a run knows is there and coming before its first copy: here the datasets listed and the copies due (zfsmScheduleCopiesComing);
// on another server neither, as zfsmScheduleCopiesPlace asks each level there and waits on one only while it is due.
function zfsmScheduleCopiesKnown($job, $jobs, $listed, $rows) {
	if ($job['server'] !== '') return array(array(), array());
	return array(array_fill_keys(array_keys($rows), true), zfsmScheduleCopiesComing($job, $jobs, $listed));
}

// The datasets whose bookmark (zfsmReplicaBookmarkFits) has no room once the copy's name holds a server's area, which
// zfsmScheduleCopiesNot can't know: a run leaves them out and says so.
function zfsmScheduleCopiesTooLong($target, $job, $datasets, $name) {
	return array_values(array_filter($datasets, function($zdataset) use ($target, $job, $name) {
		return !zfsmReplicaBookmarkFits($zdataset, zfsmReplicaTargetMark($target, zfsmReplicaTargetName($target, zfsmScheduleCopiesDest($job, $zdataset))), $name);
	}));
}

// Why $job has no Copy Under on $target, a ZFS host, where it must be, as here (zfsmScheduleCopiesUnderNot); '' when it is, and elsewhere.
function zfsmScheduleCopiesUnderThere($target, $job) {
	if (!zfsmReplicaTargetIsHost($target)) return '';
	$under = substr($job['dest'], 0, -1);
	$where = zfsmReplicaTargetWhere($target, $under);
	list($there, $why) = zfsmReplicaTargetFilesystem($target, $under);
	if ($there === null) return 'whether '.$where.' is there could not be read: '.$why;
	return $there ? '' : $where.' does not exist, or is a volume: make it there first';
}

// What a run says when it copies none, as zfsmScheduleCopiesMade answers; null when it can copy.
function zfsmScheduleCopiesNone($job, $listed, $pools, $unread) {
	$what = zfsmScheduleNamesUnread($listed) ? 'the snapshot names' : 'the datasets';
	if (!$pools) return array('Scheduled copies not made: '.($unread !== '' ? $what.' could not be read: '.$unread : 'no pool has a dataset it copies'), $unread !== '' ? true : null);
	$not = zfsmScheduleCopiesUnderNot($job, $listed);
	return $not !== '' ? array('Scheduled copies not made: '.$not, true) : null;
}

// $job as saved now, while it still has $job's run take $zdataset where it copied (zfsmScheduleTakes), as a run takes hours; else
// false, and null when the schedules can't be read. One set to None copies under none.
function zfsmScheduleCopiesStill($job, $zdataset, $row, $name) {
	$read = zfsmScheduleRead();
	if ($read === null) return null;
	$now = $read['valid'][$job['id']] ?? null;
	return zfsmScheduleCopiesSame($job, $now) && zfsmScheduleTakes($now, $read['valid'], $zdataset, $row, $name) ? $now : false;
}

// Where a copy is due here: each a schedule of copies under $job's dest makes, $job or another, or will once taken over (zfsmTakeOverAwaited:
// the dataset, else true), and each a copy's own schedule makes; a holder there would refuse it.
function zfsmScheduleCopiesComing($job, $jobs, $listed) {
	$coming = array();
	foreach (zfsmScheduleListed($listed)[0] as $zdataset => $row) {
		$by = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
		if (!zfsmScheduleCopiesSame($job, $by)) continue;
		if (zfsmTakeOverAwaited($zdataset, $row, $by)) $coming[zfsmScheduleCopiesDest($by, $zdataset)] = $zdataset;
		elseif (zfsmScheduleLeftOut($by, $jobs, $zdataset, $row, $listed['name']) === '') $coming[zfsmScheduleCopiesDest($by, $zdataset)] = true;
	}
	foreach (zfsmScheduleCopiesRepeatsTo($jobs) as $zdest => $from) $coming[$zdest] = $coming[$zdest] ?? true;
	return $coming;
}

// The datasets each repeat set in Replicate copies here or on $server, by the copy it makes.
function zfsmScheduleCopiesRepeatsTo($jobs, $server = '') {
	$to = array();
	foreach ($jobs as $job) if (!zfsmScheduleCovers($job) && $job['server'] === $server) $to[$job['dest']][] = $job['dataset'];
	return $to;
}

// One dataset's copy (zfsmRunReplicate): array(its code, array(its text, type, whether it rolled the copy back: zfsmReplicatePasses' news)); an error ends only this one.
// $wait: what the run has left to wait, less what this one waits. $hold(): its check after its snapshot (zfsmScheduleCopiesEach); null asks the array.
// $takes: zfsmRunReplicate's 'takes'.
function zfsmScheduleCopiesOne($job, $zdataset, $zdest, $name, &$wait, $hold = null, $takes = null) {
	$said = array('', 'normal', false);
	$tell = function($title, $text, $type, $news = false) use (&$said) { $said = array(rtrim($text, '.'), $type, $news); };
	$waited = function($seconds) use (&$wait) { $wait = max(0, $wait - $seconds); };
	$take = zfsmSchedulePatterned($job);
	try {
		$code = zfsmRunReplicate($zdataset, $take ? $name : '', $zdest, null, $take, $job['server'], array('notify' => $tell, 'wait' => $wait, 'waited' => $waited,
			'tag' => zfsmKeepTag($job['server'], $job['dest']), 'remake' => true, 'under' => true, 'copy_keeps' => zfsmScheduleSendsKeeps($job), 'hold' => $hold, 'takes' => $takes), $job['keep'],
			array('sends' => $job['sends'] ?? ''));
	} catch (Throwable $error) {
		$failed = 'Replication of '.$zdataset.' to '.zfsmReplicaTargetWhere(array('server' => $job['server']), $zdest).' failed: '.zfsmOneLine($error->getMessage());
		zfsmLog($failed);
		return array(1, array($failed, 'warning', false));
	}
	return array($code, $said);
}
