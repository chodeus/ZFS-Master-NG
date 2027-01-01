<?php
// zfs rewrite (OpenZFS 2.4+) writes the files of a dataset, or of a folder in one, again in place, so changed compression, checksum, dedup
// and copies apply to them. $what names either: a folder by its path, as no dataset's name starts with /.

// How many bytes of paths and reasons a rewrite keeps of what it could not do, in RAM until its next rewrite or a reboot.
define('ZFSM_REWRITE_LIST', 1048576);
// From this size on a file counts with the space it takes (zfsmRewriteTotal).
define('ZFSM_REWRITE_BIG', 1 << 30);

// Older OpenZFS answers "unrecognized command" instead of the usage line.
function zfsmRewriteAvailable() {
	return strpos(runProcess('zfs', array('rewrite'))['output'] ?? '', 'rewrite [') !== false;
}

// The dataset that holds $what and the folder whose files are rewritten, or a string saying why they can't be.
function zfsmRewriteTarget($what) {
	$folder = strncmp($what, '/', 1) === 0 ? zfsmDirectoryTarget($what) : null;
	if (is_string($folder)) return $folder;
	$zdataset = $folder === null ? $what : $folder['holder'];
	if ($zdataset === null) return 'Directory is outside a mounted ZFS filesystem';
	if (!zfsmDatasetExists($zdataset, 'filesystem')) return 'Only an existing filesystem dataset has files to rewrite';
	$pool = explode('/', $zdataset, 2)[0];
	if (getDatasetProperty($pool, $zdataset, 'mounted') !== 'yes') return 'The dataset is not mounted, so its files can\'t be reached';
	if (getDatasetProperty($pool, $zdataset, 'readonly') === 'on') return 'The dataset is Read Only, so its files can\'t be rewritten';
	$mountpoint = getDatasetProperty($pool, $zdataset, 'mountpoint');
	if (!is_string($mountpoint) || strncmp($mountpoint, '/', 1) !== 0 || !is_dir($mountpoint)) return 'The dataset has no mountpoint to reach its files';
	if ($folder === null) return array($zdataset, $mountpoint);
	// zfsmDirectoryTarget gives a folder something is mounted at to the dataset above it.
	if (@stat($folder['path'])['dev'] !== @stat($mountpoint)['dev']) return 'Another file system is mounted at this folder, so its files are not the dataset\'s';
	return array($zdataset, $folder['path']);
}

// What the rewrite that holds the dataset's lock rewrites (zfsmRunRewrite writes it there); '' when none does.
function zfsmRewriteRunning($lock_file) {
	return zfsmJobRunning($lock_file) ? ((string)@file_get_contents($lock_file) ?: 'this dataset') : '';
}

function zfsmRewriteBusy($lock_file) {
	$what = zfsmRewriteRunning($lock_file);
	return $what === '' ? '' : 'A rewrite of '.$what.' is already running';
}

// Why $source (zfsmDirectoryTarget) can't move to another path now: a rewrite would not find its files there, and leave them out without a word. '' when it can.
function zfsmRewriteHolds($source) {
	$lock_file = zfsmJobLockFile($source['holder'] ?? '', 'rewrite');
	$what = $lock_file === null ? '' : zfsmRewriteRunning($lock_file);
	$path = $source['path'].'/';
	if ($what === '' || ($what[0] === '/' && !zfsmStartsWith($what.'/', $path) && !zfsmStartsWith($path, $what.'/'))) return '';
	return 'A rewrite of '.$what.' is running and would miss the files in this folder. Try again once it is done';
}

// The pool's physical_rewrite feature, which -P needs: 'active' once a -P rewrite has run, 'enabled' before, '' where -P can't be used.
// A first -P makes it active for good, and OpenZFS before 2.4 (Unraid before 7.3) can then import the pool read-only only.
function zfsmRewriteFeature($pool) {
	$state = zfsmPoolFeature($pool, 'physical_rewrite');
	return in_array($state, array('enabled', 'active'), true) ? $state : '';
}

// Why no rewrite of $what can start now; '' when one can.
function zfsmRewriteRefusal($what, $lock_file) {
	$target = zfsmRewriteTarget($what);
	if (!is_array($target)) return $target;
	if (!zfsmRewriteAvailable()) return 'zfs rewrite needs OpenZFS 2.4 or later';
	return $lock_file === null ? 'The dataset\'s guid could not be read' : zfsmRewriteBusy($lock_file);
}

// What the confirm dialog says before a rewrite starts. The last one is there when none can start too: its notification sends the user here.
function zfsmRewritePreview($what) {
	$folder = strncmp($what, '/', 1) === 0;
	$zdataset = $folder ? (zfsmDirectoryTarget($what)['holder'] ?? '') : $what;
	$lock_file = zfsmJobLockFile($zdataset, 'rewrite');
	$last = $lock_file === null ? null : zfsmRewriteLast($lock_file, $what);
	$refused = zfsmRewriteRefusal($what, $lock_file);
	if ($refused !== '') return array('can_proceed' => false, 'error' => $refused, 'last' => $last);
	$pool = explode('/', $zdataset, 2)[0];
	$held = getDatasetProperty($pool, $zdataset, 'usedbysnapshots');
	return array('can_proceed' => true, 'dataset' => $zdataset, 'folder' => $folder, 'physical_feature' => zfsmRewriteFeature($pool), 'snapshot_space' => is_numeric($held) ? (int)$held : null, 'last' => $last);
}

// Where the last rewrite of $what is kept, beside the lock of its dataset.
function zfsmRewriteLastFile($lock_file, $what) {
	return substr($lock_file, 0, -strlen('.lock')).($what[0] === '/' ? '-'.md5($what) : '').'.json';
}

// The last rewrite as zfsmRewriteRun kept it, its time as Unraid shows one; null when none is kept.
function zfsmRewriteLast($lock_file, $what) {
	$last = json_decode((string)@file_get_contents(zfsmRewriteLastFile($lock_file, $what)), true);
	return is_array($last) ? array('at_text' => zfsmTime($last['at'])) + $last : null;
}

// Starts scripts/rewrite.php in the background (zfsmStartJob); -P only when asked.
function zfsmStartRewrite($what, $physical) {
	$preview = zfsmRewritePreview($what);
	if (!$preview['can_proceed']) return zfsmFailure($what, $preview['error']);
	if ($physical && $preview['physical_feature'] === '') return zfsmFailure($what, 'The pool\'s physical_rewrite feature is not enabled, so birth times can\'t be kept');
	$lock_file = zfsmJobLockFile($preview['dataset'], 'rewrite');
	list($state, $why) = zfsmStartJob('rewrite.php', array_merge(array($what), $physical ? array('physical') : array()), $lock_file);
	if ($state === 'started') return array('succeeded' => array($what => 'Rewrite started; a notification says when it is done'), 'failed' => array());
	return zfsmFailure($what, ($state === 'running' ? zfsmRewriteBusy($lock_file) : '') ?: 'The rewrite could not be started'.($why !== '' ? ': '.$why : ''));
}

// What a line of zfs rewrite's errors says it could not do, as its path and why; null for any other line.
function zfsmRewriteMiss($line) {
	if (preg_match('~^path too long (/.*)$~D', $line, $found) === 1) return array($found[1], 'The path is too long');
	if (preg_match('~^failed to (open|rewrite|opendir|stat) (/.*): ([^:]+)$~D', $line, $found) !== 1) return null;
	return array($found[2], $found[3].($found[1] === 'opendir' ? ', so nothing in this folder was rewritten' : ''));
}

// Adds each whole line of $text to $run, and returns the part of one at its end. A line that names a path is a file, or a folder with all in
// it, that zfs went on past (one gone since it read the folder was not left out); any other may have ended it.
function zfsmRewriteErrors($text, &$run) {
	$lines = explode("\n", $text);
	$part = array_pop($lines);
	foreach ($lines as $line) {
		$miss = zfsmRewriteMiss($line);
		if ($miss === null) {
			if (strlen($run['errors']) < ZFSM_KEEP_OUTPUT) $run['errors'] .= substr($line, 0, ZFSM_KEEP_OUTPUT)."\n";
		} elseif ($miss[1] === 'No such file or directory') {
			$run['gone']++;
		} else {
			$run['failed']++;
			$run['bytes'] += zfsmRewriteBytes($miss[0], $run);
			$run['listed'] += strlen($miss[0].$miss[1]);
			if ($run['listed'] <= ZFSM_REWRITE_LIST) $run['list'][] = $miss;
		}
	}
	return $part;
}

// The process of $command, $pipes as proc_open fills them; null when it did not start, as none does once the array stops.
function zfsmRewriteStart($command, $spec, &$pipes) {
	$process = zfsmJobStopping() ? false : @proc_open($command, $spec, $pipes, null, null, array('bypass_shell' => true));
	return is_resource($process) ? $process : null;
}

// Runs $command to its end, or to an array stop's: $take gets each chunk it prints (1) or errors with (2), and $tell its pid every 2
// seconds. proc_get_status's last answer; null when it did not start.
function zfsmRewriteCommand($command, $take, $tell) {
	$pipes = array();
	$process = zfsmRewriteStart($command, array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	if ($process === null) return null;
	$pid = proc_get_status($process)['pid'];
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	stream_set_blocking($pipes[2], false);
	$told = microtime(true);
	$ended = false;
	while (true) {
		// zfsmJobsStop may have looked before it started.
		if (!$ended && zfsmJobStopping()) $ended = proc_terminate($process);
		$open = array_values(array_filter(array($pipes[1], $pipes[2]), function($pipe) { return !feof($pipe); }));
		if (!$open) break;
		$write = $except = null;
		if (@stream_select($open, $write, $except, 1) === false) {
			// SIGUSR1 (zfsmJobStoppable) ends the wait: it may have more to say.
			if (zfsmJobStopping()) continue;
			break;
		}
		foreach ($open as $pipe) $take($pipe === $pipes[1] ? 1 : 2, (string)fread($pipe, 65536), $pid);
		if (microtime(true) - $told >= 2) {
			$tell($pid);
			$told = microtime(true);
		}
	}
	fclose($pipes[1]);
	fclose($pipes[2]);
	return zfsmProcessEnd($process);
}

// What zfs rewrite will go through in $folder, not into what is mounted there: 'bytes', 0 when they can't all be counted, and those of each file
// in 'big'. Such a file counts with the space it takes, as zfs reads no more of it: a VM's disk is often far bigger than what is in it.
function zfsmRewriteTotal($folder, $what) {
	$total = $none = array('bytes' => 0, 'big' => array());
	$files = 0;
	$part = '';
	$status = zfsmRewriteCommand(array(zfsmCommandPath('find'), $folder, '-ignore_readdir_race', '-xdev', '-name', '.zfs', '-prune', '-o', '-type', 'f', '-printf', '%s %b %p\0'),
		function($from, $chunk) use (&$total, &$files, &$part) {
			if ($from !== 1) return;
			$found = explode("\0", $part.$chunk);
			$part = array_pop($found);
			$files += count($found);
			foreach ($found as $file) {
				list($bytes, $blocks, $path) = explode(' ', $file, 3);
				if ($bytes >= ZFSM_REWRITE_BIG) $total['big'][$path] = $bytes = min((int)$bytes, $blocks * 512);
				$total['bytes'] += (int)$bytes;
			}
		}, function() use (&$files, $what) { zfsmCopyProgress('rewrite_count', array('dataset' => $what, 'files' => $files)); });
	return ($status['exitcode'] ?? 1) === 0 ? $total : $none;
}

// What a file zfs is done with counts for in the total.
function zfsmRewriteBytes($path, $run) {
	return $run['big'][$path] ?? (int)@filesize($path);
}

// The bytes the process has read from disks so far; 0 when that can't be read.
function zfsmRewriteReads($pid) {
	return preg_match('/^read_bytes: (\d+)$/m', (string)@file_get_contents(zfsmStatePath('/proc/'.$pid.'/io')), $found) === 1 ? (int)$found[1] : 0;
}

// How far a rewrite of $total bytes is after $seconds: the sizes of the files done with, and what is read of the one in work. All of it only
// at the end, which rewrite_stop says; the time left once 30 seconds tell its speed, and not when more files came than were counted.
function zfsmRewriteProgress($run, $reading, $total, $seconds) {
	if ($total === 0) return array('files' => $run['files']);
	$bytes = min($run['bytes'] + $reading, $total);
	return array('files' => $run['files'], 'bytes' => $bytes, 'total' => $total, 'percent' => min((int)floor($bytes / $total * 100), 99),
		'left' => $seconds < 30 || $bytes === 0 || $bytes === $total ? null : (int)round($seconds / $bytes * ($total - $bytes)));
}

// Runs zfs rewrite -v: each line on stdout is a file done, and zfsmRewriteErrors reads those on stderr. stdbuf (Unraid's coreutils) as zfs
// never flushes: into a pipe its lines would come 4 KiB at a time, the row's count with them.
function zfsmRewriteFiles($args, $what, $total) {
	$run = array('code' => -1, 'signal' => 0, 'files' => 0, 'bytes' => 0, 'big' => $total['big'], 'failed' => 0, 'gone' => 0, 'list' => array(), 'listed' => 0, 'errors' => '');
	$zfs = zfsmCommandPath('zfs');
	if ($zfs === null) return array('errors' => 'zfs must come from ZFSM_TEST_BIN_DIR in a test') + $run;
	$stdbuf = zfsmToolPath('stdbuf');
	$part = array(1 => '', 2 => '');
	$read = 0;
	$began = microtime(true);
	$take = function($from, $chunk, $pid) use (&$run, &$part, &$read) {
		$behind = $run['files'] + $run['failed'] + $run['gone'];
		if ($from === 2) {
			$part[2] = zfsmRewriteErrors($part[2].$chunk, $run);
		} else {
			$done = explode("\n", $part[1].$chunk);
			$part[1] = array_pop($done);
			$run['files'] += count($done);
			foreach ($done as $path) $run['bytes'] += zfsmRewriteBytes($path, $run);
		}
		if ($run['files'] + $run['failed'] + $run['gone'] > $behind) $read = zfsmRewriteReads($pid);
	};
	$status = zfsmRewriteCommand(array_merge($stdbuf === null ? array() : array($stdbuf, '-oL'), array($zfs), $args), $take, function($pid) use (&$run, &$read, $total, $began, $what) {
		zfsmCopyProgress('rewrite_progress', array('dataset' => $what) + zfsmRewriteProgress($run, max(zfsmRewriteReads($pid) - $read, 0), $total['bytes'], microtime(true) - $began));
	});
	if ($status === null) return array('errors' => 'Unable to start zfs') + $run;
	if ($part[2] !== '') zfsmRewriteErrors($part[2]."\n", $run);
	return array('code' => $status['exitcode'], 'signal' => $status['signaled'] ? $status['termsig'] : 0) + $run;
}

// How it ended: finished, stopped with the array, or failed. Files zfs could not do don't end it, though it exits with the last one's errno;
// when it could do none, it failed.
function zfsmRewriteEnded($run) {
	if ($run['signal'] === 0 && ($run['code'] === 0 || ($run['files'] > 0 && $run['errors'] === '' && $run['failed'] + $run['gone'] > 0))) return 'finished';
	return zfsmJobStopping() ? 'stopped' : 'failed';
}

// The bytes free to the dataset, as the Free column has them; null when that can't be read.
function zfsmFreeBytes($zdataset) {
	$free = getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'available');
	return is_numeric($free) ? (int)$free : null;
}

// Whether the pool wrote what is still in memory, within 60 seconds and before an array stop, which kills this run after 20. $tell runs every
// 2 seconds. A sync stuck in the kernel ignores even KILL, so this does not wait for its end.
function zfsmRewriteSettled($pool, $tell) {
	$null = array('file', '/dev/null', 'r+');
	$pipes = array();
	$process = zfsmRewriteStart(array(zfsmCommandPath('zpool'), 'sync', $pool), array($null, $null, $null), $pipes);
	if ($process === null) return false;
	for ($tick = 1; $tick <= 300 && !zfsmJobStopping(); $tick++) {
		usleep(200000);
		$status = proc_get_status($process);
		if (!$status['running']) return $status['exitcode'] === 0;
		if ($tick % 10 === 0) $tell();
	}
	proc_terminate($process, 9);
	return false;
}

// Runs zfs rewrite and keeps how it went for the dialog (zfsmRewriteLast): 'kept' is whether it could. No free space after a stop, which waits for this.
function zfsmRewriteRun($args, $what, $zdataset, $lock_file) {
	$file = zfsmRewriteLastFile($lock_file, $what);
	@unlink($file);
	$total = zfsmRewriteTotal(end($args), $what);
	$before = zfsmFreeBytes($zdataset);
	$run = zfsmRewriteFiles($args, $what, $total);
	$ended = zfsmRewriteEnded($run);
	$why = $run['signal'] !== 0 ? 'signal '.$run['signal'].' ended zfs rewrite' : (zfsmNotifyText(trim($run['errors'])) ?: ($run['failed'] > 0 ? '' : 'zfs rewrite exit code '.$run['code']));
	// ZFS counts the old blocks as free only once the pool has written what is still in memory.
	$settled = $before !== null && zfsmRewriteSettled(explode('/', $zdataset, 2)[0], function() use ($what, $run) {
		zfsmCopyProgress('rewrite_progress', array('dataset' => $what, 'files' => $run['files'], 'settling' => true));
	});
	$after = $settled ? zfsmFreeBytes($zdataset) : null;
	$last = array('at' => time(), 'ended' => $ended, 'files' => $run['files'], 'failed' => $run['failed'], 'list' => $run['list'],
		'why' => $ended === 'failed' ? $why : '', 'free' => $after === null ? null : array($before, $after));
	return array('kept' => zfsmWriteFileAtomic($file, zfsmJson($last))) + $last;
}

// What the notification and the log say of a rewrite that ran, up to the path of the first file it could not do, which goes last: diagnostics read a path to the line's end.
function zfsmRewriteSaid($what, $run, $units) {
	$said = $run['files'].' file'.($run['files'] === 1 ? '' : 's').' rewritten'.($run['failed'] === 0 ? '' : ', '.$run['failed'].($run['failed'] === 1 ? ' file or folder not' : ' files or folders not'));
	if ($run['ended'] === 'finished') $said = 'finished: '.$said;
	elseif ($run['ended'] === 'failed') $said = 'failed after '.$said.($run['why'] === '' ? '' : ': '.$run['why']);
	else $said = 'stopped: '.ZFSM_JOBS_STOP_WHY.'. Start it again once the array is up: it begins with the first file'.($run['failed'] === 0 ? '' : '. Before the stop: '.$said);
	if ($run['failed'] > 0) $said .= $run['kept'] ? '. Rewrite Files on its row shows which'.($run['ended'] === 'stopped' ? ' until a reboot' : '') : '. The list of them could not be kept';
	if ($run['free'] !== null) $said .= '. Free space: '.zfsmSize($run['free'][0], $units).' before, '.zfsmSize($run['free'][1], $units).' now';
	return 'Rewrite of '.$what.' '.$said.($run['failed'] === 0 ? '' : '. First not rewritten ('.$run['list'][0][1].'): ');
}

// The background run: one per dataset at a time, its progress on the row, a notification at the end, or saying why it didn't start; one an array
// stop ends is told too (zfsmNotifySend), as nothing carries it on. $started runs once the lock is held, before zfs rewrite.
function zfsmRunRewrite($what, $physical, $started = null) {
	$not_started = function($why) use ($what) {
		zfsmLog('Rewrite of '.$what.' not started: '.$why);
		zfsmNotifySend('ZFS Dataset Rewrite', 'Rewrite of '.$what.' not started: '.zfsmNotifyText($why), '', 'warning');
		return 1;
	};
	$target = zfsmRewriteTarget($what);
	if (!is_array($target)) return $not_started($target);
	$zdataset = $target[0];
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
	ftruncate($lock, 0);
	fwrite($lock, $what);
	$args = array_merge(array('rewrite', '-r', '-x', '-v'), $physical ? array('-P') : array(), array($target[1]));
	if ($started !== null) $started();
	zfsmLog('Rewrite of '.$what.' started: zfs '.implode(' ', $args), LOG_NOTICE);
	zfsmCopyProgress('rewrite_start', array('dataset' => $what));
	try {
		$run = zfsmRewriteRun($args, $what, $zdataset, $lock_file);
	} finally {
		zfsmCopyProgress('rewrite_stop', array('dataset' => $what));
		zfsmJobUnlock($lock);
	}
	$good = $run['ended'] === 'finished' && $run['failed'] === 0;
	$said = zfsmRewriteSaid($what, $run, zfsmSavedConfig()['size_units']);
	$path = $run['list'][0][0] ?? '';
	zfsmLog($said.$path, $good || $run['ended'] === 'stopped' ? LOG_NOTICE : LOG_ERR);
	zfsmNotifySend('ZFS Dataset Rewrite', $said.zfsmNotifyText($path), '', $good ? 'normal' : 'warning');
	return $good ? 0 : 1;
}
