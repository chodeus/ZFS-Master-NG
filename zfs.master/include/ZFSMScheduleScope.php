<?php
// Datasets, in a dataset's own schedule of snapshots or of copies under a dataset: that dataset and those below it, unless its leave_out is a
// string: 'below' (This dataset only) or 'self' (Only those below). Versions before it refuse such a record, so they keep it and run nothing.

define('ZFSM_SCHEDULE_OUT', array('below', 'self'));

// The part $job leaves out, one of ZFSM_SCHEDULE_OUT; '' for neither, as with a default's Leave Out names.
function zfsmScheduleOutPart($job) {
	$out = $job['leave_out'] ?? '';
	return is_string($out) ? $out : '';
}

// The names in $job's Leave Out, a default's; none for a part (zfsmScheduleOutPart).
function zfsmScheduleOutNames($job) {
	$names = $job['leave_out'] ?? array();
	return is_array($names) ? $names : array();
}

// The datasets $job, a dataset's own schedule, takes, inside a sentence.
function zfsmScheduleWhose($job) {
	return array('below' => $job['dataset'].' only', 'self' => 'those below '.$job['dataset'])[zfsmScheduleOutPart($job)] ?? $job['dataset'].' and below';
}

// $job with $part left out as Save got it ('' for neither); None and Default have no such choice.
function zfsmScheduleOutSet($job, $part) {
	return $part === '' || !zfsmScheduleRepeats($job['every']) ? $job : $job + array('leave_out' => $part);
}

// What Save adds for $job when it takes its dataset only: what those below it follow now, $then; '' otherwise.
function zfsmScheduleOutSaid($job, $then) {
	return zfsmScheduleOutPart($job) === 'below' ? '. Datasets below without their own schedule follow '.$then : '';
}

// Whether $job is $zdataset's own and takes only the datasets below it.
function zfsmScheduleOutSelf($job, $zdataset) {
	return $job['dataset'] === $zdataset && zfsmScheduleOutPart($job) === 'self';
}

// Why Convert New Folders can't be on beside either part of the dialog, $snap or $copy: new datasets would get no snapshots, or no copies, from it.
function zfsmScheduleOutConvert($snap, $copy) {
	if (!in_array('below', array(zfsmScheduleOutPart($snap), zfsmScheduleOutPart($copy)), true)) return '';
	return 'Convert New Folders makes datasets below '.$snap['dataset'].', which This dataset only leaves out. Untick it or pick another choice under Datasets';
}

// Why a run of $job, which leaves out its own dataset, took none below it ($listed: zfsmScheduleCoverRead's), and whether that is a problem: not
// when none there follows it.
function zfsmScheduleOutNone($job, $jobs, $listed) {
	$why = array();
	foreach (zfsmScheduleListed($listed)[0] as $zdataset => $row) {
		if ($zdataset === $job['dataset'] || (zfsmScheduleFollowed($zdataset, $jobs, zfsmScheduleKindOf($job))['id'] ?? null) !== $job['id']) continue;
		$why[] = zfsmScheduleLeftOut($job, $jobs, $zdataset, $row, $listed['name']);
	}
	return $why ? array(zfsmKeepFirst($why), true) : array('no dataset below it follows its schedule', null);
}
