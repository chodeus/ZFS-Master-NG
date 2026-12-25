<?php
// What a run of copies under a dataset (ZFSMScheduleCopies.php) says: its line in the log, and its notification.

// A run's line: how many it copied and left out ($left: zfsmScheduleLeaveOutRan's), its $reasons, the first news, the first problems.
function zfsmScheduleCopiesSaid($under, $made, $left, $reasons, $problems, $news = array()) {
	// The reasons before the problems, which the log's cut can drop (zfsmSafeText).
	return implode('. ', array_merge(array('Scheduled copies under '.$under.': '.$made.' dataset(s) copied'.$left), $reasons, $news ? array(zfsmKeepFirst($news)) : array(), $problems ? array(zfsmKeepFirst($problems)) : array()));
}

// Why a run did not copy some datasets, a sentence for each reason: those left out, those a switch holds, those waiting for their parent's
// copy and the datasets whose Take Over they wait for, those held (zfsmArrayHold), the datasets not read.
function zfsmScheduleCopiesReasons($again, $long, $waiting, $awaited, $held, $unread, $switched) {
	// After the switched ones when each that waits is one of them. The diagnostics hide its names: a new wording needs diagnostics_bundle_test.
	$over = $awaited ? '; waiting for Take Over: '.zfsmKeepFirst($awaited, ', ') : '';
	return array_values(array_filter(array(
		substr(zfsmScheduleTakenBeforeSaid($again), 2),
		$switched ? 'Not copied while part of a switch to an older snapshot, until each is switched back or made permanent '.zfsmScheduleNamesSaid($switched).($waiting ? '' : $over) : '',
		$long ? 'Left out, because the names of each and its copy are too long for a bookmark '.zfsmScheduleNamesSaid($long) : '',
		$waiting ? 'Not copied yet, because the copy of the dataset above each is missing '.zfsmScheduleNamesSaid($waiting).$over : '',
		$held ? 'Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes '.zfsmScheduleNamesSaid($held) : '',
		$unread !== '' ? 'Not every dataset could be read: '.$unread : ''), 'strlen'));
}

// Of $ran, each array(a dataset, whether it was copied, what zfsmScheduleCopiesOne said, its line): the datasets copied, those of them with a
// problem, those whose copy was rolled back, the problems, the news (a rollback in a run that worked), a notification's lines, problems first.
function zfsmScheduleCopiesTold($ran) {
	$copied = $wrong = $rolled = $problems = $news = $lines = $good = array();
	foreach ($ran as list($zdataset, $made, $said, $line)) {
		$problem = !$made || $said[1] !== 'normal';
		if ($made) $copied[] = $zdataset;
		if ($made && $problem) $wrong[] = $zdataset;
		if ($said[2]) $rolled[] = $zdataset;
		if ($problem) {
			$problems[] = $said[0];
			$lines[] = $line;
		} elseif ($said[2]) {
			$news[] = $said[0];
			$good[] = $line;
		}
	}
	return array($copied, $wrong, $rolled, $problems, $news, array_merge($lines, $good));
}

// A run's notification (zfsmScheduleNotice). Its short text, all that Unraid's page and most agents show: $count, whether some could not be read,
// how many a check $held, and the first of the datasets $named under each heading. Its lines: five of $lines, then $reasons.
function zfsmScheduleCopiesNotice($count, $named, $held, $unread, $lines, $reasons) {
	$count .= ($unread ? '. Not every dataset could be read' : '').($held > 0 ? '. Waiting for a parity operation to end: '.$held : '');
	foreach (array_map('array_values', array_filter($named)) as $what => $names) $count .= '. '.$what.': '.$names[0].(count($names) > 1 ? ' and '.(count($names) - 1).' more' : '');
	return array($count, array_merge(array_slice($lines, 0, 5), count($lines) > 5 ? array('and '.(count($lines) - 5).' more') : array(), $reasons));
}

// $text, what the run of $zdataset to $zdest on $target said (zfsmRunReplicate), or why it had none, as a line: the dataset, then why it was not
// copied, or what was sent. The words made shorter are zfsmReplicatePlan's and zfsmReplicateRolledAfter's; any other text stays as it is.
function zfsmScheduleCopiesLine($text, $zdataset, $target, $zdest) {
	$quote = function($name) { return preg_quote($name, '/'); };
	// A trusted server's copy is named with its area once the run knows it, without it before.
	$to = '(?:'.$quote(zfsmReplicaTargetName($target, $zdest)).'|'.$quote($zdest).')'.$quote(zfsmReplicaTargetOn($target));
	$run = '/Replication of '.$quote($zdataset).'(?:@.*?)? to '.$to.' ';
	$shorter = array($run.'not started: /' => '', $run.'finished \(in full\)/' => 'sent in full', $run.'finished \((.+?)\)/' => '$1', $run.'/' => '',
		'/^'.$quote($zdataset).' /' => '', '/^whether '.$quote($zdataset).' /' => 'whether it ',
		'/^[^@]+@([^@]+?) is not on this dataset, so '.$to.' can\'t be updated /' => 'its copy holds $1, which this dataset doesn\'t, so it can\'t be updated ',
		'/ was first rolled back to [^,]+, destroying /' => ' was first rolled back, destroying ');
	return $zdataset.': '.preg_replace(array_keys($shorter), $shorter, $text);
}
