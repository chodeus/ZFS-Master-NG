<?php
// A schedule's Last Run in Settings and diagnostics: when its last run started and how it ended, as zfsmScheduleNotifier keeps it.

// Settings' Last Run of each result zfsmScheduleLastSave keeps, as words.
define('ZFSM_SCHEDULE_LAST_SAID', array('worked' => 'worked', 'some_held' => 'worked, some held by an array check', 'held' => 'held by an array check',
	'problem' => 'had a problem', 'skipped' => 'skipped', 'unchanged' => 'nothing changed', 'stopped' => 'stopped by an array stop'));

// The key of ZFSM_SCHEDULE_LAST_SAID for a run told as $type ('normal', 'skipped', 'unchanged' or a problem's), $held: a check on the array held a send or copy of it.
function zfsmScheduleLastResult($type, $held) {
	if ($type === 'unchanged') return $type;
	if ($type !== 'normal' && $type !== 'skipped') return 'problem';
	if ($held) return $type === 'normal' ? 'some_held' : 'held';
	return $type === 'normal' ? 'worked' : 'skipped';
}

// What $job's $last run (zfsmScheduleLast) is said to have done: with Sends 'newest' the dataset may have changed since the snapshot its copy holds.
function zfsmScheduleLastSaid($job, $last) {
	return $last['result'] === 'unchanged' && ($job['sends'] ?? '') === 'newest' ? 'no newer snapshot to send' : ZFSM_SCHEDULE_LAST_SAID[$last['result']];
}

// In RAM, beside the count: a restart forgets it. A removed schedule's stays, as no id comes back (zfsmScheduleNewId).
function zfsmScheduleLastFile($id) {
	return zfsmJobDir('schedule').'/'.$id.'.last.json';
}

// The start ('at') and 'result' (a key of ZFSM_SCHEDULE_LAST_SAID) of schedule $id's last run since the server started; null when none or unread.
function zfsmScheduleLast($id) {
	$last = json_decode((string)@file_get_contents(zfsmScheduleLastFile($id)), true);
	return is_array($last) && is_int($last['at'] ?? null) && is_string($last['result'] ?? null) && isset(ZFSM_SCHEDULE_LAST_SAID[$last['result']]) ? $last : null;
}

// Keeps how schedule $id's run that started at $at ended; logged when it can't, as Settings then shows an older run.
function zfsmScheduleLastSave($id, $at, $result) {
	$file = zfsmScheduleLastFile($id);
	if (!is_dir(dirname($file))) @mkdir(dirname($file), 0700, true);
	if (!zfsmWriteFileAtomic($file, zfsmJson(array('at' => $at, 'result' => $result))."\n")) zfsmLog('Schedule '.$id.': Last Run in Settings could not be updated, so it may show an older run');
}
