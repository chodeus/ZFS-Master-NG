<?php
// Where a copy lives: this server's zfs, a trusted server's checker (include/ZFSMReplicaServe.php), or a ZFS host's own zfs, on one ssh
// connection. A plan or run opens one target and asks it everything about the copy; zfs send and the source's own reads stay on this server.
require_once __DIR__.'/ZFSMReplicaHost.php';

// '' is this server; a trusted server's or ZFS host's name gives its connection (zfsmReplicaConnect, zfsmReplicaHostConnect) and its
// name, or array('error' => why). zfsmReplicaDisconnect ends it.
function zfsmReplicaTargetOpen($server) {
	if ($server === '') return array('server' => '');
	$remote = zfsmReplicaRemoteNamed($server);
	if (is_string($remote)) return array('error' => $remote);
	return (zfsmReplicaIsHost($remote) ? zfsmReplicaHostConnect($remote) : zfsmReplicaConnect($remote)) + array('server' => $server);
}

// Whether $target is a ZFS host, whose user's shell runs zfs itself (zfsmReplicaHostConnect): it has no checker and no area.
function zfsmReplicaTargetIsHost($target) {
	return isset($target['run']);
}

// $host_bytes for a list that grows with the pool: snapshots, or the datasets below a holder.
define('ZFSM_REPLICA_LIST_BYTES', 16 << 20);

// zfs with $args where $target's copy lives: here, or a ZFS host's own zfs, whose answer past $host_bytes fails (zfsmReplicaAsk).
// Never a trusted server: its checker runs only its verbs.
function zfsmReplicaTargetZfs($target, $args, $host_bytes = ZFSM_KEEP_OUTPUT) {
	if ($target['server'] === '') return runProcess('zfs', $args);
	return zfsmReplicaAsk($target, zfsmReplicaHostLine($target, $args), $host_bytes);
}

// Whether this server's zfs reaches $target's copies, so it keeps their snapshots (Keep, Copy Keeps) and reads holders there: here and on
// a ZFS host; a trusted server's checker runs only its verbs, and that server keeps its own.
function zfsmReplicaTargetKept($target) {
	return $target['server'] === '' || zfsmReplicaTargetIsHost($target);
}

// One question about a copy on another server, by a checker's verb (zfsmReplicaVerbArgs): a ZFS host runs that verb's zfs line.
function zfsmReplicaTargetAsk($target, $verb, $name, $note = '', $keep_bytes = ZFSM_KEEP_OUTPUT) {
	$request = zfsmReplicaTargetIsHost($target) ? zfsmReplicaHostLine($target, zfsmReplicaVerbArgs($verb, $name, $note)) : zfsmReplicaRequest($verb, $name, $note);
	return zfsmReplicaAsk($target, $request, $keep_bytes);
}

// $name on $target: as it is here and on a ZFS host, inside its area on a trusted server.
function zfsmReplicaTargetName($target, $name) {
	return $target['server'] === '' || zfsmReplicaTargetIsHost($target) ? $name : $target['area'].'/'.$name;
}

// $zdataset's copy named $name: array(its dataset, ''), or array(null, why not). Here and on a ZFS host a dataset in a pool, inside one
// that exists (here not on $zdataset's own line); on a trusted server one name inside its area, or with $nested (copies under a dataset) a path there.
function zfsmReplicaTargetDest($target, $zdataset, $name, $nested = false) {
	$host = zfsmReplicaTargetIsHost($target);
	if ($target['server'] !== '' && !$host) return zfsmReplicaTargetDestServer($target, $zdataset, $name, $nested);
	$wrong = zfsmReplicaTargetNameWrong($zdataset, $name, !$host);
	if ($wrong !== '') return array(null, $wrong);
	$parent = substr($name, 0, strrpos($name, '/'));
	list($there, $why) = zfsmReplicaTargetFilesystem($target, $parent);
	if ($there === null) return array(null, 'Whether '.zfsmReplicaTargetWhere($target, $parent).' exists could not be read: '.$why);
	return $there ? array($name, '') : array(null, 'The copy goes inside '.zfsmReplicaTargetWhere($target, $parent).', which doesn\'t exist');
}

// Why $name can't be $zdataset's copy, by the name alone; '' when it can. Only $here, on this server, is $zdataset's own line in the way.
function zfsmReplicaTargetNameWrong($zdataset, $name, $here = true) {
	if (!zfsmValidDatasetName($name) || strpos($name, '/') === false) return 'The copy needs a dataset name inside a pool, such as backup/'.basename($zdataset);
	if ($here && ($name === $zdataset || strncmp($name, $zdataset.'/', strlen($zdataset) + 1) === 0 || strncmp($zdataset, $name.'/', strlen($name) + 1) === 0)) {
		return 'The copy can\'t be the dataset itself, go inside it, or replace one of its parents';
	}
	return '';
}

// zfsmReplicaTargetDest on a trusted server.
function zfsmReplicaTargetDestServer($target, $zdataset, $name, $nested) {
	$dest = zfsmReplicaTargetName($target, $name);
	if ($name !== '' && ($nested || strpos($name, '/') === false) && zfsmValidDatasetName($dest)) return array($dest, '');
	if ($nested) return array(null, 'On '.$target['server'].' the copy would be '.$dest.', which is no dataset name ZFS takes');
	return array(null, 'On '.$target['server'].' the copy goes inside '.$target['area'].', so give it one name with no slash, such as '.basename($zdataset));
}

// Marks a holder (zfsmReplicaHolderMake). The copies below one inherit it: only its own value (source local) makes one.
define('ZFSM_REPLICA_HOLDER', 'zfs.master:holder');

// zfs's arguments to make $zdest a holder, here or by a trusted server's checker (zfsmReplicaVerbArgs).
function zfsmReplicaHolderArgs($zdest) {
	return array('create', '-o', 'canmount=off', '-o', 'readonly=on', '-o', ZFSM_REPLICA_HOLDER.'=on', $zdest);
}

// Set off by a checker at each receive that isn't raw (zfsmReplicaReceiveMarked), here only on an encrypted dataset's decrypted copy
// (zfsmReplicateReceiveArgs): that copy takes only decrypted streams. A raw copy below one inherits it: only source local counts.
define('ZFSM_REPLICA_RAW', 'zfs.master:raw');

// Makes $zdest on $target an empty dataset, unmounted and read-only, that holds copies of datasets below the one whose copy it stands
// for (a trusted server's checker makes it: zfsmReplicaTargetHolders); '', null when another run made $zdest first, or why not.
function zfsmReplicaHolderMake($target, $zdest) {
	$here = $target['server'] === '';
	$made = $here ? runProcess('zfs', zfsmReplicaHolderArgs($zdest)) : zfsmReplicaTargetAsk($target, 'holder', $zdest);
	if (($made['code'] ?? 1) === 0) return '';
	if (zfsmReplicaTargetFilesystem($target, $zdest)[0]) return null;
	return 'The dataset to hold the copies below '.zfsmReplicaTargetWhere($target, $zdest).' could not be made: '.($here ? zfsmCommandError($made, 'zfs create failed') : $made['error']);
}

// Whether $zdest on $target is a filesystem, which holds copies below it: array(true or false, ''); on another server array(null,
// why) when that could not be read. Here one not read counts as missing, and making a holder there then says why.
function zfsmReplicaTargetFilesystem($target, $zdest) {
	if ($target['server'] === '') return array(zfsmDatasetExists($zdest, 'filesystem'), '');
	$answer = zfsmReplicaTargetAsk($target, 'exists', $zdest);
	if ($answer['code'] === 0) return array(zfsmLines($answer['output']) === array($zdest."\tfilesystem"), '');
	return zfsmDatasetMissingSaid($answer['output']) ? array(false, '') : array(null, $answer['error']);
}

// After a copy landed in a holder's place (zfsmReplicaPlanHolder), which keeps the holder's mark: clears it on $target. '' or why not.
function zfsmReplicaHolderClear($target, $zdest) {
	$cleared = zfsmReplicaTargetZfs($target, array('inherit', ZFSM_REPLICA_HOLDER, $zdest));
	return ($cleared['code'] ?? 1) === 0 ? '' : 'The copy still has the mark of the empty dataset it replaced: '.rtrim(zfsmKeepError($cleared, 'zfs inherit failed'), '.')
		.'. If the copy ever loses all its snapshots, a run could write over it';
}

// Each filesystem and volume at and below $zdest on $target with whether it is mounted (a volume's is -): array(name => mounted, ''), or array(null, why not).
function zfsmReplicaListed($target, $zdest) {
	$listed = zfsmReplicaTargetZfs($target, array('list', '-H', '-o', 'name,mounted', '-t', 'filesystem,volume', '-r', $zdest), ZFSM_REPLICA_LIST_BYTES);
	if (($listed['code'] ?? 1) !== 0) return array(null, zfsmKeepError($listed, 'zfs list failed'));
	$mounted = array();
	foreach (zfsmLines($listed['output']) as $line) {
		list($name, $state) = explode("\t", $line, 2) + array(1 => '');
		$mounted[$name] = $state;
	}
	return array($mounted, '');
}

// Why a copy received over the holder $zdest on $target would unmount one below it, which zfs leaves so (-u); '' when none is.
function zfsmReplicaHolderMounted($target, $zdest) {
	list($listed, $why) = zfsmReplicaListed($target, $zdest);
	if ($listed === null) return 'whether a copy below it is mounted could not be read: '.$why;
	$name = array_search('yes', $listed, true);
	return $name === false ? '' : $name.' below it is mounted, which receiving this copy over it would unmount: unmount it first';
}

// Whether $zdest on $target is a holder: array(true or false, ''), false on a trusted server, whose checker reads none; array(null, why) unread.
function zfsmReplicaHolderRead($target, $zdest) {
	if (!zfsmReplicaTargetKept($target)) return array(false, '');
	$read = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'source', ZFSM_REPLICA_HOLDER, $zdest));
	if (($read['code'] ?? 1) !== 0) return array(null, zfsmKeepError($read, 'zfs get failed'));
	return array(trim((string)$read['output']) === 'local', '');
}

// Whether $zdest on $target is a holder; false when it can't be read.
function zfsmReplicaHolder($target, $zdest) {
	return zfsmReplicaHolderRead($target, $zdest)[0] === true;
}

// Whether the copy $zdest on $target is read-only: true or false, or why that could not be read.
function zfsmReplicaReadOnly($target, $zdest) {
	$readonly = zfsmReplicaTargetZfs($target, array('get', '-H', '-p', '-o', 'value', 'readonly', $zdest));
	if (($readonly['code'] ?? 1) !== 0) return zfsmKeepError($readonly, 'zfs get failed');
	return trim((string)$readonly['output']) === 'on';
}

// The copy as messages name it. "on server <name>" is how diagnostics learn a server's name (zfsmDiagLearnPools).
function zfsmReplicaTargetWhere($target, $zdest) {
	return $zdest.zfsmReplicaTargetOn($target);
}

// What follows a copy's name, quoted or not, in messages: '' here, else " on server <name>".
function zfsmReplicaTargetOn($target) {
	return $target['server'] === '' ? '' : ' on server '.$target['server'];
}

// What the copy's bookmarks are named for (zfsmReplicaBookmarkPrefix): its dataset, or "<server>@<dataset>", as '@' is in neither name.
function zfsmReplicaTargetMark($target, $zdest) {
	return $target['server'] === '' ? $zdest : $target['server'].'@'.$zdest;
}

// Whether the copy is missing: array(true or false, ''), or array(null, why it could not be told).
function zfsmReplicaTargetMissing($target, $zdest) {
	if ($target['server'] === '') return array(zfsmDatasetMissing($zdest), '');
	$answer = zfsmReplicaTargetAsk($target, 'exists', $zdest);
	if ($answer['code'] === 0) return array(false, '');
	return zfsmDatasetMissingSaid($answer['output']) ? array(true, '') : array(null, $answer['error']);
}

// The token a stopped run left on the copy: array('' for none or no copy, or the token, ''), or array(null, why it could not be read).
function zfsmReplicaTargetToken($target, $zdest) {
	$here = $target['server'] === '';
	$answer = $here ? runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'receive_resume_token', $zdest)) : zfsmReplicaTargetAsk($target, 'token', $zdest);
	if (($answer['code'] ?? 1) !== 0) {
		$missing = $here ? zfsmDatasetMissing($zdest) === true : zfsmDatasetMissingSaid($answer['output']);
		return $missing ? array('', '') : array(null, $answer['error'] ?? '');
	}
	$token = trim((string)($answer['output'] ?? ''));
	return array($token === '-' ? '' : $token, '');
}

// The copy's snapshots, oldest first (zfsmReplicaMarks): array(the list, ''), or array(null, why they could not be read).
function zfsmReplicaTargetSnapshots($target, $zdest) {
	if ($target['server'] === '') return array(zfsmReplicaMarks($zdest, 'snapshot'), '');
	// A copy's list may be long; an answer past this much is no list.
	$answer = zfsmReplicaTargetAsk($target, 'snapshots', $zdest, '', ZFSM_REPLICA_LIST_BYTES);
	return $answer['code'] === 0 ? array(zfsmReplicaMarksIn($zdest, $answer['output']), '') : array(null, $answer['error']);
}

// zfs's arguments to read $zdest's encryption, its root, keystatus and ZFSM_REPLICA_RAW, here or by a trusted server's checker (zfsmReplicaVerbArgs).
function zfsmReplicaCryptArgs($zdest) {
	return array('get', '-H', '-p', '-o', 'property,value,source', 'encryption,encryptionroot,keystatus,'.ZFSM_REPLICA_RAW, $zdest);
}

// $zdest's encryption, its 'root' (encryptionroot; '' from an older checker) and keystatus (both - when it is off), and 'decrypted' when it carries
// its own ZFSM_REPLICA_RAW=off: array(them, ''), array(null, why) when unread, or array(false, '') on a server whose older checker can't read them.
function zfsmReplicaTargetCrypt($target, $zdest) {
	$here = $target['server'] === '';
	if (!$here) {
		$can = zfsmReplicaTargetCan($target);
		if (is_string($can)) return array(null, $can);
		if (!in_array('crypt', $can, true)) return array(false, '');
	}
	$answer = $here ? runProcess('zfs', zfsmReplicaCryptArgs($zdest)) : zfsmReplicaTargetAsk($target, 'crypt', $zdest);
	if (($answer['code'] ?? 1) !== 0) return array(null, $here ? zfsmCommandError($answer, 'zfs get failed') : $answer['error']);
	$read = array();
	foreach (zfsmLines($answer['output']) as $line) {
		$field = explode("\t", $line);
		if (count($field) === 3) $read[$field[0]] = $field;
	}
	if (!isset($read['encryption'], $read['keystatus'], $read[ZFSM_REPLICA_RAW])) return array(null, 'the answer left part out');
	$mark = $read[ZFSM_REPLICA_RAW];
	return array(array('encryption' => $read['encryption'][1], 'root' => $read['encryptionroot'][1] ?? '', 'keystatus' => $read['keystatus'][1], 'decrypted' => $mark[1] === 'off' && $mark[2] === 'local'), '');
}

// zstd's options for a stream to a server: its default level, on every core.
define('ZFSM_REPLICA_ZSTD', array('-q', '-c', '-3', '-T0'));

// What a trusted server's checker does besides receiving: the lines of its answer to exists on its area (zfsmReplicaServeAsk), kept
// on $target once zfsmReplicaTargetZstd has it, or why it could not be asked. A ZFS host's own zfs reads encryption, takes notes and clones' streams, and makes holders.
function zfsmReplicaTargetCan($target) {
	if (zfsmReplicaTargetIsHost($target)) return array('crypt', 'note', 'holder', 'clone');
	if (isset($target['can'])) return $target['can'];
	$answer = zfsmReplicaAsk($target, zfsmReplicaRequest('exists', $target['area']));
	return $answer['code'] === 0 ? zfsmLines($answer['output']) : $answer['error'];
}

// $target with 'zstd', zstd here when the stream to it goes through it: that server's checker reads zstd, as one with zstd and prlimit
// does (zfsmServeReplica), or the ZFS host has zstd. Else null, a failed ask included: the stream goes as it is, and only an answer is kept ('can').
function zfsmReplicaTargetZstd($target) {
	$target['zstd'] = null;
	if (($target['server'] ?? '') === '' || isset($target['error'])) return $target;
	$zstd = zfsmToolPath('zstd');
	if ($zstd === null) return $target;
	if (zfsmReplicaTargetIsHost($target)) return array_merge($target, array('zstd' => zfsmReplicaHostZstd($target) ? $zstd : null));
	$can = zfsmReplicaTargetCan($target);
	if (!is_array($can)) return $target;
	return array_merge($target, array('can' => $can, 'zstd' => in_array('zstd', $can, true) ? $zstd : null));
}

// '' when $target, opened, makes holders for copies under a dataset (here, a ZFS host, or a server's checker since this version), else why not.
function zfsmReplicaTargetHolders($target) {
	if (isset($target['error'])) return $target['error'];
	if ($target['server'] === '') return '';
	$can = zfsmReplicaTargetCan($target);
	if (is_string($can)) return $can;
	return in_array('holder', $can, true) ? '' : $target['server'].' runs an older ZFS Master NG, which takes no copies under a dataset: update it there';
}

// zstd's step in $plan's stream to $target, or null: none without it at both ends, or for a raw stream, which it can't make smaller.
function zfsmReplicaTargetZstdStep($target, $plan) {
	return ($target['zstd'] ?? null) === null || $plan['raw'] ? null : array_merge(array($target['zstd']), ZFSM_REPLICA_ZSTD);
}

// The checker's receive for $target's stream: receive-zstd when it goes through zstd, a clone's with its origin there (zfsmReplicaServeClone).
function zfsmReplicaTargetReceiveRequest($target, $plan) {
	$verb = zfsmReplicaTargetZstdStep($target, $plan) !== null ? 'receive-zstd' : 'receive';
	return zfsmReplicaRequest($verb, $plan['dest'], (string)$plan['origin']).($plan['restart'] ? ' whole' : '');
}

// After a receive: '' here and on a trusted server, where root receives with each -o; on a ZFS host, what zfsmReplicaHostHeld finds.
function zfsmReplicaTargetHeld($target, $plan) {
	return zfsmReplicaTargetIsHost($target) ? zfsmReplicaHostHeld($target, $plan) : '';
}

// A ZFS host's receive line for $plan's stream: zfs receive as here (zfsmReplicateReceiveArgs), after zstd -d when it goes through zstd.
function zfsmReplicaTargetHostReceive($target, $plan) {
	return zfsmReplicaHostLine($target, zfsmReplicateReceiveArgs($plan), zfsmReplicaTargetZstdStep($target, $plan) !== null ? 'zstd -d -q -c | ' : '');
}

// The receive a plan's stream goes into (zfsmReplicateStream): zfs here, or on the connection the checker's receive or a ZFS host's line.
function zfsmReplicaTargetReceive($target, $plan) {
	if ($target['server'] === '') return array_merge(array(zfsmCommandPath('zfs')), zfsmReplicateReceiveArgs($plan));
	$request = zfsmReplicaTargetIsHost($target) ? zfsmReplicaTargetHostReceive($target, $plan) : zfsmReplicaTargetReceiveRequest($target, $plan);
	return array_merge(array(zfsmCommandPath('ssh')), zfsmReplicaSshArgs($target['remote'], $target['files'], $request));
}

// Why ssh, not the checker, ended that receive (exit 255): what ssh said, or that the connection dropped, as ssh riding it says
// nothing then. null here, or when the checker answered.
function zfsmReplicaTargetLost($target, $code, $error) {
	if ($target['server'] === '' || $code !== 255) return null;
	return trim($error) !== '' ? $error : 'The connection to '.$target['server'].' dropped';
}

// That receive as the log shows it, after any zstd.
function zfsmReplicaTargetReceiveText($target, $plan) {
	if ($target['server'] === '') return 'zfs '.implode(' ', zfsmReplicateReceiveArgs($plan));
	$zstd = zfsmReplicaTargetZstdStep($target, $plan);
	// A host's line as it runs there, after the PATH it starts with.
	$there = zfsmReplicaTargetIsHost($target) ? substr(zfsmReplicaTargetHostReceive($target, $plan), strlen(ZFSM_REPLICA_HOST_PATH)) : zfsmReplicaTargetReceiveRequest($target, $plan);
	return ($zstd !== null ? 'zstd '.implode(' ', array_slice($zstd, 1)).' | ' : '').'ssh '.$target['remote']['host'].' '.$there;
}

// A request to the checker: its verb, the dataset as hex, and as hex a note's text (zfsmReplicaTargetNote) or a clone's origin.
function zfsmReplicaRequest($verb, $zdataset = '', $value = '') {
	return 'zfsm-replica 1 '.$verb.($zdataset !== '' ? ' '.bin2hex($zdataset) : '').($value !== '' ? ' '.bin2hex($value) : '');
}

// zfs's arguments to give the copy's $snapshot the note $note, here or by a trusted server's checker (zfsmReplicaServeCheck).
function zfsmReplicaNoteArgs($snapshot, $note) {
	return array('set', ZFSM_SNAPSHOT_NOTE.'='.$note, $snapshot);
}

// Gives the copy's $snapshot on $target the note $note, as zfsmSnapshotNotes read it: '' when done, else why not.
function zfsmReplicaTargetNote($target, $snapshot, $note) {
	$failed = 'The note of the snapshot could not be put on the copy: ';
	$why = zfsmSnapshotNoteWhy($note);
	if ($why !== '') return $failed.$why;
	if ($target['server'] === '') {
		$set = runProcess('zfs', zfsmReplicaNoteArgs($snapshot, $note));
		return ($set['code'] ?? 1) === 0 ? '' : $failed.rtrim(zfsmCommandError($set, 'zfs set failed'), '.');
	}
	$can = zfsmReplicaTargetCan($target);
	if (is_string($can)) return $failed.rtrim($can, '.');
	if (!in_array('note', $can, true)) return $target['server'].' runs an older ZFS Master NG, which takes no snapshot notes from Replicate, so the copy has none: update it there';
	$set = zfsmReplicaTargetAsk($target, 'note', $snapshot, $note);
	return $set['code'] === 0 ? '' : $failed.rtrim($set['error'], '.');
}

// After one of ssh's own failures (exit 255) a server is left alone this long: Unraid's sshd shuts out a sender after a few quick failed logins.
define('ZFSM_REPLICA_RETRY', 30);

function zfsmReplicaDownFile($name) {
	return zfsmJobDir('replica-send').'/down-'.bin2hex($name);
}

// Why ssh to $name failed less than ZFSM_REPLICA_RETRY seconds ago, and when it can be tried again; null when it may be tried now.
function zfsmReplicaDown($name) {
	$file = zfsmReplicaDownFile($name);
	// Read fresh: PHP's stat cache can hold an mtime from before a touch() or another process's write.
	clearstatcache(true, $file);
	$left = (int)@filemtime($file) + ZFSM_REPLICA_RETRY - time();
	$why = $left > 0 ? @file_get_contents($file) : false;
	// ssh's own line may end its sentence already (Permission denied (publickey).).
	return is_string($why) && $why !== '' ? rtrim($why, '.').'. It can be tried again in '.$left.' seconds' : null;
}

// One request on a connection, keeping no more than $keep_bytes of the answer, which the other server decides the size of.
// A failure's 'error' says why: what to do about ssh's own failures, which zfsmReplicaDown then holds, or the checker's or zfs's line.
function zfsmReplicaAsk($link, $request, $keep_bytes = ZFSM_KEEP_OUTPUT) {
	$answer = runProcess('ssh', zfsmReplicaSshArgs($link['remote'], $link['files'], $request), null, 0, $keep_bytes);
	$name = $link['remote']['name'];
	// runProcess trims the answer: a whole one has as many lines as were read.
	if (($answer['code'] ?? 1) === 0 && ($answer['lines'] ?? 0) > substr_count((string)$answer['output'], "\n") + 1) return array('code' => 1, 'output' => '', 'long' => true, 'error' => 'The answer from '.$name.' is longer than any it gives');
	if (($answer['code'] ?? 1) === 0) return zfsmReplicaHostQuiet($link, $answer);
	$answer['error'] = zfsmCommandError($answer, 'No answer from '.$name);
	if ($answer['code'] === 255) {
		// After the checker's or a host's own first line, ssh's 255 is the connection dropping, as ssh riding it says nothing (zfsmReplicaTargetLost);
		// on a host's link once its probe answered ('run') too, unless ssh said why, whatever its zfs printed first.
		$answered = in_array(explode("\n", (string)$answer['output'], 2)[0], array('zfsm-replica 1', ZFSM_REPLICA_HOST_PROBE), true);
		$dropped = 'The connection to '.$name.' dropped';
		$answer['error'] = $answered ? $dropped : zfsmReplicaSshAdvice($link['remote'], $answer) ?? (isset($link['run']) ? $dropped : $answer['error']);
		@file_put_contents(zfsmReplicaDownFile($name), $answer['error']);
	}
	return $answer;
}

// The dialog tells its two causes apart (zfsmReplicaTargetRefusal).
define('ZFSM_REPLICA_NO_KEY', 'This server has no key yet, or its RAM copy could not be made');

// hello on the other server, with the connection kept for more requests: array('remote', 'files', 'area' its copies go into),
// or array('error' => why: the wait after a failure, this server's name, ssh's own failure or the checker's refusal). zfsmReplicaDisconnect ends it.
function zfsmReplicaConnect($remote) {
	// With no valid name this server has no line to give, so nothing on the other server is asked.
	$this_name = zfsmReplicaThisName();
	if ($this_name === null) return array('error' => 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE.'; rename it under Settings, Identification, then give '.$remote['name'].' its new line');
	$asked = zfsmReplicaLinkAsk($remote, zfsmReplicaRequest('hello'));
	if (isset($asked['error'])) return $asked;
	list($link, $hello) = $asked;
	// Only a hello that ended well counts. The answer ends at the area's name, which may hold spaces.
	$area = ($hello['code'] ?? 1) === 0 && preg_match('/\Azfsm-replica 1\narea (.+)\z/', (string)$hello['output'], $match) === 1 && zfsmValidDatasetName($match[1]) ? $match[1] : null;
	// The area is named for the sender the key line there names: another name is a line made for another name, as before a rename.
	$named = $area === null ? null : zfsmReplicaAreaSender($area);
	if ($named === $this_name) {
		@unlink(zfsmReplicaDownFile($remote['name']));
		return $link + array('area' => $area);
	}
	zfsmReplicaDisconnect($link);
	if ($named === null) return array('error' => $hello['error'] ?? zfsmCommandError($hello, 'No answer from '.$remote['name']));
	return array('error' => 'The key line on '.$remote['name'].' is for '.$named.', but this server is '.$this_name.': '.$remote['name'].' needs this server\'s own line in its place. '
		.'Copies already in '.$named.'\'s area stay there, and this server\'s area starts with full copies');
}

// A connection to $remote, kept for more requests, and its answer to $request: array(the connection, the answer), or array('error' => why:
// the wait after a failure, or no key). zfsmReplicaDisconnect ends it.
function zfsmReplicaLinkAsk($remote, $request) {
	$down = zfsmReplicaDown($remote['name']);
	if ($down !== null) return array('error' => $down);
	$files = zfsmReplicaSshFiles($remote);
	if ($files === null) return array('error' => ZFSM_REPLICA_NO_KEY);
	$link = array('remote' => $remote, 'files' => $files + array('control' => $files['dir'].'/cm'));
	try {
		return array($link, zfsmReplicaAsk($link, $request));
	} catch (ZFSMTimeout $timeout) {
		// Past the dialog's read limit: the key's RAM copy goes before the limit is reported.
		zfsmReplicaDisconnect($link);
		throw $timeout;
	}
}

// Ends a connection and removes its key files; a target of this server, or one that failed, has none.
function zfsmReplicaDisconnect($link) {
	if (!isset($link['files'])) return;
	try {
		// Past the dialog's read limit too: a connection whose command hangs there outlives ControlPersist.
		if (file_exists($link['files']['control'])) zfsmWithoutDeadline(function() use ($link) {
			runProcess('ssh', array('-F', 'none', '-o', 'ControlPath='.$link['files']['control'], '-O', 'exit', '--', $link['remote']['host']));
		});
	} finally {
		zfsmReplicaSshCleanup($link['files']);
	}
}
