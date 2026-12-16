<?php
// Folder copies: their records, where each copies (<folder>/<pool>_<dataset>, as the script's rsync mode, andrebrait L532) and their runs.

define('ZFSM_FOLDER_TITLE', 'ZFS Folder Copies');
// On each snapshot a run takes, its schedule's id: a run removes only its own.
define('ZFSM_FOLDER_TAG', 'zfs.master:folder');
define('ZFSM_FOLDER_SNAPSHOT', 'zfsm-folder-');

function zfsmScheduleFolders($job) {
	return isset($job['folder']);
}

// A dataset's own mirror into a folder under /mnt that repeats; no Keep, Copy Keeps or copy's choices.
function zfsmScheduleFolderValid($job) {
	return ($job['folder'] ?? null) === 'mirror' && zfsmValidDatasetName($job['dataset'] ?? null) && ($job['server'] ?? null) === ''
		&& zfsmScheduleRepeats($job['every'] ?? null) && zfsmFolderPathValid($job['dest'] ?? null) && ($job['keep'] ?? 0) === 0 && !isset($job['copy_keeps']);
}

// A folder's full path under /mnt: no // . .. or control bytes, no / at the end. Elsewhere Unraid keeps RAM and the flash drive.
function zfsmFolderPathValid($path) {
	return is_string($path) && strlen($path) < 4096 && preg_match('#^/mnt(?:/[^/\x00-\x1f\x7f]+)+$#D', $path) === 1 && preg_match('#/\.\.?(?:/|$)#', $path) !== 1;
}

// The folder $zdataset's copy goes into, as the script names it (L532): cache/appdata is cache_appdata.
function zfsmFolderName($zdataset) {
	return preg_replace('#/#', '_', $zdataset, 1);
}

// Where $job copies its dataset: the folder it makes inside the one it names.
function zfsmFolderTop($job) {
	return $job['dest'].'/'.zfsmFolderName($job['dataset']);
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
	list($folder, $why) = zfsmFolderPlace($job['dest']);
	if ($folder === null) return array(zfsmFolderHead($job).' not made: '.$why, true);
	$listed = zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT);
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	if (!$pools) return zfsmFolderNone($job, $listed, $unread);
	$rows = zfsmScheduleListed($listed)[0];
	$datasets = array_merge(...array_values($pools));
	// By name: a dataset's parents come before it.
	sort($datasets, SORT_STRING);
	$top = $folder.'/'.zfsmFolderName($job['dataset']);
	$left = array_filter(array_map(function($zdataset) use ($job, $rows) { return zfsmFolderLeftOut($job['dataset'], $zdataset, $rows); }, $datasets), 'strlen');
	$todo = array_values(array_diff_key($datasets, $left));
	$made = 0;
	$problems = array();
	foreach ($todo as $zdataset) {
		if (zfsmJobStopping()) {
			$problems[] = $zdataset.' and the datasets after it were not copied: '.ZFSM_JOBS_STOP_WHY;
			break;
		}
		list($landed, $said) = zfsmFolderCopy($job, $zdataset, $rows[$zdataset][1], $folder, $top.substr($zdataset, strlen($job['dataset'])), zfsmFolderBelow($zdataset, $rows), $wait);
		$made += $landed ? 1 : 0;
		if ($said !== '') $problems[] = $said;
	}
	return array(zfsmFolderHead($job).': '.$made.' of '.count($todo).' dataset(s) copied'.($left ? '. Left out: '.zfsmKeepFirst($left) : '')
		.($unread !== '' ? '. Not every dataset could be read: '.$unread : '').($problems ? '. '.zfsmKeepFirst($problems) : ''),
		$problems || $unread !== '' || $made === 0);
}

// A run with no dataset to copy: why, and whether that is a problem; a pool not imported (an array stopped) is none.
function zfsmFolderNone($job, $listed, $unread) {
	$not = zfsmFolderHead($job).' not made: ';
	if ($unread !== '') return array($not.'the datasets could not be read: '.$unread, true);
	if (!isset(zfsmScheduleListed($listed)[0][explode('/', $job['dataset'])[0]])) return array($not.'its pool is not imported', null);
	$fix = zfsmTakeOverLiftsListed($job['dataset'], $listed) ? 'Take it over in its Schedules, or remove' : 'Remove';
	return array($not.zfsmScheduleSnapshotNot($job['dataset'], $listed).'. '.$fix.' its schedule in Settings', true);
}

// $dest as a run copies into it: array(its real path, '') or array(null, why not). On tmpfs (/ and /mnt on Unraid) it would fill RAM.
function zfsmFolderPlace($dest) {
	clearstatcache();
	$real = is_dir(zfsmStatePath($dest)) ? realpath(zfsmStatePath($dest)) : false;
	if ($real === false) return array(null, 'the folder is not there: is the disk or pool it is on mounted? Folder: '.$dest);
	$type = zfsmFolderMountType($real);
	if ($type === null) return array(null, 'what the folder is on could not be read from /proc/self/mounts. Folder: '.$dest);
	if (in_array($type, array('tmpfs', 'ramfs', 'rootfs'), true)) return array(null, 'the folder is in RAM ('.$type.'), not on a disk or pool: is the disk or pool it should be on mounted? Folder: '.$dest);
	return array($real, '');
}

// The type of the filesystem that holds $path: its nearest mount at or above $path; null when unread.
function zfsmFolderMountType($path) {
	$mounts = @file(zfsmStatePath('/proc/self/mounts'), FILE_IGNORE_NEW_LINES);
	if (!$mounts) return null;
	$best = '';
	$type = null;
	foreach ($mounts as $line) {
		$field = explode(' ', $line);
		if (count($field) < 3) continue;
		// The kernel writes a space, tab, line feed or \ in a mount's path as \ and three octal digits.
		$at = preg_replace_callback('/\\\\([0-7]{3})/', function($digits) { return chr(octdec($digits[1])); }, $field[1]);
		$under = $at === '/' || $path === $at || zfsmStartsWith($path, $at.'/');
		if ($under && strlen($at) >= strlen($best)) list($best, $type) = array($at, $field[2]);
	}
	return $type;
}

// Why a run copies no files of $zdataset, at or below $top in $rows (zfsmScheduleListed): a volume, no mountpoint, or one below $top
// mounted elsewhere than its place in its parent's folder, where its copy goes; '' when it copies them. No path: diagnostics read a
// path to the end of its line.
function zfsmFolderLeftOut($top, $zdataset, $rows) {
	$mount = $rows[$zdataset][1];
	if ($mount === '-') return $zdataset.' is a volume, which holds no files';
	if ($mount === '' || $mount[0] !== '/') return $zdataset.' has no mountpoint';
	if ($zdataset === $top) return '';
	$parent = substr($zdataset, 0, strrpos($zdataset, '/'));
	return $mount === zfsmFolderPlaceIn($rows[$parent][1] ?? '', $zdataset) ? '' : $zdataset.' is mounted outside its parent dataset, so its copy has no place';
}

// Where $zdataset is mounted when it is at its place in its parent's mountpoint $mount.
function zfsmFolderPlaceIn($mount, $zdataset) {
	return rtrim($mount, '/').'/'.substr($zdataset, strrpos($zdataset, '/') + 1);
}

// The datasets just below $zdataset at their place in its folder: a run of $zdataset leaves their folders, and their copies, alone.
function zfsmFolderBelow($zdataset, $rows) {
	$names = array();
	foreach ($rows as $name => $row) {
		$part = (string)substr($name, strlen($zdataset) + 1);
		if (zfsmStartsWith($name, $zdataset.'/') && strpos($part, '/') === false && $row[1] === zfsmFolderPlaceIn($rows[$zdataset][1], $name)) $names[] = $part;
	}
	return $names;
}

// One dataset's copy, mounted at $mount, into $to inside $folder under its replication lock, its folders $below left out: array(whether
// it landed, what went wrong or ''). $wait: what the run has left to wait for other replications.
function zfsmFolderCopy($job, $zdataset, $mount, $folder, $to, $below, &$wait) {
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
		list($landed, $said) = zfsmFolderSend($zdataset, $mount, rtrim($mount, '/').'/.zfs/snapshot/'.$name, $folder, $to, $below);
		$dropped = zfsmFolderDrop($snapshot, $job['id']);
		if ($dropped === '') return array($landed, $said);
		return array($landed, $said !== '' ? $said.'. '.ucfirst($dropped) : $zdataset.' was copied, but '.$dropped);
	} finally {
		zfsmJobUnlock($lock);
	}
}

// rsync of the snapshot of $zdataset at $from into $to, made inside $folder if missing: array(whether it landed, what went wrong or '').
// A snapshot not mounted at $from would read as an empty folder, and --delete would then empty the copy.
function zfsmFolderSend($zdataset, $mount, $from, $folder, $to, $below) {
	clearstatcache();
	$live = @stat($mount);
	$snap = @stat($from.'/.');
	if ($live === false || $snap === false || $live['dev'] === $snap['dev']) return array(false, $zdataset.' was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was');
	$why = zfsmFolderMake($folder, $to);
	if ($why !== '') return array(false, $zdataset.' was not copied: '.$why);
	zfsmCopyProgress('replicate_start', array('dataset' => $zdataset, 'total' => null));
	try {
		list($code, $error) = zfsmFolderRsync($zdataset, $from, $to, $below);
	} finally {
		zfsmCopyProgress('replicate_stop', array('dataset' => $zdataset));
	}
	if ($code === 0) return array(true, '');
	if (zfsmJobStopping()) return array(false, $zdataset.' was not copied all through: '.ZFSM_JOBS_STOP_WHY);
	$error = $error !== '' ? $error : 'rsync exit code '.$code;
	// 23 and 24: rsync copied what it could.
	return in_array($code, array(23, 24), true) ? array(true, $zdataset.' was copied, but not every file: '.$error) : array(false, $zdataset.' was not copied: '.$error);
}

// $to's folders below $folder made as needed, through no link, and $to on $folder's own disk or pool: '' or why not, which names no path.
function zfsmFolderMake($folder, $to) {
	$path = $folder;
	foreach (explode('/', substr($to, strlen($folder) + 1)) as $part) {
		$path .= '/'.$part;
		if (is_link($path)) return 'a link is in the place of its copy or a folder above it';
		if (!is_dir($path) && !@mkdir($path) && !is_dir($path)) return 'its copy\'s folder could not be made';
	}
	clearstatcache();
	$there = @stat($to);
	$base = @stat($folder);
	if ($there === false || $base === false || realpath($to) !== $to) return 'its copy\'s folder could not be read';
	return $there['dev'] === $base['dev'] ? '' : 'its copy\'s folder is on another disk or pool than the folder';
}

// Destroys $snapshot, which a run of schedule $id took: '' when it went or was not there, else why not. One it did not take stays.
function zfsmFolderDrop($snapshot, $id) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', ZFSM_FOLDER_TAG, $snapshot));
	if (($read['code'] ?? 1) !== 0) return zfsmDatasetMissingSaid($read['output'] ?? '') ? '' : 'whether its snapshot is there could not be read: '.zfsmCommandError($read, 'zfs get failed');
	if (trim((string)$read['output']) !== $id) return 'a snapshot of the name this schedule gives is there, which it did not take: rename or destroy it';
	$gone = runProcess('zfs', array('destroy', $snapshot));
	return ($gone['code'] ?? 1) === 0 ? '' : 'its snapshot could not be destroyed: '.zfsmCommandError($gone, 'zfs destroy failed');
}

// rsync -aH --delete of $from into $to, its folders $below left out; the bytes it has copied go to the row every 2 s, and an array
// stop (zfsmJobsStop) ends it. array(its exit code, its first line of errors).
function zfsmFolderRsync($zdataset, $from, $to, $below) {
	$excludes = array_map(function($name) { return '--exclude=/'.$name.'/'; }, $below);
	$command = array_merge(array('rsync', '-aH', '--delete', '--info=progress2'), $excludes, array($from.'/', $to.'/'));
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
