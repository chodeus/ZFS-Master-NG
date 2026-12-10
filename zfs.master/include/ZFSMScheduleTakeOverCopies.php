<?php
// Take Over's side of the copies Syncoid made on this server (include/ZFSMScheduleTakeOver.php): which dataset each is a copy of.

// The datasets a Sanoid or Syncoid snapshot's name pairs: each, its snapshots and bookmarks and those directly below it (-d 1). Sanoid names each
// run's alike on every dataset, so this reads most of a server's snapshots: longer than a count's wait (ZFSM_SCHEDULE_COUNT_WAIT).
define('ZFSM_TAKE_OVER_GUIDS', array('list', '-H', '-p', '-o', 'name,guid,createtxg,creation,readonly', '-t', 'filesystem,volume,snapshot,bookmark', '-d', '1'));
define('ZFSM_TAKE_OVER_GUIDS_WAIT', 60);

// Of those in $judged with a Sanoid or Syncoid snapshot (zfsmScheduleTheirs, with $own) another shares, and those others: array(each copy => its
// source, each of two unclear which is the copy => the other, '', zfsmTakeOverSeen's), or array(null, null, why not read, array()).
function zfsmTakeOverCopiesRead($judged, $own, $wait, $read = 'zfsmReadWithin') {
	$names = $read($wait, 'zfs', ZFSM_SCHEDULE_SNAPSHOTS);
	$why = zfsmTakeOverUnread($names, 'zfsmValidSnapshotName');
	if ($why !== '') return array(null, null, $why, array());
	$paired = zfsmTakeOverPaired(zfsmLines($names['output']), $judged, $own);
	if (!$paired) return array(array(), array(), '', array());
	$listed = $read(ZFSM_TAKE_OVER_GUIDS_WAIT, 'zfs', array_merge(ZFSM_TAKE_OVER_GUIDS, $paired));
	$why = zfsmTakeOverUnread($listed, 'zfsmTakeOverGuidLine');
	if ($why !== '') return array(null, null, $why, array());
	$seen = zfsmTakeOverSeen(zfsmLines($listed['output']));
	return array_merge(zfsmTakeOverCopyOf($seen), array('', $seen));
}

// Why read $result failed: its first line $valid refuses, as zfs goes on past what it can't list and may exit 0 (cmd/zfs/zfs_iter.c),
// else its exit code; '' when it read all.
function zfsmTakeOverUnread($result, $valid) {
	foreach (zfsmLines($result['output'] ?? '') as $line) if (!$valid($line)) return $line;
	return ($result['code'] ?? 1) === 0 ? '' : zfsmCommandError(array('code' => $result['code'] ?? 1), 'zfs list failed');
}

// By name, each of $judged with a Sanoid or Syncoid snapshot (zfsmScheduleTheirs) that another dataset in snapshot names $lines shares, and
// each that shares it: a copy holds its source's.
function zfsmTakeOverPaired($lines, $judged, $own) {
	$by = $named = array();
	foreach ($lines as $line) {
		list($zdataset, $name) = explode('@', $line, 2);
		if (!zfsmScheduleTheirs($line, $zdataset, $own)) continue;
		$by[$name][$zdataset] = true;
		$named[$zdataset][] = $name;
	}
	$paired = array();
	foreach ($judged as $zdataset) {
		foreach ($named[$zdataset] ?? array() as $name) if (count($by[$name]) > 1) $paired += $by[$name];
	}
	$paired = array_keys($paired);
	sort($paired, SORT_STRING);
	return $paired;
}

// Whether $line is one of ZFSM_TAKE_OVER_GUIDS's: a dataset, snapshot or bookmark, its guid, createtxg and creation, and readonly (- for a snapshot or bookmark).
function zfsmTakeOverGuidLine($line) {
	return preg_match("/^([^\t]+)\t[0-9]+\t[0-9]+\t[0-9]+\t(?:on|off|-)$/D", $line, $name) === 1 && (zfsmValidDatasetName($name[1]) || zfsmValidSnapshotName($name[1]) || zfsmValidBookmarkName($name[1]));
}

// From $seen (zfsmTakeOverSeen's): array(each copy => its source, the one made first of several; each of two that share a snapshot,
// unclear which is the copy (zfsmTakeOverWhich) => one such other, unless it is a copy of a third).
function zfsmTakeOverCopyOf($seen) {
	$copies = $unclear = array();
	foreach ($seen as $a => $one) foreach ($seen as $b => $other) {
		if (strcmp($a, $b) >= 0 || !array_intersect_key($one['guids'], $other['guids'])) continue;
		$copy = zfsmTakeOverWhich(array($a => $one, $b => $other));
		if ($copy === null) {
			$unclear[$a] = $b;
			$unclear[$b] = $a;
			continue;
		}
		$source = $copy === $a ? $b : $a;
		if (!isset($copies[$copy]) || $seen[$source]['made'] < $seen[$copies[$copy]]['made']) $copies[$copy] = $source;
	}
	$unclear = array_diff_key($unclear, $copies);
	ksort($copies, SORT_STRING);
	ksort($unclear, SORT_STRING);
	return array($copies, $unclear);
}

// ZFSM_TAKE_OVER_GUIDS's $lines by dataset with snapshots or bookmarks: when it was made, whether it is Read Only, its snapshots' guids, those of
// its snapshots and bookmarks (each => its createtxg), which a scheduled copy can add from (zfsmReplicaPlanBase), its newest snapshot's guid and short name (null: none).
function zfsmTakeOverSeen($lines) {
	$made = $readonly = $guids = $bases = $newest = array();
	foreach ($lines as $line) {
		list($name, $guid, $txg, $creation, $ro) = explode("\t", $line);
		$at = strcspn($name, '@#');
		if ($at === strlen($name)) {
			$made[$name] = (int)$creation;
			$readonly[$name] = $ro === 'on';
			continue;
		}
		$of = substr($name, 0, $at);
		// guids are 64-bit, past PHP's integers: never cast to int.
		$bases[$of][$guid] = (int)$txg;
		if ($name[$at] === '#') continue;
		$guids[$of][$guid] = true;
		if (!isset($newest[$of]) || (int)$txg > $newest[$of][1]) $newest[$of] = array($guid, (int)$txg, substr($name, strlen($of) + 1));
	}
	$seen = array();
	foreach ($bases as $zdataset => $kept) {
		$last = $newest[$zdataset] ?? array(null, 0, null);
		$seen[$zdataset] = array('made' => $made[$zdataset] ?? 0, 'readonly' => $readonly[$zdataset] ?? false, 'guids' => $guids[$zdataset] ?? array(), 'bases' => $kept, 'newest' => $last[0], 'snapshot' => $last[2]);
	}
	return $seen;
}

// Which of the two in $pair (zfsmTakeOverSeen's) is the other's copy: the Read Only one when only one is; else the one made later, when the
// newest snapshots agree (its newest is on the other, as a snapshot or bookmark, not the other way round) or are each other's; null when unclear.
function zfsmTakeOverWhich($pair) {
	list($a, $b) = array_keys($pair);
	if ($pair[$a]['readonly'] !== $pair[$b]['readonly']) return $pair[$a]['readonly'] ? $a : $b;
	$later = $pair[$a]['made'] === $pair[$b]['made'] ? null : ($pair[$a]['made'] > $pair[$b]['made'] ? $a : $b);
	$on = array(isset($pair[$b]['bases'][$pair[$a]['newest']]), isset($pair[$a]['bases'][$pair[$b]['newest']]));
	$newest = $on[0] === $on[1] ? ($on[0] ? $later : null) : ($on[0] ? $a : $b);
	return $newest === $later ? $later : null;
}
