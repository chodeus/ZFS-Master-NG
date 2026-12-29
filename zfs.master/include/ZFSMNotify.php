<?php
// Notifications, through Unraid's notify script: a warning or alert about a problem that has a section on the wiki's Warnings page links to it (View).

// Each problem's words in a notification, and its section; notify_guide_test checks each, and each test that sends one its link.
// ^ and $ hold a title to its own line.
define('ZFSM_NOTIFY_GUIDES', array(
	'/^ZFS pool \S+ is not imported$/m' => 'pool-not-imported',
	'/^ZFS pool \S+ (?:has errors|is [A-Z]+)$/m' => 'pool-has-errors',
	'/^Snapshots are out of date$/m' => 'snapshots-are-out-of-date',
	'/^ZFS Master NG could not read (?:pool health|snapshots)$/m' => 'pool-health-could-not-be-read',
	'/another replication of this dataset was still running/' => 'another-replication-was-still-running',
	'/the run before is still going[^.]*\. This run was skipped/' => 'the-run-before-is-still-going',
	'/The bookmark for the next run could not be made: /' => 'no-bookmark-for-the-next-run',
	'/The copy still has the mark of the empty dataset it replaced: /' => 'the-copy-still-has-the-holder-mark',
	'/The snapshot it carries on from could not be held: |Whether it can carry on from where it stopped could not be read| holds a part-received replication that can.t be resumed | holds a stopped replication that can.t carry on: /' => 'a-stopped-replication-that-cant-carry-on',
	'/(?:Keep|Keep Replicas|Copy Keeps) could not (?:remove |read the snapshots of )/' => 'keep-could-not-remove-a-snapshot',
	'/A hold for this copy may still be on /' => 'a-hold-is-still-on-snapshots',
	// A Replicate Every Dataset run's line when a part follows its count: one link for all its parts.
	'/^Scheduled copies under [^\n]*? dataset\(s\) copied(?:, \d+ left out by Leave Out)?\. /m' => 'scheduled-copies',
	'/ could not be read as a list of schedules\. No schedule runs /' => 'the-schedules-file-cant-be-read',
	'/ is an empty dataset that holds the copies below it\. /' => 'an-empty-dataset-holds-the-copies-below-it',
	'/ has been modified\. The copy changed after its newest snapshot/' => 'the-copy-changed-after-its-newest-snapshot',
	'/^Rewrite of [^\n]+? rewritten, \d+ files? or folders? not[:.] /m' => 'files-not-rewritten',
	// Replicate's refusals that its dialog guides (zfsmReplicaRefusal); replicate_test checks each against its guide.
	'/This server has no key yet, or its RAM copy could not be made/' => 'no-key-or-the-key-could-not-be-used',
	'/This server does not accept replicas from this key/' => 'copies-not-accepted',
	'/ must keep [^\n]*?, so nothing replicated into it mounts or runs/' => 'the-copies-dataset-was-changed',
	'/The names are too long for the bookmark that keeps the next replication incremental/' => 'names-too-long',
	'/ holds a part-received replication of [^\n]+?, not of this dataset/' => 'a-stopped-replication-of-another-dataset',
	'/ is not on this dataset, so [^\n]*? can.t be updated without destroying it/' => 'the-copy-no-longer-matches',
	'/ already holds [^\n]+?, which is newer than /' => 'the-copy-holds-a-newer-snapshot',
	'/ already exists and holds no snapshot/' => 'the-name-is-taken',
	'/: a server with ZFS Master NG rolls back nothing it is sent, so roll it back there/' => 'roll-a-copy-back-on-its-server',
));

// The section of the problem named first in the notification ($subject, then $description), as its first problem leads; '' for none.
function zfsmNotifyGuide($subject, $description) {
	$text = $subject."\n".$description;
	$guide = '';
	$first = strlen($text);
	foreach (ZFSM_NOTIFY_GUIDES as $words => $section) {
		if (preg_match($words, $text, $found, PREG_OFFSET_CAPTURE) === 1 && $found[0][1] < $first) list($guide, $first) = array($section, $found[0][1]);
	}
	return $guide;
}

// zfsmNotifySend for a run that the next one carries on: one an array stop ends (zfsmJobsStop) only logs.
function zfsnotify($subject, $description, $message, $type = 'normal', $guide = null) {
	return !zfsmJobStopping() && zfsmNotifySend($subject, $description, $message, $type, $guide);
}

// Whether Unraid's notify script took the notification. The link mirrors zfsmGuideLink (frontend/ZFSMForm.js); $guide: the text it goes by, else $description.
function zfsmNotifySend($subject, $description, $message, $type, $guide = null) {
	$notify = ($GLOBALS['docroot'] ?? '/usr/local/emhttp').'/plugins/dynamix/scripts/notify';
	list($said, $more) = zfsmNotifyUncut(zfsmNotifyTyped($description), zfsmNotifyTyped((string)$message));
	$args = array('-e', 'ZFS Master NG', '-s', $subject, '-d', $said, '-m', $more, '-i', $type);
	$section = $type === 'normal' ? '' : zfsmNotifyGuide($subject, $guide ?? $description);
	if ($section !== '') array_push($args, '-l', 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#'.$section);
	return (runProcess($notify, $args)['code'] ?? 1) === 0;
}

// $text as every agent takes it. Discord's from before Unraid 7.2, which stays after an upgrade, puts it in JSON as it is, and Discord drops one that
// breaks. Unraid before 7.2 shows it as HTML, so no < or > goes in. Line breaks are typed, as Unraid's own are; a name typed for a shell (zfsmReplicaHostTyped) goes in quotes.
function zfsmNotifyTyped($text) {
	$text = preg_replace_callback('~[\w.:/-]*(?:\\\\ [\w.:/-]*)+(?<![.:])~', function($name) { return "'".str_replace('\\ ', ' ', $name[0])."'"; }, $text);
	return preg_replace('/[\x00-\x1F\x7F]/', '?', strtr($text, array('\\' => '?', '<' => '?', '>' => '?', '"' => "'", "\t" => ' ', "\n" => '\n')));
}

// Both with no typed line break where that agent cuts what it shows, every 1024 characters of $description, a blank line and $message: half a break
// would break its JSON too. A cut in the blank line puts the space at the end of $description.
function zfsmNotifyUncut($description, $message) {
	for ($cut = 1024; $cut < strlen($all = $description.'\n\n'.$message); $cut += 1024) {
		if (substr($all, $cut - 1, 2) !== '\n') continue;
		$in = $cut - 1 - strlen($description.'\n\n');
		if ($in < 0) $description = substr_replace($description, ' ', $cut - 1, 0);
		else $message = substr_replace($message, ' ', $in, 0);
	}
	return array($description, $message);
}

// $text in a notification: as zfsmSafeText has it, but with its apostrophes, and one over 500 characters ends at a word and with [...], as callers
// add a full stop, or take those at its end off. A space zfsmReplicaHostTyped escaped ends no word.
function zfsmNotifyText($text) {
	$text = preg_replace('/[^\x20-\x7E]|[<>&"]/', '?', zfsmOneLine($text));
	if (strlen($text) <= 500) return $text;
	return (preg_match('/^.*[^\\\\](?= )/', substr($text, 0, 495), $words) === 1 ? $words[0] : substr($text, 0, 494)).' [...]';
}

// Plain text: notification agents such as Discord and email show HTML tags as typed.
function zfsmNotifyAnswer($title, $answer, $success_text, $failed_text) {
	if ($answer['succeeded']) zfsnotify($title, $success_text.': '.implode(', ', array_keys($answer['succeeded'])), '', 'normal');
	if ($answer['failed']) zfsnotify($title, $failed_text.': '.implodeWithKeys('; ', $answer['failed']), '', 'warning');
}
