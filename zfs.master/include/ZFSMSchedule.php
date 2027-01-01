<?php
// Schedules of copies, of snapshots (ZFSMScheduleSnapshot.php) and of copies under a dataset (ZFSMScheduleCopies.php): the store
// (schedules.json) and its cron file (schedules.cron). Each run cron starts (scripts/schedule.php) begins in ZFSMScheduleRun.php.
require_once __DIR__.'/ZFSMJobs.php';
require_once __DIR__.'/ZFSMReplicaTarget.php';
require_once __DIR__.'/ZFSMKeep.php';
require_once __DIR__.'/ZFSMSnapshotNotes.php';
require_once __DIR__.'/ZFSMScheduleSnapshot.php';
require_once __DIR__.'/ZFSMScheduleCommands.php';
require_once __DIR__.'/ZFSMScheduleConvert.php';
require_once __DIR__.'/ZFSMPreview.php';
require_once __DIR__.'/ZFSMSwitch.php';
require_once __DIR__.'/ZFSMSwitchUse.php';
require_once __DIR__.'/ZFSMSwitchSteps.php';
require_once __DIR__.'/ZFSMSwitchBack.php';
require_once __DIR__.'/ZFSMSwitchPermanent.php';
require_once __DIR__.'/ZFSMScheduleCover.php';
require_once __DIR__.'/ZFSMScheduleScope.php';
require_once __DIR__.'/ZFSMScheduleUnchanged.php';
require_once __DIR__.'/ZFSMScheduleCopies.php';
require_once __DIR__.'/ZFSMScheduleCopiesSaid.php';
require_once __DIR__.'/ZFSMScheduleCopiesLevels.php';
require_once __DIR__.'/ZFSMScheduleCopiesRename.php';
require_once __DIR__.'/ZFSMScheduleFolders.php';
require_once __DIR__.'/ZFSMFolder.php';
require_once __DIR__.'/ZFSMFolderPlace.php';
require_once __DIR__.'/ZFSMFolderRsync.php';
require_once __DIR__.'/ZFSMFolderVersions.php';
require_once __DIR__.'/ZFSMFolderHost.php';
require_once __DIR__.'/ZFSMScheduleDialog.php';
require_once __DIR__.'/ZFSMScheduleTakeOver.php';
require_once __DIR__.'/ZFSMScheduleTakeOverCopies.php';
require_once __DIR__.'/ZFSMScheduleTakeOverMoves.php';
require_once __DIR__.'/ZFSMScheduleTakeOverStill.php';
require_once __DIR__.'/ZFSMScheduleTakeOverHosts.php';
require_once __DIR__.'/ZFSMScheduleTakeOverSettle.php';
require_once __DIR__.'/ZFSMScheduleTakeOverKeep.php';
require_once __DIR__.'/ZFSMScheduleKeep.php';
require_once __DIR__.'/ZFSMScheduleSends.php';
require_once __DIR__.'/ZFSMKeepShown.php';
require_once __DIR__.'/ZFSMScheduleRepeat.php';
require_once __DIR__.'/ZFSMScheduleHtml.php';
require_once __DIR__.'/ZFSMScheduleTimes.php';
require_once __DIR__.'/ZFSMArray.php';
require_once __DIR__.'/ZFSMScheduleRun.php';
require_once __DIR__.'/ZFSMScheduleLast.php';
require_once __DIR__.'/ZFSMScheduleCall.php';

define('ZFSM_SCHEDULE_SCRIPT', '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php');
define('ZFSM_SCHEDULE_DAYS', array('Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'));
// Each kind cron runs, with its shortest time between two runs, less by up to an hour across a summer-time change: every hour, days of
// the week, or a cron line's, a minute at least (ZFSMScheduleTimes.php).
define('ZFSM_SCHEDULE_PERIODS', array('hourly' => 3600, 'days' => 86400, 'cron' => 60));

// Whether $every is a Repeat that runs: on cron's times, when the array starts (zfsmScheduleStartRuns), or when a script starts it
// (zfsmScheduleCall); a dataset's None never does.
function zfsmScheduleRepeats($every) {
	return $every === 'start' || $every === 'called' || zfsmScheduleTimed($every);
}

// Whether cron runs $every, from a line in schedules.cron.
function zfsmScheduleTimed($every) {
	return is_string($every) && isset(ZFSM_SCHEDULE_PERIODS[$every]);
}

// How long a run waits out another replication of its dataset: under an hour, so an hourly or days schedule's run never waits into
// its next start (a cron line's can).
define('ZFSM_SCHEDULE_WAIT', 3300);

// On the flash drive beside the settings, so both survive a restart: Unraid builds its crontab from the .cron file at boot.
function zfsmScheduleFile() {
	return zfsmStatePath('/boot/config/plugins/zfs.master/schedules.json');
}

function zfsmScheduleCronFile() {
	return zfsmStatePath('/boot/config/plugins/zfs.master/schedules.cron');
}

function zfsmScheduleId($id) {
	return is_string($id) && preg_match('/^[0-9a-f]{8}$/D', $id) === 1;
}

// A copy's schedule, a snapshot schedule (dest and server ''), copies under a dataset (dest ends in /) or folder copies (ZFSMScheduleFolders.php).
// One saved before Keep has no keep: it keeps all; one with no copy_keeps: its copy keeps what it keeps.
function zfsmScheduleValid($job) {
	if (!is_array($job) || !zfsmScheduleId($job['id'] ?? null)) return false;
	if (zfsmScheduleFolders($job)) $what = zfsmScheduleFolderValid($job);
	else $what = ($job['dest'] ?? null) === '' ? zfsmScheduleSnapshotValid($job) : (zfsmScheduleCopiesUnder($job) ? zfsmScheduleCopiesValid($job) : zfsmScheduleCopyValid($job) && zfsmScheduleRepeats($job['every'] ?? null));
	return $what && zfsmScheduleTimeValid($job) && zfsmKeepValid($job['keep'] ?? 0) && zfsmScheduleCopyKeepsValid($job) && zfsmScheduleSendsValid($job) && zfsmScheduleTicksValid($job)
		&& zfsmScheduleLeaveOutValid($job) && zfsmScheduleNoteValid($job) && zfsmScheduleCommandsValid($job) && zfsmScheduleConvertValid($job);
}

function zfsmScheduleTicksValid($job) {
	return zfsmScheduleTickValid($job, 'decrypted') && zfsmScheduleTickValid($job, 'remake') && zfsmScheduleTickValid($job, 'replace', true);
}

// A copy's choice saved as $key (Send's Decrypted; remake, If the copy is gone; replace, Replace a copy): only on a copy's schedule,
// only as true, and with $kept only for a copy this server's zfs reaches (zfsmScheduleCopyKept): here or on a ZFS host.
function zfsmScheduleTickValid($job, $key, $kept = false) {
	return !array_key_exists($key, $job) || ($job[$key] === true && !zfsmScheduleCovers($job) && (!$kept || zfsmScheduleCopyKept($job)));
}

// The copy is a dataset in a pool here or on a ZFS host, or one name inside the area on a trusted server (zfsmReplicaTargetDest). Which
// of the two another server is, each run finds out: a name now in the other list refuses its copy.
function zfsmScheduleCopyValid($job) {
	if (!zfsmValidDatasetName($job['dataset'] ?? null)) return false;
	$dest = $job['dest'] ?? null;
	$server = $job['server'] ?? null;
	$whole = zfsmValidDatasetName($dest) && strpos($dest, '/') !== false;
	return $server === '' ? $whole : zfsmReplicaSenderName($server) && ($whole || zfsmValidNameComponent($dest));
}

// Days of the week, 0 (Sunday) to 6: at least one, in order, each once.
function zfsmScheduleDaysValid($days) {
	if (!is_array($days) || $days === array() || array_keys($days) !== range(0, count($days) - 1)) return false;
	$last = -1;
	foreach ($days as $day) {
		if (!is_int($day) || $day <= $last || $day > 6) return false;
		$last = $day;
	}
	return true;
}

// A record saved before start times and days of the week, with the day 0 to 6 that version needed of each: its minute came from
// its id, and a daily one ran each day, a weekly one on its day.
function zfsmScheduleUpgrade($job) {
	if (!is_array($job) || array_key_exists('days', $job) || !zfsmScheduleId($job['id'] ?? null) || !in_array($job['every'] ?? null, array('hourly', 'daily', 'weekly'), true)
		|| !in_array($job['day'] ?? null, range(0, 6), true)) return $job;
	$days = $job['every'] === 'weekly' ? array($job['day']) : range(0, 6);
	unset($job['day']);
	return array('every' => $job['every'] === 'hourly' ? 'hourly' : 'days', 'minute' => hexdec(substr($job['id'], 0, 4)) % 60, 'days' => $days) + $job;
}

function zfsmScheduleUnreadable() {
	return zfsmScheduleFile().' could not be read as a list of schedules. No schedule runs until it is fixed or removed';
}

// schedules.json, or $text read from it, as 'valid' schedules by id and 'other' entries kept for a write; null when unread or no list.
function zfsmScheduleRead($text = null) {
	$file = zfsmScheduleFile();
	if ($text === null && !file_exists($file)) return array('valid' => array(), 'other' => array());
	if ($text === null) $text = (string)@file_get_contents($file);
	// Read as objects first: as arrays, {} is an empty list and one schedule's record a list of its fields.
	if (!is_array(json_decode($text))) return null;
	$records = json_decode($text, true);
	$kept = zfsmScheduleCopyKeepsKept($records);
	$read = array('valid' => array(), 'other' => array());
	foreach ($records as $record) {
		if (zfsmScheduleCopyKeepsShadowOf($record) !== null) continue;
		$job = zfsmScheduleCopyKeepsBack(zfsmScheduleUpgrade($record), $kept);
		if (!zfsmScheduleValid($job) || isset($read['valid'][$job['id']])) {
			$read['other'][] = $record;
			continue;
		}
		// Fields this version doesn't know stay, for the later version that wrote them: the install's heal writes every schedule.
		$read['valid'][$job['id']] = zfsmScheduleCopyKeepsSet(array('id' => $job['id'], 'dataset' => $job['dataset'], 'dest' => $job['dest'], 'server' => $job['server'],
			'every' => $job['every'], 'minute' => $job['minute'], 'hour' => $job['hour'], 'days' => $job['days']) + array_intersect_key($job, array('cron' => 0)) + array('keep' => $job['keep'] ?? 0),
			$job['copy_keeps'] ?? null)
			+ array_diff_key($job, array('copy_keeps' => 0));
	}
	return $read;
}

// $change gets the schedules and returns them changed, or a string saying why not; under the lock, written whole with the entries
// in other shapes as they were, then the cron file to match. A file that can't be read is never written over.
// Answers 'saved' (schedules.json was written) and 'why': '', why it was not, or what failed after.
function zfsmScheduleChange($change) {
	$unsaved = function($why) { return array('saved' => false, 'why' => $why); };
	$lock = zfsmScheduleSettingsLock();
	if (is_string($lock)) return $unsaved($lock);
	try {
		$read = zfsmScheduleRead();
		if ($read === null) return $unsaved(zfsmScheduleUnreadable());
		$jobs = $change($read['valid']);
		if (is_string($jobs)) return $unsaved($jobs);
		$file = zfsmScheduleFile();
		if (!zfsmWriteFileAtomic($file, zfsmScheduleText($jobs, $read['other']))) return $unsaved('Could not save '.$file);
		return array('saved' => true, 'why' => zfsmScheduleCron($jobs));
	} finally {
		zfsmJobUnlock($lock);
	}
}

// The schedules' settings lock, not waited for; else why not.
function zfsmScheduleSettingsLock() {
	$dir = zfsmJobDir('schedule');
	$lock = zfsmJobLock($dir.'/settings.lock', false);
	if ($lock === null) return 'Could not open the schedule lock in '.$dir;
	return $lock === false ? 'Another change to the schedules is being saved; try again' : $lock;
}

// schedules.json as written: the schedules, a shadow of each Copy Keeps they hold (zfsmScheduleCopyKeepsShadows), then $other as read.
function zfsmScheduleText($jobs, $other) {
	return zfsmJson(array_merge(array_values($jobs), zfsmScheduleCopyKeepsShadows($jobs), $other), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
}

// At each install and boot (zfs.master.plg): both files again as this version writes them, after an older version's change left out what
// it can't read. As zfsmScheduleChange answers; null with no schedules.json, or when both already are as written.
function zfsmScheduleHeal() {
	$file = zfsmScheduleFile();
	if (!file_exists($file)) return null;
	$read = zfsmScheduleRead();
	if ($read === null) return array('saved' => false, 'why' => zfsmScheduleUnreadable());
	if ((string)@file_get_contents($file) === zfsmScheduleText($read['valid'], $read['other'])
		&& (string)@file_get_contents(zfsmScheduleCronFile()) === zfsmScheduleCronText($read['valid'])) return null;
	return zfsmScheduleChange(function($jobs) { return $jobs; });
}

function zfsmScheduleNewId($jobs) {
	do $id = bin2hex(random_bytes(4)); while (isset($jobs[$id]));
	return $id;
}

// An hourly $job's minute: $prefer, or another, that no schedule sharing a dataset with it (zfsmScheduleShare) starts at; any with
// none free.
function zfsmScheduleFreeMinute($jobs, $job, $prefer = null) {
	$taken = array();
	foreach ($jobs as $other) {
		if (zfsmScheduleShare($job, $other, $jobs)) $taken = array_merge($taken, zfsmScheduleSets($other)[0]);
	}
	$free = array_diff(range(0, 59), $taken);
	if (in_array($prefer, $free, true)) return $prefer;
	return $free ? $free[array_rand($free)] : random_int(0, 59);
}

// Whether $a and $b can snapshot one dataset (so not in one minute or name): both a copy's of it, or one that covers (zfsmScheduleCovers) and
// that the other's dataset, or those below it that the other takes too, follow among $jobs (zfsmScheduleFollowed).
function zfsmScheduleShare($a, $b, $jobs) {
	if (!zfsmScheduleRepeats($a['every']) || !zfsmScheduleRepeats($b['every']) || !zfsmSchedulePatterned($a) || !zfsmSchedulePatterned($b)) return false;
	if (zfsmScheduleCovers($a) && zfsmScheduleCovers($b) && zfsmScheduleKindOf($a) === zfsmScheduleKindOf($b)) return false;
	$in = function($job, $other) use ($jobs) {
		if (!zfsmScheduleCovers($job) || ($job['dataset'] !== '' && !zfsmUnderAny($other['dataset'], array($job['dataset'])))) return false;
		$near = function($below) use ($job, $other, $jobs) {
			return zfsmScheduleFollowed($other['dataset'], array_diff_key($jobs, array($job['id'] => 0)) + array($job['id'] => $job), zfsmScheduleKindOf($job), $below)['id'] ?? null;
		};
		$self = !zfsmScheduleOutSelf($other, $other['dataset']) && !zfsmScheduleRootOut($job, $other['dataset']);
		$below = zfsmScheduleCovers($other) && zfsmScheduleOutPart($other) !== 'below';
		return ($self && $near(false) === $job['id']) || ($below && $near(true) === $job['id']);
	};
	// A run of copies leaves out the one dataset a repeat set in Replicate copies there (zfsmScheduleCopiesNot).
	if (zfsmScheduleCopiesOwnRepeat($a, $b, $b['dataset']) || zfsmScheduleCopiesOwnRepeat($b, $a, $a['dataset'])) return false;
	return (!zfsmScheduleCovers($a) && !zfsmScheduleCovers($b) && $a['dataset'] === $b['dataset']) || $in($a, $b) || $in($b, $a);
}

// Whether $job's runs take snapshots named by Snapshots Pattern; folder copies give theirs one name of their own, and Sends' 'newest' takes none.
function zfsmSchedulePatterned($job) {
	return !zfsmScheduleFolders($job) && ($job['sends'] ?? '') !== 'newest';
}

// Why Snapshots Pattern gives $job's runs a name ZFS refuses (zfsmNewSnapshotNamesWhy); '' when not, and for runs that use none.
function zfsmSchedulePatternWhy($job, $cfg, $now) {
	return zfsmSchedulePatterned($job) ? zfsmNewSnapshotNamesWhy($cfg, $now) : '';
}

// What a schedule does, inside a sentence.
function zfsmScheduleWhat($job) {
	if (zfsmScheduleFolders($job)) return $job['dataset'] === '' ? 'Copy Every Dataset to a Folder' : 'the folder copies of '.$job['dataset'].' and below';
	if (zfsmScheduleCopiesUnder($job)) return $job['dataset'] === '' ? 'Replicate Every Dataset' : 'the copies of '.$job['dataset'].' and below';
	if (!zfsmScheduleSnapshotsOnly($job)) return 'the copy to '.zfsmReplicaTargetWhere(array('server' => $job['server']), $job['dest']);
	return $job['dataset'] === '' ? 'Snapshot Every Dataset' : 'the snapshot schedule of '.$job['dataset'];
}

// Cron's runs of $job after $from and before $until; the next is looked for from 2 hours short of a period on (hourly and cron: the
// next minute on), so a change of summer time skips none.
function zfsmScheduleRuns($job, $from, $until) {
	$runs = array();
	if (!zfsmScheduleTimed($job['every'])) return $runs;
	$sets = zfsmScheduleSets($job);
	for ($at = zfsmScheduleNextAt($sets, $from); $at !== null && $at < $until; $at = zfsmScheduleNextAt($sets, $at + max(0, ZFSM_SCHEDULE_PERIODS[$job['every']] - 7200))) $runs[] = $at;
	return $runs;
}

// How far Save and Run Now look ahead for runs whose snapshot names clash: two weeks, or two months for set days of the month.
define('ZFSM_SCHEDULE_CLASH_AHEAD', 14 * 86400 + 3600);
define('ZFSM_SCHEDULE_CLASH_MONTHS', 62 * 86400 + 3600);

// The one of the two that fits $jobs, whose runs are compared.
function zfsmScheduleClashAhead($jobs) {
	foreach ($jobs as $job) if (zfsmScheduleTimed($job['every']) && count(zfsmScheduleSets($job)[2]) < 31) return ZFSM_SCHEDULE_CLASH_MONTHS;
	return ZFSM_SCHEDULE_CLASH_AHEAD;
}

// Why Snapshots Pattern gives one of $job's next runs (zfsmScheduleClashAhead) the name of another snapshot it or a schedule in $jobs
// sharing a dataset with it takes (or zfsmScheduleStartClash, zfsmScheduleCalledClash), so one of those runs can't take its own; $first: Repeat's run at $now is one. '' when none.
function zfsmScheduleClash($job, $jobs, $cfg, $now, $first) {
	if (!zfsmSchedulePatterned($job)) return '';
	$called = zfsmScheduleCalledClash($job, $cfg, $now);
	if ($called !== '') return $called;
	$others = array_filter($jobs, function($other) use ($job, $jobs) { return $other['id'] !== $job['id'] && zfsmScheduleShare($job, $other, $jobs); });
	$until = $now + zfsmScheduleClashAhead(array_merge(array($job), $others));
	$named = $first ? array(zfsmNewSnapshotName($cfg, $now) => 'this run') : array();
	foreach ($others as $other) {
		$start = zfsmScheduleStartClash($job, $other, $cfg, $now);
		if ($start !== '') return $start;
		foreach (zfsmScheduleRuns($other, $now, $until) as $at) {
			$name = zfsmNewSnapshotName($cfg, $at);
			$run = 'the run at '.date('D j M H:i', $at).' of '.zfsmScheduleWhat($other);
			if (($named[$name] ?? '') === 'this run') return 'Snapshots Pattern would give '.$run.' the same snapshot name as this run';
			$named[$name] = $run;
		}
	}
	foreach (zfsmScheduleRuns($job, $now, $until) as $at) {
		// Cron starts it again where the clock went back: that run leaves out what the first took (zfsmScheduleTakenBefore).
		if (zfsmNewSnapshotNameRepeats($cfg, $at)) continue;
		$name = zfsmNewSnapshotName($cfg, $at);
		if (isset($named[$name])) return 'Snapshots Pattern would give the run at '.date('D j M H:i', $at).' the same snapshot name as '.$named[$name];
		$named[$name] = 'the run at '.date('D j M H:i', $at);
	}
	return '';
}

// Why $job and $other, sharing a dataset, can give one snapshot name: one runs when the array starts, which can be in a minute the
// other runs on cron's times, and Snapshots Pattern has no seconds. '' when not.
function zfsmScheduleStartClash($job, $other, $cfg, $now) {
	$pair = array($job['every'], $other['every']);
	if (!in_array('start', $pair, true) || !(zfsmScheduleTimed($pair[0]) || zfsmScheduleTimed($pair[1]))) return '';
	if (zfsmNewSnapshotNameHasSeconds($cfg, $now)) return '';
	list($start, $timed) = $job['every'] === 'start' ? array('this schedule', zfsmScheduleWhat($other)) : array(zfsmScheduleWhat($other), 'this schedule');
	return $start.' runs when the array starts, and Snapshots Pattern has no seconds: if that is in the minute '.$timed.' runs, both get one snapshot name';
}

// Each line names only its schedule's id; None, When the array starts and When a script starts it have none. '' with no schedules.
function zfsmScheduleCronText($jobs) {
	$lines = array();
	foreach ($jobs as $job) {
		if (!zfsmScheduleTimed($job['every'])) continue;
		$lines[] = zfsmScheduleCronFields($job).' '.ZFSM_SCHEDULE_SCRIPT.' run '.$job['id'];
	}
	return zfsmCronText('schedules', $lines);
}

// Writes the cron file for $jobs (with none, removes it) and has Unraid rebuild its crontab from every plugin's; '' or why not.
function zfsmScheduleCron($jobs) {
	$file = zfsmScheduleCronFile();
	$text = zfsmScheduleCronText($jobs);
	$written = $text === '' ? !file_exists($file) || @unlink($file) : zfsmWriteFileAtomic($file, $text);
	if (!$written) return 'The schedules were saved, but '.$file.' could not be written, so cron still runs the ones it had';
	// Unraid's update_cron begins "#/bin/bash", with no "!": PHP 8.3 and later can't start it on its own (Exec format error).
	$built = runProcess('/bin/bash', array(zfsmStatePath('/usr/local/sbin/update_cron')));
	if (($built['code'] ?? 1) === 0) return '';
	return 'The schedules were saved, but Unraid\'s crontab could not be rebuilt ('.zfsmCommandError($built, 'update_cron failed').'), so it runs the ones it had until the server restarts';
}

// Its days Monday first, as the dialog shows them.
function zfsmScheduleWhen($job) {
	if (!zfsmScheduleRepeats($job['every'])) return 'never';
	if ($job['every'] === 'start') return 'when the array starts';
	if ($job['every'] === 'called') return 'when a script starts it';
	$monthly = zfsmScheduleMonthly($job);
	if ($monthly) return sprintf('on day %d of each month at %02d:%02d', $monthly['date'], $monthly['hour'], $monthly['minute']);
	if ($job['every'] === 'cron') return 'on the cron line '.$job['cron'];
	$minute = sprintf('%02d', $job['minute']);
	if ($job['every'] === 'hourly') return 'every hour at :'.$minute;
	$at = sprintf('%02d', $job['hour']).':'.$minute;
	if (count($job['days']) === 7) return 'every day at '.$at;
	$days = $job['days'];
	if ($days[0] === 0) $days[] = array_shift($days);
	$names = array_map(function($day) { return ZFSM_SCHEDULE_DAYS[$day]; }, $days);
	$last = array_pop($names);
	return 'every '.($names ? implode(', ', $names).' and ' : '').$last.' at '.$at;
}

function zfsmScheduleKeepText($job) {
	$kept = zfsmKeepWords($job['keep']);
	if (zfsmScheduleSnapshotsOnly($job)) return $kept !== '' ? 'keeps '.$kept.' of each dataset\'s scheduled snapshots' : 'keeps all it takes';
	$of = zfsmScheduleCopiesUnder($job) ? ' of the snapshots of each dataset it copies' : ' of its snapshots';
	return zfsmScheduleSendsText($job, $kept !== '' ? 'keeps '.$kept.$of : 'keeps all its snapshots').zfsmScheduleCopyKeepsText($job);
}

// The page's $time ('13:30') and $days ('1,3,5'; 0 is Sunday) as a schedule's minute, hour and days: -1 and none when unread. For
// cron, $time is the line, and the others stay as an hourly one's, as When the array starts and When a script starts it keep them.
function zfsmScheduleAt($every, $time, $days) {
	if ($every === 'hourly' || $every === 'start' || $every === 'called') return array('minute' => 0, 'hour' => 0, 'days' => range(0, 6));
	if ($every === 'cron') return array('minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'cron' => zfsmScheduleCronLine($time));
	$at = preg_match('/^([01][0-9]|2[0-3]):([0-5][0-9])$/D', $time, $parts) === 1 ? array((int)$parts[2], (int)$parts[1]) : array(-1, -1);
	$days = preg_match('/^[0-6](,[0-6])*$/D', $days) === 1 ? array_values(array_unique(array_map('intval', explode(',', $days)))) : array();
	sort($days);
	return array('minute' => $at[0], 'hour' => $at[1], 'days' => $days);
}

// What the user fixes for $job to make a schedule: a Repeat the page no longer offers, else each wrong time, days, Keep, Sends, Copy Keeps,
// Leave Out, Note or command, else the copy's name; '' when it makes one.
function zfsmScheduleWrong($job) {
	if (!zfsmScheduleRepeats($job['every'])) return 'Repeat has no such choice now; reload the page and pick again';
	$fix = array();
	$cron = $job['every'] === 'cron' ? zfsmScheduleCronParse($job['cron']) : array();
	if (is_string($cron)) $fix[] = 'under Cron line, '.$cron;
	if ($job['minute'] < 0) $fix[] = 'set the time it starts at';
	if ($job['days'] === array()) $fix[] = 'tick at least one day';
	if (!zfsmKeepValid($job['keep'])) $fix[] = 'under '.zfsmScheduleKeepName($job).', '.zfsmKeepFix();
	$parts = array(zfsmScheduleSendsWrong($job), zfsmScheduleCopyKeepsWrong($job), zfsmScheduleLeaveOutWrong($job), zfsmScheduleNoteWrong($job), zfsmScheduleCommandsWrong($job));
	$fix = array_merge($fix, array_values(array_filter($parts, 'strlen')));
	if (isset($job['replace']) && !zfsmScheduleCopyKept($job)) $fix[] = 'Replace a copy that no longer matches is only for a copy on this server or a host';
	if ($fix === array() && !zfsmScheduleValid($job)) $fix[] = 'give the copy a name as Replicate does';
	return implode('; ', $fix);
}

// Saves a schedule for a copy and starts its first run now with Keep 0, as it may never be saved: one whose first run can't start isn't.
// $keep: zfsmKeepParse's (-1: what the page sent is no Keep; empty is 0, all); $copy_keeps: zfsmCopyKeepsParse's; $choices: zfsmPostChoices'.
function zfsmScheduleAdd($zdataset, $snapshot, $zdest, $server, $every, $time, $days, $keep, $cfg, $copy_keeps = null, $choices = array(), $now = null) {
	$now = $now ?? time();
	$job = zfsmScheduleCopyKeepsSet(array('id' => '00000000', 'dataset' => $zdataset, 'dest' => $zdest, 'server' => $server, 'every' => $every) + zfsmScheduleAt($every, $time, $days)
		+ array('keep' => $keep), $copy_keeps) + array_filter(array('decrypted' => ($choices['decrypt'] ?? false) === true, 'remake' => ($choices['remake'] ?? false) === true,
		'replace' => ($choices['replace'] ?? false) === true));
	$job = zfsmScheduleSendsSet($job, $choices['sends'] ?? '');
	$wrong = zfsmScheduleWrong($job);
	if ($wrong !== '') return zfsmFailure($zdataset, 'Nothing was scheduled: '.$wrong);
	if ($snapshot !== '' && zfsmSchedulePatterned($job)) return zfsmFailure($zdataset, 'Nothing was scheduled: a schedule takes a new snapshot each run, so pick Take one now');
	$named = zfsmSchedulePatternWhy($job, $cfg, $now);
	if ($named !== '') return zfsmFailure($zdataset, 'Nothing was scheduled: '.$named);
	$not = zfsmScheduleRepeatWhy($job, $cfg);
	if ($not !== '') return zfsmFailure($zdataset, 'Nothing was scheduled: '.$not);
	$read = zfsmScheduleRead();
	if ($read === null) return zfsmFailure($zdataset, 'Nothing was scheduled: '.zfsmScheduleUnreadable());
	if ($every === 'hourly') $job['minute'] = zfsmScheduleFreeMinute($read['valid'], $job);
	$same = zfsmScheduleSame($read['valid'], $job);
	if ($same !== '') return zfsmFailure($zdataset, 'Nothing was scheduled: '.$same);
	$job['id'] = zfsmScheduleNewId($read['valid']);
	$clash = zfsmScheduleClash($job, $read['valid'], $cfg, $now, true);
	if ($clash !== '') return zfsmFailure($zdataset, 'Nothing was scheduled: '.$clash.'; add the time to it in Settings');
	$started = zfsmStartReplicate($zdataset, '', $zdest, $cfg, $server, 0, array('copy_keeps' => zfsmScheduleSendsKeeps($job)) + $choices, $now);
	// A copy that holds the newest snapshot has nothing to get now, which is no reason not to schedule it.
	$held = $started['held'] ?? false;
	if (!isset($started['succeeded'][$zdataset]) && !$held) return zfsmFailure($zdataset, 'Nothing was scheduled: '.($started['failed'][$zdataset] ?? 'the first run did not start'));
	$changed = zfsmScheduleChange(function($jobs) use (&$job) { return zfsmScheduleAddTo($jobs, $job); });
	$said = $held ? 'Nothing was sent, as '.$started['failed'][$zdataset] : $started['succeeded'][$zdataset];
	if ($changed['why'] === '') return array('succeeded' => array($zdataset => $said.($held ? '. It runs ' : '. It runs again ').zfsmScheduleWhenNext($job, time())), 'failed' => array());
	return array('succeeded' => array($zdataset => $said), 'failed' => array($zdataset => ($changed['saved'] ? '' : 'It was not scheduled: ').$changed['why']));
}

// $jobs with $job in them, or why not (zfsmScheduleSame). An hourly one keeps its minute unless a save since took it.
function zfsmScheduleAddTo($jobs, &$job) {
	if ($job['every'] === 'hourly') $job['minute'] = zfsmScheduleFreeMinute($jobs, $job, $job['minute']);
	$same = zfsmScheduleSame($jobs, $job);
	if ($same !== '') return $same;
	$jobs[$job['id']] = $job;
	return $jobs;
}

// Why $job can't be added beside $jobs: one for the same copy already runs it, another dataset's copy has its copy's name, or one sharing
// a dataset with it starts in the same minute (two at once can get one snapshot name). '' when none does.
function zfsmScheduleSame($jobs, $job) {
	foreach ($jobs as $other) {
		if ($other['dataset'] === $job['dataset'] && $other['dest'] === $job['dest'] && $other['server'] === $job['server']) return 'this copy already has a schedule ('.zfsmScheduleWhen($other).'); change it with Edit in Settings, or remove it there first';
	}
	$named = zfsmScheduleSameName($jobs, $job);
	if ($named !== '') return $named;
	// An hourly $job's minute came from zfsmScheduleFreeMinute: a clash means none was free. When the array starts has no time to pick.
	$pick = array('hourly' => ', and no minute of the hour is free for Every hour; pick On days of the week, or change that schedule', 'start' => '; pick another Repeat for one of them');
	foreach ($jobs as $other) {
		if (zfsmScheduleShare($job, $other, $jobs) && zfsmScheduleSameTime($job, $other)) return zfsmScheduleWhat($other).' ('.zfsmScheduleWhen($other).') starts then too'.($pick[$job['every']] ?? '; pick another time');
	}
	return '';
}

// Why $job can't be beside $jobs by its copies' names: another dataset's copy (a repeat's, or one copied under a dataset) gets its copy's
// name, or, copying under a dataset, its copies meet another schedule's (zfsmScheduleCopiesMeet); folder copies: zfsmFolderMeet. '' when none.
function zfsmScheduleSameName($jobs, $job) {
	if (zfsmScheduleFolders($job)) return zfsmFolderMeet($job, $jobs);
	if (zfsmScheduleSnapshotsOnly($job)) return '';
	if (!zfsmScheduleCopiesUnder($job)) {
		$by = zfsmScheduleCopyOf($jobs, $job['dataset'], $job['dest'], $job['server']);
		if ($by === null) return '';
		$what = zfsmScheduleCopiesUnder($by[0]) ? zfsmScheduleWhat($by[0]).', ' : '';
		return zfsmScheduleCopyText($by[0], $by[1], '', ' gets that name too ('.$what.zfsmScheduleWhen($by[0]).'); give this copy another name');
	}
	$others = array_diff_key($jobs, array($job['id'] => 0));
	foreach ($others as $other) {
		if (zfsmScheduleSnapshotsOnly($other) || !zfsmScheduleRepeats($other['every']) || $other['server'] !== $job['server']) continue;
		$meet = zfsmScheduleCopiesMeet($job, $other, $others + array($job['id'] => $job));
		if ($meet !== '') return $meet;
	}
	return '';
}

// The schedule in $jobs that gives the copy of another dataset than $zdataset the name $zdest on $server (zfsmScheduleCopiesOf):
// array(it, that dataset), else null.
function zfsmScheduleCopyOf($jobs, $zdataset, $zdest, $server) {
	foreach ($jobs as $other) {
		if ($other['server'] !== $server || !zfsmScheduleRepeats($other['every'])) continue;
		$of = zfsmScheduleCopyAt($other, $jobs, $zdest);
		if ($of !== null && $of !== $zdataset) return array($other, $of);
	}
	return null;
}

// The dataset whose copy $other, beside $jobs, puts at $zdest (zfsmScheduleCopiesOf for copies under a dataset); null when none.
function zfsmScheduleCopyAt($other, $jobs, $zdest) {
	return zfsmScheduleCopiesUnder($other) ? zfsmScheduleCopiesOf($other, $jobs, $zdest) : ($other['dest'] === $zdest ? $other['dataset'] : null);
}

// As zfsmScheduleChange answers, and 'said' (zfsmFolderGivenUpSaid): removed once 'saved', whatever the crontab; not when the schedule its datasets
// then follow clashes with one saved (zfsmScheduleNewClash, Snapshots Pattern from $cfg), unless its dataset is gone (zfsmDatasetGone).
function zfsmScheduleRemove($id, $cfg) {
	if (!zfsmScheduleId($id)) return array('saved' => false, 'why' => 'No such schedule', 'said' => '');
	$was = null;
	$after = array();
	$changed = zfsmScheduleChange(function($jobs) use ($id, $cfg, &$was, &$after) {
		if (!isset($jobs[$id])) return 'No such schedule; it may have been removed already';
		$was = $jobs[$id];
		$after = array_diff_key($jobs, array($id => 0));
		$clash = zfsmScheduleNewClash($jobs, $after, $cfg);
		if ($clash !== '' && $jobs[$id]['dataset'] !== '' && zfsmDatasetGone($jobs[$id]['dataset'])) $clash = '';
		return $clash === '' ? $after : 'Not removed: '.$clash;
	});
	if (!$changed['saved']) return $changed + array('said' => '');
	@unlink(zfsmScheduleStateFile($id));
	return $changed + array('said' => zfsmFolderGivenUpSaid($was, $after, $cfg));
}
