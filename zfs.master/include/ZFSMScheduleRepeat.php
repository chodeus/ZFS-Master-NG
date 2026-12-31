<?php
// Settings' Edit of a repeat set in Replicate: its button in the list, and its save.

// Saves when $id, a repeat set in Replicate, runs ($every, $time and $days: zfsmScheduleAt's), its Keep and its Copy Keeps (zfsmKeepParse's,
// zfsmCopyKeepsParse's; -1 for one that is neither) and its Sends, unless it no longer runs $when, as its page said. As zfsmScheduleChange answers.
function zfsmScheduleRepeatChange($id, $when, $every, $time, $days, $keep, $copy_keeps, $cfg, $sends = '') {
	if (!zfsmScheduleId($id)) return array('saved' => false, 'why' => 'No such schedule');
	return zfsmScheduleChange(function($jobs) use ($id, $when, $every, $time, $days, $keep, $copy_keeps, $cfg, $sends) {
		if (!isset($jobs[$id]) || zfsmScheduleCovers($jobs[$id])) return 'No such repeat set in Replicate; it may have been removed';
		$was = $jobs[$id];
		if ($when !== zfsmScheduleWhen($was)) return 'Nothing was saved: this repeat now runs '.zfsmScheduleWhen($was).', changed since this page loaded; reload the page and edit it again';
		$job = array_replace(array_diff_key($was, array('cron' => 0)), array('every' => $every, 'keep' => $keep), zfsmScheduleAt($every, $time, $days));
		$job = zfsmScheduleSendsSet(zfsmScheduleCopyKeepsSet($job, $copy_keeps), $sends);
		if ($every === 'hourly') $job['minute'] = zfsmScheduleFreeMinute(array_diff_key($jobs, array($id => 0)), $job, $was['every'] === 'hourly' ? $was['minute'] : null);
		$why = zfsmScheduleWrong($job);
		$jobs[$id] = $job;
		// A time as saved isn't checked again, so what clashes with it since doesn't stop a change of Keep; but one that took no snapshots until now is, as a new one.
		$takes = zfsmSchedulePatterned($job) && !zfsmSchedulePatterned($was);
		if ($why === '' && ($takes || zfsmScheduleWhen($job) !== zfsmScheduleWhen($was))) $why = zfsmScheduleSnapshotCheck($jobs, $job, $cfg) ?: zfsmSchedulePatternWhy($job, $cfg, time());
		if ($why === '' && $takes) $why = zfsmScheduleRepeatWhy($job, $cfg);
		return $why === '' ? $jobs : 'Nothing was saved: '.$why;
	});
}

// Edit in the row of a repeat set in Replicate, with what its dialog shows: the copy $to, $when, Repeat's fields, its Sends, and Copy Keeps for
// a copy this server keeps (zfsmScheduleCopyKept).
function zfsmScheduleRepeatButton($job, $to, $when) {
	$fields = zfsmScheduleDialogFields($job);
	$data = array('id' => $job['id'], 'dataset' => $job['dataset'], 'to' => $to, 'when' => $when, 'every' => $fields['every'], 'time' => $fields['time'], 'days' => implode(',', $fields['days']), 'date' => $fields['date'], 'keep' => $fields['keep']);
	if (zfsmScheduleCopyKept($job)) $data['copy-keeps'] = zfsmCopyKeepsField($job['copy_keeps'] ?? null);
	if (isset($job['sends'])) $data['sends'] = $job['sends'];
	return zfsmScheduleIconButton('Edit', 'pencil', $data, 'zfsmScheduleRepeatDialog');
}
