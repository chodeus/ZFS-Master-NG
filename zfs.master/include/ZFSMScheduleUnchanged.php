<?php
// Settings' Skip When Nothing Changed: the pools a run of scheduled snapshots leaves out, as no dataset it covers there was written to since the
// snapshots it last took. A pool whose disks show no write isn't listed either: a read could wake a disk that sleeps.

// How old, in days, a pool's last snapshots may be at the next run for this one to leave it out; Dataset Icon Alert Max Days when that is fewer.
define('ZFSM_UNCHANGED_DAYS', 7);

// In RAM, as the disks' counts are: a restart forgets it, and the next run takes every snapshot.
function zfsmUnchangedFile($id) {
	return zfsmJobDir('schedule').'/'.$id.'.unchanged.json';
}

// What a record holds for: once a schedule or a setting changed, the next run takes every snapshot.
function zfsmUnchangedAs($jobs, $cfg) {
	return sha1(zfsmJson(array($jobs, $cfg)));
}

function zfsmUnchangedOn($cfg) {
	return (int)($cfg['skip_unchanged'] ?? 0) === 1;
}

// By pool, what $job's last run kept that still holds: 'at' and 'name' of its last snapshots there, and 'disks' (zfsmPoolWritten's; empty until a run
// left the pool out). None with the setting off, after a run with a problem, or for a schedule with commands: its Before may write what it covers.
function zfsmUnchangedRead($job, $jobs, $cfg, $now) {
	if (!zfsmUnchangedOn($cfg) || zfsmScheduleCommandsOf($job) || zfsmScheduleFailures($job['id']) > 0) return array();
	$kept = json_decode((string)@file_get_contents(zfsmUnchangedFile($job['id'])), true);
	if (($kept['as'] ?? null) !== zfsmUnchangedAs($jobs, $cfg)) return array();
	// When the array starts has no next time: how old they are now.
	$oldest = (zfsmScheduleNext($job, $now) ?? $now) - min(ZFSM_UNCHANGED_DAYS, $cfg['snap_max_days_alert']) * 86400;
	return array_filter($kept['pools'], function($pool) use ($now, $oldest) { return $pool['at'] <= $now && $pool['at'] >= $oldest; });
}

// Keeps $pools for schedule $id's next run; with the setting off, forgets them. When it can't be written the older record stays: nothing written since
// its snapshots is nothing written since the last ones either.
function zfsmUnchangedKeep($id, $jobs, $cfg, $pools) {
	if (!zfsmUnchangedOn($cfg)) zfsmUnchangedForget($id);
	else zfsmWriteFileAtomic(zfsmUnchangedFile($id), zfsmJson(array('as' => zfsmUnchangedAs($jobs, $cfg), 'pools' => $pools))."\n");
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
	// New at each import: an encrypted disk counts from none again once unlocked.
	$loaded = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zpool', array('get', '-H', '-p', '-o', 'value', 'load_guid', $pool));
	if (($status['code'] ?? 1) !== 0 || ($loaded['code'] ?? 1) !== 0) return array();
	// A spare not in use is written nothing.
	preg_match_all('~^[ \t]+/dev/(\S+)~m', preg_split('/^\tspares\s*$/m', $status['output'])[0], $found);
	$written = array_combine($found[1], array_map('zfsmDiskWritten', $found[1]));
	return !$written || in_array(null, $written, true) ? array() : $written + array('load_guid' => trim($loaded['output']));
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
	return array($still, $maybe, $rest ? array_merge(array('-r'), $rest) : null);
}

// $pools (by pool, the datasets a run would take) as array(those to take; those of $maybe to leave out). A dataset without the snapshot last taken shows -.
function zfsmUnchangedSplit($pools, $maybe) {
	$left = array_filter(array_intersect_key($maybe, $pools), function($kept, $pool) use ($pools) {
		$written = zfsmReadWithin(ZFSM_SCHEDULE_COVER_WAIT, 'zfs', array_merge(array('get', '-H', '-p', '-o', 'value', 'written@'.$kept['name']), $pools[$pool]));
		return ($written['code'] ?? 1) === 0 && zfsmLines($written['output']) === array_fill(0, count($pools[$pool]), '0');
	}, ARRAY_FILTER_USE_BOTH);
	return array(array_diff_key($pools, $left), $left);
}

// What a run of $job covers now: array(what zfs listed, null when it had nothing to list; zfsmScheduleCovered's two; the pools it leaves out).
function zfsmUnchangedCovered($job, $jobs, $cfg, $now, $wait) {
	list($left, $maybe, $only) = zfsmUnchangedStill($job, $jobs, $cfg, $now);
	if ($only === null) return array(null, array(), '', $left);
	$listed = zfsmScheduleCoverRead($cfg, $wait, $only);
	list($pools, $unread) = zfsmScheduleCovered($listed, $job, $jobs);
	// With a problem to tell, a run leaves out nothing it listed.
	list($pools, $same) = zfsmUnchangedSplit($pools, $unread === '' && zfsmScheduleSnapshotSelf($job, $listed) === '' ? $maybe : array());
	return array($listed, $pools, $unread, $left + $same);
}

// The result of a run that leaves out all it covers ($left), as zfsmScheduleSnapshotsTaken's; null for any other.
function zfsmUnchangedAll($job, $jobs, $cfg, $pools, $unread, $left) {
	if (!$left || $pools || $unread !== '') return null;
	zfsmUnchangedKeep($job['id'], $jobs, $cfg, $left);
	return array('Scheduled snapshots'.($job['dataset'] === '' ? '' : ' of '.$job['dataset']).' not taken: no dataset it covers changed since its last ones', null, null, true);
}

// What a run that took snapshots says of the pools it left out ($left); '' for none.
function zfsmUnchangedSaid($left) {
	return $left ? '. Left out, as no dataset it covers there changed since its last ones '.zfsmScheduleNamesSaid(array_keys($left)) : '';
}

// Logs a run that left out all it covers, and has $notify tell it.
function zfsmUnchangedTell($job, $text, $notify) {
	zfsmLog('Schedule '.$job['id'].': '.$text, LOG_NOTICE);
	$notify('ZFS Snapshot', zfsmNotifyText($text.'.'), 'unchanged');
	return 0;
}
