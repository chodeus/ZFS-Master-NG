<?php
// A clone's first copy (a preview kept with Keep as Dataset, or a Clone): the changes since the snapshot it was made from, received as a clone of
// that snapshot's copy. A step of zfsmReplicatePlan (ZFSMReplicaPlan.php).

// $plan, a new copy in full, as mode 'clone' when the origin of $zdataset has a copy there (zfsmReplicaCloneCopies) that holds that snapshot, and the key
// is right (zfsmReplicaCloneKey): 'base' the origin, 'origin' its copy. A string: what could not be read.
function zfsmReplicaPlanClone($plan, $target, $zdataset) {
	$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'origin', $zdataset));
	if (($read['code'] ?? 1) !== 0) return 'The origin of '.$zdataset.' could not be read: '.zfsmCommandError($read, 'zfs get failed');
	// Its name may end in a space.
	$origin = (string)$read['output'];
	if ($origin === '-') return $plan;
	// A trusted server's older checker takes no clone's stream.
	$can = $target['server'] === '' ? array('clone') : zfsmReplicaTargetCan($target);
	if (is_string($can)) return 'Whether the server takes a clone\'s copy could not be read: '.$can;
	if (!in_array('clone', $can, true)) return $plan;
	$target['can'] = $can;
	$from = explode('@', $origin, 2)[0];
	$marks = zfsmReplicaMarks($from) ?? array();
	$guid = array_column($marks, 'guid', 'name')[$origin] ?? null;
	if ($guid === null) return zfsmReplicaUnread($from, '');
	$unread = '';
	foreach (zfsmReplicaCloneCopies($marks, $target, $plan['dest']) as $copy) {
		$held = zfsmReplicaCloneHeld($target, $copy, $guid);
		$fits = is_array($held) && $held ? zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy) : $held;
		if (is_string($fits)) $unread = $unread !== '' ? $unread : $fits;
		elseif ($fits) return array_merge($plan, array('mode' => 'clone', 'base' => $origin, 'since' => $origin.', as a clone of '.$held[0], 'origin' => $held[0]));
	}
	return $unread !== '' ? $unread : $plan;
}

// The names of the snapshots with $guid that $copy on $target holds, none when it is gone; a string: why they could not be read.
function zfsmReplicaCloneHeld($target, $copy, $guid) {
	list($snapshots, $why) = zfsmReplicaTargetSnapshots($target, $copy);
	if ($snapshots === null) return zfsmReplicaTargetMissing($target, $copy)[0] === true ? array() : zfsmReplicaUnread(zfsmReplicaTargetWhere($target, $copy), $why);
	return array_keys(array_column($snapshots, 'guid', 'name'), $guid, true);
}

// The copies on $target, in $beside's pool or on a trusted server this one's area, that this plugin's bookmarks in $marks name, newest first.
function zfsmReplicaCloneCopies($marks, $target, $beside) {
	$copies = array();
	$in = ($target['area'] ?? explode('/', $beside, 2)[0]).'/';
	foreach (array_reverse($marks) as $mark) {
		$copy = zfsmReplicaMarkTarget((string)zfsmReplicaMarkKey($mark['name']));
		if ($copy !== null && $copy['server'] === $target['server'] && zfsmStartsWith($copy['dest'], $in)) $copies[$copy['dest']] = $copy['dest'];
	}
	return array_values($copies);
}

// Whether another dataset in $origin's pool holds its guid too, as a snapshot or only a bookmark of it, or that can't be read: zfs send -t finds
// the base by its guid, may pick that one, and then never carries on. It lists the whole pool, so only a run asks (zfsmReplicateSent).
function zfsmReplicaCloneTwin($origin) {
	$from = explode('@', $origin, 2)[0];
	$listed = runProcess('zfs', array('list', '-H', '-p', '-r', '-t', 'snapshot,bookmark', '-o', 'name,guid', explode('/', $from, 2)[0]));
	$lines = zfsmLines($listed['output'] ?? '');
	$own = preg_grep('/^'.preg_quote($origin, '/').'\t[0-9]+$/D', $lines);
	// zfs exits 0 past a dataset it can't list, and says so on a line of its own.
	if (($listed['code'] ?? 1) !== 0 || !$own || preg_grep('/\t[0-9]+$/D', $lines, PREG_GREP_INVERT)) return true;
	return preg_grep('/^(?!'.preg_quote($from, '/').'[@#]).*'.strrchr(reset($own), "\t").'$/D', $lines) !== array();
}

// Whether a clone of $copy, $from's, is locked by the key a copy in full would be, or a string, what could not be read: a clone takes its origin's key,
// or none. Raw, $zdataset still has $from's and $copy came raw too; else $copy came as $plan sends, with the key of the dataset the new one goes into.
function zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy) {
	list($crypt, $why) = zfsmReplicaTargetCrypt($target, $copy);
	if (!is_array($crypt)) return zfsmReplicaCryptUnread($target, $copy, $why);
	$raw = $crypt['encryption'] !== 'off' && !$crypt['decrypted'];
	if ($plan['raw']) return $raw ? zfsmReplicaCloneSameKey(array('server' => ''), array($zdataset => null, $from => null)) : false;
	return $raw && $plan['how'] !== '' ? false : zfsmReplicaCloneSameKey($target, array(substr($plan['dest'], 0, strrpos($plan['dest'], '/')) => null, $copy => array($crypt, '')));
}

// Whether the datasets on $target, each with its zfsmReplicaTargetCrypt or null to ask now, have one encryption root or are all plain; a string:
// why that could not be read.
function zfsmReplicaCloneSameKey($target, $datasets) {
	$roots = array();
	foreach ($datasets as $zdataset => $read) {
		list($crypt, $why) = $read ?? zfsmReplicaTargetCrypt($target, $zdataset);
		$root = is_array($crypt) ? $crypt['root'] : '';
		if ($root === '') return 'The encryption root of '.zfsmReplicaTargetWhere($target, $zdataset).' could not be read'.($why !== '' ? ': '.$why : '');
		$roots[] = $root;
	}
	return count(array_unique($roots)) === 1;
}
