<?php
// Folder copies (records: ZFSMScheduleFolders.php): where each copies (<folder>/<pool>_<dataset>) and their runs. Where a folder and
// its copies are: ZFSMFolderPlace.php; one dataset's rsync: ZFSMFolderRsync.php.

define('ZFSM_FOLDER_TITLE', 'ZFS Folder Copies');
// On each snapshot a run takes, its schedule's id: a run removes only its own.
define('ZFSM_FOLDER_TAG', 'zfs.master:folder');
define('ZFSM_FOLDER_SNAPSHOT', 'zfsm-folder-');

// The folder $zdataset's copy goes into, cache/appdata's cache_appdata: the script's name too, so its copies carry on.
function zfsmFolderName($zdataset) {
	return preg_replace('#/#', '_', $zdataset, 1);
}

// Where $job copies its dataset: the folder it makes inside the one it names; Copy Every Dataset to a Folder's, that folder.
function zfsmFolderTop($job) {
	return $job['dest'].($job['dataset'] === '' ? '' : '/'.zfsmFolderName($job['dataset']));
}

// The dataset whose copy holds $job's copy of $zdataset: its own, or under Copy Every Dataset to a Folder the one at the top of its pool (pool/x).
function zfsmFolderTopOf($job, $zdataset) {
	return $job['dataset'] !== '' ? $job['dataset'] : implode('/', array_slice(explode('/', $zdataset, 3), 0, 2));
}

// Where $job copies $zdataset in $folder (its own as named when null): inside the copy of the dataset that holds it (zfsmFolderTopOf).
function zfsmFolderOf($job, $zdataset, $folder = null) {
	$top = zfsmFolderTopOf($job, $zdataset);
	return ($folder ?? $job['dest']).'/'.zfsmFolderName($top).substr($zdataset, strlen($top));
}

// Each folder copy a rename of $from to $to moved ($before and $after it, by id): what it copies into now, and that the old copy, if any, stays;
// or that its folder is gone, as one in the dataset renamed goes with it. Two of one dataset share its line.
function zfsmFolderMoved($before, $after, $from, $to) {
	$said = array();
	foreach ($after as $id => $job) {
		$was = $before[$id] ?? null;
		if (!zfsmScheduleFolders($job) || $job['every'] === 'none' || $was === null) continue;
		$places = $job['dataset'] === '' ? zfsmFolderEveryMoved($was, $job, $before, $after, $from, $to)
			: ($was['dataset'] === $job['dataset'] ? null : array(zfsmFolderTop($was), zfsmFolderTop($job)));
		if ($places === null) continue;
		$stays = is_dir(zfsmStatePath($places[0])) && !zfsmFolderOldGoes($job, $from, $places[0], $after);
		$note = !is_dir(zfsmStatePath($job['dest'])) ? 'its folder is not there now, so it copies nothing until you set its folder again: '.$job['dest']
			: 'copies into '.$places[1].' from its next run'.($stays ? '; the copy of the old name stays as it was until you remove it: '.$places[0] : '');
		$what = zfsmScheduleWhat($job);
		$said[$what] = isset($said[$what]) ? $said[$what].'; '.$note : $note;
	}
	return $said;
}

// Where Copy Every Dataset to a Folder ($was before, $job after) copied $from and copies $to, when $from was at the top of a pool, both follow
// it and its Leave Out leaves $to in: a copy below another's goes with that one's next run. Null otherwise.
function zfsmFolderEveryMoved($was, $job, $before, $after, $from, $to) {
	$kind = zfsmScheduleKindOf($job);
	if (substr_count($from, '/') !== 1 || (zfsmScheduleFollowed($from, $before, $kind)['id'] ?? null) !== $job['id']) return null;
	if ((zfsmScheduleFollowed($to, $after, $kind)['id'] ?? null) !== $job['id'] || zfsmScheduleLeaveOutBy($job, $to) !== null) return null;
	return array(zfsmFolderOf($was, $from), zfsmFolderOf($job, $to));
}

// Whether $old, $job's copy of $from before a rename, is inside the place in $job's folder of the dataset above $from ($jobs after it): a run
// of what copies that one may remove it, as it no longer leaves a place for $from there.
function zfsmFolderOldGoes($job, $from, $old, $jobs) {
	$parent = (string)substr($from, 0, (int)strrpos($from, '/'));
	$above = zfsmScheduleFollowed($parent, $jobs, zfsmScheduleKindOf($job));
	return $above !== null && zfsmFolderOf($above, $parent).'/'.basename($from) === $old;
}

function zfsmFolderHead($job) {
	return 'Folder copies of '.($job['dataset'] === '' ? 'every dataset' : $job['dataset'].' and below');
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
	$copies = zfsmFolderCopies($job, $folder, $jobs, $mounts, $rows);
	$mounted = zfsmFolderMounted($mounts);
	$left = zfsmFolderLeft($job, $datasets, $rows, $mounted);
	$todo = array_values(array_diff($datasets, array_keys($left)));
	$clashes = zfsmFolderClashes($job, $todo, $jobs);
	$made = 0;
	$problems = array_values(array_unique($clashes));
	$held = array();
	list($running, $onArray) = array('', null);
	foreach ($todo as $zdataset) {
		if (zfsmJobStopping()) {
			$problems[] = $zdataset.' and the datasets after it were not copied: '.ZFSM_JOBS_STOP_WHY;
			break;
		}
		if (isset($clashes[zfsmFolderTopOf($job, $zdataset)])) continue;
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
	return array(zfsmFolderHead($job).': '.$made.' of '.count($todo).' dataset(s) copied'.zfsmScheduleLeaveOutRan($listed, $job, $jobs).($left ? '. Left out: '.zfsmKeepFirst($left) : '')
		.($unread !== '' ? '. Not every dataset could be read: '.$unread : '').($problems ? '. '.zfsmKeepFirst($problems) : '')
		.($held ? '. Not copied while a '.$running.' runs, as each reads or writes an array disk; the first run after it copies them: '.zfsmKeepFirst($held, ', ') : ''),
		zfsmScheduleTakenBeforeProblem($held, $made, $problems || $unread !== '' || ($made === 0 && !$held)));
}

// A run with no dataset to copy: why, and whether that is a problem; a pool not imported (an array stopped) is none, as is no dataset for
// Copy Every Dataset to a Folder.
function zfsmFolderNone($job, $listed, $unread) {
	$not = zfsmFolderHead($job).' not made: ';
	if ($unread !== '') return array($not.'the datasets could not be read: '.$unread, true);
	if ($job['dataset'] === '') return array($not.'no pool has a dataset it copies', null);
	if (!isset(zfsmScheduleListed($listed)[0][explode('/', $job['dataset'])[0]])) return array($not.'its pool is not imported', null);
	$fix = zfsmTakeOverLiftsListed($job['dataset'], $listed) ? 'Take it over in its Schedules, or remove' : 'Remove';
	return array($not.zfsmScheduleSnapshotNot($job['dataset'], $listed).'. '.$fix.' its schedule in Settings', true);
}

// Of $datasets, the run's of $job in $rows, each it leaves out, and each in its reach that every schedule skips: why, by name.
function zfsmFolderLeft($job, $datasets, $rows, $mounted) {
	$left = zfsmFolderSkipped($job, $rows);
	foreach ($datasets as $zdataset) {
		$why = zfsmFolderLeftOut(zfsmFolderTopOf($job, $zdataset), $zdataset, $rows, $mounted);
		if ($why !== '') $left[$zdataset] = $why;
	}
	ksort($left, SORT_STRING);
	return $left;
}

// Of $rows in $job's reach, each that every schedule skips (zfsmScheduleSkippedWarning), so a run does not take: why, by name. Its reach: its
// dataset and below, or for Copy Every Dataset to a Folder each dataset but a pool's own and those its Leave Out leaves out.
function zfsmFolderSkipped($job, $rows) {
	$skipped = array();
	foreach ($rows as $zdataset => $row) {
		$reach = $job['dataset'] !== '' ? zfsmUnderAny($zdataset, array($job['dataset'])) : !zfsmScheduleRootOut($job, $zdataset) && zfsmScheduleLeaveOutBy($job, $zdataset) === null;
		$warning = $reach ? zfsmScheduleSkippedWarning($zdataset, $row) : null;
		if ($warning !== null) $skipped[$zdataset] = $warning['fact'];
	}
	return $skipped;
}

// Under Copy Every Dataset to a Folder, why its run copies none of the dataset at the top of a pool (zfsmFolderTopOf) of any in $todo, by that
// name: the copy of another goes where its copy does, or a dataset's own folder copy in $jobs into its folder goes there or inside it. Each
// run would remove what the other copied.
function zfsmFolderClashes($job, $todo, $jobs) {
	if ($job['dataset'] !== '') return array();
	$names = array();
	foreach ($todo as $zdataset) $names[zfsmFolderName(zfsmFolderTopOf($job, $zdataset))][zfsmFolderTopOf($job, $zdataset)] = true;
	$clashes = array();
	foreach ($names as $name => $tops) {
		$tops = array_keys($tops);
		$both = implode(', ', array_slice($tops, 0, -1)).' and '.end($tops).' were not copied, as their copies would go into one folder: rename one, or leave one out';
		foreach ($tops as $top) {
			$clash = count($tops) > 1 ? $both : zfsmFolderOwnClash($job, $top, $name, $jobs);
			if ($clash !== '') $clashes[$top] = $clash;
		}
	}
	return $clashes;
}

// Why Copy Every Dataset to a Folder ($job) copies none of $top, whose copy is $name: a dataset's own folder copy into its folder, not
// one below $top that takes its place there, goes there or inside it; '' when none does.
function zfsmFolderOwnClash($job, $top, $name, $jobs) {
	foreach (array_filter(zfsmFolderCopying($jobs), zfsmFolderInto($job['dest'])) as $own) {
		$its = zfsmFolderName($own['dataset']);
		if (($its === $name || zfsmStartsWith($its, $name.'/')) && !zfsmUnderAny($own['dataset'], array($top))) {
			return $top.' was not copied, as the folder copy of '.$own['dataset'].' goes into the same folder: rename one, or leave '.$top.' out';
		}
	}
	return '';
}

// Why a run of $job, a folder copy, would copy nothing of $zdataset now (listed as $row, zfsmScheduleListed's; null when unread: only its
// folder's reason), as zfsmFolderLeft says it from a read of the dataset whose copy holds it (zfsmFolderTopOf), or why that read failed; '' when it would.
function zfsmFolderNotTaken($job, $zdataset, $row, $mounts, $wait) {
	$place = zfsmFolderPlace($job['dest'], $mounts)[1];
	if ($place !== '' || $row === null) return $place;
	$top = zfsmFolderTopOf($job, $zdataset);
	$read = $top === $zdataset ? array() : zfsmReadWithin($wait, 'zfs', array_merge(ZFSM_SCHEDULE_COVERED, array('-d', '0', $top)));
	$read = array('code' => zfsmListCode($read, 'zfsmScheduleCoveredLine')) + $read;
	$rows = array($zdataset => $row) + zfsmScheduleListed($read)[0];
	if (!isset($rows[$top])) return zfsmScheduleSnapshotNot($top, $read);
	return zfsmFolderLeft($job, array($zdataset), $rows, zfsmFolderMounted($mounts))[$zdataset] ?? '';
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

// Destroys $snapshot, which a run of schedule $id took: '' when it went or was not there, else why not. One it did not take stays.
function zfsmFolderDrop($snapshot, $id) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', ZFSM_FOLDER_TAG, $snapshot));
	if (($read['code'] ?? 1) !== 0) return zfsmDatasetMissingSaid($read['output'] ?? '') ? '' : 'whether its snapshot is there could not be read: '.zfsmCommandError($read, 'zfs get failed');
	if (trim((string)$read['output']) !== $id) return 'a snapshot of the name this schedule gives is there, which it did not take: rename or destroy it';
	$gone = runProcess('zfs', array('destroy', $snapshot));
	return ($gone['code'] ?? 1) === 0 ? '' : 'its snapshot could not be destroyed: '.zfsmCommandError($gone, 'zfs destroy failed');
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
		$to = zfsmFolderOf($job, $zdataset, $folder);
		list($landed, $said) = zfsmFolderSend($zdataset, $mount, $from, $folder, $to, array_merge($below, zfsmFolderInside($copies, $mount)));
		if ($landed && $said === '') $said = zfsmFolderHeld($zdataset, $from, $below);
		$dropped = zfsmFolderDrop($snapshot, $job['id']);
		if ($dropped === '') return array($landed, $said);
		return array($landed, $said !== '' ? $said.'. '.ucfirst($dropped) : $zdataset.' was copied, but '.$dropped);
	} finally {
		zfsmJobUnlock($lock);
	}
}
