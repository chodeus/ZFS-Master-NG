<?php
// Folder copies' records and their Save (Main, Schedules): a dataset's mirrors into folders, one per folder, or None in a folder, which
// leaves it and those below out of that folder's copies from above. In each folder a dataset follows the nearest (zfsmFolderInto). Runs: ZFSMFolder.php.

function zfsmScheduleFolders($job) {
	return isset($job['folder']);
}

// The kind (zfsmScheduleKindOf) of the folder copies into $dest: each folder's are a kind of their own.
function zfsmFolderInto($dest) {
	return function($job) use ($dest) { return zfsmScheduleFolders($job) && $job['dest'] === $dest; };
}

// A dataset's own mirror into a folder under /mnt that repeats, or its None there (folder 'none'); no Keep, Copy Keeps or copy's choices.
function zfsmScheduleFolderValid($job) {
	$every = $job['every'] ?? null;
	return ($job['folder'] ?? null) === ($every === 'none' ? 'none' : 'mirror') && zfsmValidDatasetName($job['dataset'] ?? null) && ($job['server'] ?? null) === ''
		&& (zfsmScheduleRepeats($every) || $every === 'none') && zfsmFolderPathValid($job['dest'] ?? null) && ($job['keep'] ?? 0) === 0 && !isset($job['copy_keeps']);
}

// A folder's full path under /mnt: no // . .. or control bytes, no / at the end. Elsewhere Unraid keeps RAM and the flash drive.
function zfsmFolderPathValid($path) {
	return is_string($path) && strlen($path) < 4096 && preg_match('#^/mnt(?:/[^/\x00-\x1f\x7f]+)+$#D', $path) === 1 && preg_match('#/\.\.?(?:/|$)#', $path) !== 1;
}

// The record Save makes of a folder copy of $zdataset into $folder, None too.
function zfsmScheduleFolderRecord($zdataset, $every, $folder, $time, $days) {
	return array_merge(zfsmScheduleSnapshotRecord($zdataset, $every, $time, $days, 0), array('dest' => $folder, 'folder' => $every === 'none' ? 'none' : 'mirror'));
}

// What the user fixes for Save to make $job, a folder copy that repeats, as zfsmScheduleWrong says it.
function zfsmScheduleFolderWrong($job) {
	return zfsmFolderPathValid($job['dest']) ? zfsmScheduleWrong($job) : 'under Folder, name a folder under /mnt, such as /mnt/disk1/backup';
}

// Why Save refuses $job, a folder copy, from $listed (zfsmScheduleCoverRead) and the kernel's $mounts: its dataset gone, unread or one
// no run takes (zfsmScheduleDialogNot), with no files to copy, or its folder no place for them (zfsmFolderPlace); '' when none.
function zfsmScheduleFolderNot($job, $listed, $mounts) {
	$not = zfsmScheduleDialogNot($job['dataset'], $listed);
	if ($not !== '') return $not;
	$not = zfsmFolderNoFiles($job['dataset'], zfsmScheduleListed($listed)[0][$job['dataset']][1]);
	return $not !== '' ? $not : zfsmFolderPlace($job['dest'], $mounts)[1];
}

// Saves $zdataset's folder copy into $folder that repeats, a new one, or the one with $id, which may move to another folder and keeps its
// id (a script's Script Line names it). Nothing is copied now. As zfsmScheduleChange answers, and 'said'.
function zfsmScheduleFolderSave($zdataset, $id, $every, $folder, $time, $days, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT) {
	$no = function($why) { return array('saved' => false, 'why' => 'Nothing was saved: '.$why, 'said' => ''); };
	if (!zfsmValidDatasetName($zdataset)) return $no('that is no dataset name');
	$job = zfsmScheduleFolderRecord($zdataset, $every, $folder, $time, $days);
	$wrong = zfsmScheduleFolderWrong($job);
	if ($wrong !== '') return $no($wrong);
	$listed = zfsmScheduleCoverRead($cfg, $wait);
	$mounts = zfsmFolderMounts();
	$not = zfsmScheduleFolderNot($job, $listed, $mounts);
	if ($not !== '') return $no($not);
	$after = array();
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$job, $id, $cfg) {
		$all = zfsmScheduleFolderEdit($all, $job, $id);
		return is_string($all) ? 'Nothing was saved: '.$all : zfsmScheduleSnapshotPut($all, $job, false, $cfg);
	}, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	return $changed + array('said' => zfsmScheduleFolderSaid($job, $after, $listed, $mounts, zfsmScheduleSavedNow($changed)));
}

// $jobs with the folder copy Save edits ($id, '' for a new one) moved into $job's folder, where zfsmScheduleSnapshotPlace finds it and its
// id, its dataset's None there gone; or why not: it is gone, or its dataset has another of its own there that repeats.
function zfsmScheduleFolderEdit($jobs, $job, $id) {
	$was = $id === '' ? null : ($jobs[$id] ?? null);
	if ($id !== '' && ($was === null || !zfsmScheduleFolders($was) || $was['every'] === 'none' || $was['dataset'] !== $job['dataset'])) return 'that folder copy is gone; it may have been removed';
	foreach (zfsmScheduleOwn($jobs, $job['dataset'], zfsmFolderInto($job['dest'])) as $other) {
		if ($other['id'] === $id) continue;
		if ($other['every'] !== 'none') return $job['dataset'].' already has a folder copy into that folder ('.zfsmScheduleWhen($other).'): Edit that one';
		// Its None there: its own copy takes that place.
		unset($jobs[$other['id']]);
	}
	if ($was !== null) $jobs[$id]['dest'] = $job['dest'];
	return $jobs;
}

// Leaves $zdataset and those below out of the folder copies from above into $folder: a None there. As zfsmScheduleChange answers.
function zfsmScheduleFolderLeaveOut($zdataset, $folder, $cfg) {
	if (!zfsmValidDatasetName($zdataset) || !zfsmFolderPathValid($folder)) return array('saved' => false, 'why' => 'Nothing was saved: reload the page and try again', 'said' => '');
	$job = zfsmScheduleFolderRecord($zdataset, 'none', $folder, '', '');
	return zfsmScheduleSnapshotChange(function($all) use (&$job, $cfg) { return zfsmScheduleSnapshotPut($all, $job, false, $cfg); }) + array('said' => '');
}

// Save's answer for $job, with $jobs as saved: how many datasets a run copies, counted from $listed, and why it leaves out the others there;
// a cron line's next run from $now.
function zfsmScheduleFolderSaid($job, $jobs, $listed, $mounts, $now) {
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	$datasets = $pools ? array_merge(...array_values($pools)) : array();
	$left = zfsmFolderLeft($job['dataset'], $datasets, zfsmScheduleListed($listed)[0], zfsmFolderMounted($mounts));
	// Save refuses when its own dataset was not read (zfsmScheduleFolderNot), so there is always a count.
	return 'Saved: a mirror of each of '.count(array_diff($datasets, array_keys($left))).' dataset(s) ('.$job['dataset'].' and below) in '.zfsmFolderTop($job).' '.zfsmScheduleWhenNext($job, $now)
		.($left ? '; left out: '.zfsmKeepFirst($left) : '').($unread !== '' ? '; not every dataset could be read: '.$unread : '');
}

// Why $job, a folder copy, can't be beside the others in $jobs: another's copy goes where its copy does, or one goes inside the other's,
// which that one's runs make match its own dataset, but at the place that leaves alone for a dataset below with its own. '' when none, and
// for a None, which copies nothing.
function zfsmFolderMeet($job, $jobs) {
	if (!zfsmScheduleRepeats($job['every'])) return '';
	foreach ($jobs as $other) {
		if ($other['id'] === $job['id'] || !zfsmScheduleFolders($other) || !zfsmScheduleRepeats($other['every'])) continue;
		if (zfsmFolderTop($other) === zfsmFolderTop($job)) return zfsmScheduleWhat($other).' ('.zfsmScheduleWhen($other).') also copy into '.zfsmFolderTop($job).'; pick another Folder';
		foreach (array(array($job, $other), array($other, $job)) as list($outer, $inner)) {
			list($out, $in) = array(zfsmFolderTop($outer), zfsmFolderTop($inner));
			$place = zfsmUnderAny($inner['dataset'], array($outer['dataset'])) && $in === $out.substr($inner['dataset'], strlen($outer['dataset']));
			if ($place || !zfsmStartsWith($in, $out.'/')) continue;
			return $in.' is inside '.$out.', which '.zfsmScheduleWhat($outer).' ('.zfsmScheduleWhen($outer).') make match '.$outer['dataset'].', so their runs would remove it; pick another Folder';
		}
	}
	return '';
}
