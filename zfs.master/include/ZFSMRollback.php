<?php
// Rollback (backend/ZFSMAdmin.php) of one dataset or volume, and what uses it: a program with files open goes on over the rolled-back ones, and nothing in zfs stops it.

define('ZFSM_ROLLBACK_TITLE', 'ZFS Snapshot Rollback');

// [who uses $dataset itself, not those below it, '' for nobody; what to stop for that to end (zfsmStopsFor)].
function zfsmRollbackUse($dataset) {
	$users = zfsmDatasetUserKinds($dataset, zfsmStatePath('/proc'), 10, true, false);
	return array(zfsmKeepFirst(array_keys($users), '; ', 10), $users ? zfsmStopsFor($users) : array());
}

// zfsmRollbackPreview, and in 'used' who uses the dataset now, with what the dialog offers to stop (zfsmStopsOffer).
function zfsmRollbackReview($snapshot) {
	$preview = zfsmRollbackPreview($snapshot);
	list($used, $stops) = $preview['can_proceed'] ? zfsmRollbackUse(explode('@', $snapshot, 2)[0]) : array('', array());
	return $preview + array('used' => $used) + zfsmStopsOffer($stops);
}

// Rolls back to $snapshot, as its review with $token said. $stop: the IDs of the containers and VMs that said it stops, joined by commas; with $in_use, what uses
// the dataset goes on, as its user accepted.
function zfsmRollbackReviewed($snapshot, $destroy_newer, $token, $stop = '', $in_use = false) {
	$dataset = explode('@', $snapshot, 2)[0];
	$refusal = function() use ($snapshot, $token) {
		return zfsmReviewRefusal(zfsmRollbackPreview($snapshot), $token, 'The snapshots this would remove have changed since you reviewed them. Nothing was rolled back; please review it again.');
	};
	$rollback = function() use ($refusal, $snapshot, $destroy_newer, $dataset) {
		$why = $refusal();
		return $why === '' ? zfsmExplainBusy(rollbackDatasetSnapshot($snapshot, $destroy_newer), $dataset) : zfsmFailure($snapshot, $why);
	};
	$why = $refusal();
	if ($why !== '') return zfsmFailure($snapshot, $why);
	$stops = array();
	$reviewed = $in_use || zfsmOutwait(function() use ($dataset, $stop, &$used, &$stops) {
		list($used, $stops) = zfsmRollbackUse($dataset);
		return $used === '' || ($stops && !array_diff(array_keys($stops), explode(',', $stop)));
	});
	if (!$reviewed) return zfsmFailure($snapshot, 'Nothing was rolled back: what uses it has changed since you reviewed it, so please review it again. '.zfsmUsingNow(array($used), false));
	if (!$stops) return $rollback();
	// A schedule may take a snapshot while they stop, so what it would remove is looked at again.
	return zfsmStopsAround($snapshot, array($dataset), 'the rollback', 'Nothing was rolled back', $stops, function() use ($dataset) { return zfsmRollbackUse($dataset)[0]; }, $rollback);
}
