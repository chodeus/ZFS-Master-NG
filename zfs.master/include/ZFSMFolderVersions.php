<?php
// Folder copies' dated versions (ZFSMFolder.php): each run copies a dataset and those below into a folder of its own inside the
// dataset's copy, named by when the run started, sharing unchanged files with the newest before it (rsync --link-dest).

// A version's name: the script's (date +%Y-%m-%d_%H%M), so its versions count among ours.
define('ZFSM_FOLDER_VERSION_DATE', 'Y-m-d_Hi');
define('ZFSM_FOLDER_VERSION', '/^[0-9]{4}-[0-9]{2}-[0-9]{2}_[0-9]{4}$/D');
define('ZFSM_FOLDER_VERSION_GLOB', '[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]_[0-9][0-9][0-9][0-9]');
define('ZFSM_FOLDER_VERSION_MOUNTED', 'another filesystem is mounted at or inside it: unmount that first');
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

// zfsmFolderVersions in $top, on $far when it is there: array(those complete, those not), or why a host's could not be read.
function zfsmFolderVersionsIn($top, $below, $far = null) {
	if ($far === null) return array(zfsmFolderVersions($top, $below), zfsmFolderVersions($top, $below, true));
	$dated = zfsmFolderHostDated($far, $top);
	if (is_string($dated)) return $dated;
	$dated = array_diff($dated, $below);
	sort($dated, SORT_STRING);
	$part = preg_grep('/\.part$/D', $dated);
	return array(array_values(array_diff($dated, $part)), array_values($part));
}

// $from in $top renamed $to, on $far when it is there: null, or once it could not be what a host said, in ().
function zfsmFolderVersionMove($top, $from, $to, $far) {
	if ($far === null) return @rename($top.'/'.$from, $top.'/'.$to) ? null : '';
	$why = $from === $to ? '' : zfsmFolderHostMove($far, $top, $from, $to);
	return $why === '' ? null : ' ('.$why.')';
}

// Whether $top holds a dated version, complete or not.
function zfsmFolderDated($top) {
	return zfsmFolderVersions($top, array()) || zfsmFolderVersions($top, array(), true);
}

// Where a run makes $zdataset's version $name in $top, on $far when it is there: its folder (part, null for none), the newest version before (base),
// why none, and whether that is a problem. One a stopped run left is carried on under $name; two runs in one minute make one.
function zfsmFolderVersionStart($zdataset, $top, $name, $below, $far = null) {
	$version = array('top' => $top, 'name' => $name, 'below' => $below, 'part' => null, 'base' => null, 'why' => '', 'problem' => false);
	$not = $zdataset.' and below were not copied: ';
	$dated = zfsmFolderVersionsIn($top, $below, $far);
	if (is_string($dated)) return array_replace($version, array('why' => $not.'its folder '.$dated, 'problem' => true));
	list($versions, $left) = $dated;
	if (in_array($name, $versions, true)) return array_replace($version, array('why' => $zdataset.' made no new version: one of '.$name.' is there already'));
	$last = end($left);
	$why = $last === false ? null : zfsmFolderVersionMove($top, $last, $name.'.part', $far);
	if ($why !== null) return array_replace($version, array('why' => $not.'the version a stopped run left could not be carried on'.$why, 'problem' => true));
	$newest = end($versions);
	return array_replace($version, array('part' => $top.'/'.$name.'.part', 'base' => $newest === false ? null : $top.'/'.$newest));
}

// $zdataset's version done at $version's part: named, then Versions to keep ($keep; $out: zfsmFolderVersionsHolding's). array(what it
// did, its problems).
function zfsmFolderVersionEnd($zdataset, $version, $keep, $out, $far = null) {
	$why = zfsmFolderVersionMove($version['top'], basename($version['part']), $version['name'], $far);
	if ($why !== null) return array('', array('Version '.$version['name'].' of '.$zdataset.' could not be named: the next run carries it on'.$why));
	return zfsmFolderVersionsPrune($zdataset, $version['top'], $keep, $version['below'], $out, $far);
}

// Versions to keep ($keep, Keep's rules: zfsmKeepKept, by the time in each name) on the versions in $top; each rule keeps the newest, and
// the newest copy of each dataset the run left out stays ($out: zfsmFolderVersionsHolding). array(what it removed or '', why each that it could not remove stayed).
function zfsmFolderVersionsPrune($zdataset, $top, $keep, $below, $out, $far = null) {
	$rules = zfsmKeepRules($keep);
	if (!$rules) return array('', array());
	$none = 'Versions to keep removed none: the folder of '.$zdataset.' ';
	$dated = zfsmFolderVersionsIn($top, $below, $far);
	if (is_string($dated)) return array('', array($none.$dated));
	$newest = array_reverse($dated[0]);
	if (count($newest) < 2) return array('', array());
	$held = zfsmFolderVersionsHolding($top, $newest, $out, $far);
	if (is_string($held)) return array('', array($none.$held));
	$dated = array_map(function($name) {
		$at = DateTime::createFromFormat('!'.ZFSM_FOLDER_VERSION_DATE, $name);
		return array('name' => $name, 'creation' => $at === false ? 0 : $at->getTimestamp());
	}, $newest);
	$kept = zfsmKeepKept($dated, $rules) + $held;
	$gone = array_reverse(array_values(array_diff($newest, array_keys($kept))));
	list($removed, $failed) = array(0, array());
	foreach (array_slice($gone, 0, ZFSM_FOLDER_VERSION_PRUNE) as $name) {
		if (zfsmJobStopping() || zfsmReplicaDown($far['remote']['name'] ?? '') !== null) break;
		$why = zfsmFolderVersionRemove($top.'/'.$name, $far);
		if ($why === '') $removed++;
		else $failed[] = 'Version '.$name.' of '.$zdataset.' was not removed: '.$why;
	}
	$later = count($gone) - $removed;
	if ($later > 0) zfsmKeepMore(true);
	$did = $removed ? 'Versions to keep removed '.$removed.' version(s) of '.$zdataset : '';
	return array($did.($later > 0 ? ($removed ? '; ' : 'Versions to keep removes ').$later.' more at the next runs' : ''), $failed);
}

// The version at $path removed, a link alone, not what it leads to: '' or why not. One with a filesystem mounted at or inside it stays whole:
// rm --one-file-system empties one mounted at $path itself, and can't tell one behind a user share (zfsmFolderMountsIn).
function zfsmFolderVersionRemove($path, $far = null) {
	$mounts = $far === null ? zfsmFolderMounts() : zfsmFolderHostMounts($far);
	if (!is_array($mounts)) return 'what is mounted in it could not be read'.$mounts;
	if (zfsmFolderMountsIn($path, $mounts)) return ZFSM_FOLDER_VERSION_MOUNTED;
	if ($far !== null) return zfsmFolderHostRemove($far, dirname($path), basename($path));
	$rm = runProcess('rm', array('-rf', '--one-file-system', '--', $path));
	return ($rm['code'] ?? 1) === 0 ? '' : zfsmCommandError($rm, 'rm failed');
}

// Of the versions in $top, newest first ($newest), by name, the newest holding a copy of each dataset a run left out ($out, its place => the places of those just
// below it, which a run makes for them), or whose place for it is there but can't be read: Keep never removes its last. Or why $far's could not be read.
function zfsmFolderVersionsHolding($top, $newest, $out, $far = null) {
	if ($far !== null) return zfsmFolderHostHolding($far, $top, $newest, $out);
	$held = array();
	foreach ($out as $place => $below) {
		foreach ($newest as $version) {
			$at = $top.'/'.$version.'/'.$place;
			$names = @scandir($at);
			if ($names === false ? !is_dir($at) : !array_diff($names, array('.', '..'), $below)) continue;
			$held[$version] = true;
			break;
		}
	}
	return $held;
}

// Of $datasets, those whose copies are in $top's (zfsmFolderTopOf).
function zfsmFolderOfTop($job, $top, $datasets) {
	return array_values(array_filter($datasets, function($zdataset) use ($job, $top) { return zfsmFolderTopOf($job, $zdataset) === $top; }));
}

// The places in $top's copy of its datasets $left (zfsmFolderLeft's) leaves out ('' for the top, kid, kid/grand), each => the places of
// those just below it (zfsmFolderBelow, by $rows and $mounted).
function zfsmFolderLeftOf($job, $top, $left, $rows, $mounted) {
	$places = array();
	foreach (zfsmFolderOfTop($job, $top, array_keys($left)) as $zdataset) $places[(string)substr($zdataset, strlen($top) + 1)] = zfsmFolderBelow($zdataset, $rows, $mounted);
	return $places;
}

// After a place a mirror would not copy into (zfsmFolderMirrorHeld). A run and a Save it refuses add what to pick (zfsmFolderMirrorPick).
define('ZFSM_FOLDER_MIRROR_NOT', 'holds dated versions, which a mirror could remove');
define('ZFSM_FOLDER_MIRROR_UNREAD', 'could not be read, so it may hold dated versions a mirror could remove');

// Why a mirror's --delete into $to could remove a dated version, complete or not (.part), the dataset mounted at $mount does not have,
// such as the script's or a Dated versions copy's; '' when none. A $to that is there but can't be read may hold one. $far: $to is on that host.
function zfsmFolderMirrorHeld($to, $mount, $far = null) {
	if ($far === null && @scandir($to) === false) return is_dir($to) ? ZFSM_FOLDER_MIRROR_UNREAD : '';
	$dated = zfsmFolderVersionsIn($to, array(), $far);
	if (is_string($dated)) return $dated === 'could not be read' ? ZFSM_FOLDER_MIRROR_UNREAD : $dated;
	return zfsmFolderMirrorLacks(array_merge(...$dated), $mount);
}

// Why a mirror of the dataset mounted at $mount could remove one of the dated versions $names in its copy: it does not have it; '' when none.
function zfsmFolderMirrorLacks($names, $mount) {
	foreach ($names as $name) {
		if (@lstat($mount.'/'.$name) === false) return ZFSM_FOLDER_MIRROR_NOT;
	}
	return '';
}

// $held (zfsmFolderMirrorHeld's) and, for versions found there, what to pick instead.
function zfsmFolderMirrorPick($held) {
	return $held.($held === ZFSM_FOLDER_MIRROR_NOT ? ': pick Dated versions, or another Folder' : '');
}

// The version a run of $job started at $now makes of the dataset at the top of $zdataset's copy in $into (zfsmFolderMade's), decided at its first dataset
// in $versions (by top): zfsmFolderVersionStart's, false when it copies none of the top's datasets. A mirror's: zfsmFolderMirrorOf's.
function zfsmFolderVersionOf($job, $zdataset, &$versions, $into, $rows, $mounted, $now) {
	if ($job['folder'] !== 'versions') return zfsmFolderMirrorOf($zdataset, $versions, zfsmFolderOf($job, $zdataset, $into['path']), $rows, $into['far']);
	$top = zfsmFolderTopOf($job, $zdataset);
	if (!array_key_exists($top, $versions)) {
		$versions[$top] = zfsmFolderVersionStart($top, zfsmFolderOf($job, $top, $into['path']), date(ZFSM_FOLDER_VERSION_DATE, $now), zfsmFolderBelow($top, $rows, $mounted), $into['far']);
	}
	return $versions[$top]['part'] === null ? false : $versions[$top];
}

// A mirror's copy of $zdataset into $place: null, or false when its place or one above's may hold a dated version its dataset lacks
// (zfsmFolderMirrorHeld, in $versions by dataset as held), which it could remove. Parents come first (zfsmFolderPlan).
function zfsmFolderMirrorOf($zdataset, &$versions, $place, $rows, $far = null) {
	if (zfsmUnderAny($zdataset, array_keys($versions))) return false;
	$held = zfsmFolderMirrorHeld($place, rtrim($rows[$zdataset][1], '/'), $far);
	if ($held === '') return null;
	$versions[$zdataset] = array('part' => null, 'why' => $zdataset.' and below were not copied: its folder '.zfsmFolderMirrorPick($held), 'problem' => true, 'held' => $held);
	return false;
}

// Where $job, a folder copy, mirrors into now by the kernel's $mounts; null when no run copies there (zfsmFolderHere), and for Dated versions.
function zfsmFolderMirrorInto($job, $mounts) {
	return $job['folder'] === 'mirror' ? zfsmFolderHere($job, $mounts)[0] : null;
}

// Of $datasets, a run's of $job into $folder with parents first, each a mirror refuses (zfsmFolderMirrorOf), none below another: by name, why.
function zfsmFolderMirrorRefused($job, $datasets, $folder, $rows) {
	$refused = array();
	foreach ($datasets as $zdataset) zfsmFolderMirrorOf($zdataset, $refused, zfsmFolderOf($job, $zdataset, $folder), $rows);
	return array_map(function($version) { return $version['held']; }, $refused);
}

// The folders, as named by zfsmFolderNamed, in which a mirror of $zdataset, its snapshot at $from, kept dated versions it lacks, and those where it
// kept what is mounted ($stayed: zfsmFolderRsync's).
function zfsmFolderMirrorKept($zdataset, $from, $stayed) {
	$versions = array();
	clearstatcache(true);
	foreach ($stayed['versions'] as $path) {
		$in = strpos($path, '/') === false ? '' : dirname($path);
		if (!zfsmFolderHas($from, $in) || @lstat($from.'/'.$path) === false) $versions[] = $in;
	}
	return array_map(function($places) use ($zdataset) {
		$named = array_unique(array_map(function($in) use ($zdataset) { return zfsmFolderNamed(rtrim($zdataset.'/'.$in, '/')); }, $places));
		sort($named, SORT_STRING);
		return $named;
	}, array('versions' => $versions, 'mounts' => $stayed['mounts']));
}

// Whether $from has a folder at $in ('' for $from itself), not one a link there leads to.
function zfsmFolderHas($from, $in) {
	$base = realpath($from);
	return $base !== false && is_dir($from.'/'.$in) && realpath($from.'/'.$in) === rtrim($base.'/'.$in, '/');
}

// $name, a dataset's folder, or the nearest above it that could be a dataset's name: diagnostics find the end of no other.
function zfsmFolderNamed($name) {
	return zfsmValidDatasetName($name) ? $name : zfsmFolderNamed(dirname($name));
}

// $held (zfsmFolderMirrorRefused's) of $zdataset in words. No path in it: diagnostics read a path to the end of its line.
function zfsmFolderRefusedSaid($zdataset, $held) {
	return 'the folder of '.$zdataset.' '.$held;
}

// Why a run of $job would refuse to mirror $zdataset, one of those it copies ($copying: zfsmFolderPlan's): its place or one above it
// (zfsmFolderMirrorRefused); '' when it would not.
function zfsmFolderMirrorWhy($job, $copying, $zdataset, $mounts, $rows) {
	$folder = zfsmFolderMirrorInto($job, $mounts);
	if ($folder === null) return '';
	$above = array_filter($copying, function($name) use ($zdataset) { return zfsmUnderAny($zdataset, array($name)); });
	foreach (zfsmFolderMirrorRefused($job, $above, $folder, $rows) as $at => $held) return zfsmFolderRefusedSaid($at, $held);
	return '';
}

// Each version a run of $job began, by top: named, then Versions to keep, when none of its datasets is $missed; else carried on next run.
// array(what they say, their problems (a list for each top), the tops it made none of, no problem, the tops copied whose versions had one). $left: zfsmFolderLeft's, of $rows and $mounted.
function zfsmFolderVersionsClose($job, $versions, $missed, $left, $rows, $mounted, $far) {
	$notes = $problems = $none = $wrong = array();
	foreach (array_filter($versions) as $top => $version) {
		if ($version['problem']) {
			$problems[] = array($version['why']);
			continue;
		}
		if ($version['part'] === null) {
			$notes[] = $version['why'];
			$none[] = $top;
			continue;
		}
		if (zfsmFolderOfTop($job, $top, $missed)) {
			$notes[] = 'Version '.$version['name'].' of '.$top.' is not complete: the next run carries it on';
			continue;
		}
		list($did, $why) = zfsmFolderVersionEnd($top, $version, $job['keep'], zfsmFolderLeftOf($job, $top, $left, $rows, $mounted), $far);
		if ($did !== '') $notes[] = $did;
		if ($why) list($wrong[], $problems[]) = array($top, $why);
	}
	return array($notes, $problems, $none, $wrong);
}
