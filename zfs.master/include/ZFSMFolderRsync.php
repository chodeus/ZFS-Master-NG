<?php
// Folder copies (ZFSMFolder.php): one dataset's copy from its snapshot by rsync, and the folders it goes into made.

// rsync of $zdataset's snapshot at $from, less $skip, into $to (made in $into's folder: zfsmFolderMade's), sharing files with $link ($stayed: zfsmFolderRsync's):
// array(whether it landed, what went wrong or ''). A snapshot not mounted at $from would read as an empty folder, and --delete would then empty the copy.
function zfsmFolderSend($zdataset, $mount, $from, $into, $to, $skip, $link = null, &$stayed = null) {
	clearstatcache();
	$live = @stat($mount);
	$snap = @stat($from.'/.');
	if ($live === false || $snap === false || $live['dev'] === $snap['dev']) return array(false, $zdataset.' was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was');
	list($folder, $far) = array($into['path'], $into['far']);
	// Those of the server the folder is on.
	$mounts = $far === null ? zfsmFolderMounts() : null;
	$why = $far === null ? zfsmFolderMake($folder, $to, $mounts) : zfsmFolderHostMake($far, $folder, $to, $mounts);
	if ($why !== '') return array(false, $zdataset.' was not copied: '.$why);
	if ($stayed !== null) $stayed['mounts'] = zfsmFolderMirrorMounts($from, $to, $skip, $mounts);
	zfsmCopyProgress('replicate_start', array('dataset' => $zdataset, 'total' => null));
	try {
		list($code, $error) = zfsmFolderRsync($zdataset, $from, $to, $skip, $link, $stayed, $far);
	} finally {
		zfsmCopyProgress('replicate_stop', array('dataset' => $zdataset));
	}
	if ($code === 0) return array(true, '');
	if (zfsmJobStopping()) return array(false, $zdataset.' was not copied all through: '.ZFSM_JOBS_STOP_WHY);
	$lost = $far === null ? '' : zfsmFolderHostLost($far, $code);
	if ($lost !== '') $error = $lost;
	$error = $error !== '' ? $error : 'rsync exit code '.$code;
	// 23 and 24: rsync copied what it could.
	if (in_array($code, array(23, 24), true)) return array(true, $zdataset.' was copied, but not every file: '.$error);
	// rsync changes the copy as it goes.
	return array(false, $zdataset.' was not copied all through: '.$error);
}

// Why the folder of a copy is not made, by what is wrong; no path in it.
define('ZFSM_FOLDER_MAKE_NOT', array('link' => 'a link is in the place of its copy or a folder above it', 'make' => 'the folder of its copy could not be made',
	'unread' => 'the folder of its copy could not be read', 'disk' => 'the folder of its copy is on another disk or pool than the folder'));

// Why $folder is, by $mounts, just read, no longer on a disk or pool (a run waits between datasets); '' when it is.
function zfsmFolderOnDisk($folder, $mounts) {
	if ($mounts === null) return 'what the folder is on could not be read';
	return zfsmFolderInRam(zfsmFolderMountOf($folder, $mounts)[1] ?? null) ? 'the folder is no longer on a disk or pool' : '';
}

// $to's folders below $folder made as needed, through no link, and $to on $folder's own disk or pool, still one by $mounts (zfsmFolderOnDisk):
// '' or why not.
function zfsmFolderMake($folder, $to, $mounts) {
	$why = zfsmFolderOnDisk($folder, $mounts);
	if ($why !== '') return $why;
	$path = $folder;
	foreach (explode('/', substr($to, strlen($folder) + 1)) as $part) {
		$path .= '/'.$part;
		if (is_link($path)) return ZFSM_FOLDER_MAKE_NOT['link'];
		if (!is_dir($path) && !@mkdir($path) && !is_dir($path)) return ZFSM_FOLDER_MAKE_NOT['make'];
	}
	clearstatcache();
	$there = @stat($to);
	$base = @stat($folder);
	if ($there === false || $base === false || realpath($to) !== $to) return ZFSM_FOLDER_MAKE_NOT['unread'];
	return $there['dev'] === $base['dev'] ? '' : ZFSM_FOLDER_MAKE_NOT['disk'];
}

// rsync of $from into $to, less $skip ('': all), a file as in $link a hard link to it; $stayed, $far: zfsmFolderRsync's.
function zfsmFolderRsyncCommand($from, $to, $skip, $link, $stayed, $far) {
	$command = array('rsync', '-aHx', '--delete', '--info=progress2');
	if ($far !== null) $command = array_merge($command, zfsmFolderHostRsync($far));
	if ($link !== null) $command[] = '--link-dest='.$link;
	foreach ($skip as $path) $command[] = '--exclude=/'.($path === '' ? '*' : zfsmFolderPattern($path));
	if ($stayed !== null) $command = array_merge($command, array($far === null ? '--debug=FILTER' : '-M--debug=FILTER'), zfsmFolderMountRules($stayed['mounts']), zfsmFolderKeepRules($from));
	return array_merge($command, array($from.'/', ($far === null ? $to : zfsmFolderHostTo($far, $to)).'/'));
}

// Runs zfsmFolderRsyncCommand's, its bytes on the row every 2 s, until an array stop (zfsmJobsStop): array(its exit code, its first line of errors). $far:
// the host $to is on (zfsmFolderHostOpen). A mirror's $stayed: in $to what is at its 'mounts' stays, and dated versions, each one's path added to its 'versions'.
function zfsmFolderRsync($zdataset, $from, $to, $skip, $link = null, &$stayed = null, $far = null) {
	$command = zfsmFolderRsyncCommand($from, $to, $skip, $link, $stayed, $far);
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
		$output = $partial.fread($pipes[1], 65536);
		if ($stayed !== null) $stayed['versions'] = array_merge($stayed['versions'], zfsmFolderStayed($output));
		list($bytes, $partial) = zfsmFolderBytes($output, $bytes);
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
	$errors = zfsmReplicaHostQuiet($far, array('output' => $errors))['output'];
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

// Where in $to, by $mounts, a mirror of $from less $skip must leave a mounted filesystem: $from has no folder there. One of a ZFS snapshot is
// read-only anyway, and rsync leaves out what is at or below a path in $skip.
function zfsmFolderMirrorMounts($from, $to, $skip, $mounts) {
	clearstatcache(true);
	$written = array_filter($mounts, function($mount) { return $mount[2] !== 'zfs' || strpos($mount[0], '@') === false; });
	return array_values(array_filter(zfsmFolderMountsIn($to, $written), function($in) use ($from, $skip) {
		foreach ($skip as $path) if (zfsmStartsWith($in.'/', $path.'/')) return false;
		return !zfsmFolderHas($from, $in);
	}));
}

// rsync's rules for a mirror: --delete leaves what is at $mounts, as behind a user share -x can't tell a mounted filesystem. In a pattern with a wildcard, \ escapes.
function zfsmFolderMountRules($mounts) {
	return array_map(function($in) { return '--filter=P /'.addcslashes($in, '\\*?[').'/***'; }, $mounts);
}

// rsync's rules for a mirror of $from: --delete leaves dated versions, but where the folder in $from (no link to one) holds one, as those it
// lacks were removed from it. With $from not read through they all stay, and those at its top do: zfsmFolderMirrorOf's.
function zfsmFolderKeepRules($from) {
	$dated = array(ZFSM_FOLDER_VERSION_GLOB, ZFSM_FOLDER_VERSION_GLOB.'.part');
	$found = runProcess('find', array($from.'/', '-mindepth', '2', '-type', 'd', '(', '-name', $dated[0], '-o', '-name', $dated[1], ')', '-printf', '%P\0', '-prune'));
	$paths = ($found['code'] ?? 1) === 0 ? array_filter(explode("\0", $found['output']), 'strlen') : array();
	$rules = array();
	// The first rule that matches counts; /*** is a folder and all in it. In a pattern with a wildcard, \ escapes.
	foreach (array_unique(array_map('dirname', $paths)) as $in) foreach ($dated as $name) $rules[] = '--filter=R /'.addcslashes($in, '\\*?[').'/'.$name.'/***';
	foreach ($dated as $name) $rules[] = '--filter=P '.$name.'/';
	return $rules;
}

// Each path rsync's --debug=FILTER $output says one of zfsmFolderKeepRules' last rules kept, in its whole lines, a byte that can't be printed as \#ooo.
function zfsmFolderStayed($output) {
	preg_match_all('/^\[generator\] protecting directory (.+) because of pattern '.preg_quote(ZFSM_FOLDER_VERSION_GLOB, '/').'(?:\.part)?\/\n/m', $output, $lines);
	return $lines[1];
}
