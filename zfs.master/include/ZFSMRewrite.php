<?php
// zfs rewrite (OpenZFS 2.4+) writes a dataset's files again in place, so changed compression, checksum, dedup and copies apply to them.

// Older OpenZFS answers "unrecognized command" instead of the usage line.
function zfsmRewriteAvailable() {
	return strpos(runProcess('zfs', array('rewrite'))['output'] ?? '', 'rewrite [') !== false;
}

// The mountpoint whose files are rewritten, or a string saying why this dataset can't be.
function zfsmRewriteTarget($zdataset) {
	if (!zfsmDatasetExists($zdataset, 'filesystem')) return 'Only an existing filesystem dataset has files to rewrite';
	$pool = explode('/', $zdataset, 2)[0];
	if (getDatasetProperty($pool, $zdataset, 'mounted') !== 'yes') return 'The dataset is not mounted, so its files can\'t be reached';
	if (getDatasetProperty($pool, $zdataset, 'readonly') === 'on') return 'The dataset is Read Only, so its files can\'t be rewritten';
	$mountpoint = getDatasetProperty($pool, $zdataset, 'mountpoint');
	if (!is_string($mountpoint) || strncmp($mountpoint, '/', 1) !== 0 || !is_dir($mountpoint)) return 'The dataset has no mountpoint to reach its files';
	return array($mountpoint);
}

// The pool's physical_rewrite feature, which -P needs: 'active' once a -P rewrite has run, 'enabled' before, '' where -P can't be used.
// A first -P makes it active for good, and OpenZFS before 2.4 (Unraid before 7.3) can then import the pool read-only only.
function zfsmRewriteFeature($pool) {
	$state = zfsmPoolFeature($pool, 'physical_rewrite');
	return in_array($state, array('enabled', 'active'), true) ? $state : '';
}

// What the confirm dialog says before a rewrite starts.
function zfsmRewritePreview($zdataset) {
	$target = zfsmRewriteTarget($zdataset);
	if (!is_array($target)) return array('can_proceed' => false, 'error' => $target);
	if (!zfsmRewriteAvailable()) return array('can_proceed' => false, 'error' => 'zfs rewrite needs OpenZFS 2.4 or later');
	$lock_file = zfsmJobLockFile($zdataset, 'rewrite');
	if ($lock_file === null) return array('can_proceed' => false, 'error' => 'The dataset\'s guid could not be read');
	if (zfsmJobRunning($lock_file)) return array('can_proceed' => false, 'error' => 'A rewrite of this dataset is already running');
	$pool = explode('/', $zdataset, 2)[0];
	$held = getDatasetProperty($pool, $zdataset, 'usedbysnapshots');
	return array('can_proceed' => true, 'physical_feature' => zfsmRewriteFeature($pool), 'snapshot_space' => is_numeric($held) ? (int)$held : null);
}

// Starts scripts/rewrite.php in the background (zfsmStartJob); -P only when asked.
function zfsmStartRewrite($zdataset, $physical) {
	$preview = zfsmRewritePreview($zdataset);
	if (!$preview['can_proceed']) return zfsmFailure($zdataset, $preview['error']);
	if ($physical && $preview['physical_feature'] === '') return zfsmFailure($zdataset, 'The pool\'s physical_rewrite feature is not enabled, so birth times can\'t be kept');
	list($state, $why) = zfsmStartJob('rewrite.php', array_merge(array($zdataset), $physical ? array('physical') : array()), zfsmJobLockFile($zdataset, 'rewrite'));
	if ($state === 'started') return array('succeeded' => array($zdataset => 'Rewrite started; a notification says when it is done'), 'failed' => array());
	return zfsmFailure($zdataset, $state === 'running' ? 'A rewrite of this dataset is already running' : 'The rewrite could not be started'.($why !== '' ? ': '.$why : ''));
}

// Runs zfs rewrite -v: each line on stdout is a file done; one on stderr that names a path is a file, or a folder with all in it, that it
// goes on past; any other sets 'ended', as it may have ended it. stdbuf (Unraid's coreutils) as zfs never flushes: its lines would come 4 KiB at a time.
function zfsmRewriteFiles($args, $zdataset) {
	$zfs = zfsmCommandPath('zfs');
	if ($zfs === null) return array('code' => 127, 'signal' => 0, 'files' => 0, 'failed' => 0, 'ended' => false, 'errors' => 'zfs must come from ZFSM_TEST_BIN_DIR in a test');
	$stdbuf = zfsmToolPath('stdbuf');
	$pipes = array();
	$process = @proc_open(array_merge($stdbuf === null ? array() : array($stdbuf, '-oL'), array($zfs), $args), array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return array('code' => -1, 'signal' => 0, 'files' => 0, 'failed' => 0, 'ended' => false, 'errors' => 'Unable to start zfs');
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);
	$files = $failed = 0;
	$errors = $part = '';
	$other = 0;
	$reported = microtime(true);
	$ended = false;
	while (true) {
		// zfsmJobsStop may have looked before zfs started.
		if (!$ended && zfsmJobStopping()) $ended = proc_terminate($process);
		$open = array_values(array_filter(array($pipes[1], $pipes[2]), function($pipe) { return !feof($pipe); }));
		if (!$open) break;
		$write = $except = null;
		if (@stream_select($open, $write, $except, 1) === false) {
			// SIGUSR1 (zfsmJobStoppable) ends the wait: zfs may have more to say.
			if (zfsmJobStopping()) continue;
			break;
		}
		foreach ($open as $pipe) {
			$chunk = (string)fread($pipe, 65536);
			if ($pipe === $pipes[1]) {
				$files += substr_count($chunk, "\n");
				continue;
			}
			$lines = explode("\n", $part.$chunk);
			$part = array_pop($lines);
			$past = count(preg_grep('~^(?:failed to (?:open|rewrite|opendir|stat)|path too long) /~', $lines));
			$failed += $past;
			$other += count($lines) - $past;
			if (strlen($errors) < ZFSM_KEEP_OUTPUT) $errors .= substr($chunk, 0, ZFSM_KEEP_OUTPUT - strlen($errors));
		}
		if (microtime(true) - $reported >= 2) {
			zfsmCopyProgress('rewrite_progress', array('dataset' => $zdataset, 'files' => $files));
			$reported = microtime(true);
		}
	}
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = zfsmProcessEnd($process);
	return array('code' => $status['exitcode'], 'signal' => $status['signaled'] ? $status['termsig'] : 0, 'files' => $files, 'failed' => $failed, 'ended' => $other > 0, 'errors' => trim($errors));
}

// How a rewrite that did not go well ended: 'finished' only when every error names a file or folder, as zfs goes on past those and any other may have ended it.
function zfsmRewriteFailed($result, $done) {
	$early = $result['signal'] !== 0 || $result['ended'] || $result['failed'] === 0;
	$why = array_filter(array($result['signal'] !== 0 ? 'signal '.$result['signal'].' ended zfs rewrite' : '', zfsmNotifyText($result['errors'])), 'strlen');
	return ($early ? ' failed after ' : ($result['files'] === 0 ? ' failed: ' : ' finished: ')).$done
		.($result['failed'] === 0 ? '' : ', '.$result['failed'].($result['failed'] === 1 ? ' file or folder not' : ' files or folders not')).': '.(implode('. ', $why) ?: 'zfs rewrite exit code '.$result['code']);
}

// The background run: one per dataset at a time, its progress on the row, a notification at the end, or saying why it didn't start; one an array
// stop ends is told too (zfsmNotifySend), as nothing carries it on. $started runs once the lock is held, before zfs rewrite.
function zfsmRunRewrite($zdataset, $physical, $started = null) {
	$not_started = function($why) use ($zdataset) {
		zfsmLog('Rewrite of '.$zdataset.' not started: '.$why);
		zfsmNotifySend('ZFS Dataset Rewrite', 'Rewrite of '.$zdataset.' not started: '.zfsmNotifyText($why), '', 'warning');
		return 1;
	};
	$target = zfsmRewriteTarget($zdataset);
	if (!is_array($target)) return $not_started($target);
	$pool = explode('/', $zdataset, 2)[0];
	if ($physical && zfsmRewriteFeature($pool) === '') return $not_started('the pool\'s physical_rewrite feature is not enabled');
	$lock_file = zfsmJobLockFile($zdataset, 'rewrite');
	if ($lock_file === null) return $not_started('its guid could not be read');
	$lock = zfsmJobLock($lock_file);
	if ($lock === null) return $not_started('its lock file could not be opened');
	// Another run holds it: two starts at once leave one rewrite, and that one sends the notification.
	if ($lock === false) return 0;
	if (zfsmJobStopNow()) {
		zfsmJobUnlock($lock);
		return $not_started(ZFSM_JOBS_STOP_WHY);
	}
	$args = array_merge(array('rewrite', '-r', '-x', '-v'), $physical ? array('-P') : array(), array($target[0]));
	if ($started !== null) $started();
	zfsmLog('Rewrite of '.$zdataset.' started: zfs '.implode(' ', $args), LOG_NOTICE);
	zfsmCopyProgress('rewrite_start', array('dataset' => $zdataset));
	try {
		$result = zfsmRewriteFiles($args, $zdataset);
	} finally {
		zfsmCopyProgress('rewrite_stop', array('dataset' => $zdataset));
		zfsmJobUnlock($lock);
	}
	$done = $result['files'].' file'.($result['files'] === 1 ? '' : 's').' rewritten';
	if ($result['code'] === 0 && $result['signal'] === 0) {
		zfsmLog('Rewrite of '.$zdataset.' finished: '.$done, LOG_NOTICE);
		zfsmNotifySend('ZFS Dataset Rewrite', 'Rewrite of '.$zdataset.' finished: '.$done, '', 'normal');
		return 0;
	}
	// A signal ends zfs rewrite between two transactions (OpenZFS zfs_rewrite): every file keeps its data.
	if (zfsmJobStopping()) {
		$said = 'Rewrite of '.$zdataset.' stopped: '.ZFSM_JOBS_STOP_WHY.'. Start it again once the array is up: it begins with the first file'
			.($result['errors'] !== '' ? '. Before the stop: '.zfsmNotifyText($result['errors']) : '');
		zfsmLog($said, LOG_NOTICE);
		zfsmNotifySend('ZFS Dataset Rewrite', $said, '', 'warning');
		return 1;
	}
	$said = 'Rewrite of '.$zdataset.zfsmRewriteFailed($result, $done);
	zfsmLog($said);
	zfsmNotifySend('ZFS Dataset Rewrite', $said, '', 'warning');
	return 1;
}
