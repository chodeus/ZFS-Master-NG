<?php
// Folder copies (include/ZFSMFolder.php): the record, and its place among the schedules through the real store.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
zfsmTestScratch('/tmp');
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-folder-'.getmypid().'-'.bin2hex(random_bytes(4));
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
$GLOBALS['zfsm_root'] = $work.'/root';
mkdir($work.'/root/boot/config/plugins/zfs.master', 0700, true);

$cfg = array('snap_prefix' => '', 'snap_pattern' => 'YmdHi', 'snap_utc' => 1);
$job = array('id' => '0f0f0f0f', 'dataset' => 'tank/app', 'dest' => '/mnt/disk1/backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0,
	'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror');

// The record: a dataset's own mirror into a folder under /mnt that repeats, nothing else a copy's schedule has.
$records = array($job, array('folder' => 'versions') + $job, array('dest' => '/boot/backup') + $job, array('dest' => '/mnt/disk1/backup/') + $job, array('dest' => '/mnt/disk1/../x') + $job,
	array('dest' => 'mnt/disk1') + $job, array('server' => 'nas') + $job, array('keep' => 3) + $job, array('copy_keeps' => 2) + $job, array('every' => 'none') + $job,
	array('dataset' => '') + $job, array('note' => 'n') + $job, array('remake' => true) + $job, array('dest' => "/mnt/disk1/a\nb") + $job);
same(array(true, false, false, false, false, false, false, false, false, false, false, false, false, false), array_map('zfsmScheduleValid', $records), 'which records are folder copies');
same(false, zfsmScheduleCopyValid($job), 'an older version reads it as a copy to a dataset that can\'t be, and runs none');
same(array('zfsmScheduleFolders', true), array(zfsmScheduleKindOf($job), zfsmScheduleCovers($job)), 'its kind covers the datasets below it');
// Its snapshot has a name of its own: no Snapshots Pattern clash with any schedule, nor a snapshot taken by hand.
$snapshots = array('id' => 'aaaa0000', 'dataset' => 'tank', 'dest' => '', 'folder' => null) + $job;
unset($snapshots['folder']);
same(array(false, false, '', array()), array(zfsmScheduleShare($job, $snapshots, array()), zfsmScheduleShare($snapshots, $job, array()), zfsmScheduleClash($job, array($snapshots), $cfg, time(), true),
	array_keys(zfsmScheduleTaking(array($job['id'] => $job), 'tank/app', true, 'x'))), 'it shares no snapshot name');
same('<tbody><tr><td><span class="zfsm-sched-what">Folder copies</span></td><td>tank/<wbr>app and below</td><td>/<wbr>mnt/<wbr>disk1/<wbr>backup/<wbr>tank_app</td>'
	.'<td>every hour at :00</td><td><div>Mirror</div></td><td class="zfsm-sched-buttons"><input type="button" value="Run Now" data-id="0f0f0f0f" data-dataset="tank/app and below" '
	.'data-what="The folder copies of tank/app and below, every hour at :00" onclick="zfsmScheduleRunDialog(this)"> <input type="button" value="Remove" onclick="zfsmScheduleRemove(\'0f0f0f0f\')"></td></tr></tbody>',
	zfsmScheduleRowHtml($job, array($job), $cfg), 'its row in Settings, with no Change Keep');
// Folder copies of two datasets share a folder, each in its own; a copy's schedule beside them meets neither.
$other = array('id' => '0e0e0e0e', 'dataset' => 'tank/web') + $job;
$under = array('id' => '0d0d0d0d', 'dataset' => 'tank', 'dest' => 'backup/', 'folder' => null) + $job;
unset($under['folder']);
same(array('', ''), array(zfsmScheduleSame(array($job), $other), zfsmScheduleSame(array($job, $other), $under)), 'Save finds no clash of names');

// Run Now and a script skip the Snapshots Pattern checks for it, and still refuse while a run of it is going.
file_put_contents(zfsmScheduleFile(), json_encode(array($job)));
$held = zfsmJobLock(zfsmScheduleLockFile($job['id']));
same('a run of this schedule is still going', zfsmScheduleStartNow($job['id'], $cfg, time(), 'now'), 'Run Now with no seconds in Snapshots Pattern');
zfsmJobUnlock($held);
same('', zfsmScheduleClash(array('every' => 'called') + $job, array(), $cfg, time(), true), 'a script starts it with no seconds in Snapshots Pattern');

echo "folder_copy_test passed\n";
