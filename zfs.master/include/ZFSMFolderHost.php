<?php
// Folder copies on a host (Settings, a Host (SSH)): what a run or Save asks of the folder there, each one line on its connection ($far, zfsmFolderHostOpen's), and
// rsync's words for a copy there. Of a folder here: ZFSMFolderPlace.php, ZFSMFolderRsync.php and ZFSMFolderVersions.php.

// Whether $job's folder copy can be on its host: a mirror or dated versions with 'on', where what its folder is on was mounted there at Save (zfsmFolderHostOff), or a None.
function zfsmFolderHostValid($job) {
	$on = $job['on'] ?? null;
	return zfsmReplicaSenderName($job['server'] ?? null) && ($job['folder'] === 'none' || (in_array($job['folder'], array('mirror', 'versions'), true) && ($on === '/' || zfsmFolderPathValid($on, $job['server']))));
}

// The connection $job's run copies on (zfsmReplicaHostConnect) with its 'on' (null at Save, which finds it), null for this server, or array('error' => why).
// zfsmReplicaDisconnect ends it.
function zfsmFolderHostOpen($job) {
	if ($job['server'] === '') return null;
	$host = zfsmReplicaRemote($job['server'], 'hosts');
	return is_string($host) ? array('error' => $host) : zfsmReplicaHostConnect($host, 'rsync') + array('on' => $job['on'] ?? null);
}

// Why $folder there is, by $mounts, not on what it was on at Save; '' when it is. With its disk not mounted a copy would fill the host's own.
function zfsmFolderHostOff($far, $folder, $mounts) {
	return zfsmFolderMountOf($folder, $mounts)[0] === $far['on'] ? '' : 'the folder is not on the disk or pool it was on when it was saved';
}

// What $script says there, run by sh with $paths as $1 and on: array(its first line, one of $words, and the lines after it), or array('', why not).
// Not asked just after it failed: each ask would be a login.
function zfsmFolderHostAsk($far, $script, $paths, $words) {
	$down = zfsmReplicaDown($far['remote']['name']);
	if ($down !== null) return array('', $down);
	$answer = zfsmReplicaAsk($far, zfsmReplicaHostRun($far, 'sh', array_merge(array('-c', $script, 'sh'), $paths)), ZFSM_REPLICA_LIST_BYTES);
	if ($answer['code'] !== 0) return array('', $answer['error']);
	$said = explode("\n", $answer['output'], 2) + array('', '');
	return in_array($said[0], $words, true) ? $said : array('', $far['remote']['name'].' answered with '.($said[0] !== '' ? $said[0] : 'nothing'));
}

// $dest there, as zfsmFolderPlace answers for one here; refused when it is not on what it was on at Save.
function zfsmFolderHostPlace($far, $dest) {
	list($place, $mounts) = zfsmFolderHostFound($far, $dest);
	$off = $place[0] === null ? '' : zfsmFolderHostOff($far, $place[0], $mounts);
	return $off === '' ? $place : array(null, $off.': is that mounted there? Folder: '.$dest);
}

// zfsmFolderPlace's answer for $dest there, the mounts there, and whether its login may write in it. The last line is a dot, as an answer is trimmed and a folder's name may end in a space.
function zfsmFolderHostFound($far, $dest) {
	list($found, $rest) = zfsmFolderHostAsk($far, 'cd -P "$1" 2>/dev/null || { echo missing; exit 0; }; [ -w . ] && echo there || echo kept; cat /proc/self/mounts; echo; pwd -P; echo .', array($dest), array('missing', 'there', 'kept'));
	if ($found === '') return array(array(null, 'the folder could not be read: '.rtrim($rest, '.').'. Folder: '.$dest), null, false);
	if ($found === 'missing') return array(array(null, 'the folder is not there, or its login there may not open it: is the disk or pool it is on mounted? Folder: '.$dest), null, false);
	list($mounts, $real) = explode("\n\n", "\n".$rest, 2) + array('', '');
	$mounts = zfsmFolderMountsOf(explode("\n", $mounts));
	return array(zfsmFolderPlaceOn($dest, (string)substr($real, 0, -2), $mounts), $mounts, $found === 'there');
}

// Save's look at $job's folder on its host: array($job with its 'on', what Save says of it, zfsmFolderHostHeld's of $datasets), or array(null, why no copy goes there).
function zfsmFolderHostSaved($job, $datasets, $rows) {
	try {
		return zfsmWithDeadline(ZFSM_SCHEDULE_COVER_WAIT, function() use ($job, $datasets, $rows) {
			$far = zfsmFolderHostOpen($job);
			if (isset($far['error'])) return array(null, $far['error']);
			try {
				list(list($place, $why), $mounts, $writes) = zfsmFolderHostFound($far, $job['dest']);
				$held = $place === null ? array() : zfsmFolderHostHeld($far, $job, $place, $datasets, $rows);
			} finally {
				zfsmReplicaDisconnect($far);
			}
			if ($place === null) return array(null, $why);
			if (is_string($held)) return array(null, $held);
			$on = zfsmFolderMountOf($place, $mounts)[0];
			$said = array($on === '/' ? 'The folder is on the system disk of '.$job['server'].': if it belongs on another disk, mount that there and save again' : '',
				$far['run'] === 'allow' ? 'It copies as '.zfsmReplicaHostAs($far['remote'], 'rsync', $far) : '',
				$writes ? '' : ($far['run'] === 'allow' ? $far['remote']['user'] : 'root').' can\'t write in the folder now: no run can make a dataset\'s folder there until it can');
			return array(array('on' => $on) + $job, implode('. ', array_filter($said)), $held);
		});
	} catch (ZFSMTimeout $timeout) {
		return array(null, 'no answer from '.$job['server'].' in time ('.$timeout->getMessage().')');
	}
}

// $placed, Save's look at $job's folder (zfsmFolderHostSaved), once $was is the same copy as saved there before: it keeps its 'on' when the folder was not
// read or that is not mounted there now, so no run fills the disk below; what its places hold is then not known. Else $placed, as read.
function zfsmFolderHostKept($job, $was, $placed) {
	list($found, $said) = $placed;
	if (!isset($was['on']) || !zfsmFolderInto($job['dest'], $job['server'])($was)) return $placed;
	$gone = $found !== null && $was['on'] !== $found['on'] && zfsmStartsWith($was['on'], rtrim($found['on'], '/').'/');
	if ($found !== null && !$gone) return $placed;
	$said = $gone ? 'The folder is not on '.$was['on'].' there now, as when it was saved: no run copies until it is. If it moved for good, remove this folder copy and save a new one'
		: 'The folder on '.$job['server'].' can\'t be used now, so a run copies nothing: '.$said;
	$dated = $was['folder'] === 'versions' && $job['folder'] === 'mirror' ? 'Where dated versions are still there, a run makes no mirror: remove them there, or pick Dated versions' : '';
	return array(array('on' => $was['on']) + $job, implode('. ', array_filter(array($said, $dated))), array());
}

// The dated versions at $place there, complete or not, by name; or that they could not be read, as zfsmFolderVersionStart and zfsmFolderMirrorHeld say it.
function zfsmFolderHostDated($far, $place) {
	$dated = zfsmFolderHostDatedAt($far, array($place));
	return is_string($dated) ? 'could not be read: '.$dated : $dated[0] ?? 'could not be read';
}

// The dated versions at each of $places there, as zfsmFolderHostDated's, null for a place that could not be read; or why none was asked. 200 an ask: ssh's line is one
// argument, which Linux holds to 128 KB.
function zfsmFolderHostDatedAt($far, $places) {
	$dated = array();
	foreach (array_chunk($places, 200) as $some) {
		list($found, $rest) = zfsmFolderHostAsk($far, 'echo read; i=0; for p in "$@"; do if [ ! -d "$p" ]; then :; elif cd -P "$p" 2>/dev/null && ls -A . >/dev/null 2>&1; then '
			.'for n in '.ZFSM_FOLDER_VERSION_GLOB.' '.ZFSM_FOLDER_VERSION_GLOB.'.part; do [ -L "$n" ] || [ ! -d "$n" ] || echo "$i $n"; done; else echo "$i"; fi; i=$((i+1)); done', $some, array('read'));
		if ($found === '') return $rest;
		$names = array_fill(0, count($some), array());
		foreach (zfsmLines($rest) as $line) {
			list($i, $name) = explode(' ', $line, 2) + array('', null);
			if (!array_key_exists($i, $names)) continue;
			if ($name === null) $names[$i] = null;
			else $names[$i][] = $name;
		}
		$dated = array_merge($dated, $names);
	}
	return $dated;
}

// Of $datasets, each a mirror into its place in $job's folder there, at $folder, would refuse, as zfsmFolderMirrorHeld: by name, why; or why that was not read.
function zfsmFolderHostHeld($far, $job, $folder, $datasets, $rows) {
	$dated = zfsmFolderHostDatedAt($far, array_map(function($zdataset) use ($job, $folder) { return zfsmFolderOf($job, $zdataset, $folder); }, $datasets));
	if (is_string($dated)) return 'whether dated versions are in the folder could not be read: '.$dated;
	$held = array_map(function($zdataset, $names) use ($rows) { return $names === null ? ZFSM_FOLDER_MIRROR_UNREAD : zfsmFolderMirrorLacks($names, rtrim($rows[$zdataset][1], '/')); }, $datasets, $dated);
	return array_filter(array_combine($datasets, $held), 'strlen');
}

// The version $from in $top there renamed $to: '' or why not. mv would put it inside a folder that is at $to.
function zfsmFolderHostMove($far, $top, $from, $to) {
	return zfsmFolderHostDo($far, 'if [ -e "$3" ] || [ -L "$3" ]; then e="File exists"; false; else e=$(mv "$2" "$3" 2>&1); fi', array($top, $from, $to));
}

// The version $name in $top there removed, once nothing is mounted in it (zfsmFolderVersionRemove): '' or why not. BusyBox's rm has no --one-file-system.
// A login that is not root can't empty a read-only folder, though the copy is its own.
function zfsmFolderHostRemove($far, $top, $name) {
	$why = zfsmFolderHostDo($far, 'o=; rm --help 2>&1 | grep -q one-file-system && o=--one-file-system; e=$(rm -rf $o "$2" 2>&1) || { '
		.'find "$2" -xdev -type d ! -perm -700 -exec chmod u+rwx {} \\; 2>/dev/null; e=$(rm -rf $o "$2" 2>&1); }', array($top, $name));
	return strpos($why, 'on a different device') === false ? $why : ZFSM_FOLDER_VERSION_MOUNTED;
}

// $script there, in the first of $paths, with what went wrong in its e: '' when it worked, or that, less the names before its last colon.
function zfsmFolderHostDo($far, $script, $paths) {
	list($did, $why) = zfsmFolderHostAsk($far, 'LC_ALL=C; export LC_ALL; e="No such file or directory"; cd -P "$1" 2>/dev/null && { '.$script.'; } && echo done || printf "not\n%s\n" "${e##*: }"', $paths, array('done', 'not'));
	return $did === 'done' ? '' : (string)strtok($why."\n", "\n");
}

// zfsmFolderMounts there; '' when unread, or after a colon why it was not told: neither must pass for a list of mounts.
function zfsmFolderHostMounts($far) {
	list($found, $rest) = zfsmFolderHostAsk($far, 'm=$(cat /proc/self/mounts 2>/dev/null) || { echo unread; exit 0; }; echo read; printf "%s\n" "$m"', array(), array('read', 'unread'));
	if ($found === '') return ': '.$rest;
	return $found === 'unread' ? '' : zfsmFolderMountsOf(explode("\n", $rest));
}

// zfsmFolderVersionsHolding there: each dataset's place asked of all of $newest at once.
function zfsmFolderHostHolding($far, $top, $newest, $out) {
	$held = array();
	$script = 't=$1; p=$2; shift 2; v=; while [ "$1" != -- ]; do v="$v $1"; shift; done; shift; for b in "$@"; do shift; set -- "$@" -e "$b"; done; '
		.'for n in $v; do [ -d "$t/$n/$p" ] || continue; l=$(ls -A "$t/$n/$p" 2>/dev/null) && { printf "%s\n" "$l" | LC_ALL=C grep -qvxF -e "" "$@"; case $? in 0) false ;; 1) ;; *) echo unread; exit 0 ;; esac; } && continue; echo held; echo "$n"; exit 0; done; echo none';
	foreach ($out as $place => $below) {
		list($found, $rest) = zfsmFolderHostAsk($far, $script, array_merge(array($top, $place), $newest, array('--'), $below), array('held', 'none', 'unread'));
		if ($found === '') return 'could not be read: '.$rest;
		if ($found === 'unread') return 'could not be read';
		if ($found === 'held') $held[rtrim($rest)] = true;
	}
	return $held;
}

// zfsmFolderMake there, and in $mounts what is mounted there after it.
function zfsmFolderHostMake($far, $folder, $to, &$mounts) {
	list($found, $rest) = zfsmFolderHostAsk($far, 'f=$1; p=$1; shift; for n in "$@"; do p=$p/$n; [ ! -L "$p" ] || { echo link; exit 0; }; '
		.'[ -d "$p" ] || e=$(mkdir "$p" 2>&1) || [ -d "$p" ] || { printf "make\n%s\n" "${e##*: }"; exit 0; }; done; '
		.'a=$(stat -c %d "$f" 2>/dev/null) && b=$(stat -c %d "$p" 2>/dev/null) && cd -P "$p" 2>/dev/null && [ "$(pwd -P)" = "$p" ] || { echo unread; exit 0; }; '
		.'[ "$a" = "$b" ] || { echo disk; exit 0; }; echo made; cat /proc/self/mounts',
		array_merge(array($folder), explode('/', substr($to, strlen($folder) + 1))), array('link', 'make', 'unread', 'disk', 'made'));
	if ($found === '' || $found === 'make') return ZFSM_FOLDER_MAKE_NOT['make'].': '.$rest;
	if ($found !== 'made') return ZFSM_FOLDER_MAKE_NOT[$found];
	$mounts = zfsmFolderMountsOf(explode("\n", $rest));
	$why = zfsmFolderOnDisk($folder, $mounts);
	return $why !== '' ? $why : zfsmFolderHostOff($far, $folder, $mounts);
}

// rsync's words for a copy there: on the run's connection, compressed, as root when its login can be. -s keeps its paths from the login shell.
// Owners go by number: by name, Unraid's nobody (99) would land as that host's nobody, often 65534.
function zfsmFolderHostRsync($far) {
	// zfsmReplicaSshArgs less the host and the request, which rsync adds. It splits them at spaces: none holds one.
	$ssh = array_slice(zfsmReplicaSshArgs($far['remote'], $far['files'], ''), 0, -2);
	return array('-s', '-z', '--numeric-ids', '-e', implode(' ', array_merge(array(zfsmCommandPath('ssh')), $ssh)), '--rsync-path='.zfsmReplicaHostRun($far, 'sh', array('-c', 'exec rsync "$@"', 'rsync')));
}

// $to there as rsync is given it. With -s too rsync there reads * ? [ in it as wildcards, and could copy into another folder.
function zfsmFolderHostTo($far, $to) {
	$host = $far['remote']['host'];
	return (strpos($host, ':') === false ? $host : '['.$host.']').':'.implode('/', array_map('zfsmFolderPattern', explode('/', $to)));
}

// Why rsync ended with $code when its connection dropped; '' when it did not. One that can't be made again ends the run (zfsmScheduleCopiesEnds).
function zfsmFolderHostLost($far, $code) {
	if (!in_array($code, array(10, 12, 30, 255), true)) return '';
	$answer = zfsmReplicaAsk($far, ':');
	if ($answer['code'] === 255) return $answer['error'];
	return $code === 255 ? 'The connection to '.$far['remote']['name'].' dropped' : '';
}
