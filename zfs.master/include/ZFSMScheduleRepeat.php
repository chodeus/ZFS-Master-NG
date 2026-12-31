<?php
// Settings' Edit of a repeat set in Replicate: its button in the list, and its save.

// Saves when $id, a repeat set in Replicate, runs ($every, $time and $days: zfsmScheduleAt's), its Keep and its Copy Keeps (zfsmKeepParse's,
// zfsmCopyKeepsParse's; -1 for one that is neither), unless it no longer runs $when, as its page said. As zfsmScheduleChange answers.
function zfsmScheduleRepeatChange($id, $when, $every, $time, $days, $keep, $copy_keeps, $cfg) {
	if (!zfsmScheduleId($id)) return array('saved' => false, 'why' => 'No such schedule');
	return zfsmScheduleChange(function($jobs) use ($id, $when, $every, $time, $days, $keep, $copy_keeps, $cfg) {
		if (!isset($jobs[$id]) || zfsmScheduleCovers($jobs[$id])) return 'No such repeat set in Replicate; it may have been removed';
		$was = $jobs[$id];
		if ($when !== zfsmScheduleWhen($was)) return 'Nothing was saved: this repeat now runs '.zfsmScheduleWhen($was).', changed since this page loaded; reload the page and edit it again';
		$at = zfsmScheduleAt($every, $time, $days);
		if ($every === 'hourly') $at['minute'] = zfsmScheduleFreeMinute(array_diff_key($jobs, array($id => 0)), array('every' => $every) + $was, $was['every'] === 'hourly' ? $was['minute'] : null);
		$job = zfsmScheduleCopyKeepsSet(array_replace(array_diff_key($was, array('cron' => 0)), array('every' => $every, 'keep' => $keep), $at), $copy_keeps);
		$why = zfsmScheduleWrong($job);
		$jobs[$id] = $job;
		// A time as saved isn't checked again, so what clashes with it since doesn't stop a change of Keep.
		if ($why === '' && zfsmScheduleWhen($job) !== zfsmScheduleWhen($was)) $why = zfsmScheduleSnapshotCheck($jobs, $job, $cfg) ?: zfsmSchedulePatternWhy($job, $cfg, time());
		return $why === '' ? $jobs : 'Nothing was saved: '.$why;
	});
}

// Edit in the row of a repeat set in Replicate, with what its dialog shows: the copy $to, $when, Repeat's fields, and Copy Keeps for a
// copy this server keeps (zfsmScheduleCopyKept).
function zfsmScheduleRepeatButton($job, $to, $when) {
	$fields = zfsmScheduleDialogFields($job);
	$data = array('id' => $job['id'], 'dataset' => $job['dataset'], 'to' => $to, 'when' => $when, 'every' => $fields['every'], 'time' => $fields['time'], 'days' => implode(',', $fields['days']), 'date' => $fields['date'], 'keep' => $fields['keep']);
	if (zfsmScheduleCopyKept($job)) $data['copy-keeps'] = zfsmCopyKeepsField($job['copy_keeps'] ?? null);
	return zfsmScheduleIconButton('Edit', 'pencil', $data, 'zfsmScheduleRepeatDialog');
}
