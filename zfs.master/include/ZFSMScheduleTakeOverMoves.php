<?php
// Take Over's moves of the copies Syncoid made here (include/ZFSMScheduleTakeOver.php) to where the scheduled copies of their sources go.

// A copy and those below it: whether each is mounted and where, what it wrote since its newest snapshot, whose key it uses, and whether it is Read Only.
define('ZFSM_TAKE_OVER_STATE', array('list', '-H', '-p', '-o', 'name,type,written,encryption,encryptionroot,mounted,mountpoint,readonly', '-t', 'filesystem,volume', '-r'));

// zfsmTakeOverMove's answer before it changes anything.
define('ZFSM_TAKE_OVER_UNDONE', array('why' => '', 'settled' => false, 'unmounted' => array(), 'set' => array(), 'rolled' => array(), 'moved' => false));

// $copies (copy => source; zfsmTakeOverSeen's: $seen of copies, $sources of sources, apart as a host may name one as here) on $on, of $datasets listed as $rows, by where $jobs put
// copies, but $held (=> why): array(each that moves => array(its source, where, Copy Under, sources below it scheduled copies add to, its newest snapshots, zfsmTakeOverChanged's, whether one there already is mounted or not Read Only), each that stays => why, or array(its source) when no scheduled copies of that go anywhere, each taken along => why its source's scheduled copies there go elsewhere or can't add to it, or '').
function zfsmTakeOverMovesPlan($copies, $seen, $sources, $rows, $datasets, $jobs, $cfg, $on = array('server' => ''), $held = array()) {
	$tops = array_filter($copies, function($source) use ($datasets) { return in_array($source, $datasets, true); });
	$name = zfsmNewSnapshotName($cfg, time());
	$moves = $stays = $below = array();
	foreach ($tops as $copy => $source) {
		$place = zfsmTakeOverMovePlace($source, $rows[$source], $jobs, $name, $on['server']);
		if (zfsmTakeOverCopyAbove($copy, $tops) !== null) {
			$below[$copy] = $place;
			continue;
		}
		$as = array(array(), array(), false);
		$why = $held[$copy] ?? (is_string($place) ? $place : ($place === null ? zfsmTakeOverUnset($copy, $source, $jobs, $on) : zfsmTakeOverMoveWhy($copy, $source, $place, $copies, $seen, $sources, $jobs, $cfg, $on, $as)));
		if ($why === '') $moves[$copy] = array_merge(array($source, $place[0], $place[1], array()), $as);
		else $stays[$copy] = $why;
	}
	list($moves, $stays) = zfsmTakeOverNewest($moves, $stays, $seen, $sources);
	$plan = zfsmTakeOverBelow($moves, $stays, $below, $tops, $seen, $sources);
	// Planned again with those held, as a copy one of them took the place of may move after all.
	$blocked = zfsmTakeOverBlocked($plan[0], $datasets, $jobs, $cfg, $on);
	return $blocked ? zfsmTakeOverMovesPlan($copies, $seen, $sources, $rows, $datasets, $jobs, $cfg, $on, $held + $blocked) : $plan;
}

// The newest snapshot's guid (zfsmTakeOverSeen's) of $copy and each of $copies below it, by name.
function zfsmTakeOverNewestOf($copy, $copies, $seen) {
	$newest = array();
	foreach (array_keys($copies) as $one) if (zfsmUnderAny($one, array($copy))) $newest[$one] = $seen[$one]['newest'];
	return $newest;
}

// Where the scheduled copies of $source, listed as $row, go on $server ('' here) once taken over: the copies job it follows, whose run then takes
// it with a snapshot named $name (zfsmScheduleTakes), or a repeat of its own sends there. Null when none go anywhere yet; why a copy of it there can't move when they go to another server.
function zfsmTakeOverMovePlace($source, $row, $jobs, $name, $server = '') {
	$job = zfsmScheduleFollowed($source, $jobs, 'zfsmScheduleCopiesUnder');
	$own = function($other) use ($job, $source) { return zfsmScheduleCopiesOwnRepeat($job, $other, $source); };
	$takes = $job !== null && (zfsmScheduleTakes($job, $jobs, $source, zfsmTakeOverRow($row), $name) || array_filter($jobs, $own));
	if (!$takes || !zfsmScheduleRepeats($job['every'])) return null;
	if ($job['server'] !== $server) return 'the scheduled copies of '.$source.' go to '.($job['server'] === '' ? 'this server' : 'server '.$job['server']).', and a copy can\'t move to another server';
	return array(zfsmScheduleCopiesDest($job, $source), $job['dest']);
}

// Why $copy on $on, of $source whose scheduled copies go nowhere, stays: a repeat set in Replicate goes on into it, else array($source), as it waits for Replication.
function zfsmTakeOverUnset($copy, $source, $jobs, $on) {
	$into = zfsmScheduleCopiesInto('', $copy, $jobs, $on['server']);
	return $into === '' ? array($source) : 'a schedule sends copies into it ('.$into.')';
}

// Why the scheduled copies of $source can't go under $dest, its Copy Under on $on, as zfs rename needs it and Take Over makes only the levels
// below it: gone, a volume, or not read. '' when it is a filesystem.
function zfsmTakeOverUnderWhy($dest, $source, $on = array('server' => '')) {
	$under = substr($dest, 0, -1);
	$read = zfsmReplicaTargetZfs($on, array('list', '-H', '-o', 'name,type', $under));
	$type = ($read['code'] ?? 1) === 0 ? (explode("\t", (string)$read['output'])[1] ?? null) : null;
	if ($type === 'filesystem') return '';
	$where = "the scheduled copies of '".$source."' go under '".$under."'";
	if ($type !== null) return $where.', a '.$type.', which holds no datasets';
	if (zfsmDatasetMissingSaid($read['output'] ?? '')) return $where.', which does not exist: Cancel, set Copy Under in Replication again, then Take Over';
	return "whether '".$under."', where the scheduled copies of '".$source."' go, is there could not be read: ".zfsmKeepError($read, 'zfs list failed');
}

// Why $copy on $on, of $source, can't move to $target under Copy Under $dest ($place): it is in another pool, zfsmTakeOverUnderWhy's, zfsmTakeOverTargetWhy's,
// zfsmTakeOverNotOn's, zfsmTakeOverStateWhy's or zfsmScheduleCopiesScheduledWhy's reasons, or the rename needs Destructive Mode; '' when it can, with $as: its newest snapshots, zfsmTakeOverChanged's, and whether it is there already but mounted or not Read Only.
function zfsmTakeOverMoveWhy($copy, $source, $place, $copies, $seen, $sources, $jobs, $cfg, $on, &$as = array()) {
	list($target, $dest) = $place;
	$pool = explode('/', $target)[0];
	if ($pool !== explode('/', $copy)[0]) return $source.'\'s copies go into pool '.$pool.', and a copy can\'t move to another pool';
	// One already there stays where it is, and scheduled copies go into it, whatever holds it.
	$why = $target === $copy ? '' : zfsmTakeOverUnderWhy($dest, $source, $on);
	if ($why === '' && $target !== $copy) $why = zfsmTakeOverTargetWhy($copy, $source, $target, $copies, $on);
	if ($why !== '') return $why;
	$why = zfsmTakeOverNotOn($copy, $source, $seen, $sources);
	if ($why !== '') return $why;
	$state = zfsmTakeOverCopyState($copy, $on, $copy === $target ? $copies : null);
	$why = is_string($state) ? $state : zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $on);
	if ($why !== '') return $why;
	$as = array(zfsmTakeOverNewestOf($copy, $copies, $seen), zfsmTakeOverChanged($state, $seen), $copy === $target && zfsmTakeOverOpen($state));
	if ($copy === $target) return '';
	// To '': a repeat set in Replicate that sends into it stops it too, as nothing here makes that repeat follow it.
	$why = zfsmScheduleCopiesScheduledWhy($on, '', $copy, $jobs);
	// As zfsmRequireDestructiveMode holds a rename to it.
	if ($why !== '' || zfsmDestructiveMode($cfg)) return $why;
	return 'moving it renames it, and renames need Destructive Mode: Cancel, turn it on in Settings, ZFS Master NG, then Take Over';
}

// Of $moves (zfsmTakeOverMovesPlan's) on $on, each a dataset made to hold it above where it goes would stop a copy $jobs make there once $datasets are
// taken over (zfsmScheduleCopiesBlocked), or zfs would not rename it under the copies landing above it (zfsmTakeOverKeyWhy) => why. Its move checks again.
function zfsmTakeOverBlocked($moves, $datasets, $jobs, $cfg, $on = array('server' => '')) {
	list($landing, $landed, $blocked) = zfsmTakeOverLandings($moves, $on);
	foreach ($moves as $copy => list(, $target, $dest)) {
		if ($copy === $target || isset($blocked[$copy])) continue;
		$here = zfsmScheduleCopiesHere($dest, $target, $landing, $on);
		$why = $here === null ? 'whether it can move could not be read: the datasets above '.$target.' could not be read' : zfsmScheduleCopiesBlocked($dest, $target, $here, $jobs, $cfg, $datasets, $on);
		// Named as once moved: one that is its own encryption root uses its own key there.
		if ($why === '') $why = zfsmTakeOverKeyWhy($target, $target, $landed[$target], $landed, $on);
		if ($why !== '') $blocked[$copy] = $why;
	}
	return $blocked;
}

// Where each of $moves' copies on $on and each below it lands => it, as named now; => the key it uses there (zfsmTakeOverCopyState's, as zfs rename
// keeps it); each whose state can't be read => why. array($landing, $landed, $unread).
function zfsmTakeOverLandings($moves, $on = array('server' => '')) {
	$landing = $landed = $unread = array();
	foreach ($moves as $copy => $move) {
		$state = zfsmTakeOverCopyState($copy, $on);
		if (is_string($state)) $unread[$copy] = $state;
		foreach (array_keys($move[4]) as $one) {
			$at = $move[1].substr($one, strlen($copy));
			$landing[$at] = $one;
			if (is_array($state) && isset($state[$one])) $landed[$at] = zfsmTakeOverRenamed($state[$one]['root'], $moves);
		}
	}
	return array($landing, $landed, $unread);
}

// The name $name has once each of $moves (zfsmTakeOverMovesPlan's) is renamed.
function zfsmTakeOverRenamed($name, $moves) {
	foreach ($moves as $copy => $move) if (zfsmUnderAny($name, array($copy))) return $move[1].substr($name, strlen($copy));
	return $name;
}

// Why $copy, of $source, can't move to $target, another name on $on: it is below $copy, a dataset is there (or that can't be read), or
// zfsmTakeOverInside's reason; '' when none.
function zfsmTakeOverTargetWhy($copy, $source, $target, $copies, $on = array('server' => '')) {
	if (zfsmUnderAny($target, array($copy))) return $target.' would be below it, and zfs can\'t move a dataset below itself';
	$free = zfsmReplicaTargetMissing($on, $target)[0];
	if ($free !== true) return $free === null ? 'whether it can move could not be read: '.$target.' could not be read' : $target.' already exists';
	return zfsmTakeOverInside($target, $source, $copies);
}

// Why $target, for a copy of $source, can't be inside another of $copies: zfs recv -F of that one's send -R replaces or destroys what is not
// a copy of the same dataset below its source; '' when none is.
function zfsmTakeOverInside($target, $source, $copies) {
	foreach ($copies as $other => $of) {
		if (strpos($target, $other.'/') === 0 && $of.substr($target, strlen($other)) !== $source) return $target.' would be inside '.$other.', a copy Syncoid made of '.$of;
	}
	return '';
}

// Why a scheduled copy of $source could not add to its copy $copy (zfsmTakeOverSeen's: $seen of the copy, $sources of the source): the copy's newest
// snapshot is on $source neither as a snapshot nor as a bookmark, and the one to roll it back to when one older is; '' when it is.
function zfsmTakeOverNotOn($copy, $source, $seen, $sources) {
	$bases = $sources[$source]['bases'];
	if (isset($bases[$seen[$copy]['newest']])) return '';
	$why = 'its newest snapshot, '.$seen[$copy]['snapshot'].', is not on '.$source.', so a scheduled copy could not add to it';
	$back = zfsmTakeOverNewestIn($seen[$copy], $bases);
	return $back === null ? $why : $why.': Cancel, roll it back to '.$back.', its newest snapshot that is on '.$source.' too, then Take Over';
}

// Why $copy on $on, of $source, can't move to $target, by $state (zfsmTakeOverCopyState): one below it is no copy Syncoid made of the same dataset below $source, it or one
// below is mounted where zfs won't unmount it or a host's user without sudo can't, or zfs won't rename it from the key it uses (zfsmTakeOverKeyAbove).
function zfsmTakeOverStateWhy($copy, $source, $target, $state, $copies, $on = array('server' => '')) {
	foreach ($state as $name => $row) {
		$of = $source.substr($name, strlen($copy));
		if (($copies[$name] ?? '') !== $of) return $name.' is below it but is no copy Syncoid made of '.$of.': move it out first';
	}
	foreach ($state as $name => $row) {
		// zfs unmount refuses a legacy mountpoint (use umount), in 2.0 and since.
		if ($row['mounted'] && $row['legacy']) return ($name === $copy ? 'it' : $name.' below it').' is mounted at a legacy mountpoint, which zfs won\'t unmount: unmount it with umount first';
		// Syncoid leaves its copies mounted, and zfs allow's mount does not let a user unmount what root mounted (live, OpenZFS 2.4.4).
		if ($row['mounted'] && ($on['run'] ?? '') === 'allow') {
			return zfsmTakeOverWho($name, $copy).' is mounted, and '.$on['remote']['user'].' can\'t unmount it without root: Cancel, run zfs unmount '.zfsmReplicaHostTyped($name).' there as root, then Take Over';
		}
	}
	return zfsmTakeOverKeyWhy($copy, $target, $state[$copy]['root'], array(), $on);
}

// Why zfs would not rename $copy on $on, using $root's key (- for none), to $target: not below $root, or zfsmTakeOverKeyAbove's reason; '' when it would.
function zfsmTakeOverKeyWhy($copy, $target, $root, $landed = array(), $on = array('server' => '')) {
	if ($root === '-' || $root === $copy) return '';
	return zfsmUnderAny($target, array($root)) ? zfsmTakeOverKeyAbove($target, $root, $landed, $on) : "it uses the key of '".$root."', and '".$target."' is not below '".$root."'";
}

// Why zfs would not rename a copy on $on using $root's key, not its own, to $target below $root: the nearest dataset above $target, or copy landing there
// ($landed: where each lands => its key then), uses another key or none, as zfs moves such a copy only under its own key (dsl_dir_rename_crypt_check).
function zfsmTakeOverKeyAbove($target, $root, $landed = array(), $on = array('server' => '')) {
	$above = $target;
	while (($cut = strrpos($above, '/')) !== false) {
		$above = substr($above, 0, $cut);
		if ($above === $root) return '';
		if (isset($landed[$above])) return zfsmTakeOverKeySame($root, $above, $landed[$above]);
		$missing = zfsmReplicaTargetMissing($on, $above)[0];
		if ($missing === null) return "whether it can move could not be read: '".$above."' could not be read";
		if ($missing) continue;
		$read = zfsmReplicaTargetZfs($on, array('get', '-H', '-p', '-o', 'value', 'encryptionroot', $above));
		$why = zfsmListUnread($read, function($line) { return $line === '-' || zfsmValidDatasetName($line); });
		// Only the line's end: a name can end in a space.
		$key = rtrim($read['output'] ?? '', "\n");
		if ($why !== '' || $key === '') return "whether it can move could not be read: the key of '".$above."' could not be read".($why !== '' ? ': '.$why : '');
		return zfsmTakeOverKeySame($root, $above, $key);
	}
	return '';
}

// Why a copy using $root's key can't go below $above, which uses $key's (- for none); '' when they are the same.
function zfsmTakeOverKeySame($root, $above, $key) {
	return $key === $root ? '' : "it uses the key of '".$root."', and '".$above."', above where it would go, uses ".($key === '-' ? 'no key' : "the key of '".$key."'");
}

// $copy on $on and those below it, by name (ZFSM_TAKE_OVER_STATE): type, written, whose key it uses (- for none), whether it was received decrypted
// (a key above $copy), whether it is mounted, whether at a legacy mountpoint, and whether Read Only; else why not read. $theirs: Syncoid's by name, for a copy that is where it goes already.
function zfsmTakeOverCopyState($copy, $on = array('server' => ''), $theirs = null) {
	$listed = zfsmReplicaTargetZfs($on, array_merge(ZFSM_TAKE_OVER_STATE, array($copy)), ZFSM_REPLICA_LIST_BYTES);
	$why = zfsmListUnread($listed, 'zfsmTakeOverStateLine');
	if ($why !== '') return 'whether it can move could not be read: '.$why;
	$state = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($name, $type, $written, $crypt, $root, $mounted, $mountpoint, $readonly) = explode("\t", $line);
		// A copy that isn't renamed changes none below it that is Read Only and unmounted, as a schedule's own copy is.
		if ($theirs !== null && !isset($theirs[$name]) && $mounted !== 'yes' && $readonly === 'on') continue;
		$state[$name] = array('type' => $type, 'written' => (int)$written, 'root' => $root, 'decrypted' => $crypt !== 'off' && !zfsmUnderAny($root, array($copy)),
			'mounted' => $mounted === 'yes', 'legacy' => $mountpoint === 'legacy', 'readonly' => $readonly === 'on');
	}
	return $state;
}

// Whether any of $state (zfsmTakeOverCopyState's) is mounted or not Read Only.
function zfsmTakeOverOpen($state) {
	return array_filter($state, function($row) { return $row['mounted'] || !$row['readonly']; }) !== array();
}

// Whether $line is one of ZFSM_TAKE_OVER_STATE's.
function zfsmTakeOverStateLine($line) {
	return preg_match("/^([^\t]+)\t(?:filesystem|volume)\t[0-9]+\t[^\t]+\t([^\t]+)\t(?:yes|no|-)\t[^\t]+\t(?:on|off)$/D", $line, $name) === 1 && zfsmValidDatasetName($name[1]) && ($name[2] === '-' || zfsmValidDatasetName($name[2]));
}

// Of $moves (zfsmTakeOverMovesPlan's), the newest of each source's moves: its newest snapshot ($seen) is the latest on the source ($sources), the
// first by name of those as new; each other stays, in $stays, saying so. array($moves, $stays).
function zfsmTakeOverNewest($moves, $stays, $seen, $sources) {
	ksort($moves, SORT_STRING);
	$first = array();
	foreach ($moves as $copy => list($source)) {
		$at = $sources[$source]['bases'][$seen[$copy]['newest']];
		if (!isset($first[$source]) || $at > $first[$source][1]) $first[$source] = array($copy, $at);
	}
	foreach ($moves as $copy => list($source)) {
		if ($first[$source][0] === $copy) continue;
		$as = $sources[$source]['bases'][$seen[$copy]['newest']] === $first[$source][1];
		$stays[$copy] = $first[$source][0].', a '.($as ? 'copy of '.$source.' as new' : 'newer copy of '.$source).', moves instead';
		unset($moves[$copy]);
	}
	return array($moves, $stays);
}

// Each of $below (copies in $tops below another => zfsmTakeOverMovePlace's) goes along where the one above it moves, there in place of a copy due to move
// there, else stays with it; one its source's scheduled copies won't add to says why, staying where that one is there already. array($moves, $stays, each below one that moves => why or '').
function zfsmTakeOverBelow($moves, $stays, $below, $tops, $seen, $sources) {
	ksort($below, SORT_STRING);
	// The outermost: zfsmTakeOverCopiesRead sorts the copies by name.
	$top = function($copy) use ($tops) { return zfsmTakeOverCopyAbove($copy, $tops); };
	list($moves, $stays) = zfsmTakeOverDisplaced($moves, $stays, array_keys($below), $top);
	$along = array();
	foreach ($below as $copy => $place) {
		$at = $top($copy);
		if (!isset($moves[$at])) {
			$stays[$copy] = $place === null && is_array($stays[$at]) ? array($tops[$copy]) : 'below '.$at.', which stays';
			continue;
		}
		$landing = $moves[$at][1].substr($copy, strlen($at));
		$why = !is_array($place) ? '' : ($place[0] !== $landing ? 'the scheduled copies of '.$tops[$copy].' go to '.$place[0] : zfsmTakeOverNotOn($copy, $tops[$copy], $seen, $sources));
		if ($why === '') {
			if (is_array($place)) $moves[$at][3][] = $tops[$copy];
			continue;
		}
		// Below a copy there already, it stays where it is too.
		if ($moves[$at][1] === $at) $stays[$copy] = $why;
		else $along[$copy] = $why;
	}
	// The owner confirms each rename (zfsmTakeOverPreview): each other one below a copy that moves is said too.
	foreach ($moves as $at => $move) if ($at !== $move[1]) $along += array_fill_keys(array_diff(array_keys($move[4]), array($at)), '');
	ksort($stays, SORT_STRING);
	return array($moves, $stays, $along);
}

// Of $moves, each due where one of $below lands as it goes along with the copy above it ($top's) stays, saying so. array($moves, $stays).
// Shallowest landing first: one lands below its top's target, so whether that top gives way is settled before it takes any place.
function zfsmTakeOverDisplaced($moves, $stays, $below, $top) {
	$landings = array();
	foreach ($below as $copy) if (isset($moves[$top($copy)])) $landings[$copy] = $moves[$top($copy)][1].substr($copy, strlen($top($copy)));
	uasort($landings, function($a, $b) { return substr_count($a, '/') - substr_count($b, '/'); });
	foreach ($landings as $copy => $landing) {
		if (!isset($moves[$top($copy)])) continue;
		foreach ($moves as $other => $move) {
			if ($other !== $top($copy) && $move[1] === $landing) $stays[$other] = $copy.', below '.$top($copy).', moves there with it';
		}
		$moves = array_diff_key($moves, $stays);
	}
	return array($moves, $stays);
}

// Checks $copy on $on and each below it are as the review saw them ($move, zfsmTakeOverMovesPlan's), makes them as copies made here are (zfsmTakeOverSettle), then renames $copy under Copy Under
// if not there, by $jobs (null: not read), $taken as marked. array('why' => '' or why not, 'settled', 'unmounted', 'set' => zfsmTakeOverSettle's, 'rolled' => zfsmTakeOverRollBack's, 'moved' => renamed, why then what failed).
function zfsmTakeOverMove($copy, $move, $jobs, $taken, $cfg, $on) {
	list($source, $target, $dest, $along, $newest, $changed) = $move;
	$done = ZFSM_TAKE_OVER_UNDONE;
	if ($jobs === null) return array('why' => zfsmScheduleUnreadable()) + $done;
	$bases = array();
	foreach (array_merge(array($source), $along) as $of) $bases[$copy.substr($of, strlen($source))] = $of;
	// Checked before any setting too, on the state they use: one made since is left as it is.
	$state = zfsmTakeOverRead(function() use ($copy, $move, $bases, $on) { return zfsmTakeOverReady($copy, $move, $bases, $on); });
	if (is_string($state)) return array('why' => $state) + $done;
	$done = zfsmTakeOverSettle($state, $on) + $done;
	if ($done['why'] !== '') return $done;
	// One there already too: a write, or one unmount flushed, may have come before Read Only. Nothing writes now: each rolled back after drops what the review showed.
	$still = zfsmTakeOverRead(function() use ($copy, $target, $newest, $bases, $changed, $on) { return zfsmTakeOverStill($copy, $newest, $bases, zfsmTakeOverWrote($changed), $on, $copy === $target); });
	$done = (is_string($still) ? array('why' => $still) : zfsmTakeOverRollBack($copy, $source, $changed, $cfg, $on)) + $done;
	if ($done['why'] !== '' || $copy === $target) return $done;
	$done['why'] = zfsmScheduleCopiesRename($dest, $copy, $target, $jobs, $cfg, $taken, $on);
	// zfs can fail after the rename itself, as on a mount: it moved, and why says what failed.
	$done['moved'] = $done['why'] === '' || zfsmTakeOverRead(function() use ($copy, $target, $on) { return zfsmRenameLanded($copy, $target, zfsmScheduleCopiesMissing($on)); }) === true;
	return $done;
}

// Moves each of $moving (zfsmTakeOverPreview's for one server) on $on ($taken, those it marks), a parent's target first, as one may go into another: array(those
// moved, "'<copy>' to '<where>'" and the server's words, each not, or moved with an error => zfsmTakeOverFailed's).
function zfsmTakeOverMoves($moving, $taken, $cfg, $on = array('server' => '')) {
	$read = $moving ? zfsmScheduleRead() : null;
	uasort($moving, function($a, $b) { return strcmp($a[1], $b[1]); });
	$moved = $failed = array();
	foreach ($moving as $copy => $move) {
		list($source, $target) = $move;
		$done = zfsmTakeOverMove($copy, $move, $read['valid'] ?? null, $taken, $cfg, $on);
		if ($done['moved']) {
			// Quoted as zfs quotes a name: diagnostics keep it whole, gone from the inventory as the old one is.
			$moved[] = "'".$copy."' to '".$target."'".zfsmReplicaTargetOn($on);
			zfsmLog("Moved '".$copy."' to '".$target."'".zfsmReplicaTargetOn($on).", a copy of '".$source."' that Syncoid made", LOG_NOTICE);
		}
		if ($done['why'] !== '') $failed[$copy] = zfsmTakeOverFailed($copy, $move, $done);
	}
	return array($moved, $failed);
}

// zfsmTakeOverMoves' entry for $copy, whose $move (zfsmTakeOverMovesPlan's) zfsmTakeOverMove left as $done says: array(sources whose first scheduled
// copy may send everything, what went wrong, what it changed where it stayed).
function zfsmTakeOverFailed($copy, $move, $done) {
	list($source, $target, , $along) = $move;
	if ($done['moved']) return array(array(), ' moved with an error: '.$done['why'], '');
	if ($copy === $target) return zfsmTakeOverThereNot($done);
	return array(array_merge(array($source), $along), ' did not move: '.$done['why'], zfsmTakeOverLeft($done));
}

// zfsmTakeOverMoves' entry for a copy there already that zfsmTakeOverMove left ($done): no source sends everything, as the scheduled copies go there.
function zfsmTakeOverThereNot($done) {
	if ($done['settled']) return array(array(), ', where the scheduled copies go already, is unmounted and Read Only, but '.$done['why'], zfsmTakeOverRolledSaid($done));
	return array(array(), ', where the scheduled copies go already, was not set as copies made here are: '.$done['why'], zfsmTakeOverLeft($done));
}

// What zfsmTakeOverMove changed ($done) on a copy that stays: all of it unmounted and Read Only, with those it rolled back, else those it unmounted and those it set.
function zfsmTakeOverLeft($done) {
	if ($done['settled']) return '. It is unmounted and Read Only where it was'.zfsmTakeOverRolledSaid($done);
	return ($done['unmounted'] ? '. Unmounted already: '.zfsmKeepFirst(zfsmTakeOverQuoted($done['unmounted']), ', ') : '').($done['set'] ? '. Set Read Only already: '.zfsmKeepFirst(zfsmTakeOverQuoted($done['set']), ', ') : '');
}

// $names, each quoted as zfs quotes one: diagnostics keep a quoted name whole, whatever words it holds (zfsmDiagAnonPath).
function zfsmTakeOverQuoted($names) {
	return array_map(function($name) { return "'".$name."'"; }, $names);
}

// Each of $failed (server => zfsmTakeOverMoves'), its name quoted as zfs quotes one (diagnostics end a name there) with its server's words: what went
// wrong, and what it changed where it is.
function zfsmTakeOverDidNot($failed) {
	$each = array();
	foreach ($failed as $server => $copies) foreach ($copies as $copy => list(, $said, $left)) $each[] = "'".$copy."'".zfsmReplicaTargetOn(array('server' => (string)$server)).$said.$left;
	return implode('; ', $each);
}

// What Take Over of $zdataset says of $failed (zfsmTakeOverMovesAll's), '' when none: zfsmTakeOverDidNot, the sources whose first scheduled copy
// may send everything, and each of $moved.
function zfsmTakeOverUnmoved($zdataset, $moved, $failed) {
	if (!$failed) return '';
	$sources = array();
	foreach ($failed as $copies) foreach ($copies as list($of)) $sources = array_merge($sources, $of);
	$full = $sources ? '. The first scheduled copy of '.implode(', and of ', zfsmTakeOverQuoted($sources)).(count($sources) > 1 ? ',' : '').' may send everything' : '';
	// '; ': no dataset's name holds it, so diagnostics end the name before it there.
	return $zdataset.' taken over'.($moved ? '; moved '.implode(', ', $moved) : '').', but '.zfsmTakeOverDidNot($failed).$full;
}
