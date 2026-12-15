<?php
// A schedule's Copy Keeps (ZFSMKeepRules.php reads it, zfsmKeepCopyPrune applies it), and Settings' Change Keep of a repeat set in
// Replicate, which changes its Keep and Copy Keeps in place.

// Whether this server may keep $job's copy by its Copy Keeps, by its record: one here, or a dest with a '/', a ZFS host's full name or copies
// under a dataset, which Save tells from a trusted server's by the lists (zfsmScheduleCopyKeepsWrong); a run keeps only a host's (zfsmKeepCopyPrune).
function zfsmScheduleCopyKept($job) {
	return $job['server'] === '' || strpos((string)$job['dest'], '/') !== false;
}

// Copy Keeps: none (its copy keeps what its source keeps), or a Keep of a copy a schedule makes that this server keeps
// (zfsmScheduleCopyKept): a copy's, or copies under one.
function zfsmScheduleCopyKeepsValid($job) {
	$copy_keeps = $job['copy_keeps'] ?? null;
	return $copy_keeps === null || (zfsmScheduleCopyKept($job) && !zfsmScheduleSnapshotsOnly($job) && zfsmScheduleRepeats($job['every']) && zfsmKeepValid($copy_keeps));
}

// $job with $copy_keeps (zfsmCopyKeepsParse's) in place of any it had, saved only when there is one.
function zfsmScheduleCopyKeepsSet($job, $copy_keeps) {
	unset($job['copy_keeps']);
	return $copy_keeps === null ? $job : $job + array('copy_keeps' => $copy_keeps);
}

// v2026.11.16 rebuilds each repeat it can read from the fields it knows, so its next change drops Copy Keeps; a record it can't read it
// saves as it was. So each Copy Keeps is saved twice: in its schedule, and in a shadow a read takes it from after that (zfsmScheduleCopyKeepsBack).
function zfsmScheduleCopyKeepsShadows($jobs) {
	$shadows = array();
	foreach ($jobs as $job) {
		if (isset($job['copy_keeps'])) $shadows[] = array('copy_keeps_of' => $job['id'], 'value' => $job['copy_keeps']);
	}
	return $shadows;
}

// The schedule id $record is the shadow of; null when it is no shadow.
function zfsmScheduleCopyKeepsShadowOf($record) {
	return is_array($record) && count($record) === 2 && array_key_exists('value', $record) && zfsmScheduleId($record['copy_keeps_of'] ?? null) ? $record['copy_keeps_of'] : null;
}

// The shadows' Copy Keeps in $records, by schedule id.
function zfsmScheduleCopyKeepsKept($records) {
	$kept = array();
	foreach ($records as $record) {
		$id = zfsmScheduleCopyKeepsShadowOf($record);
		if ($id !== null) $kept[$id] = $record['value'];
	}
	return $kept;
}

// v2026.11.16 to .5 head their cron file "replication schedules", or remove it when they run none; from v2026.11.19.1 a schedule
// without Copy Keeps is one the user cleared. A cron file gone or unread counts as theirs.
function zfsmScheduleCopyKeepsDropped() {
	$cron = @file_get_contents(zfsmScheduleCronFile());
	return $cron === false || strpos($cron, "# Generated ZFS Master NG replication schedules:\n") === 0;
}

// $job with its shadow's Copy Keeps from $kept when it has none of its own, v2026.11.16 saved last, and it is a schedule with it; else as it was.
// The cron file is read last: zfsmScheduleRead runs on every page and scheduled run.
function zfsmScheduleCopyKeepsBack($job, $kept) {
	if (!is_array($job) || !zfsmScheduleId($job['id'] ?? null) || !array_key_exists($job['id'], $kept) || array_key_exists('copy_keeps', $job)
		|| !zfsmScheduleCopyKeepsDropped()) return $job;
	$back = $job + array('copy_keeps' => $kept[$job['id']]);
	return zfsmScheduleValid($back) ? $back : $job;
}

// What $job's copy keeps by its Copy Keeps, after what Settings says it keeps; '' with none.
function zfsmScheduleCopyKeepsText($job) {
	$kept = zfsmCopyKeepsWords($job['copy_keeps'] ?? null);
	return $kept === '' ? '' : '; '.(zfsmScheduleCopiesUnder($job) ? 'each copy' : 'its copy').' keeps '.$kept;
}

// What the user fixes in $job's Copy Keeps, as zfsmScheduleWrong says it; '' when nothing.
function zfsmScheduleCopyKeepsWrong($job) {
	$copy_keeps = $job['copy_keeps'] ?? null;
	if ($copy_keeps === null) return '';
	if (zfsmScheduleCopiesUnder($job) && $job['server'] !== '' && zfsmScheduleCopiesHost($job) === false) return 'leave Copy Keeps empty: what a copy on a server with ZFS Master NG keeps, its Keep Replicas decides';
	if (zfsmKeepValid($copy_keeps) && zfsmScheduleCopyKept($job)) return '';
	return !zfsmScheduleCopyKept($job) ? 'leave Copy Keeps empty for a server with ZFS Master NG, whose Keep Replicas decides what its copy keeps; a copy on a ZFS host takes a full name, such as pool/data'
		: 'under Copy Keeps, give all to keep every snapshot, or '.zfsmKeepFix('keep what its source keeps');
}

// Changes the Keep and Copy Keeps of $id, a repeat set in Replicate, to $keep and $copy_keeps (zfsmKeepParse's, zfsmCopyKeepsParse's;
// -1 for one that is neither); its times and runs stay. As zfsmScheduleChange answers.
function zfsmScheduleKeepChange($id, $keep, $copy_keeps) {
	if (!zfsmScheduleId($id)) return array('saved' => false, 'why' => 'No such schedule');
	return zfsmScheduleChange(function($jobs) use ($id, $keep, $copy_keeps) {
		if (!isset($jobs[$id]) || zfsmScheduleCovers($jobs[$id])) return 'No such repeat set in Replicate; it may have been removed';
		$job = $jobs[$id];
		$job['keep'] = $keep;
		$job = zfsmScheduleCopyKeepsSet($job, $copy_keeps);
		$wrong = zfsmScheduleWrong($job);
		if ($wrong !== '') return 'Nothing was saved: '.$wrong;
		$jobs[$id] = $job;
		return $jobs;
	});
}

// Change Keep in the row of a repeat set in Replicate in Settings' list (zfsmScheduleRowHtml), with what its dialog shows: the copy $to,
// $when, Snapshots To Keep, and Copy Keeps for a copy this server keeps (zfsmScheduleCopyKept); '' for the rest.
function zfsmScheduleKeepButton($job, $to, $when) {
	if (zfsmScheduleCovers($job)) return '';
	$data = array('id' => $job['id'], 'dataset' => $job['dataset'], 'to' => $to, 'when' => $when, 'keep' => zfsmKeepField($job['keep']));
	if (zfsmScheduleCopyKept($job)) $data['copy-keeps'] = zfsmCopyKeepsField($job['copy_keeps'] ?? null);
	return '<input type="button" value="Change Keep"'.zfsmHtmlData($data).' onclick="zfsmScheduleKeepDialog(this)">';
}
