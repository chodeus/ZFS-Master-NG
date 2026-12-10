<?php
// Take Over's leftovers (include/ZFSMScheduleTakeOver.php): Sanoid's and Syncoid's snapshots of each dataset it marks get the Keep tag of the
// schedule that copies it, else of the snapshot schedules, so that schedule's Keep (ZFSMKeep.php) removes them as they age past its rules once it runs.

// Of $datasets, listed as $rows in $listed (zfsmScheduleCoverRead), each => array(the Keep tag its Sanoid and Syncoid snapshots get, those
// snapshots), and the review's words; why not when the schedules can't be read.
function zfsmTakeOverKeep($listed, $rows, $datasets) {
	$read = zfsmScheduleRead();
	if ($read === null) return 'Where this dataset\'s scheduled copies go could not be read: '.zfsmScheduleUnreadable();
	$theirs = zfsmTakeOverLeftovers($listed, $datasets);
	$by = $owners = array();
	foreach ($datasets as $zdataset) {
		$owners[$zdataset] = zfsmTakeOverKeepOwner($zdataset, $rows[$zdataset], $read['valid'], $listed['name']);
		$by[$zdataset] = array($owners[$zdataset] === null ? ZFSM_KEEP_SNAPSHOTS : zfsmKeepTag($owners[$zdataset]['server'], $owners[$zdataset]['dest']), $theirs[$zdataset]);
	}
	return array($by, zfsmTakeOverKeepSaid(count(array_merge(...array_column($by, 1))), $owners, $rows, $read['valid'], $listed['name']));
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

// The schedule of $jobs whose Keep counts the leftovers of $zdataset, listed as $row, once taken over: the copies job it follows when that
// takes it, else its own repeat into that job's place (zfsmScheduleCopiesOwnRepeat); null for the snapshot schedules. $name: a run's snapshot.
function zfsmTakeOverKeepOwner($zdataset, $row, $jobs, $name) {
	$job = zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder');
	if ($job === null) return null;
	if (zfsmScheduleRepeats($job['every']) && zfsmScheduleTakes($job, $jobs, $zdataset, zfsmTakeOverRow($row), $name)) return $job;
	foreach ($jobs as $other) if (zfsmScheduleCopiesOwnRepeat($job, $other, $zdataset)) return $other;
	return null;
}

// The review's words for $count snapshots whose Keep is each dataset's in $owners (zfsmTakeOverKeepOwner's), those of the snapshot schedules
// last, with those of them no snapshot schedule takes, listed as $rows.
function zfsmTakeOverKeepSaid($count, $owners, $rows, $jobs, $name) {
	$groups = array();
	foreach ($owners as $zdataset => $owner) $groups[$owner === null ? '' : zfsmScheduleWhat($owner)][] = $zdataset;
	$snapshots = $groups[''] ?? array();
	unset($groups['']);
	$said = array_map(function($what, $of) { return $what.' ('.zfsmKeepFirst($of, ', ').')'; }, array_keys($groups), $groups);
	if ($snapshots) $said[] = 'snapshot schedules ('.zfsmKeepFirst($snapshots, ', ').')';
	$untaken = array_values(array_filter($snapshots, function($zdataset) use ($rows, $jobs, $name) {
		$job = zfsmScheduleFollowed($zdataset, $jobs);
		return $job === null || !zfsmScheduleRepeats($job['every']) || !zfsmScheduleTakes($job, $jobs, $zdataset, zfsmTakeOverRow($rows[$zdataset]), $name);
	}));
	$one = $count === 1;
	return 'Their '.$count.' Sanoid '.($one ? 'or Syncoid snapshot joins' : 'and Syncoid snapshots join').' the Keep of the schedule that copies each dataset, else of its snapshot schedule, which removes '
		.($one ? 'it as it ages' : 'them as they age').' past its rules: '.implode('; ', $said).'.'.($untaken ? ' None takes '.zfsmKeepFirst($untaken, ', ').' yet, so '.($one ? 'it stays' : 'they stay').' until one does.' : '');
}

// Tags each dataset's leftovers in $by (zfsmTakeOverKeep's) for its Keep, one zfs set each; '' or why not at the first that fails, the rest not
// tried, though zfs sets that one's other snapshots. Take Over again sets them all.
function zfsmTakeOverKeepSet($by) {
	foreach ($by as $zdataset => list($tag, $snapshots)) {
		$set = runProcess('zfs', array_merge(array('set', ZFSM_KEEP_TAG.'='.$tag), $snapshots));
		if (($set['code'] ?? 1) !== 0) return 'the Sanoid and Syncoid snapshots of '.$zdataset.' could not join Keep: '.zfsmCommandError($set, 'zfs set failed');
	}
	return '';
}
