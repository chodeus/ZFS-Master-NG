<?php
// A switch's steps (ZFSMSwitch.php): each a zfs command with its undo, if it has one, run in order; one that fails undoes those before it, newest first.

// Runs $steps (zfsmSwitchStep's), then mounts $mount: '' when all went, else zfsmSwitchUndo's why for $plan.
function zfsmSwitchSteps($steps, $mount, $plan) {
	$done = array();
	foreach ($steps as $step) {
		$why = zfsmSwitchStep($step, $done);
		if ($why !== '') return zfsmSwitchUndo($done, zfsmBusyExplained($why, zfsmSwitchStepDataset($step[0])), $plan);
	}
	$why = zfsmSwitchMount($mount);
	return $why === '' ? '' : zfsmSwitchUndo($done, $why, $plan);
}

// The dataset zfs $command acts on: a rename's, the one it moves.
function zfsmSwitchStepDataset($command) {
	return $command[0] === 'rename' ? $command[count($command) - 2] : end($command);
}

// Runs $step's zfs command, with its input; its undo goes on $done once it ran, or before when zfs can make the change and still exit 1 as its mount failed
// (clone before OpenZFS 2.4, zfs_do_clone; set and rename before 2.2, libzfs_changelist.c changelist_postfix). '' or why not.
function zfsmSwitchStep($step, &$done) {
	$first = $step[2] ?? false;
	if ($first) $done[] = $step[1];
	$result = runProcess('zfs', $step[0], $step[3] ?? null);
	if (($result['code'] ?? 1) !== 0) return zfsmCommandError($result, 'zfs '.$step[0][0].' failed');
	if (!$first && $step[1] !== null) $done[] = $step[1];
	return '';
}

// $why, once each undo of $done ran, newest first, and those $plan had mounted are mounted again. The first undo that fails stops the rest,
// and is named; one whose dataset a step never made (a clone, a move across) is done.
function zfsmSwitchUndo($done, $why, $plan) {
	$why = rtrim($why, '.');
	foreach (array_reverse($done) as $undo) {
		$result = runProcess('zfs', $undo);
		if (($result['code'] ?? 1) === 0 || zfsmDatasetMissingSaid($result['output'] ?? '')) continue;
		return $why.'. Undoing it stopped at '.zfsmSwitchStepDataset($undo).' (zfs '.$undo[0].': '.zfsmCommandError($result, 'failed').'), and what the switch did before that is not undone';
	}
	// zfs leaves the folder of a mountpoint it set: left, the next aside's name would move on to -2.
	@rmdir(zfsmPreviewMountpoint($plan['aside']));
	$left = zfsmSwitchMount($plan['mounted']);
	return $why.'. Nothing was switched'.($left !== '' ? ', but '.$left : '');
}

// Mounts each of $names (parents first) that is not mounted: '' when then each is, else why not.
function zfsmSwitchMount($names) {
	list($unmounted, $why) = zfsmPreviewUnmounted($names);
	$said = $left = array();
	if ($why === '') {
		foreach ($unmounted as $name) {
			$result = runProcess('zfs', array('mount', $name));
			if (($result['code'] ?? 1) !== 0) $said[$name] = zfsmCommandError($result, 'zfs mount failed');
		}
		list($left, $why) = zfsmPreviewUnmounted($unmounted);
	}
	if ($why !== '') return 'whether each is mounted could not be read: '.$why;
	return $left ? $left[0].' could not be mounted'.(isset($said[$left[0]]) ? ': '.$said[$left[0]] : '') : '';
}

?>
