<?php
// Notifications, through Unraid's notify script: one about a problem that has a section on the wiki's Warnings page links to it (View).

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
	'/The snapshot it carries on from could not be held: |Whether it can carry on from where it stopped could not be read/' => 'a-stopped-replication-that-cant-carry-on',
	'/(?:Keep|Keep Replicas|Copy Keeps) could not (?:remove |read the snapshots of )/' => 'keep-could-not-remove-a-snapshot',
	'/A hold for this copy may still be on /' => 'a-hold-is-still-on-snapshots',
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

// Whether Unraid's notify script took the notification. The link mirrors zfsmGuideLink (frontend/ZFSMForm.js).
function zfsnotify($subject, $description, $message, $type = 'normal') {
	$notify = ($GLOBALS['docroot'] ?? '/usr/local/emhttp').'/plugins/dynamix/scripts/notify';
	$args = array('-e', 'ZFS Master NG', '-s', $subject, '-d', $description, '-m', (string)$message, '-i', $type);
	$guide = zfsmNotifyGuide($subject, $description);
	if ($guide !== '') array_push($args, '-l', 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#'.$guide);
	return (runProcess($notify, $args)['code'] ?? 1) === 0;
}

// Plain text: notification agents such as Discord and email show HTML tags as typed.
function zfsmNotifyAnswer($title, $answer, $success_text, $failed_text) {
	if ($answer['succeeded']) zfsnotify($title, $success_text.': '.implode(', ', array_keys($answer['succeeded'])), '', 'normal');
	if ($answer['failed']) zfsnotify($title, $failed_text.': '.implodeWithKeys('; ', $answer['failed']), '', 'warning');
}
