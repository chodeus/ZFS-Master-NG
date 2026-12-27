<?php
// Folder copies (records: ZFSMScheduleFolders.php): where each copies (<folder>/<pool>_<dataset>) and their runs. Where a folder and
// its copies are: ZFSMFolderPlace.php; one dataset's rsync: ZFSMFolderRsync.php; a folder on a host: ZFSMFolderHost.php.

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

// The same as a message names it, with its server when that is another.
function zfsmFolderTopSaid($job) {
	return zfsmFolderTop($job).zfsmReplicaTargetOn($job);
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

// Each folder copy a rename of $from to $to moved ($before and $after it, by id): what it copies into now, and that the old copy, if any, or
// its dated versions stay; or that its folder is gone, as one in the dataset renamed goes with it. Two of one dataset share its line.
function zfsmFolderMoved($before, $after, $from, $to, $cfg) {
	$said = array();
	foreach ($after as $id => $job) {
		$was = $before[$id] ?? null;
		if (!zfsmScheduleFolders($job) || $job['every'] === 'none' || $was === null) continue;
		$places = $job['dataset'] === '' ? zfsmFolderEveryMoved($was, $job, $before, $after, $from, $to, $cfg)
			: ($was['dataset'] === $job['dataset'] ? null : array(zfsmFolderTop($was), zfsmFolderOwnMoved($job, $after, $cfg)));
		if ($places === null) continue;
		$note = $job['server'] === '' && !is_dir(zfsmStatePath($job['dest'])) ? 'its folder is not there now, so it copies nothing until you set its folder again: '.$job['dest']
			: $places[1].zfsmFolderOldLeft($job, $from, $places[0], $after);
		$what = zfsmScheduleWhat($job);
		$said[$what] = isset($said[$what]) ? $said[$what].'; '.$note : $note;
	}
	return $said;
}

// What a rename of $from leaves at $old, where $job copied it ($jobs after it), for the end of its note: '' for nothing. A host is not asked.
function zfsmFolderOldLeft($job, $from, $old, $jobs) {
	$on = zfsmReplicaTargetOn($job);
	if ($on === '' && !is_dir(zfsmStatePath($old))) return '';
	if (!zfsmFolderOldGoes($job, $from, $old, $jobs)) return '; the copy of the old name'.($on === '' ? '' : $on.', if there is one,').' stays as it was until you remove it: '.$old;
	$dated = zfsmFolderDatedLeft($job, 'the old name', $old);
	return $dated === '' ? '' : '; '.$dated;
}

// That $job's dated versions of $of stay at $place; '' when it has none there. A host is not asked: only a copy that makes them may have left some.
function zfsmFolderDatedLeft($job, $of, $place) {
	$on = zfsmReplicaTargetOn($job);
	if (!($on === '' ? zfsmFolderDated(zfsmStatePath($place)) : $job['folder'] === 'versions')) return '';
	return 'the dated versions of '.$of.($on === '' ? '' : $on.', if there are any,').' were kept for you to remove: '.$place;
}

// Where the folder copies of $from, destroyed, left dated versions, which no run or Keep removes while nothing of its name is copied there: those of the schedules that went with it
// ($before and $after it, by id), and Copy Every Dataset to a Folder's when $from was at the top of a pool. Two of one dataset share its line.
function zfsmFolderGone($before, $after, $from) {
	$said = $places = array();
	foreach ($before as $id => $job) {
		$zdataset = $job['dataset'] === '' ? $from : $job['dataset'];
		if (!zfsmScheduleFolders($job) || ($job['dataset'] === '' ? substr_count($from, '/') !== 1 : isset($after[$id]))) continue;
		$place = zfsmFolderOf($job, $zdataset);
		$dated = isset($places[$job['server']."\n".$place]) ? '' : zfsmFolderDatedLeft($job, $zdataset, $place);
		if ($dated === '') continue;
		$places[$job['server']."\n".$place] = true;
		$what = zfsmScheduleWhat($job);
		$said[$what] = (isset($said[$what]) ? $said[$what].'; ' : '').$dated;
	}
	return $said;
}

// Where Copy Every Dataset to a Folder ($was before, $job after) copied $from and copies $to, or why not (zfsmFolderEveryNot, with the mounts
// read), when $from was at the top of a pool, both follow it and Leave Out leaves $to in: a copy below another's goes with it. Null otherwise.
function zfsmFolderEveryMoved($was, $job, $before, $after, $from, $to, $cfg) {
	$kind = zfsmScheduleKindOf($job);
	if (substr_count($from, '/') !== 1 || (zfsmScheduleFollowed($from, $before, $kind)['id'] ?? null) !== $job['id']) return null;
	if ((zfsmScheduleFollowed($to, $after, $kind)['id'] ?? null) !== $job['id'] || zfsmScheduleLeaveOutBy($job, $to) !== null) return null;
	$mounts = zfsmFolderMounts();
	$listed = $mounts === null ? null : zfsmFolderEveryRead($job, $to, $cfg, ZFSM_SCHEDULE_COUNT_WAIT);
	$why = $listed === null ? '' : zfsmFolderEveryNot($job, $after, $to, $mounts, $listed);
	return array(zfsmFolderOf($was, $from), zfsmFolderMovedInto($job, $to, $why, $listed === null ? array() : zfsmFolderPlanRefused($job, $after, $listed, $mounts)));
}

// What the next run of $job, a renamed dataset's own folder copy placed in $jobs, does with it (zfsmFolderMovedInto).
function zfsmFolderOwnMoved($job, $jobs, $cfg) {
	$to = $job['dataset'];
	$mounts = zfsmFolderMounts();
	// Nothing to read for Dated versions, which no place refuses, or a folder no run copies into now.
	$refused = zfsmFolderMirrorInto($job, $mounts) === null ? array() : zfsmFolderPlanRefused($job, $jobs, zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COUNT_WAIT, array('-r', $to)), $mounts);
	return zfsmFolderMovedInto($job, $to, isset($refused[$to]) ? zfsmFolderRefusedSaid($to, $refused[$to]) : '', $refused);
}

// Where $job copies $to, a dataset's new name, but for those below it in $refused (zfsmFolderPlanRefused's); or $why its next run copies none of it.
function zfsmFolderMovedInto($job, $to, $why, $refused) {
	if ($why !== '') return 'its next run copies none of '.$to.', as '.$why;
	$not = array();
	foreach ($refused as $zdataset => $held) if (zfsmStartsWith($zdataset, $to.'/')) $not[] = $zdataset.' and below, as '.zfsmFolderRefusedSaid($zdataset, $held);
	return 'copies into '.zfsmFolderOf($job, $to).zfsmReplicaTargetOn($job).' from its next run'.($not ? ', but not '.zfsmKeepFirst($not) : '');
}

// Whether $old, $job's copy of $from before a rename, is inside the place in $job's folder of the dataset above $from ($jobs after it), which
// the runs of a mirror of that one remove, less its dated versions, as it no longer leaves a place for $from there: a None or Leave Out copies nothing of it.
function zfsmFolderOldGoes($job, $from, $old, $jobs) {
	$parent = (string)substr($from, 0, (int)strrpos($from, '/'));
	$above = zfsmScheduleFollowed($parent, $jobs, zfsmScheduleKindOf($job));
	if ($above === null || $above['folder'] !== 'mirror' || !zfsmScheduleRepeats($above['every']) || zfsmScheduleLeaveOutBy($above, $parent) !== null) return false;
	return zfsmFolderOf($above, $parent).'/'.basename($from) === $old;
}

function zfsmFolderHead($job) {
	return 'Folder copies of '.($job['dataset'] === '' ? 'every dataset' : $job['dataset'].' and below').zfsmReplicaTargetOn($job);
}

// Cron's run of a folder copy: each dataset it covers, parents first; one notification. 0, or 1 after a problem.
function zfsmScheduleFolderRun($job, $jobs, $cfg, $now, $notify, $wait = ZFSM_SCHEDULE_WAIT) {
	return zfsmScheduleLockedRun($job, ZFSM_FOLDER_TITLE, zfsmFolderHead($job).' not made: ', $notify, function() use ($job, $jobs, $cfg, $wait, $notify, $now) {
		$made = zfsmFolderMade($job, $jobs, $cfg, $wait, $now);
		return zfsmScheduleSnapshotTell($job, $made[0], $made[1], $notify, ZFSM_FOLDER_TITLE, false, $made[2] ?? null);
	}, ZFSM_SCHEDULE_COPIES_GRACE, $now);
}

// What a run started at $now copied, whether it had a problem, and its notification (zfsmScheduleRunNotice); without one, as when it had no folder
// or dataset, the first is told. Its waits for a replication of a dataset share $wait.
function zfsmFolderMade($job, $jobs, $cfg, $wait, $now) {
	$mounts = zfsmFolderMounts();
	$covered = zfsmUnchangedCovered($job, $jobs, $cfg, $now, ZFSM_SCHEDULE_COVER_WAIT);
	list($listed, $pools, $unread, $unchanged) = $covered;
	$all = zfsmUnchangedAll($job, $jobs, $cfg, $pools, $unread, $unchanged, zfsmFolderHead($job).' not made: ');
	if ($all !== null) return $all;
	$far = zfsmFolderHostOpen($job);
	if (isset($far['error'])) return array(zfsmFolderHead($job).' not made: '.$far['error'], true);
	try {
		list($folder, $why) = $far === null ? zfsmFolderPlace($job['dest'], $mounts) : zfsmFolderHostPlace($far, $job['dest']);
		if ($folder !== null && $mounts === null) $why = 'what is mounted on this server could not be read from /proc/self/mounts';
		if ($why !== '') return array(zfsmFolderHead($job).' not made: '.$why, true);
		return $pools ? zfsmFolderMadeIn(array('path' => $folder, 'far' => $far), $mounts, $job, $jobs, $cfg, $wait, $now, $covered) : zfsmFolderNone($job, $listed, $unread);
	} finally {
		zfsmReplicaDisconnect($far);
	}
}

// zfsmFolderMade into $into, its folder's real path and the host that is on ('far', zfsmFolderHostOpen's), of what the run covers (zfsmUnchangedCovered).
// $mounts: this server's.
function zfsmFolderMadeIn($into, $mounts, $job, $jobs, $cfg, $wait, $now, $covered) {
	list($listed, $pools, $unread, $unchanged) = $covered;
	$rows = zfsmScheduleListed($listed)[0];
	$copies = zfsmFolderCopies($job, $into['path'], $jobs, $mounts);
	$mounted = zfsmFolderMounted($mounts);
	list($left, $todo, $clashes, $copying) = zfsmFolderPlan($job, $jobs, $pools, $rows, $mounted, array_merge(array(), ...array_column($unchanged, 'took')));
	$problems = array_values(array_unique(array_map('zfsmFolderClashRan', array_keys($clashes), $clashes)));
	$done = $wholes = $wrong = $held = $versions = array();
	$stay = array('versions' => array(), 'mounts' => array());
	list($running, $onArray) = array('', null);
	foreach ($copying as $zdataset) {
		$ends = zfsmScheduleCopiesEnds($job, $job);
		if ($ends !== '') {
			$problems[] = $zdataset.' and the datasets after it were not copied: '.$ends;
			break;
		}
		$version = zfsmFolderVersionOf($job, $zdataset, $versions, $into, $rows, $mounted, $now);
		if ($version === false) continue;
		// Where a folder here is, read only while a check runs (zfsmArrayHoldOn), and once a run.
		$check = zfsmArrayHoldOn(function() use ($zdataset, $into, $mounts, &$onArray) { return zfsmArrayDisk($zdataset) || ($into['far'] === null && ($onArray = $onArray ?? zfsmFolderOnArray($into['path'], $mounts))); }, $running);
		if ($check !== '') {
			$running = $check;
			$held[] = $zdataset;
			zfsmJobTold('skipped');
			continue;
		}
		list($landed, $said, $whole, $kept) = zfsmFolderCopy($job, $zdataset, $rows, $mounted, $into, $copies, $wait, $version, zfsmUnchangedOn($cfg));
		$stay = array_merge_recursive($stay, $kept);
		if ($landed) $done[] = $zdataset;
		if ($whole) $wholes[] = $zdataset;
		if ($said !== '') $problems[] = $said;
		if ($landed && $said !== '') $wrong[] = $zdataset;
	}
	// A version some file did not land in stays .part (Q2): Keep must not remove an older copy of that file.
	list($notes, $failed, $none, $odd) = zfsmFolderVersionsClose($job, $versions, array_diff($copying, $wholes), $left, $rows, $mounted, $into['far']);
	zfsmUnchangedKeep($job, $jobs, $cfg, $unchanged + zfsmUnchangedDid($pools, $wholes, $now, '#'.ZFSM_FOLDER_SNAPSHOT.$job['id'], array_keys($left), $mounted), $mounts);
	$notes = array_merge($notes, zfsmFolderNotes(zfsmUnchangedSaid($unchanged), $stay));
	$again = array_merge($held, $none);
	$ran = array('todo' => $todo, 'done' => $done, 'wrong' => $wrong, 'held' => $held, 'none' => $none, 'odd' => $odd, 'left' => $left);
	list($text, $notice) = zfsmFolderMadeSaid($job, $ran, zfsmScheduleLeaveOutRan($listed, $job, $jobs), $unread, $notes, array($problems, $failed), $running);
	return array($text, zfsmScheduleTakenBeforeProblem($again, count($done), $problems || $failed || $unread !== '' || !array_merge($done, $again, zfsmUnchangedNamed($unchanged))), $notice);
}

// A run's notes beside its versions': the pools it left out ($same, zfsmUnchangedSaid's), and what stayed in its datasets' folders ($stay).
function zfsmFolderNotes($same, $stay) {
	return array_values(array_filter(array($same, $stay['versions'] ? 'Dated versions kept for you to remove in or below the folder(s) of '.zfsmKeepFirst($stay['versions']) : '',
		$stay['mounts'] ? 'Kept what is mounted in or below the folder(s) of '.zfsmKeepFirst($stay['mounts']) : ''), 'strlen'));
}

// The line and the notification (zfsmScheduleRunNotice) of a run (zfsmFolderMade): of the datasets $ran, by what became of them, how many it copied and
// those Leave Out left out ($leave: zfsmScheduleLeaveOutRan's); the datasets not read, what its versions did ($notes), $problems: its datasets', its versions' by top.
function zfsmFolderMadeSaid($job, $ran, $leave, $unread, $notes, $problems, $running) {
	list($untaken, $tops) = $problems;
	$count = zfsmFolderHead($job).': '.count($ran['done']).' of '.count($ran['todo']);
	$reasons = zfsmFolderReasons($ran['left'], $unread, $notes);
	// Last on the line: in diagnostics a name runs to the end of its line (ZFSM_DIAG_AFTER).
	$waits = zfsmFolderWaits($ran['held'], $running);
	$skipped = array_filter($ran['todo'], function($zdataset) use ($job, $ran) { return in_array(zfsmFolderTopOf($job, $zdataset), $ran['none'], true); });
	$named = array('Not copied' => array_diff($ran['todo'], $ran['done'], $ran['held'], $skipped), 'Copied, but with a problem' => $ran['wrong'],
		'Dated versions with a problem' => $ran['odd'], 'Skipped' => $skipped, 'Left out' => array_keys($ran['left']));
	return array(implode('. ', array_filter(array_merge(array($count.' dataset(s) copied'.$leave), $reasons, array(zfsmKeepFirst(array_merge($untaken, array_map('zfsmKeepFirst', $tops)))), $waits), 'strlen')),
		zfsmScheduleRunNotice($count.' datasets copied'.$leave, $named, count($ran['held']), $unread !== '', array($untaken, array_merge(array(), ...$tops)), array_merge($reasons, $waits), $running));
}

// Those a run $held while a $running runs, as a sentence; none for none.
function zfsmFolderWaits($held, $running) {
	return $held ? array('Not copied while a '.$running.' runs, as each reads or writes an array disk; the first run after it copies them: '.zfsmKeepFirst($held, ', ')) : array();
}

// What a run says beside its problems: those it left out and why ($left), the datasets not read, what its versions did ($notes).
function zfsmFolderReasons($left, $unread, $notes) {
	return array_values(array_filter(array($left ? 'Left out: '.zfsmKeepFirst($left) : '', $unread !== '' ? 'Not every dataset could be read: '.$unread : '', zfsmKeepFirst($notes)), 'strlen'));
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

// What a run of $job does with $pools (zfsmScheduleCovered) of $rows: those left out and why (zfsmFolderLeft), those it would copy, by name so a
// dataset's parents come before it, their clashes (zfsmFolderClashes), $others' copies too, and of them those it copies: none whose copy is held by a clashing one.
function zfsmFolderPlan($job, $jobs, $pools, $rows, $mounted, $others = array()) {
	$datasets = $pools ? array_merge(...array_values($pools)) : array();
	sort($datasets, SORT_STRING);
	$left = zfsmFolderLeft($job, $jobs, $datasets, $rows, $mounted);
	$todo = array_values(array_diff($datasets, array_keys($left)));
	$clashes = zfsmFolderClashes($job, array_merge($todo, $others), $jobs);
	return array($left, $todo, $clashes, array_values(array_filter($todo, function($zdataset) use ($job, $clashes) { return !isset($clashes[zfsmFolderTopOf($job, $zdataset)]); })));
}

// Of $datasets, the run's of $job in $rows, each it leaves out, and each in its reach that every schedule skips: why, by name.
function zfsmFolderLeft($job, $jobs, $datasets, $rows, $mounted) {
	$left = zfsmFolderSkipped($job, $jobs, $rows);
	foreach ($datasets as $zdataset) {
		$why = zfsmFolderLeftOut(zfsmFolderTopOf($job, $zdataset), $zdataset, $rows, $mounted);
		if ($why !== '') $left[$zdataset] = $why;
	}
	ksort($left, SORT_STRING);
	return $left;
}

// Of $rows in $job's reach, each that every schedule skips (zfsmScheduleSkippedWarning), so a run does not take: why, by name. Its reach:
// each that follows it in $jobs, but a pool's own and those Leave Out leaves out.
function zfsmFolderSkipped($job, $jobs, $rows) {
	$skipped = array();
	$kind = zfsmScheduleKindOf($job);
	foreach ($rows as $zdataset => $row) {
		$reach = (zfsmScheduleFollowed($zdataset, $jobs, $kind)['id'] ?? null) === $job['id'] && !zfsmScheduleRootOut($job, $zdataset) && zfsmScheduleLeaveOutBy($job, $zdataset) === null;
		$warning = $reach ? zfsmScheduleSkippedWarning($zdataset, $row) : null;
		if ($warning !== null) $skipped[$zdataset] = $warning['fact'];
	}
	return $skipped;
}

// Why a run of $job, a folder copy, would copy nothing of $zdataset now (listed as $row, zfsmScheduleListed's; null when unread: only its
// folder's reason): as a run says it (zfsmFolderLeft, zfsmFolderMirrorWhy, zfsmFolderEveryNot), or why its copy's top could not be read; '' if none.
function zfsmFolderNotTaken($job, $jobs, $zdataset, $row, $mounts, $cfg, $wait) {
	$place = zfsmFolderHere($job, $mounts)[1];
	if ($place !== '' || $row === null) return $place;
	if ($job['dataset'] === '') return zfsmFolderEveryNot($job, $jobs, $zdataset, $mounts, zfsmFolderEveryRead($job, $zdataset, $cfg, $wait));
	$top = zfsmFolderTopOf($job, $zdataset);
	$above = array();
	for ($at = $zdataset; $at !== $top; array_unshift($above, $at)) $at = dirname($at);
	$listed = $above ? zfsmScheduleCoverRead($cfg, $wait, array_merge(array('-d', '1'), $above)) : array();
	$rows = array_replace(zfsmScheduleListed($listed)[0], array($zdataset => $row));
	if (!isset($rows[$top])) return zfsmScheduleSnapshotNot($top, $listed);
	$left = zfsmFolderLeft($job, $jobs, array_keys($rows), $rows, zfsmFolderMounted($mounts));
	return $left[$zdataset] ?? zfsmFolderMirrorWhy($job, array_keys(array_diff_key($rows, $left)), $zdataset, $mounts, $rows);
}

// What Copy Every Dataset to a Folder ($job) copies with $zdataset, read as a run reads it: the one at the top of its pool that holds it, each
// other there whose copy gets that one's name, and those below them.
function zfsmFolderEveryRead($job, $zdataset, $cfg, $wait) {
	$name = zfsmFolderName(zfsmFolderTopOf($job, $zdataset));
	$tops = array();
	for ($at = strpos($name, '_'); $at !== false; $at = strpos($name, '_', $at + 1)) $tops[] = substr_replace($name, '/', $at, 1);
	return zfsmScheduleCoverRead($cfg, $wait, array_merge(array('-r'), $tops));
}

// Why Copy Every Dataset to a Folder's next run would copy none of $zdataset, by its plan (zfsmFolderPlan) of $listed (zfsmFolderEveryRead's):
// left out, a clash, or zfsmFolderMirrorWhy's; why the one that holds it could not be read; '' if none.
function zfsmFolderEveryNot($job, $jobs, $zdataset, $mounts, $listed) {
	$top = zfsmFolderTopOf($job, $zdataset);
	$rows = zfsmScheduleListed($listed)[0];
	if (!isset($rows[$top])) return zfsmScheduleSnapshotNot($top, $listed);
	list($left, , $clashes, $copying) = zfsmFolderPlan($job, $jobs, zfsmScheduleCovered($listed, $job, $jobs)[0], $rows, zfsmFolderMounted($mounts));
	return $left[$zdataset] ?? (isset($clashes[$top]) ? zfsmFolderClashSaid($top, $clashes[$top]) : zfsmFolderMirrorWhy($job, $copying, $zdataset, $mounts, $rows));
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

// Leaves a bookmark of $snapshot, which goes, in place of the last run's: zfs's written counts from it (zfsmUnchangedSplit). Without one the next run goes.
function zfsmFolderMark($snapshot) {
	$mark = str_replace('@', '#', $snapshot);
	runProcess('zfs', array('destroy', $mark));
	runProcess('zfs', array('bookmark', $snapshot, $mark));
}

function zfsmFolderIsMark($name) {
	return preg_match('/#'.ZFSM_FOLDER_SNAPSHOT.'[0-9a-f]{8}$/D', $name) === 1;
}

// Before a rollback of $zdataset here: zfs refuses one to its newest snapshot while a bookmark is newer, as each of these (zfsmFolderMark) can be.
function zfsmFolderMarksDrop($zdataset) {
	$listed = runProcess('zfs', array('list', '-H', '-p', '-d', '1', '-t', 'bookmark', '-o', 'name,guid,createtxg', $zdataset));
	foreach (zfsmLines($listed['output'] ?? '') as $line) {
		$mark = explode("\t", $line)[0];
		if (zfsmFolderIsMark($mark)) runProcess('zfs', array('destroy', $mark));
	}
}

// One dataset's copy into its place in the run's copy in $into (zfsmFolderMade's), or in its $version (zfsmFolderVersionOf's), under its replication lock, with $wait left
// to wait for others: array(whether it landed, what went wrong or '', whether every file did, whose folders keep what: zfsmFolderMirrorKept's). $mark: zfsmFolderMark.
function zfsmFolderCopy($job, $zdataset, $rows, $mounted, $into, $copies, &$wait, $version = null, $mark = false) {
	$file = zfsmJobLockFile($zdataset, 'replicate');
	$lock = $file === null ? null : zfsmReplicateLock($file, array('wait' => $wait, 'waited' => function($seconds) use (&$wait) { $wait = max(0, $wait - $seconds); }));
	if (!is_resource($lock)) return array(false, $zdataset.' was not copied: '.($lock === false ? 'another replication of it was still running' : 'its lock could not be opened'), false, array());
	try {
		$name = ZFSM_FOLDER_SNAPSHOT.$job['id'];
		$snapshot = $zdataset.'@'.$name;
		$why = zfsmFolderDrop($snapshot, $job['id']);
		if ($why !== '') return array(false, $zdataset.' was not copied: '.$why, false, array());
		$taken = runProcess('zfs', array('snapshot', '-o', ZFSM_FOLDER_TAG.'='.$job['id'], $snapshot));
		if (($taken['code'] ?? 1) !== 0) return array(false, $zdataset.' was not copied: its snapshot could not be taken: '.zfsmCommandError($taken, 'zfs snapshot failed'), false, array());
		$mount = $rows[$zdataset][1];
		$from = rtrim($mount, '/').'/.zfs/snapshot/'.$name;
		$below = zfsmFolderBelow($zdataset, $rows, $mounted);
		$to = zfsmFolderOf($job, $zdataset, $into['path']);
		$link = null;
		if ($version !== null) {
			// Its place in the version, and in the one before.
			$at = (string)substr($to, strlen($version['top']));
			$to = $version['part'].$at;
			$link = $version['base'] === null ? null : $version['base'].$at;
		}
		$stayed = $version === null ? array('versions' => array(), 'mounts' => array()) : null;
		list($landed, $said) = zfsmFolderSend($zdataset, $mount, $from, $into, $to, array_merge($below, zfsmFolderInside($copies, $mount)), $link, $stayed);
		// zfsmFolderSend says why only when some file did not land.
		$whole = $landed && $said === '';
		$kept = $stayed === null ? array() : zfsmFolderMirrorKept($zdataset, $from, $stayed);
		if ($whole) $said = zfsmFolderHeld($zdataset, $from, $below);
		if ($whole && $mark) zfsmFolderMark($snapshot);
		$dropped = zfsmFolderDrop($snapshot, $job['id']);
		if ($dropped === '') return array($landed, $said, $whole, $kept);
		return array($landed, $said !== '' ? $said.'. '.ucfirst($dropped) : $zdataset.' was copied, but '.$dropped, $whole, $kept);
	} finally {
		zfsmJobUnlock($lock);
	}
}
