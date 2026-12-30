<?php
// Convert New Folders, a tick on a dataset's own snapshots and copies: each run first turns the plain folders directly in it into datasets (ZFSMConvert.php).
// 'convert' on the record: the Unraid its review named for a pool that never cloned files (zfsmCloneTurnsOn), '' for none.

// $job with the tick, $unraid as above, null without it. None with no repeat.
function zfsmScheduleConvertSet($job, $unraid) {
	return $unraid === null || !zfsmScheduleRepeats($job['every']) ? $job : $job + array('convert' => $unraid);
}

function zfsmScheduleConvertValid($job) {
	if (!array_key_exists('convert', $job)) return true;
	return is_string($job['convert']) && preg_match('/^(\d{1,3}\.\d{1,3})?$/D', $job['convert']) === 1 && zfsmScheduleOwnRepeats($job);
}

// The plain folders directly in $zdataset, in order: no link, dot folder, folder with something mounted on it or that is a dataset's place, or one a convert
// made. Null when they can't be read: the dataset is not mounted, or zfs gave no answer.
function zfsmScheduleConvertFolders($zdataset) {
	$mounts = zfsmFilesystemMounts();
	list($at, $mounted) = $mounts[$zdataset] ?? array('', false);
	$device = $mounted ? @stat($at)['dev'] ?? null : null;
	$names = $device === null ? false : @scandir($at);
	if ($names === false) return null;
	$places = array_flip(array_column($mounts, 0));
	return array_values(array_filter(array_map(function($name) use ($at) { return $at.'/'.$name; }, $names), function($path) use ($places, $device) {
		return basename($path)[0] !== '.' && !is_link($path) && is_dir($path) && !isset($places[$path]) && (@stat($path)['dev'] ?? null) === $device
			&& preg_match('/_zfsm_(new|tmp)_\d{14}$/D', $path) !== 1;
	}));
}

// Why a folder is left alone, short enough for a list: $why without what the Convert dialog tells someone to do about it.
function zfsmScheduleConvertWhy($why) {
	return str_replace(ZFSM_CONVERT_IN_USE, 'In use: ', $why);
}

// Save's review of a new tick: the folders its first run converts, the containers it stops for them (name => name), those it leaves alone (name => why),
// and 'clones', 'blocker' and 'turns_on' as zfsmConvertPreview has them, for each folder to come.
function zfsmScheduleConvertReview($zdataset) {
	if (!zfsmValidDatasetName($zdataset)) return zfsmFailure('request', 'Invalid dataset name');
	$pool = explode('/', $zdataset, 2)[0];
	$clones = zfsmConvertClones($zdataset);
	if ($clones === null) return zfsmFailure($zdataset, ZFSM_CONVERT_CLONES_UNREAD);
	$there = zfsmScheduleConvertFolders($zdataset);
	if ($there === null) return zfsmFailure($zdataset, 'Its folders could not be read, so what the next run converts is not known. Check that it is mounted, then try again');
	$folders = $stop = $left = array();
	foreach ($there as $path) {
		$preview = zfsmConvertPreview($path, $pool);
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
		$folders = zfsmScheduleConvertFolders($job['dataset']);
		if ($folders === null) {
			zfsmLog('Schedule '.$job['id'].': '.ZFSM_CONVERT_TITLE.': the folders in '.$job['dataset'].' could not be read, so the next run looks again', LOG_NOTICE);
			return;
		}
		list($made, $not, $news) = zfsmScheduleConvertEach($job, $folders);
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

// Converts each of $folders, one that stopped containers for nothing before not again, and none beside another convert: array(the names of those that are
// datasets now; what went wrong, by folder or container; whether there is more to it than a run before told).
function zfsmScheduleConvertEach($job, $folders) {
	$file = zfsmScheduleConvertFile($job['dataset']);
	$before = (array)json_decode((string)@file_get_contents($file), true);
	$known = array_intersect_key($before, array_flip(array_map('md5', $folders)));
	$made = $not = array();
	$news = false;
	foreach ($folders as $path) {
		if (zfsmJobStopNow()) break;
		$told = isset($known[md5($path)]);
		if ($known[md5($path)] ?? false) continue;
		$one = zfsmScheduleConvertOne($job, $path, $known);
		if ($one === null) continue;
		list($done, $stopped, $answer) = $one;
		if ($done || $stopped || !$told) {
			$news = true;
			foreach (zfsmActionLogLines(ZFSM_CONVERT_TITLE, $answer) as $line) zfsmLog('Schedule '.$job['id'].': '.$line, $answer['failed'] ? LOG_WARNING : LOG_NOTICE);
		}
		if ($done) $made[] = basename($path);
		foreach ($answer['failed'] as $what => $why) $not[$what] = zfsmScheduleConvertWhy($why).($what === $path && $stopped && !$done ? '. Its containers were stopped for it, so it waits for Run Now or a restart' : '');
	}
	// Forgotten meanwhile, by Run Now or a new tick: only what this run found out goes back.
	if (!is_file($file)) $known = array_diff_assoc($known, $before);
	if ($known) zfsmWriteFileAtomic($file, zfsmJson($known)."\n");
	else @unlink($file);
	return array($made, $not, $news);
}

// Converts the folder at $path: array(whether it is a dataset now; whether containers were stopped for it; convertDirectory's answer), null, logged, when
// another convert goes on. $known: what is in zfsmScheduleConvertFile.
function zfsmScheduleConvertOne($job, $path, &$known) {
	$pool = explode('/', $job['dataset'], 2)[0];
	$turns_on = zfsmCloneTurnsOn($pool);
	$answer = convertDirectory($path, $pool, $turns_on === '' || $turns_on === $job['convert'], null);
	if (($answer['failed'][$path] ?? '') === ZFSM_CONVERT_TURN) {
		zfsmLog('Schedule '.$job['id'].': '.ZFSM_CONVERT_TITLE.': another folder is being converted now, so the next run converts '.$path, LOG_NOTICE);
		return null;
	}
	$done = isset($answer['succeeded'][$path]);
	// Its containers are named beside the folder, whether they run again or not.
	$stopped = !empty($answer['said']) || count($answer['failed']) > ($done ? 0 : 1);
	if (!$done && !zfsmArrayStopping()) $known[md5($path)] = $stopped;
	return array($done, $stopped, $answer);
}

// 'convert' of $zdataset's own schedules in $jobs, null when neither has the tick.
function zfsmScheduleConvertSaved($zdataset, $jobs) {
	$own = zfsmScheduleOwn($jobs, $zdataset) + zfsmScheduleOwn($jobs, $zdataset, 'zfsmScheduleCopiesUnder');
	return array_column($own, 'convert')[0] ?? null;
}

// array('convert' for Save's records, null without the tick; why Save refuses it, else ''). $posted: the tick, and the Unraid its review named, which only a
// new tick takes, as only that needs Destructive Mode.
function zfsmScheduleConvertPosted($zdataset, $posted, $cfg) {
	$ticked = $posted['convert'] ?? false;
	if ($ticked === false) return array(null, '');
	if (is_string($ticked)) return array(null, $ticked);
	$saved = zfsmScheduleConvertSaved($zdataset, zfsmScheduleRead()['valid'] ?? array());
	if ($saved !== null) return array($saved, '');
	return zfsmDestructiveMode($cfg) ? array($posted['turns_on'] ?? '', '') : array(null, 'Convert New Folders: '.ZFSM_DESTRUCTIVE_OFF);
}

// As a run of schedule $id begins: logs, and has $notify tell, what became of the containers a convert that was killed left stopped (zfsmConvertLeft).
function zfsmScheduleConvertLeft($id, $notify) {
	foreach (zfsmConvertLeft() as $path => $answer) {
		foreach (zfsmActionLogLines(ZFSM_CONVERT_TITLE, $answer) as $line) zfsmLog('Schedule '.$id.': '.$line, $answer['failed'] ? LOG_WARNING : LOG_NOTICE);
		$became = $answer['failed'] + ($answer['said'] ?? array());
		$lines = array_map(function($what, $why) { return $what.': '.$why; }, array_keys($became), $became);
		$notice = zfsmScheduleRunNotice('A convert of '.$path.' was cut short with containers stopped', array('Not started again' => array_keys($answer['failed'])), 0, false, array($lines), array());
		$notify(ZFSM_CONVERT_TITLE, zfsmNotifyText($notice[0].'.'), 'now', !$answer['failed'], $notice);
	}
}
