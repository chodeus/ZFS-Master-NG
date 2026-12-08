<?php
// Take Over's side of the copies Syncoid made on this server (include/ZFSMScheduleTakeOver.php): which dataset each is a copy of.

// The datasets that share the name of a Syncoid snapshot: each, its snapshots and those directly below it (-d 1).
define('ZFSM_TAKE_OVER_GUIDS', array('list', '-H', '-p', '-o', 'name,guid,createtxg,creation', '-t', 'filesystem,volume,snapshot', '-d', '1'));

// Each copy Syncoid made on this server, by name, with the dataset it is a copy of (zfsmTakeOverCopyOf): array(them, ''), or array(null,
// why they could not be read). Each snapshot's name first, fast with thousands; then only those a Syncoid snapshot's name pairs.
function zfsmTakeOverCopiesRead($wait, $read = 'zfsmReadWithin') {
	$names = $read($wait, 'zfs', ZFSM_SCHEDULE_SNAPSHOTS);
	$why = zfsmTakeOverUnread($names, 'zfsmValidSnapshotName');
	if ($why !== '') return array(null, $why);
	$paired = zfsmTakeOverPaired(zfsmLines($names['output']));
	if (!$paired) return array(array(), '');
	$listed = $read($wait, 'zfs', array_merge(ZFSM_TAKE_OVER_GUIDS, $paired));
	$why = zfsmTakeOverUnread($listed, 'zfsmTakeOverGuidLine');
	return $why !== '' ? array(null, $why) : array(zfsmTakeOverCopyOf(zfsmLines($listed['output'])), '');
}

// Why read $result failed: its first line $valid refuses, as zfs goes on past what it can't list and may exit 0 (cmd/zfs/zfs_iter.c),
// else its exit code; '' when it read all.
function zfsmTakeOverUnread($result, $valid) {
	foreach (zfsmLines($result['output'] ?? '') as $line) if (!$valid($line)) return $line;
	return ($result['code'] ?? 1) === 0 ? '' : zfsmCommandError(array('code' => $result['code'] ?? 1), 'zfs list failed');
}

// The datasets, by name, in snapshot names $lines that share a Syncoid snapshot's name with another: a copy holds its source's.
function zfsmTakeOverPaired($lines) {
	$by = array();
	foreach ($lines as $line) {
		list($zdataset, $name) = explode('@', $line, 2);
		if (strpos($name, 'syncoid_') === 0) $by[$name][$zdataset] = true;
	}
	$paired = array();
	foreach ($by as $datasets) if (count($datasets) > 1) $paired += $datasets;
	$paired = array_keys($paired);
	sort($paired, SORT_STRING);
	return $paired;
}

// Whether $line is one of ZFSM_TAKE_OVER_GUIDS's: a dataset or snapshot, then its guid, createtxg and creation.
function zfsmTakeOverGuidLine($line) {
	return preg_match("/^([^\t]+)\t[0-9]+\t[0-9]+\t[0-9]+$/D", $line, $name) === 1 && (zfsmValidDatasetName($name[1]) || zfsmValidSnapshotName($name[1]));
}

// From ZFSM_TAKE_OVER_GUIDS's $lines, each copy with its source: a dataset whose newest snapshot is one of the source's, unless the
// source's newest is one of its own too and the source was made later; of several sources, the one made first.
function zfsmTakeOverCopyOf($lines) {
	$made = $guids = $newest = array();
	foreach ($lines as $line) {
		list($name, $guid, $txg, $creation) = explode("\t", $line);
		$of = strstr($name, '@', true);
		if ($of === false) {
			$made[$name] = (int)$creation;
			continue;
		}
		// guids are 64-bit, past PHP's integers: never cast to int.
		$guids[$of][$guid] = true;
		if (!isset($newest[$of]) || (int)$txg > $newest[$of][1]) $newest[$of] = array($guid, (int)$txg);
	}
	$copies = array();
	foreach ($newest as $copy => $last) {
		$sources = array_filter(array_keys($guids), function($zdataset) use ($copy, $last, $guids, $newest, $made) {
			if (!isset($guids[$zdataset][$last[0]])) return false;
			return !isset($guids[$copy][$newest[$zdataset][0]]) || ($made[$zdataset] ?? 0) < ($made[$copy] ?? 0);
		});
		usort($sources, function($a, $b) use ($made) { return (($made[$a] ?? 0) <=> ($made[$b] ?? 0)) ?: strcmp($a, $b); });
		if ($sources) $copies[$copy] = $sources[0];
	}
	return $copies;
}
