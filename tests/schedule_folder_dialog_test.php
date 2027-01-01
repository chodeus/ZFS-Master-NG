<?php
// The Schedules dialog's Folder Copies (include/ZFSMScheduleFolders.php): Add and Edit of a dataset's folder copies, several per dataset, Leave Out and
// Put Back, and what the dialog lists; Settings' Copy Every Dataset to a Folder Save; through the real store and the fake zfs's pool, /proc/self/mounts faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

function publish($channel, $message) {
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-folder-dialog-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
foreach (array('boot/config/plugins/zfs.master', 'usr/local/sbin', 'proc/self', 'mnt/disk1/backup', 'mnt/disk1/other', 'mnt/disk1/third', 'mnt/usb') as $folder) mkdir($root.'/'.$folder, 0755, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
// As on Unraid: / and /mnt in RAM, disk1 mounted under /mnt; the datasets zfs has mounted.
$real = realpath($root);
$mounts = "/dev/md1p1 $real/mnt/disk1 xfs rw 0 0\ntmpfs $real/mnt tmpfs rw 0 0\nrootfs / rootfs rw 0 0\n"
	."tank/app /mnt/tank/app zfs rw 0 0\ntank/app/kid /mnt/tank/app/kid zfs rw 0 0\ntank/web /mnt/tank/web zfs rw 0 0\ntank_app /mnt/tank_app zfs rw 0 0\n";
file_put_contents($root.'/proc/self/mounts', $mounts);
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/vol\tvolume", "tank/web\tfilesystem", "tank/ro\tfilesystem",
	"tank/none\tfilesystem", "tank_app\tfilesystem"));
$pool('props', array("tank/ro\treadonly\ton", "tank/none\tmountpoint\tnone"));
$pool('marks', array());
$pool('holds', array());

$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$save = function($zdataset, $folder, $every = 'days', $id = '', $days = '0,1,2,3,4,5,6', $c = null, $copy = 'mirror', $keep = 0) use ($cfg) {
	return zfsmScheduleFolderSave($zdataset, $id, $every, $folder, '03:00', $days, $copy, $keep, $c ?? $cfg);
};
$why = function($answer) { return array($answer['saved'], preg_replace('/ at :[0-5][0-9]/', ' at :MM', $answer['why'])); };
$said = function($answer) { return array($answer['saved'], preg_replace('/ at :[0-5][0-9]/', ' at :MM', $answer['said'])); };
$ofApp = function() { return array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['dataset'] === 'tank/app'; })); };
$folders = function($zdataset) use ($cfg) { return zfsmScheduleDialogPreview($zdataset, $cfg)['folders']; };
$daily = array('server' => '', 'every' => 'days', 'minute' => 0, 'hour' => 3, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror');

// Add: a mirror of the dataset and those below; what a run copies and leaves out.
same(array(true, 'Saved: a mirror of each of 2 dataset(s) (tank/app and below) in /mnt/disk1/backup/tank_app every day at 03:00; left out: tank/app/vol is a volume, which holds no files'),
	$said($save('tank/app', '/mnt/disk1/backup')), 'a folder copy saved, and what its runs copy');
$first = $ofApp()[0];
same(array('dataset' => 'tank/app', 'dest' => '/mnt/disk1/backup') + $daily, array_diff_key($first, array('id' => 0)), 'its record');
same(true, strpos((string)file_get_contents(zfsmScheduleCronFile()), 'run '.$first['id']) !== false, 'cron runs it');
// A second into another folder: both stay, each its own.
same(array(true, 'Saved: a mirror of each of 2 dataset(s) (tank/app and below) in /mnt/disk1/other/tank_app every hour at :MM; left out: tank/app/vol is a volume, which holds no files'),
	$said($save('tank/app', '/mnt/disk1/other', 'hourly')), 'a second folder copy of one dataset');
same(array('/mnt/disk1/backup', '/mnt/disk1/other'), array_column($ofApp(), 'dest'), 'both are saved');
$second = $ofApp()[1];
// Edit: the same id, moved to another folder; into a folder it already copies into, or one gone since, nothing is saved.
// Unraid's folder picker ends a folder in /.
same(true, $save('tank/app', '/mnt/disk1/third/', 'days', $first['id'])['saved'], 'an edit that moves the folder');
$byId = function() use ($ofApp) { $map = array_column($ofApp(), 'dest', 'id'); ksort($map); return $map; };
$expect = array($first['id'] => '/mnt/disk1/third', $second['id'] => '/mnt/disk1/other');
ksort($expect);
same($expect, $byId(), 'it keeps its id');
$taken = array(false, 'Nothing was saved: tank/app already has a folder copy into that folder (every hour at :MM): Edit that one');
same(array($taken, $taken), array($why($save('tank/app', '/mnt/disk1/other/')), $why($save('tank/app', '/mnt/disk1/other', 'days', $first['id']))), 'not two of one dataset into one folder');
same(array(false, 'Nothing was saved: that folder copy is gone; it may have been removed'), $why($save('tank/app', '/mnt/disk1/backup', 'days', 'deadbeef')), 'an edit of one gone');
same(array(false, 'Nothing was saved: that folder copy is gone; it may have been removed'), $why($save('tank/web', '/mnt/disk1/backup', 'days', $first['id'])), 'nor of another dataset\'s');
same(true, zfsmScheduleSnapshotSave('tank/app', 'days', '02:00', '0', 0, $cfg)['saved'], 'a snapshot schedule of it');
$snapshots = array_values(array_filter($ofApp(), 'zfsmScheduleSnapshotsOnly'))[0];
same(array(false, 'Nothing was saved: that folder copy is gone; it may have been removed'), $why($save('tank/app', '/mnt/disk1/backup', 'days', $snapshots['id'])), 'nor of another kind\'s');
same(array('days', ''), array($snapshots['every'], (string)array_values(array_filter($ofApp(), 'zfsmScheduleSnapshotsOnly'))[0]['dest']), 'which stays as it was');
same(array(true, ''), array_values(array_intersect_key(zfsmScheduleRemove($snapshots['id'], $cfg), array('saved' => 0, 'why' => 0))), 'the snapshot schedule removed');

same(array(array(false, 'Nothing was saved: that is no dataset name'), array(false, 'Nothing was saved: reload the page and try again')),
	array($why($save('tank/../x', '/mnt/disk1/backup')), $why(zfsmScheduleFolderLeaveOut('tank/../x', '/mnt/disk1/backup', $cfg))), 'no dataset of that name');
// What the user fixes: the folder's path, Repeat.
$path = array(false, 'Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup');
same(array($path, $path, $path, $path), array($why($save('tank/web', '/boot/backup')), $why($save('tank/web', '/mnt/disk1/backup//')), $why($save('tank/web', '/mnt/disk1/../x')), $why($save('tank/web', '/mnt/'))), 'a folder under /mnt');
same(array(array(false, 'Nothing was saved: Repeat has no such choice now; reload the page and pick again'), array(false, 'Nothing was saved: tick at least one day')),
	array($why($save('tank/web', '/mnt/disk1/backup', 'none')), $why($save('tank/web', '/mnt/disk1/backup', 'days', '', ''))), 'a Repeat that runs');
// Where a run can't copy: the folder not there, in RAM or on what can't be read; a dataset with no files, one no run takes, one gone.
same(array(false, 'Nothing was saved: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/gone'), $why($save('tank/web', '/mnt/disk1/gone')), 'a folder not there');
same(array(false, 'Nothing was saved: the folder is in RAM (tmpfs), not on a disk or pool: is the disk or pool it should be on mounted? Folder: /mnt/usb'), $why($save('tank/web', '/mnt/usb')), 'one in RAM');
rename($root.'/proc/self/mounts', $root.'/proc/self/mounts.x');
same(array(false, 'Nothing was saved: what the folder is on could not be read from /proc/self/mounts. Folder: /mnt/disk1/backup'), $why($save('tank/web', '/mnt/disk1/backup')), 'mounts not read');
rename($root.'/proc/self/mounts.x', $root.'/proc/self/mounts');
same(array(array(false, 'Nothing was saved: tank/app/vol is a volume, which holds no files'), array(false, 'Nothing was saved: tank/none has no mountpoint'),
	array(false, 'Nothing was saved: tank/ro is Read Only. Scheduled snapshots and copies skip it'), array(false, 'Nothing was saved: tank/nope is gone')),
	array($why($save('tank/app/vol', '/mnt/disk1/backup')), $why($save('tank/none', '/mnt/disk1/backup')), $why($save('tank/ro', '/mnt/disk1/backup')), $why($save('tank/nope', '/mnt/disk1/backup'))),
	'datasets a run can\'t copy');
same(2, count(zfsmScheduleRead()['valid']), 'none of these saved');

// Where copies meet: one top for two datasets (the pool tank_app and tank/app), one inside another's copy, either saved first.
same(array(false, 'Nothing was saved: the folder copies of tank/app and below (every day at 03:00) also copy into /mnt/disk1/third/tank_app; pick another Folder'),
	$why($save('tank_app', '/mnt/disk1/third')), 'two datasets\' copies in one place');
mkdir($root.'/mnt/disk1/third/tank_app/old', 0755, true);
same(array(false, 'Nothing was saved: /mnt/disk1/third/tank_app/old/tank_web is inside /mnt/disk1/third/tank_app, which the folder copies of tank/app and below (every day at 03:00) make match tank/app, '
	.'so their runs would remove it; pick another Folder'), $why($save('tank/web', '/mnt/disk1/third/tank_app/old')), 'a copy inside another\'s');
mkdir($root.'/mnt/disk1/backup/tank_app/w', 0755, true);
same(true, $save('tank/web', '/mnt/disk1/backup/tank_app/w')['saved'], 'one into a folder where no copy is');
same(array(false, 'Nothing was saved: /mnt/disk1/backup/tank_app/w/tank_web is inside /mnt/disk1/backup/tank_app, which the folder copies of tank/app and below (every day at 03:00) make match tank/app, '
	.'so their runs would remove it; pick another Folder'), $why($save('tank/app', '/mnt/disk1/backup')), 'and a copy made around it');
// A user share is the same folder on each disk and pool beside it: copies meet there too, whichever way each is named.
file_put_contents($root.'/proc/self/mounts', $mounts."shfs $real/mnt/user fuse.shfs rw 0 0\n");
foreach (array('backup', 'third/tank_app/x') as $folder) mkdir($root.'/mnt/user/'.$folder, 0755, true);
same(array(array(false, 'Nothing was saved: the folder copies of tank/app and below (every day at 03:00) also copy into /mnt/user/third/tank_app; pick another Folder'),
	array(false, 'Nothing was saved: /mnt/user/third/tank_app/x/tank_web is inside /mnt/disk1/third/tank_app, which the folder copies of tank/app and below (every day at 03:00) make match tank/app, '
	.'so their runs would remove it; pick another Folder')), array($why($save('tank/app', '/mnt/user/third')), $why($save('tank/web', '/mnt/user/third/tank_app/x'))),
	'copies that meet through a user share');
same(array(true, 'Saved: a mirror of each of 1 dataset(s) (tank/app/kid and below) in /mnt/user/backup/tank_app/kid every day at 03:00'), $said($save('tank/app/kid', '/mnt/user/backup')),
	'one below at its place in the copy above, through the share');
$kidShare = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['dest'] === '/mnt/user/backup'; }))[0]['id'];
same(true, zfsmScheduleRemove($kidShare, $cfg)['saved'], 'and removed');
file_put_contents($root.'/proc/self/mounts', $mounts);
// A dataset below with its own into the same folder takes its place there, as the script lays them out.
same(array(false, 'Nothing was saved: /mnt/disk1/third/tank_app/old/tank_app/kid is inside /mnt/disk1/third/tank_app, which the folder copies of tank/app and below (every day at 03:00) make match tank/app, '
	.'so their runs would remove it; pick another Folder'), $why($save('tank/app/kid', '/mnt/disk1/third/tank_app/old')), 'one below, inside the copy above but not at its place there');
same(array(true, 'Saved: a mirror of each of 1 dataset(s) (tank/app/kid and below) in /mnt/disk1/third/tank_app/kid every day at 03:00'),
	$said($save('tank/app/kid', '/mnt/disk1/third')), 'one below into the same folder');
same(array(true, 'Saved: a mirror of each of 1 dataset(s) (tank/app and below) in /mnt/disk1/third/tank_app every day at 03:00; left out: tank/app/vol is a volume, which holds no files'),
	$said($save('tank/app', '/mnt/disk1/third', 'days', $first['id'])), 'and the one above no longer copies it there');
// A dataset a run could not read is not counted, and Save says so.
putenv('ZFSM_TEST_COVER_FAIL=tank/app/kid');
same(array(true, 'Saved: a mirror of each of 1 dataset(s) (tank/app and below) in /mnt/disk1/other/tank_app every hour at :MM; left out: tank/app/vol is a volume, which holds no files; '
	."not every dataset could be read: cannot open 'tank/app/kid': Input/output error"), $said($save('tank/app', '/mnt/disk1/other', 'hourly', $second['id'])), 'one not read');
putenv('ZFSM_TEST_COVER_FAIL');
// Folder copies name no snapshot by Snapshots Pattern: one that names them as zfs refuses stops none.
same(true, $save('tank/web', '/mnt/disk1/other', 'days', '', '0,1,2,3,4,5,6', array('snap_pattern' => 'Y/m/d-His') + $cfg)['saved'], 'Snapshots Pattern is not theirs');

// The dialog: its own, and each from above, by folder.
$kid = array_values(zfsmScheduleOwn(zfsmScheduleRead()['valid'], 'tank/app/kid', 'zfsmScheduleFolders'))[0];
same(array('own' => array(array('every' => 'days', 'time' => '03:00', 'days' => range(0, 6), 'date' => 1, 'keep' => '', 'id' => $kid['id'],
	'folder' => '/mnt/disk1/third', 'server' => '', 'copy' => 'mirror', 'text' => 'Its own: a mirror in /mnt/disk1/third/tank_app/kid every day at 03:00', 'skipped' => '')),
	'above' => array(array('folder' => '/mnt/disk1/other', 'server' => '', 'left_out' => '', 'settings' => false, 'text' => 'Copied into /mnt/disk1/other/tank_app/kid every hour at :'.sprintf('%02d', $second['minute']).', by the folder copy of tank/app', 'skipped' => '')), 'servers' => array(), 'hosts' => array()),
	$folders('tank/app/kid'), 'what the dialog lists');
// Leave Out: a None into that folder alone; Put Back removes it.
$out = zfsmScheduleFolderLeaveOut('tank/app/kid', '/mnt/disk1/other', $cfg);
same(array(true, '', ''), array($out['saved'], $out['why'], $out['said']), 'Leave Out');
$none = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['every'] === 'none'; }))[0];
same(array('dataset' => 'tank/app/kid', 'dest' => '/mnt/disk1/other', 'server' => '', 'every' => 'none', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'none'),
	array_diff_key($none, array('id' => 0)), 'its record');
same(array(array($kid['id']), array(array('folder' => '/mnt/disk1/other', 'server' => '', 'left_out' => $none['id'], 'settings' => false, 'text' => 'Left out of the folder copy of tank/app into /mnt/disk1/other', 'skipped' => ''))),
	array(array_column($folders('tank/app/kid')['own'], 'id'), $folders('tank/app/kid')['above']), 'the dialog says so, and lists no None as its own');
same(array(false, 'Nothing was saved: that folder copy is gone; it may have been removed'), $why($save('tank/app/kid', '/mnt/disk1/other', 'days', $none['id'])), 'an edit of a None');
// Its own into a folder it is left out of takes that None's place; an edit of one saved after the None that moves there keeps its id.
mkdir($root.'/mnt/disk1/fifth');
same(true, $save('tank/app/kid', '/mnt/disk1/fifth')['saved'], 'another of its own, saved after the None');
$kidDests = function() { $map = array_column(zfsmScheduleOwn(zfsmScheduleRead()['valid'], 'tank/app/kid', 'zfsmScheduleFolders'), 'dest', 'id'); ksort($map); return $map; };
// From the record: an id of digits alone is an int as an array key.
$late = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['dest'] === '/mnt/disk1/fifth'; }))[0]['id'];
same(true, $save('tank/app/kid', '/mnt/disk1/other', 'days', $late)['saved'], 'its own moved where it is left out');
$expect = array($kid['id'] => '/mnt/disk1/third', $late => '/mnt/disk1/other');
ksort($expect);
same($expect, $kidDests(), 'the None gone, its id kept');
same(array(true, ''), array_values(array_intersect_key(zfsmScheduleRemove($late, $cfg), array('saved' => 0, 'why' => 0))), 'the moved copy removed');
$out = zfsmScheduleFolderLeaveOut('tank/app/kid', '/mnt/disk1/other', $cfg);
$none = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['every'] === 'none'; }))[0];
same(array(false, 'Nothing was saved: reload the page and try again'), $why(zfsmScheduleFolderLeaveOut('tank/app/kid', '/mnt/disk1//other', $cfg)), 'Leave Out of no folder');
same(true, zfsmScheduleRemove($none['id'], $cfg)['saved'], 'Put Back');
same('', $folders('tank/app/kid')['above'][0]['left_out'], 'copied again');
// A None meets no other's copy, as it copies nothing: pools tank and tank_app both into one folder.
mkdir($root.'/mnt/disk1/fourth');
same(array(true, true), array($save('tank', '/mnt/disk1/fourth')['saved'], $save('tank_app', '/mnt/disk1/fourth')['saved']), 'two pools into one folder');
same(array(false, 'Nothing was saved: /mnt/disk1/fourth/tank_app/kid is inside /mnt/disk1/fourth/tank_app, which the folder copies of tank_app and below (every day at 03:00) make match tank_app, '
	.'so their runs would remove it; pick another Folder'), $why($save('tank/app/kid', '/mnt/disk1/fourth')), 'a copy whose name is inside another pool\'s copy');
$out = zfsmScheduleFolderLeaveOut('tank/app/kid', '/mnt/disk1/fourth', $cfg);
same(array(true, ''), array($out['saved'], $out['why']), 'Leave Out where its copy\'s name is inside another pool\'s copy');
same(true, zfsmScheduleRemove(array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['every'] === 'none'; }))[0]['id'], $cfg)['saved'], 'Put Back');
// Left out by one above: no copy from that folder reaches it.
same(true, zfsmScheduleFolderLeaveOut('tank/app', '/mnt/disk1/fourth', $cfg)['saved'], 'Leave Out of the one above');
same(array('/mnt/disk1/other'), array_column($folders('tank/app/kid')['above'], 'folder'), 'nothing from that folder');
$tankApp = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['dataset'] === 'tank_app' && $job['dest'] === '/mnt/disk1/fourth'; }))[0];
same(true, $save('tank_app', '/mnt/disk1/fourth', 'hourly', $tankApp['id'])['saved'], 'a None is no copy for another\'s to meet: the pool tank_app saved again where tank/app is left out');
// Its own whose folder is not there now: why no run copies.
rename($root.'/mnt/disk1/third', $root.'/mnt/disk1/third.x');
same(array('', 'the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/third'), array_column($folders('tank/app')['own'], 'skipped'), 'its folder gone, each by folder');
rename($root.'/mnt/disk1/third.x', $root.'/mnt/disk1/third');
// Why the runs of each would copy nothing of it now, as they say it: a volume, one mounted outside (its path ending in its name or not), one
// not mounted, one Read Only; the same with the dataset of the copy not mounted. A dataset not read: none; the copy's dataset not read: why.
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/vol\tvolume", "tank/app/away\tfilesystem", "tank/app/far\tfilesystem",
	"tank/app/off\tfilesystem", "tank/app/ro\tfilesystem", "tank/web\tfilesystem", "tank_app\tfilesystem"));
$pool('props', array("tank/app/away\tmountpoint\t/mnt/elsewhere/away", "tank/app/far\tmountpoint\t/mnt/remote", "tank/app/ro\treadonly\ton"));
$outside = "tank/app/away /mnt/elsewhere/away zfs rw 0 0\ntank/app/far /mnt/remote zfs rw 0 0\ntank/app/ro /mnt/tank/app/ro zfs ro 0 0\n";
$ro = 'tank/app/ro is Read Only';
file_put_contents($root.'/proc/self/mounts', $mounts.$outside);
$skipped = function($zdataset, $list = 'above') use ($folders) { return array_column($folders($zdataset)[$list], 'skipped', 'folder'); };
$both = function($why) { return array('/mnt/disk1/other' => $why, '/mnt/disk1/third' => $why); };
same(array($both('tank/app/vol is a volume, which holds no files'), $both('tank/app/away is mounted outside tank/app, so its copy has no place'),
	$both('tank/app/far is mounted outside tank/app, so its copy has no place'), $both('tank/app/off is not mounted'), $both($ro), $both(''), $both(''), $both('')),
	array($skipped('tank/app/vol'), $skipped('tank/app/away'), $skipped('tank/app/far'), $skipped('tank/app/off'), $skipped('tank/app/ro'), $skipped('tank/app/kid') + $skipped('tank/app/kid', 'own'),
	$skipped('tank/app', 'own'), $skipped('tank/app/gone')), 'each from above, and its own');
file_put_contents($root.'/proc/self/mounts', str_replace("tank/app /mnt/tank/app zfs rw 0 0\n", '', $mounts).$outside);
same(array($both(''), $both('tank/app/away is mounted outside tank/app, so its copy has no place'), $both('tank/app/far is mounted outside tank/app, so its copy has no place'),
	$both($ro), $both('tank/app is not mounted')), array($skipped('tank/app/kid') + $skipped('tank/app/kid', 'own'), $skipped('tank/app/away'), $skipped('tank/app/far'), $skipped('tank/app/ro'),
	$skipped('tank/app', 'own')), 'with the dataset of the copy not mounted');
putenv('ZFSM_TEST_COVER_FAIL=tank/app');
same(array(array('/mnt/disk1/other' => "tank/app could not be read: cannot open 'tank/app': Input/output error"), array('/mnt/disk1/third' => '')), array($skipped('tank/app/kid'), $skipped('tank/app/kid', 'own')),
	'the copy\'s dataset not read: why, and its own as before');
putenv('ZFSM_TEST_COVER_FAIL');
file_put_contents($root.'/proc/self/mounts', $mounts);

// Copy Every Dataset to a Folder: where it copies a dataset there and why a run copies nothing of it now, read from the dataset at the top of
// its pool; one left out in Settings (Leave Out, a pool's own dataset) with no button; Leave Out here and Put Back.
mkdir($root.'/mnt/disk1/every');
$every = array('id' => 'e0e0e0e0', 'dataset' => '', 'dest' => '/mnt/disk1/every') + $daily + array('leave_out' => array('web'));
file_put_contents(zfsmScheduleFile(), json_encode(array($every)));
$above = function($zdataset) use ($folders) { return $folders($zdataset)['above']; };
$byEvery = function($text, $skipped = '') { return array(array('folder' => '/mnt/disk1/every', 'server' => '', 'left_out' => '', 'settings' => false, 'text' => $text, 'skipped' => $skipped)); };
$inSettings = function($text) { return array(array('folder' => '/mnt/disk1/every', 'server' => '', 'left_out' => '', 'settings' => true, 'text' => $text, 'skipped' => '')); };
same(array($byEvery('Copied into /mnt/disk1/every/tank_app/kid every day at 03:00, by Copy Every Dataset to a Folder'),
	$byEvery('Copied into /mnt/disk1/every/tank_app/away every day at 03:00, by Copy Every Dataset to a Folder', 'tank/app/away is mounted outside tank/app, so its copy has no place'),
	$inSettings('Copy Every Dataset to a Folder, which leaves this dataset out (Leave Out: web): not copied into /mnt/disk1/every'),
	$inSettings('Copy Every Dataset to a Folder, which leaves out a pool\'s own dataset: not copied into /mnt/disk1/every')),
	array($above('tank/app/kid'), $above('tank/app/away'), $above('tank/web'), $above('tank')), 'what copies each there, and what leaves one out in Settings');
same(true, zfsmScheduleFolderLeaveOut('tank/web', '/mnt/disk1/every', $cfg)['saved'], 'a None for one Leave Out leaves out in Settings too');
$webNone = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['every'] === 'none'; }))[0]['id'];
same(array(array('folder' => '/mnt/disk1/every', 'server' => '', 'left_out' => $webNone, 'settings' => false, 'text' => 'Left out of Copy Every Dataset to a Folder into /mnt/disk1/every', 'skipped' => '')),
	$above('tank/web'), 'its None first, with Put Back');
same(true, zfsmScheduleRemove($webNone, $cfg)['saved'], 'Put Back of it');
same(true, zfsmScheduleFolderLeaveOut('tank/app', '/mnt/disk1/every', $cfg)['saved'], 'Leave Out of it');
$none = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['every'] === 'none'; }))[0];
same(array(array(array('folder' => '/mnt/disk1/every', 'server' => '', 'left_out' => $none['id'], 'settings' => false, 'text' => 'Left out of Copy Every Dataset to a Folder into /mnt/disk1/every', 'skipped' => '')), array()),
	array($above('tank/app'), $above('tank/app/kid')), 'left out, with Put Back; nothing reaches the one below');
// A None stays saved, and in Settings' list with Edit, while no copy from above goes there: once that is off, or under another's None.
$idle = function($id) { return array(array('folder' => '/mnt/disk1/every', 'server' => '', 'left_out' => $id, 'settings' => false, 'text' => 'Left out of folder copies into /mnt/disk1/every, but none would copy it there now', 'skipped' => '')); };
$saved = file_get_contents(zfsmScheduleFile());
same(true, zfsmScheduleFolderLeaveOut('tank/app/kid', '/mnt/disk1/every', $cfg)['saved'], 'Leave Out of one below it too');
$kidNone = array_values(zfsmScheduleOwn(zfsmScheduleRead()['valid'], 'tank/app/kid', 'zfsmScheduleFolders'))[0]['id'];
same($idle($kidNone), $above('tank/app/kid'), 'left out below another left out: said, with Put Back');
file_put_contents(zfsmScheduleFile(), $saved);
same(true, zfsmScheduleFoldersOff()['saved'], 'Copy Every Dataset to a Folder off');
same(array($idle($none['id']), array(), array()), array($above('tank/app'), $above('tank/app/kid'), $above('tank/web')), 'the None left behind too, and only for its own dataset');
file_put_contents(zfsmScheduleFile(), $saved);
same(array(true, ''), array(zfsmScheduleRemove($none['id'], $cfg)['saved'], $above('tank/app')[0]['left_out']), 'Put Back');
// Where copies meet: another's folder inside its folder (not the folder itself, where a dataset's own takes its place), or its folder inside
// another's copy, whichever is saved first.
mkdir($root.'/mnt/disk1/every/usb');
$inside = array(false, 'Nothing was saved: the folder copies of tank/web and below (every day at 03:00) copy into /mnt/disk1/every/usb, inside the folder of Copy Every Dataset to a Folder; '
	.'pick another Folder');
$web = array('id' => 'a0a0a0a0', 'dataset' => 'tank/web', 'dest' => '/mnt/disk1/every/usb') + $daily;
same(array($inside, substr($inside[1], strlen('Nothing was saved: '))), array($why($save('tank/web', '/mnt/disk1/every/usb')), zfsmFolderMeet($every, array($web))),
	'another\'s folder inside its folder');
same(array(true, 'Saved: a mirror of each of 1 dataset(s) (tank/app/kid and below) in /mnt/disk1/every/tank_app/kid every day at 03:00'), $said($save('tank/app/kid', '/mnt/disk1/every')),
	'one into its folder');
same(array(), $above('tank/app/kid'), 'takes its place there');
mkdir($root.'/mnt/disk1/old');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('dest' => '/mnt/disk1/old/tank_web/x') + $every)));
$around = array(false, 'Nothing was saved: /mnt/disk1/old/tank_web/x is inside /mnt/disk1/old/tank_web, which the folder copies of tank/web and below (every day at 03:00) make match tank/web, '
	.'so their runs would remove it; pick another Folder');
same(array($around, substr($around[1], strlen('Nothing was saved: '))), array($why($save('tank/web', '/mnt/disk1/old')),
	zfsmFolderMeet(array('dest' => '/mnt/disk1/old/tank_web/x') + $every, array(array('dest' => '/mnt/disk1/old') + $web))), 'its folder inside another\'s copy');
same('Copy Every Dataset to a Folder (every day at 03:00) also copies into /mnt/disk1/every; pick another Folder',
	zfsmFolderMeet(array('id' => 'b0b0b0b0', 'dataset' => 'every', 'dest' => '/mnt/disk1') + $web, array($every)), 'a pool\'s own copied into its folder');

// Settings' Save of Copy Every Dataset to a Folder: what its runs copy, by their plan; a new Folder moves the one record, its id kept; Off removes it.
file_put_contents(zfsmScheduleFile(), '[]');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/vol\tvolume", "tank/web\tfilesystem", "tank_app\tfilesystem"));
$pool('props', array());
$settings = function($folder, $every = 'days', $leave = array(), $days = '0,1,2,3,4,5,6', $copy = 'mirror', $keep = 0) use ($cfg) {
	return zfsmScheduleFoldersSave($folder, $every, '03:00', $days, $copy, $keep, $cfg, 5, $leave);
};
$everyOf = function() { return array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return zfsmScheduleFolders($job) && $job['dataset'] === ''; })); };
same(array(true, 'Saved: a mirror of each of 2 dataset(s) in /mnt/disk1/every every day at 03:00; left out: tank/vol is a volume, which holds no files. Leave Out leaves out 1 dataset(s); nothing matches nope*'),
	$said($settings('/mnt/disk1/every/', 'days', array('web', 'nope*'))), 'saved, with what its runs copy and what Leave Out leaves out');
$saved = $everyOf();
same(array(array('dataset' => '', 'dest' => '/mnt/disk1/every') + $daily + array('leave_out' => array('web', 'nope*'))), array(array_diff_key($saved[0], array('id' => 0))), 'its record');
same(true, strpos((string)file_get_contents(zfsmScheduleCronFile()), 'run '.$saved[0]['id']) !== false, 'cron runs it');
// Its Leave Outs in Main go with it to another Folder, but one out of a dataset's own copy there; one at or below a record in the new folder goes.
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/vol\tvolume", "tank/web\tfilesystem", "tank/web/log\tfilesystem", "tank_app\tfilesystem"));
$noneIn = function($zdataset, $folder) {
	return array_values(array_filter(zfsmScheduleRead()['valid'], function($job) use ($zdataset, $folder) { return $job['every'] === 'none' && $job['dataset'] === $zdataset && $job['dest'] === $folder; }));
};
$outs = array(array('tank/vol', '/mnt/disk1/every'), array('tank/web', '/mnt/disk1/every'), array('tank/web/log', '/mnt/disk1/every'), array('tank/app/kid', '/mnt/disk1/every'));
same(array(true, true, true, true, true, true), array_merge(array_map(function($out) use ($cfg) { return zfsmScheduleFolderLeaveOut($out[0], $out[1], $cfg)['saved']; }, $outs),
	array($save('tank/app', '/mnt/disk1/every')['saved'], $save('tank/web', '/mnt/disk1/backup')['saved'])), 'Leave Outs in its folder, a dataset\'s own copy into it and one into another');
$vol = $noneIn('tank/vol', '/mnt/disk1/every')[0]['id'];
same(array(true, 'Saved: a mirror of each of 2 dataset(s) in /mnt/disk1/backup every hour at :MM'), $said($settings('/mnt/disk1/backup', 'hourly')), 'another Folder, and Leave Out emptied');
$moved = $everyOf();
same(array(1, $saved[0]['id'], '/mnt/disk1/backup', 'hourly', false), array(count($moved), $moved[0]['id'], $moved[0]['dest'], $moved[0]['every'], isset($moved[0]['leave_out'])), 'the one record moved, its id kept');
$webOwn = zfsmScheduleOwn(zfsmScheduleRead()['valid'], 'tank/web', zfsmFolderInto('/mnt/disk1/backup'));
same(array(array($vol), array(), array(), array(), array('days'), 1), array(array_column($noneIn('tank/vol', '/mnt/disk1/backup'), 'id'), $noneIn('tank/web', '/mnt/disk1/every'), $noneIn('tank/web', '/mnt/disk1/backup'),
	array_merge($noneIn('tank/web/log', '/mnt/disk1/every'), $noneIn('tank/web/log', '/mnt/disk1/backup')), array_column($webOwn, 'every'), count($noneIn('tank/app/kid', '/mnt/disk1/every'))),
	'a Leave Out moved with it, its id kept; those at or below an own copy in the new folder gone, that copy kept whole; one out of the own copy in the old one stays');
same(array(true, array($vol), array($moved[0]['id'])), array($settings('/mnt/disk1/backup', 'hourly')['saved'], array_column($noneIn('tank/vol', '/mnt/disk1/backup'), 'id'), array_column($everyOf(), 'id')),
	'saved again in the same Folder: each stays');
foreach (array_merge($noneIn('tank/vol', '/mnt/disk1/backup'), array_values($webOwn), $noneIn('tank/app/kid', '/mnt/disk1/every'),
	array_values(zfsmScheduleOwn(zfsmScheduleRead()['valid'], 'tank/app', zfsmFolderInto('/mnt/disk1/every')))) as $job) zfsmScheduleRemove($job['id'], $cfg);
same(array($moved[0]['id']), array_column(zfsmScheduleRead()['valid'], 'id'), 'each removed again');
// Two datasets whose copies get one name: not counted, and why; Leave Out of one copies the other.
$pool('datasets', array("tank\tfilesystem", "tank/a_b\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/vol\tvolume", "tank/web\tfilesystem", "tank_a\tfilesystem", "tank_a/b\tfilesystem",
	"tank_app\tfilesystem"));
file_put_contents($root.'/proc/self/mounts', $mounts."tank/a_b /mnt/tank/a_b zfs rw 0 0\ntank_a/b /mnt/tank_a/b zfs rw 0 0\n");
same(array(array(true, 'Saved: a mirror of each of 3 dataset(s) in /mnt/disk1/backup every day at 03:00; left out: tank/vol is a volume, which holds no files; '
	.'not copied: tank/a_b and tank_a/b would go into one folder: rename one, or leave one out'), array(true, 'Saved: a mirror of each of 4 dataset(s) in /mnt/disk1/backup every day at 03:00; '
	.'left out: tank/vol is a volume, which holds no files. Leave Out leaves out 1 dataset(s)')), array($said($settings('/mnt/disk1/backup')), $said($settings('/mnt/disk1/backup', 'days', array('a_b')))),
	'a clash, then one left out');
file_put_contents($root.'/proc/self/mounts', $mounts);
putenv('ZFSM_TEST_COVER_FAIL=1');
same(array(true, 'Saved: a mirror of each dataset in /mnt/disk1/backup every day at 03:00; not every dataset could be read: cannot iterate filesystems: Input/output error'),
	$said($settings('/mnt/disk1/backup')), 'no dataset read');
putenv('ZFSM_TEST_COVER_FAIL');
$path = array(false, 'Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup');
same(array($path, $path, array(false, 'Nothing was saved: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/gone'),
	array(false, 'Nothing was saved: the folder is in RAM (tmpfs), not on a disk or pool: is the disk or pool it should be on mounted? Folder: /mnt/usb'),
	array(false, 'Nothing was saved: under Leave Out, give a name without its pool, such as appdata, not tank/web'), array(false, 'Nothing was saved: Repeat has no such choice now; reload the page and pick again'),
	array(false, 'Nothing was saved: tick at least one day')), array($why($settings('/boot/backup')), $why($settings('/mnt/disk1/backup//')), $why($settings('/mnt/disk1/gone')), $why($settings('/mnt/usb')),
	$why($settings('/mnt/disk1/backup', 'days', array('tank/web'))), $why($settings('/mnt/disk1/backup', 'none')), $why($settings('/mnt/disk1/backup', 'days', array(), ''))), 'what Save refuses');
// Another folder copy inside its folder, or its folder inside another's copy: nothing saved, the record where it was.
same(array(true, true), array($save('tank/web', '/mnt/disk1/every/usb')['saved'], $save('tank/web', '/mnt/disk1/old')['saved']), 'two folder copies of a dataset');
mkdir($root.'/mnt/disk1/old/tank_web/x', 0755, true);
same(array(array(false, 'Nothing was saved: the folder copies of tank/web and below (every day at 03:00) copy into /mnt/disk1/every/usb, inside the folder of Copy Every Dataset to a Folder; pick another Folder'),
	array(false, 'Nothing was saved: /mnt/disk1/old/tank_web/x is inside /mnt/disk1/old/tank_web, which the folder copies of tank/web and below (every day at 03:00) make match tank/web, so their runs would remove it; '
	.'pick another Folder')), array($why($settings('/mnt/disk1/every')), $why($settings('/mnt/disk1/old/tank_web/x'))), 'where copies meet');
same(array($moved[0]['id'] => '/mnt/disk1/backup'), array_column($everyOf(), 'dest', 'id'), 'and the record stays');
// Off: the record goes, the copies of a dataset's own stay; Off with none is Off.
$off = array(true, 'Copy Every Dataset to a Folder is off; the copies it made stay');
$text = file_get_contents(zfsmScheduleFile());
file_put_contents(zfsmScheduleFile(), '{');
$unread = $settings('', 'off');
file_put_contents(zfsmScheduleFile(), $text);
same(array(false, '', zfsmScheduleUnreadable()), array($unread['saved'], $unread['said'], $unread['why']), 'Off, its schedules not read: nothing said but why');
same(array($off, array(), 2, $off), array($said($settings('', 'off')), $everyOf(), count(zfsmScheduleRead()['valid']), $said($settings('/boot', 'off'))), 'Off');

// Dated versions: Copy and Versions to keep saved and said, what Save refuses; a Mirror refused where its runs would refuse a dataset (Q3) by
// their plan; what stays beside the versions said; the dialog's lines; another's copy inside its top.
file_put_contents(zfsmScheduleFile(), '[]');
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/web\tfilesystem"));
foreach (array('ver', 'evm') as $folder) mkdir($root.'/mnt/disk1/'.$folder);
$dated = function($zdataset, $folder, $keep = 0, $id = '', $copy = 'versions') use ($save) { return $save($zdataset, $folder, 'days', $id, '0,1,2,3,4,5,6', null, $copy, $keep); };
$ownIn = function($zdataset, $folder) { return array_values(zfsmScheduleOwn(zfsmScheduleRead()['valid'], $zdataset, zfsmFolderInto($folder)))[0] ?? null; };
same(array(true, 'Saved: dated versions of each of 1 dataset(s) (tank/web and below) in /mnt/disk1/ver/tank_web every day at 03:00; it keeps 7 daily and 4 weekly of its versions'),
	$said($dated('tank/web', '/mnt/disk1/ver', '7d 4w')), 'Dated versions saved, and what it keeps');
$web = $ownIn('tank/web', '/mnt/disk1/ver');
same(array('dataset' => 'tank/web', 'dest' => '/mnt/disk1/ver') + array_replace($daily, array('keep' => '7d 4w', 'folder' => 'versions')), array_diff_key($web, array('id' => 0)), 'its record');
same(array(array(false, 'Nothing was saved: under Versions to keep, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all'),
	array(false, 'Nothing was saved: Copy has no such choice now; reload the page and pick again'), true, 0),
	array($why($dated('tank/web', '/mnt/disk1/ver', -1, $web['id'])), $why($dated('tank/web', '/mnt/disk1/ver', 0, $web['id'], 'link')), $dated('tank/app', '/mnt/disk1/ver', -1, '', 'mirror')['saved'],
	$ownIn('tank/app', '/mnt/disk1/ver')['keep']), 'a Versions to keep or Copy it can\'t read refused; a mirror reads none');
same(array(false, 'Nothing was saved: Copy has no such choice now; reload the page and pick again'), $why($dated('tank/web', '/mnt/disk1/ver', 0, $web['id'], 'none')), 'a None is no Copy');
mkdir($root.'/mnt/disk1/ver/tank_web/2024-01-01_0000', 0755, true);
same(array(array(false, 'Nothing was saved: /mnt/disk1/ver/tank_web holds dated versions, which a mirror could remove: pick Dated versions, or another Folder'), 'versions'),
	array($why($dated('tank/web', '/mnt/disk1/ver', 0, $web['id'], 'mirror')), $ownIn('tank/web', '/mnt/disk1/ver')['folder']), 'Dated versions to Mirror refused, the record as it was');
// Mirror to Dated versions: a mirror's file stays beside the versions; a stopped run's version and the place of one below with its own copy there don't.
same(true, $save('tank/app/kid', '/mnt/disk1/ver')['saved'], 'one below with its own copy there');
foreach (array('kid', '2024-02-02_0000', '2024-03-03_0000.part') as $place) mkdir($root.'/mnt/disk1/ver/tank_app/'.$place, 0755, true);
file_put_contents($root.'/mnt/disk1/ver/tank_app/a.txt', 'A');
$app = $ownIn('tank/app', '/mnt/disk1/ver');
$kept = 'Saved: dated versions of each of 1 dataset(s) (tank/app and below) in /mnt/disk1/ver/tank_app every day at 03:00; it keeps all versions';
same(array(true, $kept.'; the files already in /mnt/disk1/ver/tank_app stay beside the versions until you remove them'), $said($dated('tank/app', '/mnt/disk1/ver', 0, $app['id'])),
	'Mirror to Dated versions with a mirror\'s file there');
unlink($root.'/mnt/disk1/ver/tank_app/a.txt');
same(array(true, $kept), $said($dated('tank/app', '/mnt/disk1/ver', 0, $app['id'])), 'with only versions and the place of one below there');
mkdir($root.'/mnt/disk1/ver/tank_app/w');
same(array(false, 'Nothing was saved: /mnt/disk1/ver/tank_app/w/tank_web is inside /mnt/disk1/ver/tank_app, which holds the dated versions of tank/app (every day at 03:00); pick another Folder'),
	$why($save('tank/web', '/mnt/disk1/ver/tank_app/w')), 'a copy inside the top of dated versions');
// Copy Every Dataset to a Folder: a Mirror into a top holding versions refused; one a dataset's own Dated versions there takes is not its top.
mkdir($root.'/mnt/disk1/evm/tank_web/2024-01-01_0000', 0755, true);
same(array(false, 'Nothing was saved: /mnt/disk1/evm/tank_web holds dated versions, which a mirror could remove: pick Dated versions, or another Folder'), $why($settings('/mnt/disk1/evm')),
	'a Mirror into a top holding versions');
same(array(true, array(true, 'Saved: a mirror of each of 2 dataset(s) in /mnt/disk1/evm every day at 03:00')), array($dated('tank/web', '/mnt/disk1/evm')['saved'], $said($settings('/mnt/disk1/evm'))),
	'that dataset\'s own Dated versions there takes its place: the mirror saved');
// Its top's place of one below whose own copy goes into another folder is what a mirror left there; only tops are named.
mkdir($root.'/mnt/disk1/evm/tank_app/kid', 0755, true);
file_put_contents($root.'/mnt/disk1/evm/tank_app/kid/k.txt', 'K');
same(array(true, 'Saved: dated versions of each of 2 dataset(s) in /mnt/disk1/evm every day at 03:00; it keeps the newest 3 of its versions; the files already in /mnt/disk1/evm/tank_app '
	.'stay beside the versions until you remove them'), $said($settings('/mnt/disk1/evm', 'days', array(), '0,1,2,3,4,5,6', 'versions', '3')), 'Dated versions in Settings');
// The place of one below holding a dated version it lacks: refused as a run refuses it; saved once that is gone.
mkdir($root.'/mnt/disk1/mir/tank_app/kid/2024-01-01_0000', 0755, true);
same(array(array(false, 'Nothing was saved: /mnt/disk1/mir/tank_app/kid holds dated versions, which a mirror could remove: pick Dated versions, or another Folder'), true),
	array($why($save('tank/app', '/mnt/disk1/mir')), rmdir($root.'/mnt/disk1/mir/tank_app/kid/2024-01-01_0000') && $save('tank/app', '/mnt/disk1/mir')['saved']), 'a Mirror into the place of one below holding dated versions');
$mirror = array_values(array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['dest'] === '/mnt/disk1/mir'; }))[0];
mkdir($root.'/mnt/disk1/mir/tank_app/kid/2024-01-01_0000.part');
same(array(false, 'Nothing was saved: /mnt/disk1/mir/tank_app/kid holds dated versions, which a mirror could remove: pick Dated versions, or another Folder'),
	$why($save('tank/app', '/mnt/disk1/mir', 'days', $mirror['id'])), 'and one holding a version a run did not complete');
rmdir($root.'/mnt/disk1/mir/tank_app/kid/2024-01-01_0000.part');
// One that place can't be read: refused, read as nobody, as root reads any folder.
chmod($work, 0755);
chmod($root.'/mnt/disk1/mir/tank_app/kid', 0700);
$not = 'posix_setgid(65534); posix_setuid(65534); require $argv[1]; list($job, $jobs, $listed, $mounts, $GLOBALS["zfsm_root"]) = json_decode($argv[2], true); '
	.'echo zfsmFolderMirrorNot($job, $jobs, $listed, $mounts, array());';
$args = json_encode(array($mirror, zfsmScheduleRead()['valid'], zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT), zfsmFolderMounts(), $root));
exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($not).' '.escapeshellarg(__DIR__.'/../zfs.master/backend/ZFSMOperations.php').' '.escapeshellarg($args), $refused, $code);
chmod($root.'/mnt/disk1/mir/tank_app/kid', 0755);
same(array(0, array('/mnt/disk1/mir/tank_app/kid could not be read, so it may hold dated versions a mirror could remove')), array($code, $refused),
	'and one whose place can\'t be read');
// The dialog: its own of each kind, Copy among Repeat's fields; Dated versions from above.
$own = $folders('tank/web')['own'];
same(array(array('/mnt/disk1/evm', 'versions', '', 'Its own: dated versions in /mnt/disk1/evm/tank_web every day at 03:00; it keeps all versions'),
	array('/mnt/disk1/ver', 'versions', '7d 4w', 'Its own: dated versions in /mnt/disk1/ver/tank_web every day at 03:00; it keeps 7 daily and 4 weekly of its versions')),
	array_map(null, array_column($own, 'folder'), array_column($own, 'copy'), array_column($own, 'keep'), array_column($own, 'text')), 'its own, with Copy and Versions to keep');
same(array('Copied into the dated versions in /mnt/disk1/evm/tank_app every day at 03:00, by Copy Every Dataset to a Folder',
	'Copied into /mnt/disk1/mir/tank_app/kid every day at 03:00, by the folder copy of tank/app'), array_column($folders('tank/app/kid')['above'], 'text'), 'one below, copied into each version or a mirror');
// The place of one two below with its own copy there is not beside the versions: its folder at the top holds it.
file_put_contents($root.'/proc/self/mounts', $mounts."tank/app/kid/deep /mnt/tank/app/kid/deep zfs rw 0 0\n");
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/kid/deep\tfilesystem", "tank/web\tfilesystem"));
mkdir($root.'/mnt/disk1/dv/tank_app/kid/deep', 0755, true);
same(array(true, true, 'Saved: dated versions of each of 2 dataset(s) (tank/app and below) in /mnt/disk1/dv/tank_app every day at 03:00; it keeps all versions'),
	array_merge(array($save('tank/app/kid/deep', '/mnt/disk1/dv')['saved']), $said($dated('tank/app', '/mnt/disk1/dv'))), 'with the place of one two below there');

// A dataset's own copy or None gone from a folder a Mirror from above then copies it into: what that Mirror would refuse there is said, by
// Save, Remove and the dialog, and it is saved all the same.
file_put_contents($root.'/proc/self/mounts', $mounts);
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/kid/deep\tfilesystem", "tank/web\tfilesystem"));
$up = "$root/mnt/disk1/up";
foreach (array('tank_web/2024-01-01_0000', 'tank_app/kid') as $place) mkdir($up.'/'.$place, 0755, true);
$records = function($more, $leave = array(), $copy = 'mirror') use ($every) { file_put_contents(zfsmScheduleFile(), json_encode(array_merge(array(zfsmScheduleLeaveOutSet(array('dest' => '/mnt/disk1/up', 'folder' => $copy) + $every, $leave)), $more))); };
$own = function($zdataset, $id, $more = array()) use ($daily) { return $more + array('id' => $id, 'dataset' => $zdataset, 'dest' => '/mnt/disk1/up', 'folder' => 'versions') + $daily; };
$webUp = $own('tank/web', 'ab00ab00');
$removed = function($id) use ($cfg) { $answer = zfsmScheduleRemove($id, $cfg); return array($answer['saved'], $answer['why'], $answer['said'], in_array($id, array_column(zfsmScheduleRead()['valid'], 'id'), true)); };
$fact = 'holds dated versions, which a mirror could remove';
$held = function($zdataset, $place, $by = 'Copy Every Dataset to a Folder') use ($fact) {
	return "$by can't copy $zdataset and below: /mnt/disk1/up/$place $fact. Press Leave Out in the Schedules of $zdataset, or move the dated versions elsewhere";
};
$moved = 'Saved: dated versions of each of 1 dataset(s) (tank/web and below) in /mnt/disk1/other/tank_web every day at 03:00; it keeps all versions';
$records(array($webUp));
same(array(true, $moved.'. '.$held('tank/web', 'tank_web')), $said($dated('tank/web', '/mnt/disk1/other', 0, 'ab00ab00')), 'Edit moves its own away from its versions');
same(array(null, '/mnt/disk1/other'), array($ownIn('tank/web', '/mnt/disk1/up'), $ownIn('tank/web', '/mnt/disk1/other')['dest']), 'moved all the same');
same(array('/mnt/disk1/up' => 'the folder of tank/web '.$fact), $skipped('tank/web'), 'and Schedules says why no run copies it there');
$records(array($webUp));
same(array(true, '', $held('tank/web', 'tank_web'), false), $removed('ab00ab00'), 'Remove of it');
same(array(true, '', '', '/mnt/disk1/up'), array_merge(array_values(array_intersect_key($out = zfsmScheduleFolderLeaveOut('tank/web', '/mnt/disk1/up', $cfg), array('saved' => 0, 'why' => 0, 'said' => 0))),
	array($above('tank/web')[0]['folder'])), 'Leave Out, as the note says');
same(array(true, '', $held('tank/web', 'tank_web'), false), $removed($above('tank/web')[0]['left_out']), 'and Put Back');
// An empty place holds no version; a version a run did not complete is one.
rmdir($up.'/tank_web/2024-01-01_0000');
$records(array($webUp));
same(array(array(true, $moved), array('/mnt/disk1/up' => '')), array($said($dated('tank/web', '/mnt/disk1/other', 0, 'ab00ab00')), $skipped('tank/web')), 'no versions there: nothing said');
$records(array($webUp));
same(array(true, '', '', false), $removed('ab00ab00'), 'nor by Remove');
mkdir($up.'/tank_web/2024-01-01_0000.part');
$records(array($webUp));
same(array(true, '', $held('tank/web', 'tank_web'), false), $removed('ab00ab00'), 'a version a run did not complete');
// Not where the one from above is no Mirror, leaves it out in Settings, is gone itself, or the copy stays in its folder; nor for another kind.
$quiet = array(true, '', '', false);
$records(array($webUp), array('web'));
same($quiet, $removed('ab00ab00'), 'left out in Settings');
$records(array($webUp), array(), 'versions');
same(array($quiet, array('/mnt/disk1/up' => '')), array($removed('ab00ab00'), $skipped('tank/web')), 'Dated versions from above');
file_put_contents(zfsmScheduleFile(), json_encode(array($webUp)));
same($quiet, $removed('ab00ab00'), 'nothing from above');
$records(array($webUp));
same(array(true, 'Saved: dated versions of each of 1 dataset(s) (tank/web and below) in /mnt/disk1/up/tank_web every day at 03:00; it keeps the newest 3 of its versions'),
	$said($dated('tank/web', '/mnt/disk1/up', 3, 'ab00ab00')), 'an edit that keeps its folder');
$records(array());
same(true, zfsmScheduleSnapshotSave('tank/web', 'days', '02:00', '0', 0, $cfg)['saved'], 'a snapshot schedule of it');
same($quiet, $removed(array_values(array_filter(zfsmScheduleRead()['valid'], 'zfsmScheduleSnapshotsOnly'))[0]['id']), 'and removed: no word of folders');
$records(array($webUp));
rename($up, $up.'.x');
same(array($quiet, array('/mnt/disk1/up' => 'the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/up')), array($removed('ab00ab00'), $skipped('tank/web')), 'the folder not there: only the dialog says so');
rename($up.'.x', $up);
// The place of one below it, or of one above whose Mirror it joins; several, each by name.
$appUp = $own('tank/app', 'ab11ab11');
mkdir($up.'/tank_app/kid/2024-01-01_0000');
$records(array($appUp));
same(array(true, '', $held('tank/app/kid', 'tank_app/kid'), false), $removed('ab11ab11'), 'one below holds them');
same(array(array('/mnt/disk1/up' => ''), array('/mnt/disk1/up' => 'the folder of tank/app/kid '.$fact)), array($skipped('tank/app'), $skipped('tank/app/kid')), 'said of that one alone');
$records(array($own('tank/app/kid/deep', 'ab22ab22', array('every' => 'none', 'folder' => 'none'))));
same(array(true, '', $held('tank/app/kid', 'tank_app/kid'), false), $removed('ab22ab22'), 'one above holds them');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('folder' => 'mirror') + $appUp, $own('tank/app/kid', 'ab33ab33'))));
same(array(true, '', $held('tank/app/kid', 'tank_app/kid', 'The folder copies of tank/app and below'), false), $removed('ab33ab33'), 'the Mirror of a dataset above it');
file_put_contents($root.'/proc/self/mounts', $mounts."tank/app/kid/deep /mnt/tank/app/kid/deep zfs rw 0 0\n");
same(array(array('/mnt/disk1/up' => ''), array('/mnt/disk1/up' => 'the folder of tank/app/kid '.$fact), array('/mnt/disk1/up' => 'the folder of tank/app/kid '.$fact)),
	array($skipped('tank/app', 'own'), $skipped('tank/app/kid'), $skipped('tank/app/kid/deep')), 'and Schedules of each, by the one that holds them');
// One between them that the run leaves out is not checked, so it holds back none below it.
$pool('props', array("tank/app/kid\treadonly\ton", "tank/app/kid/deep\treadonly\toff"));
same(array(array('/mnt/disk1/up' => 'tank/app/kid is Read Only'), array('/mnt/disk1/up' => '')), array($skipped('tank/app/kid'), $skipped('tank/app/kid/deep')), 'one between them left out');
$pool('props', array());
// So is one between them left to Sanoid, by its snapshots.
$pool('marks', array("tank/app/kid@autosnap_2026-11-17_00:00:01_hourly\t13\t30"));
same(array(array('/mnt/disk1/up' => 'tank/app/kid has Sanoid or Syncoid snapshots'), array('/mnt/disk1/up' => '')), array($skipped('tank/app/kid'), $skipped('tank/app/kid/deep')), 'one between them left to Sanoid');
$pool('marks', array());
// The Mirror's own dataset, whose Schedules has no Leave Out for it.
mkdir($up.'/tank_app/2024-01-01_0000');
file_put_contents(zfsmScheduleFile(), json_encode(array(array('folder' => 'mirror') + $appUp, $own('tank/app/kid', 'ab33ab33'))));
same(array(true, '', "The folder copies of tank/app and below can't copy tank/app and below: /mnt/disk1/up/tank_app $fact. Move the dated versions elsewhere", false), $removed('ab33ab33'),
	'the place of the Mirror\'s own dataset');
rmdir($up.'/tank_app/2024-01-01_0000');
rmdir($up.'/tank_app/kid/2024-01-01_0000');
foreach (array('kid/deep', 'one', 'two') as $place) mkdir($up.'/tank_app/'.$place.'/2024-01-01_0000', 0755, true);
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/app/kid/deep\tfilesystem", "tank/app/one\tfilesystem", "tank/app/two\tfilesystem", "tank/web\tfilesystem"));
file_put_contents($root.'/proc/self/mounts', $mounts."tank/app/kid/deep /mnt/tank/app/kid/deep zfs rw 0 0\ntank/app/one /mnt/tank/app/one zfs rw 0 0\ntank/app/two /mnt/tank/app/two zfs rw 0 0\n");
$records(array($appUp));
same(array(true, '', "Copy Every Dataset to a Folder can't copy tank/app/kid/deep and below: /mnt/disk1/up/tank_app/kid/deep $fact; tank/app/one and below: /mnt/disk1/up/tank_app/one $fact; "
	."tank/app/two and below: /mnt/disk1/up/tank_app/two $fact. Press Leave Out in the Schedules of each, or move the dated versions elsewhere", false), $removed('ab11ab11'), 'several');
$records(array($webUp));
same(array(true, '', $held('tank/web', 'tank_web'), false), $removed('ab00ab00'), 'and none of them for another dataset');
$records(array($own('tank/app', 'ab44ab44', array('every' => 'none', 'folder' => 'none')), $own('tank/app/one', 'ab55ab55')));
same($quiet, $removed('ab55ab55'), 'one above it left out');
file_put_contents($root.'/proc/self/mounts', $mounts);
// The datasets not read, or this one: that it was not checked, where a Mirror takes it; one gone: nothing.
foreach (array('1' => 'cannot iterate filesystems: Input/output error', 'tank/web' => "cannot open 'tank/web': Input/output error") as $fail => $error) {
	$records(array($webUp));
	putenv('ZFSM_TEST_COVER_FAIL='.$fail);
	same(array(true, '', 'Whether Copy Every Dataset to a Folder can copy it was not checked: tank/web could not be read: '.$error, false), $removed('ab00ab00'), 'not read: '.$fail);
	foreach (array(array(array('web'), 'mirror'), array(array(), 'versions')) as list($leave, $copy)) {
		$records(array($webUp), $leave, $copy);
		same($quiet, $removed('ab00ab00'), 'not read, and no Mirror takes it: '.$fail.', '.$copy);
	}
	putenv('ZFSM_TEST_COVER_FAIL');
}
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem"));
$records(array($webUp));
same($quiet, $removed('ab00ab00'), 'one gone from zfs');

// On a host: its folder is another than the one at that path here, whatever reads or compares it; two on one host meet as two here do. No host is asked.
$pool('datasets', array("tank\tfilesystem", "tank/app\tfilesystem", "tank/app/kid\tfilesystem", "tank/web\tfilesystem"));
$onBox = function($job) { return array('server' => 'box', 'on' => '/') + $job; };
$upHere = array('id' => 'ab66ab66', 'dataset' => 'tank/web', 'dest' => '/mnt/disk1/up') + $daily;
$inHere = array('id' => 'ab77ab77', 'dataset' => 'tank/app', 'dest' => '/mnt/disk1/up/tank_web/in') + $daily;
$also = 'the folder copies of tank/web and below (every day at 03:00) also copy into /mnt/disk1/up/tank_web';
$isIn = '/mnt/disk1/up/tank_web/in/tank_app is inside /mnt/disk1/up/tank_web, which the folder copies of tank/web and below (every day at 03:00) make match tank/web, so their runs would remove it; pick another Folder';
$isInBox = str_replace('/in/tank_app is', '/in/tank_app on server box is', $isIn);
$same = array('id' => 'ab88ab88') + $upHere;
same(array("$also; pick another Folder", "$also on server box; pick another Folder", '', '', ''), array(zfsmFolderMeet($same, array($upHere)), zfsmFolderMeet($onBox($same), array($onBox($upHere))),
	zfsmFolderMeet($onBox($same), array($upHere)), zfsmFolderMeet($same, array($onBox($upHere))), zfsmFolderMeet(array('server' => 'nas') + $onBox($same), array($onBox($upHere)))), 'two into one folder');
same(array($isIn, $isInBox, '', ''), array(zfsmFolderMeet($inHere, array($upHere)), zfsmFolderMeet($onBox($inHere), array($onBox($upHere))), zfsmFolderMeet($onBox($inHere), array($upHere)),
	zfsmFolderMeet($inHere, array($onBox($upHere)))), 'one inside another\'s');
same(array('/mnt/disk1/up/tank_web/in/tank_app on server box is inside /mnt/disk1/up/tank_web, which holds the dated versions of tank/web (every day at 03:00); pick another Folder',
	'the folder copies of tank/app and below (every day at 03:00) copy into /mnt/disk1/up/tank_web/in on server box, inside the folder of Copy Every Dataset to a Folder; pick another Folder'),
	array(zfsmFolderMeet($onBox($inHere), array(array('folder' => 'versions') + $onBox($upHere))), zfsmFolderMeet($onBox($inHere), array(array('dataset' => '') + $onBox($upHere)))), 'inside versions, and inside every dataset\'s');
// The dialog lists both, this server's first; a None leaves out of its own server's alone.
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
mkdir($work.'/ssh');
$hosts = function($hosts) use ($work) { file_put_contents($work.'/ssh/hosts.json', json_encode($hosts)); };
$box = array('name' => 'box', 'host' => '10.0.20.21', 'port' => 22, 'user' => 'backup', 'key' => 'ssh-ed25519 '.base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20".str_repeat('k', 32)));
$hosts(array($box));
$everyUp = array('dest' => '/mnt/disk1/up') + $every;
unset($everyUp['leave_out']);
$everyBox = $onBox(array('id' => 'e1e1e1e1') + $everyUp);
$noneBox = array('id' => 'ab99ab99', 'dataset' => 'tank/web', 'dest' => '/mnt/disk1/up', 'server' => 'box', 'every' => 'none', 'folder' => 'none') + $daily;
$put = function($jobs) { file_put_contents(zfsmScheduleFile(), json_encode($jobs)); };
$put(array($everyBox, $everyUp));
$copied = 'Copied into /mnt/disk1/up/tank_web%s every day at 03:00, by Copy Every Dataset to a Folder';
$lines = function($jobs) { return array_map(function($line) { return array($line['server'], $line['folder'], $line['left_out'], $line['text'], $line['skipped']); }, $jobs); };
same(array(array('', '/mnt/disk1/up', '', sprintf($copied, ''), 'the folder of tank/web '.$fact), array('box', '/mnt/disk1/up', '', sprintf($copied, ' on server box'), '')), $lines($above('tank/web')),
	'from above, here and there: only the one here is held by what is in its folder');
$put(array($everyBox, $everyUp, $noneBox));
same(array(array('', '/mnt/disk1/up', '', sprintf($copied, ''), 'the folder of tank/web '.$fact), array('box', '/mnt/disk1/up', 'ab99ab99', 'Left out of Copy Every Dataset to a Folder into /mnt/disk1/up on server box', '')),
	$lines($above('tank/web')), 'left out there alone');
$put(array($onBox($upHere), array('id' => 'ab88ab88', 'folder' => 'versions') + $upHere));
same(array(array('', 'ab88ab88', 'Its own: dated versions in /mnt/disk1/up/tank_web every day at 03:00; it keeps all versions'), array('box', 'ab66ab66', 'Its own: a mirror in /mnt/disk1/up/tank_web on server box every day at 03:00')),
	array_map(function($own) { return array($own['server'], $own['id'], $own['text']); }, $folders('tank/web')['own']), 'its own, here and there');
$hosts(array());
same(array('', 'no host here is named box'), array_column($folders('tank/web')['own'], 'skipped'), 'and why none runs to a host that is gone from Settings');
$hosts(array($box));
same(array('Folder copies', 'tank/web and below', '/mnt/disk1/up/tank_web on server box', 'every day at 03:00', array('Mirror')), zfsmScheduleCells($onBox($upHere)), 'Settings\' row');
same(array('No folder copies', 'tank/web and below', '/mnt/disk1/up on server box', '', array()), zfsmScheduleCells($noneBox), 'and a None\'s');
// Remove of one here or there: what is in the folder here holds back the Mirror here alone.
$put(array($everyBox, $everyUp, $onBox($webUp)));
same($quiet, $removed('ab00ab00'), 'removed there: nothing said of the folder here');
$put(array($everyBox, $webUp));
same($quiet, $removed('ab00ab00'), 'removed here, with the Mirror there');
// An edit, and Copy Every Dataset to a Folder with its Leave Outs, move from here to there at the same path.
$byId = function($jobs) { return array_map(function($job) { return array($job['server'], $job['dest']); }, $jobs); };
$list = function(...$jobs) { return array_column($jobs, null, 'id'); };
$hereNone = array('server' => '', 'id' => 'abaaabaa') + $noneBox;
same(array('ab66ab66' => array('box', '/mnt/disk1/up')), $byId(zfsmScheduleFolderEdit($list($upHere, $noneBox), $onBox($upHere), 'ab66ab66')), 'an edit moves it there, over its None there');
same(array('ab88ab88' => array('', '/mnt/disk1/up')), $byId(zfsmScheduleFolderEdit($list($same), $onBox($upHere), '')), 'a new one there leaves the one here');
same(array('e0e0e0e0' => array('box', '/mnt/disk1/up'), 'abaaabaa' => array('box', '/mnt/disk1/up'), 'ab77ab77' => array('', '/mnt/disk1/up/tank_web/in')),
	$byId(zfsmFolderEveryMove($list($everyUp, $hereNone, $inHere), $everyUp, $everyBox)), 'Copy Every Dataset to a Folder moves there with its Leave Outs');
same(array('e0e0e0e0' => array('box', '/mnt/disk1/up'), 'ab99ab99' => array('box', '/mnt/disk1/up')), $byId(zfsmFolderEveryMove($list($everyUp, $hereNone, $noneBox), $everyUp, $everyBox)), 'one with a None there keeps that one');
// A rename and a destroy: what is in the folder here says nothing of the one there.
$www = array('dataset' => 'tank/www');
$moves = function($job) use ($list, $www, $cfg) { return array_values(zfsmFolderMoved($list($job), $list($www + $job), 'tank/web', 'tank/www', $cfg)); };
$gone = array('dest' => '/srv/gone') + $onBox($upHere);
same(array(array('copies into /srv/gone/tank_www on server box from its next run; the copy of the old name on server box, if there is one, stays as it was until you remove it: /srv/gone/tank_web')), array($moves($gone)), 'a rename');
// kid's place there is in a Mirror's of the dataset above it, whose next run removes all of it but dated versions.
$kid = array('id' => 'ac00ac00', 'dataset' => 'tank/web/kid') + $gone;
$inMirror = function($kid) use ($list, $gone, $cfg) { return array_values(zfsmFolderMoved($list($gone, $kid), $list($gone, array('dataset' => 'tank/web/new') + $kid), 'tank/web/kid', 'tank/web/new', $cfg)); };
$into = 'copies into /srv/gone/tank_web/new on server box from its next run';
same(array(array($into), array($into.'; the dated versions of the old name on server box, if there are any, were kept for you to remove: /srv/gone/tank_web/kid')),
	array($inMirror($kid), $inMirror(array('folder' => 'versions') + $kid)), 'a rename inside a Mirror there');
$went = function($job) use ($list) { return array_values(zfsmFolderGone($list($job), array(), 'tank/web')); };
$kept = 'the dated versions of tank/web%s were kept for you to remove: /mnt/disk1/up/tank_web';
same(array(array(sprintf($kept, '')), array(sprintf($kept, ' on server box, if there are any,')), array()), array($went($webUp), $went($onBox($webUp)), $went($onBox($upHere))), 'a destroy: a Mirror there left none');

echo "schedule_folder_dialog_test passed\n";
