<?php
// Copies under a dataset (include/ZFSMScheduleCopies.php), Settings' Replicate Every Dataset, through the real store, runs, holders and
// Keep, with the fake zfs's small pool (ZFSM_TEST_REPL_DIR) and Unraid's crontab rebuild faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

// Unraid's nchan publish, which a run calls as it sends: 'zfsm_publish' 'throw' throws once, a number sleeps that long once.
function publish($channel, $message) {
	$then = $GLOBALS['zfsm_publish'] ?? null;
	$GLOBALS['zfsm_publish'] = null;
	if ($then === 'throw') throw new RuntimeException('nchan is down');
	if (is_int($then)) sleep($then);
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-copysched-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
putenv('ZFSM_TEST_NOTIFY_MESSAGE_LOG='.$work.'/notify-message.log');
putenv('ZFSM_TEST_NOTIFY_LINK_LOG='.$work.'/notify-link.log');
// The View link of the last notification sent (fixtures/unraid/notify): its importance and link, '-' for none.
$linked = function() use ($work) { $lines = @file($work.'/notify-link.log', FILE_IGNORE_NEW_LINES) ?: array(); return (string)end($lines); };
$wiki = 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#';
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
mkdir($root.'/boot/config/plugins/zfs.master', 0700, true);
mkdir($root.'/usr/local/sbin', 0700, true);
mkdir($root.'/var/log', 0700, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#/bin/bash\necho ran >> ".escapeshellarg($work.'/cron.log')."\n[ ! -e ".escapeshellarg($work.'/cron-fail')." ] || { echo 'crontab: cannot write' >&2; exit 1; }\n");

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
// What the notifications said: their short texts, and the lines of their messages, their breaks typed \n.
$notices = function() use ($read) { return array($read('notify-detail.log'), $read('notify-message.log') ? explode('\n', implode('\n', $read('notify-message.log'))) : array()); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'notify-message.log', 'calls.log', 'cron.log') as $name) @unlink($work.'/'.$name); };
require_once __DIR__.'/fixtures/schedules_stored.php';
require_once __DIR__.'/fixtures/schedule_rows.php';
$stored = 'zfsmTestStored';
$datasets = function() use ($read) { return array_map(function($line) { return explode("\t", $line)[0]; }, $read('pool/datasets')); };
$snaps = function($dataset) { return array_column(zfsmKeepSnapshots($dataset) ?? array(), 'tag', 'name'); };
$logged = function($pattern) { return preg_match($pattern.'m', (string)@file_get_contents(zfsmLogFile())); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$name = function($now) use ($cfg) { return zfsmNewSnapshotName($cfg, $now); };
$tag = zfsmKeepTag('', 'backup/');
// Three pools. Left out: each pool's own dataset, the pool the copies go into, a Docker layer (legacy) and a dataset Sanoid snapshots,
// whose child is copied.
$fresh = function() use ($pool) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/docker\tfilesystem", "tank/docker/0a1b\tfilesystem", "tank/san\tfilesystem",
		"tank/san/kid\tfilesystem", "tank/vm\tvolume", "usb\tfilesystem", "usb/pics\tfilesystem", "usb/pics/raw\tfilesystem", "backup\tfilesystem", "backup/old\tfilesystem"));
	$pool('marks', array("tank/san@autosnap_2026-11-01_00:00:00_daily\t11\t10"));
	$pool('props', array("tank/docker/0a1b\tmountpoint\tlegacy"));
	$pool('holds', array());
};
$fresh();
$covered = array('tank/data', 'tank/docker', 'tank/san/kid', 'tank/vm', 'usb/pics', 'usb/pics/raw');

// The record: Replicate Every Dataset, or a dataset's own, copies under a dataset here or on a server (dest ends in /); None (dest /,
// no server) only a dataset's.
$every = array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => 'backup/', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
$records = array($every, array('dataset' => 'tank/data', 'every' => 'days') + $every, array('dataset' => 'tank/data', 'every' => 'none', 'dest' => '/') + $every,
	array('server' => 'nas') + $every, array('every' => 'none', 'dest' => '/') + $every, array('dest' => '/') + $every, array('dest' => 'bad name!/') + $every,
	array('dataset' => 'tank/data', 'every' => 'none') + $every, array('server' => 'bad name') + $every, array('dataset' => 'tank/data', 'every' => 'none', 'dest' => '/', 'server' => 'nas') + $every);
same(array(true, true, true, true, false, false, false, false, false, false), array_map('zfsmScheduleValid', $records), 'which records copy under a dataset');
// A version before this one reads any dest but '' as one copy's, whose dataset and name these never are: it runs none of them.
same(array(false, false, false, false), array_map('zfsmScheduleCopyValid', array_slice($records, 0, 4)), 'an older version runs none of them');
same(array('zfsmScheduleCopiesUnder', 'zfsmScheduleSnapshotsOnly'), array(zfsmScheduleKindOf($every), zfsmScheduleKindOf(array('dest' => '') + $every)), 'each kind');

// It shares datasets with a snapshot schedule or a copy's that it covers, never with another of its kind.
$snapshots = array('id' => 'aaaa0000', 'dest' => '') + $every;
$copy = array('id' => 'bbbb0000', 'dataset' => 'tank/data', 'dest' => 'backup/data') + $every;
$own = function($dataset) use ($every) { return array('id' => 'cccc0000', 'dataset' => $dataset) + $every; };
same(array(true, false, true, false, true, false, false),
	array(zfsmScheduleShare($every, $snapshots, array()), zfsmScheduleShare($every, $own('tank'), array()), zfsmScheduleShare($own('tank'), $copy, array()), zfsmScheduleShare($own('usb'), $copy, array()),
		zfsmScheduleShare($own('tank/data'), array('dataset' => 'tank') + $snapshots, array()), zfsmScheduleShare($own('usb'), array('dataset' => 'tank') + $snapshots, array()),
		zfsmScheduleShare(array('every' => 'none', 'dest' => '/') + $own('tank'), $snapshots, array())), 'which schedules share a dataset');
$tank = array('id' => 'dddd0000', 'dataset' => 'tank', 'dest' => '') + $every;
$none = array('id' => 'eeee0000', 'dataset' => 'tank/data', 'every' => 'none', 'dest' => '') + $every;
$mine = array('id' => 'ffff0000', 'dataset' => 'tank/data/sub') + $every;
same(array(true, false, false, 30), array(zfsmScheduleShare($tank, $mine, array()), zfsmScheduleShare($tank, $mine, array($none['id'] => $none)),
	zfsmScheduleShare($mine, $tank, array($none['id'] => $none)), zfsmScheduleFreeMinute(array($tank['id'] => $tank, $none['id'] => $none), $mine, 30)),
	'a nearer one of its kind, None too, takes the datasets below it from one above');
same('the copies of tank/data/sub and below (every hour at :30) starts then too; pick another time', zfsmScheduleSame(array($mine['id'] => $mine), array('every' => 'days', 'hour' => 4) + $tank),
	'one above is checked against one below it before it is in the list');
// A repeat set in Replicate to the copy a run of copies would make of its dataset takes that one out of the run: they share none.
$repeat = array('id' => '1a2b3c4d', 'dataset' => 'tank/data/sub', 'dest' => 'backup/tank/data/sub', 'server' => '', 'every' => 'hourly') + zfsmScheduleAt('hourly', '', '') + array('keep' => 0);
same(array(false, false, false, true, true),
	array(zfsmScheduleShare($every, $repeat, array()), zfsmScheduleShare($repeat, $every, array()), zfsmScheduleShare(array('dataset' => 'tank/data/sub') + $every, $repeat, array()),
		zfsmScheduleShare($every, array('dest' => 'usb/tank/data/sub') + $repeat, array()), zfsmScheduleShare(array('dest' => 'usb/') + $every, $repeat, array())),
	'a repeat set in Replicate to the copy a run of copies makes there shares no dataset with it; to another, it does');

// Covered: each dataset but those left out, by pool; not one whose own copy's schedule makes that copy.
$listed = function() use ($cfg) { return zfsmScheduleCoverRead($cfg, 10); };
same(array(array('tank' => array('tank/data', 'tank/docker', 'tank/san/kid', 'tank/vm'), 'usb' => array('usb/pics', 'usb/pics/raw')), ''), zfsmScheduleCovered($listed(), $every, array($every)),
	'it covers each dataset but those left out and each pool\'s own');
same(array('Replicate Every Dataset, which leaves out a pool\'s own dataset: no scheduled copies', ''), array(zfsmScheduleCopiesFollowedText($every, 'usb'), zfsmScheduleLeftOut($every, array($every), 'tank/data', array('off', '/mnt/tank/data', false), 'x')),
	'the Default on a pool\'s own dataset; one in it is not left out');
same(array('tank/docker', 'tank/san/kid', 'tank/vm'), zfsmScheduleCovered($listed(), $every, array($every, array('dest' => 'backup/tank/data') + $copy))[0]['tank'], 'not one whose own copy is that copy');
same(array('tank/data', 'tank/docker', 'tank/san/kid', 'tank/vm'), zfsmScheduleCovered($listed(), $every, array($every, array('dest' => 'backup/data') + $copy))[0]['tank'], 'but one whose own copy is elsewhere');
$own = array('id' => '0b1c2d3e') + zfsmScheduleCopiesRecord('tank', 'hourly', 'usb', '', '', 1);
same(array('tank' => array('tank', 'tank/data', 'tank/docker', 'tank/san/kid', 'tank/vm')), zfsmScheduleCovered($listed(), $own, array($every, $own))[0],
	'a pool\'s own dataset with copies of its own is copied, and those below it');
$not = function($zdataset, $jobs = array(), $row = array('off', '/mnt/x', false)) use ($every, $name) { return zfsmScheduleCopiesNot($every, $jobs, $zdataset, $row, $name(1800000000)); };
same(array('backup/old is in pool backup, where its copy would go', 'tank/data has a schedule of its own for that copy', '', 'the snapshots of tank/data could not be read, so it may be left to Sanoid or Syncoid'),
	array($not('backup/old'), $not('tank/data', array(array('dest' => 'backup/tank/data') + $copy)), $not('tank/data'), $not('tank/data', array(), array('off', '/mnt/tank/data', null))), 'why one is left out');
// The bookmark that keeps a copy incremental names the dataset and its copy (zfsmReplicaBookmarkFits): under backup, 71 fit.
same(array('', 'the names of tank/'.str_repeat('a', 67).' and its copy are too long for the bookmark a copy keeps'), array($not('tank/'.str_repeat('a', 66)), $not('tank/'.str_repeat('a', 67))), 'one too long');

// Save: Copy Under must be a filesystem here; what is wrong is said, and nothing saved.
$wrong = array(
	array('nowhere', 'hourly', '', '', 'Nothing was saved: nowhere does not exist on this server'),
	array('tank/vm', 'hourly', '', '', 'Nothing was saved: tank/vm is a volume, which holds no datasets'),
	array('bad name!', 'hourly', '', '', 'Nothing was saved: under Copy Under, name a dataset on this server, such as backup'),
	array('', 'hourly', '', '', 'Nothing was saved: under Copy Under, name a dataset on this server, such as backup'),
	array('backup', 'days', '', '9', 'Nothing was saved: set the time it starts at; tick at least one day'),
);
same(array_column($wrong, 4), array_map(function($try) use ($cfg) { return zfsmScheduleCopiesSave($try[0], $try[1], $try[2], $try[3], 0, $cfg)['why']; }, $wrong), 'what is wrong is said');
same(null, $stored(), 'and nothing is saved');
same(array('off', ''), array(zfsmScheduleShown('zfsmScheduleCopiesUnder')['every'], zfsmScheduleShown('zfsmScheduleCopiesUnder')['dest']), 'Settings shows Off');

// Every hour: at a minute Snapshot Every Dataset doesn't start at; the answer counts what it copies, and nothing is copied on saving.
zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg);
$taken = array_values($stored())[0]['minute'];
$reset();
$saved = zfsmScheduleCopiesSave('backup', 'hourly', '', '', 0, $cfg);
$job = array_values(array_filter($stored(), 'zfsmScheduleCopiesUnder'))[0];
same(array('saved' => true, 'why' => '', 'said' => 'Saved: a copy of each of 6 dataset(s) under backup every hour at :'.sprintf('%02d', $job['minute']).'; it keeps all its snapshots'), $saved, 'saved, counted');
same(array_replace($every, array('id' => $job['id'], 'minute' => $job['minute'])), $job, 'as the record');
same(true, $job['minute'] !== $taken, 'at a minute of its own');
same(array(), preg_grep('/^(snapshot|send|receive|create) /', $read('calls.log')), 'nothing copied on saving');
same(array('hourly', 'backup/'), array(zfsmScheduleShown('zfsmScheduleCopiesUnder')['every'], zfsmScheduleShown('zfsmScheduleCopiesUnder')['dest']), 'Settings shows it');
same(array(array('Snapshots', 'Every dataset', '', 'every hour at :'.sprintf('%02d', $taken), 'Not since the server started', 'all', '[Run Now] [Edit]'), array('Copies', 'Every dataset', 'under backup', 'every hour at :'.sprintf('%02d', $job['minute']), 'Not since the server started', 'all', '[Run Now] [Edit]')),
	zfsmTestScheduleRows(zfsmSchedulesHtml($cfg)), 'the list names it, after Snapshot Every Dataset');
preg_match_all('/aria-label="Edit" data-fields="([^"]+)"/', zfsmSchedulesHtml($cfg), $fields);
same(array('zfsm-snapsched', 'zfsm-copysched'), $fields[1], 'and Edit in each goes to its own fields');
// On days at the time Snapshot Every Dataset runs then: refused; saved again it keeps its id.
$at = sprintf('04:%02d', ($job['minute'] + 1) % 60);
same(true, zfsmScheduleSnapshotSave('', 'days', $at, '1', 0, $cfg)['saved'], 'Snapshot Every Dataset moved');
same('Nothing was saved: Snapshot Every Dataset (every Monday at '.$at.') starts then too; pick another time', zfsmScheduleCopiesSave('backup', 'days', $at, '1,2', 0, $cfg)['why'], 'not at the same minute');
same('Saved: a copy of each of 6 dataset(s) under backup every Monday at 05:00; it keeps the newest 1 of the snapshots of each dataset it copies', zfsmScheduleCopiesSave('backup', 'days', '05:00', '1', 1, $cfg)['said'], 'another time');
same(array($job['id'], 'days', 1), array(array_values(array_filter($stored(), 'zfsmScheduleCopiesUnder'))[0]['id'], array_values(array_filter($stored(), 'zfsmScheduleCopiesUnder'))[0]['every'], array_values(array_filter($stored(), 'zfsmScheduleCopiesUnder'))[0]['keep']), 'in place');
// On a cron line, in place, said with its next run.
$from = time();
$said = zfsmScheduleCopiesSave('backup', 'cron', '0 5 * *  1', '', 1, $cfg)['said'];
$nextAt = function($at, $now) { return date(date('Y', $at) === date('Y', $now) ? 'D j M H:i' : 'D j M Y H:i', $at); };
$next = function($now) use ($nextAt) { return 'Saved: a copy of each of 6 dataset(s) under backup on the cron line 0 5 * * 1, next at '.$nextAt(zfsmScheduleNext(array('every' => 'cron', 'cron' => '0 5 * * 1'), $now), $now).'; it keeps the newest 1 of the snapshots of each dataset it copies'; };
$own = array_values(array_filter($stored(), 'zfsmScheduleCopiesUnder'))[0];
same(array(true, array($job['id'], 'cron', '0 5 * * 1')), array(in_array($said, array($next($from), $next(time())), true), array($own['id'], $own['every'], $own['cron'] ?? null)), 'on a cron line, in place: '.$said);
touch($work.'/cron-fail');
$failed = zfsmScheduleCopiesSave('backup', 'cron', '0 5 * * 1', '', 1, $cfg);
unlink($work.'/cron-fail');
same(array(true, 1, 0), array($failed['saved'], preg_match('/^The schedules were saved, but Unraid\'s crontab could not be rebuilt /', $failed['why']), strpos($failed['said'], 'Saved: a copy of each of 6 dataset(s) under backup on the cron line 0 5 * * 1; it keeps')),
	'saved while the crontab can\'t be rebuilt: no next run is said: '.$failed['said']);
// Off: removed, the snapshot schedule left.
same(array('saved' => true, 'why' => '', 'said' => 'Replicate Every Dataset is off; the copies it made and their snapshots stay'), zfsmScheduleCopiesSave('', 'off', '', '', 0, $cfg), 'off');
same(array(''), array_column($stored(), 'dest'), 'only the snapshot schedule stays');
// A dataset's copies set to None: its row says so, with no time or Keep, and its Remove.
file_put_contents(zfsmScheduleFile(), json_encode(array($every, array('id' => 'eeee0000', 'dataset' => 'tank/data', 'dest' => '/', 'every' => 'none') + $every)));
same(array(array('No copies', 'tank/data and below', '', '', '', '', '[Edit] [Remove]')), zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'tank/data and below'), 'a dataset\'s copies set to None');

// Runs: Replicate Every Dataset alone, keeping the newest 1.
$id = '0a1b2c3d';
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every)));
$t = 1800000000;

// The first, with usb/pics's snapshot refused: the one below it waits, as its copy goes inside its; tank's are copied, with a holder in
// place of each pool's own dataset and of tank/san (left to Sanoid). One notification.
$reset();
putenv('ZFSM_TEST_SNAP_FAIL=usb/pics');
same(1, zfsmScheduleRun($id, $cfg, $t), 'a run with a problem');
putenv('ZFSM_TEST_SNAP_FAIL');
same(array(array('backup/tank', 'backup/tank/data', 'backup/tank/docker', 'backup/tank/san', 'backup/tank/san/kid', 'backup/tank/vm', 'backup/usb'), array("create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank", "create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank/san", "create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/usb")),
	array(array_values(preg_grep('~^backup/(?!old$)~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log')))), 'only tank\'s are copied, parents first, with their holders');
same(array('warning: ZFS Replication'), $read('notify.log'), 'one notification');
same(array(array('warning: 4 of 6 datasets copied to backup. Not copied: usb/pics and 1 more. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array("- usb/pics: cannot create snapshot 'usb/pics@".$name($t)."': out of space",
	'- Not copied yet, because the copy of the dataset above each is missing (usb/pics/raw)')), $notices(), 'naming what was not copied, then why, a line for each');
same('warning: '.$wiki.'scheduled-copies', $linked(), 'one View link for the whole line');

// The next: parents first, no holder made again, each copy read-only and unmounted; tagged for the record.
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 3600), 'the next run works');
$n = $name($t + 3600);
same(array('backup/tank', 'backup/tank/data', 'backup/tank/docker', 'backup/tank/san', 'backup/tank/san/kid', 'backup/tank/vm', 'backup/usb', 'backup/usb/pics', 'backup/usb/pics/raw'), array_values(preg_grep('~^backup/(?!old$)~', $datasets())), 'in order, parents first');
same(array(), array_values(preg_grep('/^create /', $read('calls.log'))), 'no holder made again');
same(array(true, false, true, false), array(zfsmReplicaHolder(array('server' => ''), 'backup/tank/san'), zfsmReplicaHolder(array('server' => ''), 'backup/tank/san/kid'), zfsmReplicaHolder(array('server' => ''), 'backup/usb'), zfsmReplicaHolder(array('server' => ''), 'backup/usb/pics')),
	'a holder is one by its own property, not one inherited');
same(array('normal: 6 of 6 datasets copied to backup. It works again after 1 run(s) with a problem.'), $read('notify-detail.log'), 'and says so');
same('normal: -', $linked(), 'and no View link once it works again');
same(array("tank/data@$n" => $tag), $snaps('tank/data'), 'its snapshot is tagged for the record');
same(1, $logged('/ Schedule '.$id.': Scheduled copies under backup: 6 of 6 dataset\(s\) copied$/'), 'logged');
same(array(), preg_grep('/receive .*-F/', $read('calls.log')), 'no -F, as no holder is replaced');
// Whether a copy is due at a level asks ZFS nothing of a pool's own dataset, which a default never copies.
putenv('ZFSM_TEST_NAMES_FAIL=1');
same(array(array(), null), array(zfsmScheduleCopiesTo('backup/', 'backup/tank', zfsmScheduleRead()['valid'], $cfg), zfsmScheduleCopiesTo('backup/', 'backup/tank/data', zfsmScheduleRead()['valid'], $cfg)),
	'no copy of tank is due there, names read or not; whether tank/data\'s is could not be read');
putenv('ZFSM_TEST_NAMES_FAIL');

// The one after sends changes; Keep leaves the newest 1 of the record's snapshots on each dataset.
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 7200), 'a run of changes');
$m = $name($t + 7200);
same(array("tank/data@$m" => $tag), $snaps('tank/data'), 'Keep leaves the newest');
same(array("backup/tank/san/kid@$m"), array_keys($snaps('backup/tank/san/kid')), 'in the copy too');
same(6, count(preg_grep('/^send -P -v -L -i /', $read('calls.log'))), 'each sends its changes');
same(array(), $read('notify.log'), 'only logged');
// After Make Permanent: a copy it rolls back is told in the run's line, as news (zfsmReplicatePasses), though the run works.
runProcess('zfs', array('bookmark', "tank/data@$m", zfsmReplicaRollName('tank/data', 'backup/tank/data')));
runProcess('zfs', array('snapshot', 'backup/tank/data@byhand'));
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 8100), 'a run that rolls a copy back');
$k = $name($t + 8100);
same(array(array('normal: 6 of 6 datasets copied to backup. Copy rolled back first: tank/data.'), array("- tank/data: changes since $m. The copy was first rolled back, destroying byhand")),
	$notices(), 'told, with what it destroyed');
same(array("backup/tank/data@$k"), array_keys($snaps('backup/tank/data')), 'the copy rolled back, then sent to');
same("Scheduled copies under backup: 6 of 6 dataset(s) copied. Rolled back. p1; p2; p3; and 1 more",
	zfsmScheduleCopiesSaid('backup', '6 of 6', '', array(), array('p1', 'p2', 'p3', 'p4'), array('Rolled back')), 'the news before the problems, not cut by them');
same(array(array('Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (a, a/b/c); waiting for Take Over: a/b'),
	array('Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (a)', 'Not copied yet, because the copy of the dataset above each is missing (d/e); waiting for Take Over: a/b, d')),
	array(zfsmScheduleCopiesReasons(array(), array(), array(), array('a/b'), array(), '', array('a', 'a/b/c')), zfsmScheduleCopiesReasons(array(), array(), array('d/e'), array('a/b', 'd'), array(), '', array('a'))),
	'a Take Over waited for is named once, also when each that waits is part of a switch');
// The short text says each part a run can have, naming one dataset of each; seven lines are five and how many more, before the news and the reasons.
same(array('1 of 9 datasets copied to backup. Not every dataset could be read. Waiting for a parity operation to end: 2. Not copied: a/b and 2 more. Copied, but with a problem: a/c. Copy rolled back first: a/h. Skipped: a/f and 1 more',
	array('1', '2', '3', '4', '5', 'and 2 more', 'news', 'why')), zfsmScheduleRunNotice('1 of 9 datasets copied to backup',
		array('Not copied' => array(3 => 'a/b', 5 => 'a/d', 6 => 'a/e'), 'Copied, but with a problem' => array('a/c'), 'Copy rolled back first' => array('a/h'), 'Skipped' => array('a/f', 'a/g'), 'None' => array()), 2, true, array(array('1', '2', '3', '4', '5', '6', '7'), array('news')), array('why')), 'each part');
$nas = array('server' => 'nas', 'area' => 'pool/area');
same(array('a: sent in full. The mark', 'a: failed: a@x is gone', 'a b: changes since x. The copy was first rolled back, destroying y', 'a: its copy holds x y, which this dataset doesn\'t, so it can\'t be updated without destroying it',
	'a: its copy holds x, which this dataset doesn\'t, so it can\'t be updated without destroying it', 'a: ssh to nas failed', 'a: is gone, so it was not copied', 'a: The dataset to hold the copies below b could not be made: no space'),
	array(zfsmScheduleCopiesLine('Replication of a@s to pool/area/b/a on server nas finished (in full). The mark', 'a', $nas, 'b/a'),
		zfsmScheduleCopiesLine('Replication of a@s to pool/area/b/a on server nas failed: a@x is gone', 'a', $nas, 'b/a'),
		zfsmScheduleCopiesLine('Replication of a b@s to b/a b finished (changes since x). The copy was first rolled back to x, destroying y', 'a b', array('server' => ''), 'b/a b'),
		zfsmScheduleCopiesLine('Replication of a to b/a not started: b/a@x y is not on this dataset, so b/a can\'t be updated without destroying it', 'a', array('server' => ''), 'b/a'),
		zfsmScheduleCopiesLine('Replication of a to b/a on server nas not started: pool/area/b/a@x is not on this dataset, so pool/area/b/a on server nas can\'t be updated without destroying it', 'a', $nas, 'b/a'),
		zfsmScheduleCopiesLine('Replication of a to b/a on server nas not started: ssh to nas failed', 'a', $nas, 'b/a'),
		zfsmScheduleCopiesLine('a is gone, so it was not copied', 'a', $nas, 'b/a'),
		zfsmScheduleCopiesLine('The dataset to hold the copies below b could not be made: no space', 'a', $nas, 'b/a')), 'a line names its dataset once, and why in full');
// One rolled back whose send then fails is a problem, not news too, so the run's line says it once.
runProcess('zfs', array('bookmark', "tank/data@$k", zfsmReplicaRollName('tank/data', 'backup/tank/data')));
runProcess('zfs', array('snapshot', 'backup/tank/data@byhand'));
putenv('ZFSM_TEST_RECV_FAIL=1');
$left = 2;
list($code, $said) = zfsmScheduleCopiesOne(array('keep' => 1) + $every, 'tank/data', 'backup/tank/data', $name($t + 8400), $left);
putenv('ZFSM_TEST_RECV_FAIL');
same(array(1, 'warning', true), array($code, $said[1], $said[2]), 'a rollback, then a failed send: a problem, and told as rolled back');
same(array(array('a', 'c', 'd'), array('c'), array('a', 'b', 'c'), array('b fails', 'c warns'), array('a is back'), array(array('b:', 'c:'), array('a:'))), zfsmScheduleCopiesTold(array(array('a', true, array('a is back', 'normal', true), 'a:'),
	array('b', false, array('b fails', 'warning', true), 'b:'), array('c', true, array('c warns', 'warning', true), 'c:'), array('d', true, array('d', 'normal', false), 'd:'))),
	'each rolled back is named, whether its copy worked or not; it is news only when it did');
runProcess('zfs', array('destroy', zfsmReplicaRollName('tank/data', 'backup/tank/data')));

// A copy gone, as when the pool it goes into was made again: the next run makes it again in full.
$pool('datasets', array_values(array_filter($read('pool/datasets'), function($line) { return strpos($line, "backup/usb/pics/raw\t") !== 0; })));
$pool('marks', array_values(array_filter($read('pool/marks'), function($line) { return strpos($line, 'backup/usb/pics/raw@') !== 0; })));
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 9000), 'a run with a copy gone');
same(array(true, 1), array(in_array('backup/usb/pics/raw', $datasets(), true), count(preg_grep('/^send -P -v -L usb\/pics\/raw@/', $read('calls.log')))), 'makes it again in full');
// One that holds only a snapshot its dataset doesn't: its line says so without naming the copy again, before the news of tank/data's rollback.
$before = $read('pool/marks');
$tags = $read('pool/props');
$pool('marks', array_merge(array_values(preg_grep('~^backup/usb/pics/raw@~', $before, PREG_GREP_INVERT)), array("backup/usb/pics/raw@stray\t999999\t999999")));
$k = $name($t + 9000);
runProcess('zfs', array('bookmark', "tank/data@$k", zfsmReplicaRollName('tank/data', 'backup/tank/data')));
runProcess('zfs', array('snapshot', 'backup/tank/data@byhand'));
$reset();
same(1, zfsmScheduleRun($id, $cfg, $t + 9600), 'a run onto a copy that no longer matches');
same(array(array('warning: 5 of 6 datasets copied to backup. Not copied: usb/pics/raw. Copy rolled back first: tank/data. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array("- usb/pics/raw: its copy holds stray, which this dataset doesn't, so it can't be updated without destroying it",
	"- tank/data: changes since $k. The copy was first rolled back, destroying byhand")), $notices(), 'says what its copy holds, first');
$pool('marks', $before);
$pool('props', $tags);
@unlink(zfsmScheduleStateFile($id));

// tank/san no longer Sanoid's: its first copy replaces the holder in its place (receive -F), and the copy below stays; the copy loses
// the holder's mark, which the one below inherited.
$pool('marks', array_values(array_filter($read('pool/marks'), function($line) { return strpos($line, 'tank/san@autosnap_') !== 0; })));
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 10800), 'a run with a holder in a copy\'s place');
$o = $name($t + 10800);
same(array(1, array("backup/tank/san@$o")), array(count(preg_grep('/^receive -s -u -o readonly=on -F -o canmount=noauto backup\/tank\/san$/', $read('calls.log'))), array_keys($snaps('backup/tank/san'))), 'its copy replaces the holder');
same(array(false, false), array(zfsmReplicaHolder(array('server' => ''), 'backup/tank/san'), zfsmReplicaHolder(array('server' => ''), 'backup/tank/san/kid')), 'the mark is cleared');
same(array(1, array("backup/tank/san/kid@$o")), array(count(preg_grep('/^send -P -v -L -i \S+ tank\/san\/kid@/', $read('calls.log'))), array_keys($snaps('backup/tank/san/kid'))), 'the one below stays: it gets only the changes');
same(1, count(preg_grep('/^receive .*-F/', $read('calls.log'))), '-F only onto the holder');

// An encrypted dataset's raw copy can't replace a holder: zfs refuses it there, so the plan says what to do instead.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/enc\tfilesystem", "backup/tank/enc\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/enc@a\t4242\t9000")));
$pool('props', array_merge($read('pool/props'), array("tank/enc\tencryption\taes-256-gcm", "backup/tank/enc\tzfs.master:holder\ton")));
same(array('can_proceed' => false, 'error' => 'backup/tank/enc is an empty dataset that holds the copies below it. zfs cannot receive the raw copy of an encrypted dataset over it. Pick Decrypted under Send in Replicate',
	'refusal' => array('fact' => 'backup/tank/enc is an empty dataset that holds the copies below it', 'impact' => 'Replicate can\'t put a raw copy there. Pick Decrypted under Send', 'guide' => 'an-empty-dataset-holds-the-copies-below-it')),
	zfsmReplicatePlan('tank/enc', 'a', 'backup/tank/enc', array('estimate' => false)), 'a raw stream onto a holder');
// Nor any copy onto an encrypted holder, as one under an encrypted dataset is; one not read is not sent onto.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/sealed\tfilesystem", "backup/tank/sealed\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/sealed@a\t4646\t9004")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/sealed\tzfs.master:holder\ton", "backup/tank/sealed\tencryption\taes-256-gcm")));
$plan = function() { return zfsmReplicatePlan('tank/sealed', 'a', 'backup/tank/sealed', array('estimate' => false)); };
same(array('can_proceed' => false, 'error' => 'backup/tank/sealed is an empty dataset that holds the copies below it. It is encrypted, so zfs cannot receive this copy over it',
	'refusal' => array('fact' => 'backup/tank/sealed is an empty dataset that holds the copies below it', 'impact' => 'Replicate can\'t put a copy there', 'guide' => 'an-empty-dataset-holds-the-copies-below-it')),
	$plan(), 'a stream onto an encrypted holder');
// Its notice (zfsmReplicateNotStarted) opens the section its warning guides to (View).
same('an-empty-dataset-holds-the-copies-below-it', zfsmNotifyGuide('ZFS Replication', 'Replication of tank/sealed to backup/tank/sealed not started: '.zfsmSafeText($plan()['error'])), 'its notice links its section');
same(1, preg_match('/^backup\/tank\/sealed is an empty dataset that holds the copies below it\. It is encrypted, so zfs cannot receive this copy over it$/', zfsmReplicatePlan('tank/enc', 'a', 'backup/tank/sealed', array('estimate' => false))['error']),
	'a raw one too: Decrypted would not help there');
putenv('ZFSM_TEST_CRYPT_FAIL=backup/tank/sealed');
same(array('can_proceed' => false, 'error' => 'backup/tank/sealed is an empty dataset that holds the copies below it, and whether it is encrypted could not be read'), $plan(), 'one whose encryption could not be read');
putenv('ZFSM_TEST_CRYPT_FAIL');
// Nor while a copy below it is mounted, which receiving over it would unmount; one not read is not sent over.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/mnt\tfilesystem", "backup/tank/mnt\tfilesystem", "backup/tank/mnt/kid\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/mnt@a\t4747\t9005")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/mnt\tzfs.master:holder\ton", "backup/tank/mnt/kid\tmounted\tyes")));
$plan = function() { return zfsmReplicatePlan('tank/mnt', 'a', 'backup/tank/mnt', array('estimate' => false)); };
$over = 'backup/tank/mnt is an empty dataset that holds the copies below it, and ';
same(array('can_proceed' => false, 'error' => $over.'backup/tank/mnt/kid below it is mounted, which receiving this copy over it would unmount: unmount it first'), $plan(), 'one with a copy below it mounted');
putenv('ZFSM_TEST_MOUNTED_FAIL=1');
same(array('can_proceed' => false, 'error' => $over.'whether a copy below it is mounted could not be read: cannot open \'backup/tank/mnt\': Input/output error'), $plan(), 'one where that could not be read');
putenv('ZFSM_TEST_MOUNTED_FAIL');
// A schedule's full send onto a holder made where its copy was, as a rename below it makes one, is refused as for a copy gone; by
// hand, or where the dataset made no copy before, it goes.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/rf\tfilesystem", "tank/rf2\tfilesystem", "backup/tank/rf\tfilesystem", "backup/tank/rf2\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/rf@a\t4848\t9007", 'tank/rf#'.zfsmReplicaBookmarkPrefix('backup/tank/rf')."a\t4848\t9007", "tank/rf2@a\t4949\t9008")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/rf\tzfs.master:holder\ton", "backup/tank/rf2\tzfs.master:holder\ton")));
$refill = function($zdataset, $scheduled) {
	$plan = zfsmReplicatePlan($zdataset, 'a', 'backup/'.$zdataset, array('estimate' => false, 'scheduled' => $scheduled));
	return $plan['can_proceed'] ? $plan['holder'] : $plan['error'];
};
same(array('backup/tank/rf is an empty dataset that holds the copies below it, though this dataset made a copy there before; this schedule sends only changes, so replicate it once by hand to make a new copy', true, true),
	array($refill('tank/rf', true), $refill('tank/rf', false), $refill('tank/rf2', true)), 'a scheduled one where it made a copy is refused; by hand, or where it made none, it goes');
// No holder is made for a dataset renamed or destroyed since a run listed it, nor where whether it is still there could not be read (as a rename asks).
$placed = array();
$gone = zfsmScheduleCopiesPlace('backup/', 'backup/tank/gp/sub', array(), $placed);
putenv('ZFSM_TEST_LIST_FAIL=tank/gp/sub');
$unsure = zfsmScheduleCopiesPlace('backup/', 'backup/tank/gp/sub', array(), $placed);
putenv('ZFSM_TEST_LIST_FAIL');
same(array('tank/gp/sub is gone, so no dataset was made to hold its copy', 'whether tank/gp/sub is still there could not be read, so no dataset was made to hold its copy', array(), array()),
	array($gone, $unsure, $placed, array_values(preg_grep('~^backup/tank/gp[\t/]~', $read('pool/datasets')))), 'no holder for a dataset gone, or not read');
// One another run made since this one listed is there to copy into; a create that fails where none is still says why.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/ar\tfilesystem", "tank/ar/slow\tfilesystem", "backup/tank/ar\tfilesystem")));
$placed = array('backup/tank' => true, 'gone/tank' => true);
same(array('', 'The dataset to hold the copies below gone/tank/ar could not be made: cannot create \'gone/tank/ar\': parent does not exist'),
	array(zfsmScheduleCopiesPlace('backup/', 'backup/tank/ar/slow', array(), $placed), zfsmScheduleCopiesPlace('gone/', 'gone/tank/ar/slow', array(), $placed)), 'a parent made since');
$pool('datasets', array_values(preg_grep('~^(backup/)?tank/ar[\t/]~', $read('pool/datasets'), PREG_GREP_INVERT)));
// Nor where a schedule copies the parent now, as one saved since the run read them: the copy below waits; with none, the holder is made.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/cv\tfilesystem", "tank/cv/kid\tfilesystem")));
$jobs_then = file_get_contents(zfsmScheduleFile());
file_put_contents(zfsmScheduleFile(), json_encode(array($every)));
$due = zfsmScheduleCopiesPlace('backup/', 'backup/tank/cv/kid', array(), $placed, $cfg);
$made_then = in_array('backup/tank/cv', $datasets(), true);
file_put_contents(zfsmScheduleFile(), json_encode(array()));
same(array(null, false, '', true), array($due, $made_then, zfsmScheduleCopiesPlace('backup/', 'backup/tank/cv/kid', array(), $placed, $cfg), in_array('backup/tank/cv', $datasets(), true)),
	'one a schedule copies now waits; one none copies gets its holder');
file_put_contents(zfsmScheduleFile(), $jobs_then);

// A first copy onto a holder that stops part-way carries on only with -F again; the mark goes once it lands.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/res\tfilesystem", "backup/tank/res\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/res@a\t4343\t9001")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/res\tzfs.master:holder\ton")));
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/res', 'a', 'backup/tank/res'), 'a first copy onto a holder, cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array(true, 'resume'), array(zfsmReplicaHolder(array('server' => ''), 'backup/tank/res'), zfsmReplicatePlan('tank/res', 'a', 'backup/tank/res', array('estimate' => false))['mode']), 'still a holder, part-received');
$pool('datasets', array_merge($read('pool/datasets'), array("backup/tank/res/kid\tfilesystem")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/res/kid\tmounted\tyes")));
same(array('can_proceed' => false, 'error' => 'backup/tank/res is an empty dataset that holds the copies below it, and backup/tank/res/kid below it is mounted, which receiving this copy over it would unmount: unmount it first'),
	zfsmReplicatePlan('tank/res', 'a', 'backup/tank/res', array('estimate' => false)), 'nor carried on over a copy below it mounted');
$pool('props', array_values(preg_grep("~^backup/tank/res/kid\tmounted\t~", $read('pool/props'), PREG_GREP_INVERT)));
putenv('ZFSM_TEST_MARKS_FAIL=backup/tank/res');
same(array('can_proceed' => false, 'error' => 'The snapshots of backup/tank/res could not be read'), zfsmReplicatePlan('tank/res', 'a', 'backup/tank/res', array('estimate' => false)), 'not carried on when its snapshots could not be read');
putenv('ZFSM_TEST_MARKS_FAIL');
same(0, zfsmRunReplicate('tank/res', 'a', 'backup/tank/res'), 'carried on');
same(array(2, array('backup/tank/res@a'), false), array(count(preg_grep('/^receive -s -u -o readonly=on -F /', $read('calls.log'))), array_keys($snaps('backup/tank/res')), zfsmReplicaHolder(array('server' => ''), 'backup/tank/res')), 'with -F both times, landed, the mark gone');

// A mark that could not be cleared is told; the copy holds a snapshot then, so a later run of changes cut off carries on without -F.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/mark\tfilesystem", "backup/tank/mark\tfilesystem")));
$pool('marks', array_merge($read('pool/marks'), array("tank/mark@a\t4444\t9002", "tank/mark@b\t4445\t9003")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/mark\tzfs.master:holder\ton")));
$reset();
putenv('ZFSM_TEST_INHERIT_FAIL=1');
same(0, zfsmRunReplicate('tank/mark', 'a', 'backup/tank/mark'), 'a first copy onto a holder whose mark stays');
putenv('ZFSM_TEST_INHERIT_FAIL');
same(array('warning: Replication of tank/mark@a to backup/tank/mark finished (in full). The copy still has the mark of the empty dataset it replaced: cannot inherit zfs.master:holder for \'backup/tank/mark\': permission denied. If the copy ever loses all its snapshots, a run could write over it.'), $read('notify-detail.log'), 'says so');
same('warning: '.$wiki.'the-copy-still-has-the-holder-mark', $linked(), 'with its View link');
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmRunReplicate('tank/mark', 'b', 'backup/tank/mark'), 'its changes, cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array('resume', false), array_values(array_intersect_key(zfsmReplicatePlan('tank/mark', 'b', 'backup/tank/mark', array('estimate' => false)), array('mode' => 0, 'holder' => 0))), 'carried on as changes, not onto a holder');
same(array(0, array(), array('backup/tank/mark@a', 'backup/tank/mark@b')), array(zfsmRunReplicate('tank/mark', 'b', 'backup/tank/mark'), preg_grep('/^receive .*-F/', $read('calls.log')), array_keys($snaps('backup/tank/mark'))), 'without -F');

// One cut off part-way holds for each copy, as a run by hand does: carried on by hand, its holds come off.
putenv('ZFSM_TEST_SEND_CUT=1');
zfsmScheduleRun($id, $cfg, $t + 12600);
putenv('ZFSM_TEST_SEND_CUT');
$p = $name($t + 12600);
$hold = zfsmKeepHoldTag(zfsmKeepTag('', 'backup/tank/data'));
same(array("tank/data@$p\t$hold", "tank/data@$o\t$hold"), array_values(preg_grep('~^tank/data@~', $read('pool/holds'))), 'a run cut off holds for the copy');
same(0, zfsmRunReplicate('tank/data', $p, 'backup/tank/data'), 'carried on by hand');
same(array(), preg_grep('~^tank/data@~', $read('pool/holds')), 'which takes its holds off');
// The next run carries the others on, then sends what it took: a warning of the second step is told whole, then the first's,
// which a notification cut short loses.
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
zfsmScheduleRun($id, $cfg, $t + 13500);
putenv('ZFSM_TEST_BOOKMARK_FAIL');
same(array(1, 5, 1), array(preg_match('/^- tank\/cv: changes since \S+\. The bookmark for the next run could not be made: [^.]*permission denied\. The next run needs the snapshot of this run to send only the changes\. Before it: carried on from where it stopped\. The bookmark .* \[\.\.\.\]$/m',
	implode("\n", $notices()[1])), count(preg_grep('~^- tank/~', $notices()[1])), count(preg_grep('/^- and \d+ more$/D', $notices()[1]))),
	'the second step\'s warning whole, then the first\'s, for five datasets: '.implode("\n", $notices()[1]));
// A first copy onto a holder, cut off, then carried on: a mark that stays is a problem of the run, though the next step lands cleanly
// (the notification's cut ends the line before that step).
$pool('datasets', array_merge($read('pool/datasets'), array("tank/ahres\tfilesystem", "backup/tank/ahres\tfilesystem")));
$pool('props', array_merge($read('pool/props'), array("backup/tank/ahres\tzfs.master:holder\ton")));
putenv('ZFSM_TEST_SEND_CUT=1');
zfsmScheduleRun($id, $cfg, $t + 13800);
putenv('ZFSM_TEST_SEND_CUT');
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_INHERIT_FAIL=1');
zfsmScheduleRun($id, $cfg, $t + 14100);
putenv('ZFSM_TEST_INHERIT_FAIL');
same(array(1, 1), array(preg_match('/^warning: \d+ of \d+ datasets copied to backup\. (?:Not copied: [^.]*\. )?Copied, but with a problem: tank\/ahres\. Later problems [^\n]*\n(?:- .*\n)*- tank\/ahres: carried on from where it stopped\. The copy still has the mark/',
	implode("\n", array_merge(...$notices()))), count(preg_grep('~^'.preg_quote('backup/tank/ahres@'.$name($t + 14100), '~').'\t~', $read('pool/marks')))),
	'the mark told, and the next step landed: '.implode("\n", array_merge(...$notices())));
// Carried on with a warning, then the next step can't be planned: the first step's warning is told with why.
$told = array();
$by = array('notify' => function($title, $text, $type) use (&$told) { $told[] = $type.': '.$text; });
putenv('ZFSM_TEST_SEND_CUT=1');
zfsmRunReplicate('tank/data', 'cut1', 'backup/tank/data', null, true);
putenv('ZFSM_TEST_SEND_CUT');
putenv('ZFSM_TEST_BOOKMARK_FAIL=1');
putenv('ZFSM_TEST_MARKS_FAIL=backup/tank/data');
$code = zfsmRunReplicate('tank/data', 'cut2', 'backup/tank/data', null, true, '', $by);
putenv('ZFSM_TEST_BOOKMARK_FAIL');
putenv('ZFSM_TEST_MARKS_FAIL');
same(array(1, 1), array($code, preg_match('/^\w+: Replication of tank\/data to backup\/tank\/data not started: The snapshots of backup\/tank\/data could not be read\. Before it: Replication of tank\/data@cut1 to backup\/tank\/data finished \(carried on from where it stopped\)\. The bookmark for the next run could not be made: .*$/', implode("\n", $told))),
	'why the next was not started, then the first step\'s warning: '.implode("\n", $told));

// Other replications of tank/docker and tank/vm still running, after tank/data's send outlasted the budget: only waits use it, and
// they share it, so the second has none left.
$fresh();
$reset();
@unlink(zfsmScheduleStateFile($id));
$locks = array_map(function($dataset) { return zfsmJobLock(zfsmJobLockFile($dataset, 'replicate')); }, array('tank/docker', 'tank/vm'));
$started = time();
$GLOBALS['zfsm_publish'] = 3;
same(1, zfsmScheduleRun($id, $cfg, $t + 14400, 2), 'a run that waits');
array_map('zfsmJobUnlock', $locks);
same(true, time() - $started < 8, 'in all, its budget and the slow send');
same(array(array('warning: 4 of 6 datasets copied to backup. Not copied: tank/docker and 1 more. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'),
	array('- tank/docker: another replication of this dataset was still running after this run waited 1 minute(s) for it. Nothing was sent. The next run tries again',
		'- tank/vm: another replication of this dataset was still running, and this run had no time left to wait for it. Nothing was sent. The next run tries again')), $notices(), 'each says so');

// A run marks its start on its lock file, which the next start reads.
$file = zfsmJobDir('schedule').'/'.$id.'.lock';
touch($file, time() - 90000);
zfsmScheduleRun($id, $cfg, $t + 17400);
clearstatcache();
same($t + 17400, filemtime($file), 'a run marks its start');
// A start while the run before still goes: none made, only logged until that one has gone on a day, then notified.
$reset();
@unlink(zfsmScheduleStateFile($id));
$held = zfsmJobLock($file);
same(0, zfsmScheduleRun($id, $cfg, $t + 18000), 'a start while the run before goes');
same(array(array(), 1, 0), array($read('notify.log'), $logged('/ Schedule '.$id.': Scheduled copies not made: the run before is still going$/'), zfsmScheduleFailures($id)), 'only logged');
touch($file, $t + 18060 - 90000);
same(1, zfsmScheduleRun($id, $cfg, $t + 18060), 'a start a day after it');
zfsmJobUnlock($held);
same(array(array('warning: ZFS Replication'), 1), array($read('notify.log'), preg_match('/^warning: Scheduled copies not made: the run before is still going, 25 hour\(s\) after it started/', $read('notify-detail.log')[0] ?? '')), 'notified');

// An error in one dataset's replication ends only that one: the others go on.
$fresh();
$reset();
@unlink(zfsmScheduleStateFile($id));
$GLOBALS['zfsm_publish'] = 'throw';
same(1, zfsmScheduleRun($id, $cfg, $t + 19800), 'a run that an error ends for one dataset');
same(array('backup/tank', 'backup/tank/docker', 'backup/tank/san', 'backup/tank/san/kid', 'backup/tank/vm', 'backup/usb', 'backup/usb/pics', 'backup/usb/pics/raw'), array_values(preg_grep('~^backup/(?!old$)~', $datasets())), 'the others go on');
same(array(array('warning: 5 of 6 datasets copied to backup. Not copied: tank/data. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- tank/data: failed: nchan is down')), $notices(), 'naming it');

// A dataset gone before its turn: said, with no schedule of its own to remove.
$left = 2;
same(array(1, array('Replication of tank/gone to backup/tank/gone not started: it no longer exists', 'warning', false)), zfsmScheduleCopiesOne($every, 'tank/gone', 'backup/tank/gone', $name($t), $left), 'one gone before its turn');

// The snapshot names not read: which datasets are Sanoid's isn't known, so none is copied, and no snapshot taken.
$fresh();
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_NAMES_FAIL=1');
same(1, zfsmScheduleRun($id, $cfg, $t + 20400), 'a run without the names');
putenv('ZFSM_TEST_NAMES_FAIL');
same(array(array('backup', 'backup/old'), array()), array(array_values(preg_grep('~^backup~', $datasets())), preg_grep('/^(snapshot|send|create) /', $read('calls.log'))), 'nothing taken or copied');
same(1, preg_match('/^warning: Scheduled copies not made: the snapshot names could not be read: cannot iterate filesystems: Input\/output error/', $read('notify-detail.log')[0] ?? ''), 'saying why');
// One that timed out (zfsmReadWithin's null code) is not read either.
$timed = zfsmScheduleCoverRead($cfg, 5, array(), function($wait, $command, $args) { return in_array('snapshot', $args, true) ? array('code' => null, 'output' => 'zfs did not answer in 5 seconds') : zfsmReadWithin($wait, $command, $args); });
same(array(array(), null), array(zfsmScheduleCovered($timed, $every, array($every))[0], zfsmScheduleListed($timed)[0]['tank'][2]), 'none copied after a names read that timed out');
same(array('Scheduled copies not made: the snapshot names could not be read: zfs did not answer in 5 seconds', true), zfsmScheduleCopiesNone($every, $timed, array(), zfsmScheduleCovered($timed, $every, array($every))[1]), 'saying why, not that the datasets were unread');
// zfs goes on past snapshots it can't list and exits 0: tank/san, Sanoid's, is still not copied, nor any other.
$fresh();
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_NAMES_PARTIAL=tank/san@');
same(1, zfsmScheduleRun($id, $cfg, $t + 20400), 'a run past a names error at exit 0');
putenv('ZFSM_TEST_NAMES_PARTIAL');
same(array(array('backup', 'backup/old'), array()), array(array_values(preg_grep('~^backup~', $datasets())), preg_grep('/^(snapshot|send|create) /', $read('calls.log'))), 'nothing taken or copied there either');
same(1, preg_match('/^warning: Scheduled copies not made: the snapshot names could not be read: cannot iterate filesystems: Input\/output error/', $read('notify-detail.log')[0] ?? ''), 'saying why');

// Copy Under gone: none made; a later problem, so only logged.
$pool('datasets', array_values(array_filter($read('pool/datasets'), function($line) { return strpos($line, 'backup') !== 0; })));
$reset();
same(1, zfsmScheduleRun($id, $cfg, $t + 21600), 'a run with Copy Under gone');
same(array(), $read('notify.log'), 'a later problem is only logged');
same(1, $logged('/ Schedule '.$id.': Scheduled copies not made: backup does not exist on this server$/'), 'saying why');

// A copy's own schedule makes tank/data's copy, not made yet: no holder goes there, which would refuse it, only in place of tank; the one
// below waits.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
$pool('props', array());
$own = array('id' => 'bbbb0000', 'dataset' => 'tank/data', 'dest' => 'backup/tank/data', 'minute' => 0) + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every, $own)));
$reset();
@unlink(zfsmScheduleStateFile($id));
same(1, zfsmScheduleRun($id, $cfg, $t + 25200), 'a run with a copy to come');
same(array(array('backup/tank'), array("create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank")), array(array_values(preg_grep('~^backup/~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log')))), 'no holder where it goes');
same(array(array('warning: 0 of 1 datasets copied to backup. Not copied: tank/data/sub. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- Not copied yet, because the copy of the dataset above each is missing (tank/data/sub)')), $notices(), 'it waits');
same(array(0, true), array(zfsmScheduleRun('bbbb0000', $cfg, $t + 25260), in_array('backup/tank/data', $datasets(), true)), 'the copy lands');
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 28800), 'the next run works');
same(true, in_array('backup/tank/data/sub', $datasets(), true), 'and copies the one below');

// Nor where another schedule of copies under backup makes one: tank/data's comes from Replicate Every Dataset, so tank/data/sub's own
// waits, with a holder in place of tank.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
$under = array('id' => 'cccc0000', 'dataset' => 'tank/data/sub', 'minute' => 0) + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every, $under)));
$reset();
same(array(1, array('backup/tank'), array("create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank")), array(zfsmScheduleRun('cccc0000', $cfg, $t + 32400), array_values(preg_grep('~^backup/~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log')))),
	'no holder where Replicate Every Dataset copies');
same(array(0, 0, array('backup/tank', 'backup/tank/data', 'backup/tank/data/sub'), array('create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank')),
	array(zfsmScheduleRun($id, $cfg, $t + 36000), zfsmScheduleRun('cccc0000', $cfg, $t + 36060), array_values(preg_grep('~^backup/~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log')))),
	'its copy of tank/data, then the copy below, and no holder but tank\'s');
// Two that start in the same minute both make tank's level: the one that comes second uses it, and copies.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
$reset();
putenv('ZFSM_TEST_CREATE_RACE=backup/tank');
same(array(0, array('backup/tank', 'backup/tank/data'), array('create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank'), array()),
	array(zfsmScheduleRun($id, $cfg, $t + 37000), array_values(preg_grep('~^backup/~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log'))), $notices()[0]),
	'a level another run makes first holds the copy: '.implode(' | ', $notices()[1]));
putenv('ZFSM_TEST_CREATE_RACE');

// An error that names one dataset (tank/bad) blames that one alone: tank/data, which has no snapshots, is read, so it and the one
// below are copied; the run says what failed.
$pool('datasets', array("tank\tfilesystem", "tank/bad\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem", "backup\tfilesystem"));
$pool('marks', array("tank/data/sub@a\t5001\t9001"));
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every)));
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_COVER_FAIL=tank/bad');
$part_read = zfsmScheduleRun($id, $cfg, $t + 39600);
putenv('ZFSM_TEST_COVER_FAIL');
same(array(1, array('backup/tank', 'backup/tank/data', 'backup/tank/data/sub'), array("create -o canmount=off -o readonly=on -o zfs.master:holder=on backup/tank")),
	array($part_read, array_values(preg_grep('~^backup/~', $datasets())), array_values(preg_grep('/^create /', $read('calls.log')))), 'those the error does not name are copied');
same(array(array('warning: 2 of 2 datasets copied to backup. Not every dataset could be read. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array("- Not every dataset could be read: cannot open 'tank/bad': Input/output error")), $notices(),
	'and the run says what failed');

// Nor where Replicate Every Dataset copies it since the run read the schedules: tank/data's Replication None removed, the copy waits.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/data/sub\tfilesystem", "backup\tfilesystem", "backup/tank\tfilesystem"));
$then = zfsmScheduleRead(json_encode(array(array('keep' => 1) + $every, array('id' => 'dddd0000', 'dataset' => 'tank/data', 'dest' => '/', 'every' => 'none') + $every, $under)))['valid'];
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every, $under)));
$reset();
same(array(array('Scheduled copies not made: '.'Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses: a name may hold only letters, digits, spaces and _ . : -, and with its dataset and @ be up to 255 long', true), array()), array(zfsmScheduleCopiesMade($then['cccc0000'], $then, array('snap_pattern' => 'Y/m/d-His') + $cfg, $t + 43200, ZFSM_SCHEDULE_WAIT),
	array_values(preg_grep('/^(snapshot|send|create) /', $read('calls.log')))), 'a run whose new snapshots ZFS refuses the names of copies nothing, and says why');
$reset();
zfsmScheduleCopiesMade($then['cccc0000'], $then, $cfg, $t + 43200, ZFSM_SCHEDULE_WAIT);
same(array(array(), array()), array(preg_grep('~^backup/tank/~', $datasets()), preg_grep('/^create /', $read('calls.log'))), 'no holder where a schedule saved since copies');
file_put_contents(zfsmScheduleFile(), '{');
$placed = array();
same(null, zfsmScheduleCopiesPlace('backup/', 'backup/tank/data/sub', array(), $placed, $cfg), 'nor where the schedules saved could not be read');

// One the schedules saved since the run read them no longer copy there is left out and not counted: tank/data set to None, the
// schedule removed, its Copy Under moved; with the schedules not read, the run stops there and says why.
$then = zfsmScheduleRead(json_encode(array(array('keep' => 1) + $every)))['valid'];
$midrun = function($saved) use ($then, $id, $cfg, $t, $reset, $pool, $datasets) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem"));
	$pool('marks', array());
	file_put_contents(zfsmScheduleFile(), $saved);
	$reset();
	return array(zfsmScheduleCopiesMade($then[$id], $then, $cfg, $t + 46800, ZFSM_SCHEDULE_WAIT), array_values(preg_grep('~^backup/~', $datasets())));
};
$ran = function($made, $copies) { return array(array('Scheduled copies under backup: '.$made.' dataset(s) copied', false, false, array($made.' datasets copied to backup', array())), $copies); };
$unread_jobs = 'tank/data and the datasets after it were not copied: '.zfsmScheduleFile().' could not be read as a list of schedules. No schedule runs until it is fixed or removed';
same(array($ran('0 of 0', array()), $ran('0 of 0', array()), $ran('0 of 0', array()),
	array(array('Scheduled copies under backup: 0 of 1 dataset(s) copied. '.$unread_jobs, true, false, array('0 of 1 datasets copied to backup. Not copied: tank/data', array($unread_jobs))), array())),
	array($midrun(json_encode(array(array('keep' => 1) + $every, array('id' => 'dddd0000', 'dataset' => 'tank/data', 'dest' => '/', 'every' => 'none') + $every))),
	$midrun('[]'), $midrun(json_encode(array(array('keep' => 1, 'dest' => 'usb/') + $every))), $midrun('{')), 'a run leaves out one the schedules saved since no longer copy there');
// Each copy keeps as many as its Keep saved when it starts, not when the run read it: tank/data's two older snapshots for these copies.
$older = array("tank/data@a\t11\t100", "tank/data@b\t12\t200");
$pruned = function($keep) use ($then, $id, $cfg, $t, $reset, $pool, $read, $every, $older) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem"));
	$pool('marks', $older);
	$pool('props', array_merge($read('pool/props'), array("tank/data@a\t".ZFSM_KEEP_TAG."\t".zfsmKeepTag('', 'backup/'), "tank/data@b\t".ZFSM_KEEP_TAG."\t".zfsmKeepTag('', 'backup/'))));
	file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => $keep) + $every)));
	$reset();
	zfsmScheduleCopiesMade($then[$id], $then, $cfg, $t + 50400, ZFSM_SCHEDULE_WAIT);
	return array_values(array_intersect($older, $read('pool/marks')));
};
same(array(array(), $older), array($pruned(1), $pruned(3)), 'a copy keeps as many as its Keep saved now: 1 removes both, 3 keeps both');
// Its copy already holding them: they go there too, unless Copy Keeps, as saved now, keeps all.
$copied = function($copy_keeps) use ($then, $id, $cfg, $t, $reset, $pool, $read, $every, $older) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem", "backup/tank\tfilesystem", "backup/tank/data\tfilesystem"));
	$pool('marks', array_merge($older, array("backup/tank/data@a\t11\t300", "backup/tank/data@b\t12\t400")));
	$pool('props', array_merge($read('pool/props'), array("tank/data@a\t".ZFSM_KEEP_TAG."\t".zfsmKeepTag('', 'backup/'), "tank/data@b\t".ZFSM_KEEP_TAG."\t".zfsmKeepTag('', 'backup/'))));
	file_put_contents(zfsmScheduleFile(), json_encode(array(zfsmScheduleCopyKeepsSet(array('keep' => 1) + $every, $copy_keeps))));
	$reset();
	zfsmScheduleCopiesMade($then[$id], $then, $cfg, $t + 54000, ZFSM_SCHEDULE_WAIT);
	return array(array_values(array_intersect($older, $read('pool/marks'))), count(preg_grep('~^backup/tank/data@[ab]\t~', $read('pool/marks'))), count(preg_grep('~^backup/tank/data@~', $read('pool/marks'))));
};
same(array(array(array(), 0, 1), array(array(), 2, 3)), array($copied(null), $copied(0)), 'its copy loses both with its source, or keeps them with Copy Keeps all, beside the one just sent');

// Sydney's clock goes back at 16:00 UTC on 3 April 2027, so it shows 02:30:01 twice: before the change a taken name is a problem
// as ever; after it, cron's run then leaves out each dataset with the name, and one a second later copies them.
$zone = date_default_timezone_get();
date_default_timezone_set('Australia/Sydney');
$local = array('snap_utc' => 0) + $cfg;
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
file_put_contents(zfsmScheduleFile(), json_encode(array(array('keep' => 1) + $every)));
@unlink(zfsmScheduleStateFile($id));
$reset();
same(array(0, 1, array('warning: ZFS Replication')), array(zfsmScheduleRun($id, $local, 1806766201), zfsmScheduleRun($id, $local, 1806766201), $read('notify.log')),
	'the run at 02:30:01, and one then again: its names taken, a problem as ever');
$reset();
same(array(0, 0, array(), 1), array(zfsmScheduleRun($id, $local, 1806769801), count(preg_grep('/^send -P -v -L /', $read('calls.log'))), $read('notify-detail.log'),
	$logged('/ Schedule '.$id.': Scheduled copies under backup: 0 of 0 dataset\(s\) copied\. Left out, as each has a snapshot of the name this run gives, from before the clock went back \(tank\/data\)$/')),
	'the one cron starts at 02:30:01 after the change copies none, notifies nothing (not that it works again), and says why');
// One that left out the rest of what it read but could not read tank/bad warns as ever; one after it that copies tank/new, made in
// between, works again.
$made = $read('pool/datasets');
$pool('datasets', array_merge($made, array("tank/bad\tfilesystem")));
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_COVER_FAIL=tank/bad');
same(array(1, array(array('warning: 0 of 0 datasets copied to backup. Not every dataset could be read. Skipped: tank/data. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/data)',
		"- Not every dataset could be read: cannot open 'tank/bad': Input/output error"))),
	array(zfsmScheduleRun($id, $local, 1806769801), $notices()), 'one cron starts then with tank/bad unreadable warns');
putenv('ZFSM_TEST_COVER_FAIL');
$pool('datasets', array_merge($made, array("tank/new\tfilesystem")));
$reset();
same(array(0, 1, array(array('normal: 1 of 1 datasets copied to backup. Skipped: tank/data. It works again after 1 run(s) with a problem.'), array('- Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/data)'))),
	array(zfsmScheduleRun($id, $local, 1806769801), count(preg_grep('/^send -P -v -L /', $read('calls.log'))), $notices()),
	'and one then that copies tank/new works again');
$reset();
same(array(0, 2), array(zfsmScheduleRun($id, $local, 1806769802), count(preg_grep('/^send -P -v -L /', $read('calls.log')))), 'one a second later copies both');
date_default_timezone_set($zone);
// A run that can't read whether a dataset is still there, as it makes the dataset to hold its copy: it was not copied.
$pool('datasets', array("tank\tfilesystem", "tank/gone\tfilesystem", "backup\tfilesystem"));
$pool('marks', array());
@unlink(zfsmScheduleStateFile($id));
$reset();
putenv('ZFSM_TEST_LIST_FAIL=tank/gone');
same(array(1, array(array('warning: 0 of 1 datasets copied to backup. Not copied: tank/gone. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- tank/gone: whether it is still there could not be read, so it was not copied')), array('tank', 'tank/gone', 'backup')),
	array(zfsmScheduleRun($id, $cfg, 1806780000), $notices(), $datasets()), 'a run that can\'t read whether a dataset is there does not copy it');
putenv('ZFSM_TEST_LIST_FAIL');
same('warning: '.$wiki.'scheduled-copies', $linked(), 'with its View link');

// A dataset's own copies, of one Sanoid snapshots: the one below waits for its copy after Take Over, and the run says so.
$fresh();
$san = array('id' => 'dddd0000', 'dataset' => 'tank/san', 'minute' => 0) + $every;
file_put_contents(zfsmScheduleFile(), json_encode(array($san)));
@unlink(zfsmScheduleStateFile('dddd0000'));
$reset();
same(array(1, '- Not copied yet, because the copy of the dataset above each is missing (tank/san/kid); waiting for Take Over: tank/san'),
	array(zfsmScheduleRun('dddd0000', $cfg, 1806783600), $notices()[1][0] ?? ''), 'the run names the dataset whose Take Over the one below waits for');
// A Replicate repeat of tank/san to the same copy: it still names tank/san.
$repeat = array('id' => 'dddd0001', 'dataset' => 'tank/san', 'dest' => 'backup/tank/san', 'server' => '', 'every' => 'hourly', 'minute' => 15, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
file_put_contents(zfsmScheduleFile(), json_encode(array($san, $repeat)));
same(array('dddd0000', 'dddd0001'), array_keys(zfsmScheduleRead()['valid']), 'both saved');
@unlink(zfsmScheduleStateFile('dddd0000'));
$reset();
same(array(1, '- Not copied yet, because the copy of the dataset above each is missing (tank/san/kid); waiting for Take Over: tank/san'),
	array(zfsmScheduleRun('dddd0000', $cfg, 1806787200), $notices()[1][0] ?? ''), 'and with a repeat to the same copy');

echo "schedule copies tests passed\n";
