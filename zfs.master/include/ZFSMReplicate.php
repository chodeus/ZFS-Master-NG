<?php
// Replication: zfs send piped to zfs receive in the background, so a dataset keeps a copy on another pool that each run brings up to date.
// The copy is received read-only (a filesystem's unmounted, a volume's with no device), and with -F only onto a holder, which has no snapshot (zfsmReplicaPlanHolder): a run only adds to a copy, but for a rollback Make Permanent's mark asks for (zfsmReplicaPlanRoll); else only a schedule's Keep removes its old snapshots (ZFSMKeep.php).

// Starts scripts/replicate.php in the background (zfsmStartJob). With no snapshot picked, the job takes one under its lock;
// a copy with a stopped run carries that run on instead of the snapshot picked. $server: zfsmReplicaTargetOpen's. $keep: a
// schedule's first run (zfsmScheduleAdd), as zfsmRunReplicate takes it; $choices: Replicate's ticks, of which it takes zfsmReplicateTicks'.
function zfsmStartReplicate($zdataset, $snapshot, $zdest, $cfg, $server = '', $keep = null, $choices = array(), $now = null) {
	$now = $now ?? time();
	$new_name = $snapshot === '' && ($choices['sends'] ?? '') !== 'newest' ? zfsmNewSnapshotName($cfg, $now) : '';
	// A rollback by hand needs Destructive Mode, as the README says, here and in the job; a scheduled run's is Make Permanent's own, which needed it.
	$ticks = zfsmReplicateTicks(array('may_roll' => zfsmDestructiveMode($cfg)) + $choices);
	$target = zfsmReplicaTargetOpen($server);
	try {
		$plan = zfsmReplicatePlan($zdataset, $snapshot !== '' ? $snapshot : null, $zdest, array('new_name' => $new_name, 'estimate' => false, 'target' => $target) + $ticks);
	} finally {
		zfsmReplicaDisconnect($target);
	}
	if ($plan['held'] ?? false) return zfsmFailure($zdataset, $plan['error']) + array('held' => true);
	// A server's failure names it as a run's does (zfsmDiagLearnPools): by the time diagnostics are made it may be gone from remotes.json.
	if (!$plan['can_proceed'] && zfsmReplicaSenderName($server)) {
		return zfsmFailure($zdataset, 'Replication'.(zfsmValidDatasetName($zdest) ? ' to '.$zdest : '').' on server '.$server.' not started: '.$plan['error']);
	}
	if (!$plan['can_proceed']) return zfsmFailure($zdataset, $plan['error']);
	$resume = $plan['mode'] === 'resume';
	$clash = !$resume && $new_name !== '' ? zfsmScheduleHandClash($zdataset, false, $cfg, $now, 'this run') : '';
	if ($clash !== '') return zfsmFailure($zdataset, $clash);
	$from = !$resume && $new_name !== '' ? $new_name : substr($plan['snapshot'], strlen($zdataset) + 1);
	$args = array($zdataset, $from, $zdest, !$resume && $new_name !== '' ? 'new' : 'existing', $server, (string)$keep, $ticks['decrypt'] ? 'decrypted' : '', $ticks['replace'] ? 'replace' : '', $ticks['may_roll'] ? 'roll' : '',
		$ticks['sends'] === 'all' ? 'all' : '', zfsmCopyKeepsField($ticks['copy_keeps']));
	list($state, $why) = zfsmStartJob('replicate.php', $args, zfsmJobLockFile($zdataset, 'replicate'));
	if ($state === 'running') return zfsmFailure($zdataset, 'A replication of this dataset is already running');
	if ($state !== 'started') return zfsmFailure($zdataset, 'The replication could not be started'.($why !== '' ? ': '.$why : ''));
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	$said = $resume ? 'Replication of '.$plan['snapshot'].' to '.$where.' carries on from where it stopped; replicate again afterwards for newer snapshots' : 'Replication to '.$where.' started';
	return array('succeeded' => array($zdataset => $said.'; a notification says when it is done'), 'failed' => array());
}

// Starts $steps in order, each reading the one before: array(the processes, the output to read from each), or the step that didn't start.
function zfsmReplicateStart($steps) {
	$processes = $streams = array();
	$input = array('file', '/dev/null', 'r');
	foreach ($steps as $side => $command) {
		$last = $side === 'receive';
		$pipes = array();
		$process = @proc_open($command, array(0 => $input, 1 => array('pipe', 'w'), 2 => $last ? array('redirect', 1) : array('pipe', 'w')), $pipes, null, null, array('bypass_shell' => true));
		// Only the two steps a pipe joins may hold it: with a copy here, a step whose reader stopped would wait, not fail.
		if (is_resource($input)) fclose($input);
		if (!is_resource($process)) {
			foreach ($processes as $started) proc_terminate($started);
			foreach ($streams as $stream) fclose($stream);
			foreach ($processes as $started) proc_close($started);
			return $side;
		}
		$processes[$side] = $process;
		$streams[$side] = $last ? $pipes[1] : $pipes[2];
		if (!$last) $input = $pipes[1];
	}
	return array($processes, $streams);
}

// Why a stream failed, its first line: ssh's own (zfsmReplicaTargetLost), else receive's unless only a short stream, else send's, else
// zstd's, else receive's when it failed, else send's; send and zstd fail on a broken pipe once another step fails. array(it, whether ssh's).
function zfsmReplicateReason($target, $codes, $errors) {
	$receive_failed = $codes['receive'] !== 0 && trim($errors['receive']) !== '' && preg_match('/failed to read from stream|incomplete stream|^Not a send stream$/im', $errors['receive']) !== 1;
	$failed = function($side) use ($codes, $errors) {
		return ($codes[$side] ?? 0) !== 0 && trim($errors[$side]) !== '' && stripos($errors[$side], 'broken pipe') === false;
	};
	$lost = zfsmReplicaTargetLost($target, $codes['receive'], $errors['receive']);
	$side = $receive_failed ? 'receive' : ($failed('send') ? 'send' : ($failed('zstd') ? 'zstd' : ($codes['receive'] !== 0 ? 'receive' : 'send')));
	return array(trim(strtok(trim($lost ?? $errors[$side])."\n", "\n")), $lost !== null);
}

// Runs zfs send into the target's receive (zfsmReplicaTargetReceive), through any zstd step, the stream passing straight between them;
// reports the bytes sent, the first error that says why, and 'lost' when the connection there ended it (zfsmReplicaTargetLost).
function zfsmReplicateStream($plan, $zdataset, $target) {
	$zfs = zfsmCommandPath('zfs');
	if ($zfs === null) return array('code' => 127, 'bytes' => 0, 'errors' => 'zfs must come from ZFSM_TEST_BIN_DIR in a test');
	$steps = array('send' => array_merge(array($zfs), zfsmReplicateSendArgs($plan)));
	$zstd = zfsmReplicaTargetZstdStep($target, $plan);
	if ($zstd !== null) $steps['zstd'] = $zstd;
	$steps['receive'] = zfsmReplicaTargetReceive($target, $plan);
	$started = zfsmReplicateStart($steps);
	if (is_string($started)) return array('code' => -1, 'bytes' => 0, 'errors' => 'Unable to start '.array('send' => 'zfs send', 'zstd' => 'zstd', 'receive' => 'zfs receive')[$started]);
	list($processes, $streams) = $started;
	foreach ($streams as $stream) stream_set_blocking($stream, false);
	$bytes = 0;
	$errors = $partial = array_fill_keys(array_keys($streams), '');
	$reported = microtime(true);
	$select_failures = 0;
	$ended = false;
	while (true) {
		// An array stop (zfsmJobsStop) ends each step once; zfs receive -s keeps what it got for the next run.
		if (!$ended && zfsmJobStopping()) {
			foreach ($processes as $process) proc_terminate($process);
			$ended = true;
		}
		$open = array_values(array_filter($streams, function($stream) { return !feof($stream); }));
		if (!$open) break;
		$write = $except = null;
		// A signal can interrupt the wait: the steps go on, and so does the reading, unless it keeps failing.
		if (@stream_select($open, $write, $except, 1) === false) {
			if (++$select_failures > 50) break;
			usleep(100000);
			continue;
		}
		$select_failures = 0;
		foreach ($open as $stream) {
			$side = array_search($stream, $streams, true);
			$lines = explode("\n", $partial[$side].(string)fread($stream, 65536));
			$partial[$side] = array_pop($lines);
			foreach ($lines as $line) {
				// -P prints a header with the estimate, then a progress line a second (time, bytes sent, snapshot); -t first prints the token's contents.
				if ($side === 'send' && preg_match('/^[0-9]{2}:[0-9]{2}:[0-9]{2}\t([0-9]+)\t/', $line, $match)) $bytes = (int)$match[1];
				elseif ($side === 'send' && preg_match('/^(full\t|incremental\t|size\t|resume token contents:|nvlist version:|\t[a-z_]+ = )/', $line)) continue;
				elseif (trim($line) !== '' && strlen($errors[$side]) < ZFSM_KEEP_OUTPUT) $errors[$side] .= $line."\n";
			}
		}
		if (microtime(true) - $reported >= 2) {
			zfsmCopyProgress('replicate_progress', array('dataset' => $zdataset, 'bytes' => $bytes, 'total' => $plan['size'] ?? null));
			$reported = microtime(true);
		}
	}
	foreach ($streams as $side => $stream) {
		if (trim($partial[$side]) !== '' && !preg_match('/^[0-9]{2}:[0-9]{2}:[0-9]{2}\t/', $partial[$side])) $errors[$side] .= $partial[$side];
		fclose($stream);
	}
	$codes = array();
	foreach ($processes as $side => $process) $codes[$side] = proc_close($process);
	list($why, $lost) = zfsmReplicateReason($target, $codes, $errors);
	return array('code' => $codes['send'] !== 0 ? $codes['send'] : $codes['receive'], 'bytes' => $bytes, 'errors' => $why, 'lost' => $lost);
}

// After a run: this destination's bookmark at the snapshot it now holds, and its older ones removed. Returns what went wrong, or ''.
function zfsmReplicaMark($zdataset, $plan) {
	$snapshot = substr($plan['snapshot'], strlen($zdataset) + 1);
	$prefix = $zdataset.'#'.zfsmReplicaBookmarkPrefix($plan['mark']);
	$result = runProcess('zfs', array('bookmark', $plan['snapshot'], $prefix.$snapshot));
	$marks = zfsmReplicaMarks($zdataset);
	// One already there from an earlier run of this snapshot (its copy since destroyed) is the same mark: the same guid.
	$guids = array_column($marks ?? array(), 'guid', 'name');
	$held = isset($guids[$plan['snapshot']], $guids[$prefix.$snapshot]) && $guids[$plan['snapshot']] === $guids[$prefix.$snapshot];
	if (($result['code'] ?? 1) !== 0 && !$held) return zfsmCommandError($result, 'zfs bookmark failed');
	foreach ($marks ?? array() as $mark) {
		if (strncmp($mark['name'], $prefix, strlen($prefix)) === 0 && $mark['name'] !== $prefix.$snapshot) runProcess('zfs', array('destroy', $mark['name']));
	}
	return '';
}

// After a run landed: Make Permanent's mark for its copy goes, as the copy's newest snapshot is on the dataset now. '' or why it stays.
function zfsmReplicaRollDrop($plan) {
	if ($plan['roll_mark'] === null) return '';
	$gone = runProcess('zfs', array('destroy', $plan['roll_mark']));
	return ($gone['code'] ?? 1) === 0 ? '' : 'The mark that let this copy roll back could not be removed: '.rtrim(zfsmCommandError($gone, 'zfs destroy failed'), '.');
}

// After a run landed: the note of the snapshot it sent, from $notes (zfsmSnapshotNotes of $zdataset), goes on the copy's (zfsmReplicaTargetNote).
// '' when it has none or it went, else why not.
function zfsmReplicaNoteCarry($target, $plan, $zdataset, $notes) {
	if ($notes === null) return 'The notes of '.$zdataset.' could not be read, so the copy has no note';
	$note = $notes[$plan['snapshot']] ?? '';
	return $note === '' ? '' : zfsmReplicaTargetNote($target, $plan['dest'].strstr($plan['snapshot'], '@'), $note);
}

// For a schedule that makes its copy again here or on a ZFS host ('remake', not 'under', whose run made its own): each dataset missing
// between the pool and $zdest made a holder (zfsmReplicaHolderMake); array('' or why not, those it made). None for a name the plan refuses.
function zfsmReplicateLevels($schedule, $target, $zdataset, $zdest) {
	$made = array();
	$here = ($target['server'] ?? null) === '';
	if (!($schedule['remake'] ?? false) || ($schedule['under'] ?? false) || isset($target['error']) || !zfsmReplicaTargetKept($target)
		|| zfsmReplicaTargetNameWrong($zdataset, $zdest, $here) !== '') return array('', $made);
	foreach (zfsmScheduleCopiesLevels(strtok($zdest, '/').'/', $zdest) as $level) {
		list($there, $unread) = zfsmReplicaTargetFilesystem($target, $level);
		if ($there) continue;
		if ($there === null) return array('Whether '.zfsmReplicaTargetWhere($target, $level).' exists could not be read: '.$unread, $made);
		$why = zfsmReplicaHolderMake($target, $level);
		if ($why === '') $made[] = $level;
		// Another run to a copy below it may have made it since.
		elseif (!zfsmReplicaTargetFilesystem($target, $level)[0]) return array($why, $made);
	}
	return array('', $made);
}

// The background run, here or to $server (opened under the lock): one per dataset at a time, its progress on the row, a notification at the end, or why it didn't start.
// $take: the run takes $snapshot first, under its lock ('takes' has), and removes it again unless a copy or a check (zfsmReplicateHeld) holds it, or a stopped run may need it.
// $started runs once the plan holds, before zfs send; until then the reason a run doesn't start also goes to the starting page.
// $schedule, for a scheduled run (zfsmScheduleRun): its 'notify'(title, text, importance), the seconds to 'wait' out another run, and no full send to a copy that is gone;
// optional: 'waited'(seconds) told the wait, 'gone' what to do when the dataset is, a 'tag' (zfsmKeepTag) for Keep, 'remake' a gone copy in full (zfsmReplicateLevels),
// 'copy_keeps' a copy here's Copy Keeps (zfsmKeepCopyPrune), 'under' a copy under a dataset, whose run made the levels above it, 'hold'() its check after the snapshot (else zfsmArrayHold),
// 'takes'($zdataset) what takes $snapshot instead: '' or why it could not (zfsmScheduleCommandsTaker).
// $keep, for any run of a schedule: the snapshot it takes is tagged for the copy (zfsmKeepTag), and once it lands only those of
// them $keep keeps stay (0: all, zfsmKeepPrune). $choices: Replicate's ticks, of which it takes zfsmReplicateTicks'; a schedule's remake comes in $schedule.
// With 'sends' 'newest' the plan picks the snapshot: $snapshot is '' and $take false.
function zfsmRunReplicate($zdataset, $snapshot, $zdest, $started = null, $take = false, $server = '', $schedule = null, $keep = null, $choices = array()) {
	$run = array('dataset' => $zdataset, 'snapshot' => $snapshot, 'dest' => $zdest, 'server' => $server, 'take' => $take, 'started' => $started, 'schedule' => $schedule,
		'keep' => $keep, 'tag' => $schedule['tag'] ?? zfsmKeepTag($server, $zdest), 'notify' => $schedule['notify'] ?? function($title, $text, $type) { zfsnotify($title, $text, '', $type); },
		'to' => zfsmReplicaTargetWhere(array('server' => $server), $zdest));
	$lock = zfsmReplicateLockFor($run);
	if (is_int($lock)) return $lock;
	try {
		if ($take) {
			$untaken = isset($schedule['takes']) ? $schedule['takes']($zdataset) : implode('; ', createDatasetSnapshot($zdataset, $snapshot, 0, zfsmKeepProps($keep, $run['tag']))['failed']);
			if ($untaken !== '') return zfsmReplicateNotStarted($run, $untaken);
		}
		// Asked again after the lock and the snapshot: a check may have started since.
		$check = $schedule !== null ? (isset($schedule['hold']) ? $schedule['hold']() : zfsmArrayHold($zdataset, $zdest, $server)) : '';
		if ($check !== '') return zfsmReplicateHeld($run, $check);
		$target = zfsmReplicaTargetOpen($server);
		$target = zfsmReplicaTargetZstd($target);
		list($why, $made) = zfsmReplicateLevels($schedule, $target, $zdataset, $zdest);
		if ($why !== '') return zfsmReplicateRefused($run, $made, $why, array('', 'normal'));
		return zfsmReplicatePasses($run, $made, array('estimate' => false, 'target' => $target, 'scheduled' => $schedule !== null && !($schedule['remake'] ?? false),
			'under' => $schedule['under'] ?? false) + zfsmReplicateTicks($choices + array('copy_keeps' => $schedule['copy_keeps'] ?? null)));
	} finally {
		zfsmReplicaDisconnect($target ?? array());
		zfsmJobUnlock($lock);
	}
}

// Logs and tells why $run (zfsmRunReplicate's) didn't start; the exit code 1. $first: a step it carried on before, as zfsmReplicateTold takes it.
function zfsmReplicateNotStarted($run, $why, $first = array('', 'normal')) {
	// During an array stop (zfsmJobsStop) a run that does not start is no problem.
	zfsmLog('Replication of '.$run['dataset'].' to '.$run['to'].' not started: '.$why, zfsmJobStopping() ? LOG_NOTICE : LOG_ERR);
	$run['notify']('ZFS Replication', ...zfsmReplicateTold($first, 'Replication of '.$run['dataset'].' to '.$run['to'].' not started: '.zfsmNotifyText($why), 'warning'));
	if ($run['started'] !== null) fwrite(STDOUT, zfsmOneLine($why)."\n");
	return 1;
}

// A scheduled run that a check on the array holds (zfsmArrayHold): a snapshot it took stays, told as 'skipped'; exit code 0.
function zfsmReplicateHeld($run, $check) {
	$said = 'Replication of '.$run['dataset'].' to '.$run['to'].': '.($run['take'] ? 'snapshot taken, ' : '').'not sent while a '.$check.' runs; the first run after the check sends the changes';
	zfsmLog($said, LOG_NOTICE);
	zfsmJobTold('skipped');
	$run['notify']('ZFS Replication', zfsmNotifyText($said), 'skipped');
	return 0;
}

// A run of the newest snapshot (Sends) to a copy that holds it: no problem, told as 'unchanged' unless a step it carried on before says more; exit code 0.
function zfsmReplicateNothing($run, $why, $first) {
	$said = 'Replication of '.$run['dataset'].' to '.$run['to'].' not started: '.$why;
	zfsmLog($said, LOG_NOTICE);
	$run['notify']('ZFS Replication', ...zfsmReplicateTold($first, zfsmNotifyText($said), $first[0] === '' ? 'unchanged' : 'normal'));
	return 0;
}

// As zfsmReplicateNotStarted, naming the datasets $run made (zfsmReplicateMade); it removes only the snapshot taken for it, which nothing has used.
function zfsmReplicateRefused($run, $made, $why, $first) {
	if ($run['take']) runProcess('zfs', array('destroy', $run['dataset'].'@'.$run['snapshot']));
	return zfsmReplicateNotStarted($run, zfsmReplicateMade($made, $why), $first);
}

// $text naming the datasets a run made to hold the copy (zfsmReplicateLevels), which stay.
function zfsmReplicateMade($made, $text) {
	return $made === array() ? $text : rtrim($text, '.').'. Made to hold the copy: '.implode(', ', $made).(substr($text, -1) === '.' ? '.' : '');
}

// $run's lock (zfsmReplicateLock), or the run's exit code without it: 0 when another run holds it and this one isn't scheduled, else 1, told why.
function zfsmReplicateLockFor($run) {
	$schedule = $run['schedule'];
	$lock_file = zfsmJobLockFile($run['dataset'], 'replicate');
	if ($lock_file === null) return zfsmReplicateNotStarted($run, zfsmDatasetMissing($run['dataset']) === true ? 'it no longer exists'.(isset($schedule['gone']) ? '; '.$schedule['gone'] : '') : 'its guid could not be read');
	$lock = zfsmReplicateLock($lock_file, $schedule);
	if ($lock === null) return zfsmReplicateNotStarted($run, 'its lock file could not be opened');
	// No page starts a scheduled run again: one that waited in vain is a problem.
	$waited = (int)ceil(($schedule['wait'] ?? 0) / 60);
	if ($lock === false && $schedule !== null) return zfsmReplicateNotStarted($run, zfsmJobStopping() ? ZFSM_JOBS_STOP_WHY : 'another replication of this dataset was still running'.($waited > 0 ? ' after this run waited '.$waited.' minute(s) for it' : ', and this run had no time left to wait for it').'. Nothing was sent. The next run tries again');
	// Another run holds it: two starts at once leave one replication, and that one sends the notification.
	if ($lock === false) {
		zfsmLog('Replication of '.$run['dataset'].' to '.$run['to'].' not started: another replication of this dataset is running', LOG_NOTICE);
		return 0;
	}
	if (zfsmJobStopNow()) {
		zfsmJobUnlock($lock);
		return zfsmReplicateNotStarted($run, ZFSM_JOBS_STOP_WHY);
	}
	return $lock;
}

// $run's sends with the plan's $with (zfsmReplicatePlan); its exit code. A schedule's go on until the snapshot the run is for lands ('own'): after a
// stopped run it carried on, and with Sends 'all' after each older one. Only the last step prunes and notifies.
function zfsmReplicatePasses($run, $made, $with) {
	$schedule = $run['schedule'];
	$first = array('', 'normal', 0);
	$news = false;
	$told = array();
	while (true) {
		// A stop since the lock (zfsmJobStopNow) or during a first pass that landed: no pass begins, and a snapshot the run took goes.
		if (zfsmJobStopping()) return zfsmReplicateRefused($run, $made, ZFSM_JOBS_STOP_WHY, $first);
		$plan = zfsmReplicatePlan($run['dataset'], $run['snapshot'], $run['dest'], $with);
		if ($plan['held'] ?? false) return zfsmReplicateNothing($run, $plan['error'], $first);
		if (!$plan['can_proceed']) return zfsmReplicateRefused($run, $made, $plan['error'], $first);
		// Each pass plans the ones it has not come past again.
		$twins = array_diff($plan['twins'] ?? array(), $told);
		$told = array_merge($told, $twins);
		if ($twins) $first = array_replace($first, zfsmReplicateTold(array_slice($first, 0, 2), zfsmReplicaTwinsSaid($run, $twins), 'warning'));
		$before = zfsmReplicateAside($plan, $run['dataset'], $with['target']);
		if ($before === '') $before = zfsmReplicateRollBack($plan, $run['dataset'], $with['target']);
		if ($before !== '') return zfsmReplicateRefused($run, $made, $before, $first);
		// Said once: it closes the pipe it says it on (zfsmJobStarted).
		if ($run['started'] !== null) $run['started']();
		$run['started'] = null;
		// Holds go by the copy, so a run by hand carries on a scheduled one and takes its holds off.
		list($code, $text, $type) = zfsmReplicateSent($plan, $run['dataset'], $run['snapshot'], $run['take'], $with['target'], zfsmKeepTag($run['server'], $run['dest']), $schedule !== null);
		$text = zfsmReplicateRolledAfter($plan, zfsmReplicateAsideAfter($plan, $run['dataset'], $with['target'], $code, $text));
		$news = $news || $plan['replace'] !== null || $plan['rollback'] !== null;
		if ($code === 0 && $plan['snapshot'] !== $plan['own'] && ($schedule !== null || $with['sends'] === 'all')) {
			// The last step says the first of these that warned or changed the copy.
			if ($first[1] === 'normal' && ($type !== 'normal' || $plan['replace'] !== null || $plan['rollback'] !== null)) $first = array_replace($first, zfsmReplicateTold(array_slice($first, 0, 2), $text, $type));
			if ($with['sends'] === 'all') $first[2]++;
			continue;
		}
		list($text, $type) = zfsmKeepAfter($code, $run['dataset'], $plan, $run['keep'], $run['tag'], $run['to'], $text, $type, $schedule['copy_keeps'] ?? null, $with['target']);
		list($text, $type) = zfsmReplicateTold($first, zfsmReplicateMade($made, $text), $type);
		// One that made datasets, replaced the copy or rolled it back is news, told even while its schedule works, unless Off (zfsmScheduleNotifier).
		$run['notify']('ZFS Replication', $text, $type, $made !== array() || $news);
		return $code;
	}
}

// Renames aside the copy $plan replaces (zfsmReplicaPlanReplace) on $target: '' when done or none, else why not.
function zfsmReplicateAside($plan, $zdataset, $target) {
	if ($plan['replace'] === null) return '';
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	$renamed = zfsmReplicaTargetZfs($target, array('rename', $plan['dest'], $plan['replace']));
	if (($renamed['code'] ?? 1) !== 0) return $where.' could not be renamed to '.$plan['replace'].', so it is not replaced: '.zfsmKeepError($renamed, 'zfs rename failed');
	$why = $plan['newer'] !== '' ? 'held a newer snapshot than the one sent' : 'no longer matched';
	zfsmLog('Replication of '.$zdataset.' to '.$where.' replaces the copy, which '.$why.'; the old copy is now '.$plan['replace'], LOG_NOTICE);
	return '';
}

// $text of a send in place of a copy renamed aside on $target, saying where that copy is; it goes back unless the send left a copy at its
// name. Unread there, the rename back is tried: zfs refuses a name that is taken.
function zfsmReplicateAsideAfter($plan, $zdataset, $target, $code, $text) {
	if ($plan['replace'] === null) return $text;
	$on = zfsmReplicaTargetOn($target);
	$now = rtrim($text, '.').'. The old copy is now '.$plan['replace'].$on;
	if ($code === 0) return $now.': destroy it when you no longer need it.';
	// A run that stopped part-way left its copy there, which the next run carries on.
	if (zfsmReplicaTargetMissing($target, $plan['dest'])[0] === false) return $now.'.';
	$back = zfsmReplicaTargetZfs($target, array('rename', $plan['replace'], $plan['dest']));
	if (($back['code'] ?? 1) !== 0) return $now.', as renaming it back failed: '.zfsmNotifyText(zfsmKeepError($back, 'zfs rename failed')).'.';
	zfsmLog('Replication of '.$zdataset.' to '.$plan['dest'].$on.' failed, so the old copy is back at '.$plan['dest'], LOG_NOTICE);
	return rtrim($text, '.').'. The old copy is back at '.$plan['dest'].$on.'.';
}

// Rolls $plan's copy on $target back to the snapshot zfsmReplicaPlanRoll found, while that is still the one read (by guid): '' when done or
// none, else why not. -r destroys the copy's newer snapshots, and any bookmark newer there (here, zfsmReplicateRollCarry first).
function zfsmReplicateRollBack($plan, $zdataset, $target) {
	if ($plan['rollback'] === null) return '';
	$where = zfsmReplicaTargetWhere($target, $plan['dest']);
	$point = $plan['dest'].'@'.$plan['rollback']['to'];
	$failed = $where.' could not be rolled back to '.$plan['rollback']['to'].': ';
	$guid = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'value', 'guid', $point));
	if (($guid['code'] ?? 1) !== 0) return $failed.zfsmKeepError($guid, 'its guid could not be read');
	if (trim((string)$guid['output']) !== $plan['rollback']['guid']) return $failed.'another snapshot has its name now';
	$carried = $target['server'] === '' ? zfsmReplicateRollCarry($plan['dest'], $plan['rollback']['to']) : '';
	if ($carried !== '') return $failed.$carried;
	$rolled = zfsmReplicaTargetZfs($target, array('rollback', '-r', $point));
	if (($rolled['code'] ?? 1) !== 0) return $failed.zfsmKeepError($rolled, 'zfs rollback failed');
	zfsmLog('Replication of '.$zdataset.' to '.$where.' rolls the copy back to '.$plan['rollback']['to'].', destroying '.$plan['rollback']['gone'].', which this dataset does not have', LOG_NOTICE);
	return '';
}

// Before the copy $zdest here rolls back to $to: each copy made of it whose mark there (zfsmReplicaMarkKey) the rollback destroys gets Make
// Permanent's mark (zfsmReplicaRollName) at $to, unless one at or before $to stays, so that copy may roll back too. '' or why not.
function zfsmReplicateRollCarry($zdest, $to) {
	$marks = zfsmReplicaMarks($zdest);
	if ($marks === null) return 'its snapshots and bookmarks could not be read';
	$txg = array_column($marks, 'txg', 'name');
	$at = $txg[$zdest.'@'.$to] ?? null;
	if ($at === null) return $zdest.'@'.$to.' is gone';
	foreach ($marks as $mark) {
		$key = zfsmReplicaMarkKey($mark['name']);
		$name = $key === null ? '' : zfsmReplicaRollName($zdest, $key);
		if ($name === '' || $mark['txg'] <= $at || ($txg[$name] ?? PHP_INT_MAX) <= $at) continue;
		// One by that name the rollback destroys goes first: zfs makes no second bookmark of a name.
		$gone = isset($txg[$name]) ? runProcess('zfs', array('destroy', $name)) : array('code' => 0);
		if (($gone['code'] ?? 1) !== 0) return zfsmCommandError($gone, 'zfs destroy failed');
		$made = runProcess('zfs', array('bookmark', $zdest.'@'.$to, $name));
		if (($made['code'] ?? 1) !== 0) return zfsmCommandError($made, 'zfs bookmark failed');
		$txg[$name] = $at;
	}
	return '';
}

// $text of a send after zfsmReplicateRollBack, saying what that destroyed on the copy.
function zfsmReplicateRolledAfter($plan, $text) {
	if ($plan['rollback'] === null) return $text;
	return rtrim($text, '.').'. The copy was first rolled back to '.$plan['rollback']['to'].', destroying '.$plan['rollback']['gone'].'.';
}

// A run's last step's $text and $type, with what an earlier one had to say ($first: its text, its type, how many older snapshots
// landed before); a last step with a problem goes first, so a notification cut short still says it.
function zfsmReplicateTold($first, $text, $type) {
	if (($first[2] ?? 0) > 0) $text = rtrim($text, '.').'. Before it, '.$first[2].' older snapshot(s) were sent.';
	if ($first[0] === '') return array($text, $type);
	if ($type === 'normal') return array(rtrim($first[0], '.').'. '.$text, $first[1]);
	return array(rtrim($text, '.').'. Before it: '.$first[0], $type);
}

// zfsmJobLock of $lock_file, waiting out another run up to $schedule's 'wait' seconds; its 'waited' is told how long.
function zfsmReplicateLock($lock_file, $schedule) {
	$lock = zfsmJobLock($lock_file);
	$since = time();
	for ($until = $since + ($schedule['wait'] ?? 0); $lock === false && time() < $until && !zfsmJobStopping(); $lock = zfsmJobLock($lock_file)) sleep(max(1, min(10, $until - time())));
	if (isset($schedule['waited'])) $schedule['waited'](time() - $since);
	return $lock;
}

// One plan of zfsmRunReplicate's sent, with its log lines and the row's progress: array(0 when it landed, its notification's text and type).
// $tag: the copy's (zfsmKeepTag), whose holds each run puts on before its send and a landed one takes off. $scheduled: a schedule's.
function zfsmReplicateSent($plan, $zdataset, $snapshot, $take, $target, $tag, $scheduled = false) {
	$plan['size'] = zfsmReplicateEstimate($plan);
	$plan['restart'] = $plan['origin'] !== null && zfsmReplicaCloneTwin($plan['base']);
	$what = $plan['snapshot'].' to '.zfsmReplicaTargetWhere($target, $plan['dest']);
	$how = $plan['mode'] === 'resume' ? ' (carried on from where it stopped)' : ($plan['base'] !== null ? ' (changes since '.$plan['since'].')' : ' (in full)');
	zfsmLog('Replication of '.$what.$how.' started: zfs '.implode(' ', zfsmReplicateSendArgs($plan)).' | '.zfsmReplicaTargetReceiveText($target, $plan), LOG_NOTICE);
	zfsmCopyProgress('replicate_start', array('dataset' => $zdataset, 'total' => $plan['size']));
	$held = zfsmKeepHold($plan, $tag);
	// Read as the send starts: the copy gets the note as it was then, whatever a rename or change during the send does.
	$notes = zfsmSnapshotNotes($zdataset, false);
	try {
		$result = zfsmReplicateStream($plan, $zdataset, $target);
	} finally {
		zfsmCopyProgress('replicate_stop', array('dataset' => $zdataset));
	}
	if ($result['code'] !== 0) {
		// A send that ends during an array stop (zfsmJobsStop) is the stop's: a notice, which nothing notifies (zfsnotify).
		$stopping = zfsmJobStopping();
		$why = $stopping ? ZFSM_JOBS_STOP_WHY : rtrim($result['errors'] !== '' ? $result['errors'] : 'exit code '.$result['code'], '.');
		list($token) = zfsmReplicaTargetToken($target, $plan['dest']);
		// Only a copy read as holding no token, after a failure the other end saw or a send of another one, frees the snapshot this run took.
		$lost = ($result['lost'] ?? false) && $plan['snapshot'] === $zdataset.'@'.$snapshot;
		$then = zfsmReplicateFailedThen($why, $token, $take, $lost, $stopping, $scheduled);
		// Before the snapshot it took goes, which its hold would refuse. Without a bookmark the hold on the copy's newest stays, as below.
		$unheld = zfsmKeepStopped($zdataset, $tag, $token, $held, $snapshot === '' && !$plan['marked'] ? $plan['snapshot'] : null);
		if ($take && $token === '' && !$lost) runProcess('zfs', array('destroy', $zdataset.'@'.$snapshot));
		$verb = $stopping ? ' stopped: ' : ' failed: ';
		zfsmLog('Replication of '.$what.$how.$verb.$why.($stopping ? $then.$unheld : ($unheld !== '' ? '.'.$unheld : '')), $stopping ? LOG_NOTICE : LOG_ERR);
		return array(1, 'Replication of '.$what.$verb.zfsmNotifyText($why).$then.($unheld !== '' ? ' '.zfsmNotifyText($unheld) : ''), 'warning');
	}
	$marked = zfsmReplicaMark($zdataset, $plan);
	$unmarked = $marked === '' ? '' : 'The bookmark for the next run could not be made: '.rtrim($marked, '.').'. The next run needs the snapshot of this run to send only the changes';
	// Without its bookmark a copy of the newest snapshot (Sends; $snapshot '') is known as made here by its hold (zfsmScheduleSendsOnto), so that stays until the next lands.
	$stays = $unmarked !== '' && $snapshot === '' ? $plan['snapshot'] : null;
	$note = implode('. ', array_filter(array($unmarked, zfsmReplicaTargetHeld($target, $plan), $plan['holder'] ? zfsmReplicaHolderClear($target, $plan['dest']) : '', zfsmReplicaNoteCarry($target, $plan, $zdataset, $notes), zfsmKeepRelease($zdataset, $tag, $stays),
		zfsmReplicaRollDrop($plan)), 'strlen'));
	zfsmLog('Replication of '.$what.' finished'.$how.'.'.($note !== '' ? ' '.$note.'.' : ''), LOG_NOTICE);
	return array(0, 'Replication of '.$what.' finished'.$how.'.'.($note !== '' ? ' '.zfsmNotifyText($note.'.') : ''), $note === '' ? 'normal' : 'warning');
}

// What a failed send's notification says after why ($why): whether it carries on from where it stopped ($token, zfsmReplicaTargetToken's)
// and keeps the snapshot it took ($take), or what to do about a copy that changed after its newest snapshot (wiki Warnings).
function zfsmReplicateFailedThen($why, $token, $take, $lost, $stopping, $scheduled) {
	if ($token === null) return '. Whether it can carry on from where it stopped could not be read.'.($take ? ' The snapshot it took stays for the next try.' : '');
	if ($token !== '') return $stopping && $scheduled ? '. The next run carries on from where it stopped.' : '. Replicate it again to carry on from where it stopped.';
	if ($take && $lost) return '; the copy there may hold it already, so the snapshot it took is kept.';
	if (preg_match('/^cannot receive incremental stream: destination .+ has been modified$/', $why) !== 1) return '.';
	return '. The copy changed after its newest snapshot, usually because a newer one was deleted from it. Roll the copy back to its newest snapshot'
		.($scheduled ? ', and the next run sends the changes.' : ', then replicate again.');
}
