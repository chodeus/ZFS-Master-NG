<?php
// Settings' Skip When Nothing Changed: the pools a run of scheduled snapshots or copies leaves out, as no dataset it covers there was written to since
// it last took or copied them. A pool whose disks show no write isn't listed either: a read could wake a disk that sleeps.

// How old, in days, a pool's last snapshots or copies may be at the next run for this one to leave it out; Dataset Icon Alert Max Days when that is fewer.
define('ZFSM_UNCHANGED_DAYS', 7);

// In RAM, as the disks' counts are: a restart forgets it, and the next run takes every pool.
function zfsmUnchangedFile($id) {
	return zfsmJobDir('schedule').'/'.$id.'.unchanged.json';
}

// What a record of $job holds for: once a schedule, a setting or what it copies to (zfsmUnchangedPlace) changed, the next run takes every pool. Null
// when that can't be told.
function zfsmUnchangedAs($job, $jobs, $cfg, $mounts = null) {
	$place = zfsmUnchangedPlace($job, $mounts);
	return $place === null ? null : sha1(zfsmJson(array($jobs, $cfg, $place)));
}

// The pool or disk here $job copies to and when it was connected, as another in its place has no copy yet; no disk is read for it, and no other server or
// network share asked: one swapped there isn't seen. Null when it can't be told. $mounts: a folder copy's (zfsmFolderMounts), those now when null.
function zfsmUnchangedPlace($job, $mounts) {
	if (zfsmScheduleFolders($job) && $job['server'] === '') {
		$mounts = $mounts ?? zfsmFolderMounts() ?? array();
		$at = array_map(function($place) use ($mounts) { return zfsmFolderMountOf($place, $mounts)[0] ?? null; }, zfsmFolderPlaces(zfsmStatePath($job['dest']), $mounts));
		$on = array_values(array_filter($mounts, function($mount) use ($at) { return in_array($mount[1], $at, true); }));
		// A disk's /dev node is as old as its connection.
		$since = array_map(function($mount) { return $mount[2] === 'zfs' ? zfsmPoolLoaded(explode('/', $mount[0])[0]) : @filectime(zfsmStatePath($mount[0])); }, $on);
		return $on ? array($on, $since) : null;
	}
	return $job['dest'] === '' || $job['server'] !== '' ? '' : zfsmPoolLoaded(explode('/', $job['dest'])[0]);
}

function zfsmUnchangedOn($cfg) {
	return (int)($cfg['skip_unchanged'] ?? 0) === 1;
}

// Whether it is on for $job: never with Sends' 'newest', whose runs ask the copy what it holds.
function zfsmUnchangedFor($job, $cfg) {
	return zfsmUnchangedOn($cfg) && ($job['sends'] ?? '') !== 'newest';
}

// By pool, what $job's last run kept (zfsmUnchangedDid) that still holds: none with the setting off, after a run with a problem, or for one with
// commands, as its Before may write what it covers.
function zfsmUnchangedRead($job, $jobs, $cfg, $now) {
	if (!zfsmUnchangedFor($job, $cfg) || zfsmScheduleCommandsOf($job) || zfsmScheduleFailures($job['id']) > 0) return array();
	$kept = json_decode((string)@file_get_contents(zfsmUnchangedFile($job['id'])), true);
	$mounts = zfsmScheduleFolders($job) ? zfsmFolderMounts() ?? array() : array();
	if (!isset($kept['as']) || $kept['as'] !== zfsmUnchangedAs($job, $jobs, $cfg, $mounts)) return array();
	// When the array starts has no next time: how old they are now.
	$oldest = (zfsmScheduleNext($job, $now) ?? $now) - min(ZFSM_UNCHANGED_DAYS, $cfg['snap_max_days_alert']) * 86400;
	// A folder copy takes only what is mounted.
	$mounted = zfsmFolderMounted($mounts);
	return array_filter($kept['pools'], function($pool) use ($now, $oldest, $mounted) {
		return $pool['at'] <= $now && $pool['at'] >= $oldest && $pool['mounts'] == array_intersect_key($mounted, array_flip(array_merge($pool['took'], $pool['not'])));
	});
}

// Keeps $pools for $job's next run; with the setting off, forgets them. When it can't be written the older record stays: nothing written since its
// snapshots is nothing written since the last ones either. $mounts: as a folder copy's run found them.
function zfsmUnchangedKeep($job, $jobs, $cfg, $pools, $mounts = null) {
	if (!zfsmUnchangedFor($job, $cfg)) zfsmUnchangedForget($job['id']);
	else zfsmWriteFileAtomic(zfsmUnchangedFile($job['id']), zfsmJson(array('as' => zfsmUnchangedAs($job, $jobs, $cfg, $mounts), 'pools' => $pools))."\n");
}

// Of $pools (by pool, the datasets a run at $now covers), what to keep for each it did all of ($done, by name), but for those it can't take ($not); none
// while a Keep has more to remove. $since: what zfs's written counts from, @ or # and a name. $mounted: zfsmFolderMounted's, for a folder copy.
function zfsmUnchangedDid($pools, $done, $now, $since, $not = array(), $mounted = array()) {
	if (zfsmKeepMore()) return array();
	$did = array_filter($pools, function($datasets) use ($done, $not) { return !array_diff($datasets, $done, $not); });
	return array_map(function($datasets) use ($now, $since, $not, $mounted) {
		return array('at' => $now, 'since' => $since, 'took' => array_values(array_diff($datasets, $not)), 'not' => array_values(array_intersect($datasets, $not)),
			'mounts' => array_intersect_key($mounted, array_flip($datasets)), 'disks' => array());
	}, $did);
}

// Before Run Now and a script's run, so those take every pool.
function zfsmUnchangedForget($id) {
	@unlink(zfsmUnchangedFile($id));
}

// The sectors each disk of $pool was written so far, by name, and its load_guid; empty when one can't be told. What is still in memory is written first,
// as zfs's written counts it only then: null when it could not be.
function zfsmPoolWritten($pool) {
	if ((zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zpool', array('sync', $pool))['code'] ?? 1) !== 0) return null;
	$status = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zpool', array('status', '-LP', $pool));
	// An encrypted disk counts from none again once unlocked.
	$loaded = zfsmPoolLoaded($pool);
	if (($status['code'] ?? 1) !== 0 || $loaded === null) return array();
	// A spare not in use is written nothing.
	preg_match_all('~^[ \t]+/dev/(\S+)~m', preg_split('/^\tspares\s*$/m', $status['output'])[0], $found);
	$written = array_combine($found[1], array_map('zfsmDiskWritten', $found[1]));
	return !$written || in_array(null, $written, true) ? array() : $written + array('load_guid' => $loaded);
}

// $pool's load_guid, new at each import; null when it can't be read.
function zfsmPoolLoaded($pool) {
	$loaded = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zpool', array('get', '-H', '-p', '-o', 'value', 'load_guid', $pool));
	return ($loaded['code'] ?? 1) === 0 ? trim($loaded['output']) : null;
}

// The sectors $disk (its name in /dev) was written so far; null when that can't be told, as when none are. Unraid's md devices, which array disks' pools
// are on, count none: disks.ini has the disk behind each, which Unraid may not write to unless its status is DISK_OK (a disabled disk is emulated).
function zfsmDiskWritten($disk) {
	if (preg_match('/^md[0-9]/', $disk) === 1) {
		$disks = @parse_ini_file(zfsmStatePath('/var/local/emhttp/disks.ini'), true) ?: array();
		$disk = array_column(array_filter($disks, function($row) { return ($row['status'] ?? '') === 'DISK_OK'; }), 'device', 'deviceSb')[$disk] ?? '';
	}
	$counts = preg_split('/\s+/', trim((string)@file_get_contents(zfsmStatePath('/sys/class/block/'.$disk.'/stat'))));
	return (int)($counts[6] ?? 0) ?: null;
}

// Before a run of $job lists a dataset: array(the pools it leaves out; those zfsmUnchangedSplit may, with 'disks' as they are now; zfs list's
// arguments for the rest: none lists every pool, null when there is no rest).
function zfsmUnchangedStill($job, $jobs, $cfg, $now) {
	$still = $maybe = array();
	foreach (zfsmUnchangedRead($job, $jobs, $cfg, $now) as $pool => $kept) {
		$disks = zfsmPoolWritten($pool);
		if ($disks !== null && $disks && $disks == $kept['disks']) $still[$pool] = $kept;
		elseif ($disks !== null) $maybe[$pool] = array('disks' => $disks) + $kept;
	}
	if (!$still) return array(array(), $maybe, array());
	// A dataset's own schedule covers datasets of its pool alone.
	if ($job['dataset'] !== '') return array($still, array(), null);
	$pools = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zpool', array('list', '-H', '-o', 'name'));
	if (($pools['code'] ?? 1) !== 0) return array(array(), $maybe, array());
	$rest = array_values(array_diff(zfsmLines($pools['output']), array_keys($still)));
	if (!$rest) return array($still, $maybe, zfsmUnchangedNamed($still) ? null : array());
	// A run that copies reads what is under its dataset here.
	$under = zfsmScheduleCopiesUnder($job) && $job['server'] === '' ? array_intersect(array(explode('/', $job['dest'])[0]), array_keys($still)) : array();
	return array($still, $maybe, array_merge(array('-r'), $rest, array_values($under)));
}

// The pools of $left with a dataset the run took.
function zfsmUnchangedNamed($left) {
	return array_keys(array_filter($left, function($kept) { return (bool)$kept['took']; }));
}

// $pools (by pool, the datasets a run would take) as array(those to take; those of $maybe to leave out). A dataset without the snapshot or bookmark
// of the last run shows -.
function zfsmUnchangedSplit($pools, $maybe) {
	$left = array_filter(array_intersect_key($maybe, $pools), function($kept, $pool) use ($pools) {
		$asked = array_values(array_diff($pools[$pool], $kept['not']));
		// One renamed since has its snapshots, but no copy.
		if ($asked != $kept['took']) return false;
		// zfs get without a name answers for every dataset.
		if (!$asked) return true;
		$written = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zfs', array_merge(array('get', '-H', '-p', '-o', 'value', 'written'.$kept['since']), $asked));
		return ($written['code'] ?? 1) === 0 && zfsmLines($written['output']) === array_fill(0, count($asked), '0');
	}, ARRAY_FILTER_USE_BOTH);
	return array(array_diff_key($pools, $left), $left);
}

// What a run of $job covers now: array(what zfs listed, null when it had nothing to list; zfsmScheduleCovered's two; the pools it leaves out).
function zfsmUnchangedCovered($job, $jobs, $cfg, $now, $wait) {
	list($left, $maybe, $only) = zfsmUnchangedStill($job, $jobs, $cfg, $now);
	if ($only === null) return array(null, array(), '', $left);
	$listed = zfsmScheduleCoverRead($cfg, $wait, $only);
	list($covered, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	// With a problem to tell, a run leaves out nothing it listed.
	list($pools, $same) = zfsmUnchangedSplit(array_diff_key($covered, $left), $unread === '' && zfsmScheduleSnapshotSelf($job, $listed) === '' ? $maybe : array());
	// A pool it covers nothing of, as one that only holds copies, needs no list while its disks show no write.
	$none = $job['dataset'] === '' ? array_diff(preg_grep('~/~', array_keys(zfsmScheduleListed($listed)[0]), PREG_GREP_INVERT), array_keys($covered + $left)) : array();
	foreach ($none as $pool) $same[$pool] = array('at' => $now, 'since' => '', 'took' => array(), 'not' => array(), 'mounts' => array(), 'disks' => $maybe[$pool]['disks'] ?? array());
	return array($listed, $pools, $unread, $left + $same);
}

// The result (its text, then zfsmScheduleSnapshotTell's 'unchanged') of a run that leaves out all it covers ($left), $not its first words; null for any other.
function zfsmUnchangedAll($job, $jobs, $cfg, $pools, $unread, $left, $not) {
	if ($pools || $unread !== '' || !zfsmUnchangedNamed($left)) return null;
	zfsmUnchangedKeep($job, $jobs, $cfg, $left);
	return array($not.'no dataset it covers changed since its last ones', 'unchanged');
}

// What a run says of the pools it left out ($left); '' for none.
function zfsmUnchangedSaid($left) {
	$named = zfsmUnchangedNamed($left);
	return $named ? 'Left out, as no dataset it covers there changed since its last ones '.zfsmScheduleNamesSaid($named) : '';
}
