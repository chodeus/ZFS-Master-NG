<?php
// Folder copies (include/ZFSMFolder*.php) through the real run, rsync and mounts; snapshots the fake zfs mounts (ZFSM_TEST_SNAPDIR).
// Runs inside the private mount namespace of run_http_inventory_tests.sh, /proc/self/mounts faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/tmp');

// The row's progress, as Unraid's nchan gets it; 'zfsm_stop_on' names the op that stops the array, 'zfsm_on' what runs at an op of a dataset.
$GLOBALS['zfsm_feed'] = array();
function publish($channel, $message) {
	$data = json_decode($message, true);
	$GLOBALS['zfsm_feed'][] = $at = $data['op'].' '.$data['data']['dataset'];
	if ($data['op'] === ($GLOBALS['zfsm_stop_on'] ?? null)) $GLOBALS['zfsm_stopping'] = true;
	if (isset($GLOBALS['zfsm_on'][$at])) $GLOBALS['zfsm_on'][$at]();
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-folder-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
$GLOBALS['zfsm_mounted'] = array();
register_shutdown_function(function() use ($work) {
	exec('grep -o '.escapeshellarg(' '.$work.'/[^ ]*').' /proc/self/mounts | sort -r | xargs -r -n1 umount 2>/dev/null');
	exec('rm -rf --one-file-system '.escapeshellarg($work));
});
$mount = function($path) {
	if (!is_dir($path)) mkdir($path, 0755, true);
	exec('mount -t tmpfs tmpfs '.escapeshellarg($path), $out, $status);
	same(0, $status, 'the test mounts a tmpfs at '.$path);
};
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_SNAPDIR=1');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
mkdir($root.'/boot/config/plugins/zfs.master', 0700, true);
mkdir($root.'/proc/self', 0700, true);
foreach (array('disk1/backup', 'disk 2/b', 'nodisk') as $folder) mkdir($root.'/mnt/'.$folder, 0755, true);
// As on Unraid: / and /mnt in RAM, a disk mounted under /mnt, the nearest mount above a folder whatever the order; the kernel writes a space as \040.
$real = realpath($root);
$mounts = "/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\n/dev/md2p1 $real/mnt/disk\\0402 xfs rw 0 0\ntmpfs $real/mnt tmpfs rw 0 0\nrootfs / rootfs rw 0 0\nshfs $real/mnt/user fuse.shfs rw 0 0\n"
	."tank/app $work/mnt/tank/app zfs rw 0 0\ntank/app/kid $work/mnt/tank/app/kid zfs rw 0 0\ntank/app/away $work/away zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$lines = function($file) use ($work) { return is_file($work.'/pool/'.$file) ? file($work.'/pool/'.$file, FILE_IGNORE_NEW_LINES) : array(); };
// tank/app and below: kid at its place in app, a volume, and away mounted outside it; tank/other is no part of it.
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/away\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/vol\tvolume", "tank/other\tfilesystem"));
$pool('props', array("tank\tmountpoint\t$work/mnt/tank", "tank/app/away\tmountpoint\t$work/away"));
$pool('marks', array());
$pool('holds', array());
$live = $work.'/mnt/tank/app';
$mount($live);
$mount($live.'/kid');
$mount($work.'/away');
mkdir($live.'/sub');
file_put_contents($live.'/a.txt', 'A');
file_put_contents($live.'/sub/b.txt', 'B');
link($live.'/a.txt', $live.'/h');
file_put_contents($live.'/kid/k.txt', 'K');
file_put_contents($work.'/away/w.txt', 'W');

$cfg = array('snap_prefix' => '', 'snap_pattern' => 'YmdHi', 'snap_utc' => 1);
$job = array('id' => '0f0f0f0f', 'dataset' => 'tank/app', 'dest' => '/mnt/disk1/backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0,
	'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror');
$told = array();
// A run's notification (zfsmScheduleRunNotice): its short text, its lines.
$notice = null;
$run = function($dest = '/mnt/disk1/backup') use ($job, $cfg, &$told, &$notice) {
	file_put_contents(zfsmScheduleFile(), json_encode(array(array('dest' => $dest) + $job)));
	$told = array();
	$GLOBALS['zfsm_feed'] = array();
	return zfsmScheduleRun($job['id'], $cfg, time(), 0, function($title, $text, $type, $news = false, $say = null) use (&$told, &$notice) { $told[] = $title.' '.$type.': '.$text; $notice = $say; });
};
$copy = $root.'/mnt/disk1/backup/tank_app';
$read = function($path) { return is_file($path) ? file_get_contents($path) : null; };
$ours = function() use ($lines) { return array_values(preg_grep('/@zfsm-folder-/', $lines('marks'))); };
$away = 'tank/app/away is mounted outside tank/app, so its copy has no place';
$head = 'ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/vol is a volume, which holds no files';

// The record: a dataset's own mirror (or dated versions: folder_versions_test.php) into a folder under /mnt that repeats, or its None there, nothing else a copy's schedule has.
$records = array($job, array('folder' => 'versions') + $job, array('dest' => '/boot/backup') + $job, array('dest' => '/mnt/disk1/backup/') + $job, array('dest' => '/mnt/disk1/../x') + $job,
	array('dest' => 'mnt/disk1') + $job, array('server' => 'nas') + $job, array('keep' => 3) + $job, array('copy_keeps' => 2) + $job, array('every' => 'none') + $job,
	array('dataset' => '') + $job, array('note' => 'n') + $job, array('remake' => true) + $job, array('dest' => "/mnt/disk1/a\nb") + $job,
	$out = array('every' => 'none', 'folder' => 'none') + $job, array('folder' => 'none') + $job, array('dest' => '') + $out);
// Its dataset '' is Copy Every Dataset to a Folder's (folder_every_test.php).
same(array(true, true, false, false, false, false, false, false, false, false, true, false, false, false, true, false, false), array_map('zfsmScheduleValid', $records), 'which records are folder copies');
same(array(false, false), array(zfsmScheduleCopyValid($job), zfsmScheduleCopyValid($out)), 'an older version reads each as a copy to a dataset that can\'t be, and runs none');
$kind = zfsmScheduleKindOf($job);
same(array(true, true, false, false, true), array($kind($job), $kind(array('id' => 'aaaa0001', 'dataset' => 'tank/app/kid') + $job), $kind(array('dest' => '/mnt/disk1/other') + $job),
	$kind(array('folder' => null) + $job), zfsmScheduleCovers($job)), 'its kind is the folder copies into its folder, and covers the datasets below it');
// Its snapshot has a name of its own: no Snapshots Pattern clash with any schedule, nor a snapshot taken by hand.
$snapshots = array('id' => 'aaaa0000', 'dataset' => 'tank', 'dest' => '', 'folder' => null) + $job;
unset($snapshots['folder']);
same(array(false, false, '', array()), array(zfsmScheduleShare($job, $snapshots, array()), zfsmScheduleShare($snapshots, $job, array()), zfsmScheduleClash($job, array($snapshots), $cfg, time(), true),
	array_keys(zfsmScheduleTaking(array($job['id'] => $job), 'tank/app', true, 'x'))), 'it shares no snapshot name');
same('<tbody><tr><td><span class="zfsm-sched-what">Folder copies</span></td><td>tank/<wbr>app and below</td><td>/<wbr>mnt/<wbr>disk1/<wbr>backup/<wbr>tank_app</td>'
	.'<td>every hour at :00</td><td><div>Not since the server started</div></td><td><div>Mirror</div></td><td class="zfsm-sched-buttons"><div><span class="zfsm-sched-icon"><button type="button" value="Run Now" aria-label="Run Now" data-id="0f0f0f0f" data-dataset="tank/app and below" '
	.'data-what="The folder copies of tank/app and below into /mnt/disk1/backup/tank_app, every hour at :00" onclick="zfsmScheduleRunDialog(this)"><i class="fa fa-play" aria-hidden="true"></i></button><small aria-hidden="true">Run Now</small></span>'
	.'<span class="zfsm-sched-icon"><button type="button" value="Edit" aria-label="Edit" data-id="0f0f0f0f" data-dataset="tank/app" onclick="zfsmScheduleEdit(this)"><i class="fa fa-pencil" aria-hidden="true"></i></button><small aria-hidden="true">Edit</small></span>'
	.'<span class="zfsm-sched-icon"><button type="button" value="Remove" aria-label="Remove" data-id="0f0f0f0f" data-dataset="tank/app and below" data-what="The folder copies of tank/app and below into /mnt/disk1/backup/tank_app, every hour at :00" data-then="Only the schedule is removed, not the snapshots or copies it made." onclick="zfsmScheduleRemoveDialog(this)"><i class="fa fa-trash" aria-hidden="true"></i></button><small aria-hidden="true">Remove</small></span></div></td></tr></tbody>',
	zfsmScheduleRowHtml($job, array($job['id'] => $job), $cfg, time()), 'its row in Settings');
// Dated versions have a Keep, which Run Now says it runs.
$dated = array('folder' => 'versions', 'keep' => 3) + $job;
same(1, substr_count(zfsmScheduleRowHtml($dated, array($dated['id'] => $dated), $cfg, time()), ' data-what="The folder copies of tank/app and below into /mnt/disk1/backup/tank_app, every hour at :00"'
	.' data-with-keep="1" onclick="zfsmScheduleRunDialog(this)">'), 'Run Now of dated versions runs Keep too');
same('<tbody class="zfsm-sched-off"><tr><td><span class="zfsm-sched-what">No folder copies</span></td><td>tank/<wbr>app and below</td><td>/<wbr>mnt/<wbr>disk1/<wbr>backup</td>'
	.'<td></td><td></td><td></td><td class="zfsm-sched-buttons"><div>'
	.'<span class="zfsm-sched-icon"><button type="button" value="Edit" aria-label="Edit" data-id="0f0f0f0f" data-dataset="tank/app" onclick="zfsmScheduleEdit(this)"><i class="fa fa-pencil" aria-hidden="true"></i></button><small aria-hidden="true">Edit</small></span>'
	.'<span class="zfsm-sched-icon"><button type="button" value="Remove" aria-label="Remove" data-id="0f0f0f0f" data-dataset="tank/app and below" data-what="No folder copies into /mnt/disk1/backup" data-then="No other schedule takes the datasets it covers, so nothing changes." onclick="zfsmScheduleRemoveDialog(this)"><i class="fa fa-trash" aria-hidden="true"></i></button><small aria-hidden="true">Remove</small></span></div></td></tr></tbody>',
	zfsmScheduleRowHtml($out, array($out['id'] => $out), $cfg, time()), 'and of its None there');
// Folder copies of two datasets share a folder, each in its own; a copy's schedule beside them meets neither.
$other = array('id' => '0e0e0e0e', 'dataset' => 'tank/web') + $job;
$under = array('id' => '0d0d0d0d', 'dataset' => 'tank', 'dest' => 'backup/', 'folder' => null) + $job;
unset($under['folder']);
same(array('', ''), array(zfsmScheduleSame(array($job), $other), zfsmScheduleSame(array($job, $other), $under)), 'Save finds no clash of names');

// The first run: each dataset's files at its place, a hard link kept, the volume and the one mounted away left out.
same(0, $run(), 'the first run');
same(array($head.'.'), $told, 'it says what it copied and what it left out');
same(array('A', 'B', 'K', true, false, false), array($read($copy.'/a.txt'), $read($copy.'/sub/b.txt'), $read($copy.'/kid/k.txt'), fileinode($copy.'/h') === fileinode($copy.'/a.txt'),
	file_exists($copy.'/vol'), file_exists($copy.'/.zfs')), 'the copy holds the files, a hard link as one');
same(array(array(), false), array($ours(), is_dir($live.'/.zfs/snapshot/zfsm-folder-0f0f0f0f')), 'its snapshots are gone');
same(array('replicate_start tank/app', 'replicate_stop tank/app', 'replicate_start tank/app/kid', 'replicate_stop tank/app/kid'),
	array_values(preg_grep('/_(?:start|stop) /', $GLOBALS['zfsm_feed'])), 'the row shows each copy as it goes');

// A mirror: a file gone from the dataset goes from the copy.
unlink($live.'/a.txt');
file_put_contents($live.'/c.txt', 'C');
same(0, $run(), 'the next run');
same(array(null, 'C', 'A', 'K'), array($read($copy.'/a.txt'), $read($copy.'/c.txt'), $read($copy.'/h'), $read($copy.'/kid/k.txt')), 'the copy follows the dataset');

// A dataset moved out of its place (Edit Dataset's Mountpoint) is left out, and its copy stays, its old mountpoint's empty folder too.
$props = $lines('props');
$pool('props', array_merge($props, array("tank/app/kid\tmountpoint\t$work/kidaway")));
exec('umount '.escapeshellarg($live.'/kid'));
$mount($work.'/kidaway');
file_put_contents($work.'/kidaway/k.txt', 'K2');
file_put_contents($root.'/proc/self/mounts', str_replace("$work/mnt/tank/app/kid zfs", "$work/kidaway zfs", $mounts));
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Left out: '.$away.'; tank/app/kid is mounted outside tank/app, '
	.'so its copy has no place; tank/app/vol is a volume, which holds no files.'), 'K'), array($run(), $told, $read($copy.'/kid/k.txt')), 'a dataset moved out of its place keeps its copy');
rmdir($live.'/kid');
file_put_contents($live.'/kid', 'F');
same(array(1, 'tank/app was copied, but not its own files at the place of tank/app/kid.', 'K'), array($run(), preg_replace('/^.*holds no files\. /', '', implode('', $told)),
	$read($copy.'/kid/k.txt')), 'and with a file of its name in its place');
unlink($live.'/kid');
mkdir($live.'/kid');
exec('umount '.escapeshellarg($work.'/kidaway'));
$pool('props', $props);
$mount($live.'/kid');
file_put_contents($live.'/kid/k.txt', 'K');
file_put_contents($root.'/proc/self/mounts', $mounts);

// Another filesystem mounted inside the copy is no part of it: rsync's --delete stops at it.
$mount($copy.'/other');
file_put_contents($copy.'/other/o.txt', 'O');
same(array(0, 'O'), array($run(), $read($copy.'/other/o.txt')), 'a filesystem mounted inside the copy keeps its files');
exec('umount '.escapeshellarg($copy.'/other'));
rmdir($copy.'/other');

// The folder's disk unmounted between two datasets of a run: no copy into RAM.
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() use ($root, $mounts, $real) {
	file_put_contents($root.'/proc/self/mounts', str_replace("/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\n", '', $mounts));
});
same(array(1, 'ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/vol is a volume, which holds no files. '
	.'tank/app/kid was not copied: the folder is no longer on a disk or pool.', array()), array($run(), implode('', $told), $ours()), 'a disk unmounted during a run');
$left = 'Left out: '.$away.'; tank/app/vol is a volume, which holds no files';
same(array('Folder copies of tank/app and below: 1 of 2 datasets copied. Not copied: tank/app/kid. Left out: tank/app/away and 1 more',
	array('tank/app/kid was not copied: the folder is no longer on a disk or pool', $left)), $notice, 'and its notification: what was not copied, then why on a line of its own');
file_put_contents($root.'/proc/self/mounts', $mounts);
$GLOBALS['zfsm_on'] = array('replicate_stop tank/app' => function() use ($root) { rename($root.'/proc/self/mounts', $root.'/proc/self/mounts.x'); });
same(array(1, 'tank/app/kid was not copied: what the folder is on could not be read.'), array($run(), preg_replace('/^.*holds no files\. /', '', implode('', $told))),
	'and the mounts not read then');
$GLOBALS['zfsm_on'] = array();
rename($root.'/proc/self/mounts.x', $root.'/proc/self/mounts');

// Left out: one below a dataset mounted elsewhere (inheriting from it), one with no mountpoint, one not mounted (canmount=off, a key not
// loaded). A dataset zfs's list misses but the kernel has mounted keeps its copy from its parent's run.
$saved = array($lines('datasets'), $lines('props'));
$pool('datasets', array_merge($saved[0], array("tank/app/away/g\tfilesystem")));
$mount($work.'/away/g');
file_put_contents($work.'/away/g/g.txt', 'G');
file_put_contents($root.'/proc/self/mounts', $mounts."tank/app/away/g $work/away/g zfs rw 0 0\n");
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/away/g is mounted outside tank/app, '
	.'so its copy has no place; tank/app/vol is a volume, which holds no files.'), false), array($run(), $told, file_exists($copy.'/away')), 'one below a dataset mounted elsewhere');
mkdir($live.'/away');
file_put_contents($live.'/away/p.txt', 'P');
same(array(1, 'tank/app was copied, but not its own files at the place of tank/app/away.', null), array($run(), preg_replace('/^.*holds no files\. /', '', implode('', $told)),
	$read($copy.'/away/p.txt')), 'files of tank/app where a dataset below it has its folder are no part of its copy, and it says so');
exec('rm -rf '.escapeshellarg($live.'/away'));
$pool('datasets', array_merge($saved[0], array("tank/app/none\tfilesystem", "tank/app/off\tfilesystem")));
$pool('props', array_merge($saved[1], array("tank/app/none\tmountpoint\tnone")));
mkdir($live.'/off');
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/none has no mountpoint; tank/app/off is not mounted; '
	.'and 1 more.')), array($run(), $told), 'one with no mountpoint and one not mounted');
// One every schedule skips (Read Only here) is left out too, and its copy left as it was.
$pool('datasets', array_merge($saved[0], array("tank/app/ro\tfilesystem")));
$pool('props', $saved[1]);
rmdir($live.'/off');
$mount($live.'/ro');
file_put_contents($live.'/ro/r.txt', 'R');
file_put_contents($root.'/proc/self/mounts', $mounts."tank/app/ro $live/ro zfs rw 0 0\n");
same(array(0, 'R'), array($run(), $read($copy.'/ro/r.txt')), 'one not Read Only yet is copied');
$pool('props', array_merge($saved[1], array("tank/app/ro\treadonly\ton")));
file_put_contents($live.'/ro/r.txt', 'R2');
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app and below: 2 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/ro is Read Only; tank/app/vol is a volume, '
	.'which holds no files.'), 'R'), array($run(), $told, $read($copy.'/ro/r.txt')), 'one that is Read Only');
exec('umount '.escapeshellarg($live.'/ro'));
rmdir($live.'/ro');
exec('rm -rf '.escapeshellarg($copy.'/ro'));
$pool('datasets', $saved[0]);
$pool('props', $saved[1]);
file_put_contents($root.'/proc/self/mounts', $mounts);
putenv('ZFSM_TEST_COVER_PARTIAL=tank/app/kid');
same(array(1, 'K'), array($run(), $read($copy.'/kid/k.txt')), 'a dataset the list missed keeps its copy');
putenv('ZFSM_TEST_COVER_PARTIAL');

// A snapshot that did not mount reads as an empty folder: the kid's copy stays, and the parent's run leaves the kid's folder alone.
putenv('ZFSM_TEST_SNAPDIR=nomount:tank/app/kid');
same(1, $run(), 'a run with a snapshot that did not mount');
putenv('ZFSM_TEST_SNAPDIR=1');
same(array('ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. Left out: tank/app/away is mounted outside tank/app, so its copy has no place; '
	.'tank/app/vol is a volume, which holds no files. tank/app/kid was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was.'), $told, 'it says so');
same('K', $read($copy.'/kid/k.txt'), 'the kid\'s copy is as it was');

// A run cut short leaves its own snapshot: the next run removes it. One of that name it did not take stays, and that dataset is not copied.
$pool('marks', array("tank/app@zfsm-folder-0f0f0f0f\t7\t7"));
$pool('props', array_merge($lines('props'), array("tank/app@zfsm-folder-0f0f0f0f\tzfs.master:folder\t0f0f0f0f")));
same(array(0, array($head.'.'), array()), array($run(), $told, $ours()), 'a run removes the snapshot a run cut short left');
$pool('marks', array("tank/app@zfsm-folder-0f0f0f0f\t8\t8"));
same(1, $run(), 'a snapshot of its name that it did not take');
same(array('ZFS Folder Copies warning: Folder copies of tank/app and below: 1 of 2 dataset(s) copied. Left out: tank/app/away is mounted outside tank/app, so its copy has no place; '
	.'tank/app/vol is a volume, which holds no files. tank/app was not copied: a snapshot of the name this schedule gives is there, which it did not take: rename or destroy it.', array("tank/app@zfsm-folder-0f0f0f0f\t8\t8")),
	array(implode('', $told), $ours()), 'that one stays');
$pool('marks', array());

// The folder: missing, or in RAM (not on a disk), is no place for a copy; a disk with a space in its name is read as the kernel writes it.
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below not made: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/gone.')),
	array($run('/mnt/gone'), $told), 'a folder that is not there');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below not made: the folder is in RAM (tmpfs), not on a disk or pool: is the disk or pool it should be on mounted? Folder: /mnt/nodisk.'), array('.', '..')),
	array($run('/mnt/nodisk'), $told, scandir($root.'/mnt/nodisk')), 'a folder in RAM gets nothing');
file_put_contents($root.'/proc/self/mounts', str_replace("tmpfs $real/mnt tmpfs rw 0 0\n", '', $mounts));
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below not made: the folder is in RAM (rootfs), not on a disk or pool: is the disk or pool it should be on '
	.'mounted? Folder: /mnt/nodisk.')), array($run('/mnt/nodisk'), $told), 'and one on / itself');
file_put_contents($root.'/proc/self/mounts', $mounts);
same(array(0, 'K'), array($run('/mnt/disk 2/b'), $read($root.'/mnt/disk 2/b/tank_app/kid/k.txt')), 'a disk whose name has a space');

// The kernel's mounts unread: no copy. A file, or another disk, in the place of a copy's folder: none there.
rename($root.'/proc/self/mounts', $root.'/proc/self/mounts.x');
same(array(1, array('ZFS Folder Copies warning: Folder copies of tank/app and below not made: what the folder is on could not be read from /proc/self/mounts. Folder: /mnt/disk1/backup.')),
	array($run(), $told), 'mounts that could not be read');
rename($root.'/proc/self/mounts.x', $root.'/proc/self/mounts');
$cut = function() use (&$told) { return preg_replace('/^.*?volume, which holds no files\. /', '', implode('', $told)); };
mkdir($root.'/mnt/disk1/filed');
file_put_contents($root.'/mnt/disk1/filed/tank_app', 'x');
$made = "tank/app was not copied: the folder of its copy could not be made; tank/app/kid was not copied: the folder of its copy could not be made.";
same(array(1, $made, 'x'), array($run('/mnt/disk1/filed'), $cut(), $read($root.'/mnt/disk1/filed/tank_app')), 'a file in the place of its copy');
$mount($root.'/mnt/disk1/other/tank_app');
$other = "the folder of its copy is on another disk or pool than the folder";
same(array(1, "tank/app was not copied: $other; tank/app/kid was not copied: $other.", array('.', '..', 'kid')), array($run('/mnt/disk1/other'), $cut(), scandir($root.'/mnt/disk1/other/tank_app')),
	'another disk mounted in the place of its copy');

// A link in the copy's place is never followed.
mkdir($work.'/elsewhere');
file_put_contents($work.'/elsewhere/keep', 'x');
mkdir($root.'/mnt/disk1/linked');
symlink($work.'/elsewhere', $root.'/mnt/disk1/linked/tank_app');
same(array(1, 'x', array('keep')), array($run('/mnt/disk1/linked'), $read($work.'/elsewhere/keep'), array_values(array_diff(scandir($work.'/elsewhere'), array('.', '..')))),
	'a link in its place is never followed');
same(1, preg_match('/tank\/app was not copied: a link is in the place of its copy or a folder above it; tank\/app\/kid was not copied: a link is in the place of its copy or a folder above it\.$/', implode('', $told)),
	'and the run says why');

// What else stops one dataset's copy, the others' going on: its snapshot not taken, another replication of it running, a dataset gone.
putenv('ZFSM_TEST_SNAP_FAIL=tank/app');
same(array(1, 'tank/app was not copied: its snapshot could not be taken: cannot create snapshot \'tank/app@zfsm-folder-0f0f0f0f\': out of space.'), array($run(), $cut()), 'a snapshot zfs refuses');
putenv('ZFSM_TEST_SNAP_FAIL');
$held = zfsmJobLock(zfsmJobLockFile('tank/app/kid', 'replicate'));
same(array(1, 'tank/app/kid was not copied: another replication of it was still running.'), array($run(), $cut()), 'a replication of it running');
zfsmJobUnlock($held);
$lockfile = zfsmJobLockFile('tank/app/kid', 'replicate');
unlink($lockfile);
mkdir($lockfile);
same(array(1, 'tank/app/kid was not copied: its lock could not be opened.'), array($run(), $cut()), 'a lock that could not be opened');
rmdir($lockfile);
putenv('ZFSM_TEST_SNAP_GET_FAIL=tank/app@zfsm-folder-0f0f0f0f');
same(array(1, 'tank/app was not copied: whether its snapshot is there could not be read: cannot get property for \'tank/app@zfsm-folder-0f0f0f0f\': Input/output error.'),
	array($run(), $cut()), 'whether its snapshot is there could not be read');
putenv('ZFSM_TEST_SNAP_GET_FAIL');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/gone') + $job)));
same(array(1, array('warning: Folder copies of tank/gone and below not made: tank/gone is gone. Remove its schedule in Settings.')),
	array(zfsmScheduleRun($job['id'], $cfg, time(), 0, function($title, $text, $type) use (&$told) { $told = array($type.': '.$text); }), $told), 'a dataset gone');
// Its snapshot that can't be destroyed stays, and holds the next run's copy of that dataset.
putenv('ZFSM_TEST_DESTROY_FAIL=tank/app@zfsm-folder-0f0f0f0f');
same(array(1, 'tank/app was copied, but its snapshot could not be destroyed: cannot destroy \'tank/app@zfsm-folder-0f0f0f0f\': Input/output error.'), array($run(), $cut()), 'a snapshot that stays');
same(array(1, 'tank/app was not copied: its snapshot could not be destroyed: cannot destroy \'tank/app@zfsm-folder-0f0f0f0f\': Input/output error.'), array($run(), $cut()), 'the next run');
putenv('ZFSM_TEST_DESTROY_FAIL');
same(array(0, array()), array($run(), $ours()), 'and the one after that');
// Run Now and a script skip the Snapshots Pattern checks for it, and still refuse while a run of it is going.
file_put_contents(zfsmScheduleFile(), json_encode(array($job)));
$held = zfsmJobLock(zfsmScheduleLockFile($job['id']));
same('a run of this schedule is still going', zfsmScheduleStartNow($job['id'], $cfg, time(), 'now'), 'Run Now with no seconds in Snapshots Pattern');
zfsmJobUnlock($held);
same('', zfsmScheduleClash(array('every' => 'called') + $job, array(), $cfg, time(), true), 'a script starts it with no seconds in Snapshots Pattern');

// A folder inside the dataset it copies, there through a link as an exclusive share is: each run leaves its own copy out of that
// dataset's, so no copy holds the one before it.
mkdir($live.'/backup');
symlink($live, $root.'/mnt/disk1/app');
$inLive = $live.'/backup/tank_app';
$nested = function($name) use ($live) { return file_exists($live.'/'.$name.'/tank_app/'.$name.'/tank_app'); };
same(array(0, 0, array($head.'.'), 'C', true, false), array($run('/mnt/disk1/app/backup'), $run('/mnt/disk1/app/backup'), $told, $read($inLive.'/c.txt'), is_dir($inLive.'/backup'), $nested('backup')),
	'a folder inside the dataset it copies');
// Behind a user share (shfs) the same folder is on each disk and pool beside it, here the pool of the dataset.
$shfs = "shfs $work/mnt/user fuse.shfs rw 0 0\ntank $work/mnt/tank zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts.$shfs);
mkdir($work.'/mnt/user/app', 0755, true);
exec('mount --bind '.escapeshellarg($live).' '.escapeshellarg($work.'/mnt/user/app'), $out, $status);
same(0, $status, 'the test binds the dataset into the user share');
symlink($work.'/mnt/user', $root.'/mnt/disk1/user');
exec('rm -rf '.escapeshellarg($inLive));
same(array(0, 0, array($head.'.'), 'C', false), array($run('/mnt/disk1/user/app/backup'), $run('/mnt/disk1/user/app/backup'), $told, $read($inLive.'/c.txt'), $nested('backup')),
	'and in a user share, where it is in the dataset');
// rsync reads * ? [ in a path as wildcards, and \ as an escape only beside one.
foreach (array('b\[1]*', 'c\d') as $name) mkdir($live.'/'.$name);
same(array(0, 0, 0, 0, false, false), array($run('/mnt/disk1/app/b\[1]*'), $run('/mnt/disk1/app/b\[1]*'), $run('/mnt/disk1/app/c\d'), $run('/mnt/disk1/app/c\d'), $nested('b\[1]*'), $nested('c\d')),
	'a folder named with wildcards, or with a backslash and none');
exec('rm -rf '.escapeshellarg($live.'/b\[1]*').' '.escapeshellarg($live.'/c\d'));

// A check on the array holds a copy that reads or writes an array disk (diskN beside the user shares); the first run after it copies them.
mkdir($root.'/var/local/emhttp', 0700, true);
$check = function($on) use ($root) { file_put_contents($root.'/var/local/emhttp/var.ini', "fsState=\"Started\"\nmdResync=\"".($on ? 976762552 : 0)."\"\nmdResyncAction=\"check P\"\n"); };
$check(true);
$parity = 'Not copied while a Parity-Check runs, as each reads or writes an array disk; the first run after it copies them: ';
$heldRun = 'ZFS Folder Copies skipped: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. Left out: '.$away.'; tank/app/vol is a volume, which holds no files. '.$parity.'tank/app, tank/app/kid.';
zfsmJobTold(null);
same(array(0, array($heldRun), array(), array('skipped', 'skipped')), array($run(), $told, $ours(), zfsmJobToldTypes()), 'a parity check holds copies into a folder on an array disk, left undone for a call that waits');
same(array('Folder copies of tank/app and below: 0 of 2 datasets copied. Waiting for a Parity-Check to end: 2. Left out: tank/app/away and 1 more', array($left, $parity.'tank/app, tank/app/kid')), $notice, 'and its notification');
zfsmJobTold(null);
same(array(0, array($head.'.'), array()), array($run('/mnt/disk1/app/backup'), $told, zfsmJobToldTypes()), 'not those into a folder on a pool');
// A user share's: held when its folder is on an array disk now (a ZFS one mounts each share's dataset below /mnt/diskN), or when its
// settings may put new files on one.
mkdir($root.'/boot/config/shares', 0700, true);
$share = function($use, $second = '') use ($root) { file_put_contents($root.'/boot/config/shares/app.cfg', "shareUseCache=\"$use\"\nshareCachePool2=\"$second\"\n"); };
$share('only');
file_put_contents($root.'/proc/self/mounts', $mounts.$shfs."disk7 $work/mnt/disk7 zfs rw 0 0\ndisk7/app $work/mnt/disk7/app zfs rw 0 0\n");
same(array(0, array($head.'.')), array($run('/mnt/disk1/user/app/backup'), $told), 'nor those into a user share on a pool only');
$share('yes', 'fast');
same(array(0, array($head.'.')), array($run('/mnt/disk1/user/app/backup'), $told), 'or on a pool and a second pool');
mkdir($work.'/mnt/disk7/app/backup', 0755, true);
same(array(0, array($heldRun)), array($run('/mnt/disk1/user/app/backup'), $told), 'but those into one whose folder is on an array disk too');
rmdir($work.'/mnt/disk7/app/backup');
$share('yes');
same(array(0, array($heldRun)), array($run('/mnt/disk1/user/app/backup'), $told), 'or that may put new files on one');
unlink($root.'/boot/config/shares/app.cfg');
same(array(0, array($heldRun)), array($run('/mnt/disk1/user/app/backup'), $told), 'as a share with no settings may');
$pool('datasets', array_merge($lines('datasets'), array("disk5\tfilesystem", "disk5/data\tfilesystem")));
$pool('props', array_merge($lines('props'), array("disk5\tmountpoint\t$work/mnt/disk5")));
$mount($work.'/mnt/disk5/data');
file_put_contents($root.'/proc/self/mounts', $mounts."disk5/data $work/mnt/disk5/data zfs rw 0 0\n");
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'disk5/data', 'dest' => '/mnt/disk1/app/backup') + $job)));
same(array(0, array('skipped: Folder copies of disk5/data and below: 0 of 1 dataset(s) copied. '.$parity.'disk5/data.')),
	array(zfsmScheduleRun($job['id'], $cfg, time(), 0, function($title, $text, $type) use (&$told) { $told = array($type.': '.$text); }), $told), 'and a copy of a dataset on an array disk');
$check(false);
same(array(0, array($head.'.')), array($run(), $told), 'the first run after the check copies them');
file_put_contents($root.'/proc/self/mounts', $mounts);
exec('rm -rf '.escapeshellarg($live.'/backup'));

// By folder: two folder copies of one dataset each copy it into their own; one below with its own into the same folder takes its place
// there at its own times, the other folder's copy taking it still; its None in one folder leaves it out of that one alone, its copy made staying.
$runOf = function($records, $id) use ($cfg, &$told) {
	file_put_contents(zfsmScheduleFile(), json_encode($records));
	$told = array();
	return zfsmScheduleRun($id, $cfg, time(), 0, function($title, $text, $type) use (&$told) { $told[] = $title.' '.$type.': '.$text; });
};
$second = array('id' => '0e0e0e0e', 'dest' => '/mnt/disk 2/b') + $job;
$copy2 = $root.'/mnt/disk 2/b/tank_app';
same(array(0, array($head.'.'), 0, array($head.'.'), 'K', 'K'), array($runOf(array($job, $second), $job['id']), $told, $runOf(array($job, $second), $second['id']), $told,
	$read($copy.'/kid/k.txt'), $read($copy2.'/kid/k.txt')), 'two folder copies of one dataset, each into its own folder');
$kid = array('id' => '0c0c0c0c', 'dataset' => 'tank/app/kid') + $job;
file_put_contents($live.'/kid/k.txt', 'K3');
$one = 'ZFS Folder Copies normal: Folder copies of tank/app and below: 1 of 1 dataset(s) copied. Left out: '.$away.'; tank/app/vol is a volume, which holds no files.';
same(array(0, array($one), 'K'), array($runOf(array($job, $second, $kid), $job['id']), $told, $read($copy.'/kid/k.txt')), 'one below with its own into that folder: the run above leaves its place');
same(array(0, array('ZFS Folder Copies normal: Folder copies of tank/app/kid and below: 1 of 1 dataset(s) copied.'), 'K3', 0, 'K3'),
	array($runOf(array($job, $second, $kid), $kid['id']), $told, $read($copy.'/kid/k.txt'), $runOf(array($job, $second, $kid), $second['id']), $read($copy2.'/kid/k.txt')),
	'its own run fills it, and the other folder\'s copy still takes it');
$kidOut = array('id' => '0b0b0b0b', 'dataset' => 'tank/app/kid', 'dest' => '/mnt/disk 2/b', 'every' => 'none', 'folder' => 'none') + $job;
// A size of its own: rsync's quick check skips a file of one size and second.
file_put_contents($live.'/kid/k.txt', 'K444');
same(array(0, array($one), 'K3', 0, 'K444'), array($runOf(array($job, $second, $kidOut), $second['id']), $told, $read($copy2.'/kid/k.txt'), $runOf(array($job, $second, $kidOut), $job['id']),
	$read($copy.'/kid/k.txt')), 'its None in one folder leaves it out of that one alone');
file_put_contents($live.'/kid/k.txt', 'K');
exec('rm -rf '.escapeshellarg($root.'/mnt/disk 2/b/tank_app'));

// Two copies inside the dataset they copy, one there through its exclusive share (a link to the pool's folder): each run leaves out every
// folder copy's copy, or each would copy the other's at every run.
list($datasets, $props) = array($lines('datasets'), $lines('props'));
$pool('datasets', array_merge($datasets, array("cache\tfilesystem", "cache/appdata\tfilesystem")));
$pool('props', array_merge($props, array("cache\tmountpoint\t$real/mnt/cache")));
$mount($real.'/mnt/cache/appdata');
file_put_contents($real.'/mnt/cache/appdata/n.txt', 'N');
foreach (array('a', 'b') as $name) mkdir($real.'/mnt/cache/appdata/'.$name);
mkdir($root.'/mnt/user', 0755, true);
symlink($real.'/mnt/cache/appdata', $root.'/mnt/user/appdata');
file_put_contents($root.'/proc/self/mounts', $mounts."cache $real/mnt/cache zfs rw 0 0\ncache/appdata $real/mnt/cache/appdata zfs rw 0 0\n");
$inA = array('id' => '0a0a0a0a', 'dataset' => 'cache/appdata', 'dest' => '/mnt/cache/appdata/a') + $job;
$inB = array('id' => '0d0d0d0d', 'dest' => '/mnt/user/appdata/b') + $inA;
$runs = array();
foreach (array($inA, $inB, $inA, $inB) as $one) $runs[] = array($runOf(array($inA, $inB), $one['id']), $told);
$in = function($path) use ($real) { return file_exists($real.'/mnt/cache/appdata/'.$path); };
same(array(array_fill(0, 4, array(0, array('ZFS Folder Copies normal: Folder copies of cache/appdata and below: 1 of 1 dataset(s) copied.'))), true, true, false, false),
	array($runs, $in('a/cache_appdata/n.txt'), $in('b/cache_appdata/n.txt'), $in('a/cache_appdata/b/cache_appdata'), $in('b/cache_appdata/a/cache_appdata')),
	'two copies inside the dataset they copy, one through its share: neither holds the other');
$pool('datasets', $datasets);
$pool('props', $props);
file_put_contents($root.'/proc/self/mounts', $mounts);

// A rename: the folder copies of the dataset go into a folder of its new name, and the copy of the old one stays.
mkdir($root.'/usr/local/sbin', 0755, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
$snapOther = array('id' => 'aaaa0001', 'dataset' => 'tank/other', 'dest' => '') + $job;
unset($snapOther['folder']);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/other') + $job, array('id' => '0e0e0e0e') + $job, $snapOther)));
mkdir($root.'/mnt/disk1/backup/tank_other');
$said = function($from, $to) use ($cfg) {
	$answer = renameDataset($from, $to, 0, $cfg);
	same(array(), $answer['failed'], 'nothing failed renaming '.$from);
	return $answer['said'] ?? array();
};
same(array('the folder copies of tank/else and below' => 'copies into /mnt/disk1/backup/tank_else from its next run; the copy of the old name stays as it was until you remove it: /mnt/disk1/backup/tank_other'),
	$said('tank/other', 'tank/else'), 'a rename says where its folder copies go, and nothing of its other schedules or those of others');
$saving = zfsmJobLock(zfsmJobDir('schedule').'/settings.lock', false);
$answer = renameDataset('tank/else', 'tank/other', 0, $cfg);
same(array(array('Schedules of tank/else' => 'not moved to tank/other (Another change to the schedules is being saved; try again): Remove them in Settings and set them again under Actions, Schedules or Replicate'), null),
	array($answer['failed'], $answer['said'] ?? null), 'and nothing of them when they did not follow');
zfsmJobUnlock($saving);
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/other', 'dest' => '/mnt/disk1/gone') + $job)));
same(array('the folder copies of tank/else and below' => 'its folder is not there now, so it copies nothing until you set its folder again: /mnt/disk1/gone'),
	$said('tank/other', 'tank/else'), 'and that its folder is gone, as one in the dataset renamed goes with it');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/else') + $job)));
same(array('the folder copies of tank/other and below' => 'copies into /mnt/disk1/backup/tank_other from its next run'), $said('tank/else', 'tank/other'),
	'and of the old copy only when there is one');
mkdir($root.'/mnt/disk1/second');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/other') + $job, array('id' => '0e0e0e0e', 'dataset' => 'tank/other', 'dest' => '/mnt/disk1/second') + $job)));
same(array('the folder copies of tank/else and below' => 'copies into /mnt/disk1/backup/tank_else from its next run; the copy of the old name stays as it was until you remove it: '
	.'/mnt/disk1/backup/tank_other; copies into /mnt/disk1/second/tank_else from its next run'), $said('tank/other', 'tank/else'), 'and of each of two folder copies of one dataset');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dataset' => 'tank/else', 'every' => 'none', 'folder' => 'none') + $job)));
same(array(), $said('tank/else', 'tank/other'), 'and nothing of a None, which copies nowhere');

// rsync's own end: 23 and 24 copied what they could, which counts as a copy; another code did not.
putenv('PATH='.$work.'/shim:'.getenv('PATH'));
mkdir($work.'/shim');
$rsync = function($body) use ($work) { file_put_contents($work.'/shim/rsync', "#!/bin/sh\n".$body."\n"); chmod($work.'/shim/rsync', 0755); };
$rsync("echo 'rsync: [sender] send_files failed to open \"x\": Permission denied (13)' >&2; echo 'rsync error: some files/attrs were not transferred (code 23)' >&2; exit 23");
same(array(1, 'ZFS Folder Copies warning: Folder copies of tank/app and below: 2 of 2 dataset(s) copied', 'tank/app was copied, but not every file: rsync: [sender] send_files failed to open ?x?: Permission denied (13); '
	.'tank/app/kid was copied, but not every file: rsync: [sender] send_files failed to open ?x?: Permission denied (13).'), array($run(), strstr($told[0], '. Left', true), $cut()), 'rsync that copied what it could');
$part = ' was copied, but not every file: rsync: [sender] send_files failed to open "x": Permission denied (13)';
same(array('Folder copies of tank/app and below: 2 of 2 datasets copied. Copied, but with a problem: tank/app and 1 more. Left out: tank/app/away and 1 more', array('tank/app'.$part, 'tank/app/kid'.$part, $left)),
	$notice, 'its notification: a line for each');
// The same through cron's own notifier and Unraid's notify script.
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
foreach (array('LOG' => 'subject', 'DETAIL_LOG' => 'detail', 'MESSAGE_LOG' => 'message') as $var => $file) putenv('ZFSM_TEST_NOTIFY_'.$var.'='.$work.'/'.$file.'.log');
$part = str_replace('"', '?', $part);
same(array(1, "warning: ZFS Folder Copies\n", "warning: Folder copies of tank/app and below: 2 of 2 datasets copied. Copied, but with a problem: tank/app and 1 more. Left out: tank/app/away and 1 more."
	." Later problems of this schedule are only logged until a run works again; Run Now still notifies.\n", '- tank/app'.$part.'\n- tank/app/kid'.$part.'\n- '.$left."\n"),
	array(zfsmScheduleRun($job['id'], $cfg, time(), 0), $read($work.'/subject.log'), $read($work.'/detail.log'), $read($work.'/message.log')), 'as Unraid gets it');
putenv('ZFSM_TEST_NOTIFY_LOG');
$rsync("echo 'rsync error: error in file IO (code 11)' >&2; exit 11");
same(array(1, 'tank/app was not copied all through: rsync error: error in file IO (code 11); tank/app/kid was not copied all through: rsync error: error in file IO (code 11).'),
	array($run(), $cut()), 'rsync that failed, which may have changed the copy');
// The row's bytes: rsync's --info=progress2 lines, each ended by \r or \n, the last part kept for the next read.
same(array(1234567, ' 9'), zfsmFolderBytes("     32,768 100%   31.25MB/s    0:00:00 (xfr#1, to-chk=2/4)\r  1,234,567  12%    1.00MB/s    0:00:01 (xfr#2, to-chk=1/4)\n 9", 5),
	'the bytes rsync has copied');

// The array stopping ends rsync and the run, which is no problem; its snapshot is still removed.
$GLOBALS['zfsm_stop_on'] = 'replicate_start';
$rsync('exec sleep 20');
$began = time();
same(0, $run(), 'a run the array stops');
$stopped = 'ZFS Folder Copies skipped: Folder copies of tank/app and below: 0 of 2 dataset(s) copied. Left out: tank/app/away is mounted outside tank/app, so its copy has no place; '
	.'tank/app/vol is a volume, which holds no files. tank/app was not copied all through: the array is stopping; tank/app/kid and the datasets after it were not copied: the array is stopping.';
same(array($stopped, true, array()), array(implode('', $told), time() - $began < 10, $ours()), 'it ends at once and says so');
// And a stop that comes while rsync copies.
$GLOBALS['zfsm_stopping'] = false;
$GLOBALS['zfsm_stop_on'] = 'replicate_progress';
$rsync("printf '  1,000  1%%\\r'; exec sleep 20");
$began = time();
same(array(0, $stopped, true, array()), array($run(), implode('', $told), time() - $began < 10, $ours()), 'a stop while rsync copies ends it at once');

echo "folder_copy_test passed\n";
