<?php
// Folder copies' records and their Save (Main, Schedules): a dataset's mirrors or dated versions into folders, one per folder, or None in a folder, which
// leaves it and those below out of that folder's copies from above; and Copy Every Dataset to a Folder (dataset '', Settings). In each folder a dataset
// follows the nearest (zfsmFolderInto). Runs: ZFSMFolder.php.

function zfsmScheduleFolders($job) {
	return isset($job['folder']);
}

// The folder copies in $jobs that copy: each but a None.
function zfsmFolderCopying($jobs) {
	return array_filter($jobs, function($job) { return zfsmScheduleFolders($job) && zfsmScheduleRepeats($job['every']); });
}

// The kind (zfsmScheduleKindOf) of the folder copies into $dest, on this server or a host: each folder's are a kind of their own.
function zfsmFolderInto($dest, $server = '') {
	return function($job) use ($dest, $server) { return zfsmScheduleFolders($job) && $job['dest'] === $dest && $job['server'] === $server; };
}

// A dataset's own mirror or dated versions (folder 'versions', Keep their Versions to keep) into a folder (zfsmFolderPathValid) that repeats, or its None
// there (folder 'none'), or Copy Every Dataset to a Folder (dataset '', a repeat); no Copy Keeps or copy's choices. On a host: zfsmFolderHostValid.
function zfsmScheduleFolderValid($job) {
	$every = $job['every'] ?? null;
	$dataset = $job['dataset'] ?? null;
	$copy = $job['folder'] ?? null;
	// Versions to keep is checked as every Keep is (zfsmScheduleValid); a mirror keeps none.
	$kept = $copy === 'versions' || ($job['keep'] ?? 0) === 0;
	return in_array($copy, $every === 'none' ? array('none') : array('mirror', 'versions'), true) && (zfsmValidDatasetName($dataset) || ($dataset === '' && $every !== 'none'))
		&& (($job['server'] ?? null) === '' || zfsmFolderHostValid($job))
		&& (zfsmScheduleRepeats($every) || $every === 'none') && zfsmFolderPathValid($job['dest'] ?? null, $job['server']) && $kept && !isset($job['copy_keeps']);
}

// A folder's full path, no // . .. or control bytes, no / at the end: under /mnt here, as elsewhere Unraid keeps RAM and the flash drive; on a host any but /.
function zfsmFolderPathValid($path, $server = '') {
	return is_string($path) && strlen($path) < 4096 && preg_match('#^'.($server === '' ? '/mnt' : '').'(?:/[^/\x00-\x1f\x7f]+)+$#D', $path) === 1 && preg_match('#/\.\.?(?:/|$)#', $path) !== 1;
}

// The record Save makes of a folder copy of $zdataset into $folder on $server ('' for this one), Leave Out's None too: Copy ($copy, as the page
// sent it), and for 'versions' Versions to keep ($keep, zfsmKeepParse's); a mirror keeps none. One / at the end of $folder, as Unraid's picker leaves it, goes.
function zfsmScheduleFolderRecord($zdataset, $every, $folder, $time, $days, $copy, $keep, $server = '') {
	return array_merge(zfsmScheduleSnapshotRecord($zdataset, $every, $time, $days, $copy === 'versions' ? $keep : 0), array('dest' => preg_replace('#/$#D', '', $folder), 'server' => $server, 'folder' => $copy));
}

// What the user fixes for Save to make $job, a folder copy that repeats, as zfsmScheduleWrong says it, Versions to keep by its name.
// Before a host is asked: Save finds the 'on' of a copy there after (zfsmScheduleFolderPlaced).
function zfsmScheduleFolderWrong($job) {
	if (!in_array($job['folder'], array('mirror', 'versions'), true)) return 'Copy has no such choice now; reload the page and pick again';
	if (!zfsmFolderPathValid($job['dest'], $job['server'])) return 'under Folder, '.($job['server'] === '' ? 'name a folder under /mnt, such as /mnt/disk1/backup' : 'give its full path on '.$job['server'].', such as /srv/backup');
	$keep = zfsmKeepValid($job['keep']) ? '' : 'under Versions to keep, '.zfsmKeepFix();
	return implode('; ', array_filter(array(zfsmScheduleWrong(array('keep' => 0) + $job + array('on' => '/')), $keep)));
}

// Why Save refuses $job, a folder copy, from $listed (zfsmScheduleCoverRead): its dataset gone, unread or one no run takes
// (zfsmScheduleDialogNot), or with no files to copy; '' when none.
function zfsmScheduleFolderNot($job, $listed) {
	$not = zfsmScheduleDialogNot($job, $listed);
	return $not !== '' ? $not : zfsmFolderNoFiles($job['dataset'], zfsmScheduleListed($listed)[0][$job['dataset']][1]);
}

// Save's look at $job's folder, here by the kernel's $mounts (zfsmFolderPlace): array($job to save, what Save says of it, what a mirror there would refuse:
// zfsmFolderHostHeld's), or array(null, why no copy goes there).
function zfsmScheduleFolderPlaced($job, $mounts, $listed) {
	// All a mirror can copy beside any other records, those that clash now too; what it copies beside the saved ones: zfsmFolderPlanRefused.
	if ($job['server'] !== '') return zfsmFolderHostSaved($job, $job['folder'] === 'mirror' ? zfsmFolderPlanOf($job, array($job), $listed, $mounts)[1] : array(), zfsmScheduleListed($listed)[0]);
	$why = zfsmFolderPlace($job['dest'], $mounts)[1];
	return $why === '' ? array($job, '', array()) : array(null, $why);
}

// Saves $zdataset's folder copy into $folder that repeats ($copy, $keep, $server: zfsmScheduleFolderRecord's), a new one, or the one with $id, which
// may move to another folder and keeps its id (a script's Script Line names it). Nothing is copied now. As zfsmScheduleChange answers, and 'said'.
function zfsmScheduleFolderSave($zdataset, $id, $every, $folder, $time, $days, $copy, $keep, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT, $server = '') {
	$no = function($why) { return array('saved' => false, 'why' => 'Nothing was saved: '.$why, 'said' => ''); };
	if (!zfsmValidDatasetName($zdataset)) return $no('that is no dataset name');
	$job = zfsmScheduleFolderRecord($zdataset, $every, $folder, $time, $days, $copy, $keep, $server);
	$wrong = zfsmScheduleFolderWrong($job);
	if ($wrong !== '') return $no($wrong);
	$listed = zfsmScheduleCoverRead($cfg, $wait);
	$mounts = zfsmFolderMounts();
	$not = zfsmScheduleFolderNot($job, $listed);
	if ($not !== '') return $no($not);
	$placed = zfsmScheduleFolderPlaced($job, $mounts, $listed);
	$after = array();
	$was = null;
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$job, &$placed, &$was, $id, $cfg, $listed, $mounts) {
		$was = $all[$id] ?? null;
		$placed = zfsmFolderHostKept($job, $was, $placed);
		if ($placed[0] === null) return 'Nothing was saved: '.$placed[1];
		$job = $placed[0];
		$all = zfsmScheduleFolderEdit($all, $job, $id);
		return is_string($all) ? 'Nothing was saved: '.$all : zfsmFolderPut($all, $job, $cfg, $listed, $mounts, $placed[2]);
	}, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	$said = array(zfsmScheduleFolderSaid($job, $after, $listed, $mounts, zfsmScheduleSavedNow($changed)), $placed[1], zfsmFolderGivenUpSaid($was, $after, $cfg, $listed));
	return $changed + array('said' => implode('. ', array_filter($said, 'strlen')));
}

// $jobs with the folder copy Save edits ($id, '' for a new one) moved into $job's folder, where zfsmScheduleSnapshotPlace finds it and its
// id, its dataset's None there gone; or why not: it is gone, or its dataset has another of its own there that repeats.
function zfsmScheduleFolderEdit($jobs, $job, $id) {
	$was = $id === '' ? null : ($jobs[$id] ?? null);
	if ($id !== '' && ($was === null || !zfsmScheduleFolders($was) || $was['every'] === 'none' || $was['dataset'] !== $job['dataset'])) return 'that folder copy is gone; it may have been removed';
	foreach (zfsmScheduleOwn($jobs, $job['dataset'], zfsmFolderInto($job['dest'], $job['server'])) as $other) {
		if ($other['id'] === $id) continue;
		if ($other['every'] !== 'none') return $job['dataset'].' already has a folder copy into that folder ('.zfsmScheduleWhen($other).'): Edit that one';
		// Its None there: its own copy takes that place.
		unset($jobs[$other['id']]);
	}
	return $was === null ? $jobs : zfsmFolderSetInto($jobs, $id, $job);
}

// Leaves $zdataset and those below out of the folder copies from above into $folder on $server: a None there. As zfsmScheduleChange answers.
function zfsmScheduleFolderLeaveOut($zdataset, $folder, $cfg, $server = '') {
	$job = zfsmScheduleFolderRecord($zdataset, 'none', $folder, '', '', 'none', 0, $server);
	if (!zfsmScheduleFolderValid($job)) return array('saved' => false, 'why' => 'Nothing was saved: reload the page and try again', 'said' => '');
	return zfsmScheduleSnapshotChange(function($all) use (&$job, $cfg) { return zfsmScheduleSnapshotPut($all, $job, false, $cfg); }) + array('said' => '');
}

// Saves Copy Every Dataset to a Folder (Settings) into $folder ($copy, $keep, $server: zfsmScheduleFolderRecord's; $leave_out: zfsmLeaveOutParse's): the
// one saved before moves there, keeping its id (a Script Line names it); 'off' removes it. Nothing is copied now. As zfsmScheduleChange answers, and 'said'.
function zfsmScheduleFoldersSave($folder, $every, $time, $days, $copy, $keep, $cfg, $wait = ZFSM_SCHEDULE_COUNT_WAIT, $leave_out = array(), $server = '') {
	if ($every === 'off') return zfsmScheduleFoldersOff();
	$job = zfsmScheduleLeaveOutSet(zfsmScheduleFolderRecord('', $every, $folder, $time, $days, $copy, $keep, $server), $leave_out);
	$mounts = zfsmFolderMounts();
	$wrong = zfsmScheduleFolderWrong($job);
	if ($wrong !== '') return array('saved' => false, 'why' => 'Nothing was saved: '.$wrong, 'said' => '');
	$listed = zfsmScheduleCoverRead($cfg, $wait);
	$placed = zfsmScheduleFolderPlaced($job, $mounts, $listed);
	$after = array();
	$changed = zfsmScheduleSnapshotChange(function($all) use (&$job, &$placed, $cfg, $listed, $mounts) {
		$was = zfsmScheduleFollowed('', $all, 'zfsmScheduleFolders');
		$placed = zfsmFolderHostKept($job, $was, $placed);
		if ($placed[0] === null) return 'Nothing was saved: '.$placed[1];
		$job = $placed[0];
		// Into $job's folder, where zfsmScheduleSnapshotPlace finds it and its id.
		return zfsmFolderPut($was === null ? $all : zfsmFolderEveryMove($all, $was, $job), $job, $cfg, $listed, $mounts, $placed[2]);
	}, $after);
	if (!$changed['saved']) return $changed + array('said' => '');
	return $changed + array('said' => zfsmScheduleFolderSaid($job, $after, $listed, $mounts, zfsmScheduleSavedNow($changed)).($placed[1] === '' ? '' : '. '.$placed[1]));
}

// Copy Every Dataset to a Folder off: its record gone; the Nones in its folder stay for when it is on again there.
function zfsmScheduleFoldersOff() {
	$changed = zfsmScheduleSnapshotChange(function($all) { return array_diff_key($all, zfsmScheduleOwn($all, '', 'zfsmScheduleFolders')); });
	return $changed + array('said' => $changed['saved'] ? 'Copy Every Dataset to a Folder is off; the copies it made stay' : '');
}

// $jobs with $id's folder copy, or None, in the folder of $job.
function zfsmFolderSetInto($jobs, $id, $job) {
	$jobs[$id] = array('dest' => $job['dest'], 'server' => $job['server']) + $jobs[$id];
	return $jobs;
}

// $jobs with Copy Every Dataset to a Folder, $was, moved into the folder of $job, and with it each None in its old folder that leaves a dataset out of it,
// not out of a dataset's own copy there; one at or below a dataset with a record in $job's folder goes, as that record decides there.
function zfsmFolderEveryMove($jobs, $was, $job) {
	$into = zfsmFolderInto($job['dest'], $job['server']);
	if ($into($was)) return $jobs;
	$from = zfsmFolderInto($was['dest'], $was['server']);
	$owns = array_column(array_filter(zfsmFolderCopying($jobs), function($job) use ($from) { return $from($job) && $job['dataset'] !== ''; }), 'dataset');
	$there = array_column(array_filter($jobs, $into), 'dataset');
	// It and each None not under a dataset's own copy: those copies and their Nones stay.
	foreach (array_filter($jobs, $from) as $id => $moves) {
		if (zfsmUnderAny($moves['dataset'], $owns)) continue;
		if (zfsmUnderAny($moves['dataset'], $there)) unset($jobs[$id]);
		else $jobs = zfsmFolderSetInto($jobs, $id, $job);
	}
	return $jobs;
}

// Save's answer for $job, with $jobs as saved: what it makes of how many datasets a run copies by its plan (zfsmFolderPlan) of $listed, what
// stays beside dated versions, why it leaves out or clashes on the others there, and Leave Out's count; a cron line's next run from $now.
function zfsmScheduleFolderSaid($job, $jobs, $listed, $mounts, $now) {
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	list($left, , $clashes, $copying) = zfsmFolderPlan($job, $jobs, $pools, zfsmScheduleListed($listed)[0], zfsmFolderMounted($mounts));
	$clashed = array_values(array_unique(array_map('zfsmFolderClashSaid', array_keys($clashes), $clashes)));
	$leave = zfsmScheduleLeaveOutSaid($job, $jobs, $listed);
	list($what, $keeps) = zfsmFolderKindWords($job);
	$beside = zfsmFolderBeside($job, $jobs, $copying, $mounts);
	return 'Saved: '.$what.' of '.($unread !== '' && !$pools ? 'each dataset' : 'each of '.count($copying).' dataset(s)').($job['dataset'] === '' ? '' : ' ('.$job['dataset'].' and below)')
		.' in '.zfsmFolderTopSaid($job).' '.zfsmScheduleWhenNext($job, $now).$keeps.($beside !== '' ? '; '.$beside : '')
		.($left ? '; left out: '.zfsmKeepFirst($left) : '').($clashed ? '; not copied: '.zfsmKeepFirst($clashed) : '')
		.($unread !== '' ? '; not every dataset could be read: '.$unread : '').($leave !== '' ? '. '.$leave : '');
}

// Why $job, a folder copy, can't be beside $jobs (it not among them): another's copy goes where its copy does, or one goes inside the other's, whose
// runs make it match their dataset (zfsmFolderNested); each at any place of its folder (zfsmFolderTopPlaces). '' when none, and for a None.
function zfsmFolderMeet($job, $jobs) {
	if (!zfsmScheduleRepeats($job['every'])) return '';
	// Read for a folder here: Save has refused it already when they can't be (zfsmScheduleFolderPlaced).
	$mounts = zfsmFolderMounts() ?? array();
	$mine = zfsmFolderNamedPlaces($job, $mounts);
	foreach (zfsmFolderCopying($jobs) as $other) {
		// The same path on another server is another folder.
		if ($other['server'] !== $job['server']) continue;
		$theirs = zfsmFolderNamedPlaces($other, $mounts);
		if (array_intersect($mine, $theirs)) return zfsmScheduleWhat($other).' ('.zfsmScheduleWhen($other).') also '.($other['dataset'] === '' ? 'copies' : 'copy').' into '.zfsmFolderTopSaid($job).'; pick another Folder';
		foreach (array(array($job, $mine, $other, $theirs), array($other, $theirs, $job, $mine)) as list($outer, $outs, $inner, $ins)) {
			if (!zfsmFolderNested($outer, $outs, $inner, $ins)) continue;
			if ($outer['dataset'] === '') return zfsmScheduleWhat($inner).' ('.zfsmScheduleWhen($inner).') copy into '.$inner['dest'].zfsmReplicaTargetOn($inner).', inside the folder of '.zfsmScheduleWhat($outer).'; pick another Folder';
			if ($outer['folder'] === 'versions') return zfsmFolderTopSaid($inner).' is inside '.zfsmFolderTop($outer).', which holds the dated versions of '.$outer['dataset']
				.' ('.zfsmScheduleWhen($outer).'); pick another Folder';
			return zfsmFolderTopSaid($inner).' is inside '.zfsmFolderTop($outer).', which '.zfsmScheduleWhat($outer).' ('.zfsmScheduleWhen($outer).') make match '.$outer['dataset']
				.', so their runs would remove it; pick another Folder';
		}
	}
	return '';
}

// Whether $inner's copy, at one of $ins, is inside $outer's, at one of $outs, but not at the place there left to a dataset below with its own;
// in the folder of Copy Every Dataset to a Folder, a copy into that folder takes the place of its dataset's (zfsmFolderOwnClash: or it clashes).
function zfsmFolderNested($outer, $outs, $inner, $ins) {
	if ($outer['dataset'] === '' && $inner['dest'] === $outer['dest']) return false;
	$below = zfsmUnderAny($inner['dataset'], array($outer['dataset'])) ? substr($inner['dataset'], strlen($outer['dataset'])) : null;
	foreach ($outs as $out) foreach ($ins as $in) if (zfsmStartsWith($in, $out.'/') && $in !== $out.$below) return true;
	return false;
}

// zfsmScheduleSnapshotPut of a folder copy, or why not: a Mirror whose runs would refuse a dataset they copy (zfsmFolderMirrorNot; $held: on a host, zfsmFolderHostHeld's).
function zfsmFolderPut($jobs, &$job, $cfg, $listed, $mounts, $held) {
	$jobs = zfsmScheduleSnapshotPut($jobs, $job, false, $cfg);
	$not = is_array($jobs) ? zfsmFolderMirrorNot($job, $jobs, $listed, $mounts, $held) : '';
	return $not === '' ? $jobs : 'Nothing was saved: '.$not;
}

// Why Save refuses $job, a Mirror placed in $jobs: the place of a dataset its runs copy (zfsmFolderPlan of $listed) holds a dated version
// that dataset lacks, or may, so each run would copy none of it (zfsmFolderMirrorOf, as a run); '' when none.
function zfsmFolderMirrorNot($job, $jobs, $listed, $mounts, $held) {
	foreach (zfsmFolderPlanRefused($job, $jobs, $listed, $mounts, $held) as $zdataset => $why) return zfsmFolderOf($job, $zdataset).zfsmReplicaTargetOn($job).' '.zfsmFolderMirrorPick($why);
	return '';
}

// Of the datasets a run of $job, placed in $jobs, copies, each it would refuse to mirror: zfsmFolderMirrorRefused's; on a host, those of $held, as Save read them there.
function zfsmFolderPlanRefused($job, $jobs, $listed, $mounts, $held = array()) {
	$folder = zfsmFolderMirrorInto($job, $mounts);
	if ($folder === null && !$held) return array();
	$copying = zfsmFolderPlanOf($job, $jobs, $listed, $mounts)[3];
	return $folder === null ? array_intersect_key($held, array_flip($copying)) : zfsmFolderMirrorRefused($job, $copying, $folder, zfsmScheduleListed($listed)[0]);
}

// zfsmFolderPlan of a run of $job, placed in $jobs, by $listed and the kernel's $mounts.
function zfsmFolderPlanOf($job, $jobs, $listed, $mounts) {
	return zfsmFolderPlan($job, $jobs, zfsmScheduleCovered($listed, $job, $jobs)[0], zfsmScheduleListed($listed)[0], zfsmFolderMounted($mounts));
}

// Save's and Remove's note once $was is gone from its folder ($jobs as saved): what a Mirror from above that now takes its dataset there would
// refuse, at, below or above it; '' when nothing, as for no folder copy. $listed: zfsmScheduleCoverRead's; null: read here, only for such a Mirror.
function zfsmFolderGivenUpSaid($was, $jobs, $cfg, $listed = null) {
	if ($was === null) return '';
	$zdataset = $was['dataset'];
	$job = zfsmScheduleFollowed($zdataset, $jobs, zfsmFolderInto($was['dest'], $was['server']));
	if ($job === null || zfsmScheduleLeaveOutBy($job, $zdataset) !== null) return '';
	$mounts = zfsmFolderMounts();
	if (zfsmFolderMirrorInto($job, $mounts) === null) return '';
	$listed = $listed ?? zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COUNT_WAIT);
	$what = zfsmScheduleWhat($job);
	if (!isset(zfsmScheduleListed($listed)[0][$zdataset]) && ($listed['code'] ?? 1) !== 0) return 'Whether '.$what.' can copy it was not checked: '.zfsmScheduleSnapshotNot($zdataset, $listed);
	$refused = array_filter(zfsmFolderPlanRefused($job, $jobs, $listed, $mounts), function($name) use ($zdataset) {
		return zfsmUnderAny($name, array($zdataset)) || zfsmUnderAny($zdataset, array($name));
	}, ARRAY_FILTER_USE_KEY);
	if (!$refused) return '';
	$places = array_map(function($name, $held) use ($job) { return $name.' and below: '.zfsmFolderOf($job, $name).' '.$held; }, array_keys($refused), $refused);
	// The Mirror's own dataset has no Leave Out.
	$leave = isset($refused[$job['dataset']]) ? 'Move' : 'Press Leave Out in the Schedules of '.(count($refused) === 1 ? key($refused) : 'each').', or move';
	return ucfirst($what).' can\'t copy '.zfsmKeepFirst($places).'. '.$leave.' the dated versions elsewhere';
}

// Save's note on $job, Dated versions placed in $jobs: the tops it copies ($copying: zfsmFolderPlan's) that hold more than versions, such
// as a mirror's files, which stay; a place left to a dataset below with its own copy there is not more (Q6). '' when none.
function zfsmFolderBeside($job, $jobs, $copying, $mounts) {
	$folder = zfsmFolderHere($job, $mounts)[0];
	if ($job['folder'] !== 'versions' || $folder === null) return '';
	$beside = array();
	foreach (zfsmFolderTops($job, $copying) as $top) {
		$place = zfsmFolderOf($job, $top, $folder);
		$own = array_filter(zfsmFolderCopying(array_filter($jobs, zfsmFolderInto($job['dest'], $job['server']))), function($other) use ($top) { return zfsmStartsWith($other['dataset'], $top.'/'); });
		$places = array_map(function($other) use ($top) { return explode('/', substr($other['dataset'], strlen($top) + 1))[0]; }, $own);
		$held = array_merge(array('.', '..'), $places, zfsmFolderVersions($place, array()), zfsmFolderVersions($place, array(), true));
		if (array_diff(@scandir($place) ?: array(), $held)) $beside[] = zfsmFolderOf($job, $top);
	}
	return $beside ? 'the files already in '.zfsmKeepFirst($beside, ', ').' stay beside the versions until you remove them' : '';
}

// Of $copying, the datasets at the top of $job's copies (zfsmFolderTopOf): each a place of its own in its folder.
function zfsmFolderTops($job, $copying) {
	return array_values(array_filter($copying, function($zdataset) use ($job) { return zfsmFolderTopOf($job, $zdataset) === $zdataset; }));
}

// What $job, a folder copy that repeats, makes, and for Dated versions what Versions to keep keeps, as Save and Schedules say them.
function zfsmFolderKindWords($job) {
	if ($job['folder'] !== 'versions') return array('a mirror', '');
	$kept = zfsmKeepWords($job['keep']);
	return array('dated versions', '; it keeps '.($kept === '' ? 'all versions' : $kept.' of its versions'));
}

// Where $job copies $zdataset, as Schedules says it: its place, or for Dated versions the versions in its top's place.
function zfsmFolderInWords($job, $zdataset) {
	return ($job['folder'] === 'versions' ? 'the dated versions in '.zfsmFolderOf($job, zfsmFolderTopOf($job, $zdataset)) : zfsmFolderOf($job, $zdataset)).zfsmReplicaTargetOn($job);
}
