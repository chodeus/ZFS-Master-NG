<?php
// Folder copies (ZFSMFolder.php): one dataset's copy from its snapshot by rsync, and the folders it goes into made.

// rsync of $zdataset's snapshot at $from, less $skip, into $to (made in $folder), sharing files with $link ($stayed: zfsmFolderRsync's):
// array(whether it landed, what went wrong or ''). A snapshot not mounted at $from would read as an empty folder, and --delete would then empty the copy.
function zfsmFolderSend($zdataset, $mount, $from, $folder, $to, $skip, $link = null, &$stayed = null) {
	clearstatcache();
	$live = @stat($mount);
	$snap = @stat($from.'/.');
	if ($live === false || $snap === false || $live['dev'] === $snap['dev']) return array(false, $zdataset.' was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was');
	$mounts = zfsmFolderMounts();
	$why = zfsmFolderMake($folder, $to, $mounts);
	if ($why !== '') return array(false, $zdataset.' was not copied: '.$why);
	if ($stayed !== null) $stayed['mounts'] = zfsmFolderMirrorMounts($from, $to, $skip, $mounts);
	zfsmCopyProgress('replicate_start', array('dataset' => $zdataset, 'total' => null));
	try {
		list($code, $error) = zfsmFolderRsync($zdataset, $from, $to, $skip, $link, $stayed);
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

// $to's folders below $folder made as needed, through no link, and $to on $folder's own disk or pool, which by $mounts, just read, is still
// one (a run waits between datasets): '' or why not, which names no path.
function zfsmFolderMake($folder, $to, $mounts) {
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

// rsync -aHx --delete of $from into $to, less $skip ('': all), a file as in $link a hard link to it; its bytes go to the row every 2 s, an array
// stop (zfsmJobsStop) ends it: array(its exit code, its first line of errors). A mirror's $stayed: what is at its 'mounts' stays in $to, and dated versions by zfsmFolderKeepRules, each one's path added to its 'versions'.
function zfsmFolderRsync($zdataset, $from, $to, $skip, $link = null, &$stayed = null) {
	$excludes = array_map(function($path) { return '--exclude=/'.($path === '' ? '*' : zfsmFolderPattern($path)); }, $skip);
	$command = array_merge(array('rsync', '-aHx', '--delete', '--info=progress2'), $link === null ? array() : array('--link-dest='.$link), $excludes,
		$stayed === null ? array() : array_merge(array('--debug=FILTER'), zfsmFolderMountRules($stayed['mounts']), zfsmFolderKeepRules($from)), array($from.'/', $to.'/'));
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
		foreach ($skip as $path) if ($path === '' || zfsmStartsWith($in.'/', $path.'/')) return false;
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
