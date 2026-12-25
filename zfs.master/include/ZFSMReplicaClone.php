<?php
// A clone's first copy (a preview kept with Keep as Dataset, or a Clone): the changes since the snapshot it was made from, received as a clone of
// that snapshot's copy. A step of zfsmReplicatePlan (ZFSMReplicaPlan.php).

// $plan, a new copy in full, as mode 'clone' when the origin of $zdataset has a copy in the pool it goes to that holds that snapshot, and the key
// is right (zfsmReplicaCloneKey): 'base' the origin, 'origin' its copy. A string: what could not be read. A trusted server's checker takes no clone.
function zfsmReplicaPlanClone($plan, $target, $zdataset) {
	if (!zfsmReplicaTargetKept($target)) return $plan;
	$read = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'origin', $zdataset));
	if (($read['code'] ?? 1) !== 0) return 'What '.$zdataset.' was made from could not be read: '.zfsmCommandError($read, 'zfs get failed');
	$origin = trim((string)$read['output']);
	if ($origin === '-') return $plan;
	$from = explode('@', $origin, 2)[0];
	$marks = zfsmReplicaMarks($from);
	if ($marks === null) return zfsmReplicaUnread($from, '');
	$guid = array_column($marks, 'guid', 'name')[$origin] ?? null;
	foreach (zfsmReplicaCloneCopies($marks, $target['server'], $plan['dest']) as $copy) {
		$held = zfsmReplicaCloneHeld($target, $copy, $guid);
		$fits = is_array($held) && $held ? zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy) : $held;
		if (is_string($fits)) return $fits;
		if ($fits) return array_merge($plan, array('mode' => 'clone', 'base' => $origin, 'since' => $origin.', as a clone of '.$held[0], 'origin' => $held[0]));
	}
	return $plan;
}

// The names of the snapshots with $guid that $copy on $target holds, none when it is gone; a string: why they could not be read.
function zfsmReplicaCloneHeld($target, $copy, $guid) {
	list($snapshots, $why) = zfsmReplicaTargetSnapshots($target, $copy);
	if ($snapshots === null) return zfsmReplicaTargetMissing($target, $copy)[0] === true ? array() : zfsmReplicaUnread(zfsmReplicaTargetWhere($target, $copy), $why);
	return array_keys(array_column($snapshots, 'guid', 'name'), $guid, true);
}

// The copies on $server ('' for this one), in $beside's pool, that this plugin's bookmarks in $marks name, newest first.
function zfsmReplicaCloneCopies($marks, $server, $beside) {
	$copies = array();
	foreach (array_reverse($marks) as $mark) {
		$copy = zfsmReplicaMarkTarget((string)zfsmReplicaMarkKey($mark['name']));
		if ($copy !== null && $copy['server'] === $server && explode('/', $copy['dest'], 2)[0] === explode('/', $beside, 2)[0]) $copies[$copy['dest']] = $copy['dest'];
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
	if (($listed['code'] ?? 1) !== 0 || !$own) return true;
	return preg_grep('/^(?!'.preg_quote($from, '/').'[@#]).*'.strrchr(reset($own), "\t").'$/D', $lines) !== array();
}

// Whether a clone of $copy, $from's, is locked by the key a copy in full would be: a clone takes its origin's key, or none, wherever it is.
// Raw, $zdataset still has $from's key and $copy came raw too; else $copy came as $plan sends, with the key of the dataset the new one goes into.
// A string: what could not be read.
function zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy) {
	list($crypt, $why) = zfsmReplicaTargetCrypt($target, $copy);
	if (!is_array($crypt)) return 'Whether '.zfsmReplicaTargetWhere($target, $copy).' is encrypted could not be read'.($why !== '' ? ': '.$why : '');
	$raw = $crypt['encryption'] !== 'off' && !$crypt['decrypted'];
	if ($plan['raw']) return $raw ? zfsmReplicaCloneSameKey(array('server' => ''), $zdataset, $from) : false;
	return $raw && $plan['how'] !== '' ? false : zfsmReplicaCloneSameKey($target, $copy, substr($plan['dest'], 0, strrpos($plan['dest'], '/')));
}

// Whether both datasets on $target have one encryption root, or are both plain; a string: why that could not be read.
function zfsmReplicaCloneSameKey($target, $one, $other) {
	$read = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'name,value', 'encryptionroot', $one, $other));
	$root = array();
	foreach (zfsmLines($read['output'] ?? '') as $line) $root[strstr($line, "\t", true)] = substr(strrchr($line, "\t"), 1);
	if (($read['code'] ?? 1) !== 0 || !isset($root[$one], $root[$other])) return 'Whether '.$one.' and '.$other.' have the same key could not be read: '.zfsmCommandError($read, 'zfs get failed');
	return $root[$one] === $root[$other];
}
