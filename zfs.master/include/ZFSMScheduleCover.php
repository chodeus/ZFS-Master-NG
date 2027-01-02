<?php
// What a schedule covers: the datasets and snapshot names zfs lists (zfsmScheduleCoverRead), and why a run leaves a dataset out, a
// default's Leave Out too. Whether a zfs list read all: zfsmListUnread.

// When Take Over took a dataset over (include/ZFSMScheduleTakeOver.php): a time; mountpoint stays last, as it may hold a tab.
define('ZFSM_TAKE_OVER_MARK', 'zfs.master:takeover');
define('ZFSM_SCHEDULE_COVERED', array('list', '-H', '-o', 'name,readonly,'.ZFSM_TAKE_OVER_MARK.','.ZFSM_PREVIEW_MARK.','.ZFSM_SWITCH_MARK.',mountpoint', '-t', 'filesystem,volume'));
// Names alone, sorted by name: zfs then lists snapshots without reading their properties, fast with thousands of them.
define('ZFSM_SCHEDULE_SNAPSHOTS', array('list', '-H', '-o', 'name', '-s', 'name', '-t', 'snapshot'));
// When the snapshots of datasets taken over were taken, read only for those with Sanoid's or Syncoid's (zfsmScheduleListed).
define('ZFSM_SCHEDULE_SINCE', array('list', '-H', '-p', '-o', 'name,creation', '-t', 'snapshot', '-d', '1'));
// Each read of zfsmScheduleCoverRead for Save, the dialog and a run stops here: a hung pool would hold the request, or the run and its
// lock, for good.
define('ZFSM_SCHEDULE_COUNT_WAIT', 10);
define('ZFSM_SCHEDULE_COVER_WAIT', 30);

// For zfsmScheduleListed: datasets and snapshot names read with $more, when theirs were taken of those taken over, each read's code
// (zfsmListCode) and the datasets it failed for, $cfg's Snapshots Prefix and a new snapshot's name. $read runs as zfsmReadWithin does.
function zfsmScheduleCoverRead($cfg, $wait, $more = array(), $read = 'zfsmReadWithin') {
	$covered = $read($wait, 'zfs', array_merge(ZFSM_SCHEDULE_COVERED, $more));
	$listed = array('code' => zfsmListCode($covered, 'zfsmScheduleCoveredLine')) + $covered + array('prefix' => (string)($cfg['snap_prefix'] ?? ''), 'name' => zfsmNewSnapshotName($cfg, time()));
	// None listed (a hung pool waits its whole limit): no dataset for the names to mark, so no second wait.
	$rows = zfsmScheduleListed($listed)[0];
	if (!$rows) return $listed;
	// Those whose names it can't read mark none: a snapshot schedule still takes them, copies leave them out (zfsmScheduleCopiesNot).
	$names = $read($wait, 'zfs', array_merge(ZFSM_SCHEDULE_SNAPSHOTS, $more));
	$code = zfsmListCode($names, 'zfsmValidSnapshotName');
	$listed = array('code' => $listed['code'] !== 0 ? $listed['code'] : $code, 'output' => $listed['output']."\n".$names['output'], 'names' => $code,
		'names_unread' => zfsmScheduleUnreadOf($names, 'zfsmValidSnapshotName', array_keys($rows))) + $listed;
	$marked = zfsmScheduleListed($listed)[2];
	if (!$marked) return $listed;
	$since = $read($wait, 'zfs', array_merge(ZFSM_SCHEDULE_SINCE, $marked));
	$code = zfsmListCode($since, 'zfsmScheduleSinceLine');
	return array('code' => $listed['code'] !== 0 ? $listed['code'] : $code, 'output' => $listed['output']."\n".$since['output'], 'since' => $code,
		'since_unread' => zfsmScheduleUnreadOf($since, 'zfsmScheduleSinceLine', $marked)) + $listed;
}

// $listed (zfsmScheduleCoverRead) by dataset as array(readonly, mountpoint, theirs: null unread, 'again' after Take Over, 'unread' then, a preview,
// its ZFSM_SWITCH_MARK, whether taken over); lines that don't parse; those taken over with theirs, before that read. Under a Snapshots Prefix that starts as theirs, ours.
function zfsmScheduleListed($listed) {
	$rows = $errors = $automatic = $marks = $newest = $previews = $switches = array();
	$own = zfsmScheduleOwnPrefix($listed);
	foreach (zfsmLines($listed['output'] ?? '') as $line) {
		$parts = explode("\t", $line, 6);
		$of = (string)strstr($parts[0], '@', true);
		if (zfsmScheduleCoveredLine($line)) {
			$rows[$parts[0]] = array($parts[1], $parts[5]);
			$marks[$parts[0]] = $parts[2];
			$previews[$parts[0]] = $parts[3] !== '-';
			$switches[$parts[0]] = $parts[4];
		} elseif (zfsmValidSnapshotName($line)) $automatic[$of] = ($automatic[$of] ?? false) || zfsmScheduleTheirs($line, $of, $own);
		elseif (zfsmScheduleSinceLine($line)) $newest[$of] = max($newest[$of] ?? 0, zfsmScheduleTheirs($parts[0], $of, $own) ? (int)$parts[1] : 0);
		else $errors[] = $line;
	}
	list($rows, $marked) = zfsmScheduleListedTheirs($rows, $marks, $automatic, $newest, $listed);
	foreach ($previews as $zdataset => $preview) $rows[$zdataset][3] = $preview;
	foreach ($switches as $zdataset => $switch) $rows[$zdataset][4] = $switch;
	foreach ($marks as $zdataset => $mark) $rows[$zdataset][5] = ctype_digit($mark);
	// Both reads fail a dataset they can't open: say so once.
	return array($rows, array_values(array_unique($errors)), $marked);
}

// $rows each with whether it has theirs ($automatic; null: names unread), of one taken over whether theirs ($newest) are newer than its
// mark; and those taken over that have theirs, when $listed has no read of when those were taken.
function zfsmScheduleListedTheirs($rows, $marks, $automatic, $newest, $listed) {
	$unread = array_flip($listed['names_unread'] ?? array());
	$marked = array();
	foreach ($rows as $zdataset => $row) {
		// A part listing leaves snapshots out but never adds one: one of theirs listed holds.
		$theirs = $automatic[$zdataset] ?? false;
		$rows[$zdataset][] = $theirs || !isset($unread[$zdataset]) ? $theirs : null;
		if ($rows[$zdataset][2] === true && ctype_digit($marks[$zdataset])) $marked[] = $zdataset;
	}
	// Before the read of when theirs were taken, each counts as unread.
	$unread = array_flip($listed['since_unread'] ?? $marked);
	foreach ($marked as $zdataset) {
		$rows[$zdataset][2] = isset($unread[$zdataset]) ? 'unread' : (($newest[$zdataset] ?? 0) > (int)$marks[$zdataset] ? 'again' : false);
	}
	return array($rows, array_key_exists('since', $listed) ? array() : $marked);
}

// Whether $line is one of ZFSM_SCHEDULE_COVERED's: a dataset and its five properties.
function zfsmScheduleCoveredLine($line) {
	$parts = explode("\t", $line, 6);
	return count($parts) === 6 && zfsmValidDatasetName($parts[0]);
}

// Whether $line is one of ZFSM_SCHEDULE_SINCE's: a snapshot and when it was taken.
function zfsmScheduleSinceLine($line) {
	return zfsmListNumberLine($line, 'zfsmValidSnapshotName');
}

// Whether $line is a zfs list line of a name $valid takes and a number, such as a guid or a count.
function zfsmListNumberLine($line, $valid) {
	$parts = explode("\t", $line);
	return count($parts) === 2 && $valid($parts[0]) && ctype_digit($parts[1]);
}

// The lines of zfs list's $result that $valid refuses: its errors, as zfs goes on past what it can't list and may exit 0
// (cmd/zfs/zfs_iter.c zfs_callback).
function zfsmListErrors($result, $valid) {
	return array_values(array_filter(zfsmLines($result['output'] ?? ''), function($line) use ($valid) { return !$valid($line); }));
}

// Why zfs list's $result failed: ssh's why on a ZFS host (zfsmReplicaAsk), whose answer may end part-way through a line, else its first error
// (zfsmListErrors), else its exit code; '' when it read all.
function zfsmListUnread($result, $valid) {
	if (($result['code'] ?? 1) === 255 && isset($result['error'])) return $result['error'];
	$errors = zfsmListErrors($result, $valid);
	if ($errors) return $errors[0];
	return ($result['code'] ?? 1) === 0 ? '' : zfsmCommandError(array('code' => $result['code'] ?? 1), 'zfs list failed');
}

// zfs list's $result's exit code, 1 when it exited 0 past an error (zfsmListErrors); null when it timed out.
function zfsmListCode($result, $valid) {
	if (($result['code'] ?? null) !== 0) return $result['code'] ?? null;
	return zfsmListErrors($result, $valid) ? 1 : 0;
}

// Of $datasets, those zfs list's $result failed for, by its errors at any exit code (zfsmListErrors): each they name; all when one
// names none (a timeout too), or when it failed with none.
function zfsmScheduleUnreadOf($result, $valid, $datasets) {
	$named = array();
	foreach (zfsmListErrors($result, $valid) as $line) {
		$dataset = zfsmScheduleErrorDataset($line);
		if ($dataset === null) return $datasets;
		$named[] = $dataset;
	}
	if ($named) return array_values(array_intersect($datasets, $named));
	return ($result['code'] ?? 1) === 0 ? array() : $datasets;
}

// The dataset an error line of zfs names, a snapshot's own when it names one; null when it names none.
function zfsmScheduleErrorDataset($line) {
	return preg_match("/'([^'@]+)/", $line, $name) === 1 ? $name[1] : null;
}

// Whether $listed (zfsmScheduleCoverRead) read datasets but not all their snapshots' names: a read that exited 0 past an error did
// not (zfsmListCode), and one that timed out has a null code.
function zfsmScheduleNamesUnread($listed) {
	return array_key_exists('names', $listed) && $listed['names'] !== 0;
}

// '@' and $listed's (zfsmScheduleCoverRead) Snapshots Prefix when it starts as theirs do, for zfsmScheduleTheirs; else ''.
function zfsmScheduleOwnPrefix($listed) {
	$prefix = (string)($listed['prefix'] ?? '');
	return zfsmIsAutomaticSnapshot('@'.$prefix) ? '@'.$prefix : '';
}

// Whether snapshot $line of $of is Sanoid's or Syncoid's: not ours, under a Snapshots Prefix that starts as theirs do ($own).
function zfsmScheduleTheirs($line, $of, $own) {
	return zfsmIsAutomaticSnapshot($line) && ($own === '' || strpos($line, $of.$own) !== 0);
}

// Why runs leave out a dataset listed as $row (zfsmScheduleListed; for one schedule's, zfsmScheduleSendsRow), first reason first, each by its section of the wiki's Warnings page:
// what it is, and what must hold before a run takes it.
function zfsmScheduleSkipReasons($row) {
	// Syncoid sends every snapshot since its last by default (-I): ours would pile up in its copies, where Sanoid removes only its own.
	// Theirs last: Take Over, under their warning, lifts only them (zfsmTakeOverLifts), and a copy that takes no snapshot minds none (zfsmScheduleSendsRow).
	$all = array('snapshot-preview' => array('holds' => ($row[3] ?? false) === true, 'fact' => 'is a snapshot preview', 'until' => 'is no longer a snapshot preview'),
		'switched-away' => array('holds' => ($row[4] ?? '-') === 'away', 'fact' => 'is set aside by a switch to an older snapshot', 'until' => 'is no longer set aside by a switch'),
		'read-only' => array('holds' => $row[0] === 'on', 'fact' => 'is Read Only', 'until' => 'is no longer Read Only'),
		'mounted-legacy' => array('holds' => $row[1] === 'legacy', 'fact' => 'is mounted legacy', 'until' => 'is no longer mounted legacy'),
		'sanoid-or-syncoid-snapshots' => array('holds' => $row[2] === true, 'fact' => 'has Sanoid or Syncoid snapshots', 'until' => 'no longer has Sanoid or Syncoid snapshots (or is taken over)'),
		'sanoid-or-syncoid-snapshots-after-take-over' => array('holds' => $row[2] === 'again', 'fact' => 'has a Sanoid or Syncoid snapshot taken after Take Over', 'until' => 'is taken over again'),
		'snapshots-unread-after-take-over' => array('holds' => $row[2] === 'unread', 'fact' => 'was taken over, but its snapshots could not be read', 'until' => 'can be read again'));
	return array_filter($all, function($reason) { return $reason['holds']; });
}

// The warning for $zdataset, listed as $row (as zfsmScheduleSkipReasons has it), when runs leave it out: what it is, what that does, and its section
// of the wiki's Warnings page; null when one can.
function zfsmScheduleSkippedWarning($zdataset, $row) {
	$why = zfsmScheduleSkipReasons($row);
	if ($why === array()) return null;
	$guide = array_keys($why)[0];
	$theirs = $row[2] && zfsmScheduleSkipReasons(zfsmTakeOverRow($row)) === array();
	return array('fact' => $zdataset.' '.$why[$guide]['fact'], 'impact' => $theirs ? 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot' : 'Scheduled snapshots and copies skip it', 'guide' => $guide);
}

// From a read of $zdataset with the saved settings: 'until', what must hold before a run of $job takes it (every zfsmScheduleSkipReasons), and 'unread',
// what could not be read; '' for none. Read once for each Sends in a request, so a refusal that names it reads the same each time (zfsmScheduleNewClash).
function zfsmScheduleSkippedUntil($job, $zdataset) {
	$sends = $job['sends'] ?? '';
	if (!isset($GLOBALS['zfsm_skipped'][$zdataset][$sends])) {
		$read = zfsmScheduleRepeatRead($zdataset, zfsmSavedConfig(), ZFSM_SCHEDULE_COUNT_WAIT, $job);
		$row = $read['row'];
		$why = $row === null ? array() : zfsmScheduleSkipReasons($row);
		// zfsmScheduleRepeatRead's 'unread' leaves out unread names when a reason holds: once none does, it may still be left to Sanoid or Syncoid.
		$unread = $row !== null && $row[2] === null ? zfsmScheduleNamesUnreadText($zdataset) : (string)$read['unread'];
		$GLOBALS['zfsm_skipped'][$zdataset][$sends] = array('until' => $why === array() ? '' : $zdataset.' '.implode(' and ', array_column($why, 'until')), 'unread' => $unread);
	}
	return $GLOBALS['zfsm_skipped'][$zdataset][$sends];
}

// A zfsmScheduleSkippedWarning as one line; '' for none.
function zfsmScheduleSkippedText($warning) {
	return $warning === null ? '' : $warning['fact'].'. '.$warning['impact'];
}

// Why a run leaves out $zdataset when its snapshot names could not be read (zfsmScheduleListed's null).
function zfsmScheduleNamesUnreadText($zdataset) {
	return 'the snapshots of '.$zdataset.' could not be read, so it may be left to Sanoid or Syncoid';
}

// Why runs leave out $zdataset, listed as $row (as zfsmScheduleSkipReasons has it), as one line; '' when they take it.
function zfsmScheduleSkipped($zdataset, $row) {
	return zfsmScheduleSkippedText(zfsmScheduleSkippedWarning($zdataset, $row));
}

define('ZFSM_LEAVE_OUT_MAX', 100);

// Leave Out as typed: its names split by commas, trimmed, each once, in order.
function zfsmLeaveOutParse($text) {
	return array_values(array_unique(array_filter(array_map('trim', explode(',', (string)$text)), 'strlen')));
}

// Whether $name is a Leave Out name: a dataset name's part, a * at the end making it a prefix.
function zfsmLeaveOutName($name) {
	return is_string($name) && zfsmValidNameComponent(substr($name, -1) === '*' ? substr($name, 0, -1) : $name);
}

// Leave Out: none; on a default (zfsmScheduleValid checks it repeats), a list of 1 to ZFSM_LEAVE_OUT_MAX names; on a dataset's own, a part (ZFSM_SCHEDULE_OUT).
function zfsmScheduleLeaveOutValid($job) {
	if (!array_key_exists('leave_out', $job)) return true;
	$names = $job['leave_out'];
	if (is_string($names)) return in_array($names, ZFSM_SCHEDULE_OUT, true) && zfsmScheduleOwnRepeats($job);
	if ($job['dataset'] !== '' || !is_array($names) || $names === array()) return false;
	return count($names) <= ZFSM_LEAVE_OUT_MAX && array_keys($names) === range(0, count($names) - 1) && !array_filter($names, function($name) { return !zfsmLeaveOutName($name); });
}

// $job with Leave Out $names (zfsmLeaveOutParse's) in place of any it had, saved only when there are some.
function zfsmScheduleLeaveOutSet($job, $names) {
	unset($job['leave_out']);
	return $names ? $job + array('leave_out' => array_values($names)) : $job;
}

// What the user fixes in $job's Leave Out, or Datasets (zfsmScheduleOutPart), as zfsmScheduleWrong says it; '' when nothing.
function zfsmScheduleLeaveOutWrong($job) {
	if (!in_array(zfsmScheduleOutPart($job), array_merge(array(''), ZFSM_SCHEDULE_OUT), true)) return 'Datasets has no such choice now; reload the page and pick again';
	$names = zfsmScheduleOutNames($job);
	if (count($names) > ZFSM_LEAVE_OUT_MAX) return 'under Leave Out, give '.ZFSM_LEAVE_OUT_MAX.' names at most';
	foreach ($names as $name) {
		if (zfsmLeaveOutName($name)) continue;
		return strpos($name, '/') !== false ? 'under Leave Out, give a name without its pool, such as appdata, not '.$name
			: 'under Leave Out, '.$name.' is no dataset name; give names such as appdata or backup_*, split by commas';
	}
	return '';
}

// The name in $job's Leave Out that matches $zdataset's dataset at the top of a pool (as the script's L574), which leaves out it and
// those below; null when none does.
function zfsmScheduleLeaveOutBy($job, $zdataset) {
	$top = explode('/', $zdataset)[1] ?? null;
	return $top === null ? null : zfsmLeaveOutMatch(zfsmScheduleOutNames($job), $top);
}

// The first of $names (Leave Out's) that $what is: its own, or one with a * at the end that starts it; null when none is.
function zfsmLeaveOutMatch($names, $what) {
	foreach ($names as $name) if ($name === $what || (substr($name, -1) === '*' && zfsmStartsWith($what, substr($name, 0, -1)))) return $name;
	return null;
}

// Whether $job takes only datasets below $zdataset: a default, of a pool's own dataset; or one that leaves out its own (zfsmScheduleOutSelf).
function zfsmScheduleRootOut($job, $zdataset) {
	return $job['dataset'] === '' ? strpos($zdataset, '/') === false : zfsmScheduleOutSelf($job, $zdataset);
}

// A refusal's name for what $job makes of $zdataset, then $about and $then: one it takes only those below of (zfsmScheduleRootOut) only holds
// their copies; one $job leaves out now is named for when it no longer does (zfsmScheduleCopyUntil).
function zfsmScheduleCopyText($job, $zdataset, $about, $then) {
	if (zfsmScheduleRootOut($job, $zdataset)) return 'the dataset that holds the copies of the datasets in '.$zdataset.$about.$then;
	return 'the copy of '.$zdataset.$about.zfsmScheduleCopyUntil($job, $zdataset, $then);
}

// $then after when $job makes the copy of $zdataset: once Leave Out and each skip reason that hold now no longer do (zfsmScheduleSkippedUntil), else
// that a run may not now, what was not read in brackets; the clause ends at $then's own , or ;. $then alone when it makes it now and all was read.
function zfsmScheduleCopyUntil($job, $zdataset, $then) {
	$by = zfsmScheduleLeaveOutBy($job, $zdataset);
	$skip = zfsmScheduleSkippedUntil($job, $zdataset);
	$until = implode(' and ', array_filter(array($by === null ? '' : 'Leave Out ('.$by.') no longer leaves it out', $skip['until'])));
	$unread = $skip['unread'] === '' ? '' : ' ('.$skip['unread'].')';
	if ($until.$unread === '') return $then;
	return ($until === '' ? ', which a run may not make now' : ', once '.$until).$unread.(in_array(substr($then, 0, 1), array(',', ';'), true) ? '' : ',').$then;
}

// How many datasets in $listed $job, a default, would take among $jobs (zfsmScheduleCovered) but for its Leave Out: not those it
// leaves out anyway, such as a copy received here.
function zfsmScheduleLeaveOutCount($listed, $job, $jobs) {
	if (!zfsmScheduleOutNames($job)) return 0;
	$count = function($job) use ($listed, $jobs) { return array_sum(array_map('count', zfsmScheduleCovered($listed, $job, $jobs)[0])); };
	return $count(zfsmScheduleLeaveOutSet($job, array())) - $count($job);
}

// A run's words after its count: how many its Leave Out left out; '' for none.
function zfsmScheduleLeaveOutRan($listed, $job, $jobs) {
	$count = zfsmScheduleLeaveOutCount($listed, $job, $jobs);
	return $count > 0 ? ', '.$count.' left out by Leave Out' : '';
}

// Save's words on $job's Leave Out, with $jobs as saved: how many it leaves out of $listed, and the names no dataset matches; '' with
// none set, or when zfs did not read every dataset.
function zfsmScheduleLeaveOutSaid($job, $jobs, $listed) {
	$names = zfsmScheduleOutNames($job);
	if (!$names || ($listed['code'] ?? 1) !== 0) return '';
	$said = 'Leave Out leaves out '.zfsmScheduleLeaveOutCount($listed, $job, $jobs).' dataset(s)';
	$datasets = array_keys(zfsmScheduleListed($listed)[0]);
	$unmatched = array_filter($names, function($name) use ($datasets) {
		foreach ($datasets as $zdataset) if (zfsmScheduleLeaveOutBy(array('leave_out' => array($name)), $zdataset) !== null) return false;
		return true;
	});
	return $said.($unmatched ? '; nothing matches '.implode(', ', $unmatched) : '');
}

// Leave Out as Settings' field shows it, and its list row after "Leaves out".
function zfsmLeaveOutField($job, $key = 'leave_out') {
	return implode(', ', $job[$key] ?? array());
}

// What following $job means when it is a default that leaves out $zdataset as a pool's own dataset or by Leave Out ($below: those below it), $none
// saying what it then has; '' otherwise.
function zfsmScheduleDefaultOutFollowed($job, $zdataset, $none, $below = false) {
	if ($job !== null && !$below && zfsmScheduleRootOut($job, $zdataset)) return zfsmScheduleWhat($job).', which leaves out a pool\'s own dataset: '.$none;
	$by = $job === null ? null : zfsmScheduleLeaveOutBy($job, $zdataset);
	return $by === null ? '' : zfsmScheduleWhat($job).', which leaves '.($below ? 'them' : 'this dataset').' out (Leave Out: '.$by.'): '.$none;
}

// What a followed text adds for those below $zdataset, a pool's own: the names $job's Leave Out has, which can match some of them; '' otherwise.
function zfsmScheduleLeaveOutBelow($job, $zdataset) {
	return strpos($zdataset, '/') === false && zfsmScheduleOutNames($job) ? '. Its Leave Out leaves out '.zfsmLeaveOutField($job) : '';
}

// What renaming $from to $to changes for each default it follows both before ($before) and after ($after), whose Leave Out matches
// only one of the two names.
function zfsmScheduleLeaveOutMoved($before, $after, $from, $to) {
	$said = array();
	foreach ($after as $job) {
		if (!zfsmScheduleOutNames($job)) continue;
		$kind = zfsmScheduleKindOf($job);
		if ((zfsmScheduleFollowed($from, $before, $kind)['id'] ?? null) !== $job['id'] || (zfsmScheduleFollowed($to, $after, $kind)['id'] ?? null) !== $job['id']) continue;
		$was = zfsmScheduleLeaveOutBy($job, $from);
		$now = zfsmScheduleLeaveOutBy($job, $to);
		if (($was === null) === ($now === null)) continue;
		// Not "takes" or "copies": zfsmScheduleSkipped's reasons may still leave it out. The name last: in diagnostics a name runs to the
		// end of its log line unless ZFSM_DIAG_AFTER's words follow it.
		$said[zfsmScheduleWhat($job)] = $now !== null ? 'its Leave Out ('.$now.') matches the new name, so it now leaves out '.$to
			: 'its Leave Out ('.$was.') matched only the old name, so it no longer leaves out '.$to;
	}
	return $said;
}

// Why no run of $job takes $zdataset, listed as $row: it takes only those below (zfsmScheduleRootOut), its Leave Out, zfsmScheduleSkipped's
// reasons (zfsmScheduleSendsRow), and for copies under a dataset zfsmScheduleCopiesNot's; '' when one can.
function zfsmScheduleLeftOut($job, $jobs, $zdataset, $row, $name) {
	if (zfsmScheduleRootOut($job, $zdataset)) return $zdataset.' is left out, as its schedule takes only datasets below it';
	$by = zfsmScheduleLeaveOutBy($job, $zdataset);
	if ($by !== null) return $zdataset.' is left out by Leave Out ('.$by.')';
	$why = zfsmScheduleSkipped($zdataset, zfsmScheduleSendsRow($job, $row));
	return $why === '' && zfsmScheduleCopiesUnder($job) ? zfsmScheduleCopiesNot($job, $jobs, $zdataset, $row, $name) : $why;
}

// Whether a run of $job takes $zdataset, listed as $row: it follows $job in $jobs, and nothing leaves it out (zfsmScheduleLeftOut).
function zfsmScheduleTakes($job, $jobs, $zdataset, $row, $name) {
	return zfsmScheduleLeftOut($job, $jobs, $zdataset, $row, $name) === '' && (zfsmScheduleFollowed($zdataset, $jobs, zfsmScheduleKindOf($job))['id'] ?? null) === $job['id'];
}

// Of $jobs, each that repeats and whose run can take $zdataset ($below: or a dataset below it) with a new snapshot named $name. Read
// without zfs, so as one that nothing skips; with $below, each schedule of a dataset below it, but copies under its own pool (none).
function zfsmScheduleTaking($jobs, $zdataset, $below, $name) {
	return array_filter($jobs, function($job) use ($jobs, $zdataset, $below, $name) {
		if (!zfsmScheduleRepeats($job['every']) || !zfsmSchedulePatterned($job)) return false;
		if ($below && zfsmUnderAny($job['dataset'], array($zdataset))) return !zfsmScheduleCopiesUnder($job) || !zfsmScheduleCopiesInPool($job, $job['dataset']);
		if (!zfsmScheduleCovers($job)) return $job['dataset'] === $zdataset;
		return ($below && zfsmScheduleTakesBelow($job, $jobs, $zdataset)) || zfsmScheduleTakes($job, $jobs, $zdataset, array('off', '', false, false), $name);
	});
}

// Whether $job, one that covers, leaves out $zdataset and all below it: by Leave Out, or as they are in the pool it copies into (zfsmScheduleLeftOut).
function zfsmScheduleOutWhole($job, $zdataset) {
	return zfsmScheduleLeaveOutBy($job, $zdataset) !== null || (zfsmScheduleCopiesUnder($job) && zfsmScheduleCopiesInPool($job, $zdataset));
}

// Whether a run of $job, one that covers, can take a dataset below $zdataset: a new one there follows it, unless zfsmScheduleOutWhole.
function zfsmScheduleTakesBelow($job, $jobs, $zdataset) {
	if (zfsmScheduleOutWhole($job, $zdataset)) return false;
	return (zfsmScheduleFollowed($zdataset, $jobs, zfsmScheduleKindOf($job), true)['id'] ?? null) === $job['id'];
}

// From $listed: by pool, each dataset that follows $job (zfsmScheduleFollowed of its kind in $jobs) and a run can take
// (zfsmScheduleLeftOut); and why some weren't read ('' when all were).
function zfsmScheduleCovered($listed, $job, $jobs) {
	list($rows, $errors) = zfsmScheduleListed($listed);
	$pools = array();
	foreach ($rows as $zdataset => $row) {
		if (zfsmScheduleTakes($job, $jobs, $zdataset, $row, $listed['name'])) $pools[explode('/', $zdataset)[0]][] = $zdataset;
	}
	// zfs lists what it can read, and fails for the rest: a dataset's own minds errors naming none, its datasets or one above.
	if (($listed['code'] ?? 1) === 0) return array($pools, '');
	$mine = array_filter($errors, function($line) use ($job) {
		$name = zfsmScheduleErrorDataset($line);
		return $job['dataset'] === '' || $name === null || zfsmUnderAny($name, array($job['dataset'])) || zfsmUnderAny($job['dataset'], array($name));
	});
	if ($errors && !$mine) return array($pools, '');
	return array($pools, zfsmScheduleUnreadWhy($mine, $listed));
}

// Why $listed failed: its first $errors, else its exit code (the rest of its output is datasets and names).
function zfsmScheduleUnreadWhy($errors, $listed) {
	return $errors ? zfsmKeepFirst($errors) : zfsmCommandError(array('code' => $listed['code'] ?? 1), 'zfs list failed');
}

// Why no run (of $job, when given) takes $zdataset, from $listed: gone, not read, or as zfsmScheduleSkipped says; '' when one can.
function zfsmScheduleSnapshotNot($zdataset, $listed, $job = array()) {
	list($rows, $errors) = zfsmScheduleListed($listed);
	$row = $rows[$zdataset] ?? null;
	if ($row === null) return ($listed['code'] ?? 1) === 0 ? $zdataset.' is gone' : $zdataset.' could not be read: '.zfsmScheduleUnreadWhy($errors, $listed);
	return zfsmScheduleSkipped($zdataset, zfsmScheduleSendsRow($job, $row));
}

// What stops $job, a repeat set in Replicate (none picked yet: any), from taking $zdataset, from a read of it: 'warning' when it is left out (zfsmScheduleSkippedWarning), else
// 'unread', what could not be read; both null when it can, or when it is gone, which the replication says. 'row': its zfsmScheduleSendsRow, or null.
function zfsmScheduleRepeatRead($zdataset, $cfg, $wait, $job = array()) {
	$listed = zfsmScheduleCoverRead($cfg, $wait, array('-d', '1', $zdataset));
	list($rows, $errors) = zfsmScheduleListed($listed);
	$row = $rows[$zdataset] ?? null;
	$gone = ($listed['code'] ?? 1) === 0 || zfsmDatasetMissingSaid(implode("\n", $errors));
	if ($row === null) return array('warning' => null, 'unread' => $gone ? null : zfsmScheduleSnapshotNot($zdataset, $listed), 'row' => null);
	$row = zfsmScheduleSendsRow($job, $row);
	$warning = zfsmScheduleSkippedWarning($zdataset, $row);
	return array('warning' => $warning, 'unread' => $warning === null && $row[2] === null ? zfsmScheduleNamesUnreadText($zdataset) : null, 'row' => $row);
}

// Why Save refuses $job, a repeat set in Replicate, as its runs would skip its dataset or it could not be read; '' when they take it.
function zfsmScheduleRepeatWhy($job, $cfg) {
	$repeat = zfsmScheduleRepeatRead($job['dataset'], $cfg, ZFSM_SCHEDULE_COUNT_WAIT, $job);
	return zfsmScheduleSkippedText($repeat['warning']) ?: (string)$repeat['unread'];
}
