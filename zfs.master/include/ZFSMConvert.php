<?php
// Convert to Dataset (backend/ZFSMAdmin.php): a plain folder directly in a dataset becomes a dataset of its own, filled and checked beside the folder
// before it takes its place.

define('ZFSM_CONVERT_STOPPED', 'The array is stopping, so the convert stopped');
define('ZFSM_CONVERT_TURN', 'Another folder is being converted now. A convert that stops containers runs by itself, so try again once that one is done');
define('ZFSM_CONVERT_NO_LOCK', 'Its lock file could not be opened, so nothing was changed');
define('ZFSM_CONVERT_TITLE', 'ZFS Directory Convert');
define('ZFSM_CONVERT_IN_USE', 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: ');
define('ZFSM_CONVERT_CLONES_UNREAD', 'Whether the files can be cloned could not be read');

// null when rsync cannot run. Unraid builds may lack ACL support, and -A would then abort the copy.
function zfsmRsyncArgs() {
	$version = runProcess('rsync', array('--version'));
	if (($version['code'] ?? 1) !== 0) return null;
	$args = array('-aHX', '--numeric-ids', '--one-file-system', '--filter=P /.zfs');
	if (preg_match('/(?<!no )\bACLs\b/', $version['output'] ?? '') === 1) $args[] = '-A';
	return $args;
}

function zfsmCopyWithProgress($rsync_args, $from, $to, $dataset_name) {
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1));
	$pipes = array();
	$command = array_merge(array('rsync'), $rsync_args, array('--stats', '--info=progress2', rtrim($from, '/').'/', rtrim($to, '/').'/'));
	$process = @proc_open($command, $spec, $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return -1;
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	do {
		$output = stream_get_contents($pipes[1]);
		if ($output !== '') zfsmCopyProgress('directory_copy', array('line' => $output, 'dataset' => $dataset_name));
		$status = proc_get_status($process);
		if ($status['running']) usleep(100000);
	} while ($status['running']);
	$remaining = stream_get_contents($pipes[1]);
	if ($remaining !== '') zfsmCopyProgress('directory_copy', array('line' => $remaining, 'dataset' => $dataset_name));
	fclose($pipes[1]);
	$closed_code = proc_close($process);
	return $status['exitcode'] >= 0 ? $status['exitcode'] : $closed_code;
}

// Empty only when rsync finds nothing to change between the two trees: by size and time, or with --checksum in $rsync_args by content. $read: whether it could tell.
function zfsmCopyDifferences($rsync_args, $from, $to, &$read = null) {
	$args = array_merge($rsync_args, array('--dry-run', '--delete', '--itemize-changes', rtrim($from, '/').'/', rtrim($to, '/').'/'));
	// A copy that went badly wrong differs in every file: count them, keep the first.
	$result = runProcess('rsync', $args, null, 0, ZFSM_KEEP_OUTPUT);
	$read = ($result['code'] ?? 1) === 0;
	if (!$read) return 'rsync exit code '.($result['code'] ?? 1);
	$first = preg_split('/\r\n|\r|\n/', trim($result['output'] ?? ''), 2)[0];
	return ($result['lines'] ?? 0) > 0 ? $result['lines'].' differing, first: '.$first : '';
}

// [why $path can't be converted while it is used, '' when nothing uses it; the containers to stop for that to end (zfsmContainersToStop), none when more
// than containers uses it]. What has the folder open stays on the renamed one, which a convert deletes. Who uses it comes last, as the log cuts a long line.
function zfsmConvertUse($path) {
	$users = zfsmFolderUsers($path);
	if ($users === null) return array('What uses this folder could not be read, and what is written to it during a convert can be lost. Try again', array());
	if (!$users) return array('', array());
	// A file open through /mnt/user may be open for one of them; the convert looks again once they have stopped.
	$containers = array_diff($users, array('shfs'));
	return array(ZFSM_CONVERT_IN_USE.zfsmKeepFirst(array_keys($users), '; ', 10),
		$containers && !in_array('', $containers, true) ? zfsmContainersToStop(array_values($containers)) ?? array() : array());
}

// Whether what uses $path has let go of it: '' when it has, else zfsmConvertUse's why.
function zfsmConvertFree($path) {
	zfsmConvertOutwait(function() use ($path, &$why) {
		$why = zfsmConvertUse($path)[0];
		return $why === '';
	});
	return $why;
}

function zfsmConvertLockFile($path) {
	return zfsmJobDir('convert').'/'.md5($path).'.lock';
}

// Why no dataset can be made as $dataset_name for the folder at $path. One mounted beside the folder is what a convert that was killed left.
function zfsmConvertNameWhy($path, $dataset_name) {
	$at = (string)getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint');
	if (!zfsmStartsWith($at, $path.'_zfsm_new_')) return 'Target dataset name is invalid or already exists';
	return 'An earlier convert of this folder was cut short; the folder is as it was. Destroy the dataset it left, then convert the folder again: '.$dataset_name;
}

// [the directory, the dataset it becomes] when it can be converted within $pool once nothing uses it (zfsmConvertUse); a string saying why not otherwise.
function zfsmConvertTarget($directory, $pool) {
	if (!zfsmValidPoolName($pool)) return 'Invalid pool name';
	$source = zfsmDirectoryTarget($directory);
	if (is_string($source)) return $source;
	if (explode('/', $source['dataset'], 2)[0] !== $pool) return 'Directory is not inside the selected pool';
	if (dirname($source['path']) !== $source['mountpoint']) return 'Only a direct child directory of a dataset mountpoint can be converted';
	$relative = ltrim(substr($source['path'], strlen($source['mountpoint'])), '/');
	$dataset_name = $source['dataset'].($relative !== '' ? '/'.$relative : '');
	if (zfsmJobRunning(zfsmConvertLockFile($source['path']))) return 'This folder is being converted already';
	if (!zfsmValidDatasetName($dataset_name) || zfsmDatasetExists($dataset_name)) return zfsmConvertNameWhy($source['path'], $dataset_name);
	if (getDatasetProperty($pool, $source['dataset'], 'readonly') === 'on') return $source['dataset'].' is Read Only, as each copy is, and only a folder of a writable dataset can be converted';
	$mounted = zfsmNestedMountProblem($source['path']);
	if ($mounted !== '') return $mounted;
	$rewrite = zfsmRewriteHolds($source);
	if ($rewrite !== '') return $rewrite;
	return file_exists($source['path'].'/.zfs') ? 'A top-level .zfs entry cannot exist in a dataset; rename it first' : array($source['path'], $dataset_name);
}

// Why the files at $path can't be copied into $dataset_name: they take more than it has free, which a refquota above it does not limit. '' when they can.
function zfsmConvertSpaceWhy($path, $dataset_name) {
	$free = zfsmFreeBytes($dataset_name);
	$used = runProcess('du', array('-sx', '--block-size=1', '--', $path), null, 0, ZFSM_KEEP_OUTPUT);
	if ($free === null || ($used['code'] ?? 1) !== 0 || !preg_match('/^([0-9]+)\t/', $used['output'], $match)) return 'Whether there is room to copy the files could not be read';
	$size = function($bytes) { return zfsmSize($bytes, zfsmSavedConfig()['size_units']); };
	return (int)$match[1] < $free ? '' : 'Not enough free space: the files are copied, not cloned, and take '.$size((int)$match[1]).', while '.$size($free).' is free';
}

function zfsmConvertMountedAt($dataset_name, $path) {
	$get = function($property) use ($dataset_name) { return (string)getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, $property); };
	return $get('mounted') === 'yes' && realpath($get('mountpoint')) === $path;
}

// Removes the dataset a convert made at $new, whose files are copies, with the snapshots a schedule took of it since. Says so before $why.
function zfsmConvertUndo($why, $dataset_name, $new) {
	runProcess('zfs', array('destroy', $dataset_name.'@%'));
	$gone = runProcess('zfs', array('destroy', $dataset_name));
	@rmdir($new);
	$left = ($gone['code'] ?? 1) === 0 ? '' : 'The new dataset could not be removed, so destroy it before you convert this folder again: '.zfsmCommandError($gone, 'zfs destroy failed').'. ';
	return 'Nothing was converted, and the folder is as it was. '.$left.$why;
}

// Runs $try until it returns true, up to 5 times in 4 seconds: a program that lists each folder every few seconds, as Cache Dirs does, is soon gone.
function zfsmConvertOutwait($try) {
	for ($left = 4; !$try() && $left-- > 0;) {
		sleep(1);
		if (zfsmArrayStopping()) return;
	}
}

// A convert's words for $what differs in the folder since it was copied, or for why that can't be read.
function zfsmConvertChanged($what, $read) {
	return $read ? 'The folder changed while it was copied ('.$what.')' : 'Whether the folder changed while it was copied could not be read: '.$what;
}

// Why what is in $folder is not as it was at $since, by change time: a program can set a file's modification time back, never this. '' when it is.
function zfsmConvertTouched($folder, $since) {
	$found = runProcess('find', array($folder, '-xdev', '-mindepth', '1', '-newerct', sprintf('@%.3F', $since), '-print', '-quit'));
	if (($found['code'] ?? 1) !== 0) return zfsmConvertChanged(zfsmCommandError($found, 'find failed'), false);
	$first = zfsmLines($found['output'])[0] ?? '';
	return $first === '' ? '' : zfsmConvertChanged(substr($first, strlen($folder) + 1), true);
}

// Why the dataset mounted at $new can't take the place of the folder, which is $temp now: it changed since $checked, when the copy's check began, as
// its size, time or change time shows. Nothing writes to the folder by its name any more. '' when it can.
function zfsmConvertLastLook($temp, $new, $rsync_args, $checked) {
	$changed = zfsmCopyDifferences($rsync_args, $temp, $new, $read);
	$why = $changed === '' ? zfsmConvertTouched($temp, $checked) : zfsmConvertChanged($changed, $read);
	return zfsmArrayStopping() ? ZFSM_CONVERT_STOPPED : $why;
}

// Mounts the dataset that is at $new at $path, where its parent's mountpoint puts it; '' when that worked.
function zfsmConvertPlace($path, $new, $dataset_name) {
	zfsmConvertOutwait(function() use ($path, $dataset_name, &$taken, &$result) {
		// The dataset would be mounted over it, and hide what is in it.
		clearstatcache();
		$taken = file_exists($path);
		if (!$taken) $result = runProcess('zfs', array('inherit', 'mountpoint', $dataset_name));
		return $taken || ($result['code'] ?? 1) === 0;
	});
	if ($taken) return 'Another folder was made in its place meanwhile';
	// It exits 0 too when it could not mount the dataset again.
	if (($result['code'] ?? 1) !== 0 || !zfsmConvertMountedAt($dataset_name, $path)) return 'The new dataset could not take the place of the folder: '.zfsmCommandError($result, 'zfs did not mount it there');
	@rmdir($new);
	return '';
}

// Puts the dataset mounted at $new, filled and checked from $checked on, in the place of the folder at $path, which is $temp then; '' when that worked.
// If not, the folder is put back, or the answer says where it is.
function zfsmConvertSwap($path, $temp, $new, $dataset_name, $rsync_args, $checked) {
	$moved = moveDirectory($path, $temp);
	if (!$moved['succeeded']) return zfsmConvertUndo(reset($moved['failed']), $dataset_name, $new);
	$why = zfsmConvertLastLook($temp, $new, $rsync_args, $checked);
	if ($why === '') $why = zfsmConvertPlace($path, $new, $dataset_name);
	if ($why === '') return '';
	// Back at $new, whatever it did, so that it can't be mounted over the folder.
	if (getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint') !== $new) runProcess('zfs', array('set', 'mountpoint='.$new, $dataset_name));
	@rmdir($path);
	if (!empty(moveDirectory($temp, $path)['succeeded'])) return zfsmConvertUndo($why, $dataset_name, $new);
	return $why.'. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: '.$temp;
}

// Why files can't be cloned into $dataset: '' when they can, null when that can't be read. OpenZFS 2.2+ with cloning
// switched on and the pool's feature enabled; never encrypted, as each encrypted dataset has its own key and ZFS won't clone between keys.
function zfsmCloneBlocker($dataset) {
	$pool = explode('/', $dataset, 2)[0];
	$switch = @file_get_contents($GLOBALS['zfsm_bclone_param'] ?? '/sys/module/zfs/parameters/zfs_bclone_enabled');
	if ($switch === false) return 'no feature';
	if (trim($switch) !== '1') return 'switched off';
	$feature = zfsmPoolFeature($pool, 'block_cloning');
	if ($feature === null) return null;
	if (!in_array($feature, array('enabled', 'active'), true)) return 'no feature';
	$encryption = getDatasetProperty($pool, $dataset, 'encryption');
	if ($encryption === null) return null;
	return $encryption === 'off' ? '' : 'encrypted';
}

function zfsmBlockCloning($dataset) {
	return zfsmCloneBlocker($dataset) === '';
}

// How the files of a folder in $zdataset get into a dataset of their own: whether they are cloned, else what blocks it, and the first Unraid that still
// imports the pool read-write after a first clone. null when that can't be read.
function zfsmConvertClones($zdataset) {
	// The new dataset takes its parent's encryption, which decides whether its files can be cloned.
	$blocker = zfsmCloneBlocker($zdataset);
	$turns_on = $blocker === '' ? zfsmCloneTurnsOn(explode('/', $zdataset, 2)[0]) : '';
	return $blocker === null || $turns_on === null ? null : array('clones' => $blocker === '', 'blocker' => $blocker, 'turns_on' => $turns_on);
}

// What the Convert dialog says first: zfsmConvertClones', and in 'stop' the containers it offers to stop: ID => name.
function zfsmConvertPreview($directory, $pool) {
	$target = zfsmConvertTarget($directory, $pool);
	if (!is_array($target)) return array('can_proceed' => false, 'error' => $target);
	list($used, $containers) = zfsmConvertUse($target[0]);
	if ($used !== '' && !$containers) return array('can_proceed' => false, 'error' => $used);
	$clones = zfsmConvertClones(substr($target[1], 0, strrpos($target[1], '/')));
	if ($clones === null) return array('can_proceed' => false, 'error' => ZFSM_CONVERT_CLONES_UNREAD);
	return array('can_proceed' => true) + $clones + array('stop' => array_map(function($container) { return $container['name'].($container['on'] === '' ? '' : ' (on the network of '.$container['on'].')'); }, $containers));
}

// Clones the files into the dataset, sharing their blocks; rsync then copies whatever this missed, so a failure here only costs space.
function zfsmCloneTree($from, $to, $dataset_name) {
	zfsmCopyProgress('clone_directory', array('dataset' => $dataset_name));
	$result = runProcess('cp', array('-a', '--reflink=auto', '--one-file-system', '--', rtrim($from, '/').'/.', rtrim($to, '/').'/'), null, 0, ZFSM_KEEP_OUTPUT);
	if (($result['code'] ?? 1) !== 0 && !zfsmArrayStopping()) zfsmLog('Convert: cloning '.$from.' failed, so rsync copies it: '.zfsmCommandError($result, 'cp failed'), LOG_WARNING);
}

// Copies the folder at $path into the dataset mounted at $new and checks the copy; '' when every file is there. $checked: when the check began. An array
// stop ends the command that runs (zfsmJobHolders), and no other starts.
function zfsmConvertCopy($path, $new, $dataset_name, $clone, $rsync_args, &$checked) {
	if ($clone && !zfsmArrayStopping()) zfsmCloneTree($path, $new, $dataset_name);
	$exit_code = zfsmArrayStopping() ? -1 : zfsmCopyWithProgress($rsync_args, $path, $new, $dataset_name);
	zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
	if (zfsmArrayStopping()) return ZFSM_CONVERT_STOPPED;
	if ($exit_code !== 0) return 'rsync failed with exit code '.$exit_code;
	// A file's change time comes from a clock up to 10 ms behind this one.
	$checked = microtime(true) - 0.02;
	$differences = zfsmCopyDifferences(array_merge($rsync_args, array('--checksum')), $path, $new);
	return $differences === '' ? '' : 'The copy did not verify ('.$differences.')';
}

// Gives $to the owner, group and mode of $from. A failure is left to the copy: rsync -a sets them again, and its check compares them.
function zfsmKeepFolderAccess($from, $to) {
	$stat = @stat($from);
	if (!is_array($stat)) return;
	@chown($to, $stat['uid']);
	@chgrp($to, $stat['gid']);
	@chmod($to, $stat['mode'] & 07777);
}

// Why the dataset mounted at $new can't take the folder's files, '' when it can. $clone, the review's answer, is false after where they can't be cloned; it
// never clones where its review said copied.
function zfsmConvertReady($path, $new, $dataset_name, &$clone) {
	if (!zfsmConvertMountedAt($dataset_name, $new)) return 'The new dataset was not mounted';
	zfsmCopyProgress('start_directory_copy', array('dataset' => $dataset_name));
	zfsmKeepFolderAccess($path, $new);
	$clone = $clone && zfsmBlockCloning($dataset_name);
	return $clone || zfsmArrayStopping() ? '' : zfsmConvertSpaceWhy($path, $dataset_name);
}

// Stops $containers (zfsmConvertUse) and looks whether that freed the folder: '' when it did. $stopped: those to start again (zfsmContainersStop's $asked).
function zfsmConvertStop($path, $dataset_name, $containers, &$stopped) {
	if (!$containers || zfsmArrayStopping()) return '';
	zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => 'Stopping containers…'));
	$why = zfsmContainersStop($containers, $stopped);
	return $why === '' ? zfsmConvertFree($path) : $why;
}

// Which containers a convert of $path stops, in RAM from before the first stop until they were started: one killed meanwhile leaves them to zfsmConvertLeft.
function zfsmConvertKept($path) {
	return zfsmJobDir('convert').'/'.md5($path).'.stopped';
}

// Starts the containers that a convert which was killed left stopped, as a schedule's run begins: zfsmConvertStart's answer, by folder.
function zfsmConvertLeft() {
	$files = glob(zfsmJobDir('convert').'/*.stopped') ?: array();
	// Docker starts after the array: then the next run looks again, and so it does while any convert runs (zfsmConvertInTurn).
	if (!$files || zfsmReadWithin(10, 'docker', array('ps', '-q', '--no-trunc'))['code'] !== 0) return array();
	$lock = zfsmJobLock(zfsmConvertTurnFile(), false);
	if (!$lock) return array();
	$left = array();
	foreach ($files as $file) {
		$kept = json_decode((string)@file_get_contents($file), true);
		if (is_array($kept)) {
			list($path, $temp, $dataset_name, $containers) = $kept;
			$left[$path] = buildArrayRet();
			zfsmConvertStart($path, $temp, $dataset_name, array_diff_key($containers, zfsmContainersRunning()), $left[$path]);
		}
		@unlink($file);
	}
	zfsmJobUnlock($lock);
	return array_filter($left, function($answer) { return $answer['failed'] || !empty($answer['said']); });
}

// Starts the $stopped containers again, and says so in the answer $ret. Not while the folder is away from its place, at $temp: Docker would make an empty
// one there for them.
function zfsmConvertStart($path, $temp, $dataset_name, $stopped, &$ret) {
	if (!$stopped) return;
	zfsmCopyProgress('convert_containers', array('dataset' => $dataset_name, 'text' => 'Starting containers…'));
	$names = array_column($stopped, 'name');
	$failed = !file_exists($temp) || zfsmConvertMountedAt($dataset_name, $path) ? zfsmContainersStart($stopped) : array_fill_keys($names, 'The folder is not in its place');
	foreach ($failed as $name => $why) $ret['failed']['container '.$name] = 'It was stopped for the convert and is not started again: '.$why;
	$started = array_diff($names, array_keys($failed));
	if ($started) $ret['said']['Containers running again'] = implode(', ', $started);
	zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
}

// Makes the dataset mounted at $new the folder's copy, its check begun at $checked, with $containers stopped from before the copy on; '' when it can take the
// folder's place.
function zfsmConvertFill($path, $new, $dataset_name, $clone, $rsync_args, $containers, &$stopped, &$checked) {
	$why = zfsmConvertReady($path, $new, $dataset_name, $clone);
	if ($why === '') $why = zfsmConvertStop($path, $dataset_name, $containers, $stopped);
	if ($why === '') $why = zfsmConvertCopy($path, $new, $dataset_name, $clone, $rsync_args, $checked);
	if ($why === '') $why = zfsmConvertFree($path);
	// Said for a command that the stop ended too.
	return zfsmArrayStopping() ? ZFSM_CONVERT_STOPPED : $why;
}

// Turns the folder at $path into $dataset_name, which is filled and checked beside it; the folder stays as it is until the dataset takes its place.
// '' when that worked. $containers are stopped meanwhile (zfsmConvertUse); $ret is the answer they are named in.
function zfsmConvertFolder($path, $dataset_name, $clone, $containers, &$ret) {
	$rsync_args = zfsmRsyncArgs();
	if (zfsmArrayStopping()) return ZFSM_CONVERT_STOPPED;
	if ($rsync_args === null) return 'Unable to run rsync';
	$date = date('YmdHis');
	$new = $path.'_zfsm_new_'.$date;
	$temp = $path.'_zfsm_tmp_'.$date;
	$created = createDataset($dataset_name, array('mountpoint' => $new), $made);
	$why = implode('; ', $created['failed']);
	// zfs also fails when it made the dataset but could not mount it; only the one made here has that mountpoint.
	if ($why !== '' && !$made && getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint') !== $new) return $why;
	$stopped = array();
	$kept = zfsmConvertKept($path);
	try {
		if ($why === '' && $containers && !zfsmWriteFileAtomic($kept, zfsmJson(array($path, $temp, $dataset_name, $containers)))) $why = 'Which containers it stops could not be written to '.dirname($kept).', so none was stopped';
		if ($why === '') $why = zfsmConvertFill($path, $new, $dataset_name, $clone, $rsync_args, $containers, $stopped, $checked);
		$why = $why === '' ? zfsmConvertSwap($path, $temp, $new, $dataset_name, $rsync_args, $checked) : zfsmConvertUndo($why, $dataset_name, $new);
		// Before the containers start: one that has the folder above would find each file twice.
		if ($why === '' && (zfsmArrayStopping() || !deleteDirectory($temp, 1)['succeeded'])) $why = 'The folder is a dataset now, with every file. The old folder could not be removed, or only in part: '.$temp;
	} finally {
		zfsmConvertStart($path, $temp, $dataset_name, $stopped, $ret);
		@unlink($kept);
	}
	return $why;
}

function zfsmConvertTurnFile() {
	return zfsmJobDir('convert').'/containers.lock';
}

// zfsmConvertFolder, by itself when it stops $containers: one that starts again would find the folder of another convert away from its place, and Docker
// makes an empty one there.
function zfsmConvertInTurn($path, $dataset_name, $clone, $containers, &$ret) {
	$lock = zfsmJobLock(zfsmConvertTurnFile(), true, $containers ? LOCK_EX : LOCK_SH);
	if (!$lock) return $lock === false ? ZFSM_CONVERT_TURN : ZFSM_CONVERT_NO_LOCK;
	try {
		return zfsmConvertFolder($path, $dataset_name, $clone, $containers, $ret);
	} finally {
		zfsmJobUnlock($lock);
	}
}

// $stop: the IDs of the containers its review said it stops, joined by commas; one more that uses the folder by now is not stopped. null: any (a schedule's).
function convertDirectory($directory, $pool, $clone = true, $stop = '') {
	$target = zfsmConvertTarget($directory, $pool);
	if (is_string($target)) return zfsmFailure($directory, $target);
	if (zfsmArrayStopping()) return zfsmFailure($directory, 'The array is stopping');
	list($path, $dataset_name) = $target;
	// The convert's commands hold it too, so an array stop finds them (zfsmJobHolders).
	$lock = zfsmJobLock(zfsmConvertLockFile($path));
	if (!$lock) return zfsmFailure($directory, $lock === false ? 'This folder is being converted already' : ZFSM_CONVERT_NO_LOCK);
	$ret = buildArrayRet();
	try {
		list($used, $containers) = zfsmConvertUse($path);
		$why = $containers && ($stop === null || !array_diff(array_keys($containers), explode(',', $stop))) ? '' : $used;
		if ($why === '') $why = zfsmConvertInTurn($path, $dataset_name, $clone, $containers, $ret);
	} finally {
		zfsmJobUnlock($lock);
	}
	if ($why !== '') $ret['failed'] = array($directory => $why) + $ret['failed'];
	else $ret['succeeded'][$directory] = 0;
	return $ret;
}
