<?php
// Take Over, under the Schedules dialog's warning: runs no longer skip a dataset that Sanoid's or Syncoid's snapshots left out, nor those below it,
// once no User Script runs either on its pool; one of theirs taken after that leaves it out again (zfsmScheduleListedTheirs).

define('ZFSM_USER_SCRIPTS', '/boot/config/plugins/user.scripts');
// User Scripts' own names for its schedules.
define('ZFSM_USER_SCRIPTS_EVERY', array('hourly' => 'Scheduled Hourly', 'daily' => 'Scheduled Daily', 'weekly' => 'Scheduled Weekly', 'monthly' => 'Scheduled Monthly',
	'start' => 'At Startup of Array', 'stop' => 'At Stopping of Array', 'boot' => 'At First Array Start Only', 'custom' => 'Custom'));

// Whether Take Over has runs no longer skip $zdataset, listed as $row (zfsmScheduleListed): theirs are all that leave it out.
function zfsmTakeOverLifts($zdataset, $row) {
	return ($row[2] === true || $row[2] === 'again') && zfsmScheduleSkipped($zdataset, array($row[0], $row[1], false)) === '';
}

// Take Over's review of $zdataset: 'below', those below it that runs then no longer skip (zfsmKeepFirst), and 'datasets', each it marks; else
// 'error', why not.
function zfsmTakeOverPreview($zdataset, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	if (!zfsmValidDatasetName($zdataset)) return array('can_proceed' => false, 'error' => 'Invalid dataset name');
	$listed = zfsmScheduleCoverRead($cfg, $wait, array('-r', $zdataset));
	list($rows, $errors) = zfsmScheduleListed($listed);
	$row = $rows[$zdataset] ?? null;
	if ($row === null) $not = zfsmScheduleSnapshotNot($zdataset, $listed);
	elseif (($listed['code'] ?? 1) !== 0) $not = $zdataset.' and the datasets below it could not all be read: '.zfsmScheduleUnreadWhy($errors, $listed);
	elseif (!zfsmTakeOverLifts($zdataset, $row)) $not = zfsmScheduleSkipped($zdataset, array($row[0], $row[1], false)) ?: 'No Sanoid or Syncoid snapshots leave '.$zdataset.' out, so there is nothing to take over';
	else $not = zfsmUserScriptsRunning(explode('/', $zdataset)[0]);
	if ($not !== '') return array('can_proceed' => false, 'error' => $not);
	$below = array();
	foreach ($rows as $name => $row) {
		if ($name !== $zdataset && zfsmTakeOverLifts($name, $row)) $below[] = $name;
	}
	return array('can_proceed' => true, 'below' => zfsmKeepFirst($below, ', '), 'datasets' => array_merge(array($zdataset), $below));
}

// Takes $zdataset over, its review (zfsmTakeOverPreview) checked again: each it marks gets the time in ZFSM_TAKE_OVER_MARK. 'said' when
// it did, else 'error'.
function zfsmTakeOver($zdataset, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	$preview = zfsmTakeOverPreview($zdataset, $cfg, $wait);
	if ($preview['can_proceed'] !== true) return array('said' => '', 'error' => $preview['error']);
	// zfs sets each it can, so some may be marked when it fails.
	$set = runProcess('zfs', array_merge(array('set', ZFSM_TAKE_OVER_MARK.'='.time()), $preview['datasets']));
	if (($set['code'] ?? 1) !== 0) {
		$error = $zdataset.' could not all be taken over: '.zfsmCommandError($set, 'zfs set failed');
		zfsmLog($error);
		return array('said' => '', 'error' => $error);
	}
	$below = count($preview['datasets']) - 1;
	$said = $zdataset.' taken over from Sanoid and Syncoid'.($below ? ', with '.$below.' dataset(s) below it' : '');
	zfsmLog($said, LOG_NOTICE);
	return array('said' => $said, 'error' => '');
}

// Why a User Script may still run Sanoid or Syncoid on $pool (the first zfsmUserScriptRuns), or why its schedules can't be read; '' when
// none may, or User Scripts is not installed. Its runner reads /tmp's copy of the schedules, made from the flash's.
function zfsmUserScriptsRunning($pool) {
	if (!is_dir(zfsmStatePath('/usr/local/emhttp/plugins/user.scripts'))) return '';
	$file = zfsmStatePath('/tmp/user.scripts/schedule.json');
	if (!is_file($file)) $file = zfsmStatePath(ZFSM_USER_SCRIPTS.'/schedule.json');
	if (zfsmPathGone($file)) return '';
	$text = @file_get_contents($file);
	$schedules = $text === false ? null : json_decode($text, true);
	if (!is_array($schedules)) {
		$why = $text === false ? 'it could not be opened' : (json_last_error() !== JSON_ERROR_NONE ? json_last_error_msg() : 'it holds no list of schedules');
		return 'User Scripts\' schedules could not be read, so whether a script there still runs Sanoid or Syncoid is not known: '.$file.': '.$why;
	}
	foreach ($schedules as $entry) {
		$runs = zfsmUserScriptRuns($entry, $pool);
		if ($runs !== '') return $runs;
	}
	return '';
}

// Why User Scripts' schedule $entry may still run Sanoid or Syncoid on $pool: its script names either and $pool, or is there but can't be
// read; '' when it is off, or its script is not in User Scripts' own folder, is gone, or does not name one of them and $pool.
function zfsmUserScriptRuns($entry, $pool) {
	$every = $entry['frequency'] ?? null;
	$folder = zfsmUserScriptFolder($entry['script'] ?? null);
	if (!is_string($every) || $every === 'disabled' || $folder === '') return '';
	$script = zfsmStatePath(ZFSM_USER_SCRIPTS.'/scripts/'.$folder.'/script');
	$text = zfsmPathGone($script) ? '' : zfsmReadWhole('file_get_contents', $script);
	if ($text !== false && (!preg_match('/\b(?:sanoid|syncoid)\b/i', $text) || !preg_match('/(?<![\w.:-])'.preg_quote($pool, '/').'(?![\w.:-])/', $text))) return '';
	$name = trim((string)@file_get_contents(zfsmStatePath(ZFSM_USER_SCRIPTS.'/scripts/'.$folder.'/name')));
	return 'User Scripts runs '.($name !== '' ? $name : $folder).' ('.(ZFSM_USER_SCRIPTS_EVERY[$every] ?? $every).')'
		.($text === false ? ', but its script could not be read, so whether it runs Sanoid or Syncoid is not known' : ', which runs Sanoid or Syncoid on '.$pool)
		.': set it to Schedule Disabled first';
}

// The folder of $path when it is a script User Scripts keeps (ZFSM_USER_SCRIPTS/scripts/<folder>/script); '' otherwise.
function zfsmUserScriptFolder($path) {
	$prefix = preg_quote(ZFSM_USER_SCRIPTS.'/scripts/', '#');
	if (!is_string($path) || !preg_match('#^'.$prefix.'([^/\x00]+)/script$#D', $path, $folder)) return '';
	return in_array($folder[1], array('.', '..'), true) ? '' : $folder[1];
}
