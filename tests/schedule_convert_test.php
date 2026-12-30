<?php
// Convert New Folders on a dataset's own schedule (include/ZFSMScheduleConvert.php), around the fake zfs's small pool (ZFSM_TEST_REPL_DIR): what a record and Save take, which
// folders it looks at, and what a run says and remembers of those it leaves alone. directory_real_fs_test.php converts one for real.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedules_stored.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-sched-convert-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
$app = $work.'/mnt/app';
foreach (array($work.'/pool', $work.'/bin', $work.'/docker', $work.'/docroot/plugins/dynamix/scripts', $root.'/boot/config/plugins/zfs.master', $root.'/usr/local/sbin', $root.'/var/log', $root.'/var/local/emhttp', $app) as $folder) mkdir($folder, 0755, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'NOTIFY_LOG' => 'notify.log', 'NOTIFY_DETAIL_LOG' => 'notify-detail.log', 'NOTIFY_MESSAGE_LOG' => 'notify-message.log', 'BIN_DIR' => 'bin', 'DOCKER' => 'docker') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
foreach (array('bin/zfs' => 'zfs', 'bin/zpool' => 'zpool', 'docker' => 'docker', 'virsh' => 'virsh') as $fixture => $name) {
	copy(__DIR__.'/fixtures/'.$fixture, $work.'/bin/'.$name);
	chmod($work.'/bin/'.$name, 0755);
}
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
$GLOBALS['zfsm_root'] = $root;
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
file_put_contents($root.'/var/local/emhttp/var.ini', "fsState=\"Started\"\n");
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/app\tfilesystem\ntank/app/db\tfilesystem\n");
file_put_contents($work.'/pool/props', "tank\tmountpoint\t$work/mnt\ntank/app\tmountpoint\t$app\ntank/app\tmounted\tyes\ntank/app/db\tmountpoint\t$app/db\ntank/app/db\tmounted\tno\n");
$bclone = $work.'/bclone';
file_put_contents($bclone, "1\n");
$GLOBALS['zfsm_bclone_param'] = $bclone;

$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$armed = $cfg + array('destructive_mode' => 1);
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$job = array('id' => '0a1b2c3d', 'dataset' => 'tank/app', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);

// The record: only a dataset's own schedule of snapshots or of copies under a dataset that repeats has the tick, with the Unraid its review named or none.
$record = array('convert' => '7.0') + $job;
$records = array($record, array('convert' => '') + $job, array('dest' => 'backup/') + $record, array('dest' => 'backup/', 'server' => 'box') + $record,
	array('dataset' => '') + $record, array('every' => 'none', 'minute' => 0) + $record, array('dest' => 'backup/', 'dataset' => '') + $record, array('dest' => 'backup/app') + $record,
	array('dest' => '/mnt/disk1/backup', 'folder' => 'mirror') + $record, array('convert' => true) + $job, array('convert' => null) + $job, array('convert' => '7.0"') + $job, array('convert' => "7.0\n") + $job);
same(array_merge(array_fill(0, 4, true), array_fill(0, 9, false)), array_map('zfsmScheduleValid', $records), 'which records may have it');
$outs = array(array('downloads', 'backup_*', 'Movies (4K)', '.dot', "d\u{e9}j\u{e0}"), array('*'), array('a*b'), array("a\n"), array(), 'downloads', array('a' => 'downloads'), array('a/b'), array(1), array_fill(0, 101, 'x'));
same(array_merge(array(true), array_fill(0, 10, false)), array_merge(array_map(function($out) use ($record) { return zfsmScheduleValid(array('convert_out' => $out) + $record); }, $outs), array(zfsmScheduleValid(array('convert_out' => array('downloads')) + $job))), 'and its Leave Out Folders, a list of names beside it');
same(array(true, false, false, false, false), array_map('zfsmScheduleValid', array(array('convert_vms' => true) + $record, array('convert_vms' => false) + $record, array('convert_vms' => '1') + $record, array('convert_vms' => null) + $record, array('convert_vms' => true) + $job)), 'and its Shut Down VMs, true or not there');

// Save: a new tick only in Destructive Mode, with the Unraid its review named, on both parts; one saved before stays as it was agreed to, without that mode.
$part = function($every, $posted = array()) { return $posted + array('every' => $every, 'time' => '', 'days' => '', 'keep' => 0); };
$copies = function($every) { return array('every' => $every, 'time' => '', 'days' => '', 'keep' => 0, 'copy_keeps' => null, 'under' => 'backup', 'server' => ''); };
$save = function($snapshots, $cfg, $copy = 'default') use ($copies) { return zfsmScheduleDialogSave('tank/app', $snapshots, $copies($copy), $cfg)['why']; };
$held = function() use ($cfg) { return array(array_column(zfsmTestStored() ?? array(), 'convert'), zfsmScheduleDialogPreview('tank/app', $cfg)['convert']); };
$ticked = array('convert' => true, 'turns_on' => '7.0', 'reviewed' => true);
same(array('Nothing was saved: Convert New Folders: Destructive Mode is disabled in ZFS Master NG settings', array(array(), false)), array($save($part('hourly', $ticked), $cfg), $held()), 'a new tick needs Destructive Mode');
same(array('', array(array('7.0'), true)), array($save($part('hourly', $ticked), $armed), $held()), 'in it, it is saved');
same(array('', array(array('7.0'), true)), array($save($part('hourly', array('convert' => true, 'turns_on' => '7.3')), $cfg), $held()), 'one saved before stays as it was agreed to');
same(array('Nothing was saved: Convert New Folders has no such choice now; reload the page', array(array('7.0'), true)), array($save($part('hourly', array('convert' => 'Convert New Folders has no such choice now; reload the page')), $cfg), $held()), 'what is no tick saves nothing');
same(array('', array(array(), false)), array($save($part('hourly', array('convert' => false)), $cfg), $held()), 'unticked, it goes');
$save($part('hourly', $ticked), $armed);
same(array('', array(array(), false)), array($save($part('none', $ticked), $armed), $held()), 'None has none');
file_put_contents($work.'/pool/datasets', "backup\tfilesystem\n", FILE_APPEND);
same(array('', array(array('7.0', '7.0'), true)), array($save($part('hourly', $ticked), $armed, 'hourly'), $held()), 'both parts have it');
same(true, zfsmScheduleAsSaved($job, array(array('convert_out' => array('x')) + $record)), 'and adding it does not have a part checked again');
$out = function() use ($cfg) { return array(array_column(zfsmTestStored(), 'convert_out'), zfsmScheduleDialogPreview('tank/app', $cfg)['convert_out']); };
same(array('', array(array(array('a', 'b*'), array('a', 'b*')), 'a, b*'), array(array('7.0', '7.0'), true)), array($save($part('hourly', array('convert_out' => array('a', 'b*')) + $ticked), $cfg, 'hourly'), $out(), $held()), 'Leave Out Folders goes on both, and needs no Destructive Mode when the tick was saved');
same(array('Nothing was saved: under Leave Out Folders, a/b is not the name of a folder; give names such as downloads or backup_*, split by commas', array(array(array('a', 'b*'), array('a', 'b*')), 'a, b*')), array($save($part('hourly', array('convert_out' => array('a/b')) + $ticked), $cfg, 'hourly'), $out()), 'a wrong name saves nothing');
same(array('Nothing was saved: under Leave Out Folders, give 100 names at most'), array($save($part('hourly', array('convert_out' => array_map('strval', range(0, 100))) + $ticked), $cfg, 'hourly')), 'nor do too many');
same(array('Nothing was saved: Convert New Folders: Destructive Mode is disabled in ZFS Master NG settings', array(array(array('a', 'b*'), array('a', 'b*')), 'a, b*')), array($save($part('hourly', array('convert_out' => array('b*')) + $ticked), $cfg, 'hourly'), $out()), 'a name taken out needs that mode, as its folder is converted then');
same(array('', array(array(array('b*', 'c'), array('b*', 'c')), 'b*, c'), array(array('7.1', '7.1'), true)), array($save($part('hourly', array('convert_out' => array('b*', 'c'), 'turns_on' => '7.1') + $ticked), $armed, 'hourly'), $out(), $held()), 'in it, it is saved, with the Unraid its review named');
same(array('', array(array(), '')), array($save($part('hourly', $ticked), $armed, 'hourly'), $out()), 'and so are all of them');
// Shut Down VMs: turning it on is reviewed, and needs Destructive Mode; saved before, or turned off, it needs neither.
$vms = function() use ($cfg) { return array(array_column(zfsmTestStored(), 'convert_vms'), zfsmScheduleDialogPreview('tank/app', $cfg)['convert_vms']); };
$shuts = array('convert_vms' => true) + $ticked;
$unseen = array('reviewed' => false) + $shuts;
$refused = 'Nothing was saved: Convert New Folders or this plugin changed since this page loaded, and Save has to show what it does first; reload the page and save again';
$disarmed = 'Nothing was saved: Convert New Folders: Destructive Mode is disabled in ZFS Master NG settings';
same(array($disarmed, $refused, array(array(), false)), array($save($part('hourly', $shuts), $cfg, 'hourly'), $save($part('hourly', $unseen), $armed, 'hourly'), $vms()), 'turning it on beside a tick saved before');
same(array('', array(array(true, true), true)), array($save($part('hourly', $shuts), $armed, 'hourly'), $vms()), 'with both, it is on both parts');
same(array('', array(array(true, true), true)), array($save($part('hourly', $unseen), $cfg, 'hourly'), $vms()), 'saved before, it stays');
same(array('', array(array('a'), array('a'))), array($save($part('hourly', array('convert_out' => array('a')) + $unseen), $cfg, 'hourly'), $out()[0]), 'also with a name left out');
same(array($refused, ''), array($save($part('hourly', $unseen), $armed, 'hourly'), $save($part('hourly', $shuts), $armed, 'hourly')), 'one taken out is reviewed again');
same(array('Nothing was saved: a', 'Nothing was saved: b', array(array(true, true), true)), array($save($part('hourly', array('convert_vms' => 'a') + $ticked), $armed, 'hourly'), $save($part('hourly', array('reviewed' => 'b') + $shuts), $armed, 'hourly'), $vms()), 'what is no tick saves nothing');
same(array('', array(array(), false)), array($save($part('hourly', array('convert_vms' => false) + $unseen), $cfg, 'hourly'), $vms()), 'and turned off, it goes');
$save($part('none', $ticked), $armed, 'none');
same(array($refused, $refused, array(array(), false)), array($save($part('hourly', $unseen), $armed, 'hourly'), $save($part('hourly', array('reviewed' => false) + $ticked), $armed, 'hourly'), $vms()), 'nor is a new tick on Convert New Folders saved unseen, with it or without');
same(array('', array(array(true, true), true)), array($save($part('hourly', $shuts), $armed, 'hourly'), $vms()), 'both can be saved at once');
$save($part('hourly', $ticked), $armed, 'hourly');

// Its row in Settings.
$rows = function($record) use ($cfg) { return preg_match_all('~<div class="zfsm-sched-note">(Converts[^<]*|Leaves[^<]*)</div>~', zfsmScheduleRowHtml($record, array(), $cfg, time()), $lines) ? $lines[1] : array(); };
same(array(array(), array('Converts new folders'), array('Converts new folders', 'Leaves out folders a, b*')), array($rows($job), $rows($record), $rows(array('convert_out' => array('a', 'b*')) + $record)), 'its row says so');
same(array('Converts new folders, shutting down VMs'), $rows(array('convert_vms' => true) + $record), 'and that VMs are shut down');
same(array('Converts new folders', 'Leaves out folders &lt;b&gt;'), $rows(array('convert_out' => array('<b>')) + $record), 'with each name escaped');

// The next folder of a turn: one that needs what is stopped already, else the first.
$next = function($needs, $held) { return zfsmConvertNext((object)array('needs' => $needs, 'held' => array_fill_keys($held, array()))); };
$needs = array('/a' => array('x'), '/b' => array(), '/c' => array('y'), '/z' => array('x', 'y'));
same(array('/a', '/c', '/a', '/b', null), array($next($needs, array()), $next($needs, array('y')), $next($needs, array('w', 'x')), $next(array_slice($needs, 1), array('w')), $next(array(), array('x'))), 'the next folder');

// The folders: only plain ones directly in the dataset, none that is or was a dataset's place, and none a convert made.
foreach (array('films', 'music', 'db', '.Trash', 'old_zfsm_tmp_20261230010203', 'old_zfsm_new_20261230010203', 'mine_zfsm_tmp_1') as $name) mkdir($app.'/'.$name);
mkdir($app.'/films/below');
touch($app.'/file');
symlink($app.'/films', $app.'/link');
same(array($app.'/films', $app.'/mine_zfsm_tmp_1', $app.'/music'), zfsmScheduleConvertFolders('tank/app', array()), 'the folders');
same(array($app.'/films'), zfsmScheduleConvertFolders('tank/app', array('musi*', 'mine_zfsm_tmp_1', 'film', 'Films')), 'but those Leave Out Folders names');
file_put_contents($work.'/pool/props', "tank/app\tmounted\tno\n", FILE_APPEND);
same(array(null, null), array(zfsmScheduleConvertFolders('tank/app', array()), zfsmScheduleConvertFolders('tank/gone', array())), 'not known of a dataset that is not mounted, or gone');
$unread = 'Its folders could not be read, so what the next run converts is not known. Check that it is mounted, then try again';
same(array('succeeded' => array(), 'failed' => array('tank/app' => $unread)), zfsmScheduleConvertReview('tank/app', array(), false), 'so there is no review either');
file_put_contents($work.'/pool/props', "tank/app\tmounted\tyes\n", FILE_APPEND);
rmdir($app.'/mine_zfsm_tmp_1');

// The review: one a program uses is left alone, and why in short.
$sleep = proc_open(array('sleep', '300'), array(), $pipes, $app.'/music');
$pid = proc_get_status($sleep)['pid'];
for ($i = 0; $i < 100 && trim((string)@file_get_contents('/proc/'.$pid.'/comm')) !== 'sleep'; $i++) usleep(20000);
$in_use = 'In use: process sleep (pid '.$pid.') is using '.$app.'/music';
$review = zfsmScheduleConvertReview('tank/app', array(), false);
same(array(array('films'), array(), array('music' => $in_use)), array($review['folders'], $review['stop'], (array)$review['left']), 'the review');
same(array('succeeded' => array(), 'failed' => array('request' => 'Invalid dataset name')), zfsmScheduleConvertReview('tank/app@x', array(), false), 'of no dataset');
$review = zfsmScheduleConvertReview('tank/app', array('music'), false);
same(array(array('films'), array()), array($review['folders'], (array)$review['left']), 'one left out is not in it');
$bad = 'Under Leave Out Folders, a/b is not the name of a folder; give names such as downloads or backup_*, split by commas';
same(array('succeeded' => array(), 'failed' => array('tank/app' => $bad)), zfsmScheduleConvertReview('tank/app', array('a/b'), false), 'nor is there one of a wrong name');

// A run: told once for a folder left alone, on its own, so the snapshots' run stays one without a problem; again by Run Now, and once it is another.
$at = 1800000000;
$run = function($record, $hand = false) use ($cfg, $work, $read, &$at) {
	$at += 3600;
	foreach (array('notify.log', 'notify-detail.log', 'notify-message.log') as $name) @unlink($work.'/'.$name);
	@unlink(zfsmLogFile());
	file_put_contents(zfsmScheduleFile(), json_encode(array($record)));
	$code = $hand ? zfsmScheduleRunByHand($record['id'], $cfg, $at) : zfsmScheduleRun($record['id'], $cfg, $at, 0);
	$log = preg_filter('/^.*? Schedule '.$record['id'].': /', '', file(zfsmLogFile(), FILE_IGNORE_NEW_LINES));
	return array($code, array_values(preg_grep('/Directory Convert/', $log)), array_values(preg_grep('/converted/', $read('notify-detail.log'))), count(preg_grep('/^Scheduled snapshots of 2 of 2 /', $log)));
};
exec('rm -r '.escapeshellarg($app.'/films'));
$first = $run($record);
$long = 'ZFS Directory Convert: '.$app.'/music failed: '.ZFSM_CONVERT_IN_USE.'process sleep (pid '.$pid.') is using '.$app.'/music';
$told = 'warning: No new folder of tank/app was converted to a dataset. Not converted: music.';
same(array(0, array($long), array($told), 1), $first, 'one in use is logged and told, and the snapshots taken');
same(array(true, array('- '.$app.'/music: '.$in_use)), array(!is_file(zfsmScheduleStateFile($job['id'])), explode('\n', implode('\n', $read('notify-message.log')))), 'why in the notification, and no problem of the schedule');
same(array(0, array(), array(), 1), $run($record), 'not again');
same(array(0, array(), array(), 1), $run(array('convert_out' => array('mu*')) + $record, true), 'nor when it is left out, by Run Now either');
same(array(0, array($long), array($told), 1), $run($record, true), 'but by Run Now');
same(array(array(), array()), array_slice($run(array('id' => '1a1b2c3d', 'dest' => 'backup/') + $record), 1, 2), 'nor by a run of its copies');
zfsmScheduleConvertForget('tank/app');
same(array(array($long), array($told)), array_slice($run(array('dest' => 'backup/') + $record), 1, 2), 'which looks too');
mkdir($app.'/films');
$second = $run($record);
same(array(1, 'warning: No new folder of tank/app was converted to a dataset. Not converted: films and 1 more.'), array(count($second[1]), $second[2][0] ?? ''), 'and as another joins it, only which is logged');
same(array(0, array(), array(), 1), $run($job), 'nothing without the tick');
proc_terminate($sleep);
proc_close($sleep);

// The memory: gone with its folder, and one whose containers were stopped for nothing is not tried again.
exec('rm -r '.escapeshellarg($app.'/music'));
$run($record);
$file = zfsmScheduleConvertFile('tank/app');
same(array(md5($app.'/films') => false), json_decode(file_get_contents($file), true), 'only what is there');
file_put_contents($file, json_encode(array(md5($app.'/films') => true)));
same(array(array(), array(), false, array()), zfsmScheduleConvertEach($record), 'not tried again');
$save($part('hourly', $ticked), $armed);
same(true, is_file($file), 'nor after a Save that keeps the tick');
$look = function() use ($record) {
	@unlink(zfsmLogFile());
	zfsmScheduleConvertRun($record, function() { exit(1); });
	return array_values(preg_grep('/ Schedule /', @file(zfsmLogFile(), FILE_IGNORE_NEW_LINES) ?: array()));
};
file_put_contents($work.'/pool/props', "tank/app\tmounted\tno\n", FILE_APPEND);
$lines = $look();
file_put_contents($work.'/pool/props', "tank/app\tmounted\tyes\n", FILE_APPEND);
same(array(1, 1, array(md5($app.'/films') => true)), array(count($lines), substr_count(implode('', $lines), 'the folders in tank/app could not be read, so the next run looks again'), json_decode((string)@file_get_contents($file), true)), 'nor after a run that could not read the folders');
// Forgotten while a run converts another folder, as Run Now and a new tick do: that run does not bring it back.
mkdir($app.'/other');
rename($work.'/bin/zfs', $work.'/bin/zfs.real');
file_put_contents($work.'/bin/zfs', "#!/bin/sh\n[ -f '$work/mid' ] && rm -f '$file' '$work/mid'\nexec '$work/bin/zfs.real' \"\$@\"\n");
chmod($work.'/bin/zfs', 0755);
touch($work.'/mid');
zfsmScheduleConvertEach($record);
same(array(false, array(md5($app.'/other') => false)), array(is_file($work.'/mid'), json_decode((string)@file_get_contents($file), true)), 'one forgotten during a run stays so');
rename($work.'/bin/zfs.real', $work.'/bin/zfs');
rmdir($app.'/other');
$says = function($out) use ($part, $copies, $ticked, $armed) { return zfsmScheduleDialogSave('tank/app', $part('hourly', array('convert_out' => $out) + $ticked), $copies('default'), $armed)['said']; };
$nothing = 'Leave Out Folders: nothing in tank/app matches ';
same(array(1, true), array(substr_count($says(array('films', 'Films', 'db', 'backup_*')), '. '.$nothing.'Films, backup_* now'), is_file($file)), 'or adds a name; one that matches nothing is told');
same(array(false, false), array(strpos($says(array('film*')), $nothing), is_file($file)), 'but after one that takes a name out, as its review has every folder');
file_put_contents($file, json_encode(array(md5($app.'/films') => true)));
$save($part('hourly', $ticked), $armed);
foreach (array('taken off' => function() use ($save, $part, $cfg) { return $save($part('hourly', array('convert' => false)), $cfg); }, 'removed in Settings' => function() use ($cfg) { return zfsmScheduleRemove(array_key_first(zfsmScheduleRead()['valid']), $cfg)['why']; }) as $how => $goes) {
	file_put_contents($file, json_encode(array(md5($app.'/films') => true)));
	same(array('', '', array($app.'/films')), array($goes(), $save($part('hourly', $ticked), $armed), array_keys(zfsmScheduleConvertEach($record)[1])), 'a new tick does try it, the one before '.$how);
}
mkdir($app.'/caf'.chr(233));
same(array(true, false), array(zfsmScheduleConvertEach($record)[2], zfsmScheduleConvertEach($record)[2]), 'told once, whatever its name holds');

// The dataset's other schedule waits for its convert; another dataset's does not.
$lock = zfsmScheduleConvertLock('tank/app');
$waits = proc_open(array(PHP_BINARY, '-n', '-r', 'require $argv[1]; $lock = zfsmScheduleConvertLock($argv[2]); echo "got\n";', __DIR__.'/../zfs.master/backend/ZFSMOperations.php', 'tank/app'), array(1 => array('pipe', 'w')), $pipes);
$got = function($seconds) use (&$pipes) { $read = array($pipes[1]); $none = null; return stream_select($read, $none, $none, $seconds) === 1 && fgets($pipes[1]) === "got\n"; };
// An array stop ends a wait, so one that waits here fails and does not hang.
$GLOBALS['zfsm_stopping'] = true;
$other = zfsmScheduleConvertLock('tank/other');
unset($GLOBALS['zfsm_stopping']);
same(array(true, false), array(is_resource($other), $got(1)), 'it waits');
zfsmJobUnlock($other);
zfsmJobUnlock($lock);
same(true, $got(5), 'and goes on after');
proc_close($waits);
// One that waited names its snapshots by its own start, whose time Save found clear of the other's.
$holds = proc_open(array(PHP_BINARY, '-n', '-r', 'require $argv[1]; $lock = zfsmScheduleConvertLock($argv[2]); echo "got\n"; sleep(2);', __DIR__.'/../zfs.master/backend/ZFSMOperations.php', 'tank/app'), array(1 => array('pipe', 'w')), $pipes);
same(true, $got(5), 'the other converts');
$began = microtime(true);
same(1, $run($record)[3], 'its snapshots are taken');
$named = array_values(array_unique(preg_filter('/^tank\/app(?:\/db)?@(\S+)\t.*$/', '$1', array_slice($read('pool/marks'), -2))));
same(array(true, array('auto-'.gmdate('YmdHis', $at))), array(microtime(true) - $began > 1, $named), 'after the wait, by the time it started');
proc_close($holds);

// The notification: folders by name, containers apart from them, one with a folder's name too.
$old = 'a_zfsm_tmp_20261230010203';
same(array('New folders of tank/app converted to datasets: a, b, c, and 1 more. Not converted: x. Old folder not removed: '.$old.'. Not started again: container x', array('/mnt/tank/app/x: why', '/mnt/tank/app/'.$old.': in part', 'container x: gone')),
	array_slice(zfsmScheduleConvertNotice('tank/app', array('a', 'b', 'c', 'd'), array('/mnt/tank/app/x' => 'why', '/mnt/tank/app/'.$old => 'in part', 'container x' => 'gone')), 0, 2), 'the notification');
same('New folders of tank/app converted to datasets: a. VMs forced off, as they did not shut down in time: Debian, Windows 11', zfsmScheduleConvertNotice('tank/app', array('a'), array(), array('Debian', 'Windows 11'))[0], 'which names each VM forced off');
$film = 'A Film With A Long Name (2001) {imdb-tt0000001} [Remux-2160p][DV HDR10Plus][TrueHD Atmos 7.1][HEVC] and what its owner added to that';
$long = zfsmScheduleConvertNotice('tank/app', array($film, $film, $film, $film), array('/mnt/tank/app/'.$film => 'why'), array('Debian', 'Windows 11'));
same(array(true, 'VMs forced off, as they did not shut down in time: Debian, Windows 11'), array(strlen($long[0]) > 500, $long[1][0]), 'and in the lines, where the names of folders cut the text short');

// Containers a convert that was killed left stopped start as the next run of any schedule begins, but one that runs by now; not while a convert goes on, nor before Docker does.
$id = function($letter) { return str_repeat($letter, 64); };
$there = array('level' => 0, 'place' => PHP_INT_MAX, 'wait' => 0, 'on' => '', 'keeps' => true, 'since' => '2026-12-01T00:00:00Z');
$kept = zfsmStopsKept($app.'/films');
$leave = function() use ($work, $id, $kept, $there, $app) {
	exec('rm -rf '.escapeshellarg($work.'/docker').'/*');
	foreach (array('a' => 'db', 'b' => 'web') as $letter => $name) file_put_contents($work.'/docker/'.$id($letter), 'false false bridge 2026-12-01T00:00:00Z '.$name."\n");
	touch($work.'/docker/'.$id('b').'.up');
	file_put_contents($kept, zfsmJson(array($app.'/films', $app.'/films_zfsm_tmp_20261230010203', 'tank/app/films', array($id('a') => array('name' => 'db') + $there, $id('b') => array('name' => 'web') + $there), 'the convert', array())));
};
$log = function() use ($work, $read) { return $read('docker/log'); };
$leave();
touch($work.'/docker/down');
$run($job);
same(array(array(), true), array($log(), is_file($kept)), 'not before Docker answers');
$lock = zfsmJobLock(zfsmStopsLockFile(), true, LOCK_SH);
unlink($work.'/docker/down');
$run($job);
same(array(array(), true), array($log(), is_file($kept)), 'nor while any convert goes on');
zfsmJobUnlock($lock);
$ran = $run($job);
same(array(array('start db'), false, array('ZFS Directory Convert: Containers running again: db'), array('normal: The convert of '.$app.'/films was cut short with containers or VMs stopped.')),
	array($log(), is_file($kept), $ran[1], array_values(preg_grep('/cut short/', $read('notify-detail.log')))), 'else the one that is stopped starts, and it is said');
// And VMs, once libvirt answers, which one with none does not wait for.
$uuid = function($letter) { return preg_replace('/^(.{8})(.{4})(.{4})(.{4})/', '$1-$2-$3-$4-', str_repeat($letter, 32)); };
$its = array($uuid('c') => array('name' => 'Windows 11', 'vm' => true), $uuid('d') => array('name' => 'Debian', 'vm' => true));
mkdir($work.'/vms');
putenv('ZFSM_TEST_VIRSH='.$work.'/vms');
file_put_contents($work.'/vms/'.$uuid('c'), "yes off Windows 11\n");
file_put_contents($work.'/vms/'.$uuid('d'), "yes running Debian\n");
touch($work.'/vms/down');
$leave();
$run($job);
same(array(array('start db'), false), array($log(), is_file($kept)), 'one that stopped no VM');
exec('rm -rf '.escapeshellarg($work.'/docker').'/*');
file_put_contents($kept, zfsmJson(array($app.'/films', $app.'/films_zfsm_tmp_20261230010203', 'tank/app/films', $its, 'the convert', array())));
$run($job);
same(array(array(), true), array($log(), is_file($kept)), 'VMs, not before libvirt answers');
unlink($work.'/vms/down');
touch($work.'/docker/down');
$ran = $run($job);
same(array(array('start Windows 11'), false, array('ZFS Directory Convert: VMs running again: Windows 11')), array($log(), is_file($kept), $ran[1]), 'then the one that is off starts, without Docker');
$leave();
file_put_contents($kept, zfsmJson(array($app.'/films', $app.'/films_zfsm_tmp_20261230010203', 'tank/app/films', json_decode(file_get_contents($kept), true)[3] + $its)));
touch($work.'/docker/down');
$run($job);
same(array(array(), true), array($log(), is_file($kept)), 'and neither before both answer');
unlink($work.'/docker/down');
$leave();
file_put_contents($work.'/docker/'.$id('a').'.start', "address already in use\n");
$ran = $run($job);
same(array(false, array('warning: The convert of '.$app.'/films was cut short with containers or VMs stopped. Not started again: container db.')), array(is_file($kept), array_values(preg_grep('/cut short/', $read('notify-detail.log')))), 'or why it does not');

echo "schedule convert tests passed\n";
