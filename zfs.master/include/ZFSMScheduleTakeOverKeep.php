<?php
// Take Over's leftovers (include/ZFSMScheduleTakeOver.php): Sanoid's and Syncoid's snapshots of each dataset it marks get the Keep tag of the
// copy schedule that takes snapshots of it, else of the snapshot schedules, so that schedule's Keep (ZFSMKeep.php) removes them as they age past its rules once it runs.

// Of $datasets, listed as $rows in $listed (zfsmScheduleCoverRead), each => array(the Keep tag its Sanoid and Syncoid snapshots get, those
// snapshots, those of them to bookmark: $held's (zfsmTakeOverHeld) and Syncoid's newest, whether that Keep has rules), and the review's words; why not when the schedules can't be read.
function zfsmTakeOverKeep($listed, $rows, $datasets, $held) {
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	$theirs = zfsmTakeOverLeftovers($listed, $datasets);
	$by = $owners = $runs = $marks = array();
	foreach ($datasets as $zdataset) {
		// One taken over before may have none left.
		if (!$theirs[$zdataset]) continue;
		$owner = $owners[$zdataset] = zfsmTakeOverKeepOwner($zdataset, $rows[$zdataset], $read['valid'], $listed['name']);
		$runs[$zdataset] = $owner ?? zfsmTakeOverKeepSnapshots($zdataset, $rows[$zdataset], $read['valid'], $listed['name']);
		$marks[$zdataset] = array_values(array_unique(array_merge(array_intersect($held[$zdataset] ?? array(), $theirs[$zdataset]), zfsmTakeOverSyncoidNewest($theirs[$zdataset]))));
		$by[$zdataset] = array(zfsmTakeOverKeepTag($owner), $theirs[$zdataset], $marks[$zdataset], (bool)zfsmKeepRules($runs[$zdataset]['keep'] ?? 0));
	}
	return array($by, !$by ? '' : zfsmTakeOverKeepSaid(count(array_merge(...array_column($by, 1))), $owners, $runs, array_filter($marks) !== array()));
}

// The Keep tag of $owner (zfsmTakeOverKeepOwner's).
function zfsmTakeOverKeepTag($owner) {
	return $owner === null ? ZFSM_KEEP_SNAPSHOTS : zfsmKeepTag($owner['server'], $owner['dest']);
}

// Whether a snapshot in $by (zfsmTakeOverKeep's) has another tag than it gets, whose Keep has rules, as after a Take Over before Replication was set; why
// not when they can't be read.
function zfsmTakeOverKeepElsewhere($by) {
	$by = array_filter($by, function($of) { return $of[3]; });
	$unread = 'Which schedule removes the Sanoid and Syncoid snapshots now could not be read';
	$read = !$by ? array() : zfsmTakeOverRead(function() use ($by, $unread) {
		$read = zfsmKeepSnapshotsOf(array_keys($by));
		return is_string($read) ? $unread.': '.$read : $read;
	}, $unread);
	if (is_string($read)) return $read;
	foreach ($by as $zdataset => list($tag, $snapshots)) {
		$tags = array_column($read[$zdataset], 'tag', 'name');
		foreach ($snapshots as $snapshot) if (($tags[$snapshot] ?? $tag) !== $tag) return true;
	}
	return false;
}

// The Keep tag Take Over again gives the leftovers of $zdataset, listed as $row, when a schedule of $jobs that copies it has Keep rules; else null.
function zfsmTakeOverKeepCounts($zdataset, $row, $jobs, $name) {
	$owner = zfsmTakeOverTaken($zdataset, $row) ? zfsmTakeOverKeepOwner($zdataset, $row, $jobs, $name) : null;
	return $owner !== null && zfsmKeepRules($owner['keep'] ?? 0) ? zfsmTakeOverKeepTag($owner) : null;
}

// Whether Take Over again gives leftovers of $zdataset, or of one below it taken over too, another Keep as $listed lists them; true when that can't be read, as
// a press then says why.
function zfsmTakeOverKeepWaits($zdataset, $listed) {
	$rows = zfsmScheduleListed($listed)[0];
	$taken = array_filter(array_keys($rows), function($name) use ($zdataset, $rows) { return zfsmUnderAny($name, array($zdataset)) && zfsmTakeOverTaken($name, $rows[$name]); });
	$keep = zfsmTakeOverKeep($listed, $rows, $taken, array());
	return is_string($keep) || zfsmTakeOverKeepElsewhere($keep[0]) !== false;
}

// The newest snapshot each of $copies (copy => source; $seen: zfsmTakeOverSeen's of both) shares with its source, as the source names it, by source.
function zfsmTakeOverHeld($copies, $seen) {
	$held = array();
	foreach ($copies as $copy => $source) {
		$name = zfsmTakeOverNewestIn($seen[$source], $seen[$copy]['bases']);
		if ($name !== null) $held[$source][] = $source.'@'.$name;
	}
	return $held;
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

// The schedules of $jobs that copy $zdataset, listed as $row, once taken over: the copies job it follows when that takes it, then the repeats
// of it, its own into that job's place first (zfsmScheduleCopiesOwnRepeat).
function zfsmTakeOverCopiers($zdataset, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	$takes = $job !== null && zfsmScheduleRepeats($job['every']) && zfsmScheduleTakes($job, $jobs, $zdataset, zfsmTakeOverRow($row), $name);
	$repeats = array_filter($jobs, function($other) use ($zdataset) { return !zfsmScheduleCovers($other) && $other['dataset'] === $zdataset; });
	$own = array_filter($repeats, function($other) use ($job, $zdataset) { return $job !== null && zfsmScheduleCopiesOwnRepeat($job, $other, $zdataset); });
	return array_values(($takes ? array($job['id'] => $job) : array()) + $own + $repeats);
}

// The first zfsmTakeOverCopiers whose Keep counts the leftovers: not one that takes no snapshots, as it has none; null for the snapshot schedules.
function zfsmTakeOverKeepOwner($zdataset, $row, $jobs, $name) {
	return array_values(array_filter(zfsmTakeOverCopiers($zdataset, $row, $jobs, $name), 'zfsmSchedulePatterned'))[0] ?? null;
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
	return 'Their '.$count.' Sanoid '.($one ? 'or Syncoid snapshot joins' : 'and Syncoid snapshots join').' the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes '
		.($one ? 'it as it ages' : 'them as they age').' past its rules: '.implode('; ', $said).'.'.($untaken ? ' No snapshot schedule takes '.zfsmKeepFirst($untaken, ', ').' yet, so '.$stay.' until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.' : '')
		.($all ? ' '.implode(' or ', array_unique(array_map(function($zdataset) use ($runs) { return zfsmScheduleKeepName($runs[$zdataset]); }, $all))).' is empty in the schedule of '.(count($all) > 1 ? 'each of ' : '').zfsmKeepFirst($all, ', ').', so '.$stay.' until it is set.' : '')
		.($marked ? ' The newest of them on each copy here, and Syncoid\'s newest syncoid_ snapshot for each copy it made, get a bookmark first, so that copy can still take only the changes once they go.' : '');
}

// Bookmarks those $by (zfsmTakeOverKeep's) says to, then tags each dataset's leftovers for its Keep, one zfs set each; '' or
// why not at the first that fails, the rest not tried (zfs sets that one's other snapshots). Take Over again does them all.
function zfsmTakeOverKeepSet($by) {
	foreach ($by as $zdataset => list(, , $marks)) {
		$marked = zfsmTakeOverKeepMarks($zdataset, $marks);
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
