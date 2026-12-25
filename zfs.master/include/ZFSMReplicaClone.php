<?php
// A clone's first copy (a preview kept with Keep as Dataset, or a Clone): the changes since the snapshot it was made from, received as a clone of
// that snapshot's copy. A step of zfsmReplicatePlan (ZFSMReplicaPlan.php).

// $plan, a new copy in full, as mode 'clone' when the origin of $zdataset has a copy in the pool it goes to that holds that snapshot, and the key
// is right (zfsmReplicaCloneKey): 'base' the origin, 'origin' its copy. What can't be read leaves $plan in full, and a trusted server's checker takes no clone.
function zfsmReplicaPlanClone($plan, $target, $zdataset) {
	$origin = zfsmReplicaTargetKept($target) ? getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'origin') : null;
	if (!is_string($origin)) return $plan;
	$from = explode('@', $origin, 2)[0];
	$marks = zfsmReplicaMarks($from) ?? array();
	$guid = array_column($marks, 'guid', 'name')[$origin] ?? null;
	foreach (zfsmReplicaCloneCopies($marks, $target['server'], $plan['dest']) as $copy) {
		foreach (zfsmReplicaTargetSnapshots($target, $copy)[0] ?? array() as $held) {
			if ($held['guid'] !== $guid || !zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy)) continue;
			return array_merge($plan, array('mode' => 'clone', 'base' => $origin, 'since' => $origin.', as a clone of '.$held['name'], 'origin' => $held['name'],
				'restart' => zfsmReplicaCloneTwin($from, $guid)));
		}
	}
	return $plan;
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

// Whether another dataset in the pool of $from holds $guid too, as a snapshot or only a bookmark of it, or that can't be read: zfs send -t finds the
// base by its guid, may pick that one, and then never carries on.
function zfsmReplicaCloneTwin($from, $guid) {
	$listed = runProcess('zfs', array('list', '-H', '-p', '-r', '-t', 'snapshot,bookmark', '-o', 'name,guid', explode('/', $from, 2)[0]));
	return ($listed['code'] ?? 1) !== 0 || preg_grep('/^(?!'.preg_quote($from, '/').'[@#]).*\t'.$guid.'$/D', zfsmLines($listed['output'])) !== array();
}

// Whether a clone of $copy, $from's, is locked by the key a copy in full would be: a clone takes its origin's key, or none, wherever it is.
// Raw, $zdataset still has $from's key and $copy came raw too; else $copy came as $plan sends, with the key of the dataset the new one goes into.
function zfsmReplicaCloneKey($plan, $target, $zdataset, $from, $copy) {
	list($crypt) = zfsmReplicaTargetCrypt($target, $copy);
	if (!is_array($crypt)) return false;
	$raw = $crypt['encryption'] !== 'off' && !$crypt['decrypted'];
	if ($plan['raw']) return $raw && zfsmReplicaCloneSameKey(array('server' => ''), $zdataset, $from);
	return !($raw && $plan['how'] !== '') && zfsmReplicaCloneSameKey($target, $copy, substr($plan['dest'], 0, strrpos($plan['dest'], '/')));
}

// Whether both datasets on $target have one encryption root, or are both plain; false when that can't be read.
function zfsmReplicaCloneSameKey($target, $one, $other) {
	$roots = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'name,value', 'encryptionroot', $one, $other));
	$root = array();
	foreach (zfsmLines($roots['output'] ?? '') as $line) $root[strstr($line, "\t", true)] = substr(strrchr($line, "\t"), 1);
	return ($roots['code'] ?? 1) === 0 && isset($root[$one], $root[$other]) && $root[$one] === $root[$other];
}
