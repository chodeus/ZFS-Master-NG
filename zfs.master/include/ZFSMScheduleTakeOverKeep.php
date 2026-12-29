<?php
// Take Over's leftovers (include/ZFSMScheduleTakeOver.php): Sanoid's and Syncoid's snapshots of each dataset it marks get the Keep tag of the
// schedule that copies it, else of the snapshot schedules, so that schedule's Keep (ZFSMKeep.php) removes them as they age past its rules once it runs.

// Of $datasets, listed as $rows in $listed (zfsmScheduleCoverRead), each => array(the Keep tag its Sanoid and Syncoid snapshots get, those
// snapshots), and the review's words; why not when the schedules can't be read.
function zfsmTakeOverKeep($listed, $rows, $datasets) {
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	$theirs = zfsmTakeOverLeftovers($listed, $datasets);
	$by = $owners = $runs = array();
	foreach ($datasets as $zdataset) {
		// One taken over before may have none left.
		if (!$theirs[$zdataset]) continue;
		$owner = $owners[$zdataset] = zfsmTakeOverKeepOwner($zdataset, $rows[$zdataset], $read['valid'], $listed['name']);
		$runs[$zdataset] = $owner ?? zfsmTakeOverKeepSnapshots($zdataset, $rows[$zdataset], $read['valid'], $listed['name']);
		$by[$zdataset] = array($owner === null ? ZFSM_KEEP_SNAPSHOTS : zfsmKeepTag($owner['server'], $owner['dest']), $theirs[$zdataset]);
	}
	$synced = array_merge(...array_map('zfsmTakeOverSyncoidNewest', array_values($theirs)));
	return array($by, !$by ? '' : zfsmTakeOverKeepSaid(count(array_merge(...array_column($by, 1))), $owners, $runs, $synced !== array()));
}

// The Sanoid and Syncoid snapshots of each of $datasets in $listed's names (zfsmScheduleTheirs), by dataset.
function zfsmTakeOverLeftovers($listed, $datasets) {
	$own = zfsmScheduleOwnPrefix($listed);
	$of = array_fill_keys($datasets, array());
	foreach (zfsmLines($listed['output'] ?? '') as $line) {
		$zdataset = (string)strstr($line, '@', true);
		if (isset($of[$zdataset]) && zfsmValidSnapshotName($line) && zfsmScheduleTheirs($line, $zdataset, $own)) $of[$zdataset][] = $line;
	}
	return $of;
}

// Of $snapshots (one dataset's, in name order), Syncoid's newest for each copy it makes: the last of those whose names differ only in the
// time that ends them (syncoid_<identifier><host>_<time>); one with no time stands alone.
function zfsmTakeOverSyncoidNewest($snapshots) {
	$newest = array();
	foreach ($snapshots as $snapshot) {
		$name = substr(strrchr($snapshot, '@'), 1);
		if (strncmp($name, 'syncoid_', 8) === 0) $newest[preg_replace('/_[0-9]{4}-[0-9]{2}-[0-9]{2}[_:][0-9]{2}:[0-9]{2}:[0-9]{2}[^_]*$/', '', $name)] = $snapshot;
	}
	return array_values($newest);
}

// The schedule of $jobs whose Keep counts the leftovers of $zdataset, listed as $row, once taken over: the copies job it follows when that
// takes it, else a repeat of it, its own into that job's place first (zfsmScheduleCopiesOwnRepeat); null for the snapshot schedules.
function zfsmTakeOverKeepOwner($zdataset, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	if ($job !== null && zfsmScheduleRepeats($job['every']) && zfsmScheduleTakes($job, $jobs, $zdataset, zfsmTakeOverRow($row), $name)) return $job;
	$repeats = array_values(array_filter($jobs, function($other) use ($zdataset) { return !zfsmScheduleCovers($other) && $other['dataset'] === $zdataset; }));
	foreach ($repeats as $other) if ($job !== null && zfsmScheduleCopiesOwnRepeat($job, $other, $zdataset)) return $other;
	return $repeats[0] ?? null;
}

// The snapshot schedule whose runs take $zdataset, listed as $row, once taken over; null when none does yet. $name: a run's snapshot.
function zfsmTakeOverKeepSnapshots($zdataset, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($zdataset, $jobs);
	return $job !== null && zfsmScheduleRepeats($job['every']) && zfsmScheduleTakes($job, $jobs, $zdataset, zfsmTakeOverRow($row), $name) ? $job : null;
}

// The review's words for $count snapshots whose Keep is each dataset's in $owners (zfsmTakeOverKeepOwner's), those of the snapshot schedules
// last; with those no run takes yet, those whose run keeps all ($runs: the schedule whose runs take each, or null), and $marked's bookmarks.
function zfsmTakeOverKeepSaid($count, $owners, $runs, $marked) {
	$groups = array();
	foreach ($owners as $zdataset => $owner) $groups[$owner === null ? '' : zfsmScheduleWhat($owner)][] = $zdataset;
	$snapshots = $groups[''] ?? array();
	unset($groups['']);
	$said = array_map(function($what, $of) { return $what.' ('.zfsmKeepFirst($of, ', ').')'; }, array_keys($groups), $groups);
	if ($snapshots) $said[] = 'snapshot schedules ('.zfsmKeepFirst($snapshots, ', ').')';
	$untaken = array_keys(array_filter($runs, 'is_null'));
	$all = array_keys(array_filter($runs, function($job) { return $job !== null && !zfsmKeepRules($job['keep'] ?? 0); }));
	$one = $count === 1;
	$stay = $one ? 'it stays' : 'they stay';
	return 'Their '.$count.' Sanoid '.($one ? 'or Syncoid snapshot joins' : 'and Syncoid snapshots join').' the Keep of the schedule that copies each dataset, else of its snapshot schedule, which removes '
		.($one ? 'it as it ages' : 'them as they age').' past its rules: '.implode('; ', $said).'.'.($untaken ? ' None takes '.zfsmKeepFirst($untaken, ', ').' yet, so '.$stay.' until one does.' : '')
		.($all ? ' Snapshots to keep is empty in the schedule of '.(count($all) > 1 ? 'each of ' : '').zfsmKeepFirst($all, ', ').', so '.$stay.' until it is set.' : '')
		.($marked ? ' Syncoid\'s newest syncoid_ snapshot for each copy gets a bookmark first, so a copy on another server that holds it can still take only the changes once it goes.' : '');
}

// Bookmarks Syncoid's newest of each copy in $by (zfsmTakeOverKeep's), then tags each dataset's leftovers for its Keep, one zfs set each; '' or
// why not at the first that fails, the rest not tried (zfs sets that one's other snapshots). Take Over again does them all.
function zfsmTakeOverKeepSet($by) {
	foreach ($by as $zdataset => list(, $snapshots)) {
		$marked = zfsmTakeOverKeepMarks($zdataset, zfsmTakeOverSyncoidNewest($snapshots));
		if ($marked !== '') return $marked;
	}
	foreach ($by as $zdataset => list($tag, $snapshots)) {
		$set = runProcess('zfs', array_merge(array('set', ZFSM_KEEP_TAG.'='.$tag), $snapshots));
		if (($set['code'] ?? 1) !== 0) return 'the Sanoid and Syncoid snapshots of '.$zdataset.' could not join Keep: '.zfsmCommandError($set, 'zfs set failed');
	}
	return '';
}

// Bookmarks each of $snapshots of $zdataset under its own name, as Syncoid's --create-bookmark names its own; '' or why not at the first that
// fails. One there already with the snapshot's guid (a Take Over that stopped later) counts.
function zfsmTakeOverKeepMarks($zdataset, $snapshots) {
	$guids = null;
	foreach ($snapshots as $snapshot) {
		$bookmark = $zdataset.'#'.substr(strrchr($snapshot, '@'), 1);
		$made = runProcess('zfs', array('bookmark', $snapshot, $bookmark));
		if (($made['code'] ?? 1) === 0) continue;
		$guids = $guids ?? array_column(zfsmReplicaMarks($zdataset) ?? array(), 'guid', 'name');
		if (!isset($guids[$snapshot], $guids[$bookmark]) || $guids[$snapshot] !== $guids[$bookmark]) return 'a bookmark of '.$snapshot.' could not be made: '.zfsmCommandError($made, 'zfs bookmark failed');
	}
	return '';
}
