<?php

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

// Everything this run makes lives in its own folder. On any exit, a failed check too, its tmpfs mounts come off and the folder goes.
$work = sys_get_temp_dir().'/zfsm-real-fs-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work, 0700);
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$GLOBALS['zfsm_mounted'] = array();
register_shutdown_function(function() use ($work) {
	// The containers' cgroups are the host's.
	foreach ($GLOBALS['running'] ?? array() as $id => $process) {
		proc_terminate($process);
		proc_close($process);
		@rmdir($GLOBALS['cgroups'].$id);
	}
	@rmdir('/sys/fs/cgroup/docker');
	drop_dataset($work.'/convert/files');
	foreach (array_reverse($GLOBALS['zfsm_mounted']) as $at) exec('umount '.escapeshellarg($at).' 2>/dev/null');
	exec('rm -rf --one-file-system '.escapeshellarg($work));
});
$root = $work.'/test-mount';
// What tank/My Share holds, wherever it is mounted (fixtures/convert_zfs).
$mount = $work.'/convert/files';
mkdir($work.'/bin');
mkdir($mount, 0700, true);
foreach (array('bin/zfs' => 'zfs.base', 'bin/zpool' => 'zpool', 'convert_zfs' => 'zfs', 'docker' => 'docker', 'virsh' => 'virsh') as $fixture => $name) {
	copy(__DIR__.'/fixtures/'.$fixture, $work.'/bin/'.$name);
	chmod($work.'/bin/'.$name, 0755);
}
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_CONVERT='.$work.'/convert');
mkdir($work.'/docker');
putenv('ZFSM_TEST_DOCKER='.$work.'/docker');
mkdir($work.'/vms');
putenv('ZFSM_TEST_VIRSH='.$work.'/vms');

// The progress feed, each message with the number of entries the new dataset held when it was sent.
$GLOBALS['zfsm_feed'] = array();
function publish($channel, $message) {
	global $mount;
	$held = is_dir($mount) ? count(scandir($mount)) - 2 : -1;
	$GLOBALS['zfsm_feed'][] = array(json_decode($message, true)['op'], $held);
	// The array starts stopping as this message goes out, when a test arms it.
	if (end($GLOBALS['zfsm_feed'])[0] === ($GLOBALS['zfsm_stop_at'] ?? '')) $GLOBALS['array']('Stopping');
}

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function check($condition, $message) {
	if ($condition) return;
	fwrite(STDERR, "FAILED: $message\n");
	exit(1);
}

function fill($dir) {
	mkdir($dir.'/sub dir', 0750, true);
	file_put_contents($dir.'/sub dir/file', 'payload');
	link($dir.'/sub dir/file', $dir.'/hardlink');
	symlink('sub dir/file', $dir.'/symlink');
	chmod($dir.'/sub dir/file', 0640);
}

function mount_tmpfs($path, $options = '') {
	exec('mount -t tmpfs '.$options.' tmpfs '.escapeshellarg($path), $out, $status);
	if ($status === 0) $GLOBALS['zfsm_mounted'][] = $path;
	return $status;
}

function shim($body, $name = 'rsync') {
	global $work;
	$bin = $work.'/shim';
	if (!is_dir($bin)) mkdir($bin);
	file_put_contents($bin.'/'.$name, "#!/bin/sh\n".$body."\n");
	chmod($bin.'/'.$name, 0755);
	putenv('PATH='.$bin.':'.getenv('PATH'));
}

mkdir($root);
$target = $root.'/My Share';
putenv('ZFSM_TEST_FILESYSTEM_MOUNT='.$root);
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');

// Unmounts tank/My Share and forgets it.
function drop_dataset($mount) {
	foreach (array('/at', '/2/at') as $file) {
		$at = (string)@file_get_contents(dirname($mount).$file);
		if ($at !== '') exec('umount '.escapeshellarg($at).' 2>/dev/null');
	}
	exec('rm -rf '.escapeshellarg($mount).' '.escapeshellarg(dirname($mount)).'/*');
	mkdir($mount);
}

function reset_tree($target, $mount, $root) {
	drop_dataset($mount);
	foreach (glob($root.'/*') ?: array() as $old) exec('rm -rf '.escapeshellarg($old));
	fill($target);
}

// Whether a convert left all as it was: the folder with its files, nothing beside it and no dataset.
function untouched($target, $mount, $root) {
	return is_file($target.'/sub dir/file') && glob($root.'/*_zfsm_*') === array() && !file_exists(dirname($mount).'/at');
}
$undone = 'Nothing was converted, and the folder is as it was. ';

// A dataset mounted inside a deleted directory must survive a forced delete.
mkdir($root.'/parent/inner', 0777, true);
file_put_contents($root.'/parent/own', 'x');
$mounted = mount_tmpfs($root.'/parent/inner');
check($mounted === 0, 'test needs a tmpfs mount');
file_put_contents($root.'/parent/inner/data', 'keep');
$result = deleteDirectory($root.'/parent', 1);
check(strpos(reset($result['failed']), 'mounted inside') !== false, 'delete around a mount must say why it refused');
check(is_file($root.'/parent/inner/data'), 'forced delete crossed a mount boundary');
check(is_file($root.'/parent/own'), 'refused delete still removed files beside the mount');
exec('umount '.escapeshellarg($root.'/parent/inner'));
exec('rm -rf '.escapeshellarg($root.'/parent'));

// A full filesystem must not cost the settings already saved.
$small = $work.'/small-fs';
mkdir($small);
$mounted = mount_tmpfs($small, '-o size=16k');
check($mounted === 0, 'test needs a tmpfs mount');
check(zfsmWriteFileAtomic($small.'/cfg', 'first'), 'a write that fits failed');
check(zfsmWriteFileAtomic($small.'/cfg', 'second') && file_get_contents($small.'/cfg') === 'second', 'a write did not replace the old file');
check(!zfsmWriteFileAtomic($small.'/cfg', str_repeat('x', 1024 * 1024)), 'a short write reported success');
check(file_get_contents($small.'/cfg') === 'second', 'a short write damaged the saved file');
check(glob($small.'/cfg.tmp*') === array(), 'a short write left its temp file');
exec('umount '.escapeshellarg($small));
rmdir($small);

// A child dataset's own mountpoint resolves to its parent: a forced delete would empty the child.
mkdir($root.'/mounted', 0777, true);
$mounted = mount_tmpfs($root.'/mounted');
check($mounted === 0, 'test needs a tmpfs mount');
file_put_contents($root.'/mounted/data', 'keep');
$result = deleteDirectory($root.'/mounted', 1);
check(empty($result['succeeded']), 'forced delete of a mount point reported success');
check(strpos(reset($result['failed']), 'itself a mount point') !== false, 'forced delete of a mount point must say why it refused');
check(is_file($root.'/mounted/data'), 'forced delete emptied a mounted filesystem');
putenv('ZFSM_TEST_MISSING_DATASET=tank/mounted');
$result = convertDirectory($root.'/mounted', 'tank');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
check(empty($result['succeeded']), 'converting a mount point reported success');
check(strpos(reset($result['failed']), 'itself a mount point') !== false, 'converting a mount point must say why it refused');
check(is_file($root.'/mounted/data'), 'converting a mount point lost its data');
exec('umount '.escapeshellarg($root.'/mounted'));
rmdir($root.'/mounted');

// A symlink to outside must not let delete reach the outside tree.
$outside = $work.'/outside';
mkdir($outside);
file_put_contents($outside.'/data', 'keep');
symlink($outside, $root.'/escape');
$result = deleteDirectory($root.'/escape', 1);
check(!empty($result['failed']), 'symlink to outside must be refused');
check(is_file($outside.'/data'), 'delete followed a symlink out of the dataset');
unlink($root.'/escape');

// A folder row can be a link to a folder of this dataset or another's: each action refuses it, naming the folder it points to.
mkdir($root.'/linked');
file_put_contents($root.'/linked/data', 'keep');
symlink('linked', $root.'/shortcut');
check(in_array($root.'/shortcut', listDirectories($root, array(), ''), true), 'a link to a folder has a row, which these cases need');
$why = 'Only a real folder can be changed here; this one is a link to '.$root.'/linked';
$refuses = function($action, $result) use ($root, $why) {
	check(empty($result['succeeded']) && reset($result['failed']) === $why, $action.' must refuse a link: '.json_encode($result));
	check(is_dir($root.'/linked') && is_link($root.'/shortcut'), $action.' must leave the link and its folder');
};
$refuses('a forced delete', deleteDirectory($root.'/shortcut', 1));
$refuses('a forced delete with a slash at its end', deleteDirectory($root.'/shortcut/', 1));
$refuses('a convert', convertDirectory($root.'/shortcut', 'tank'));
$refuses('a move', moveDirectory($root.'/shortcut', $root.'/moved'));
check(zfsmConvertPreview($root.'/shortcut', 'tank')['error'] === $why, 'the Convert dialog must say it too');
check(is_file($root.'/linked/data'), 'the folder a link points to must keep its files');
unlink($root.'/linked/data');
$refuses('a delete where the folder is empty', deleteDirectory($root.'/shortcut', 0));
unlink($root.'/shortcut');
rmdir($root.'/linked');

// A folder that is being rewritten, or holds or is in one that is, keeps its path; any other can move.
mkdir($root.'/films/old', 0755, true);
mkdir($root.'/films 2');
$lock = zfsmJobLock(zfsmJobLockFile('tank', 'rewrite'));
foreach (array('tank' => array(true, true, true), $root.'/films' => array(true, true, false), $root.'/films/old' => array(true, true, false)) as $what => $held) {
	ftruncate($lock, 0);
	rewind($lock);
	fwrite($lock, $what);
	foreach (array('/films', '/films/old', '/films 2') as $number => $name) {
		$result = moveDirectory($root.$name, $root.$name.' moved');
		$why = $held[$number] ? 'A rewrite of '.$what.' is running and would miss the files in this folder. Try again once it is done' : '';
		check((string)reset($result['failed']) === $why && is_dir($root.$name.($why === '' ? ' moved' : '')), 'a move of '.$name.' while '.$what.' is rewritten: '.json_encode($result));
		if ($why === '') rename($root.$name.' moved', $root.$name);
	}
}
putenv('ZFSM_TEST_MISSING_DATASET=tank/films');
$why = 'A rewrite of '.$what.' is running and would miss the files in this folder. Try again once it is done';
check(zfsmConvertPreview($root.'/films', 'tank')['error'] === $why, 'the Convert dialog must say it before the user confirms');
$result = convertDirectory($root.'/films', 'tank');
check($result['failed'] === array($root.'/films' => $why) && is_dir($root.'/films/old'), 'Convert must not move it either, and must name the folder picked: '.json_encode($result));

// tank/box below it is not mounted: its folder and what is in it are tank's files, which mounting tank/box would hide.
mkdir($root.'/box/show', 0755, true);
putenv("ZFSM_TEST_UNMOUNTED=tank/box\t".$root.'/box');
putenv('ZFSM_TEST_MISSING_DATASET=tank/box/show');
ftruncate($lock, 0);
rewind($lock);
fwrite($lock, 'tank');
$result = moveDirectory($root.'/box/show', $root.'/box/shown');
check(reset($result['failed']) === 'A rewrite of tank is running and would miss the files in this folder. Try again once it is done' && is_dir($root.'/box/show'), 'a rewrite of tank holds a folder of tank/box: '.json_encode($result));
zfsmJobUnlock($lock);
$result = moveDirectory($root.'/films', $root.'/box/films');
check(reset($result['failed']) === 'Directory move is outside its dataset or destination exists' && is_dir($root.'/films/old'), 'a move must not put a folder where tank/box would hide it: '.json_encode($result));
$result = zfsmConvertPreview($root.'/box/show', 'tank');
check($result['can_proceed'] === true, 'a folder of tank/box can still be converted: '.json_encode($result));
check(!empty(moveDirectory($root.'/box/show', $root.'/box/shown')['succeeded']), 'and renamed');
// A copy of tank with tank's mountpoint, not mounted.
putenv("ZFSM_TEST_UNMOUNTED=backup/tank\t".$root);
putenv('ZFSM_TEST_MISSING_DATASET=tank/box');
$result = zfsmConvertPreview($root.'/box', 'tank');
check($result['can_proceed'] === true, 'a folder is the mounted dataset\'s, not its copy\'s: '.json_encode($result));
putenv('ZFSM_TEST_UNMOUNTED');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
exec('rm -r '.escapeshellarg($root.'/box'));
check(!empty(moveDirectory($root.'/films/old', $root.'/films/new')['succeeded']), 'once the rewrite is done it can move');
exec('rm -r '.escapeshellarg($root.'/films').' '.escapeshellarg($root.'/films 2'));

// rm prints a line for each file it can't remove: 150 MB of them must not exhaust PHP's 128 MB, nor reach the answer.
mkdir($root.'/stuck');
shim('yes "rm: cannot remove: Operation not permitted" 2>/dev/null | head -c 150000000; exit 1', 'rm');
$result = deleteDirectory($root.'/stuck', 1);
unlink($work.'/shim/rm');
check(strlen((string)reset($result['failed'])) < 2 * ZFSM_KEEP_OUTPUT, 'a failed rm must give its first errors only: '.strlen((string)reset($result['failed'])).' bytes');
rmdir($root.'/stuck');

// Clean conversion: name with a space, identical tree, source gone, and the folder's own mode kept over a new dataset's 777.
reset_tree($target, $mount, $root);
chmod($target, 0750);
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']), 'conversion failed: '.json_encode($result));
check(file_get_contents($mount.'/sub dir/file') === 'payload', 'file not copied');
check(fileinode($mount.'/sub dir/file') === fileinode($mount.'/hardlink'), 'hardlink not preserved');
check(is_link($mount.'/symlink'), 'symlink not preserved');
check((fileperms($mount.'/sub dir/file') & 0777) === 0640, 'mode not preserved');
clearstatcache();
check((fileperms($target) & 0777) === 0750, 'the folder\'s own mode must be kept: '.decoct(fileperms($target) & 0777));
check(is_file($target.'/sub dir/file') && file_get_contents(dirname($mount).'/at') === $target, 'the dataset must be where the folder was');
check(glob($root.'/*_zfsm_*') === array(), 'temporary source left behind after success');

// A snapdir=visible .zfs in the new dataset is not a difference and must not be deleted.
reset_tree($target, $mount, $root);
mkdir($mount.'/.zfs');
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']), '.zfs broke verification: '.json_encode($result));
check(is_dir($mount.'/.zfs'), 'verification or copy touched .zfs');

// A real .zfs folder in the source can't live in a dataset: refuse before moving anything.
reset_tree($target, $mount, $root);
mkdir($target.'/.zfs');
file_put_contents($target.'/.zfs/mine', 'keep');
$result = convertDirectory($target, 'tank');
check(empty($result['succeeded']), 'a source .zfs folder must refuse the conversion');
check(is_file($target.'/.zfs/mine'), 'refused conversion lost the .zfs folder');
check(glob($root.'/*_zfsm_*') === array(), 'refused conversion moved the source');
exec('rm -rf '.escapeshellarg($target));

// A filesystem mounted inside the source: refuse before moving anything.
reset_tree($target, $mount, $root);
mkdir($target.'/inner');
$mounted = mount_tmpfs($target.'/inner');
check($mounted === 0, 'test needs a tmpfs mount');
file_put_contents($target.'/inner/data', 'keep');
$result = convertDirectory($target, 'tank');
check(strpos(reset($result['failed']) ?: '', 'mounted inside') !== false, 'a nested mount must refuse the conversion');
check(is_file($target.'/inner/data') && is_file($target.'/sub dir/file'), 'refused conversion changed the source');
check(glob($root.'/*_zfsm_*') === array(), 'refused conversion moved the source');
exec('umount '.escapeshellarg($target.'/inner'));

// In use: refused before anything moves, by the review and the convert, naming who. Each user is a real process, those with mounts of their own in
// a mount namespace of their own that starts as Docker's does; $1 is the folder, $2 the folder above it and $3 where it mounts one.
mkdir($work.'/config');
exec('mount --bind --make-shared '.escapeshellarg($root).' '.escapeshellarg($root), $out, $status);
check($status === 0, 'test needs a shared mount, as Unraid has at /mnt');
$GLOBALS['zfsm_mounted'][] = $root;
$uses = function($script, $own = true) use ($target, $root, $work) {
	$pipes = array();
	$process = proc_open(array_merge($own ? array('unshare', '--mount', '--propagation', 'slave') : array(), array('sh', '-c', $script.' && exec sleep 60', 'sh', $target, $root, $work.'/config')), array(), $pipes);
	$pid = proc_get_status($process)['pid'];
	for ($i = 0; $i < 100 && trim((string)@file_get_contents('/proc/'.$pid.'/comm')) !== 'sleep'; $i++) usleep(50000);
	check($i < 100, 'the process that uses the folder must start: '.$script);
	return array($process, $pid);
};
$users = array(
	'a mount of the folder' => array('mount --bind "$1" "$3"', 'process sleep (pid %d) has it or part of it mounted'),
	'a mount of a folder in it' => array('mount --bind "$1/sub dir" "$3"', 'process sleep (pid %d) has it or part of it mounted'),
	'a mount of the folder above it that shows no later mount' => array('mount --bind "$2" "$3" && mount --make-private "$3"', 'process sleep (pid %d) has a folder above it mounted, and would find it empty'),
	'one that it shares, but not with this server' => array('mount --bind "$2" "$3" && mount --make-private "$3" && mount --make-shared "$3"', 'process sleep (pid %d) has a folder above it mounted, and would find it empty'),
	'a file open below a mount of the folder above it' => array('mount --bind "$2" "$3" && exec 3>>"$3/My Share/sub dir/file"', 'process sleep (pid %d) is using '.$work.'/config/My Share/sub dir/file'),
	'a file open' => array('exec 3<"$1/sub dir/file"', 'process sleep (pid %d) is using '.$target.'/sub dir/file', false),
	'its working directory' => array('cd "$1/sub dir"', 'process sleep (pid %d) is using '.$target.'/sub dir', false),
);
foreach ($users as $how => $user) {
	reset_tree($target, $mount, $root);
	list($process, $pid) = $uses($user[0], $user[2] ?? true);
	$review = zfsmConvertPreview($target, 'tank');
	$result = convertDirectory($target, 'tank');
	proc_terminate($process);
	proc_close($process);
	$why = 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: '.sprintf($user[1], $pid);
	check($review === array('can_proceed' => false, 'error' => $why), 'the review, with '.$how.': '.json_encode($review));
	check($result['failed'] === array($target => $why) && empty($result['succeeded']), 'the convert, with '.$how.': '.json_encode($result));
	check(untouched($target, $mount, $root), 'a refused convert must move nothing, with '.$how);
}
$many = array();
for ($i = 0; $i < 12; $i++) $many[] = $uses('cd "$1"', false)[0];
list($why, $containers) = zfsmConvertUse($target);
foreach ($many as $process) {
	proc_terminate($process);
	proc_close($process);
}
check($containers === array() && substr_count($why, 'process sleep (pid ') === 10 && substr($why, -12) === '; and 2 more', 'ten are named, and how many more: '.$why);
// One that has the folder above it so that later mounts show, with no file open in it, finds the new dataset; one that uses a folder beside it is none of its users.
reset_tree($target, $mount, $root);
mkdir($root.'/My Share 2');
list($above) = $uses('mount --bind "$2" "$3" && cd "$3"');
list($beside) = $uses('cd "$1 2"', false);
$result = convertDirectory($target, 'tank');
foreach (array($above, $beside) as $process) {
	proc_terminate($process);
	proc_close($process);
}
check(!empty($result['succeeded']) && is_file($mount.'/sub dir/file'), 'neither may refuse a convert: '.json_encode($result));
check(strpos(zfsmConvertUse($root.'/no such folder')[0], 'What uses this folder could not be read') === 0, 'users that could not be read are not none');

// Used by containers alone, each a real process in a cgroup named as Docker names it, on fixtures/docker. $containers: letter => [what that holds of it, the script
// that uses the folder, '' for one that does not].
$cgroups = '/sys/fs/cgroup/docker/';
$running = array();
$adds = function($letter, $container) use ($uses, $work, $cgroups, &$running) {
	list($as, $script) = $container;
	$id = str_repeat($letter, 64);
	file_put_contents($work.'/docker/'.$id, $as."\n");
	touch($work.'/docker/'.$id.'.up');
	if ($script === '') return;
	list($process, $pid) = $uses($script);
	if (!is_dir($cgroups.$id)) mkdir($cgroups.$id, 0755, true);
	check(file_put_contents($cgroups.$id.'/cgroup.procs', $pid) !== false, 'test needs a cgroup of its own');
	file_put_contents($work.'/docker/'.$id.'.pid', $pid."\n");
	$running[$id] = $process;
};
// $second: another folder there is.
$contains = function($containers, $second = '') use ($adds, $target, $mount, $root, $work) {
	reset_tree($target, $mount, $root);
	if ($second !== '') fill($second);
	exec('rm -rf '.escapeshellarg($work.'/docker').'/* '.escapeshellarg($work.'/vms').'/*');
	file_put_contents($work.'/docker/sees', $target.'/sub dir/file');
	foreach ($containers as $letter => $container) $adds($letter, $container);
	$GLOBALS['zfsm_feed'] = array();
};
// Ends them, and gives what fixtures/docker was told to stop and start.
$told = function() use ($work, $cgroups, &$running) {
	foreach ($running as $id => $process) {
		proc_terminate($process);
		proc_close($process);
		if (is_dir($cgroups.$id)) rmdir($cgroups.$id);
	}
	$running = array();
	return file_exists($work.'/docker/log') ? file($work.'/docker/log', FILE_IGNORE_NEW_LINES) : array();
};
$db = str_repeat('a', 64);
$web = str_repeat('b', 64);
$app = array('a' => array('false false bridge 2026-12-01T00:00:00Z db', 'mount --bind "$1" "$3"'), 'b' => array('false false container:'.$db.' 2026-12-01T00:00:01Z web', ''));
$in_use = 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: ';
$its = 'container db has it or part of it mounted';
$both = array('stop -t 10 web, its folder there', 'stop -t 10 db, its folder there', 'start db, its folder there', 'start web, its folder there');
$say = 'Containers running again';
$contains($app);
file_put_contents($work.'/docker/'.$db.'.run', 'ls '.escapeshellarg($root).' > '.escapeshellarg($work.'/beside')."\n");
$review = zfsmConvertPreview($target, 'tank');
$result = convertDirectory($target, 'tank', true, $web.','.$db);
$log = $told();
check(file($work.'/beside', FILE_IGNORE_NEW_LINES) === array('My Share'), 'the old folder is gone before they start: '.file_get_contents($work.'/beside'));
check(array($review['can_proceed'], $review['stop']) === array(true, array($db => 'db', $web => 'web (on the network of db)')), 'the review names each it would stop: '.json_encode($review));
check(array($result['succeeded'], $result['failed'], $result['said']) === array(array($target => 0), array(), array($say => 'db, web')) && $log === $both, 'they are stopped for the convert and started again after it: '.json_encode(array($result, $log)));
check(file_get_contents(dirname($mount).'/at') === $target && glob($root.'/*_zfsm_*') === array(), 'and the folder is a dataset by then');
$feed = $GLOBALS['zfsm_feed'];
check(array_slice($feed, 0, 2) === array(array('start_directory_copy', 0), array('convert_containers', 0)) && array_slice(array_column($feed, 0), -3) === array('stop_directory_copy', 'convert_containers', 'stop_directory_copy'), 'nothing is copied before they stop, and the row ends once they are back: '.json_encode($feed));
$real_rsync = trim((string)shell_exec('command -v rsync'));
// A convert that stops containers runs by itself: started again they would find the folder of another away from its place. Others run beside each other.
$turn = 'Another folder is being converted now. A convert that stops containers or VMs runs by itself, so try again once that one is done';
$beside = $work.'/state/convert/containers.lock';
foreach (array(array($app, LOCK_SH, false), array($app, LOCK_EX, false), array(array(), LOCK_EX, false), array(array(), LOCK_SH, true)) as list($containers, $how, $runs)) {
	$contains($containers);
	$lock = zfsmJobLock($beside, false, $how);
	$result = convertDirectory($target, 'tank', true, $db.','.$web);
	zfsmJobUnlock($lock);
	$log = $told();
	check($runs ? $result['succeeded'] === array($target => 0) : $result['failed'] === array($target => $turn) && $log === array() && untouched($target, $mount, $root), 'beside another convert: '.json_encode(array(count($containers), $how, $result, $log)));
}
foreach (array(array($app, "1 1\n"), array(array(), "0 1\n")) as list($containers, $held)) {
	$contains($containers);
	shim('f='.escapeshellarg($beside).'; flock -ns "$f" true; s=$?; flock -nx "$f" true; echo "$s $?" > '.escapeshellarg($work.'/held').'; exec '.escapeshellarg($real_rsync).' "$@"');
	$result = convertDirectory($target, 'tank', false, $db.','.$web);
	unlink($work.'/shim/rsync');
	$told();
	check($result['succeeded'] === array($target => 0) && file_get_contents($work.'/held') === $held, 'what it holds while it runs: '.json_encode(array($result, @file_get_contents($work.'/held'))));
}
// Only those its review named: none stops else, nor when something besides containers uses it too.
foreach (array('', $db, $web) as $reviewed) {
	$contains($app);
	$result = convertDirectory($target, 'tank', true, $reviewed);
	$log = $told();
	check($result['failed'] === array($target => $in_use.$its) && $log === array() && untouched($target, $mount, $root), 'one the review did not name: '.json_encode(array($reviewed, $result, $log)));
}
$contains($app);
list($process, $pid) = $uses('cd "$1"', false);
$review = zfsmConvertPreview($target, 'tank');
$result = convertDirectory($target, 'tank', true, $db.','.$web);
proc_terminate($process);
proc_close($process);
$log = $told();
check($review === array('can_proceed' => false, 'error' => (string)reset($result['failed'])) && $log === array() && strpos($review['error'], $its) !== false && strpos($review['error'], 'process sleep (pid '.$pid.') is using ') !== false, 'a process of the server too: '.json_encode(array($review, $result, $log)));
// A file open through /mnt/user is a container's when it is closed once that one stopped, else not.
copy(trim((string)shell_exec('command -v sleep')), $work.'/bin/shfs');
chmod($work.'/bin/shfs', 0755);
$opened = array();
foreach (array(true, false) as $its_own) {
	$contains($app);
	$shfs = proc_open(array('sh', '-c', 'exec 3<"$1"; exec "$2" 60', 'sh', $target.'/sub dir/file', $work.'/bin/shfs'), array(), $pipes);
	$pid = proc_get_status($shfs)['pid'];
	for ($i = 0; $i < 100 && trim((string)@file_get_contents('/proc/'.$pid.'/comm')) !== 'shfs'; $i++) usleep(50000);
	if ($its_own) file_put_contents($work.'/docker/'.$db.'.pid', $pid."\n", FILE_APPEND);
	$opened[] = array_keys(zfsmConvertPreview($target, 'tank')['stop'] ?? array());
	$GLOBALS['zfsm_feed'] = array();
	$result = convertDirectory($target, 'tank', true, $db.','.$web);
	proc_terminate($shfs);
	proc_close($shfs);
	$opened[] = array(reset($result['failed']), $told() === $both, in_array('directory_copy', array_column($GLOBALS['zfsm_feed'], 0), true));
}
// The second stops before the copy.
check($opened === array(array($db, $web), array(false, true, true), array($db, $web), array($undone.$in_use.$target.'/sub dir/file is open through /mnt/user', true, false)) && untouched($target, $mount, $root), 'a file open through the user shares: '.json_encode($opened));
// The convert fails: they start again, on the folder as it was. One that can't stop ends it.
$contains($app);
file_put_contents($work.'/docker/'.$db.'.stop', 'permission denied');
$result = convertDirectory($target, 'tank', true, $db.','.$web);
check($result['failed'] === array($target => $undone.'A container could not be stopped: Error response from daemon: cannot stop container: db: permission denied')
	&& $result['said'] === array($say => 'db, web') && $told() === $both && untouched($target, $mount, $root), 'one that can\'t be stopped: '.json_encode($result));
$contains($app);
file_put_contents($work.'/docker/'.$web.'.stop', 'permission denied');
$result = convertDirectory($target, 'tank', true, $db.','.$web);
check($result['said'] === array($say => 'web') && $told() === array($both[0], $both[3]) && untouched($target, $mount, $root), 'nor is one named that was not asked to stop: '.json_encode($result));
putenv('ZFSM_TEST_FREE=1');
$contains($app);
$result = convertDirectory($target, 'tank', false, $db.','.$web);
putenv('ZFSM_TEST_FREE');
check(strpos((string)reset($result['failed']), $undone.'Not enough free space: ') === 0 && !isset($result['said']) && $told() === array() && untouched($target, $mount, $root), 'none stops for a copy that does not fit: '.json_encode($result));
putenv('ZFSM_TEST_SWAP=unmounted');
$contains($app);
$result = convertDirectory($target, 'tank', true, $db.','.$web);
check(count($result['failed']) === 1 && $result['said'] === array($say => 'db, web') && $told() === $both && untouched($target, $mount, $root), 'a swap that fails: '.json_encode($result));
// The folder's files are elsewhere by the end: started now, they would make an empty folder there.
putenv('ZFSM_TEST_SWAP=taken');
$contains($app);
$result = convertDirectory($target, 'tank', true, $db.','.$web);
putenv('ZFSM_TEST_SWAP');
$log = $told();
$not = 'It was stopped for the convert and is not started again: ';
check(count($result['failed']) === 3 && array_slice($result['failed'], 1) === array('container db' => $not.'The folder is not in its place', 'container web' => $not.'The folder is not in its place') && !isset($result['said']) && $log === array_slice($both, 0, 2), 'a folder that is not back: '.json_encode(array($result, $log)));
// A schedule with Convert New Folders (zfsmScheduleConvertRun) stops any that use it, and tells it once: the next run has nothing new. It clones the first files of a pool only when its review
// named the same Unraid.
$notices = array();
$notify = function($title, $text, $type, $news, $notice) use (&$notices) { $notices[] = array($title, $text, $type, $news); };
file_put_contents($work.'/bclone', "1\n");
$GLOBALS['zfsm_bclone_param'] = $work.'/bclone';
putenv('ZFSM_TEST_BCLONE=enabled');
$kept = zfsmConvertKept($target);
$cloned = array();
foreach (array('6.12', '', zfsmCloneTurnsOn('tank')) as $agreed) {
	$contains($app);
	@unlink($work.'/cloned');
	shim('echo ran > '.escapeshellarg($work.'/cloned').'; exec /bin/cp "$@"', 'cp');
	file_put_contents($work.'/docker/'.$db.'.run', '/bin/cp '.escapeshellarg($kept).' '.escapeshellarg($work.'/kept')."\n");
	for ($i = 0; $i < 2; $i++) zfsmScheduleConvertRun(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => $agreed), $notify);
	$cloned[] = file_exists($work.'/cloned');
	check($told() === $both && file_get_contents(dirname($mount).'/at') === $target && is_file($target.'/sub dir/file') && glob($root.'/*_zfsm_*') === array(), 'a schedule converts a folder that containers use: '.json_encode($notices));
	list($path, , $dataset, $stopped) = json_decode(file_get_contents($work.'/kept'), true);
	unlink($work.'/kept');
	check(array($path, $dataset, array_column($stopped, 'name'), is_file($kept)) === array($target, 'tank/My Share', array('db', 'web'), false), 'which it stops is kept until they run again, in case it is killed: '.json_encode($stopped));
	check($notices === array(array('ZFS Directory Convert', 'New folders of tank converted to datasets: My Share.', 'now', true)), 'and tells it once: '.json_encode($notices));
	$notices = array();
}
// While another convert runs, the next run does it.
$contains($app);
$lock = zfsmJobLock($beside, false, LOCK_SH);
$began = microtime(true);
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''), 2);
$waited = microtime(true) - $began;
zfsmJobUnlock($lock);
$waits = 'Schedule 0a1b2c3d: ZFS Directory Convert: another folder is being converted now, so the next run converts the new folders';
check($each === array(array(), array(), false, array()) && untouched($target, $mount, $root) && substr_count((string)@file_get_contents(zfsmLogFile()), $waits) === 1 && $waited >= 1 && $waited < 10, 'beside another convert, after a wait: '.json_encode(array($each, $waited)));
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
check($told() === $both && $each === array(array('My Share'), array(), true, array()), 'and then does: '.json_encode($each));
// One that ends within the wait is waited for.
$contains($app);
$pipes = array();
$other = proc_open(array('flock', '-s', $beside, 'sleep', '1'), array(), $pipes);
for ($i = 0; $i < 100 && ($lock = zfsmJobLock($beside, false)); $i++) {
	zfsmJobUnlock($lock);
	usleep(10000);
}
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
proc_close($other);
check($lock === false && $told() === $both && $each === array(array('My Share'), array(), true, array()), 'or does once that one is done: '.json_encode($each));
// What it waited for may have changed what uses a folder, or have converted it: neither is told as the folder's fault.
file_put_contents($work.'/each.php', '<?php require '.var_export(realpath(__DIR__.'/../zfs.master/backend/ZFSMOperations.php'), true).'; echo json_encode(zfsmScheduleConvertEach(array("id" => "0a1b2c3d", "dataset" => "tank", "convert" => "")));');
$meanwhile = function($does) use ($work) {
	@unlink(zfsmLogFile());
	$turn = zfsmConvertTurn(true);
	$pipes = array();
	$run = proc_open(array(PHP_BINARY, '-n', $work.'/each.php'), array(1 => array('pipe', 'w')), $pipes);
	usleep(1500000);
	check(proc_get_status($run)['running'], 'the run must wait');
	$does($turn);
	$last = buildArrayRet();
	zfsmConvertTurnEnd($turn, $last);
	$each = json_decode(stream_get_contents($pipes[1]), true);
	proc_close($run);
	return $each;
};
$contains(array());
$each = $meanwhile(function() use ($adds, $app) { foreach ($app as $letter => $container) $adds($letter, $container); });
check($told() === $both && $each === array(array('My Share'), array(), true, array()), 'containers that started during the wait are stopped: '.json_encode($each));
$contains(array());
$each = $meanwhile(function($turn) use ($target) { check(convertDirectory($target, 'tank', false, '', $turn)['failed'] === array(), 'the convert it waits for'); });
check($each === array(array(), array(), false, array()) && !preg_grep('/ Schedule 0a1b2c3d: /', @file(zfsmLogFile()) ?: array()) && is_file($target.'/sub dir/file'), 'a folder converted during the wait is none of its own: '.json_encode($each));
// Folders in a row that need the same container have it stopped once; one that no folder to come needs starts in between.
$above = 'mount --bind "$2" "$3" && mount --make-private "$3"';
$row = array('a' => array($app['a'][0], $above), 'b' => $app['b'], 'c' => array('false false bridge 2026-12-01T00:00:02Z cache', 'mount --bind "$1" "$3"'));
$two = array($target, $target.' 2');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share,tank/My Share 2');
@unlink(zfsmLogFile());
$contains($row, $two[1]);
$adds('d', array('false false bridge 2026-11-01T00:00:00Z old', 'mount --bind "$1 2" "$3"'));
// As cache starts, and then db: each .stopped file there is.
foreach (array('c', 'a') as $letter) file_put_contents($work.'/docker/'.str_repeat($letter, 64).'.run', 'cat '.escapeshellarg($work.'/state/convert').'/*.stopped > '.escapeshellarg($work.'/kept-'.$letter)."\n");
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
$log = array_map(function($line) { return explode(',', $line)[0]; }, $told());
check($each === array(array('My Share', 'My Share 2'), array(), true, array()) && $log === array('stop -t 10 web', 'stop -t 10 db', 'stop -t 10 cache', 'start cache', 'stop -t 10 old', 'start old', 'start db', 'start web') && is_file($two[1].'/sub dir/file'), 'two folders in a row: '.json_encode(array($each, $log)));
$left = array_map(function($letter) use ($work) {
	$kept = json_decode((string)@file_get_contents($work.'/kept-'.$letter), true);
	return array($kept[0] ?? '', array_column($kept[3] ?? array(), 'name'));
}, array('c', 'a'));
check($left === array(array($target, array('db', 'cache', 'web')), array($two[1], array('db', 'web', 'old'))) && glob($work.'/state/convert/*.stopped') === array(), 'those stopped are written down until they run again, for the folder in turn: '.json_encode($left));
$again = array_values(preg_filter('/^.*? Schedule 0a1b2c3d: ZFS Directory Convert: Containers running again: /', '', file(zfsmLogFile(), FILE_IGNORE_NEW_LINES)));
check($again === array('cache', 'old, db, web'), 'the log says which run again, and when: '.json_encode($again));
// One whose name no dataset can have needs none stopped, so its run is one beside others.
$movies = $target.' (4K)';
$contains($app, $movies);
$adds('d', array('false false bridge 2026-11-01T00:00:00Z old', 'mount --bind "$1 (4K)" "$3"'));
$needs = zfsmConvertNeeds(array($movies, $target), 'tank', false);
$stops = zfsmConvertUse($movies)[1];
check($told() === array() && $stops !== array() && $needs === array($movies => array(), $target => array($db, $web)), 'which containers each needs stopped: '.json_encode($needs));
// The first left away from its place: all that are stopped stay so, as Docker would make an empty folder there.
$contains($row, $two[1]);
putenv('ZFSM_TEST_SWAP=taken');
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
putenv('ZFSM_TEST_SWAP');
$log = array_map(function($line) { return explode(',', $line)[0]; }, $told());
check($each[0] === array() && $log === array('stop -t 10 web', 'stop -t 10 db', 'stop -t 10 cache') && array_intersect_key($each[1], array('container db' => 0, 'container cache' => 0, 'container web' => 0)) === array_fill_keys(array('container db', 'container cache', 'container web'), $not.'The folder is not in its place'), 'a folder away: '.json_encode(array($each, $log)));
zfsmScheduleConvertForget('tank');
// The second refused before anything is stopped for it, with the first's containers held: the next run tries it again.
$contains($row, $two[1]);
shim('case "$*" in *"My Share 2"*) printf "9999999999999999\t%s\n" "$5"; exit 0 ;; esac; exec /usr/bin/du "$@"', 'du');
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
unlink($work.'/shim/du');
$told();
check($each[0] === array('My Share') && array_keys($each[1]) === array($two[1]) && strpos($each[1][$two[1]], 'waits for Run Now') === false
	&& json_decode(file_get_contents(zfsmScheduleConvertFile('tank')), true) === array(md5($two[1]) => false), 'the second has no room: '.json_encode($each));
zfsmScheduleConvertForget('tank');
// Only those that use a folder that is away: another that is stopped for a folder to come starts after that one.
$contains($app);
$ids = array('db' => $db, 'cache' => str_repeat('c', 64));
$adds('c', array('false false bridge 2026-12-01T00:00:02Z cache', ''));
$turn = zfsmConvertTurn(true, array($target => array($db), '/later' => array($ids['cache'])));
$turn->held = zfsmContainersToStop(array_values($ids));
zfsmContainersStop($turn->held);
$turn->needs[$target][] = $web;
$turn->place = array($target, $target.' 2', 'tank/My Share');
fill($target.' 2');
$answers = array(buildArrayRet(), buildArrayRet());
zfsmConvertRelease($turn, $target, $answers[0]);
$waiting = array_column($turn->held, 'name');
zfsmConvertRelease($turn, '/later', $answers[1]);
zfsmConvertTurnEnd($turn, $answers[1]);
$log = $told();
check(array_keys($answers[0]['failed']) === array('container db', 'container web') && $waiting === array('cache') && $answers[1]['said'] === array($say => 'cache') && end($log) === 'start cache, its folder there', 'one that does not use it: '.json_encode(array($answers, $waiting, $log)));
// Folders that no container uses are converted beside another convert; one that is used by now waits for the next run.
$contains(array());
$lock = zfsmJobLock($beside, false, LOCK_SH);
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''), 0);
zfsmJobUnlock($lock);
check($each === array(array('My Share'), array(), true, array()), 'beside another convert: '.json_encode($each));
$turn = zfsmConvertTurn(false, array($target => array()));
$contains($app);
$result = convertDirectory($target, 'tank', true, '', $turn);
$last = buildArrayRet();
zfsmConvertTurnEnd($turn, $last);
check($told() === array() && $last === buildArrayRet() && strpos($result['failed'][$target], $its) !== false && untouched($target, $mount, $root), 'and none is stopped beside one: '.json_encode($result));
// One that a program holds as well: its containers start as soon as it is refused, and it is tried again.
$contains(array_slice($row, 0, 2), $two[1]);
list($program) = $uses('cd "$1 2"', false);
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
proc_terminate($program);
proc_close($program);
check(array($each[0], array_keys($each[1]), $each[2]) === array(array('My Share'), array($two[1]), true) && $told() === $both
	&& json_decode(file_get_contents(zfsmScheduleConvertFile('tank')), true) === array(md5($two[1]) => false), 'the second in use: '.json_encode($each));
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
check($cloned === array(false, false, true), 'cloned only as its review said: '.json_encode($cloned));
unlink($work.'/shim/cp');
unlink($work.'/bclone');
unset($GLOBALS['zfsm_bclone_param']);
putenv('ZFSM_TEST_BCLONE');
drop_dataset($mount);
exec('umount '.escapeshellarg($root));

// Cloning only where the pool can: OpenZFS 2.2+ with zfs_bclone_enabled=1 and the feature enabled on that pool.
$bclone = $work.'/bclone';
file_put_contents($bclone, "1\n");
$GLOBALS['zfsm_bclone_param'] = $bclone;
putenv('ZFSM_TEST_BCLONE=active');
check(zfsmBlockCloning('tank/data'), 'an active block_cloning feature must allow cloning');
check(!zfsmBlockCloning('other/data'), 'another pool must be asked about its own feature');
putenv('ZFSM_TEST_BCLONE=enabled');
check(zfsmBlockCloning('tank/data'), 'an enabled block_cloning feature must allow cloning');
putenv('ZFSM_TEST_BCLONE=disabled');
check(!zfsmBlockCloning('tank/data'), 'a disabled block_cloning feature must not clone');
putenv('ZFSM_TEST_BCLONE');
check(!zfsmBlockCloning('tank/data'), 'a pool without the feature must not clone');
putenv('ZFSM_TEST_BCLONE=active');
// A new encrypted dataset gets its own key, so ZFS would copy every file in full.
putenv('ZFSM_TEST_ENCRYPTION=aes-256-gcm');
check(!zfsmBlockCloning('tank/data'), 'an encrypted dataset must not clone');
putenv('ZFSM_TEST_ENCRYPTION');
putenv('ZFSM_TEST_GET_FAIL=tank/data');
check(!zfsmBlockCloning('tank/data'), 'an unreadable encryption setting must not clone');
putenv('ZFSM_TEST_GET_FAIL');
file_put_contents($bclone, "0\n");
check(!zfsmBlockCloning('tank/data'), 'zfs_bclone_enabled=0 must not clone');
unlink($bclone);
check(!zfsmBlockCloning('tank/data'), 'OpenZFS without zfs_bclone_enabled must not clone');

// The review: whether the files are cloned, and the first Unraid that still writes to the pool after its first clone (module/zfs/brt.c).
file_put_contents($bclone, "1\n");
reset_tree($target, $mount, $root);
$turns_on = function($bclone_state, $endian) {
	putenv('ZFSM_TEST_BCLONE='.$bclone_state);
	putenv($endian === null ? 'ZFSM_TEST_BCLONE_ENDIAN' : 'ZFSM_TEST_BCLONE_ENDIAN='.$endian);
	return zfsmCloneTurnsOn('tank');
};
$states = array($turns_on('enabled', 'enabled'), $turns_on('enabled', null), $turns_on('enabled', 'disabled'), $turns_on('enabled', 'fail'), $turns_on('active', 'enabled'), $turns_on('disabled', 'enabled'), $turns_on('fail', 'enabled'));
check($states === array('7.3', '7.0', '7.0', null, '', '', null), 'a first clone needs 7.3 with the endian feature, 7.0 without; active or missing turns nothing on; an unread pool is unknown: '.json_encode($states));
putenv('ZFSM_TEST_BCLONE=enabled');
putenv('ZFSM_TEST_BCLONE_ENDIAN=enabled');
// The new dataset can't be read before it exists, as real zfs answers, so the review must ask its parent.
putenv('ZFSM_TEST_GET_FAIL=tank/My Share');
$preview = zfsmConvertPreview($target, 'tank');
putenv('ZFSM_TEST_GET_FAIL');
check($preview === array('can_proceed' => true, 'clones' => true, 'blocker' => '', 'turns_on' => '7.3', 'stop' => array(), 'vms' => array(), 'vm_seconds' => 60), 'a pool cloning for the first time says what that turns on: '.json_encode($preview));
// Each reason the files are copied instead: encrypted, switched off, or no block cloning at all.
$blockers = array();
putenv('ZFSM_TEST_ENCRYPTION=aes-256-gcm');
$blockers[] = zfsmConvertPreview($target, 'tank');
putenv('ZFSM_TEST_ENCRYPTION');
file_put_contents($bclone, "0\n");
$blockers[] = zfsmConvertPreview($target, 'tank');
unlink($bclone);
$blockers[] = zfsmConvertPreview($target, 'tank');
file_put_contents($bclone, "1\n");
check(array_map(function($answer) { return array($answer['clones'] ?? null, $answer['blocker'] ?? null, $answer['turns_on'] ?? null); }, $blockers) === array(array(false, 'encrypted', ''), array(false, 'switched off', ''), array(false, 'no feature', '')), 'each copy says why: '.json_encode($blockers));
// A review that can't tell refuses, rather than saying "copied" while the convert would clone.
$unread = array();
putenv('ZFSM_TEST_GET_FAIL=tank');
$unread[] = zfsmConvertPreview($target, 'tank');
putenv('ZFSM_TEST_GET_FAIL');
putenv('ZFSM_TEST_BCLONE=fail');
$unread[] = zfsmConvertPreview($target, 'tank');
putenv('ZFSM_TEST_BCLONE=enabled');
check(array_column($unread, 'can_proceed') === array(false, false) && array_column($unread, 'error') === array('Whether the files can be cloned could not be read', 'Whether the files can be cloned could not be read'), 'an unread encryption or feature refuses the review: '.json_encode($unread));
$preview = zfsmConvertPreview($root.'/no such folder', 'tank');
check(($preview['can_proceed'] ?? true) === false && ($preview['error'] ?? '') !== '', 'a folder that can\'t be converted is refused in the review: '.json_encode($preview));
putenv('ZFSM_TEST_BCLONE_ENDIAN');
putenv('ZFSM_TEST_BCLONE=active');
unlink($bclone);

// With cloning off, cp never runs and rsync copies as before.
$real_cp = trim((string)shell_exec('command -v cp'));
$cp_log = $work.'/cp-log';
@unlink($cp_log);
reset_tree($target, $mount, $root);
shim('echo ran >> '.escapeshellarg($cp_log).'; exit 1', 'cp');
$GLOBALS['zfsm_feed'] = array();
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']) && !file_exists($cp_log), 'cp ran without block cloning: '.json_encode($result));
check(!in_array('clone_directory', array_column($GLOBALS['zfsm_feed'], 0), true), 'the row said cloning without block cloning: '.json_encode($GLOBALS['zfsm_feed']));

// With cloning on, the clone alone must give a copy that verifies: this rsync copies nothing, it only checks.
file_put_contents($bclone, "1\n");
unlink($work.'/shim/cp');
reset_tree($target, $mount, $root);
shim('case "$*" in *--version*|*--dry-run*) exec '.escapeshellarg($real_rsync).' "$@";; esac; exit 0');
$GLOBALS['zfsm_feed'] = array();
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']), 'a cloned copy did not verify: '.json_encode($result));
// The copy dialog and the row's "Cloning files" come before cp copies anything.
check($GLOBALS['zfsm_feed'] === array(array('start_directory_copy', 0), array('clone_directory', 0), array('stop_directory_copy', 3)), 'progress came after the clone: '.json_encode($GLOBALS['zfsm_feed']));

// A convert its review said would copy never clones, even where it now could.
reset_tree($target, $mount, $root);
shim('exec '.escapeshellarg($real_rsync).' "$@"');
$GLOBALS['zfsm_feed'] = array();
// A disk with a hole, as VMs have them: its copy takes no more room.
$disk = fopen($target.'/vdisk1.img', 'w');
ftruncate($disk, 64 << 20);
fseek($disk, 32 << 20);
fwrite($disk, random_bytes(1 << 20));
fclose($disk);
$was = array(hash_file('sha256', $target.'/vdisk1.img'), 64 << 20);
$result = convertDirectory($target, 'tank', false);
clearstatcache();
$is = stat($target.'/vdisk1.img');
check(array(hash_file('sha256', $target.'/vdisk1.img'), $is['size']) === $was && $is['blocks'] * 512 < 4 << 20, 'a copied disk keeps its holes: '.json_encode(array($is['size'], $is['blocks'])));
check(!empty($result['succeeded']) && !in_array('clone_directory', array_column($GLOBALS['zfsm_feed'], 0), true), 'a convert reviewed as a copy still cloned: '.json_encode(array($result, $GLOBALS['zfsm_feed'])));

// cp prints a line for each file it can't copy: 150 MB of them must not stop rsync from finishing the job.
reset_tree($target, $mount, $root);
shim('exec '.escapeshellarg($real_rsync).' "$@"');
shim('yes "cp: cannot create regular file: No space left on device" 2>/dev/null | head -c 150000000; exit 1', 'cp');
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']) && file_get_contents($mount.'/sub dir/file') === 'payload', 'a cp that printed 150 MB of errors stopped the copy: '.json_encode($result));

// A real cp that fails partway through a file, here on a file-size limit, leaves it short; rsync must finish it.
reset_tree($target, $mount, $root);
$big = str_repeat('z', 65536);
file_put_contents($target.'/big', $big);
@unlink($cp_log);
shim('exec '.escapeshellarg($real_rsync).' "$@"');
shim("trap '' XFSZ; ulimit -f 1; ".escapeshellarg($real_cp).' "$@"; status=$?; for last; do :; done; echo "$status $(stat -c %s "${last}big")" > '.escapeshellarg($cp_log).'; exit $status', 'cp');
$result = convertDirectory($target, 'tank');
$cp_left = explode(' ', trim((string)@file_get_contents($cp_log)));
check(count($cp_left) === 2 && $cp_left[0] !== '0' && (int)$cp_left[1] < strlen($big), 'cp must have failed partway through the file: '.implode(' ', $cp_left));
check(!empty($result['succeeded']) && file_get_contents($mount.'/big') === $big && file_get_contents($mount.'/sub dir/file') === 'payload', 'rsync did not finish a failed clone: '.json_encode($result));
unlink($work.'/shim/cp');
unlink($bclone);
putenv('ZFSM_TEST_BCLONE');

// A convert that fails leaves the folder where it was and removes its dataset; while that fills it is as closed as the folder, not a share's 777.
$fails = function($why, $case) use ($target, $mount, $root, $undone) {
	$result = convertDirectory($target, 'tank');
	check(empty($result['succeeded']) && $result['failed'] === array($target => $undone.$why), $case.' says so: '.substr(json_encode($result), 0, 1000));
	check(untouched($target, $mount, $root), $case.' must leave all as it was');
};
$version = 'case "$*" in *--version*) exec '.escapeshellarg($real_rsync).' "$@";; esac; ';
$modes = $work.'/modes';
reset_tree($target, $mount, $root);
chmod($target, 0700);
shim($version.'stat -c "%a %u" '.escapeshellarg($root).'/*_zfsm_new_* > '.escapeshellarg($modes).'; exit 23');
$fails('rsync failed with exit code 23', 'a failed rsync');
check(file_get_contents($modes) === "700 0\n", 'the dataset must have the folder\'s mode and owner while it fills: '.file_get_contents($modes));
// A copy that exits 0 but differs.
shim($version.'case "$*" in *--dry-run*) echo ">f..T...... sub dir/file"; exit 0;; esac; exit 0');
$fails('The copy did not verify (1 differing, first: >f..T...... sub dir/file)', 'a copy that differs');
// One that differs in every one of 3 million files: counted within PHP's 128 MB.
shim($version.'case "$*" in *--dry-run*) yes ">f..T...... sub dir/file" 2>/dev/null | head -n 3000000; exit 0;; esac; exit 0');
$fails('The copy did not verify (3000000 differing, first: >f..T...... sub dir/file)', 'a copy that differs in every file');
shim('exit 127');
$result = convertDirectory($target, 'tank');
check($result['failed'] === array($target => 'Unable to run rsync') && untouched($target, $mount, $root), 'a missing rsync: '.json_encode($result));

// Written to once the check had read it: found before the dataset takes its place, and what was written stays.
$real = $version.escapeshellarg($real_rsync).' "$@"; code=$?; case "$*" in *--checksum*) ';
shim($real.'echo more >> '.escapeshellarg($target.'/sub dir/new').';; esac; exit $code');
$result = convertDirectory($target, 'tank');
check(preg_match('~^'.preg_quote($undone).'The folder changed while it was copied \([12] differing, first: \S+ sub dir/(new)?\)$~D', (string)reset($result['failed'])) === 1, 'a file written during the check: '.json_encode($result));
check(untouched($target, $mount, $root) && file_get_contents($target.'/sub dir/new') === "more\n", 'what was written during the check must stay');
// An edit that keeps the file's size and time, as a music tagger can, shows in its change time alone.
reset_tree($target, $mount, $root);
$file = $target.'/sub dir/file';
clearstatcache();
$was = array(filesize($file), filemtime($file));
$kept_time = 'touch -r "$f" '.escapeshellarg($work.'/time').'; printf X | dd of="$f" conv=notrunc 2>/dev/null; touch -r '.escapeshellarg($work.'/time').' "$f"';
shim($real.'f='.escapeshellarg($file).'; '.$kept_time.';; esac; exit $code');
$result = convertDirectory($target, 'tank');
clearstatcache();
check(preg_match('~^'.preg_quote($undone).'The folder changed while it was copied \((sub dir/file|hardlink)\)$~D', (string)reset($result['failed'])) === 1 && untouched($target, $mount, $root)
	&& array(filesize($file), filemtime($file)) === $was && file_get_contents($file)[0] === 'X', 'an edit that keeps size and time: '.json_encode($result));
shim('exit 3', 'find');
shim('exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank');
unlink($work.'/shim/find');
check($result['failed'] === array($target => $undone.'Whether the folder changed while it was copied could not be read: find failed (exit 3)') && untouched($target, $mount, $root), 'change times that can\'t be read: '.json_encode($result));
reset_tree($target, $mount, $root);
// Compared again only once nothing can write to it by its name; a comparison that fails does not say the folder changed.
$last = 'case "$*" in *--checksum*) ;; *--dry-run*) ';
shim($last.'exit 23;; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank');
check($result['failed'] === array($target => $undone.'Whether the folder changed while it was copied could not be read: rsync exit code 23') && untouched($target, $mount, $root), 'a last comparison that fails: '.json_encode($result));
shim($last.'[ ! -e '.escapeshellarg($target).' ] || echo "still there";; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank');
check($result['failed'] === array() && is_file($target.'/sub dir/file'), 'the last look comes once the folder is renamed: '.json_encode($result));
reset_tree($target, $mount, $root);
// Another folder made there meanwhile must not end up under the dataset.
shim($last.'mkdir -p '.escapeshellarg($target.'/another').';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank');
$kept = glob($root.'/*_zfsm_tmp_*');
check(count($kept) === 1 && is_file($kept[0].'/sub dir/file') && is_dir($target.'/another')
	&& $result['failed'] === array($target => 'Another folder was made in its place meanwhile. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: '.$kept[0]), 'a folder made in its place: '.json_encode($result));
reset_tree($target, $mount, $root);
// In use by the time the copy is checked.
shim($real.'cd '.escapeshellarg($target).'; sleep 30 > /dev/null 2>&1 & echo $! > '.escapeshellarg($work.'/user').';; esac; exit $code');
$result = convertDirectory($target, 'tank');
posix_kill((int)file_get_contents($work.'/user'), 9);
check(strpos((string)reset($result['failed']), $undone.'This folder is in use, and what is written to it during a convert can be lost.') === 0 && untouched($target, $mount, $root), 'used by the time it is copied: '.json_encode($result));
// By one that is gone a moment later, as Cache Dirs' find is: waited for.
shim($real.'cd '.escapeshellarg($target).'; sleep 1.5 > /dev/null 2>&1 &;; esac; exit $code');
$result = convertDirectory($target, 'tank');
check($result['failed'] === array() && is_file($target.'/sub dir/file'), 'one that only passes by does not end it: '.json_encode($result));
reset_tree($target, $mount, $root);
// A rewrite of the parent that starts as the copy is checked.
$rewrite = zfsmJobLockFile('tank', 'rewrite');
file_put_contents($work.'/rewrite.php', '<?php $lock = fopen($argv[1], "c+"); flock($lock, LOCK_EX); fwrite($lock, "tank"); fflush($lock); touch($argv[2]); sleep(30);');
shim($real.escapeshellarg(PHP_BINARY).' -n '.escapeshellarg($work.'/rewrite.php').' '.escapeshellarg($rewrite).' '.escapeshellarg($work.'/rewriting').' > /dev/null 2>&1 & echo $! > '.escapeshellarg($work.'/user')
	.'; while [ ! -e '.escapeshellarg($work.'/rewriting').' ]; do sleep 0.05; done;; esac; exit $code');
$result = convertDirectory($target, 'tank');
posix_kill((int)file_get_contents($work.'/user'), 9);
unlink($rewrite);
check($result['failed'] === array($target => $undone.'A rewrite of tank is running and would miss the files in this folder. Try again once it is done') && untouched($target, $mount, $root), 'a rewrite that started meanwhile: '.json_encode($result));
shim('exec '.escapeshellarg($real_rsync).' "$@"');

// Free space, only when files are copied: the folder takes what du counts, and the dataset has what zfs says.
$takes = (int)shell_exec('du -sx --block-size=1 '.escapeshellarg($target));
putenv('ZFSM_TEST_FREE='.$takes);
$fails('Not enough free space: the files are copied, not cloned, and take '.fromBytesToString($takes).', while '.fromBytesToString($takes).' is free', 'a copy that does not fit');
putenv('ZFSM_TEST_FREE=-');
$fails('Whether there is room to copy the files could not be read', 'free space that could not be read');
file_put_contents($bclone, "1\n");
putenv('ZFSM_TEST_BCLONE=active');
putenv('ZFSM_TEST_FREE='.$takes);
$result = convertDirectory($target, 'tank');
check(!empty($result['succeeded']), 'cloned files need no room for a second copy: '.json_encode($result));
reset_tree($target, $mount, $root);
putenv('ZFSM_TEST_FREE='.($takes + 1));
$result = convertDirectory($target, 'tank', false);
check(!empty($result['succeeded']), 'a copy that fits is made: '.json_encode($result));
putenv('ZFSM_TEST_FREE');
putenv('ZFSM_TEST_BCLONE');
unlink($bclone);

// A create that fails, and a dataset made but not finished or not mounted.
reset_tree($target, $mount, $root);
putenv('ZFSM_TEST_CREATE_FAIL=tank/My Share');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_CREATE_FAIL');
check($result['failed'] === array($target => "cannot create 'tank/My Share': dataset already exists") && untouched($target, $mount, $root), 'a failed create must give its own reason: '.json_encode($result));
putenv('ZFSM_TEST_GET_FAIL=tank/My Share');
$fails('Created, but the share owner and permissions (nobody:users, 777) could not be set on tank/My Share', 'a made but unfinished dataset');
putenv('ZFSM_TEST_GET_FAIL');
putenv('ZFSM_TEST_CREATE_UNMOUNTED=1');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_CREATE_UNMOUNTED');
check(strpos((string)reset($result['failed']), $undone.'cannot mount ') === 0 && untouched($target, $mount, $root), 'a dataset made but not mounted must go: '.json_encode($result));
putenv('ZFSM_TEST_CREATE_UNMOUNTED=quiet');
$fails('The new dataset was not mounted', 'a dataset that zfs made and left unmounted without a word');
putenv('ZFSM_TEST_CREATE_UNMOUNTED');

// Refused before anything is made: in a Read Only dataset, and where a killed convert left its dataset, but not for any other of that name.
putenv('ZFSM_TEST_READONLY=on');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_READONLY');
check($result['failed'] === array($target => 'tank is Read Only, as each copy is, and only a folder of a writable dataset can be converted') && untouched($target, $mount, $root), 'a folder of a Read Only dataset: '.json_encode($result));
putenv('ZFSM_TEST_MISSING_DATASET');
$left = array();
foreach (array('_zfsm_new_20260102030405', '') as $beside) {
	file_put_contents(dirname($mount).'/at', $target.$beside);
	$left[] = zfsmConvertPreview($target, 'tank')['error'];
}
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
unlink(dirname($mount).'/at');
check($left === array('An earlier convert of this folder was cut short; the folder is as it was. Destroy the dataset it left, then convert the folder again: tank/My Share', 'Target dataset name is invalid or already exists'), 'a dataset by that name: '.json_encode($left));

// The dataset can't take the folder's place: refused, or zfs says 0 and mounts nothing.
putenv('ZFSM_TEST_SWAP=busy');
$result = convertDirectory($target, 'tank');
check(preg_match('~^'.preg_quote($undone.'The new dataset could not take the place of the folder: cannot unmount \''.$target, '~').'_zfsm_new_[0-9]{14}\': pool or dataset is busy$~', (string)reset($result['failed'])) === 1 && untouched($target, $mount, $root), 'a swap refused: '.json_encode($result));
// Busy for a moment only; and with another folder made there in that moment.
putenv('ZFSM_TEST_SWAP=passing');
$result = convertDirectory($target, 'tank');
check($result['failed'] === array() && is_file($target.'/sub dir/file') && glob($root.'/*_zfsm_*') === array(), 'a dataset that is busy for a moment is swapped: '.json_encode($result));
reset_tree($target, $mount, $root);
putenv('ZFSM_TEST_SWAP=busytaken');
$result = convertDirectory($target, 'tank');
$kept = glob($root.'/*_zfsm_tmp_*');
check(count($kept) === 1 && is_file($kept[0].'/sub dir/file') && is_dir($target.'/another') && strpos((string)reset($result['failed']), 'Another folder was made in its place meanwhile. ') === 0, 'a folder made in its place while it was busy: '.json_encode($result));
reset_tree($target, $mount, $root);
putenv('ZFSM_TEST_SWAP=unmounted');
$fails('The new dataset could not take the place of the folder: cannot mount \'tank/My Share\': mount failed', 'a swap that mounted nothing');
// Can't be removed either: it must not be left with the folder's own path, where it would be mounted over the files.
putenv('ZFSM_TEST_DESTROY_BUSY=1');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_DESTROY_BUSY');
check(is_file($target.'/sub dir/file') && strpos((string)file_get_contents(dirname($mount).'/at'), $target.'_zfsm_new_') === 0, 'a dataset left behind keeps clear of the folder: '.json_encode($result));
reset_tree($target, $mount, $root);
// Another folder is there by then: the files stay where it says.
putenv('ZFSM_TEST_SWAP=taken');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_SWAP');
$kept = glob($root.'/*_zfsm_tmp_*');
check(count($kept) === 1 && is_file($kept[0].'/sub dir/file') && is_dir($target.'/another'), 'a folder that can\'t go back must keep its files: '.json_encode($result));
check($result['failed'] === array($target => 'The new dataset could not take the place of the folder: cannot mount \'tank/My Share\': mount failed. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: '.$kept[0]), 'and it must say where they are: '.json_encode($result));

// Snapshots a schedule took of the dataset meanwhile go with it; one that can't be removed is named, with the folder as it was.
reset_tree($target, $mount, $root);
shim($version.': > '.escapeshellarg(dirname($mount).'/snaps').'; exit 23');
$fails('rsync failed with exit code 23', 'a failed copy of a dataset that got a snapshot');
putenv('ZFSM_TEST_DESTROY_BUSY=1');
$result = convertDirectory($target, 'tank');
putenv('ZFSM_TEST_DESTROY_BUSY');
$said = (string)reset($result['failed']);
check(strpos($said, $undone.'The new dataset could not be removed, so destroy it before you convert this folder again: ') === 0 && substr($said, -32) === '. rsync failed with exit code 23' && is_file($target.'/sub dir/file'), 'a dataset that can\'t be removed: '.$said);

// An array stop (zfsmJobsStop, in a process of its own as Unraid runs it) ends the command a convert runs, not the page's PHP, here this test; no
// other command starts, and nothing is converted. var.ini says so first, as Unraid writes it before its stopping event.
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/var/local/emhttp', 0700, true);
mkdir($work.'/root/var/log', 0700, true);
$array = function($state) use ($work) { file_put_contents($work.'/root/var/local/emhttp/var.ini', 'fsState="'.$state."\"\n"); };
$busy = $work.'/busy';
file_put_contents($work.'/stop.php', '<?php $GLOBALS["zfsm_root"] = '.var_export($work.'/root', true).'; require '.var_export(realpath(__DIR__.'/../zfs.master/include/ZFSMLog.php'), true).'; require '
	.var_export(realpath(__DIR__.'/../zfs.master/include/ZFSMJobsStop.php'), true).'; for ($i = 0; $i < 400 && !file_exists($argv[1]); $i++) usleep(50000);'
	.' file_put_contents('.var_export($work.'/root/var/local/emhttp/var.ini', true).', "fsState=\"Stopping\"\n"); exit(zfsmJobsStop(5));');
$hang = ': > '.escapeshellarg($busy).'; exec sleep 30';
$ran = $work.'/ran';
$stopped = function($clone) use ($target, $mount, $root, $work, $array, $busy, $ran) {
	reset_tree($target, $mount, $root);
	$array('Started');
	foreach (array($busy, $ran) as $file) @unlink($file);
	$stop = proc_open(array(PHP_BINARY, '-n', $work.'/stop.php', $busy), array(), $pipes);
	$began = microtime(true);
	$result = convertDirectory($target, 'tank', $clone);
	$took = microtime(true) - $began;
	$code = proc_close($stop);
	$kept = glob($root.'/*_zfsm_tmp_*');
	return array($code, $took < 15, reset($result['failed']), untouched($target, $mount, $root), in_array(true, array_map('zfsmJobRunning', glob($work.'/state/convert/*.lock')), true), file_exists($ran), $kept[0] ?? '');
};
$said = $undone.'The array is stopping, so the convert stopped';
$clean = array(0, true, $said, true, false, false, '');
shim($version.$hang);
$end = $stopped(false);
check($end === $clean, 'a stop during the copy: '.json_encode($end));
// During the check of a finished copy.
shim($version.'case "$*" in *--dry-run*) '.$hang.';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$end = $stopped(false);
check($end === $clean, 'a stop during the check: '.json_encode($end));
// During the last look, with the folder renamed: it goes back.
shim($version.$last.$hang.';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$end = $stopped(false);
check($end === $clean, 'a stop during the last look: '.json_encode($end));
// During the clone: rsync, which carries on what cp missed, does not start.
file_put_contents($bclone, "1\n");
putenv('ZFSM_TEST_BCLONE=active');
shim($version.': > '.escapeshellarg($ran).'; exit 0');
shim($hang, 'cp');
$end = $stopped(true);
check($end === $clean, 'a stop during the clone: '.json_encode($end));
check(!is_file($work.'/root/var/log/zfs.master.log'), 'the log does not say that rsync copies what a stopped clone missed');
// The array stopping as the copy ends, and as the checked one does. And as rsync is asked for its version: nothing is cloned or copied.
$stopping = 'printf \'fsState="Stopping"\\n\' > '.escapeshellarg($work.'/root/var/local/emhttp/var.ini');
reset_tree($target, $mount, $root);
$array('Started');
@unlink($ran);
shim($version.'case "$*" in *--dry-run*) : > '.escapeshellarg($ran).';; *) '.$stopping.';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank', false);
check($result['failed'] === array($target => $said) && untouched($target, $mount, $root) && !file_exists($ran), 'a stop as the copy ends, and no check of it begins: '.json_encode($result));
reset_tree($target, $mount, $root);
$array('Started');
@unlink($ran);
shim('case "$*" in *--checksum*) '.$stopping.';; *--dry-run*) : > '.escapeshellarg($ran).';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank', false);
check($result['failed'] === array($target => $said) && untouched($target, $mount, $root) && !file_exists($ran), 'a stop once the copy is checked, and no swap begins: '.json_encode($result));
// With containers stopped for it: Unraid stops them all then, so none starts again.
$contains($app);
$array('Started');
shim($version.'case "$*" in *--dry-run*) : ;; *) '.$stopping.';; esac; exec '.escapeshellarg($real_rsync).' "$@"');
$result = convertDirectory($target, 'tank', false, $db.','.$web);
$log = $told();
check($result['failed'] === array($target => $said, 'container db' => $not.'The array is stopping', 'container web' => $not.'The array is stopping') && $log === array_slice($both, 0, 2) && untouched($target, $mount, $root), 'a stop while containers are stopped: '.json_encode(array($result, $log)));
// As the dataset takes its place: what is left of the old folder is named, and its removal does not start.
$array('Started');
shim('exec '.escapeshellarg($real_rsync).' "$@"');
putenv('ZFSM_TEST_STOPPING='.$work.'/root/var/local/emhttp/var.ini');
$result = convertDirectory($target, 'tank', false);
putenv('ZFSM_TEST_STOPPING');
$kept = glob($root.'/*_zfsm_tmp_*');
check(count($kept) === 1 && is_file($kept[0].'/sub dir/file') && is_file($target.'/sub dir/file')
	&& array($result['succeeded'], $result['failed']) === array(array($target => 0), array($kept[0] => 'The old folder could not be removed, or only in part. The dataset has every file')), 'a stop as the two swap: '.json_encode($result));
// While the swap waits for one that keeps the dataset busy: not tried again.
reset_tree($target, $mount, $root);
$array('Started');
putenv('ZFSM_TEST_STOPPING='.$work.'/root/var/local/emhttp/var.ini');
putenv('ZFSM_TEST_SWAP=passing');
$result = convertDirectory($target, 'tank', false);
putenv('ZFSM_TEST_STOPPING');
putenv('ZFSM_TEST_SWAP');
check(strpos((string)reset($result['failed']), $undone.'The new dataset could not take the place of the folder: cannot unmount ') === 0 && untouched($target, $mount, $root), 'a stop while the dataset is busy: '.json_encode($result));
$array('Started');
shim($stopping.'; kill -USR1 $$');
shim(': > '.escapeshellarg($ran), 'cp');
@unlink($ran);
$result = convertDirectory($target, 'tank', true);
check($result['failed'] === array($target => 'The array is stopping, so the convert stopped') && untouched($target, $mount, $root) && !file_exists($ran), 'a stop as rsync is asked for its version: '.json_encode($result));
// As the pool is asked whether it can clone: no command holds the lock for the stop to end, so cp must not start.
reset_tree($target, $mount, $root);
$array('Started');
shim($version.': > '.escapeshellarg($ran).'; exit 0');
$GLOBALS['zfsm_stop_at'] = 'start_directory_copy';
shim(': > '.escapeshellarg($ran), 'du');
$result = convertDirectory($target, 'tank', false);
unlink($work.'/shim/du');
check($result['failed'] === array($target => $said) && untouched($target, $mount, $root) && !file_exists($ran), 'a stop before the folder is measured: '.json_encode($result));
$array('Started');
$result = convertDirectory($target, 'tank', true);
unset($GLOBALS['zfsm_stop_at']);
unlink($work.'/shim/cp');
unlink($bclone);
putenv('ZFSM_TEST_BCLONE');
check($result['failed'] === array($target => $said) && untouched($target, $mount, $root) && !file_exists($ran), 'a stop just before the clone: '.json_encode($result));
// While the old folder is removed: the dataset has its place by then.
shim('exec '.escapeshellarg($real_rsync).' "$@"');
shim('case "$*" in *--one-file-system*) '.$hang.';; esac; exec /bin/rm "$@"', 'rm');
$end = $stopped(false);
unlink($work.'/shim/rm');
check(array_slice($end, 0, 3) === array(0, true, 'The old folder could not be removed, or only in part. The dataset has every file') && $end[6] !== '' && file_get_contents($target.'/sub dir/file') === 'payload', 'a stop during the removal: '.json_encode($end));
// Between two folders of a schedule's run: the second stays as it is, and the containers held for it are named.
shim('exec '.escapeshellarg($real_rsync).' "$@"');
$array('Started');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share,tank/My Share 2');
$contains($row, $two[1]);
file_put_contents($work.'/docker/'.str_repeat('c', 64).'.run', $stopping."\n");
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
$log = array_map(function($line) { return explode(',', $line)[0]; }, $told());
check($each === array(array('My Share'), array('container db' => $not.'The array is stopping', 'container web' => $not.'The array is stopping'), true, array()) && $log === array('stop -t 10 web', 'stop -t 10 db', 'stop -t 10 cache', 'start cache')
	&& glob($work.'/state/convert/*.stopped') === array() && is_file($two[1].'/sub dir/file'), 'a stop between two folders: '.json_encode(array($each, $log)));
// Used by VMs: each a process with the command line libvirt gives one, its disk the folder's file, on fixtures/virsh.
// $in: the folder its disk is in, or each of them.
$vm = function($letter, $holds, $beside = array(), $in = null) use ($target, $work, &$running) {
	$disks = array_map(function($folder) { return $folder.'/sub dir/file'; }, (array)($in ?? $target));
	$uuid = preg_replace('/^(.{8})(.{4})(.{4})(.{4})/', '$1-$2-$3-$4-', str_repeat($letter, 32));
	$qemu = $work.'/bin/qemu-system-x86_64';
	if (!is_link($qemu)) symlink(PHP_BINARY, $qemu);
	$pipes = array();
	$process = proc_open(array($qemu, '-n', '-r', 'for ($i = 1; $argv[$i] !== "-name"; $i++) $disks[] = fopen($argv[$i], "r"); sleep(60);', '--', ...array_merge($disks, array('-name', 'guest='.explode(' ', $holds, 3)[2].',debug-threads=on', '-uuid', $uuid))), array(), $pipes);
	$pid = proc_get_status($process)['pid'];
	for ($i = 0; $i < 100 && array_diff($disks, array_map(function($fd) { return (string)@readlink($fd); }, glob('/proc/'.$pid.'/fd/*'))); $i++) usleep(50000);
	check($i < 100, 'the VM must start');
	foreach (array('' => $holds, '.pid' => $pid) + $beside as $what => $text) file_put_contents($work.'/vms/'.$uuid.$what, $text."\n");
	$running[$uuid] = $process;
	return $uuid;
};
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
$array('Started');
// A run is a process of its own, which stays stopped once it saw the array stop.
unset($GLOBALS['zfsm_stopping']);
mkdir($work.'/root/boot/config', 0700, true);
file_put_contents($work.'/root/boot/config/domain.cfg', "TIMEOUT=\"2\"\n");
$disk = 'VM Windows 11 is using '.$target.'/sub dir/file';
$vms_on = 'VMs running again';
// Named by the review apart from the containers, and stopped once the convert names it too: before them, and started after them.
$contains($app);
$win = $vm('c', 'yes running Windows 11');
$review = zfsmConvertPreview($target, 'tank');
check(array($review['can_proceed'], array_keys($review['stop']), $review['vms'], $review['vm_seconds']) === array(true, array($db, $web), array($win => 'Windows 11'), 2), 'the review names the VM: '.json_encode($review));
$result = convertDirectory($target, 'tank', false, $db.','.$web);
check($result['failed'] === array($target => $in_use.$its.'; '.$disk) && untouched($target, $mount, $root), 'a VM the convert does not name: '.json_encode($result));
$result = convertDirectory($target, 'tank', false, $db.','.$web.','.$win);
$log = $told();
check(array($result['succeeded'], $result['failed'], $result['said']) === array(array($target => 0), array(), array($say => 'db, web', $vms_on => 'Windows 11'))
	&& $log === array_merge(array('shutdown Windows 11, its folder there'), $both, array('start Windows 11, its folder there')) && glob($work.'/state/convert/*.stopped') === array(), 'a VM and containers: '.json_encode(array($result, $log)));
// Not when a program uses the folder too.
$contains(array());
$vm('c', 'yes running Windows 11');
list($program) = $uses('cd "$1"', false);
$review = zfsmConvertPreview($target, 'tank');
proc_terminate($program);
proc_close($program);
check($review['can_proceed'] === false && strpos($review['error'], $disk) !== false && strpos($review['error'], 'process sleep') !== false, 'a VM and a program: '.json_encode($review));
$told();
// Forced off after its time, which is said, also when the convert then fails; it starts again.
$forced = 'VMs forced off, as they did not shut down in time';
foreach (array(0, 23) as $code) {
	shim($version.($code ? 'exit '.$code : 'exec '.escapeshellarg($real_rsync).' "$@"'));
	$contains(array());
	$vm('c', 'yes running Windows 11', array('.slow' => '60'));
	$result = convertDirectory($target, 'tank', false, $win);
	$log = $told();
	check($result['said'] === array($forced => 'Windows 11', $vms_on => 'Windows 11') && $log === array('shutdown Windows 11, its folder there', 'destroy Windows 11, its folder there', 'start Windows 11, its folder there')
		&& $result['failed'] === ($code ? array($target => $undone.'rsync failed with exit code 23') : array()), 'one that does not shut down: '.json_encode(array($result, $log)));
}
shim('exec '.escapeshellarg($real_rsync).' "$@"');
// As the page posts it: a container that does not start again is said beside the convert, which stands, and so is a VM forced off, each in a notification.
$contains($app);
$vm('c', 'yes running Windows 11', array('.slow' => '60'));
file_put_contents($work.'/docker/'.$web.'.start', 'address already in use');
mkdir($work.'/docroot/plugins/dynamix/scripts', 0700, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notified.titles');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notified');
$result = (function($post) {
	$docroot = $_SERVER['DOCUMENT_ROOT'] = getenv('ZFSM_TEST_DOCROOT');
	$_POST = $post;
	ob_start();
	require $docroot.'/plugins/zfs.master/backend/ZFSMAdmin.php';
	return json_decode(ob_get_clean(), true);
})(array('cmd' => 'convertdirectory', 'directory' => $target, 'pool' => 'tank', 'clone' => '1', 'stop' => $db.','.$web.','.$win));
$web_not = $not.'Error response from daemon: cannot start container: web: address already in use';
check(array($result['succeeded'], $result['failed'], $result['said']) === array(array($target => 'Success'), array('container web' => $web_not), array($forced => 'Windows 11', $say => 'db', $vms_on => 'Windows 11')), 'what the page gets: '.json_encode($result));
check(file($work.'/notified', FILE_IGNORE_NEW_LINES) === array('warning: '.$forced.': Windows 11', 'normal: Directory converted successfully: '.$target, 'warning: Look at this after a convert: container web: '.$web_not), 'and what is notified: '.file_get_contents($work.'/notified'));
putenv('ZFSM_TEST_NOTIFY_LOG');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG');
$told();
// One that can't be forced off ends it, before a container is stopped.
$contains($app);
$vm('c', 'yes running Windows 11', array('.slow' => '60', '.destroy' => 'Device or resource busy'));
$result = convertDirectory($target, 'tank', false, $db.','.$web.','.$win);
$log = $told();
check($result['failed'] === array($target => $undone.'VM Windows 11 could not be forced off: error: Failed to destroy domain \'Windows 11\': Device or resource busy', 'VM Windows 11' => $not.'It is still shutting down, so start it once it is off')
	&& !isset($result['said']) && $log === array('shutdown Windows 11, its folder there', 'destroy Windows 11, its folder there') && untouched($target, $mount, $root), 'one that can\'t be forced off: '.json_encode(array($result, $log)));
// A schedule without Shut Down VMs leaves a VM's folder alone and names the VM, also in a run that stops containers for another folder.
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share,tank/My Share 2');
$contains($app, $two[1]);
$vm('c', 'yes running Windows 11', array(), $two[1]);
$review = zfsmScheduleConvertReview('tank', array(), false);
$each = zfsmScheduleConvertEach(array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => ''));
$log = $told();
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
$its_vm = 'VM Windows 11 is using '.$two[1].'/sub dir/file';
$left = (array)$review['left'];
check(array($review['vms'], $review['vm_seconds']) === array(array(), null) && array_keys($left) === array('My Share 2') && strpos($left['My Share 2'], $its_vm) !== false && $each[0] === array('My Share') && array_keys($each[1]) === array($two[1]) && strpos($each[1][$two[1]], $its_vm) !== false
	&& $log === $both && is_file($two[1].'/sub dir/file'), 'a schedule stops no VM: '.json_encode(array($review, $each, $log)));
zfsmScheduleConvertForget('tank');
// With it, the review names the VM, and the run shuts it down for its own folder only, also when no container stops; one forced off makes the notification a warning.
$run = array('id' => '0a1b2c3d', 'dataset' => 'tank', 'convert' => '', 'convert_vms' => true);
foreach (array(false, true) as $slow) {
	putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share,tank/My Share 2');
	$contains($slow ? array() : $app, $two[1]);
	$vm('c', 'yes running Windows 11', $slow ? array('.slow' => '60') : array(), $two[1]);
	$review = zfsmScheduleConvertReview('tank', array(), true);
	$notified = array();
	zfsmScheduleConvertRun($run, function($title, $text, $when, $good, $notice) use (&$notified) { $notified[] = array($notice[0], $good); });
	$log = $told();
	check(array($review['folders'], $review['vms'], $review['vm_seconds'], (array)$review['left']) === array(array('My Share', 'My Share 2'), array('Windows 11'), 2, array()), 'the review of Shut Down VMs: '.json_encode($review));
	check($notified === array(array('New folders of tank converted to datasets: My Share, My Share 2'.($slow ? '. '.$forced.': Windows 11' : ''), !$slow))
		&& $log === array_merge($slow ? array() : $both, array('shutdown Windows 11, its folder there'), $slow ? array('destroy Windows 11, its folder there') : array(), array('start Windows 11, its folder there')), 'a schedule that shuts down VMs: '.json_encode(array($notified, $log)));
}
// One whose convert fails with its containers stopped says that it waits, and the next run leaves both alone.
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
shim($version.'exit 23');
$contains($app);
$notified = array();
for ($i = 0; $i < 2; $i++) zfsmScheduleConvertRun($run, function($title, $text, $when, $good, $notice) use (&$notified) { $notified[] = $notice[1]; });
$log = $told();
check($notified === array(array($target.': '.$undone.'rsync failed with exit code 23. What uses it was asked to stop for that, so the folder waits for Run Now or a restart')) && $log === $both, 'a failed convert that stopped containers: '.json_encode(array($notified, $log)));
zfsmScheduleConvertForget('tank');
shim('exec '.escapeshellarg($real_rsync).' "$@"');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share,tank/My Share 2');
// The array stops during the first of a VM's two folders: the VM stays off, and that it was forced off is told all the same.
$contains(array(), $two[1]);
$vm('c', 'yes running Windows 11', array('.slow' => '60'), array($target, $two[1]));
file_put_contents($work.'/notified', '');
foreach (array('LOG' => 'titles', 'DETAIL_LOG' => 'notified', 'MESSAGE_LOG' => 'lines') as $log => $file) putenv('ZFSM_TEST_NOTIFY_'.$log.'='.$work.'/'.$file);
$GLOBALS['zfsm_stop_at'] = 'stop_directory_copy';
zfsmScheduleConvertRun($run, zfsmScheduleNotifier('0a1b2c3d'));
foreach (array('LOG', 'DETAIL_LOG', 'MESSAGE_LOG') as $log) putenv('ZFSM_TEST_NOTIFY_'.$log);
$notified = array(file_get_contents($work.'/notified'), @file_get_contents($work.'/lines'));
unset($GLOBALS['zfsm_stop_at'], $GLOBALS['zfsm_stopping']);
$array('Started');
$log = $told();
check($notified === array('warning: No new folder of tank was converted to a dataset. '.$forced.": Windows 11. Not converted: My Share. Not started again: VM Windows 11.\n", '- '.$forced.': Windows 11\n- '.$target.': '.$said.'\n- VM Windows 11: '.$not."The array is stopping\n")
	&& $log === array('shutdown Windows 11, its folder there', 'destroy Windows 11, its folder there'), 'a stop after a VM was forced off: '.json_encode(array($notified, $log)));
zfsmScheduleConvertForget('tank');
putenv('ZFSM_TEST_MISSING_DATASET=tank/My Share');
// The array stops while it shuts down: Unraid goes on with that, so none is forced off, no container stops, and none starts again.
$contains($app);
$vm('c', 'yes running Windows 11', array('.slow' => '60'));
$GLOBALS['zfsm_stop_at'] = 'convert_containers';
$result = convertDirectory($target, 'tank', false, $db.','.$web.','.$win);
unset($GLOBALS['zfsm_stop_at']);
$log = $told();
check($result['failed'] === array($target => $said, 'VM Windows 11' => $not.'The array is stopping') && !isset($result['said']) && $log === array('shutdown Windows 11, its folder there') && untouched($target, $mount, $root), 'a stop while a VM shuts down: '.json_encode(array($result, $log)));
// Asked for once the array is stopping, it changes nothing; nor without its lock, which leaves nothing behind.
shim('exec '.escapeshellarg($real_rsync).' "$@"');
reset_tree($target, $mount, $root);
$result = convertDirectory($target, 'tank', false);
check($result['failed'] === array($target => 'The array is stopping') && untouched($target, $mount, $root), 'a convert while the array is stopping: '.json_encode($result));
$array('Started');
putenv('ZFSM_TEST_JOB_DIR=/dev/null');
$result = convertDirectory($target, 'tank', false);
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
check($result['failed'] === array($target => 'Its lock file could not be opened, so nothing was changed') && untouched($target, $mount, $root), 'no lock: '.json_encode($result));
$lock = zfsmJobLock($work.'/state/convert/'.md5($target).'.lock');
check(zfsmConvertPreview($target, 'tank')['error'] === 'This folder is being converted already', 'the Convert dialog must say it too');
$result = convertDirectory($target, 'tank', false);
zfsmJobUnlock($lock);
check($result['failed'] === array($target => 'This folder is being converted already') && untouched($target, $mount, $root), 'a second convert of the folder: '.json_encode($result));
unset($GLOBALS['zfsm_root']);

echo "real filesystem directory tests passed\n";
