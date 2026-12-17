<?php
// Folder copies (records: ZFSMScheduleFolders.php): where each copies (<folder>/<pool>_<dataset>) and their runs.

define('ZFSM_FOLDER_TITLE', 'ZFS Folder Copies');
// On each snapshot a run takes, its schedule's id: a run removes only its own.
define('ZFSM_FOLDER_TAG', 'zfs.master:folder');
define('ZFSM_FOLDER_SNAPSHOT', 'zfsm-folder-');

// The folder $zdataset's copy goes into, cache/appdata's cache_appdata: the script's name too, so its copies carry on.
function zfsmFolderName($zdataset) {
	return preg_replace('#/#', '_', $zdataset, 1);
}

// Where $job copies its dataset: the folder it makes inside the one it names.
function zfsmFolderTop($job) {
	return $job['dest'].'/'.zfsmFolderName($job['dataset']);
}

// Each folder copy a dataset rename moved ($before and $after it, by id): what it copies into now, and that the old copy, if any, stays;
// or that its folder is gone, as one in the dataset renamed goes with it. Two of one dataset share its line.
function zfsmFolderMoved($before, $after) {
	$said = array();
	foreach ($after as $id => $job) {
		$was = $before[$id] ?? null;
		if (!zfsmScheduleFolders($job) || $job['every'] === 'none' || $was === null || $was['dataset'] === $job['dataset']) continue;
		$note = !is_dir(zfsmStatePath($job['dest'])) ? 'its folder is not there now, so it copies nothing until you set its folder again: '.$job['dest']
			: 'copies into '.zfsmFolderTop($job).' from its next run'
			.(is_dir(zfsmStatePath(zfsmFolderTop($was))) ? '; the copy of the old name stays as it was until you remove it: '.zfsmFolderTop($was) : '');
		$what = zfsmScheduleWhat($job);
		$said[$what] = isset($said[$what]) ? $said[$what].'; '.$note : $note;
	}
	return $said;
}

function zfsmFolderHead($job) {
	return 'Folder copies of '.$job['dataset'].' and below';
}

// Cron's run of a folder copy: each dataset it covers, parents first; one notification. 0, or 1 after a problem.
function zfsmScheduleFolderRun($job, $jobs, $cfg, $now, $notify, $wait = ZFSM_SCHEDULE_WAIT) {
	return zfsmScheduleLockedRun($job, ZFSM_FOLDER_TITLE, zfsmFolderHead($job).' not made: ', $notify, function() use ($job, $jobs, $cfg, $wait, $notify) {
		list($text, $problem) = zfsmFolderMade($job, $jobs, $cfg, $wait);
		return zfsmScheduleSnapshotTell($job, $text, $problem, $notify, ZFSM_FOLDER_TITLE);
	}, ZFSM_SCHEDULE_COPIES_GRACE, $now);
}

// What a run copied, and whether it had a problem. Its waits for a replication of a dataset share $wait.
function zfsmFolderMade($job, $jobs, $cfg, $wait) {
	$mounts = zfsmFolderMounts();
	list($folder, $why) = zfsmFolderPlace($job['dest'], $mounts);
	if ($folder === null) return array(zfsmFolderHead($job).' not made: '.$why, true);
	$listed = zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT);
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	if (!$pools) return zfsmFolderNone($job, $listed, $unread);
	$rows = zfsmScheduleListed($listed)[0];
	$datasets = array_merge(...array_values($pools));
	// By name: a dataset's parents come before it.
	sort($datasets, SORT_STRING);
	$places = zfsmFolderPlaces($folder, $mounts);
	$copies = zfsmFolderCopies($job, $folder, $jobs, $mounts);
	$mounted = zfsmFolderMounted($mounts);
	$left = zfsmFolderLeft($job['dataset'], $datasets, $rows, $mounted);
	$todo = array_values(array_diff($datasets, array_keys($left)));
	$made = 0;
	$problems = $held = array();
	list($running, $onArray) = array('', null);
	foreach ($todo as $zdataset) {
		if (zfsmJobStopping()) {
			$problems[] = $zdataset.' and the datasets after it were not copied: '.ZFSM_JOBS_STOP_WHY;
			break;
		}
		// Where the folder is, read only while a check runs (zfsmArrayHoldOn), and once a run.
		$check = zfsmArrayHoldOn(function() use ($zdataset, $folder, $places, $mounts, &$onArray) { return zfsmArrayDisk($zdataset) || ($onArray = $onArray ?? zfsmFolderOnArray($folder, $places, $mounts)); }, $running);
		if ($check !== '') {
			$running = $check;
			$held[] = $zdataset;
			continue;
		}
		list($landed, $said) = zfsmFolderCopy($job, $zdataset, $rows, $mounted, $folder, $copies, $wait);
		$made += $landed ? 1 : 0;
		if ($said !== '') $problems[] = $said;
	}
	// The names held last: in diagnostics a name runs to the end of its line (ZFSM_DIAG_AFTER).
	return array(zfsmFolderHead($job).': '.$made.' of '.count($todo).' dataset(s) copied'.($left ? '. Left out: '.zfsmKeepFirst($left) : '')
		.($unread !== '' ? '. Not every dataset could be read: '.$unread : '').($problems ? '. '.zfsmKeepFirst($problems) : '')
		.($held ? '. Not copied while a '.$running.' runs, as each reads or writes an array disk; the first run after it copies them: '.zfsmKeepFirst($held, ', ') : ''),
		zfsmScheduleTakenBeforeProblem($held, $made, $problems || $unread !== '' || ($made === 0 && !$held)));
}

// A run with no dataset to copy: why, and whether that is a problem; a pool not imported (an array stopped) is none.
function zfsmFolderNone($job, $listed, $unread) {
	$not = zfsmFolderHead($job).' not made: ';
	if ($unread !== '') return array($not.'the datasets could not be read: '.$unread, true);
	if (!isset(zfsmScheduleListed($listed)[0][explode('/', $job['dataset'])[0]])) return array($not.'its pool is not imported', null);
	$fix = zfsmTakeOverLiftsListed($job['dataset'], $listed) ? 'Take it over in its Schedules, or remove' : 'Remove';
	return array($not.zfsmScheduleSnapshotNot($job['dataset'], $listed).'. '.$fix.' its schedule in Settings', true);
}

// $dest as a run copies into it, by the kernel's $mounts (zfsmFolderMounts): array(its real path, '') or array(null, why not). On tmpfs
// (/ and /mnt on Unraid) it would fill RAM.
function zfsmFolderPlace($dest, $mounts) {
	clearstatcache();
	$real = is_dir(zfsmStatePath($dest)) ? realpath(zfsmStatePath($dest)) : false;
	if ($real === false) return array(null, 'the folder is not there: is the disk or pool it is on mounted? Folder: '.$dest);
	$type = $mounts === null ? null : (zfsmFolderMountOf($real, $mounts)[1] ?? null);
	if ($type === null) return array(null, 'what the folder is on could not be read from /proc/self/mounts. Folder: '.$dest);
	if (zfsmFolderInRam($type)) return array(null, 'the folder is in RAM ('.$type.'), not on a disk or pool: is the disk or pool it should be on mounted? Folder: '.$dest);
	return array($real, '');
}

// Whether a filesystem of $type keeps its files in RAM.
function zfsmFolderInRam($type) {
	return in_array($type, array('tmpfs', 'rootfs'), true);
}

// The kernel's mounts, each array(what, where, type); null when unread.
function zfsmFolderMounts() {
	$lines = @file(zfsmStatePath('/proc/self/mounts'), FILE_IGNORE_NEW_LINES);
	if (!$lines) return null;
	$mounts = array();
	foreach ($lines as $line) {
		$field = explode(' ', $line);
		if (count($field) >= 3) $mounts[] = array(zfsmUnescapeMount($field[0]), zfsmUnescapeMount($field[1]), $field[2]);
	}
	return $mounts;
}

// The mount in $mounts that holds $path, the nearest at or above it, the last of two at one place: array(where, type); null when none.
function zfsmFolderMountOf($path, $mounts) {
	$best = null;
	foreach ($mounts as list(, $at, $is)) {
		$under = $at === '/' || $path === $at || zfsmStartsWith($path, $at.'/');
		if ($under && strlen($at) >= strlen($best[0] ?? '')) $best = array($at, $is);
	}
	return $best;
}

// Where the files of $folder are: itself and, behind a user share (shfs), the same path on each disk and pool mounted beside it.
function zfsmFolderPlaces($folder, $mounts) {
	list($at, $type) = zfsmFolderMountOf($folder, $mounts) ?? array('', '');
	if ($type !== 'fuse.shfs') return array($folder);
	$places = array($folder);
	foreach ($mounts as list(, $disk)) if (dirname($disk) === dirname($at)) $places[] = $disk.substr($folder, strlen($at));
	return array_values(array_unique($places));
}

// Whether a run into $folder reads or writes an array disk (Unraid mounts each at /mnt/diskN, a ZFS one's datasets below it): the
// folder is there now at one of its $places (zfsmFolderPlaces), or its user share may put new files there.
function zfsmFolderOnArray($folder, $places, $mounts) {
	foreach ($places as $place) {
		if (!is_dir($place)) continue;
		foreach ($mounts as list(, $at)) if (zfsmArrayDisk(basename($at)) && ($place === $at || zfsmStartsWith($place, $at.'/'))) return true;
	}
	return zfsmFolderShareArray($folder, $mounts);
}

// Whether the user share $folder is in may put new files on an array disk, by its settings as Unraid's Shares page saves them: array
// first ('no'), or a pool first with the array second ('yes' or 'prefer' with no second pool). A share with none is the array's.
function zfsmFolderShareArray($folder, $mounts) {
	list($at, $type) = zfsmFolderMountOf($folder, $mounts) ?? array('', '');
	if ($type !== 'fuse.shfs') return false;
	$share = explode('/', substr($folder, strlen($at) + 1))[0];
	$cfg = @parse_ini_file(zfsmStatePath('/boot/config/shares/'.$share.'.cfg')) ?: array();
	$use = $cfg['shareUseCache'] ?? 'no';
	return $use !== 'only' && ($use === 'no' || ($cfg['shareCachePool2'] ?? '') === '');
}

// Of $copies (zfsmFolderCopies), those inside the dataset mounted at $mount, relative to it: its copy leaves them out, or each run would
// copy the copies before it.
function zfsmFolderInside($copies, $mount) {
	$base = rtrim($mount, '/').'/';
	$inside = array();
	foreach ($copies as $path) if (zfsmStartsWith($path, $base)) $inside[] = substr($path, strlen($base));
	return $inside;
}

// $job's copy in $folder, where it is, and each folder copy's in $jobs by its folder as named, no disk read for it (zfsmFolderTopPlaces):
// a run leaves each out, or two copies in one dataset would copy each other at every run.
function zfsmFolderCopies($job, $folder, $jobs, $mounts) {
	$copies = zfsmFolderTopPlaces($job, $folder, $mounts);
	foreach (zfsmFolderCopying($jobs) as $other) $copies = array_merge($copies, zfsmFolderTopPlaces($other, zfsmStatePath($other['dest']), $mounts));
	return array_values(array_unique($copies));
}

// Where $job's copy is with its folder at $folder: at each place of that (zfsmFolderPlaces).
function zfsmFolderTopPlaces($job, $folder, $mounts) {
	return array_map(function($place) use ($job) { return $place.'/'.zfsmFolderName($job['dataset']); }, zfsmFolderPlaces($folder, $mounts));
}

// The datasets the kernel has mounted, by name: where each is.
function zfsmFolderMounted($mounts) {
	$mounted = array();
	foreach ($mounts as list($what, $at, $type)) if ($type === 'zfs') $mounted[$what] = $at;
	return $mounted;
}

// Of $datasets, the run's of $top and below in $rows, each it leaves out, and each there every schedule skips: why, by name.
function zfsmFolderLeft($top, $datasets, $rows, $mounted) {
	$left = zfsmFolderSkipped($top, $rows);
	foreach ($datasets as $zdataset) {
		$why = zfsmFolderLeftOut($top, $zdataset, $rows, $mounted);
		if ($why !== '') $left[$zdataset] = $why;
	}
	ksort($left, SORT_STRING);
	return $left;
}

// Of $rows at or below $top, each that every schedule skips (zfsmScheduleSkippedWarning), so a run does not take: why, by name.
function zfsmFolderSkipped($top, $rows) {
	$skipped = array();
	foreach ($rows as $zdataset => $row) {
		$warning = zfsmUnderAny($zdataset, array($top)) ? zfsmScheduleSkippedWarning($zdataset, $row) : null;
		if ($warning !== null) $skipped[$zdataset] = $warning['fact'];
	}
	return $skipped;
}

// Why a run of $job, a folder copy, would copy nothing of $zdataset now (listed as $row, zfsmScheduleListed's; null when unread: only its
// folder's reason), as zfsmFolderLeft says it from a read of $job's dataset, or why that read failed; '' when it would.
function zfsmFolderNotTaken($job, $zdataset, $row, $mounts, $wait) {
	$place = zfsmFolderPlace($job['dest'], $mounts)[1];
	if ($place !== '' || $row === null) return $place;
	$top = $job['dataset'];
	$read = $top === $zdataset ? array() : zfsmReadWithin($wait, 'zfs', array_merge(ZFSM_SCHEDULE_COVERED, array('-d', '0', $top)));
	$read = array('code' => zfsmListCode($read, 'zfsmScheduleCoveredLine')) + $read;
	$rows = array($zdataset => $row) + zfsmScheduleListed($read)[0];
	if (!isset($rows[$top])) return zfsmScheduleSnapshotNot($top, $read);
	return zfsmFolderLeft($top, array($zdataset), $rows, zfsmFolderMounted($mounts))[$zdataset] ?? '';
}

// Why a run copies no files of $zdataset, at or below $top in $rows (zfsmScheduleListed); '' when it copies them. No path in it:
// diagnostics read a path to the end of its line.
function zfsmFolderLeftOut($top, $zdataset, $rows, $mounted) {
	$mount = $rows[$zdataset][1];
	$none = zfsmFolderNoFiles($zdataset, $mount);
	if ($none !== '') return $none;
	if ($mount !== rtrim($rows[$top][1] ?? '', '/').substr($zdataset, strlen($top))) return $zdataset.' is mounted outside '.$top.', so its copy has no place';
	return isset($mounted[$zdataset]) ? '' : $zdataset.' is not mounted';
}

// Why a copy of $zdataset, mounted at $mount (zfsmScheduleListed's), has no files: a volume, or no mountpoint; '' when it has. No path in
// it: diagnostics read a path to the end of its line.
function zfsmFolderNoFiles($zdataset, $mount) {
	if ($mount === '-') return $zdataset.' is a volume, which holds no files';
	return $mount === '' || $mount[0] !== '/' ? $zdataset.' has no mountpoint' : '';
}

// The datasets just below $zdataset, by zfs's list ($rows) or the kernel's mounts ($mounted, for one the list missed), wherever each is
// mounted: a run of $zdataset leaves their places, and their copies, alone.
function zfsmFolderBelow($zdataset, $rows, $mounted) {
	$names = array();
	foreach (array_keys($rows + $mounted) as $name) {
		$part = (string)substr($name, strlen($zdataset) + 1);
		if (zfsmStartsWith($name, $zdataset.'/') && strpos($part, '/') === false) $names[] = $part;
	}
	return $names;
}

// What a copy of $zdataset left out of its own files: those $from, its snapshot, holds in the folders of the datasets $below; '' for none.
function zfsmFolderHeld($zdataset, $from, $below) {
	$held = array_filter($below, function($part) use ($from) {
		$path = $from.'/'.$part;
		return is_link($path) || !is_dir($path) ? @lstat($path) !== false : count((array)@scandir($path)) > 2;
	});
	return $held ? $zdataset.' was copied, but not its own files at the place of '.$zdataset.'/'.implode(', '.$zdataset.'/', $held) : '';
}

// One dataset's copy, listed in $rows, into its place in the run's copy in $folder ($copies: zfsmFolderCopies) under its
// replication lock: array(whether it landed, what went wrong or ''). $wait: what the run has left to wait for other replications.
function zfsmFolderCopy($job, $zdataset, $rows, $mounted, $folder, $copies, &$wait) {
	$file = zfsmJobLockFile($zdataset, 'replicate');
	$lock = $file === null ? null : zfsmReplicateLock($file, array('wait' => $wait, 'waited' => function($seconds) use (&$wait) { $wait = max(0, $wait - $seconds); }));
	if (!is_resource($lock)) return array(false, $zdataset.' was not copied: '.($lock === false ? 'another replication of it was still running' : 'its lock could not be opened'));
	try {
		$name = ZFSM_FOLDER_SNAPSHOT.$job['id'];
		$snapshot = $zdataset.'@'.$name;
		$why = zfsmFolderDrop($snapshot, $job['id']);
		if ($why !== '') return array(false, $zdataset.' was not copied: '.$why);
		$taken = runProcess('zfs', array('snapshot', '-o', ZFSM_FOLDER_TAG.'='.$job['id'], $snapshot));
		if (($taken['code'] ?? 1) !== 0) return array(false, $zdataset.' was not copied: its snapshot could not be taken: '.zfsmCommandError($taken, 'zfs snapshot failed'));
		$mount = $rows[$zdataset][1];
		$from = rtrim($mount, '/').'/.zfs/snapshot/'.$name;
		$below = zfsmFolderBelow($zdataset, $rows, $mounted);
		$to = $folder.'/'.zfsmFolderName($job['dataset']).substr($zdataset, strlen($job['dataset']));
		list($landed, $said) = zfsmFolderSend($zdataset, $mount, $from, $folder, $to, array_merge($below, zfsmFolderInside($copies, $mount)));
		if ($landed && $said === '') $said = zfsmFolderHeld($zdataset, $from, $below);
		$dropped = zfsmFolderDrop($snapshot, $job['id']);
		if ($dropped === '') return array($landed, $said);
		return array($landed, $said !== '' ? $said.'. '.ucfirst($dropped) : $zdataset.' was copied, but '.$dropped);
	} finally {
		zfsmJobUnlock($lock);
	}
}

// rsync of the snapshot of $zdataset at $from, less its paths $skip, into $to, made inside $folder if missing: array(whether it landed,
// what went wrong or ''). A snapshot not mounted at $from would read as an empty folder, and --delete would then empty the copy.
function zfsmFolderSend($zdataset, $mount, $from, $folder, $to, $skip) {
	clearstatcache();
	$live = @stat($mount);
	$snap = @stat($from.'/.');
	if ($live === false || $snap === false || $live['dev'] === $snap['dev']) return array(false, $zdataset.' was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was');
	$why = zfsmFolderMake($folder, $to);
	if ($why !== '') return array(false, $zdataset.' was not copied: '.$why);
	zfsmCopyProgress('replicate_start', array('dataset' => $zdataset, 'total' => null));
	try {
		list($code, $error) = zfsmFolderRsync($zdataset, $from, $to, $skip);
	} finally {
		zfsmCopyProgress('replicate_stop', array('dataset' => $zdataset));
	}
	if ($code === 0) return array(true, '');
	if (zfsmJobStopping()) return array(false, $zdataset.' was not copied all through: '.ZFSM_JOBS_STOP_WHY);
	$error = $error !== '' ? $error : 'rsync exit code '.$code;
	// 23 and 24: rsync copied what it could.
	if (in_array($code, array(23, 24), true)) return array(true, $zdataset.' was copied, but not every file: '.$error);
	// rsync changes the copy as it goes.
	return array(false, $zdataset.' was not copied all through: '.$error);
}

// $to's folders below $folder made as needed, through no link, and $to on $folder's own disk or pool, which is still one (a run waits
// between datasets): '' or why not, which names no path.
function zfsmFolderMake($folder, $to) {
	$mounts = zfsmFolderMounts();
	if ($mounts === null) return 'what the folder is on could not be read';
	if (zfsmFolderInRam(zfsmFolderMountOf($folder, $mounts)[1] ?? null)) return 'the folder is no longer on a disk or pool';
	$path = $folder;
	foreach (explode('/', substr($to, strlen($folder) + 1)) as $part) {
		$path .= '/'.$part;
		if (is_link($path)) return 'a link is in the place of its copy or a folder above it';
		if (!is_dir($path) && !@mkdir($path) && !is_dir($path)) return 'the folder of its copy could not be made';
	}
	clearstatcache();
	$there = @stat($to);
	$base = @stat($folder);
	if ($there === false || $base === false || realpath($to) !== $to) return 'the folder of its copy could not be read';
	return $there['dev'] === $base['dev'] ? '' : 'the folder of its copy is on another disk or pool than the folder';
}

// Destroys $snapshot, which a run of schedule $id took: '' when it went or was not there, else why not. One it did not take stays.
function zfsmFolderDrop($snapshot, $id) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', ZFSM_FOLDER_TAG, $snapshot));
	if (($read['code'] ?? 1) !== 0) return zfsmDatasetMissingSaid($read['output'] ?? '') ? '' : 'whether its snapshot is there could not be read: '.zfsmCommandError($read, 'zfs get failed');
	if (trim((string)$read['output']) !== $id) return 'a snapshot of the name this schedule gives is there, which it did not take: rename or destroy it';
	$gone = runProcess('zfs', array('destroy', $snapshot));
	return ($gone['code'] ?? 1) === 0 ? '' : 'its snapshot could not be destroyed: '.zfsmCommandError($gone, 'zfs destroy failed');
}

// rsync -aHx --delete of $from into $to, its paths $skip left out and --delete kept off other filesystems; the bytes it has copied go
// to the row every 2 s, and an array stop (zfsmJobsStop) ends it. array(its exit code, its first line of errors).
function zfsmFolderRsync($zdataset, $from, $to, $skip) {
	$excludes = array_map(function($path) { return '--exclude=/'.zfsmFolderPattern($path); }, $skip);
	$command = array_merge(array('rsync', '-aHx', '--delete', '--info=progress2'), $excludes, array($from.'/', $to.'/'));
	$pipes = array();
	$process = @proc_open($command, array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return array(-1, 'rsync could not be started');
	list($bytes, $partial, $errors, $reported, $ended) = array(0, '', '', microtime(true), false);
	foreach (array(1, 2) as $side) stream_set_blocking($pipes[$side], false);
	while (!feof($pipes[1]) || !feof($pipes[2])) {
		if (!$ended && zfsmJobStopping()) $ended = proc_terminate($process);
		$open = array_values(array_filter(array($pipes[1], $pipes[2]), function($pipe) { return !feof($pipe); }));
		$write = $except = null;
		if (@stream_select($open, $write, $except, 1) === false) usleep(100000);
		list($bytes, $partial) = zfsmFolderBytes($partial.fread($pipes[1], 65536), $bytes);
		// Read all of it: rsync waits while its errors fill the pipe.
		$chunk = (string)fread($pipes[2], 65536);
		if (strlen($errors) < ZFSM_KEEP_OUTPUT) $errors .= $chunk;
		if (microtime(true) - $reported >= 2) {
			zfsmCopyProgress('replicate_progress', array('dataset' => $zdataset, 'bytes' => $bytes, 'total' => null));
			$reported = microtime(true);
		}
	}
	fclose($pipes[1]);
	fclose($pipes[2]);
	return array(proc_close($process), (string)strtok(trim($errors)."\n", "\n"));
}

// $path as an rsync pattern that matches only itself: rsync reads * ? [ as wildcards, and \ as an escape only beside one.
function zfsmFolderPattern($path) {
	return strpbrk($path, '*?[') === false ? $path : addcslashes($path, '\\*?[');
}

// The bytes copied so far from rsync's --info=progress2 $output, each update "  1,234,567  12% ..." ended by \r or \n, and the part
// after the last end, for the next read; $bytes when it has none.
function zfsmFolderBytes($output, $bytes) {
	$lines = preg_split('/[\r\n]/', $output);
	$partial = (string)array_pop($lines);
	foreach ($lines as $line) {
		if (preg_match('/^\s*([0-9][0-9,]*)\s+[0-9]+%/', $line, $match) === 1) $bytes = (int)str_replace(',', '', $match[1]);
	}
	return array($bytes, $partial);
}
