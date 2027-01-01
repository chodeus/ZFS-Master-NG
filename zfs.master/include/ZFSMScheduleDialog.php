<?php
// The Schedules dialog (Main's Actions, Schedules, and Edit in Settings' list): a dataset's own snapshot schedule (ZFSMScheduleSnapshot.php) and its own copies
// under a dataset (ZFSMScheduleCopies.php), here or on a trusted server, each Default (what it follows), None or a repeat, saved in one change;
// and its folder copies (ZFSMScheduleFolders.php), each saved on its own.

// $job's Repeat, time, days and day of the month as zfsmRepeatHtml shows them ('default' with none), and Keep as zfsmKeepRowsHtml does.
function zfsmScheduleDialogFields($job) {
	$job = $job ?: array('every' => 'default', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
	$job = zfsmScheduleMonthly($job) + $job;
	$time = $job['every'] === 'cron' ? $job['cron'] : (in_array($job['every'], array('days', 'monthly'), true) ? sprintf('%02d:%02d', $job['hour'], $job['minute']) : '00:00');
	return array('every' => $job['every'], 'time' => $time, 'days' => $job['days'], 'date' => $job['date'] ?? 1, 'keep' => zfsmKeepField($job['keep']));
}

// What a part of the dialog starts from, so picking a Repeat starts there: what Default follows, or $zdataset's own schedule $job when that runs or the
// one followed doesn't run or leaves it and those below out.
function zfsmScheduleDialogFrom($job, $followed, $zdataset) {
	return zfsmScheduleRepeats($job['every'] ?? '') || !zfsmScheduleRepeats($followed['every'] ?? '') || zfsmScheduleOutWhole($followed, $zdataset) ? $job : $followed;
}

// zfsmScheduleDialogFields of $from (zfsmScheduleDialogFrom), with $job's own Repeat, and whether $from is what Default follows.
function zfsmScheduleDialogStart($job, $from) {
	return array('every' => zfsmScheduleDialogFields($job)['every'], 'filled' => $from !== $job) + zfsmScheduleDialogFields($from);
}

// What a copies part shows past Repeat's fields and Keep: Copy Keeps and Sends of $from (null: none), Copy Under and Server of $where.
function zfsmScheduleDialogCopyFields($from, $where) {
	return array('copy_keeps' => zfsmCopyKeepsField($from['copy_keeps'] ?? null), 'sends' => $from['sends'] ?? '', 'under' => substr($where['dest'], 0, -1), 'server' => $where['server']);
}

// Each field of $job, a dataset's own snapshots or copies, as its part of the dialog shows them.
function zfsmScheduleDialogOwn($job) {
	return zfsmScheduleDialogFields($job) + array('datasets' => zfsmScheduleOutPart($job)) + (zfsmScheduleCopiesUnder($job) ? zfsmScheduleDialogCopyFields($job, $job) : array());
}

// What Copy from offers, by name: each dataset but $zdataset with a part of its own that repeats, and each part's fields; null for one it has on Default, or whose
// server is not listed (copies_not says why).
function zfsmScheduleDialogOthers($zdataset, $jobs) {
	$names = array_diff(array_unique(array_column($jobs, 'dataset')), array('', $zdataset));
	sort($names, SORT_STRING);
	$others = array_map(function($name) use ($jobs) {
		$snapshots = zfsmScheduleOwn($jobs, $name);
		$copies = zfsmScheduleOwn($jobs, $name, 'zfsmScheduleCopiesUnder');
		$not = $copies ? zfsmScheduleCopiesServerNot(reset($copies)) : '';
		return array('dataset' => $name, 'schedules' => $snapshots ? zfsmScheduleDialogOwn(reset($snapshots)) : null, 'copies' => $copies && $not === '' ? zfsmScheduleDialogOwn(reset($copies)) : null, 'copies_not' => $not);
	}, $names);
	return array_values(array_filter($others, function($other) {
		// Its own is None or a repeat, here as shown: monthly is none of zfsmScheduleRepeats'.
		return ($other['schedules']['every'] ?? 'none') !== 'none' || ($other['copies']['every'] ?? 'none') !== 'none';
	}));
}

// The dialog's start: $zdataset's own snapshot schedule with its note, both parts' commands and Convert New Folders, what Default follows, Datasets with what those below
// follow past it, its warning or why no run takes it ('' when one can), whether Take Over lifts the warning or is offered again, its copies, its folder copies and what Copy from offers.
function zfsmScheduleDialogPreview($zdataset, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	if (!zfsmValidDatasetName($zdataset)) return zfsmFailure('request', 'Invalid dataset name');
	$read = zfsmScheduleRead();
	if ($read === null) return zfsmFailure($zdataset, zfsmScheduleUnreadable());
	$own = zfsmScheduleOwn($read['valid'], $zdataset);
	$job = reset($own) ?: null;
	$copies = zfsmScheduleOwn($read['valid'], $zdataset, 'zfsmScheduleCopiesUnder');
	$followed = zfsmScheduleFollowed($zdataset, array_diff_key($read['valid'], $own));
	$listed = zfsmScheduleCoverRead($cfg, $wait, array('-d', '1', $zdataset));
	$row = zfsmScheduleListed($listed)[0][$zdataset] ?? null;
	// Both parts have the same: a part that doesn't repeat has none.
	$commands = zfsmScheduleCommandsOf($job ?? array()) ?: zfsmScheduleCommandsOf(reset($copies) ?: array());
	$convert = zfsmScheduleConvertSaved($zdataset, $read['valid']);
	return zfsmScheduleDialogStart($job, zfsmScheduleDialogFrom($job, $followed, $zdataset)) + array('note' => $job['note'] ?? '', 'before' => $commands['before'] ?? '', 'after' => $commands['after'] ?? '', 'convert' => $convert !== null, 'convert_vms' => isset($convert['convert_vms']), 'convert_out' => zfsmLeaveOutField($convert ?? array(), 'convert_out'), 'inherited' => zfsmScheduleFollowedText($followed, $zdataset),
		'datasets' => zfsmScheduleOutPart($job), 'below' => zfsmScheduleFollowedText($followed, $zdataset, true),
		'warning' => $row === null ? null : zfsmScheduleSkippedWarning($zdataset, $row), 'skipped' => $row === null ? zfsmScheduleSnapshotNot($zdataset, $listed) : '',
		'take_over' => $row !== null && zfsmTakeOverLifts($zdataset, $row), 'take_over_again' => $row !== null && zfsmTakeOverOffered($zdataset, $row, $read['valid'], $listed['name']),
		'copies' => zfsmScheduleDialogCopies($zdataset, $read['valid'], $listed), 'folders' => zfsmScheduleDialogFolders($zdataset, $read['valid'], $row, $cfg, $wait), 'others' => zfsmScheduleDialogOthers($zdataset, $read['valid']));
}

// The dialog's Replication: $zdataset's own copies, their Copy Keeps, Sends, Copy Under and Server (its own, else what Default follows), the servers
// then the ZFS hosts (zfsmReplicaServerLists), what Default follows, and why what runs leaves it out past Snapshots' reasons, its server too.
function zfsmScheduleDialogCopies($zdataset, $jobs, $listed) {
	$own = zfsmScheduleOwn($jobs, $zdataset, 'zfsmScheduleCopiesUnder');
	$job = reset($own) ?: null;
	$followed = zfsmScheduleFollowed($zdataset, array_diff_key($jobs, $own), 'zfsmScheduleCopiesUnder');
	// A None record's dest and server are '/' and '' too.
	$where = ($job !== null && $job['every'] !== 'none' ? $job : $followed) ?? array('dest' => '/', 'server' => '');
	$runs = $job ?? $followed;
	$row = zfsmScheduleListed($listed)[0][$zdataset] ?? null;
	$skipped = $runs !== null && $runs['every'] !== 'none' && $row !== null ? (zfsmScheduleCopiesServerNot($runs) ?: zfsmScheduleCopiesNot($runs, $jobs, $zdataset, $row, $listed['name'])) : '';
	$lists = zfsmReplicaServerLists($where['server']);
	$from = zfsmScheduleDialogFrom($job, $followed, $zdataset);
	return zfsmScheduleDialogStart($job, $from) + zfsmScheduleDialogCopyFields($from, $where) + array('servers' => $lists['servers'], 'hosts' => $lists['hosts'], 'inherited' => zfsmScheduleCopiesFollowedText($followed, $zdataset),
		'datasets' => zfsmScheduleOutPart($job), 'below' => zfsmScheduleCopiesFollowedText($followed, $zdataset, true), 'skipped' => $skipped) + $lists;
}

// The dialog's Folder Copies by folder: $zdataset's own that repeat (id, Repeat's fields), and those from above (zfsmScheduleDialogFolderAbove);
// each with its text and why its runs copy nothing of it now (zfsmFolderNotTaken; $row: zfsmScheduleListed's). And the hosts a copy can go to.
function zfsmScheduleDialogFolders($zdataset, $jobs, $row, $cfg, $wait) {
	$own = array();
	$folders = array();
	// This server's first: no path starts with a line break.
	foreach (array_filter($jobs, 'zfsmScheduleFolders') as $job) $folders[$job['server']."\n".$job['dest']] = $job;
	ksort($folders, SORT_STRING);
	$mounts = $folders ? zfsmFolderMounts() : null;
	foreach (zfsmScheduleOwn($jobs, $zdataset, 'zfsmScheduleFolders') as $job) {
		if ($job['every'] === 'none') continue;
		list($what, $keeps) = zfsmFolderKindWords($job);
		$own[$job['server']."\n".$job['dest']] = zfsmScheduleDialogFields($job) + array('id' => $job['id'], 'folder' => $job['dest'], 'server' => $job['server'], 'copy' => $job['folder'],
			'text' => 'Its own: '.$what.' in '.zfsmFolderTopSaid($job).' '.zfsmScheduleWhen($job).$keeps, 'skipped' => zfsmFolderNotTaken($job, $jobs, $zdataset, $row, $mounts, $cfg, $wait));
	}
	ksort($own, SORT_STRING);
	$above = array_map(function($in) use ($zdataset, $jobs, $row, $mounts, $cfg, $wait) { return zfsmScheduleDialogFolderAbove($zdataset, $in, $jobs, $row, $mounts, $cfg, $wait); }, $folders);
	return array('own' => array_values($own), 'above' => array_values(array_filter($above))) + zfsmReplicaServerLists('', array('hosts'));
}

// The line of the folder copy from above into the folder of $in, a record, that takes $zdataset, or that it is left out of: by its own None (left_out: that one's id, for
// Put Back), which stays when none copies there any more, or in Settings, which no button here changes; null for neither.
function zfsmScheduleDialogFolderAbove($zdataset, $in, $jobs, $row, $mounts, $cfg, $wait) {
	$into = zfsmFolderInto($in['dest'], $in['server']);
	$dest = $in['dest'].zfsmReplicaTargetOn($in);
	$near = zfsmScheduleFollowed($zdataset, $jobs, $into);
	$out = ($near['dataset'] ?? null) === $zdataset && $near['every'] === 'none';
	$line = function($text, $skipped = '', $settings = false) use ($in, $near, $out) {
		return array('folder' => $in['dest'], 'server' => $in['server'], 'left_out' => $out ? $near['id'] : '', 'settings' => $settings, 'text' => $text, 'skipped' => $skipped);
	};
	// What it follows there but for its own None, and why that copies none of it.
	$others = array_diff_key($jobs, $out ? array($near['id'] => 0) : array());
	$from = zfsmScheduleFollowed($zdataset, $others, $into);
	if ($from === null || $from['dataset'] === $zdataset || !zfsmScheduleRepeats($from['every'])) return $out ? $line('Left out of folder copies into '.$dest.', but none would copy it there now') : null;
	$set = $out ? '' : zfsmScheduleDefaultOutFollowed($from, $zdataset, 'not copied into '.$dest);
	if ($set !== '') return $line($set, '', true);
	$by = $from['dataset'] === '' ? zfsmScheduleWhat($from) : 'the folder copy of '.$from['dataset'];
	return $line($out ? 'Left out of '.$by.' into '.$dest : 'Copied into '.zfsmFolderInWords($from, $zdataset).' '.zfsmScheduleWhen($from).', by '.$by, zfsmFolderNotTaken($from, $others, $zdataset, $row, $mounts, $cfg, $wait));
}

// Saves $zdataset's own snapshots ($snapshots: every, time, days, keep, datasets, note; before, after, and zfsmScheduleConvertPosted's, for both) and copies
// ($copies: those but note, copy_keeps, under, server, sends; datasets: zfsmScheduleOutSet's) in one change, 'default' removing either; nothing runs now. As zfsmScheduleChange answers, and 'said' of both.
function zfsmScheduleDialogSave($zdataset, $snapshots, $copies, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	if (!zfsmValidDatasetName($zdataset)) return array('saved' => false, 'why' => 'Nothing was saved: that is no dataset name', 'said' => '');
	list($convert, $not) = zfsmScheduleConvertPosted($zdataset, $snapshots, $cfg);
	if ($not !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$not, 'said' => '');
	$snap = zfsmScheduleCommandsSet(zfsmScheduleSnapshotRecord($zdataset, $snapshots['every'], $snapshots['time'], $snapshots['days'], $snapshots['keep'], $snapshots['note'] ?? ''), $snapshots);
	$snap = zfsmScheduleOutSet(zfsmScheduleConvertSet($snap, $convert), $snapshots['datasets'] ?? '');
	$copy = zfsmScheduleCommandsSet(zfsmScheduleCopiesRecord($zdataset, $copies['every'], $copies['under'], $copies['time'], $copies['days'], $copies['keep'], $copies['copy_keeps'], $copies['server'], $copies['sends'] ?? ''), $snapshots);
	$copy = zfsmScheduleOutSet(zfsmScheduleConvertSet($copy, $convert), $copies['datasets'] ?? '');
	$drop = array($snapshots['every'] === 'default', $copies['every'] === 'default');
	$wrong = zfsmScheduleDialogWhy(zfsmScheduleSnapshotWrong($snap, $drop[0]), zfsmScheduleCopiesWrong($copy, $drop[1]));
	if ($wrong === '' && $convert !== null) $wrong = zfsmScheduleOutConvert($snap, $copy);
	if ($wrong !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$wrong, 'said' => '');
	// One zfsmScheduleCoverRead: each that repeats must be one a run can take, and the answer counts what it takes.
	$repeats = array(zfsmScheduleRepeats($snap['every']), zfsmScheduleRepeats($copy['every']));
	$listed = $repeats[0] || $repeats[1] ? zfsmScheduleCoverRead($cfg, $wait) : null;
	$after = $was = array();
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$snap, &$copy, &$was, $drop, $repeats, $listed, $cfg) {
		// A part as saved isn't checked again, so what changed since (a Copy Under offline, Sanoid snapshots, Snapshots Pattern) doesn't
		// stop the other's change.
		$check = array(!$drop[0] && !zfsmScheduleAsSaved($snap, $all), !$drop[1] && !zfsmScheduleAsSaved($copy, $all));
		$not = zfsmScheduleDialogWhy($repeats[0] && $check[0] ? (zfsmScheduleDialogNot($snap, $listed) ?: zfsmSchedulePatternWhy($snap, $cfg, time())) : '',
			$repeats[1] && $check[1] ? (zfsmScheduleCopiesOwnNot($copy, $all, $listed) ?: zfsmSchedulePatternWhy($copy, $cfg, time())) : '');
		if ($not !== '') return 'Nothing was saved: '.$not;
		$was = $all;
		// An hourly part goes in second, so its minute is picked clear of the other's time.
		if ($snap['every'] === 'hourly') $all = zfsmScheduleSnapshotPlace(zfsmScheduleSnapshotPlace($all, $copy, $drop[1]), $snap, $drop[0]);
		else $all = zfsmScheduleSnapshotPlace(zfsmScheduleSnapshotPlace($all, $snap, $drop[0]), $copy, $drop[1]);
		// Both placed, so the pair is checked as saved: by the copies when they are checked.
		$why = zfsmScheduleDialogWhy($check[0] ? zfsmScheduleSnapshotCheck($all, $snap, $cfg, $check[1] ? array($copy['id'] => 0) : array()) : '',
			$check[1] ? zfsmScheduleSnapshotCheck($all, $copy, $cfg) : '');
		// A part set to Default hands its datasets to the one above, as This dataset only does those below; it may then clash with one as saved.
		if ($why === '' && ($drop[0] || $drop[1] || zfsmScheduleOutPart($snap) === 'below' || zfsmScheduleOutPart($copy) === 'below')) $why = zfsmScheduleNewClash($was, $all, $cfg);
		return $why === '' ? $all : 'Nothing was saved: '.$why;
	}, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	// Its review promised every folder.
	if (zfsmScheduleConvertAsks(zfsmScheduleConvertSaved($zdataset, $was), $convert)) zfsmScheduleConvertForget($zdataset);
	$now = zfsmScheduleSavedNow($changed);
	return $changed + array('said' => zfsmScheduleSnapshotSaid($snap, $drop[0], $after, $listed, $now).'. '.zfsmScheduleCopiesOwnSaid($copy, $drop[1], $after, $listed, $now).zfsmScheduleConvertOutSaid($zdataset, zfsmScheduleConvertSaved($zdataset, $after)).zfsmScheduleDialogTakeOver($zdataset, $listed ?? zfsmScheduleDialogDefaultRead($zdataset, $was, $after, $cfg, $wait), $was, $after, $wait));
}

// zfsmScheduleCoverRead when a Save with nothing of its own that repeats made $zdataset follow other copies that do ($was, $after), as Default can; else null.
function zfsmScheduleDialogDefaultRead($zdataset, $was, $after, $cfg, $wait) {
	$now = zfsmScheduleFollowed($zdataset, $after, 'zfsmScheduleCopiesUnder');
	return $now !== null && zfsmScheduleRepeats($now['every']) && $now !== zfsmScheduleFollowed($zdataset, $was, 'zfsmScheduleCopiesUnder') ? zfsmScheduleCoverRead($cfg, $wait) : null;
}

// What Save adds of Take Over for $zdataset, from $listed (null: nothing new repeats): runs skip it until then, or its copies go somewhere new ($was, $after: the
// schedules before and since) that a copy Syncoid made can still move to, or that can count its snapshots; '' for none.
function zfsmScheduleDialogTakeOver($zdataset, $listed, $was, $after, $wait) {
	$row = $listed === null ? null : (zfsmScheduleListed($listed)[0][$zdataset] ?? null);
	if ($row === null) return '';
	if (zfsmTakeOverLifts($zdataset, $row)) return zfsmScheduleDialogWaits($zdataset, $row, $was, $after, $listed['name']);
	if (!zfsmTakeOverTaken($zdataset, $row)) return '';
	$to = zfsmTakeOverTo($zdataset, $row, $after, $listed['name']);
	$moves = $to !== null && $to !== zfsmTakeOverTo($zdataset, $row, $was, $listed['name']);
	$counts = zfsmTakeOverKeepCounts($zdataset, $row, $after, $listed['name']);
	$counts = $counts !== null && $counts !== zfsmTakeOverKeepCounts($zdataset, $row, $was, $listed['name'])
		&& zfsmWithDeadline($wait, function() use ($zdataset, $listed) { return zfsmTakeOverKeepWaits($zdataset, $listed); });
	$keep = 'Snapshots to keep in the source count the old Sanoid and Syncoid snapshots';
	if (!$moves) return $counts ? '. To have '.$keep.' too, open the Schedules of '.$zdataset.' again and press Take Over Again' : '';
	return '. If Syncoid made a backup of '.$zdataset.', open its Schedules again and press Take Over Again before the first run, or that run may send everything again'
		.($counts ? '. Take Over Again also has '.$keep : '');
}

// What Save says of $zdataset, listed as $row, that Take Over would lift: which runs skip it until then, and that copies which send the newest now, and
// did not go there before ($was, $after), would send all again beside a backup of Syncoid's; '' when neither.
function zfsmScheduleDialogWaits($zdataset, $row, $was, $after, $name) {
	$goes = function($jobs) use ($zdataset, $row, $name) {
		$copied = zfsmScheduleSkipped($zdataset, zfsmScheduleSendsRow(zfsmScheduleFollowed($zdataset, $jobs, 'zfsmScheduleCopiesUnder'), $row)) === '';
		return $copied ? array(zfsmTakeOverTo($zdataset, $row, $jobs, $name)) : null;
	};
	$to = $goes($after);
	$copiers = array_filter(zfsmTakeOverCopiers($zdataset, $row, $after, $name), function($job) { return zfsmScheduleRepeats($job['every']); });
	$waiting = array_filter($copiers, 'zfsmSchedulePatterned');
	$skip = array_unique(array_map(function($job) { return zfsmScheduleFolders($job) ? 'folder copies' : 'scheduled snapshots'; }, array_filter($after, function($job) use ($zdataset, $row, $after, $name) {
		return zfsmScheduleRepeats($job['every']) && !zfsmScheduleCopiesUnder($job) && zfsmScheduleTakes($job, $after, $zdataset, zfsmTakeOverRow($row), $name);
	})));
	// Take Over has no run take it: its schedules leave it out.
	if (!$copiers && !$skip) return '';
	rsort($skip);
	if ($waiting) $skip[] = 'copies that take a snapshot';
	// None that sends the newest: all of them skip it.
	$all = count($waiting) === count($copiers);
	$skips = $all || $skip ? '. '.($all ? 'Runs' : ucfirst(implode(' and ', $skip))).' skip '.$zdataset.' until you take it over' : '';
	if (($to[0] ?? null) === null || $to === $goes($was)) return $skips === '' ? '' : $skips.'. Open its Schedules again and press Take Over';
	return $skips.'. If you stopped Syncoid and it made a backup of '.$zdataset.', open its Schedules again and press Take Over before the first run, or that run may send everything again';
}

// Why Save refuses $job, a dataset's own schedule, from $listed: zfsmScheduleSnapshotNot's, but none when Take Over lifts all that leaves it out
// (zfsmTakeOverLifts), as its copies need a schedule before Take Over can move them (zfsmTakeOverMovePlace), nor when it leaves out one that is there.
function zfsmScheduleDialogNot($job, $listed) {
	if (zfsmScheduleOutSelf($job, $job['dataset']) && isset(zfsmScheduleListed($listed)[0][$job['dataset']])) return '';
	return zfsmTakeOverLiftsListed($job['dataset'], $listed) ? '' : zfsmScheduleSnapshotNot($job['dataset'], $listed, $job);
}

// What stops Save, by part, a reason both give said once; '' when nothing does.
function zfsmScheduleDialogWhy($snapshots, $copies) {
	if ($snapshots !== '' && $snapshots === $copies) return $snapshots;
	return implode('. ', array_filter(array($snapshots !== '' ? 'Snapshots: '.$snapshots : '', $copies !== '' ? 'Replication: '.$copies : ''), 'strlen'));
}
