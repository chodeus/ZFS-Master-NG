<?php
// Folder copies' dated versions (ZFSMFolder.php): each run copies a dataset and those below into a folder of its own inside the
// dataset's copy, named by when the run started, sharing unchanged files with the newest before it (rsync --link-dest).

// A version's name: the script's (date +%Y-%m-%d_%H%M), so its versions count among ours.
define('ZFSM_FOLDER_VERSION', '/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$/D');
// Each a tree to remove: a run removes this many, the next runs the rest.
define('ZFSM_FOLDER_VERSION_PRUNE', 10);

// The versions in $top, a dataset's copy, oldest first: each folder there (no link) named as one, but $below, the places of the datasets
// below with copies of their own there; with $part, those named as one and .part, each a run's not complete.
function zfsmFolderVersions($top, $below, $part = false) {
	$names = @scandir($top);
	if ($names === false) return array();
	$versions = array();
	foreach ($names as $name) {
		$bare = $part ? preg_replace('/\.part$/D', '', $name, 1, $cut) : $name;
		if (($part && !$cut) || preg_match(ZFSM_FOLDER_VERSION, $bare) !== 1 || in_array($name, $below, true) || is_link($top.'/'.$name) || !is_dir($top.'/'.$name)) continue;
		$versions[] = $name;
	}
	sort($versions, SORT_STRING);
	return $versions;
}

// Where a run makes $zdataset's version $name in $top, by key: its name, $below, its folder (part, null when it makes none), the newest
// version it shares files with (base) or null, why it makes none or '', whether that is a problem. One a stopped run left is carried on
// under $name; two runs in one minute make one.
function zfsmFolderVersionStart($zdataset, $top, $name, $below) {
	$version = array('top' => $top, 'name' => $name, 'below' => $below, 'part' => null, 'base' => null, 'why' => '', 'problem' => false);
	$versions = zfsmFolderVersions($top, $below);
	if (in_array($name, $versions, true)) return array_replace($version, array('why' => $zdataset.' made no new version: one of '.$name.' is there already'));
	$part = $top.'/'.$name.'.part';
	$left = zfsmFolderVersions($top, $below, true);
	$last = end($left);
	if ($last !== false && $last !== $name.'.part' && !@rename($top.'/'.$last, $part)) {
		return array_replace($version, array('why' => $zdataset.' and below were not copied: the version a stopped run left could not be carried on', 'problem' => true));
	}
	$newest = end($versions);
	return array_replace($version, array('part' => $part, 'base' => $newest === false ? null : $top.'/'.$newest));
}

// $zdataset's version done at $part: named $name, then Versions to keep ($keep) on the versions in $top. array(what it did, its problem or '').
function zfsmFolderVersionEnd($zdataset, $top, $part, $name, $keep, $below) {
	if (!@rename($part, $top.'/'.$name)) return array('', 'Version '.$name.' of '.$zdataset.' could not be named: the next run carries it on');
	return zfsmFolderVersionsPrune($zdataset, $top, $keep, $below);
}

// Versions to keep ($keep, Keep's rules: zfsmKeepKept, by the time in each name) on the versions in $top; each rule keeps the newest.
// array(what it removed or '', why one stayed or '').
function zfsmFolderVersionsPrune($zdataset, $top, $keep, $below) {
	$rules = zfsmKeepRules($keep);
	$newest = array_reverse(zfsmFolderVersions($top, $below));
	if (!$rules || count($newest) < 2) return array('', '');
	$dated = array_map(function($name) {
		$at = DateTime::createFromFormat('!Y-m-d_Hi', $name);
		return array('name' => $name, 'creation' => $at === false ? 0 : $at->getTimestamp());
	}, $newest);
	$gone = array_reverse(array_values(array_diff($newest, array_keys(zfsmKeepKept($dated, $rules)))));
	list($removed, $stayed) = array(0, '');
	foreach (array_slice($gone, 0, ZFSM_FOLDER_VERSION_PRUNE) as $name) {
		if (zfsmJobStopping()) break;
		// A link is not followed: rm takes it alone.
		$out = runProcess('rm', array('-rf', '--one-file-system', '--', $top.'/'.$name));
		if (($out['code'] ?? 1) === 0) $removed++;
		else $stayed = 'Version '.$name.' of '.$zdataset.' was not removed: '.zfsmCommandError($out, 'rm failed');
	}
	$later = count($gone) - $removed;
	$did = $removed ? 'Versions to keep removed '.$removed.' version(s) of '.$zdataset : '';
	return array($did.($later > 0 ? ($removed ? '; ' : 'Versions to keep removes ').$later.' more at the next runs' : ''), $stayed);
}

// Why a mirror would not copy $zdataset, mounted at $mount, into $to, its copy: that holds dated versions and nothing the dataset has,
// as the script's dated copies do, which --delete would remove; '' when none.
function zfsmFolderMirrorWhy($zdataset, $to, $mount) {
	foreach (array_diff(@scandir($to) ?: array(), array('.', '..')) as $name) {
		if (@lstat($mount.'/'.$name) !== false) return '';
	}
	return zfsmFolderVersions($to, array()) ? $zdataset.' and below were not copied: its folder holds dated versions, which a mirror would remove: pick Dated versions, or another Folder' : '';
}

// The version a run of $job started at $now makes of the dataset at the top of $zdataset's copy in $folder, decided at its first dataset
// in $versions (by top): zfsmFolderVersionStart's. Null for a mirror that copies; false when the run copies none of the top's datasets.
function zfsmFolderVersionOf($job, $zdataset, &$versions, $folder, $rows, $mounted, $now) {
	$top = zfsmFolderTopOf($job, $zdataset);
	if (!array_key_exists($top, $versions)) $versions[$top] = zfsmFolderVersionOpen($job, $zdataset, $top, $folder, $rows, $mounted, $now);
	if ($versions[$top] === null) return null;
	return $versions[$top]['part'] === null ? false : $versions[$top];
}

// zfsmFolderVersionOf's at $top's first dataset, $zdataset: a mirror's is null, or why it copies none when it copies the top (zfsmFolderMirrorWhy).
function zfsmFolderVersionOpen($job, $zdataset, $top, $folder, $rows, $mounted, $now) {
	$place = zfsmFolderOf($job, $top, $folder);
	if ($job['folder'] === 'versions') return zfsmFolderVersionStart($top, $place, date('Y-m-d_Hi', $now), zfsmFolderBelow($top, $rows, $mounted));
	$why = $zdataset === $top ? zfsmFolderMirrorWhy($top, $place, rtrim($rows[$top][1], '/')) : '';
	return $why === '' ? null : array('part' => null, 'why' => $why, 'problem' => true);
}

// The end of each version a run of $job began ($versions, by top): one none of whose datasets is $missed (did not land) is named and
// Versions to keep runs; another is carried on next run. array(what they say, their problems, the tops it made none of, no problem).
function zfsmFolderVersionsClose($job, $versions, $missed) {
	$notes = $problems = $none = array();
	foreach (array_filter($versions) as $top => $version) {
		if ($version['problem']) {
			$problems[] = $version['why'];
			continue;
		}
		if ($version['part'] === null) {
			$notes[] = $version['why'];
			$none[] = $top;
			continue;
		}
		if (array_filter($missed, function($zdataset) use ($job, $top) { return zfsmFolderTopOf($job, $zdataset) === $top; })) {
			$notes[] = 'Version '.$version['name'].' of '.$top.' is not complete: the next run carries it on';
			continue;
		}
		list($did, $why) = zfsmFolderVersionEnd($top, $version['top'], $version['part'], $version['name'], $job['keep'], $version['below']);
		if ($did !== '') $notes[] = $did;
		if ($why !== '') $problems[] = $why;
	}
	return array($notes, $problems, $none);
}
