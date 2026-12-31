<?php
// Who uses a dataset or a folder: containers, VMs, programs, mounts and disk images, and what zfs's 'is busy' means. Reads only.

function zfsmUnescapeMount($field) {
	return preg_replace_callback('/\\\\([0-7]{3})/', function($match) { return chr(octdec($match[1])); }, $field);
}

// [filesystem type, source, root inside that filesystem, mount point, device, the peer groups it shares mounts with or takes them from, its ID, the ID of the
// mount it is in] for each mountinfo line.
function zfsmMountinfoRows($mountinfo) {
	$rows = array();
	foreach (zfsmLines($mountinfo) as $line) {
		$sides = explode(' - ', $line, 2);
		$after = explode(' ', $sides[1] ?? '');
		$before = explode(' ', $sides[0]);
		preg_match_all('/ (?:shared|master):(\d+)/', $sides[0], $groups);
		if (isset($after[1])) $rows[] = array($after[0], zfsmUnescapeMount($after[1]), zfsmUnescapeMount($before[3] ?? ''), zfsmUnescapeMount($before[4] ?? ''), $before[2] ?? '', $groups[1], $before[0], $before[1] ?? '');
	}
	return $rows;
}

// The mounts of $dataset, and with $below of those below it and of their snapshots: [dataset, mount point, the peer groups of the mount it is in, its place in
// that one's filesystem] for each.
function zfsmDatasetMounts($mountinfo, $dataset, $below = true) {
	$rows = zfsmMountinfoRows($mountinfo);
	$by_id = array_column($rows, null, 6);
	$mounts = array();
	foreach ($rows as $row) {
		if ($row[0] !== 'zfs' || !($below ? zfsmUnderAny(explode('@', $row[1], 2)[0], array($dataset)) : $row[1] === $dataset)) continue;
		$in = $by_id[$row[7]] ?? null;
		$mounts[] = array($row[1], $row[3], $in[5] ?? array(), $in === null ? null : zfsmPathMoved($row[3], $in[3], $in[2]));
	}
	return $mounts;
}

// What is mounted inside one of $ats, and its /mnt/user view, each => null (zfsmUnderName): the files there are another dataset's.
function zfsmMountedInsideNames($mountinfo, $ats) {
	$inside = array_filter(array_column(zfsmMountinfoRows($mountinfo), 3), function($at) use ($ats) { return zfsmUnderAny($at, $ats) && !in_array($at, $ats, true); });
	return array_fill_keys(array_merge($inside, preg_filter('/^/', '/mnt/user', zfsmShareViews($inside))), null);
}

// One direction only: a container binding all of /mnt/user is not a user of every share. $but: of $shares, what is in another dataset.
function zfsmMountinfoHasShare($mountinfo, $shares, $but = array()) {
	foreach (zfsmMountinfoRows($mountinfo) as $row) if ($row[0] === 'fuse.shfs' && zfsmUnderAny($row[2], $shares) && !zfsmUnderAny($row[2], $but)) return true;
	return false;
}

// /mnt/<pool>/<share> as Unraid's user shares see it: '/<share>'. A snapshot preview's folder is none.
function zfsmShareViews($paths) {
	$shares = array();
	foreach ($paths as $path) if (!zfsmUnderAny($path, array(ZFSM_PREVIEW_ROOT)) && preg_match('~^/mnt/[^/]+(/.+)$~', $path, $match) === 1) $shares[] = $match[1];
	return $shares;
}

function zfsmContainerNames($ps_output) {
	$names = array();
	foreach (zfsmLines($ps_output) as $row) {
		$parts = explode(' ', $row, 2);
		if (count($parts) === 2) $names[$parts[0]] = $parts[1];
	}
	return $names;
}

function zfsmReadContainerNames() {
	$result = zfsmReadWithin(3, 'docker', array('ps', '--no-trunc', '--format', '{{.ID}} {{.Names}}'));
	return $result['code'] === 0 ? zfsmContainerNames($result['output'] ?? '') : array();
}

// The full ID of the container a process runs in, '' for none.
function zfsmProcessContainer($base) {
	return preg_match('~(?:/docker/|docker-)([a-f0-9]{64})~', (string)@file_get_contents($base.'/cgroup'), $match) === 1 ? $match[1] : '';
}

// Unraid's own process for /mnt/user, which opens each file there for the program that asked for it: never one to stop.
function zfsmProcessShfs($base) {
	return trim((string)@file_get_contents($base.'/comm')) === 'shfs';
}

// What stops a process that uses a folder (zfsmFolderUsers).
function zfsmProcessKind($base) {
	return zfsmProcessShfs($base) ? 'shfs' : (zfsmProcessContainer($base) ?: zfsmProcessVm($base)[0]);
}

// How a process that uses something is named: by its container, or the VM it runs. smbd names itself smbd[<address>, which Linux cuts to 15 characters: what is
// left can be another computer's address.
function zfsmProcessName($base) {
	static $containers = null;
	$container = zfsmProcessContainer($base);
	if ($container === '') {
		$vm = zfsmProcessVm($base)[1];
		if ($vm !== '') return 'VM '.zfsmSafeText($vm);
		$command = zfsmSafeText(trim((string)@file_get_contents($base.'/comm')));
		$pid = (int)basename($base);
		return zfsmStartsWith($command, 'smbd[') ? 'a computer on the network (process smbd, pid '.$pid.')' : 'process '.$command.' (pid '.$pid.')';
	}
	if ($containers === null) $containers = zfsmReadContainerNames();
	return 'container '.($containers[$container] ?? substr($container, 0, 12));
}

// Those of the server's $names (zfsmUnderName) that are in /mnt/user, as a namespace has them that has all of it mounted, or a folder above them.
function zfsmShareNames($mountinfo, $names) {
	$its = array();
	$rows = array_filter(zfsmMountinfoRows($mountinfo), function($row) { return $row[0] === 'fuse.shfs'; });
	foreach ($names as $name => $folder) foreach ($rows as $row) {
		$at = zfsmPathMoved($name, '/mnt/user'.$row[2], $row[3]);
		if ($at === null) continue;
		// To the end when it is there already: zfsmUnderName needs those that come with null last.
		unset($its[$at]);
		$its[$at] = $folder;
	}
	return $its;
}

// Whether a namespace began as a copy of the $server's, as a VM's and the Docker service's do: the same filesystem is at /.
function zfsmNamespaceCopied($mountinfo, $server) {
	$root = function($mounts) { return array_column(zfsmMountinfoRows($mounts), 4, 3)['/'] ?? null; };
	return $root($server) !== null && $root($mountinfo) === $root($server);
}

// How a namespace with $mounts of a dataset (zfsmDatasetMounts), $through: with its share too, uses it, '' when it only can, and its mount points there. An unmount
// on the server, $here there, takes those at the same place in a folder that follows the server's (Docker's Read/Write - Slave), unless a process there uses it.
function zfsmNamespaceUse($mounts, $here, $through) {
	$names = array();
	foreach ($mounts as list($name, $at, $groups, $place)) {
		$follows = array_filter($here, function($own) use ($name, $groups, $place) { return array($own[0], $own[3]) === array($name, $place) && array_intersect($own[2], $groups); });
		if (!$follows) return array('has it mounted', array());
		$names[] = $at;
	}
	return array($through ? 'may be using it through /mnt/user' : '', $names);
}

// The mountpoints under a dataset, or $mounted for it alone, plus their /mnt/user views, each => the folder it comes with (zfsmUnderName), the share views
// alone, and the devices of its volumes and of their partitions; null when zfs can't list them.
function zfsmDatasetPaths($dataset, $mounted = null) {
	$mounts = runProcess('zfs', array_merge(array('list', '-H'), $mounted === null ? array('-r') : array(), array('-t', 'filesystem,volume', '-o', 'name,mountpoint', $dataset)));
	if (($mounts['code'] ?? 1) !== 0) return null;
	$paths = $mounted ?? array();
	$views = $shares = $devices = array();
	foreach (zfsmLines($mounts['output'] ?? '') as $row) {
		$parts = explode("\t", $row);
		if ($mounted === null && count($parts) === 2 && ($parts[1][0] ?? '') === '/' && $parts[1] !== '/') $paths[] = rtrim($parts[1], '/');
		// udev writes a + for a space there.
		$device = $parts[1] === '-' ? @readlink(zfsmStatePath('/dev/zvol/').strtr($parts[0], ' ', '+')) : false;
		if ($device === false) continue;
		$devices[] = '/dev/'.basename($device);
		foreach (glob(zfsmStatePath('/dev/').basename($device).'p*') ?: array() as $partition) $devices[] = '/dev/'.basename($partition);
	}
	// Each folder at a pool's root is a share.
	foreach ($paths as $path) if (dirname($path) === '/mnt') $paths = array_merge($paths, glob($path.'/*', GLOB_ONLYDIR) ?: array());
	foreach ($paths as $path) foreach (zfsmShareViews(array($path)) as $share) {
		$shares[] = $share;
		$views['/mnt/user'.$share] = $path;
	}
	return array(array_fill_keys($paths, '') + $views, $shares, $devices);
}

// Whether $at is under one of $names, and in the folder that name comes with, '' for none: through /mnt/user, a file of that name can be on another disk.
// Not when the deepest it is under comes with null, another dataset's: those are the last of $names.
function zfsmUnderName($at, $names) {
	$under = 0;
	foreach ($names as $name => $folder) {
		if ($folder === null && !$under) return false;
		$real = strlen($name) > $under ? zfsmPathMoved($at, $name, (string)$folder) : null;
		if ($real === null) continue;
		if ($folder === null) return false;
		if ($folder === '' || file_exists($real)) $under = strlen($name);
	}
	return $under > 0;
}

// A process whose working directory or an open file is under $names (zfsmUnderName), as its namespace has them, a volume first; '' when it has none.
function zfsmProcessUser($base, $names) {
	$links = array(@readlink($base.'/cwd'));
	foreach (glob($base.'/fd/*', GLOB_NOSORT) ?: array() as $fd) $links[] = @readlink($fd);
	foreach (array_merge(preg_grep('~^/dev/zd~', $links), $links) as $link) {
		if (!is_string($link) || !zfsmUnderName($link, $names)) continue;
		return zfsmProcessShfs($base) ? zfsmSafeText($link).' is open through /mnt/user' : zfsmProcessName($base).' is using '.zfsmSafeText($link);
	}
	return '';
}

// Each process but this one, its /proc folder => its mount namespace; a null when $seconds ran out before the last.
function zfsmProcesses($seconds, $proc) {
	$deadline = microtime(true) + $seconds;
	foreach (glob($proc.'/[0-9]*', GLOB_ONLYDIR) ?: array() as $base) {
		if (microtime(true) > $deadline) {
			yield $base => null;
			return;
		}
		$namespace = @readlink($base.'/ns/mnt');
		if ((int)basename($base) !== getmypid() && $namespace !== false) yield $base => $namespace;
	}
}

// What the kernel's iSCSI target has open, which no process or holder shows: [the device, or the path of the image file, its name there].
function zfsmTargetHolds() {
	$holds = array();
	foreach (glob(zfsmStatePath('/sys/kernel/config/target/core').'/*/*/info') ?: array() as $info) {
		if (preg_match('/^\s+(?:iBlock device: (\S+) |TCM FILEIO ID: \d+ +File: (.+)  Size: \d+  Mode: )/m', (string)@file_get_contents($info), $found) !== 1) continue;
		$at = $found[2] ?? '/dev/'.$found[1];
		// Its path is as its owner typed it; a volume can be given as a file too, by its link under /dev/zvol.
		if (strncmp($at, '/dev/', 5) !== 0) $at = realpath($at) ?: $at;
		elseif (($link = @readlink(zfsmStatePath($at))) !== false) $at = '/dev/'.basename($link);
		$holds[] = array($at, basename(dirname($info)));
	}
	return $holds;
}

// Which of $devices (zfsmDatasetPaths) are mounted, are open for iSCSI, or have a device made on them, as an encrypted disk does: no process shows it.
function zfsmVolumesHeld($mountinfo, $devices) {
	$held = array();
	foreach (zfsmMountinfoRows($mountinfo) as $row) if (in_array($row[1], $devices, true)) $held[] = $row[1].' is mounted at '.zfsmSafeText($row[3]);
	foreach (zfsmTargetHolds() as $hold) if (in_array($hold[0], $devices, true)) $held[] = $hold[0].' is open for iSCSI as '.zfsmSafeText($hold[1]);
	foreach ($devices as $device) foreach (glob(zfsmStatePath('/sys/class/block').'/'.basename($device).'/holders/*') ?: array() as $holder) {
		$name = trim((string)@file_get_contents($holder.'/dm/name'));
		$held[] = $device.' is open as /dev/'.zfsmSafeText($name === '' ? basename($holder) : 'mapper/'.$name);
	}
	return $held;
}

// Disk images below one of $names (zfsmUnderName) that are mounted, as Unraid mounts docker.img and libvirt.img, or open for iSCSI: no process has the file open.
function zfsmImagesHeld($names) {
	$users = array();
	foreach (glob(zfsmStatePath('/sys/class/block').'/loop*/loop/backing_file') ?: array() as $loop) {
		$image = rtrim((string)@file_get_contents($loop), "\n");
		if (zfsmUnderName($image, $names)) $users[] = 'this server has a disk image mounted from '.zfsmSafeText($image);
	}
	foreach (zfsmTargetHolds() as $hold) if (zfsmUnderName($hold[0], $names)) $users[] = 'this server has a disk image open for iSCSI from '.zfsmSafeText($hold[0]);
	return $users;
}

// Who is using a dataset or one below it (zfsmDatasetUserKinds).
function zfsmDatasetUsers($dataset, $proc = '/proc', $seconds = 3, $volumes = true) {
	return array_keys(zfsmDatasetUserKinds($dataset, $proc, $seconds, $volumes));
}

// Who is using a dataset, and with $below those below it: containers holding it, processes with a file open under it, disk images held in it (zfsmImagesHeld),
// and what has one of its volumes, unless $volumes is false. Text => what stops it, as zfsmFolderUsers has it. Best effort.
function zfsmDatasetUserKinds($dataset, $proc = '/proc', $seconds = 3, $volumes = true, $below = true) {
	$server = (string)@file_get_contents($proc.'/self/mountinfo');
	$here = zfsmDatasetMounts($server, $dataset, $below);
	$ats = array_column($here, 1);
	$listed = zfsmDatasetPaths($dataset, $below ? null : $ats);
	list($names, $shares, $devices) = $listed ?? array(array(), array(), array());
	if (!$volumes) $devices = array();
	// zfs lists no path for a legacy mountpoint.
	if ($listed !== null) $names += array_fill_keys($ats, '');
	$others = function($mountinfo, $ats) use ($below) { return $below ? array() : zfsmMountedInsideNames($mountinfo, $ats); };
	$not = $others($server, $ats);
	$names = array_diff_key($names, $not);
	// Each namespace => the names it can be used under there (zfsmUnderName).
	$disks = array_fill_keys($devices, '');
	$seen = array(@readlink('/proc/self/ns/mnt') => $names + $disks + $not);
	// Without $below, the server's mounts alone say where the dataset is.
	$unread = $listed === null ? 'zfs could not list its mountpoints' : (!$below && $server === '' ? 'the mount list could not be read' : '');
	$users = array_fill_keys($unread !== '' ? array('('.$unread.', so open files were not checked)') : array_merge(zfsmVolumesHeld($server, $devices), zfsmImagesHeld($names + $not)), '');
	foreach (zfsmProcesses($seconds, $proc) as $base => $namespace) {
		if ($namespace === null) {
			$users['(stopped looking after '.$seconds.' seconds, there may be more)'] = '';
			break;
		}
		if (!isset($seen[$namespace])) {
			$mountinfo = @file_get_contents($base.'/mountinfo');
			// A process that just exited leaves its namespace to the next one in it.
			if ($mountinfo === false) continue;
			$mounts = zfsmDatasetMounts($mountinfo, $dataset, $below);
			// A copy of the server's mounts is in the way of an unmount, not of a rollback: there only what is open counts.
			list($how, $its) = !$below && zfsmNamespaceCopied($mountinfo, $server) ? array('', array_column($mounts, 1))
				: zfsmNamespaceUse($mounts, $here, zfsmMountinfoHasShare($mountinfo, $shares, zfsmShareViews(array_keys($not))));
			$seen[$namespace] = array_fill_keys($its, '') + $disks + ($how === '' ? zfsmShareNames($mountinfo, $names + $not) : array()) + $others($mountinfo, $its);
			if ($how !== '') $users[zfsmProcessName($base).' '.$how] = zfsmProcessKind($base);
		}
		$user = $seen[$namespace] ? zfsmProcessUser($base, $seen[$namespace]) : '';
		if ($user !== '') $users[$user] = zfsmProcessKind($base);
	}
	return $users;
}

// $path as it is named where $from is $to; null when it is not at or below $from.
function zfsmPathMoved($path, $from, $to) {
	$from = rtrim($from, '/');
	return zfsmUnderAny($path, array($from)) ? rtrim($to, '/').substr($path, strlen($from)) : null;
}

// Where the folder $path is, as each mount table names it: its device => its path in that filesystem, and in the user shares when it can be in
// one; null when it could not be read. $mounts: this process's rows.
function zfsmMountPlace($path, $mounts) {
	$device = @stat($path)['dev'] ?? null;
	if ($device === null) return null;
	// Linux's own packing of major and minor (gnu_dev_major).
	$device = ((($device >> 8) & 0xfff) | (($device >> 32) & ~0xfff)).':'.(($device & 0xff) | (($device >> 12) & ~0xff));
	foreach ($mounts as $row) {
		$inside = $row[4] === $device ? zfsmPathMoved($path, $row[3], $row[2]) : null;
		if ($inside !== null) return array($device => $inside) + array_filter(array('fuse.shfs' => zfsmShareViews(array($path))[0] ?? ''));
	}
	return null;
}

// How the folder $path, which is at $place (zfsmMountPlace), shows among a namespace's $mounts: [each mount point that is it or part of it => how,
// its names below the others (zfsmUnderName), each of those others but the user shares => its peer groups].
function zfsmPlaceSeen($mounts, $place, $path) {
	$mounted = $names = $above = array();
	foreach ($mounts as $row) {
		$inside = $place[$row[4]] ?? $place[$row[0]] ?? null;
		if ($inside === null) continue;
		if (zfsmUnderAny($row[2], array($inside))) {
			$mounted[$row[3]] = $row[0] === 'fuse.shfs' ? 'may be using it through /mnt/user' : 'has it or part of it mounted';
			continue;
		}
		$below = zfsmPathMoved($inside, $row[2], $row[3]);
		if ($below === null) continue;
		$names[$below] = $row[0] === 'fuse.shfs' ? $path : '';
		if ($row[0] !== 'fuse.shfs') $above[$row[3]] = $row[5];
	}
	return array($mounted, $names, $above);
}

// Which of a namespace's mounts $above the folder (zfsmPlaceSeen) would not show a dataset made in its place, as Docker mounts a folder by default => how. They
// are in none of the peer groups of the server's own, $here; one just like the server's at the same place is a copy of it.
function zfsmPlaceApart($above, $here) {
	$groups = array_merge(array(), ...array_values($here));
	$apart = array_filter($above, function($its, $at) use ($here, $groups) { return $its !== ($here[$at] ?? null) && !array_intersect($its, $groups); }, ARRAY_FILTER_USE_BOTH);
	return array_fill_keys(array_keys($apart), 'has a folder above it mounted, and would find it empty');
}

// Who would lose the folder $path if a dataset took its place, by a mount, a disk image, an open file or a working directory: text => the full ID of the
// container it is, the UUID of the VM, 'shfs' for a file open through /mnt/user, '' for any other. null when none was found and not all could be read in $seconds.
function zfsmFolderUsers($path, $proc = '/proc', $seconds = 10) {
	$mounts = zfsmMountinfoRows((string)@file_get_contents($proc.'/self/mountinfo'));
	$place = zfsmMountPlace($path, $mounts);
	if ($place === null) return null;
	list($here, $names, $above) = zfsmPlaceSeen($mounts, $place, $path);
	$names += array_fill_keys(array_keys($here), '');
	$users = array_fill_keys(array_merge(array_map(function($at) { return 'this server has it or part of it mounted at '.zfsmSafeText($at); }, array_keys($here)), zfsmImagesHeld($names)), '');
	$self = @readlink('/proc/self/ns/mnt');
	$seen = array($self => $names);
	// A namespace that has the folder mounted is named once, whatever its processes have open.
	$named = array();
	foreach (zfsmProcesses($seconds, $proc) as $base => $namespace) {
		if ($namespace === null) return $users ? $users + array('(stopped looking after '.$seconds.' seconds, there may be more)' => '') : null;
		if (!isset($seen[$namespace])) {
			$mountinfo = @file_get_contents($base.'/mountinfo');
			if ($mountinfo === false) continue;
			list($mounted, $seen[$namespace], $its) = zfsmPlaceSeen(zfsmMountinfoRows($mountinfo), $place, $path);
			// A VM's namespace, and the Docker service's, starts as a copy of the server's, so what is mounted in both is not its own.
			$mounted = array_diff_key($mounted, $here) + zfsmPlaceApart($its, $above);
			if ($mounted) {
				$named[$namespace] = zfsmProcessName($base).' '.reset($mounted);
				$users[$named[$namespace]] = zfsmProcessKind($base);
			}
		}
		$user = isset($named[$namespace]) ? '' : zfsmProcessUser($base, $seen[$namespace]);
		if ($user === '') continue;
		$users[$user] = zfsmProcessKind($base);
		if ($namespace !== $self) $named[$namespace] = $user;
	}
	return $users;
}

// Who uses each busy subject (zfsmBusyExplained): the subject when it names a dataset (Lock names the one that was busy), else $dataset.
function zfsmExplainBusy($answer, $dataset, $again = true) {
	foreach ($answer['failed'] ?? array() as $subject => $message) $answer['failed'][$subject] = zfsmBusyExplained($message, zfsmValidDatasetName($subject) ? $subject : $dataset, $again);
	return $answer;
}

function zfsmUsingNow($users, $again = true) {
	return 'Using it now: '.implode('; ', array_slice($users, 0, 10)).($again ? '. Stop what uses it, then try again' : '');
}

// $message, with who uses $dataset when zfs says 'dataset is busy' (libzfs_util.c, libzfs_mount.c) or a name it quotes 'is busy' (libzfs_crypto.c), else
// what may hold it. Give it zfs's words only: a dataset named in the plugin's may hold them. $again: whether the user can do the same again.
function zfsmBusyExplained($message, $dataset, $again = true) {
	$plain = is_string($message) ? preg_replace("/'[^']*'/", "''", $message) : '';
	if (preg_match("/\\bdataset is busy\\b|'' is busy\\b/", $plain) !== 1) return $message;
	$users = zfsmDatasetUsers($dataset);
	if ($users) return rtrim($message, '. ').'. '.zfsmUsingNow($users, $again);
	// Lock and a switch unmount each dataset using the key before zfs unload-key: what still holds it is likely an open volume.
	if (strpos($plain, "Key unload error: '' is busy") === 0) return rtrim($message, '. ').'. No process using its files could be found: a volume that uses its key may be open, such as a running VM\'s disk.';
	// Only an unmount: a held snapshot's destroy is busy too (dsl_destroy.c).
	$inside = preg_match("/cannot unmount '(.*?)': pool or dataset is busy/", $message, $busy) === 1 ? zfsmMountedInside($dataset, $busy[1]) : array();
	return rtrim($message, '. ').'. '.($inside ? $inside[0].' is mounted inside the folder of '.$inside[1].', but is not below it by name, so zfs leaves it mounted: move its mountpoint or unmount it first.' : 'No process using it could be found; a reboot may clear a stale mount.');
}

// Of the host's mounts, a dataset mounted in $folder, that of $dataset or one below it, but not below it by name, which zfs unmount leaves (zfs_unmountall
// takes those below by name) and so finds busy: array(it, the nearest whose folder holds it); array() when none, or the mounts could not be read.
function zfsmMountedInside($dataset, $folder) {
	$mountinfo = @file_get_contents(zfsmStatePath('/proc/self/mountinfo'));
	$rows = array_filter(zfsmMountinfoRows(is_string($mountinfo) ? $mountinfo : ''), function($row) { return $row[0] === 'zfs'; });
	$ours = array_filter($rows, function($row) use ($dataset) { return zfsmUnderAny(explode('@', $row[1], 2)[0], array($dataset)); });
	foreach (array_diff_key($rows, $ours) as $row) {
		if (!zfsmStartsWith($row[3], rtrim($folder, '/').'/')) continue;
		$holders = array_filter($ours, function($owner) use ($row) { return zfsmStartsWith($row[3], rtrim($owner[3], '/').'/'); });
		usort($holders, function($left, $right) { return strlen($right[3]) <=> strlen($left[3]); });
		if ($holders) return array($row[1], $holders[0][1]);
	}
	return array();
}

?>
