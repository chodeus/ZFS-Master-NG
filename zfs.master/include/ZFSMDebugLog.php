<?php
// Debug Log (Settings): lines of their own beside the plugin's log (include/ZFSMLog.php).

// Debug Log's lines have a file of their own under the same ceiling, so they never push the plugin's other lines out.
function zfsmDebugFile() {
	return zfsmStatePath('/var/log/zfs.master.debug.log');
}

// Whether Debug Log is on, from the saved settings by loadConfig's own rule, read once for each run.
function zfsmDebugOn() {
	if (!isset($GLOBALS['zfsm_debug'])) $GLOBALS['zfsm_debug'] = zfsmSavedConfig()['debug_log'] === 1;
	return $GLOBALS['zfsm_debug'];
}

function zfsmDebug($message) {
	if (zfsmDebugOn()) zfsmLogKeep(zfsmSafeText($message), LOG_DEBUG, zfsmDebugFile());
}

// A command the plugin ran, for the debug log: how it ended and how long it took first, the result cut to 200 bytes so a long one
// leaves room for the command (zfsmSafeText cuts a line at 500).
// The time is taken before the setting is read: the first command of a run would carry that read.
function zfsmDebugCommand($command, $args, $result, $began) {
	$seconds = number_format(microtime(true) - $began, 3, '.', '');
	if (!zfsmDebugOn()) return;
	// A notification's message may hold what a schedule's command printed (zfsmScheduleCommandWrong).
	$message = basename((string)$command) === 'notify' ? array_search('-m', $args, true) : false;
	if ($message !== false) $args[$message + 1] = '(left out)';
	// Only a note's own argument goes here, or a note request's note; zfsmCommandShown still hides them all when another one needs it.
	$args = array_map(function($arg) { return strpos((string)$arg, 'zfs.master:note=') === 0 ? 'zfs.master:note (left out)' : zfsmNoteLeftOut((string)$arg); }, (array)$args);
	$line = substr($result, 0, 200).' in '.$seconds.' s: '.zfsmCommandShown(basename((string)$command).' '.implode(' ', $args));
	zfsmLogKeep(zfsmSafeText($line), LOG_DEBUG, zfsmDebugFile());
}

// $text with the note of a note request to another server's checker (zfsmReplicaRequest) left out, its snapshot kept.
function zfsmNoteLeftOut($text) {
	return preg_replace('/(\bzfsm-replica 1 note \S*) \S.*/s', '$1 (note left out)', $text);
}

// A command line as the plugin shows it: rsync's arguments, and those of any command that loads a key, names where one is kept
// (keylocation=prompt names none) or holds a snapshot note's text, are left out, whatever wraps it and across line breaks.
function zfsmCommandShown($line) {
	if (preg_match('#^(\S*/)?rsync(\s|$)#', $line) === 1) return 'rsync (its arguments are left out)';
	if (preg_match('#\bload-key\b|(?i:keylocation)=(?!prompt(?:\s|$))|zfs\.master:note=#', $line) !== 1) return $line;
	// Only zfs and zpool keep their subcommand: any other command's next word is an argument.
	return preg_replace('#^(?:\S*/)?((?:zfs|zpool)\s+[a-z][a-z-]*|\S+).*#s', '$1', $line).' (its arguments are left out)';
}
