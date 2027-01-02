<?php
// Diagnostics privacy: include/ZFSMDiagBundle.php rewrites every file with these before it packs them. Dataset, snapshot, bookmark
// and folder names, addresses and hosts become tokens, a key its fingerprint. A pool's own name stays, as in Unraid's diagnostics.

// Top folders that are the system's alone. Under ZFSM_DIAG_SHARED anyone keeps files beside the plugin's and Unraid's own.
define('ZFSM_DIAG_SYSTEM', 'bin|etc|lib|lib64|proc|run|sbin|sys|usr|plugins|webGui|dev(?!/zvol/)');
define('ZFSM_DIAG_SHARED', 'boot|tmp|var|root');
// A key's fingerprint, kept whole: its base64 may hold "/" after ":" or "+", where a path would start.
define('ZFSM_DIAG_FINGERPRINT', 'SHA256:[A-Za-z0-9+/]{43}(?![A-Za-z0-9+/=])');
// What Unraid itself mounts under /mnt beside the pools.
define('ZFSM_DIAG_MOUNTS', 'user0?|disks|remotes|addons|rootshare|disk\d+');
// What the plugin's log lines put after a dataset's name, each word with what follows it there: a name can hold the word alone.
define('ZFSM_DIAG_DONE', 'started: |finished(?:: |\.| \(|$)|received(?:: |$)|succeeded$|replaces the copy$|rolls the copy back to ');
define('ZFSM_DIAG_FAILED', 'not started: |stopped: |failed(?:: | after | with exit code |$)|could not be rolled back to ');
// Keep's and Copy Keeps' words after a name (ZFSMKeep.php); in their lines a snapshot's name ends at ( or ;, which no name holds, or
// before the sentence that says it stays (zfsmKeepStayed).
define('ZFSM_DIAG_KEEP', '(?<=: |\. )(?:Keep|Copy Keeps) could not |(?<=\. )(?:It stays|They stay)$');
// A copy's words after its name when a check on the array holds it (zfsmReplicateHeld), and when it has the snapshot, or one of its name
// (zfsmReplicaPlanOnto, zfsmReplicaTwinsSaid).
define('ZFSM_DIAG_HELD', '(?<=: )(?:snapshot taken(?:, not sent while |$)|not sent while )|already holds |leaves out$');
// What a Destroy, a Discard Preview or a Lock that failed could not mount again (zfsmMountBack).
define('ZFSM_DIAG_BACK', 'not (?:destroyed|discarded|locked|mounted)$|not mounted while |cannot mount ');
// Schedules' runs: why one leaves a dataset out (zfsmScheduleSkipped; read-only in older logs), when it no longer does (zfsmScheduleSkippedUntil)
// or can't read it, and whose datasets it took; Take Over's log lines, its moves and Keep tags too; copies under a dataset (ZFSMScheduleCopies.php): how many a run copied, a holder it could not make, one in a copy's place; folder copies (ZFSMFolder.php, ZFSMFolderRsync.php, ZFSMFolderVersions.php), two whose copies clash among them (zfsmFolderClashRan, zfsmFolderClashSaid).
define('ZFSM_DIAG_SCHEDULE', 'the same snapshot name as this |not (?:taken|made): |is (?:gone|still there could not be read|Read Only|read-only|mounted legacy|a snapshot preview|set aside by a switch to an older snapshot)(?:\\. |: promoting |$)|has (?:Sanoid or Syncoid snapshots|a Sanoid or Syncoid snapshot taken after Take Over)(?:\\. | *$)|was taken over *$|could not be read(?:: |$)|were kept for you to remove: |(?:and below|only)(?:$|: | on server | not made: | the same snapshot name as | were not copied: )|(?<=: )still running\\. |\\d+ of \\d+ dataset$|could not be (?:made|named): |only holds the copies |is an empty dataset that holds |holds a (?:part-received|stopped) replication |holds dated versions$|below it is mounted(?:, |$)|is no longer (?:Read Only|mounted legacy|a snapshot preview|set aside by a switch)(?: and | *$)|no longer has Sanoid or Syncoid snapshots(?: and | *$)|is taken over again$|can be read again *$|taken over from Sanoid and Syncoid *$|could not (?:all )?be taken over: |was not taken over: |could not be set Read Only: |could not join Keep: |taken over$|is a volume$|has no mountpoint(?:\\. |$)|is mounted outside |is not mounted$|was not (?:copied(?:(?: all through)?: |$)|removed: )|made no new version: |is not complete: |(?<=\\. )(?:Version \\d{4}-|Not copied while a )|and (?=.+ (?:were not copied$|would go into one folder: ))|were not copied$|would go into one folder: |goes into the same folder: |out$|was copied$|(?<=@zfsm-folder-[0-9a-f]{8}: )|and the datasets after it were not copied: ');
// Switch's (ZFSMSwitch.php), Switch back's (ZFSMSwitchBack.php) and Make Permanent's (ZFSMSwitchPermanent.php): their refusals as their runs log them and Promote's of a clone of a snapshot a switch holds, the locks they take (zfsmScheduleCopiesHold), their mount checks, a copy a switch holds or whose mark was not read, one elsewhere using the key a switch unloads, a key it could not unload, a hold or clone on a snapshot Make Permanent or Discard Preview destroys.
// A name's run ends at , ; or (, so a word before one ends with $.
define('ZFSM_DIAG_SWITCH', 'uses the key of |(?<=: )The key of |is (?:locked\\. |in use$|legacy$|none$|an encryption root$|a clone of |inside |set aside$|not set aside by a switch to an older snapshot$|taken$|held$)|has a (?:clone|hold of another tool)$|is part of a switch to an older snapshot(?:$|: | could not be read: )|to -\\d+ is taken$|holds now would move to |is running$|could not be (?:opened$|unloaded$|(?:un)?mounted(?:: |$))|held before its switch is in |would both be named |once switched back: |out of it first$');
define('ZFSM_DIAG_AFTER', ZFSM_DIAG_DONE.'|'.ZFSM_DIAG_FAILED.'|'.ZFSM_DIAG_BACK.'|'.ZFSM_DIAG_KEEP.'|'.ZFSM_DIAG_HELD.'|'.ZFSM_DIAG_SCHEDULE.'|'.ZFSM_DIAG_SWITCH.'|is not inside |is not on this dataset$|is already running$|is running and would miss |is mounted inside the folder of |(?:to [^/\s]+(?: [^/\s]+)*? )?on server |\((?:in full|changes since|carried on)|\| ');
// And after a folder's path: an action's result (zfsmActionLogLines), Convert's fallback to rsync (ZFSMConvert.php) and a nested mount's refusal (backend/ZFSMOperations.php),
// a rename's and a destroy's notes on folder copies (zfsmFolderMoved, zfsmFolderGone), rm's skip of a mount in a Dated version (zfsmFolderVersionsPrune), a rewrite's (ZFSMRewrite.php), what uses a folder or a dataset (zfsmConvertUse, zfsmStopsUse, zfsmSwitchUse), what a container would find empty (zfsmContainersLost).
define('ZFSM_DIAG_FOLDER_AFTER', '[?\'], since it[?\']s on a different device(?:; |$)| succeeded$| failed(?:: |, so rsync copies it: )|; unmount or move it first$|(?: on server \\S+)? from its next run(?:; |, but not |$)|; (?:copies into|its folder is|the dated versions of|this server has|container|VM|process|a computer on the network) |; \(stopped looking |; and \d+ more$|; (?=/[^;]* is open through /mnt/user(?:;|$))| is open through /mnt/user(?:;|$)| started: zfs rewrite | not started: | stopped: the array is stopping| finished: \d+ files? rewritten| failed after \d+ files? rewritten| is already running$| is running and would miss |\. Stop (?:what uses it, then try again|them first)| is not in its place, so ');

// A run's map: its salt, each name's token, each token's shape, and what the collectors told it of this server.
function zfsmDiagNamesStart() {
	$GLOBALS['zfsm_diag_names'] = array('salt' => random_bytes(16), 'tokens' => array(), 'shapes' => array(), 'pools' => array(), 'roots' => array(), 'spaced' => array(), 'words' => array());
}

// The token that stands for $name in this run's files, the same wherever the name is; a token stands for itself.
function zfsmDiagToken($name, $kind = 'name') {
	$names = &$GLOBALS['zfsm_diag_names'];
	$name = (string)$name;
	if ($name === '' || isset($names['shapes'][$name])) return $name;
	if (!isset($names['tokens'][$name])) {
		$hash = hash_hmac('sha256', $name, $names['salt']);
		// Longer when two names share their first digits.
		for ($length = 8; isset($names['shapes'][$kind.'-'.substr($hash, 0, $length)]); $length += 2);
		$names['tokens'][$name] = $kind.'-'.substr($hash, 0, $length);
		$names['shapes'][$names['tokens'][$name]] = zfsmDiagShape($name);
	}
	return $names['tokens'][$name];
}

// What names.txt keeps of a name: the things about it that break code, never the name.
function zfsmDiagShape($name) {
	$valid = preg_match('//u', $name) === 1;
	$shape = array(($valid ? preg_match_all('/./su', $name).' characters, ' : '').strlen($name).' bytes');
	if (!$valid) $shape[] = 'not valid UTF-8';
	elseif (preg_match('/[^\x00-\x7F]/', $name) === 1) $shape[] = 'non-ASCII';
	if (strpos($name, ' ') !== false) $shape[] = substr_count($name, ' ').' space(s)';
	$upper = preg_match('/[A-Z]/', $name) === 1;
	$lower = preg_match('/[a-z]/', $name) === 1;
	$shape[] = $upper && $lower ? 'mixed case' : ($upper ? 'upper case' : ($lower ? 'lower case' : 'no letters'));
	return implode(', ', $shape);
}

function zfsmDiagKnowPool($pool) {
	if (zfsmValidPoolName((string)$pool)) $GLOBALS['zfsm_diag_names']['pools'][(string)$pool] = true;
}

// Every pool this run knows: the ones zpool lists and the ones learned from what the collectors read (zfsmDiagKnowPool).
function zfsmDiagKnownPools() {
	$read = $GLOBALS['zfsm_diag']['pools'] ?? null;
	return $GLOBALS['zfsm_diag_names']['pools'] + (is_array($read) ? $read : array());
}

// A dataset or snapshot a collector read or a setting names: its pool marks where names start in running text, and one with
// a space is known whole, so the words after it are not taken for more of it.
function zfsmDiagKnow($name) {
	$name = (string)$name;
	$parts = preg_split('~[/@#]~', $name);
	// A name with nothing after it is not known to be a pool: a setting can hold any word.
	if (count($parts) > 1) zfsmDiagKnowPool($parts[0]);
	if (strpos($name, ' ') !== false) $GLOBALS['zfsm_diag_names']['spaced'][strstr($name, ' ', true)][$name] = true;
}

// A pool nothing here knows, such as one exported since, is learned only from a line that proves it: a log line with a success and no failure
// (a file left out is one) anywhere, as a name can hold either word, or a zfs or zpool command a debug line says ended well. Other lines' names only end the names before them.
function zfsmDiagLearnPools($log, $debug) {
	foreach (explode("\n", $log) as $line) {
		preg_match_all('~(?<=: |of |to |into )(?!I/O\b|Input/output\b)[A-Za-z][A-Za-z0-9_.:-]*(?=/[A-Za-z0-9])~', $line, $found);
		$proves = preg_match('~ (?:'.ZFSM_DIAG_DONE.')~', $line) === 1 && preg_match('~ (?:'.ZFSM_DIAG_FAILED.'|refused: |\d+ files? or folders? not[:.] )~', $line) === 0;
		array_map($proves ? 'zfsmDiagKnowPool' : 'zfsmDiagKnowRoot', $found[0]);
		// A copy on another server names it so (zfsmReplicaTargetWhere): one removed from remotes.json since is known by that.
		preg_match_all('~ on server \K[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}?(?=[.:,;]?(?:\s|$))~', $line, $servers);
		// And a key line made before a rename names this server's old name (zfsmReplicaConnect).
		preg_match_all('~The key line on \S+ is for \K[A-Za-z0-9][A-Za-z0-9_.:-]{0,63}?(?=, but this server is )~', $line, $old);
		// A host's user, as its lines name it (include/ZFSMReplicaHost.php): one removed from hosts.json since is known by that.
		preg_match_all('~(?:The login shell of |(?:zfs |rsync --)version (?:failed )?as | has no (?:zfs|rsync) that |SSH authorized keys of |zfs allow )\K[A-Za-z_][A-Za-z0-9_.-]{0,31}(?= )~', $line, $users);
		array_map('zfsmDiagKnowWord', array_merge($servers[0], $old[0], array_diff($users[0], array('root'))));
	}
	preg_match_all('~ exit 0 in [0-9.]+ s: (?:zfs|zpool) \K.*$~m', $debug, $commands);
	preg_match_all('~(?<!\S)[A-Za-z][A-Za-z0-9_.:-]*(?=/[A-Za-z0-9])~', implode("\n", $commands[0]), $named);
	array_map('zfsmDiagKnowPool', array_unique($named[0]));
}

// A value its owner or another tool wrote freely, such as a user property's, can name anything, and no path marks it:
// a number, a switch or a ZnapZend plan stays, and anything else becomes a token.
function zfsmDiagFreeValue($value) {
	return preg_match('/^(?:-|on|off|yes|no|true|false|\d+(?:\.\d+)?(?:[KMGTPE]i?B?|B|[smhdwy]|x|%)?|[0-9]+[smhdwy](?:=>[0-9]+[smhdwy])+(?:,[0-9]+[smhdwy](?:=>[0-9]+[smhdwy])+)*)$/D', (string)$value) === 1 ? $value : zfsmDiagToken($value);
}

// A dataset a setting or a finding names, with nothing around it to mark it: each name in it is a token, but for its first
// when that is a pool this run knows (a setting's first word is no proof of a pool).
function zfsmDiagNamed($name) {
	$parts = explode('/', (string)$name, 2);
	$pool = isset(zfsmDiagKnownPools()[$parts[0]]) ? $parts[0] : zfsmDiagToken($parts[0]);
	$rest = isset($parts[1]) ? zfsmDiagNameTokens('/'.$parts[1]) : '';
	return $rest === null ? zfsmDiagToken($name) : $pool.$rest;
}

// The first word of a dataset a setting names on no pool this run knows: found as a pool is, and a token (zfsmDiagNamed).
function zfsmDiagKnowRoot($root) {
	if ((string)$root !== '') $GLOBALS['zfsm_diag_names']['roots'][(string)$root] = true;
}

// A name with no path to mark it, such as another server's: it becomes a token wherever it stands as a word.
function zfsmDiagKnowWord($word) {
	if (trim((string)$word) !== '') $GLOBALS['zfsm_diag_names']['words'][trim((string)$word)] = true;
}

// This server's name, as it is set and as Unraid writes it in file names.
function zfsmDiagKnowServer($name) {
	array_map('zfsmDiagKnowWord', array((string)$name, strtolower((string)$name)));
}

// An alternation of $list's strings for a pattern, the longest first; one that matches nothing when the list is empty.
function zfsmDiagAnyOf($list) {
	usort($list, function($left, $right) { return strlen($right) <=> strlen($left); });
	return $list ? implode('|', array_map(function($one) { return preg_quote($one, '~'); }, $list)) : '(?!)';
}

// Everything the rewrite looks for, in one pattern, so that what one rule wrote is never read by another.
function zfsmDiagNamePattern() {
	$names = &$GLOBALS['zfsm_diag_names'];
	if (!isset($names['pattern'])) {
		$names['pool'] = zfsmDiagAnyOf(array_map('strval', array_keys(zfsmDiagKnownPools())));
		$names['root'] = zfsmDiagAnyOf(array_map('strval', array_keys(array_diff_key($names['roots'], zfsmDiagKnownPools()))));
		$names['files'] = array_flip(array_column(zfsmDiagCollectors(), 0));
		// The paths the collectors list are the plugin's own: path => whether what its name starts, and what is under it, are too.
		// That holds for a path with the plugin's name in it; another folder Unraid shares with everyone covers only itself.
		$names['own'] = array();
		foreach (array_merge(array_keys(zfsmDiagNotCollected()), ...array_column(zfsmDiagCollectors(), 3)) as $path) $names['own'][] = zfsmStatePath(strstr($path.'*', '*', true));
		// A key runs to its END line; one whose end was cut off is the rest of its line and the lines of key text after it, no more.
		$names['pattern'] = '~(?<secret>-----BEGIN [A-Z0-9 ]*PRIVATE KEY-----(?:[A-Za-z0-9+/=\s;]*-----END [A-Z0-9 ]*PRIVATE KEY-----|[^\r\n]*(?:\r?\n[A-Za-z0-9+/=]{16,}(?=\r?\n|\z))*))'
			// A resume token names its snapshot to anyone who asks zfs: matched by its own shape, after -t in any form or alone.
			.'|(?<resume>(?<![0-9a-f-])\d+-[0-9a-f]+-[0-9a-f]+-[0-9a-f]{16,})'
			.'|(?<key>\b(?:ssh-(?:ed25519|rsa|dss)|ecdsa-sha2-[\w-]+|sk-[\w-]+@openssh\.com)[ \t]+(?<blob>AAAA[0-9A-Za-z+/]+=*))'
			.'|(?<query>(?<=[\w/.])\?[\w%.-]+=[^\s"\'<>]*|\b(?:host|referrer|server): ?(?:"[^"]*"|[^\s,]*))'
			// Any verb, receive-zstd's too: a refusal quotes whatever the sender asked.
			.'|(?<request>zfsm-replica 1 [a-z][a-z-]* )(?<hex>[0-9a-f]{2,}(?: [0-9a-f]{2,}(?!\w))*)'
			.'|(?<since>(?<=changes since )[^)\t\r\n]+)'
			// A copy on another server is one name inside its area, with nothing to mark it (zfsmReplicaTargetWhere, zfsmReplicatePlan).
			.'|(?<bare>(?<= to )[^\s/][^/\r\n]*?(?= on server )|(?<=one name with no slash, such as )[^\s/][^/\r\n]*?(?=[\r\n]|\z))'
			.'|(?<fingerprint>'.ZFSM_DIAG_FINGERPRINT.')'
			// A path starts after a colon (failed:/mnt/...) and after file://; not inside a link's //, nor at an IPv6 prefix (fe80::/10).
			.'|(?<path>(?:(?<![A-Za-z0-9_./-]|::)|(?<=file://))/(?=[^/\s])|(?<![A-Za-z0-9_./-])(?:'.$names['pool'].'|'.$names['root'].')(?=[/@#]))'
			.'|(?<word>(?<![A-Za-z0-9_.-])(?:'.zfsmDiagAnyOf(array_map('strval', array_keys($names['words']))).')(?![A-Za-z0-9_-]))'
			.'|(?<host>(?<![\w.+-])(?!feature@|unsupported@)[\w.+-]+@[\w-]+(?:\.[\w-]+)*(?::[^\s"\',]+)?)'
			.'|(?<ip>(?<![\w.])\d{1,3}(?:\.\d{1,3}){3}(?![\w]|\.\d)|(?<![\w:.])(?:(?:[0-9A-Fa-f]{1,4}:){7}[0-9A-Fa-f]{1,4}|[0-9A-Fa-f:]*::[0-9A-Fa-f:.]*)(?![\w:]))~s';
	}
	return $names['pattern'];
}

// $text with every name, address, host and key in it replaced; null when it could not be searched, and then it must not be kept.
// $ends: what ends a folder's path in $text: a tab or a line feed in a file's tab-separated rows (a name can hold a carriage return), a line break in running text
// (zfsmDiagAnonRunning, the only caller that passes it; zfsmDiagFolderEnd ends it sooner there), nothing in a JSON value that is a path itself (zfsmDiagAnonValue).
function zfsmDiagAnonText($text, $ends = "\t\n") {
	$pattern = zfsmDiagNamePattern();
	$clean = '';
	for ($at = 0; ($found = preg_match($pattern, $text, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $at)) === 1; $at = $end) {
		list($put, $end) = zfsmDiagAnonMatch($text, $match, $ends);
		// A name whose tokens could not be made is not written at all.
		if ($put === null) return null;
		$clean .= substr($text, $at, $match[0][1] - $at).$put;
	}
	return $found === 0 ? $clean.substr($text, $at) : null;
}

// What one find becomes, and where the search goes on: [its replacement, the offset after what it stands for].
function zfsmDiagAnonMatch($text, $match, $ends = "\t\n") {
	list($found, $at) = $match[0];
	$end = $at + strlen($found);
	if ($match['path'][0] !== null) return zfsmDiagAnonPath($text, $at, $ends);
	if ($match['secret'][0] !== null) return array('(a private key, left out)', $end);
	if ($match['fingerprint'][0] !== null) return array($found, $end);
	if ($match['resume'][0] !== null) return array('(a resume token, left out)', $end);
	if ($match['key'][0] !== null) return array('(a key, SHA256:'.rtrim(base64_encode(hash('sha256', (string)base64_decode($match['blob'][0]), true)), '=').')', $end);
	if ($match['query'][0] !== null) return array(($found[0] === '?' ? '?' : explode(':', $found, 2)[0].': ').'(left out)', $end);
	// A request names its dataset, and a clone's origin, as hex (include/ZFSMReplicaServe.php), of any pool; a log line may hold only the first of it.
	if ($match['hex'][0] !== null) {
		$names = array_map(function($hex) {
			$name = (string)hex2bin(substr($hex, 0, strlen($hex) & ~1));
			$pool = strcspn($name, '/@#');
			return substr($name, 0, $pool).zfsmDiagNameTokens((string)substr($name, $pool));
		}, explode(' ', $match['hex'][0]));
		return array($match['request'][0].'(as hex) '.implode(' ', $names), $end);
	}
	// The plugin writes the snapshot's short name there, with nothing to mark it (zfsmReplicaShortName).
	if ($match['since'][0] !== null || $match['bare'][0] !== null) return array(zfsmDiagToken($found), $end);
	if ($match['word'][0] !== null) return array(zfsmDiagToken($found), $end);
	if ($match['host'][0] !== null) return array(zfsmDiagToken($found, 'host'), $end);
	// Sentence punctuation after an address is not part of it; what is no address stays as it is.
	for ($ip = $found; $ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) === false && strpos('.:', substr($ip, -1)) !== false; $ip = substr($ip, 0, -1));
	return filter_var($ip, FILTER_VALIDATE_IP) === false ? array($found, $end) : array(zfsmDiagToken($ip, 'ip').substr($found, strlen($ip)), $end);
}

// A path at $at, each name in it a token. A system path keeps the system's own folders (zfsmDiagSystemPath). A dataset's pool stays, and its names end where ZFS's few characters do.
// A folder's name may hold any character: its path runs to the first of $ends (zfsmDiagAnonText) or the text's end, in running text sooner where zfsmDiagFolderEnd says.
function zfsmDiagAnonPath($text, $at, $ends = "\t\n") {
	$names = &$GLOBALS['zfsm_diag_names'];
	$run = (string)substr($text, $at, strcspn($text, $ends, $at));
	$field = strpos($ends, "\t") !== false || $ends === '';
	// A path, whole: in a field (a row's, a JSON value's) the whole field, in running text up to its first space
	// (zfsmDiagAnonRunning's second net takes the words after it).
	$whole = rtrim($field ? $run : substr($run, 0, strcspn($run, ' ')), ':,;');
	if (preg_match('~^/(?:'.ZFSM_DIAG_SYSTEM.')(?=[/\s]|$)~', $run, $system) === 1) {
		// In running text a system path ends with its plain names, before a full stop; in a field, before a page's query (the query rule's).
		$path = $field ? preg_replace('~\?[\w%.-]+=.*~s', '', $whole) : rtrim(substr($run, 0, strspn($run, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.+-/')), '.');
		return array(zfsmDiagSystemPath($system[0], substr($path, strlen($system[0]))), $at + strlen($path));
	}
	// One of the plugin's own paths stays whole. Any other path under a shared top folder is a folder's, names and all.
	if (zfsmDiagOwnName($whole)) return array($whole, $at + strlen($whole));
	foreach ($names['own'] as $own) {
		// A listed path itself, or a log of it that was turned over (syslog.1): what is in or beside it is not, unless zfsmDiagOwnName says so.
		if ($whole === $own || preg_match('/^'.preg_quote($own, '/').'\.\d+$/D', $whole) === 1) {
			return array($whole, $at + strlen($whole));
		}
	}
	$kept = array('');
	if ($run[0] === '/') {
		preg_match('~^/(?:mnt|dev/zvol)(?=[/\s]|$)(?:/(?:'.$names['pool'].'|'.ZFSM_DIAG_MOUNTS.')(?=[/\s;]|\. |$))?|^/(?:'.ZFSM_DIAG_SHARED.')(?=[/\s]|$)|^~', $run, $kept);
		// PHP ends an error with where it was raised: that is no part of the folder's name.
		$name = preg_replace('~ in /usr/local/emhttp/\S+ on line \d+$~', '', $run);
		// <path> failed: <why> and <path> succeeded: the why stays, and both lines name the folder by one token.
		if (!$field) $name = substr($name, 0, zfsmDiagFolderEnd($name, $at > 0 ? $text[$at - 1] : ''));
	} else {
		// A pool's name stays; a setting's first word on no pool is a token in its place: [what it is, what is written].
		if (preg_match('~^(?:'.$names['pool'].')(?=[/@#])~', $run, $kept) !== 1 && preg_match('~^(?:'.$names['root'].')(?=[/@#])~', $run, $root) === 1) $kept = array($root[0], zfsmDiagToken($root[0]));
		$chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_.:%- /@#';
		$length = strspn($run, $chars);
		// zfs and the plugin write a dataset's snapshots as one list, tank/data@a,b,c.
		while (strpos(substr($run, 0, $length), '@') !== false && preg_match('~\G,[A-Za-z0-9_.:%-]~', $run, $more, 0, $length) === 1) $length += 1 + strspn($run, $chars, $length + 1);
		$run = substr($run, 0, $length);
		// One in quotes, as zfs and Take Over write it (the plugin's log writes a quote as ?), runs whole to where the name's characters end.
		$quoted = $at > 0 && in_array($text[$at - 1], array("'", '?'), true);
		// Punctuation and spaces that end a sentence, not a name.
		$name = $quoted ? $run : rtrim(substr($run, 0, zfsmDiagNameEnd($run)), '.: ');
		if (strlen($name) < strlen($kept[0])) $name = $kept[0];
		// One of this run's own files, where a pool is named as their folder is.
		if (isset($names['files'][$name])) return array($name, $at + strlen($name));
	}
	$tokens = zfsmDiagNameTokens((string)substr($name, strlen($kept[0])));
	return array($tokens === null ? null : ($kept[1] ?? $kept[0]).$tokens, $at + strlen($name));
}

// Whether $path is one the plugin makes in its own places, whole: a run's work folder and its files, a job's folder and its locks,
// the plugin's lock and alert state, a package record, its files on the flash drive. Nothing else in or beside them is its own.
function zfsmDiagOwnName($path) {
	$jobs = '(?:rewrite|convert|replicate|replica-serve|replica-send|schedule|diagnostics)(?:/(?:(?:\d+(?:\.\d+)?|pack|run|start|settings|[0-9a-f]{8}|[0-9a-f]{32})\.lock|state\.json(?:\.tmp)?|[0-9a-f]{8}\.json|browser\.json|ssh-[0-9a-f]{12}(?:/(?:id_ed25519|known_hosts|cm))?))?';
	// zfsmJobDir('') is /var/run/zfs.master. but in a test: listed after it, the fuller entry wins where they are one.
	$names = array(
		zfsmStatePath('/tmp/zfs.master-diag.') => '[0-9a-f]{16}(?:/(?:(?:plugin|zfs)/[a-z0-9._-]+|unraid/(?:context|diagnostics)\.txt|(?:names|README|collectors|summary)\.txt))?',
		zfsmJobDir('') => $jobs,
		zfsmStatePath('/var/run/zfs.master.') => '(?:lock|alerts\.json(?:\.lock)?|'.$jobs.')',
		zfsmStatePath(rtrim('/var/log/packages/zfs.master-*', '*')) => '\d[\d.]*-[a-z0-9_]+-\d\w*',
		zfsmStatePath('/boot/config/plugins/zfs.master') => '/(?:zfs\.master\.cfg|alerts\.cron|schedules\.(?:json|cron)|zfs\.master-\d[\w.-]*\.t[gx]z|ssh(?:/(?:id_ed25519(?:\.pub)?|(?:remotes|hosts)\.json|new-[0-9a-f]{8}(?:\.pub)?))?)');
	foreach ($names as $prefix => $name) {
		if (preg_match('~^'.preg_quote($prefix, '~').$name.'$~D', $path) === 1) return true;
	}
	return false;
}

// A path under a system folder: the folders on the way to one of the system's own paths (zfsmDiagSystemKnown) stay; the first name off
// that way and each after it is a token, as a dataset can be mounted there too (mountpoint=/usr/local/x). null when the list could not be made.
function zfsmDiagSystemPath($top, $rest) {
	$known = zfsmDiagSystemKnown();
	if ($known === null) return null;
	for ($kept = $top; preg_match('~^/([^/]+)~', $rest, $name) === 1 && isset($known[$kept.$name[0]]); $rest = substr($rest, strlen($name[0]))) $kept .= $name[0];
	$tokens = zfsmDiagNameTokens($rest);
	return $tokens === null ? null : $kept.$tokens;
}

// The system paths the plugin uses, with the folders on the way to each: tests/diagnostics_bundle_test.php checks every one its code
// names is here. null when the plugin's files could not be listed or read.
function zfsmDiagSystemKnown() {
	static $known = null;
	if ($known !== null) return $known ?: null;
	$known = false;
	$files = zfsmDiagPluginFiles();
	if ($files === null) return null;
	$web = array('webGui/include/Helpers.php', 'webGui/include/publish.php', 'webGui/scripts/diagnostics', 'webGui/javascript/dynamix.js', 'webGui/javascript/jquery.filetree.js', 'webGui/styles/default-base.css',
		'webGui/styles/default-color-palette.css', 'webGui/styles/default-fonts.css', 'webGui/styles/default-popup.css', 'webGui/styles/font-awesome.css', 'webGui/styles/jquery.filetree.css', 'plugins/dynamix/scripts/notify');
	foreach (array('black', 'white', 'azure', 'gray') as $theme) $web[] = 'webGui/styles/themes/'.$theme.'.css';
	foreach ($files as $file) $web[] = 'plugins/zfs.master/'.$file;
	$paths = array('/dev/null', '/proc/self/mounts', '/proc/self/mountinfo', '/proc/self/ns/mnt', '/proc/locks', '/proc/uptime', '/sys/module/zfs/version',
		'/sys/module/zfs/parameters/zfs_bclone_enabled', '/sys/class/block', '/sys/kernel/config/target/core', '/usr/share/zfs/compatibility.d', '/dev/disk/by-id', '/dev/disk/by-uuid', '/dev/disk/by-partuuid', '/dev/disk/by-path', '/dev/mapper',
		'/usr/local/sbin/update_cron', '/usr/local/emhttp/plugins/user.scripts');
	foreach ($web as $file) array_push($paths, '/usr/local/emhttp/'.$file, '/'.$file);
	foreach (array('/usr/local/sbin', '/usr/sbin', '/sbin', '/usr/local/bin', '/usr/bin', '/bin') as $folder) {
		foreach (array('zfs', 'zpool', 'php', 'timeout', 'rsync', 'ssh', 'zip', 'cp', 'rm', 'rmdir', 'setsid', 'ps', 'sh', 'bash') as $program) $paths[] = $folder.'/'.$program;
	}
	$read = array_merge(array_keys(zfsmDiagNotCollected()), ...array_column(zfsmDiagCollectors(), 3));
	$set = array();
	foreach (array_merge($paths, $read) as $path) for ($at = rtrim($path, '/*'); $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) $set[$at] = true;
	return $known = $set;
}

// The part of a path after what stays, each name in it a token.
function zfsmDiagNameTokens($rest) {
	return preg_replace_callback('~[^/@#,]+~', function($part) { return $part[0] === '.' || $part[0] === '..' ? $part[0] : zfsmDiagToken($part[0]); }, $rest);
}

// Where a dataset's name ends in $run: after a known name with spaces; else at the first space before the plugin's own words or another
// path; else at the run's end, as a name can hold spaces. No user@host: a snapshot of a name with spaces reads so.
function zfsmDiagNameEnd($run) {
	$names = &$GLOBALS['zfsm_diag_names'];
	$first = strstr($run, ' ', true);
	if ($first === false) return strlen($run);
	$from = 0;
	// The longest known name with spaces that $run starts with: they are kept by the text before their first space.
	foreach ($names['spaced'][$first] ?? array() as $known => $is) {
		$known = (string)$known;
		$next = (string)substr($run, strlen($known), 1);
		if (strlen($known) > $from && strncmp($run, $known, strlen($known)) === 0 && ($next === '' || strpos(' /@#,', $next) !== false)) $from = strlen($known);
	}
	$after = '~\G (?:'.ZFSM_DIAG_AFTER.'|(?:(?:to|into|from|and) )?(?:/[^/\s]|(?:'.$names['pool'].'|'.$names['root'].')[/@#])| *$)~';
	for ($space = strpos($run, ' ', $from); $space !== false; $space = strpos($run, ' ', $space + 1)) {
		if (preg_match($after, $run, $unused, 0, $space) === 1) return $space;
	}
	return strlen($run);
}

// Where a folder's name ends in running text: at the quote that opened it, where a colon follows (rmdir: failed to remove '<path>': ...;
// the plugin's log writes a quote as ?); else before what the plugin's log lines put after it; else at the run's end.
function zfsmDiagFolderEnd($run, $before) {
	$closed = in_array($before, array("'", '"', '?'), true) ? strpos($run, $before.':') : false;
	if ($closed !== false) return $closed;
	return preg_match('~(?:'.ZFSM_DIAG_FOLDER_AFTER.')~', $run, $after, PREG_OFFSET_CAPTURE) === 1 ? $after[0][1] : strlen($run);
}

// A JSON file's text with the names in its keys and values replaced; text that is no JSON is rewritten as text, its \/ read as /.
// null when a string in it could not be searched.
function zfsmDiagAnonJson($text) {
	$data = json_decode($text, true);
	if ($data === null && trim($text) !== 'null') return zfsmDiagAnonText(str_replace('\\/', '/', $text));
	$failed = false;
	$clean = zfsmDiagAnonValue($data, $failed);
	return $failed ? null : zfsmJson($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

// A decoded JSON value with the strings in it rewritten, keys too. A key with a colon in it is a user property's name, as the Main
// tab's read gives them (zfsmDiagPropertyName), and the text under it that property's value (zfsmDiagFreeValue).
function zfsmDiagAnonValue($value, &$failed, $free = false) {
	if (is_string($value)) {
		// A value that stays as a number can still be an address.
		// A path that is the whole value runs to its end; a value with a space or a tab is running text; any other is one field.
		$value = $free ? zfsmDiagFreeValue($value) : $value;
		$clean = $value !== '' && $value[0] === '/' ? zfsmDiagAnonText($value, '') : (strpbrk($value, " \t") !== false ? zfsmDiagAnonRunning($value) : zfsmDiagAnonText($value));
		$failed = $failed || $clean === null;
		return $clean;
	}
	if (!is_array($value)) return $value;
	$clean = array();
	foreach ($value as $key => $inner) {
		$user = is_string($key) && strpos($key, ':') !== false;
		// A dataset's name can hold a colon too: that one is a path, for the rules.
		$named = $user && strpbrk($key, '/@') === false ? zfsmDiagPropertyName($key) : $key;
		$clean[is_string($named) ? zfsmDiagAnonValue($named, $failed) : $named] = zfsmDiagAnonValue($inner, $failed, $user);
	}
	return $clean;
}

// names.txt: each token and the shape of the name it stands for.
function zfsmDiagNamesTable() {
	$text = "token\tthe shape of the name it stands for\n";
	foreach ($GLOBALS['zfsm_diag_names']['shapes'] as $token => $shape) $text .= $token."\t".$shape."\n";
	return $text;
}
