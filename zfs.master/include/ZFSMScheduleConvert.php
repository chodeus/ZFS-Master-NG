<?php
// Convert New Folders, a tick on a dataset's own snapshots and copies: each run first turns the plain folders directly in it into datasets (ZFSMConvert.php).
// 'convert' on the record: the Unraid its review named for a pool that never cloned files (zfsmCloneTurnsOn), '' for none; 'convert_out': Leave Out Folders.

// $job with the tick ($fields: 'convert' and any 'convert_out'), null without it. None with no repeat.
function zfsmScheduleConvertSet($job, $fields) {
	return $fields === null || !zfsmScheduleRepeats($job['every']) ? $job : $job + $fields;
}

function zfsmScheduleConvertValid($job) {
	$out = $job['convert_out'] ?? null;
	if (array_key_exists('convert_out', $job) && (!is_array($out) || !$out || $out !== array_values($out) || zfsmScheduleConvertOutWrong($out) !== '')) return false;
	if (!array_key_exists('convert', $job)) return $out === null;
	return is_string($job['convert']) && preg_match('/^(\d{1,3}\.\d{1,3})?$/D', $job['convert']) === 1 && zfsmScheduleOwnRepeats($job);
}

// What the user fixes in Leave Out Folders $names (zfsmLeaveOutParse's); '' when nothing.
function zfsmScheduleConvertOutWrong($names) {
	if (count($names) > ZFSM_LEAVE_OUT_MAX) return 'under Leave Out Folders, give '.ZFSM_LEAVE_OUT_MAX.' names at most';
	foreach ($names as $name) if (!zfsmScheduleConvertOutName($name)) return 'under Leave Out Folders, '.(is_string($name) ? $name : 'one').' is not the name of a folder; give names such as downloads or backup_*, split by commas';
	return '';
}

// Whether $name is a folder's name, a * at the end making it a prefix: also one no dataset can have, as no run can convert that.
function zfsmScheduleConvertOutName($name) {
	return is_string($name) && preg_match('~^[^/*[:cntrl:]]{1,255}\*?$~Du', $name) === 1;
}

// The plain folders directly in $zdataset, in order: no link, dot folder, folder with something mounted on it or that is a dataset's place, or one a convert
// made, nor one $out (Leave Out Folders) names. Null when they can't be read: the dataset is not mounted, or zfs gave no answer.
function zfsmScheduleConvertFolders($zdataset, $out) {
	$mounts = zfsmFilesystemMounts();
	list($at, $mounted) = $mounts[$zdataset] ?? array('', false);
	$device = $mounted ? @stat($at)['dev'] ?? null : null;
	$names = $device === null ? false : @scandir($at);
	if ($names === false) return null;
	$places = array_flip(array_column($mounts, 0));
	return array_values(array_filter(array_map(function($name) use ($at) { return $at.'/'.$name; }, $names), function($path) use ($places, $device, $out) {
		return basename($path)[0] !== '.' && zfsmLeaveOutMatch($out, basename($path)) === null && !is_link($path) && is_dir($path) && !isset($places[$path]) && (@stat($path)['dev'] ?? null) === $device
			&& preg_match('/_zfsm_(new|tmp)_\d{14}$/D', $path) !== 1;
	}));
}

// Why a folder is left alone, short enough for a list: $why without what the Convert dialog tells someone to do about it.
function zfsmScheduleConvertWhy($why) {
	return str_replace(ZFSM_CONVERT_IN_USE, 'In use: ', $why);
}

// Save's review of a new tick: the folders its first run converts, the containers it stops for them (name => name), those it leaves alone (name => why),
// and 'clones', 'blocker' and 'turns_on' as zfsmConvertPreview has them, for each folder to come.
function zfsmScheduleConvertReview($zdataset, $out) {
	if (!zfsmValidDatasetName($zdataset)) return zfsmFailure('request', 'Invalid dataset name');
	$wrong = zfsmScheduleConvertOutWrong($out);
	if ($wrong !== '') return zfsmFailure($zdataset, ucfirst($wrong));
	$pool = explode('/', $zdataset, 2)[0];
	$clones = zfsmConvertClones($zdataset);
	if ($clones === null) return zfsmFailure($zdataset, ZFSM_CONVERT_CLONES_UNREAD);
	$there = zfsmScheduleConvertFolders($zdataset, $out);
	if ($there === null) return zfsmFailure($zdataset, 'Its folders could not be read, so what the next run converts is not known. Check that it is mounted, then try again');
	$folders = $stop = $left = array();
	foreach ($there as $path) {
		$preview = zfsmConvertPreview($path, $pool, false);
		if (!$preview['can_proceed']) {
			$left[basename($path)] = zfsmScheduleConvertWhy($preview['error']);
			continue;
		}
		$folders[] = basename($path);
		$stop += array_combine($preview['stop'], $preview['stop']);
	}
	return array('folders' => $folders, 'stop' => array_values($stop), 'left' => (object)$left) + $clones;
}

// The folders of $zdataset no run could convert, each by its md5 => whether containers were stopped for it. In RAM: after a restart, Run Now or a new
// tick, each is tried and told again.
function zfsmScheduleConvertFile($zdataset) {
	return zfsmJobDir('schedule').'/'.md5($zdataset).'.convert';
}

function zfsmScheduleConvertForget($zdataset) {
	@unlink(zfsmScheduleConvertFile($zdataset));
}

// Waits, until an array stop, for the other schedule of $zdataset: its snapshots and copies may start in the same minute.
function zfsmScheduleConvertLock($zdataset) {
	while (($lock = zfsmJobLock(zfsmScheduleConvertFile($zdataset).'.lock', false)) === false && !zfsmJobStopping()) usleep(200000);
	return $lock ?: null;
}

// Converts $job's new folders before its run lists its datasets, and has $notify (zfsmScheduleNotifier's) tell it at once, apart from the run's result: as
// its problem, a folder left alone at each run would hide a snapshot that fails later.
function zfsmScheduleConvertRun($job, $notify) {
	if (!isset($job['convert'])) return;
	$lock = zfsmScheduleConvertLock($job['dataset']);
	if ($lock === null) return;
	try {
		if (zfsmJobStopping()) return;
		list($made, $not, $news) = zfsmScheduleConvertEach($job);
	} finally {
		zfsmJobUnlock($lock);
	}
	if (!$news || zfsmJobStopping()) return;
	$notice = zfsmScheduleConvertNotice($job['dataset'], $made, $not);
	$notify(ZFSM_CONVERT_TITLE, zfsmNotifyText($notice[0].'.'), 'now', !$not, $notice);
}

// A run's notification (zfsmScheduleNotice's): the folders $made datasets, and what went wrong ($not, zfsmScheduleConvertEach's).
function zfsmScheduleConvertNotice($zdataset, $made, $not) {
	$folders = preg_grep('/^\//', array_keys($not));
	$old = preg_grep('/_zfsm_tmp_\d{14}$/D', $folders);
	$said = $made ? 'New folders of '.$zdataset.' converted to datasets: '.zfsmKeepFirst($made, ', ') : 'No new folder of '.$zdataset.' was converted to a dataset';
	$lines = array_map(function($what, $why) { return $what.': '.$why; }, array_keys($not), $not);
	return zfsmScheduleRunNotice($said, array('Not converted' => array_map('basename', array_diff($folders, $old)), 'Old folder not removed' => array_map('basename', $old), 'Not started again' => array_diff(array_keys($not), $folders)), 0, false, array($lines), array());
}

// How long a run waits for another convert to end: schedules of the same time start in the same minute.
define('ZFSM_SCHEDULE_CONVERT_WAIT', 300);

// The folders $job's run converts: none that stopped containers for nothing before, and none at all, logged, when they can't be read. $known: what
// zfsmScheduleConvertFile holds; a folder that is gone is dropped from it.
function zfsmScheduleConvertNew($job, &$known) {
	$folders = zfsmScheduleConvertFolders($job['dataset'], $job['convert_out'] ?? array());
	if ($folders === null) {
		zfsmLog('Schedule '.$job['id'].': '.ZFSM_CONVERT_TITLE.': the folders in '.$job['dataset'].' could not be read, so the next run looks again', LOG_NOTICE);
		return array();
	}
	$known = array_intersect_key($known, array_flip(array_map('md5', $folders)));
	return array_filter($folders, function($path) use ($known) { return !($known[md5($path)] ?? false); });
}

// zfsmConvertTurn for zfsmScheduleConvertNew's folders, null when there are none, or, logged, when the run goes on without it. What they need is read in the
// turn: the convert it waited for may have changed that, or be of one of them.
function zfsmScheduleConvertTurn($job, &$known, $wait) {
	if (!zfsmScheduleConvertNew($job, $known)) return null;
	$until = time() + $wait;
	$alone = false;
	while (true) {
		$turn = zfsmConvertTurn($alone);
		if (is_object($turn)) {
			$turn->needs = zfsmConvertNeeds(zfsmScheduleConvertNew($job, $known), explode('/', $job['dataset'], 2)[0]);
			if ($alone || !array_filter($turn->needs)) return $turn;
			zfsmJobUnlock($turn->lock);
			$alone = true;
			continue;
		}
		if ($turn !== ZFSM_CONVERT_TURN || time() >= $until || zfsmJobStopNow()) break;
		usleep(500000);
	}
	zfsmLog('Schedule '.$job['id'].': '.ZFSM_CONVERT_TITLE.': '.($turn === ZFSM_CONVERT_TURN ? 'another folder is being converted now, so the next run converts the new folders' : $turn), LOG_NOTICE);
	return null;
}

// Converts each of $job's folders (zfsmScheduleConvertNew) in one turn: array(the names of those that are datasets now; what went wrong, by folder or
// container; whether there is more to it than a run before told).
function zfsmScheduleConvertEach($job, $wait = ZFSM_SCHEDULE_CONVERT_WAIT) {
	$file = zfsmScheduleConvertFile($job['dataset']);
	$known = $before = (array)json_decode((string)@file_get_contents($file), true);
	$turn = zfsmScheduleConvertTurn($job, $known, $wait);
	$done = $turn ? zfsmScheduleConvertAll($job, $turn, $known) : array(array(), array(), false);
	// Forgotten meanwhile, by Run Now or a new tick: only what this run found out goes back.
	if (!is_file($file)) $known = array_diff_assoc($known, $before);
	if ($known) zfsmWriteFileAtomic($file, zfsmJson($known)."\n");
	else @unlink($file);
	return $done;
}

// zfsmScheduleConvertEach's answer for the folders of $turn, which it ends. $known: what is in zfsmScheduleConvertFile.
function zfsmScheduleConvertAll($job, $turn, &$known) {
	$made = $not = array();
	$news = false;
	try {
		while (!zfsmJobStopNow() && ($path = zfsmConvertNext($turn)) !== null) {
			$told = isset($known[md5($path)]);
			list($done, $stopped, $answer, $started) = zfsmScheduleConvertOne($job, $path, $turn, $known);
			if ($done || $stopped || !$told) {
				$news = true;
				zfsmScheduleConvertLog($job['id'], $answer);
			}
			zfsmScheduleConvertLog($job['id'], $started);
			if ($done) $made[] = basename($path);
			foreach ($answer['failed'] + $started['failed'] as $what => $why) $not[$what] = zfsmScheduleConvertWhy($why).($what === $path && $stopped && !$done ? '. Its containers were stopped for it, so it waits for Run Now or a restart' : '');
		}
	} finally {
		$last = buildArrayRet();
		zfsmConvertTurnEnd($turn, $last);
		zfsmScheduleConvertLog($job['id'], $last);
	}
	foreach ($last['failed'] as $what => $why) $not[$what] = zfsmScheduleConvertWhy($why);
	return array($made, $not, $news);
}

// Converts the folder at $path in $turn: array(whether it is a dataset now; whether containers were stopped for it; what became of it; and of them).
function zfsmScheduleConvertOne($job, $path, $turn, &$known) {
	$pool = explode('/', $job['dataset'], 2)[0];
	$turns_on = zfsmCloneTurnsOn($pool);
	$answer = convertDirectory($path, $pool, $turns_on === '' || $turns_on === $job['convert'], '', $turn);
	$started = buildArrayRet();
	zfsmConvertRelease($turn, $path, $started);
	$done = isset($answer['succeeded'][$path]);
	$stopped = isset($turn->stopped_for[$path]);
	if (!$done && !zfsmArrayStopping()) $known[md5($path)] = $stopped;
	return array($done, $stopped, $answer, $started);
}

function zfsmScheduleConvertLog($id, $answer) {
	foreach (zfsmActionLogLines(ZFSM_CONVERT_TITLE, $answer) as $line) zfsmLog('Schedule '.$id.': '.$line, $answer['failed'] ? LOG_WARNING : LOG_NOTICE);
}

// zfsmScheduleConvertSet's fields of $zdataset's own schedules in $jobs, null when neither has the tick.
function zfsmScheduleConvertSaved($zdataset, $jobs) {
	foreach (zfsmScheduleOwn($jobs, $zdataset) + zfsmScheduleOwn($jobs, $zdataset, 'zfsmScheduleCopiesUnder') as $job) {
		if (isset($job['convert'])) return array_intersect_key($job, array('convert' => 0, 'convert_out' => 0));
	}
	return null;
}

// Whether a Save with $names under Leave Out Folders needs its review: a new tick ($saved, zfsmScheduleConvertSaved's, is null), or one left out so far that
// no longer is.
function zfsmScheduleConvertAsks($saved, $names) {
	return $saved === null || (bool)array_diff($saved['convert_out'] ?? array(), $names);
}

// Save's words on the Leave Out Folders of $fields (zfsmScheduleConvertSaved's): the names that nothing directly in $zdataset has now; '' for none.
function zfsmScheduleConvertOutSaid($zdataset, $fields) {
	if (empty($fields['convert_out'])) return '';
	list($at, $mounted) = zfsmFilesystemMounts()[$zdataset] ?? array('', false);
	$there = $mounted ? @scandir($at) : false;
	if (!$there) return '';
	$unmatched = array_filter($fields['convert_out'], function($name) use ($there) {
		foreach ($there as $entry) if (zfsmLeaveOutMatch(array($name), $entry) !== null) return false;
		return true;
	});
	return $unmatched ? '. Leave Out Folders: nothing in '.$zdataset.' matches '.implode(', ', $unmatched).' now' : '';
}

// array(zfsmScheduleConvertSet's fields for Save's records, null without the tick; why Save refuses it, else ''). $posted: the tick, Leave Out Folders, and
// the Unraid its review named, which only a Save that needs one (zfsmScheduleConvertAsks) takes, as only that needs Destructive Mode.
function zfsmScheduleConvertPosted($zdataset, $posted, $cfg) {
	$ticked = $posted['convert'] ?? false;
	if ($ticked === false) return array(null, '');
	if (is_string($ticked)) return array(null, $ticked);
	$names = $posted['convert_out'] ?? array();
	$wrong = zfsmScheduleConvertOutWrong($names);
	if ($wrong !== '') return array(null, $wrong);
	$out = $names ? array('convert_out' => $names) : array();
	$saved = zfsmScheduleConvertSaved($zdataset, zfsmScheduleRead()['valid'] ?? array());
	if (!zfsmScheduleConvertAsks($saved, $names)) return array(array('convert' => $saved['convert']) + $out, '');
	return zfsmDestructiveMode($cfg) ? array(array('convert' => $posted['turns_on'] ?? '') + $out, '') : array(null, 'Convert New Folders: '.ZFSM_DESTRUCTIVE_OFF);
}

// As a run of schedule $id begins: logs, and has $notify tell, what became of what a convert that was killed left stopped (zfsmConvertLeft).
function zfsmScheduleConvertLeft($id, $notify) {
	foreach (zfsmConvertLeft() as $path => $answer) {
		zfsmScheduleConvertLog($id, $answer);
		$became = $answer['failed'] + ($answer['said'] ?? array());
		$lines = array_map(function($what, $why) { return $what.': '.$why; }, array_keys($became), $became);
		$notice = zfsmScheduleRunNotice('A convert of '.$path.' was cut short with containers or VMs stopped', array('Not started again' => array_keys($answer['failed'])), 0, false, array($lines), array());
		$notify(ZFSM_CONVERT_TITLE, zfsmNotifyText($notice[0].'.'), 'now', !$answer['failed'], $notice);
	}
}
