<?php
// Unraid's array as var.ini tells it: whether a run may start (zfsmArrayWhyNot), and which check holds a copy on an array disk (zfsmArrayHold).

// The fsState values no run starts in, save a When the array starts run in Starting (zfsmArrayWhyNot); Copying starts the array.
define('ZFSM_ARRAY_NOT', array('Stopped' => 'is stopped', 'Starting' => 'is starting', 'Copying' => 'is starting', 'Stopping' => 'is stopping'));

// var.ini as emhttp writes it; null when it can't be read.
function zfsmArrayVar() {
	$var = @parse_ini_file(zfsmStatePath('/var/local/emhttp/var.ini'));
	return is_array($var) ? $var : null;
}

// Why no run starts now: 'is stopped', 'is starting', 'is stopping' or 'is in Maintenance mode'; '' when one may. $start: a When the
// array starts run, which may start while fsState still says Starting. No fsState (var.ini unread): '', so it stops no run.
function zfsmArrayWhyNot($var, $start = false) {
	$fs = $var['fsState'] ?? null;
	if (!is_string($fs)) return '';
	$not = ZFSM_ARRAY_NOT[$fs] ?? '';
	if ($not !== '' && !($start && $fs === 'Starting')) return $not;
	return ($var['startMode'] ?? '') === 'Maintenance' ? 'is in Maintenance mode' : '';
}

// Whether the array is stopping: Unraid says so before its stopping event (zfsmJobsStop) runs.
function zfsmArrayStopping() {
	return zfsmArrayWhyNot(zfsmArrayVar()) === ZFSM_ARRAY_NOT['Stopping'];
}

// The check running now, as Unraid's Main page names it (nchan/update_2), or 'parity operation' for one it doesn't; '' when none runs,
// paused included.
function zfsmArrayCheck($var) {
	if ((int)($var['mdResync'] ?? 0) <= 0) return '';
	$action = preg_split('/\s+/', trim((string)($var['mdResyncAction'] ?? '')));
	switch ($action[0]) {
		case 'recon': return ($action[1] ?? '') === 'P' ? 'Parity-Sync' : 'Data-Rebuild';
		case 'check': return count($action) > 1 ? 'Parity-Check' : 'Read-Check';
		case 'clear': return 'Disk-Clear';
	}
	return 'parity operation';
}

// Whether $zdataset is on an array disk: Unraid names each ZFS one's pool diskN, a name no other pool may have.
function zfsmArrayDisk($zdataset) {
	return preg_match('/^disk[0-9]+$/', explode('/', $zdataset)[0]) === 1;
}

// The check that holds a scheduled copy of $zdataset to $zdest ($server: '' here) now: one that runs while the copy reads an array
// disk, or writes one here; else ''. $running: one that held a copy earlier in the same run, and so holds this one.
function zfsmArrayHold($zdataset, $zdest, $server, $running = '') {
	return zfsmArrayHoldOn(function() use ($zdataset, $zdest, $server) { return zfsmArrayDisk($zdataset) || ($server === '' && zfsmArrayDisk($zdest)); }, $running);
}

// zfsmArrayHold for a copy that $on() says reads or writes an array disk, asked only while a check runs.
function zfsmArrayHoldOn($on, $running = '') {
	$check = $running !== '' ? $running : zfsmArrayCheck(zfsmArrayVar());
	return $check !== '' && $on() ? $check : '';
}
