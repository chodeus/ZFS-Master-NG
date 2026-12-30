<?php
// A switch's steps (ZFSMSwitch.php): each a zfs command with its undo, if it has one, run in order; one that fails undoes those before it, newest first.

// Runs $steps (zfsmSwitchStep's), then mounts $mount: '' when all went, else zfsmSwitchUndo's why with $undo (after a failed mount, $mount unmounted
// first). One with a 'left', what its failure leaves, is passed over when it fails: that and zfs's words go on $said.
function zfsmSwitchSteps($steps, $mount, $undo, &$said = array()) {
	$done = array();
	foreach ($steps as $step) {
		$why = zfsmSwitchStep($step, $done);
		if ($why === '') continue;
		// The switch goes on past one with a 'left', so it is not done again.
		$why = zfsmBusyExplained($why, zfsmSwitchStepDataset($step['run']), !isset($step['left']));
		if (!isset($step['left'])) return zfsmSwitchUndo($done, $why, $undo);
		$said[] = $step['left'].': '.rtrim($why, '. ').'.';
	}
	$why = zfsmSwitchMount($mount);
	if ($why === '') return '';
	// Undone unmounted, as the steps ran: one it left mounted keeps the key an undo unloads busy.
	foreach (zfsmSwitchUnmountSteps($mount) as $step) zfsmSwitchStep($step, $done);
	return zfsmSwitchUndo($done, $why, $undo);
}

// The dataset zfs $command acts on: a rename's, the one it moves.
function zfsmSwitchStepDataset($command) {
	return $command[0] === 'rename' ? $command[count($command) - 2] : end($command);
}

// Runs $step's 'run' with its 'input'; its 'undo' (with 'undo_input') goes on $done once it ran, or before ('undo_first') when zfs can make the change
// and still exit 1 as its mount failed (clone before OpenZFS 2.4, zfs_do_clone; set and rename before 2.2, changelist_postfix). '' or why not.
function zfsmSwitchStep($step, &$done) {
	// 'skip', a property and a value: passed over when its dataset has that value, read as the step comes; unread, it fails.
	if (isset($step['skip'])) {
		$read = zfsmPreviewMarkOf(zfsmSwitchStepDataset($step['run']), $step['skip'][0]);
		if ($read['error'] !== '') return $read['error'];
		if ($read['value'] === $step['skip'][1]) return '';
	}
	$undo = isset($step['undo']) ? array('run' => $step['undo'], 'input' => $step['undo_input'] ?? null, 'left' => $step['undo_left'] ?? null) : null;
	$first = $step['undo_first'] ?? false;
	if ($first) $done[] = $undo;
	$result = runProcess('zfs', $step['run'], $step['input'] ?? null);
	if (($result['code'] ?? 1) !== 0) return zfsmCommandError($result, 'zfs '.$step['run'][0].' failed');
	if ($first || $undo === null) return '';
	// 'undo_last': its undo runs after those of the steps before it too.
	if ($step['undo_last'] ?? false) array_unshift($done, $undo);
	else $done[] = $undo;
	return '';
}

// $why, once each undo of $done ran ('run', with its 'input'), newest first (the first that fails stops the rest, named, but one with a 'left', said
// after; one of a dataset never made is done), $undo's 'folders' removed and 'mounted' mounted again. $undo's 'back': ' back' for Switch back.
function zfsmSwitchUndo($done, $why, $undo) {
	$why = rtrim($why, '.');
	$notes = array();
	foreach (array_reverse($done) as $entry) {
		$command = $entry['run'];
		$result = runProcess('zfs', $command, $entry['input']);
		if (($result['code'] ?? 1) === 0) list($command, $result) = zfsmSwitchUnmountAgain($command);
		if (($result['code'] ?? 1) === 0 || zfsmDatasetMissingSaid($result['output'] ?? '')) continue;
		$failed = zfsmCommandError($result, 'failed');
		if (isset($entry['left'])) $notes[] = $entry['left'].': '.rtrim(zfsmBusyExplained($failed, zfsmSwitchStepDataset($command), false), '. ').'.';
		else return $why.'. Undoing it stopped at '.zfsmSwitchStepDataset($command).' (zfs '.$command[0].': '.$failed.'), and what the switch'.$undo['back'].' did before that is not undone';
	}
	// zfs leaves the folder of a mountpoint it set: left, the next aside's or preview's name would move on to -2. Empty ones only.
	foreach ($undo['folders'] as $folder) zfsmPreviewTidy($folder);
	$left = zfsmSwitchMount($undo['mounted']);
	return $why.'. Nothing was switched'.$undo['back'].($left !== '' ? ', but '.$left : '').($notes ? '. '.implode(' ', $notes) : '');
}

// The steps that unload $root's key: each of $using unmounted (zfsmSwitchUnmountSteps), then the unload, undone with $input. Refused while an open
// volume uses it, the run goes on and says so (zfsmSwitchKeyLeft, $what).
function zfsmSwitchUnloadSteps($root, $using, $input, $what) {
	$steps = zfsmSwitchUnmountSteps($using);
	$steps[] = array('run' => array('unload-key', $root), 'undo' => array('load-key', $root), 'undo_input' => $input, 'left' => zfsmSwitchKeyLeft($root, $what));
	return $steps;
}

// The steps that unmount each of $names, deepest first, each passed over when not mounted.
function zfsmSwitchUnmountSteps($names) {
	rsort($names, SORT_STRING);
	return array_map(function($name) { return array('run' => array('unmount', $name), 'skip' => array('mounted', 'no')); }, $names);
}

// What a key of $root left loaded leaves: $what still opens, as a promote by hand would find it. ZFSM_DIAG_SWITCH knows these words.
function zfsmSwitchKeyLeft($root, $what) {
	return 'The key of '.$root.' could not be unloaded, so '.$what.' still opens after Lock, until a reboot';
}

// $command, an undo that ran, and its result; when it set or inherited a mountpoint and zfs mounted it (libzfs_changelist.c changelist_postfix), its unmount's:
// undone newest first, a child mounts before its parent and would be hidden. zfsmSwitchUndo then mounts those mounted before the run, parents first.
function zfsmSwitchUnmountAgain($command) {
	$name = end($command);
	$ran = array($command, array('code' => 0));
	if (!in_array($command[0], array('set', 'inherit'), true) || strtok($command[1], '=') !== 'mountpoint') return $ran;
	// One whose mount can't be read stays as zfs left it: the undos after it matter more.
	list($unmounted, $why) = zfsmPreviewUnmounted(array($name));
	return $why !== '' || $unmounted ? $ran : array(array('unmount', $name), runProcess('zfs', array('unmount', $name)));
}

// Mounts each of $names (parents first) that is not mounted: '' when then each is, else why not. One mounted already below one that is not
// (zfs set and inherit can mount it) is unmounted first, deepest first: mounted after it, the one above would hide it.
function zfsmSwitchMount($names) {
	list($unmounted, $why) = zfsmPreviewUnmounted($names);
	if ($why !== '') return 'whether each is mounted could not be read: '.$why;
	// zfs mount refuses one whose mountpoint is none or legacy: an older version's switch mounted the aside of one with none, and either can be set while
	// switched. Unread, each is tried and checked.
	$where = $unmounted ? zfsmPreviewListed(runProcess('zfs', array_merge(array('get', '-H', '-o', 'name,value', 'mountpoint'), $unmounted)), 2)['rows'] : array();
	$names = array_values(array_filter($names, function($name) use ($where) { return !in_array($where[$name][0] ?? '', array('none', 'legacy'), true); }));
	$unmounted = array_values(array_intersect($unmounted, $names));
	$early = array_values(array_filter(array_diff($names, $unmounted), function($name) use ($unmounted) { return zfsmUnderAny($name, $unmounted); }));
	rsort($early, SORT_STRING);
	foreach ($early as $name) {
		$result = runProcess('zfs', array('unmount', $name));
		if (($result['code'] ?? 1) !== 0) return $name.' could not be unmounted: '.zfsmCommandError($result, 'zfs unmount failed');
	}
	$unmounted = array_values(array_intersect($names, array_merge($unmounted, $early)));
	$said = array();
	foreach ($unmounted as $name) {
		$result = runProcess('zfs', array('mount', $name));
		if (($result['code'] ?? 1) !== 0) $said[$name] = zfsmCommandError($result, 'zfs mount failed');
	}
	list($left, $why) = zfsmPreviewUnmounted($unmounted);
	if ($why !== '') return 'whether each is mounted could not be read: '.$why;
	return $left ? $left[0].' could not be mounted'.(isset($said[$left[0]]) ? ': '.$said[$left[0]] : '') : '';
}

?>
