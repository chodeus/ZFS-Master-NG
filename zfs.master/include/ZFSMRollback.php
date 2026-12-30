<?php
// Rollback (backend/ZFSMAdmin.php) of one dataset or volume, and what uses it: a program with files open goes on over the rolled-back ones, and nothing in zfs stops it.

// zfsmRollbackPreview, and in 'used' who uses the dataset itself now, not those below it, with what the dialog offers to stop (zfsmStopsOffer).
function zfsmRollbackReview($snapshot) {
	$preview = zfsmRollbackPreview($snapshot);
	list($used, $stops) = $preview['can_proceed'] ? zfsmStopsUse(array(explode('@', $snapshot, 2)[0]), false) : array('', array());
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
	// A schedule may take a snapshot while they stop, so $rollback looks again at what it would remove.
	return $in_use ? $rollback() : zfsmStopsReviewed($snapshot, array($dataset), $stop, 'the rollback', 'Nothing was rolled back', $rollback, '', false);
}
