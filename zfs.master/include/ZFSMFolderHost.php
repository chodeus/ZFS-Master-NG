<?php
// Folder copies on a host (Settings, Hosts (SSH)): what a run asks of the folder there, each one line on the run's connection ($far, zfsmFolderHostOpen's), and
// rsync's words for a copy there. Of a folder here: ZFSMFolderPlace.php, ZFSMFolderRsync.php and ZFSMFolderVersions.php.

// The connection a run copies to $server on (zfsmReplicaHostConnect), null for this server, or array('error' => why). zfsmReplicaDisconnect ends it.
function zfsmFolderHostOpen($server) {
	if ($server === '') return null;
	$host = zfsmReplicaRemote($server, 'hosts');
	return is_string($host) ? array('error' => $host) : zfsmReplicaHostConnect($host, 'rsync');
}

// What $script says there, run by sh with $paths as $1 and on: array(its first line, one of $words, and the lines after it), or array('', why not).
function zfsmFolderHostAsk($far, $script, $paths, $words) {
	$answer = zfsmReplicaAsk($far, zfsmReplicaHostRun($far, 'sh', array_merge(array('-c', $script, 'sh'), $paths)), ZFSM_REPLICA_LIST_BYTES);
	if ($answer['code'] !== 0) return array('', $answer['error']);
	$said = explode("\n", $answer['output'], 2) + array('', '');
	return in_array($said[0], $words, true) ? $said : array('', $far['remote']['name'].' answered with '.($said[0] !== '' ? $said[0] : 'nothing'));
}

// $dest there, as zfsmFolderPlace answers for one here. The last line is a dot, as an answer is trimmed and a folder's name may end in a space.
function zfsmFolderHostPlace($far, $dest) {
	list($found, $rest) = zfsmFolderHostAsk($far, 'cd -P "$1" 2>/dev/null || { echo missing; exit 0; }; echo there; cat /proc/self/mounts; echo; pwd -P; echo .', array($dest), array('missing', 'there'));
	if ($found === '') return array(null, 'the folder could not be read: '.rtrim($rest, '.').'. Folder: '.$dest);
	if ($found === 'missing') return array(null, 'the folder is not there, or its login there may not open it: is the disk or pool it is on mounted? Folder: '.$dest);
	list($mounts, $real) = explode("\n\n", "\n".$rest, 2) + array('', '');
	return zfsmFolderPlaceOn($dest, (string)substr($real, 0, -2), zfsmFolderMountsOf(explode("\n", $mounts)));
}

// The dated versions at $place there, complete or not, by name; or what zfsmFolderMirrorHeld says when they could not be read.
function zfsmFolderHostDated($far, $place) {
	list($found, $rest) = zfsmFolderHostAsk($far, '[ -d "$1" ] || { echo none; exit 0; }; cd -P "$1" 2>/dev/null && ls -A . >/dev/null 2>&1 || { echo unread; exit 0; }; echo read; '
		.'for n in '.ZFSM_FOLDER_VERSION_GLOB.' '.ZFSM_FOLDER_VERSION_GLOB.'.part; do [ -L "$n" ] || [ ! -d "$n" ] || echo "$n"; done', array($place), array('none', 'unread', 'read'));
	if ($found === '') return 'could not be read: '.$rest;
	return $found === 'unread' ? ZFSM_FOLDER_MIRROR_UNREAD : zfsmLines($rest);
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
	return zfsmFolderOnDisk($folder, $mounts);
}

// rsync's words for a copy there: on the run's connection, compressed, as root when its login can be. -s keeps its paths from the login shell.
function zfsmFolderHostRsync($far) {
	// zfsmReplicaSshArgs less the host and the request, which rsync adds. It splits them at spaces: none holds one.
	$ssh = array_slice(zfsmReplicaSshArgs($far['remote'], $far['files'], ''), 0, -2);
	return array('-s', '-z', '-e', implode(' ', array_merge(array(zfsmCommandPath('ssh')), $ssh)), '--rsync-path='.zfsmReplicaHostRun($far, 'sh', array('-c', 'exec rsync "$@"', 'rsync')));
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
