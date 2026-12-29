<?php
// Folder copies (ZFSMFolder.php): what a folder is on (the kernel's mounts, a user share's settings), where its files and each folder copy
// are, which of Copy Every Dataset to a Folder's would go into one and why, and where each dataset is mounted.

// $dest as a run copies into it, by the kernel's $mounts (zfsmFolderMounts): array(its real path, '') or array(null, why not). On tmpfs
// (/ and /mnt on Unraid) it would fill RAM.
function zfsmFolderPlace($dest, $mounts) {
	clearstatcache();
	return zfsmFolderPlaceOn($dest, is_dir(zfsmStatePath($dest)) ? (string)realpath(zfsmStatePath($dest)) : '', $mounts);
}

// zfsmFolderPlace of $dest, at $real ('' when it is not there) by $mounts, those of the server it is on.
function zfsmFolderPlaceOn($dest, $real, $mounts) {
	if ($real === '') return array(null, 'the folder is not there: is the disk or pool it is on mounted? Folder: '.$dest);
	$type = $mounts === null ? null : (zfsmFolderMountOf($real, $mounts)[1] ?? null);
	if ($type === null) return array(null, 'what the folder is on could not be read from /proc/self/mounts. Folder: '.$dest);
	if (zfsmFolderInRam($type)) return array(null, 'the folder is in RAM ('.$type.'), not on a disk or pool: is the disk or pool it should be on mounted? Folder: '.$dest);
	return array($real, '');
}

// Whether a filesystem of $type keeps its files in RAM.
function zfsmFolderInRam($type) {
	return in_array($type, array('tmpfs', 'rootfs', 'ramfs'), true);
}

// The kernel's mounts, each array(what, where, type); null when unread.
function zfsmFolderMounts() {
	return zfsmFolderMountsOf(@file(zfsmStatePath('/proc/self/mounts'), FILE_IGNORE_NEW_LINES) ?: array());
}

// zfsmFolderMounts from the $lines of a server's /proc/self/mounts.
function zfsmFolderMountsOf($lines) {
	$mounts = array();
	foreach ($lines as $line) {
		$field = explode(' ', $line);
		if (count($field) >= 3) $mounts[] = array(zfsmUnescapeMount($field[0]), zfsmUnescapeMount($field[1]), $field[2]);
	}
	return $mounts ?: null;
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

// Where in $path a filesystem is mounted, relative to it ('' for at it), also on the disks and pools behind a user share (zfsmFolderPlaces).
function zfsmFolderMountsIn($path, $mounts) {
	$in = array();
	foreach (zfsmFolderPlaces($path, $mounts) as $place) {
		foreach ($mounts as list(, $at)) if (zfsmStartsWith($at.'/', $place.'/')) $in[] = (string)substr($at, strlen($place) + 1);
	}
	return array_values(array_unique($in));
}

// Whether a run into $folder reads or writes an array disk (Unraid mounts each at /mnt/diskN, a ZFS one's datasets below it): the
// folder is there now at one of its places (zfsmFolderPlaces), or its user share may put new files there.
function zfsmFolderOnArray($folder, $mounts) {
	foreach (zfsmFolderPlaces($folder, $mounts) as $place) {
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

// Of $copies (zfsmFolderCopies), those inside the dataset mounted at $mount, relative to it, '' for one at $mount: its copy leaves them out,
// or each run would copy the copies before it.
function zfsmFolderInside($copies, $mount) {
	$base = rtrim($mount, '/').'/';
	$inside = array();
	foreach ($copies as $path) if (zfsmStartsWith($path.'/', $base)) $inside[] = (string)substr($path, strlen($base));
	return $inside;
}

// $job's copy in $folder, where it is, and each folder copy's in $jobs by its folder as named, no disk read for it (zfsmFolderTopPlaces):
// a run leaves each out, or two copies in one dataset would copy each other at every run. One on a host is in no dataset here.
function zfsmFolderCopies($job, $folder, $jobs, $mounts) {
	$copies = $job['server'] === '' ? zfsmFolderTopPlaces($job, $folder, $mounts) : array();
	foreach (zfsmFolderCopying($jobs) as $other) if ($other['server'] === '') $copies = array_merge($copies, zfsmFolderNamedPlaces($other, $mounts));
	return array_values(array_unique($copies));
}

// zfsmFolderPlace of $job's folder; for one on a host, which only its run and Save ask, no place, and why not only when Settings has no such host.
function zfsmFolderHere($job, $mounts) {
	if ($job['server'] === '') return zfsmFolderPlace($job['dest'], $mounts);
	$host = zfsmReplicaRemote($job['server'], 'hosts');
	return array(null, is_string($host) ? lcfirst($host) : '');
}

// Where $job's copy is by its folder as named (zfsmFolderTopPlaces); on a host, that alone.
function zfsmFolderNamedPlaces($job, $mounts) {
	return $job['server'] === '' ? zfsmFolderTopPlaces($job, zfsmStatePath($job['dest']), $mounts) : array(zfsmFolderTop($job));
}

// Where $job's copy is with its folder at $folder: at each place of that (zfsmFolderPlaces). Copy Every Dataset to a Folder's is the folder:
// no copy holds any of it, a copy left from an old name or of a pool not imported now included.
function zfsmFolderTopPlaces($job, $folder, $mounts) {
	return array_map(function($place) use ($job) { return $place.($job['dataset'] === '' ? '' : '/'.zfsmFolderName($job['dataset'])); }, zfsmFolderPlaces($folder, $mounts));
}

// Copy Every Dataset to a Folder copies none of each dataset at the top of a pool (zfsmFolderTopOf) of $todo whose copy goes where another's
// does, or where or around a dataset's own folder copy in $jobs into its folder: by name, array(those of its name, that own's dataset or '').
function zfsmFolderClashes($job, $todo, $jobs) {
	if ($job['dataset'] !== '') return array();
	$names = array();
	foreach ($todo as $zdataset) $names[zfsmFolderName(zfsmFolderTopOf($job, $zdataset))][zfsmFolderTopOf($job, $zdataset)] = true;
	$clashes = array();
	foreach ($names as $name => $tops) foreach (array_keys($tops) as $top) {
		$own = count($tops) > 1 ? '' : zfsmFolderOwnClash($job, $top, $name, $jobs);
		if (count($tops) > 1 || $own !== '') $clashes[$top] = array(array_keys($tops), $own);
	}
	return $clashes;
}

// The dataset whose own folder copy into the folder of Copy Every Dataset to a Folder ($job) goes where $top's copy, $name, does or inside
// it, not one below $top that takes its place there; '' when none does.
function zfsmFolderOwnClash($job, $top, $name, $jobs) {
	foreach (array_filter(zfsmFolderCopying($jobs), zfsmFolderInto($job['dest'], $job['server'])) as $own) {
		$its = zfsmFolderName($own['dataset']);
		if (($its === $name || zfsmStartsWith($its, $name.'/')) && !zfsmUnderAny($own['dataset'], array($top))) return $own['dataset'];
	}
	return '';
}

// What a run says of $top's clash (zfsmFolderClashes).
function zfsmFolderClashRan($top, $clash) {
	list($tops, $own) = $clash;
	return $own !== '' ? $top.' was not copied, as the folder copy of '.$own.' goes into the same folder: rename one, or leave '.$top.' out'
		: zfsmFolderAnd($tops).' were not copied, as their copies would go into one folder: rename one, or leave one out';
}

// Why runs copy none of $top now, for the dialog and a rename: its clash (zfsmFolderClashes).
function zfsmFolderClashSaid($top, $clash) {
	list($tops, $own) = $clash;
	return ($own !== '' ? $top.' and the folder copy of '.$own : zfsmFolderAnd($tops)).' would go into one folder: rename one, or leave '.($own !== '' ? $top : 'one').' out';
}

function zfsmFolderAnd($names) {
	return implode(', ', array_slice($names, 0, -1)).' and '.end($names);
}

// The datasets the kernel has mounted, by name: where each is.
function zfsmFolderMounted($mounts) {
	$mounted = array();
	foreach ($mounts as list($what, $at, $type)) if ($type === 'zfs') $mounted[$what] = $at;
	return $mounted;
}
