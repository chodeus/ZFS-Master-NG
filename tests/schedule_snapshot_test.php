<?php
// Snapshot schedules (include/ZFSMScheduleSnapshot.php, ZFSMScheduleCover.php), Snapshot Every Dataset and a dataset's own, through the real store, cron
// file, runs and Keep, with the fake zfs's small pool (ZFSM_TEST_REPL_DIR) and Unraid's crontab rebuild faked under $GLOBALS['zfsm_root'].

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedule_rows.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-snapsched-'.getmypid().'-'.bin2hex(random_bytes(4));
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
// What the notifications said: their short texts, and the lines of their messages, their breaks typed \n; whether the log has a line, its quotes as ?.
$notices = function() use ($read) { return array($read('notify-detail.log'), array_values(array_filter(explode('\n', implode('\n', $read('notify-message.log'))), 'strlen'))); };
$in_log = function($text) { return preg_match('/ Schedule [0-9a-f]{8}: '.preg_quote(str_replace("'", '?', $text), '/').'$/m', (string)file_get_contents(zfsmLogFile())); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'notify-message.log', 'calls.log', 'cron.log') as $name) @unlink($work.'/'.$name); };
require_once __DIR__.'/fixtures/schedules_stored.php';
$stored = 'zfsmTestStored';
$snaps = function($dataset) { return array_column(zfsmKeepSnapshots($dataset) ?? array(), 'tag', 'name'); };
$takes = function() use ($read) { return array_values(preg_grep('/^snapshot /', $read('calls.log'))); };
$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$name = function($now) use ($cfg) { return zfsmNewSnapshotName($cfg, $now); };
$script = '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php';
// Two pools: a received copy (read-only), Docker's layer (legacy) and a volume beside plain filesystems.
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/docker\tfilesystem", "tank/docker/0a1b\tfilesystem", "tank/vm\tvolume", "backup\tfilesystem", "backup/copy\tfilesystem", "backup/media\tfilesystem"));
$pool('marks', array("tank/data@a\t11\t10", "tank/data@b\t12\t20"));
$pool('props', array("tank/docker/0a1b\tmountpoint\tlegacy", "backup/copy\treadonly\ton"));
$pool('holds', array());
$copy = array('id' => 'ffff0000', 'dataset' => 'tank/data', 'dest' => 'backup/data', 'server' => '', 'every' => 'hourly', 'minute' => 15, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);

// The record: no copy or server; dataset '' is the default, else a dataset's own, which alone can be None. A Repeat that is no text
// is no record, and None no copy's.
$every = array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 2);
$records = array($every, array('dataset' => 'tank/data') + $every, array('dataset' => 'tank/data', 'every' => 'none') + $every, array('server' => 'nas') + $every,
	array('every' => 'none') + $every, array('dataset' => 'tank/bad name!') + $every, array('every' => array('hourly')) + $every, $copy, array('every' => 'none') + $copy);
same(array(true, true, true, false, false, false, false, true, false), array_map('zfsmScheduleValid', $records), 'which records are snapshot schedules');
$notes = array(array('note' => 'Hourly auto') + $every, array('note' => "two\nlines") + $every, array('note' => str_repeat("\u{1F4BE}", 255)) + $every, array('note' => 'x') + $copy,
	array('note' => '') + $every, array('note' => ' x') + $every, array('note' => "a\tb") + $every, array('note' => str_repeat('x', 256)) + $every, array('note' => 5) + $every, array('note' => null) + $every);
same(array(true, true, true, false, false, false, false, false, false, false), array_map('zfsmScheduleValid', $notes), 'a note only on a snapshot schedule, as Save makes it: trimmed text zfs takes');
same(array(array('tank' => array('tank/data', 'tank/docker', 'tank/vm'), 'backup' => array('backup/media')), ''), zfsmScheduleCovered(zfsmScheduleCoverRead(array(), 30), $every, array($every)),
	'it covers every dataset but read-only and legacy ones and each pool\'s own, by pool');
$pool_own = array('id' => '0a1b2c3e', 'dataset' => 'tank') + $every;
same(array(array('tank' => array('tank', 'tank/data', 'tank/docker', 'tank/vm')), ''), zfsmScheduleCovered(zfsmScheduleCoverRead(array(), 30), $pool_own, array($every, $pool_own)),
	'a pool\'s own dataset with a schedule of its own is taken, and those below it');
same(array('Snapshot Every Dataset, which leaves out a pool\'s own dataset: no scheduled snapshots', 'the snapshot schedule of tank, every hour at :30; it keeps the newest 2 of each dataset\'s scheduled snapshots'),
	array(zfsmScheduleFollowedText($every, 'tank'), zfsmScheduleFollowedText($pool_own, 'tank')), 'what the Default says on a pool\'s own dataset');

// Off with none saves none; Settings shows Off.
same(array('saved' => true, 'why' => '', 'said' => 'Snapshot Every Dataset is off; the snapshots it took stay'), zfsmScheduleSnapshotSave('', 'off', '', '', 0, $cfg), 'off with none');
same(array(array(), 'off'), array($stored(), zfsmScheduleShown()['every']), 'saves no record');
// Saved again every hour: its id and minute stay, though another minute is free.
zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg);
$first = array_values($stored())[0];
$again = array_map(function() use ($cfg, $stored) { zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg); return array_values($stored()); }, range(1, 3));
same(array_fill(0, 3, array($first)), $again, 'its id and minute stay');
// A note is saved trimmed, and Settings shows it; one zfs can't take saves nothing; an empty one is none, as before notes.
same('', zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg, 1, array(), " Hourly auto \n")['why'], 'saved with a note');
same(array($first, 'Hourly auto', 'Hourly auto'), array(array_diff_key(array_values($stored())[0], array('note' => 0)), array_values($stored())[0]['note'] ?? null, zfsmScheduleShown()['note'] ?? null),
	'trimmed, on its record, and in Settings');
same(array('Nothing was saved: under Note, write the note as plain text, with no tabs or other control characters', 'Nothing was saved: under Note, keep the note to 255 characters or fewer'),
	array_map(function($note) use ($cfg) { return zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg, 1, array(), $note)['why']; }, array("before\tafter", str_repeat('x', 256))), 'a note zfs can\'t take is refused');
same('Hourly auto', array_values($stored())[0]['note'] ?? null, 'and the note it had stays');
zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg, 1, array(), '  ');
same(array($first), array_values($stored()), 'an empty note is none');

// Every hour: at the one minute no copy schedule takes, as the copy's would clash; nothing is taken on saving.
$copies = array_map(function($minute) use ($copy) { return array('id' => sprintf('%08x', $minute + 1), 'minute' => $minute, 'dest' => 'backup/c'.$minute) + $copy; }, array_diff(range(0, 59), array(30)));
file_put_contents(zfsmScheduleFile(), json_encode(array_merge($copies, array(array('id' => 'zz')))));
$reset();
$saved = zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, $cfg);
// From the records, not the keys: PHP makes an all-digit id such as 12345678 an int key.
$id = array_values(array_filter(array_column(zfsmScheduleRead()['valid'], 'id'), function($id) use ($copies) { return !in_array($id, array_column($copies, 'id'), true); }))[0];
same(array('saved' => true, 'why' => '', 'said' => 'Saved: a snapshot of each of 4 dataset(s) every hour at :30; it keeps the newest 2 of each dataset\'s scheduled snapshots'), $saved, 'saved at the minute left free');
same(array_replace($every, array('id' => $id)), zfsmScheduleRead()['valid'][$id], 'as the record');
same(array(array('id' => 'zz'), array('ran'), array()), array(array_slice($stored(), -1)[0], $read('cron.log'), $takes()), 'a record it can\'t use stays; the crontab is rebuilt; nothing is taken');
same(1, substr_count((string)file_get_contents(zfsmScheduleCronFile()), "30 * * * * $script run $id &> /dev/null\n"), 'its cron line');
same(array(array(array('What', 'Dataset', 'Copy To', 'When', 'Last Run', 'Keep', '')), array(array('Snapshots', 'Every dataset', '', 'every hour at :30', 'Not since the server started', 'the newest 2', '[Run Now] [Edit]'))),
	array(zfsmTestScheduleRows(zfsmSchedulesHtml($cfg), 'thead'), zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'Every dataset')), 'Settings lists it first, with no Remove: its own row turns it off');
// A copy schedule can't take its minute now, nor start then.
$but31 = array_filter(zfsmScheduleRead()['valid'], function($job) { return $job['minute'] !== 31; });
same(array(31), array_values(array_unique(array_map(function() use ($but31, $copy) { return zfsmScheduleFreeMinute($but31, array('dest' => 'backup/new') + $copy); }, range(1, 20)))), 'an hourly copy\'s minute is never the snapshot schedule\'s');
same('Snapshot Every Dataset (every hour at :30) starts then too; pick another time', zfsmScheduleSame(zfsmScheduleRead()['valid'], array('every' => 'days', 'minute' => 30, 'hour' => 4, 'dest' => 'backup/new') + $copy), 'nor a copy at that minute');

// On a cron line, in place: said with its next run, its numbers in the cron file, its line in Settings.
$from = time();
$said = zfsmScheduleSnapshotSave('', 'cron', ' 30  */6 * * *', '', 2, $cfg)['said'];
$nextAt = function($at, $now) { return date(date('Y', $at) === date('Y', $now) ? 'D j M H:i' : 'D j M Y H:i', $at); };
$next = function($now) use ($nextAt) { return 'Saved: a snapshot of each of 4 dataset(s) on the cron line 30 */6 * * *, next at '.$nextAt(zfsmScheduleNext(array('every' => 'cron', 'cron' => '30 */6 * * *'), $now), $now).'; it keeps the newest 2 of each dataset\'s scheduled snapshots'; };
same(array(true, array('every' => 'cron', 'minute' => 0, 'hour' => 0, 'cron' => '30 */6 * * *'), 1, array(array('Snapshots', 'Every dataset', '', 'on the cron line 30 */6 * * *', 'Not since the server started', 'the newest 2', '[Run Now] [Edit]'))),
	array(in_array($said, array($next($from), $next(time())), true), array_intersect_key(zfsmScheduleRead()['valid'][$id], array_flip(array('every', 'minute', 'hour', 'cron'))),
		substr_count((string)file_get_contents(zfsmScheduleCronFile()), "30 0,6,12,18 * * * $script run $id &> /dev/null\n"),
		zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'Every dataset')),
	'on a cron line, in place: '.$said);
touch($work.'/cron-fail');
$failed = zfsmScheduleSnapshotSave('', 'cron', '30 */6 * * *', '', 2, $cfg);
unlink($work.'/cron-fail');
same(array(true, 1, 0), array($failed['saved'], preg_match('/^The schedules were saved, but Unraid\'s crontab could not be rebuilt /', $failed['why']), strpos($failed['said'], 'Saved: a snapshot of each of 4 dataset(s) on the cron line 30 */6 * * *; it keeps')),
	'saved while the crontab can\'t be rebuilt: no next run is said: '.$failed['said']);

// When the array starts, in place: no line in the cron file, nor a next run, and a copy of a dataset it takes then is refused.
same(array('Saved: a snapshot of each of 4 dataset(s) when the array starts; it keeps the newest 2 of each dataset\'s scheduled snapshots', array('every' => 'start', 'minute' => 0, 'hour' => 0), 0,
	array(array('Snapshots', 'Every dataset', '', 'when the array starts', 'Not since the server started', 'the newest 2', '[Run Now] [Edit]')), 'Snapshot Every Dataset (when the array starts) starts then too; pick another Repeat for one of them', ''),
	array(zfsmScheduleSnapshotSave('', 'start', '', '', 2, $cfg)['said'], array_intersect_key(zfsmScheduleRead()['valid'][$id], array_flip(array('every', 'minute', 'hour', 'cron'))),
		substr_count((string)@file_get_contents(zfsmScheduleCronFile()), " run $id "), zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), 'Every dataset'),
		zfsmScheduleSame(zfsmScheduleRead()['valid'], array('every' => 'start', 'dest' => 'backup/new') + $copy), zfsmScheduleSame(zfsmScheduleRead()['valid'], array('every' => 'days', 'minute' => 30, 'hour' => 4, 'dest' => 'backup/new') + $copy)),
	'when the array starts, in place; a copy at :30, refused beside every hour at :30 above, is not now');

// Saved again, in place: its id and minute stay, and Keep changes.
same('Saved: a snapshot of each of 4 dataset(s) every hour at :30; it keeps all it takes', zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg)['said'], 'Keep changes in place');
same(array_replace($every, array('id' => $id, 'keep' => 0)), zfsmScheduleRead()['valid'][$id], 'the same record');
same(array(60, 'hourly'), array(count(zfsmScheduleRead()['valid']), zfsmScheduleShown()['every']), 'no second one, and Settings shows it');
same(array(3, 0), array(zfsmScheduleShown()['hour'], zfsmScheduleShown()['minute']), 'with Starts At at Off\'s 03:00, not the :30 it runs at');
// At a time a copy starts: refused, the copy named; the record stays as it was.
file_put_contents(zfsmScheduleFile(), json_encode(array(array_replace($copy, array('id' => '0b0b0b0b', 'every' => 'days', 'minute' => 7, 'hour' => 3)), array_replace($every, array('id' => $id)))));
$wrong = array(
	array('days', '03:07', '1', 2, 'Nothing was saved: the copy to backup/data (every day at 03:07) starts then too; pick another time'),
	array('weekly', '03:00', '1', 2, 'Nothing was saved: Repeat has no such choice now; reload the page and pick again'),
	array('days', '', '', -1, 'Nothing was saved: set the time it starts at; tick at least one day; under Snapshots to keep, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all'),
);
same(array_column($wrong, 4), array_map(function($try) use ($cfg) { return zfsmScheduleSnapshotSave('', $try[0], $try[1], $try[2], $try[3], $cfg)['why']; }, $wrong), 'what is wrong is said');
same(array_replace($every, array('id' => $id)), zfsmScheduleRead()['valid'][$id], 'and it stays as it was');
same(1, preg_match('/^Nothing was saved: Snapshots Pattern would give the run at .+ the same snapshot name as the run at .+; add the time to Snapshots Pattern$/D', zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, array('snap_pattern' => 'Ymd') + $cfg)['why']), 'a pattern that names two runs alike');
$slashed = array('snap_pattern' => 'Y/m/d-His') + $cfg;
$untaken = 'Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses: a name may hold only letters, digits, spaces and _ . : -, and with its dataset and @ be up to 255 long';
same('Nothing was saved: '.$untaken, zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, $slashed)['why'], 'and one ZFS refuses the names of');
same(array(true, true), array(zfsmScheduleSnapshotSave('tank/data', 'none', '', '', 0, $slashed)['saved'], zfsmScheduleSnapshotSave('tank/data', 'default', '', '', 0, $slashed)['saved']),
	'but a dataset\'s own None, and Default, save');
// On days of the week: the days in order, its own time.
same('Saved: a snapshot of each of 4 dataset(s) every Monday and Saturday at 04:00; it keeps the newest 3 of each dataset\'s scheduled snapshots', zfsmScheduleSnapshotSave('', 'days', '04:00', '6,1', 3, $cfg)['said'], 'on days');
same(array_replace($every, array('id' => $id, 'every' => 'days', 'minute' => 0, 'hour' => 4, 'days' => array(1, 6), 'keep' => 3)), zfsmScheduleRead()['valid'][$id], 'saved so');
same(1, substr_count((string)file_get_contents(zfsmScheduleCronFile()), "0 4 * * 1,6 $script run $id &> /dev/null\n"), 'its cron line');
$shown = zfsmScheduleShown();
same(array('days', 4, 0, array(1, 6)), array($shown['every'], $shown['hour'], $shown['minute'], $shown['days']), 'and Settings shows its time and days');
same(true, zfsmScheduleSnapshotSave('', 'cron', '5 4 15 * *', '', 3, $cfg)['saved'], 'Monthly saves, as the line the page sends');
$shown = zfsmScheduleShown();
same(array('monthly', 4, 5, 15), array($shown['every'], $shown['hour'], $shown['minute'], $shown['date']), 'and Settings shows Monthly with its day and time');
same(1, substr_count((string)file_get_contents(zfsmScheduleCronFile()), "5 4 15 * * $script run $id &> /dev/null\n"), 'its cron line');
file_put_contents(zfsmScheduleFile(), json_encode(array(array_replace($every, array('id' => $id)))));

// A run: one command per pool, every snapshot tagged, and only logged.
$reset();
$t = 1800000000;
same(0, zfsmScheduleRun($id, $cfg, $t), 'a run works');
$n = $name($t);
same(array("snapshot -o zfs.master:schedule=snapshots tank/data@$n tank/docker@$n tank/vm@$n", "snapshot -o zfs.master:schedule=snapshots backup/media@$n"), $takes(), 'one command per pool, none for read-only or legacy');
same(array('tank/data@a' => '-', 'tank/data@b' => '-', "tank/data@$n" => 'snapshots'), $snaps('tank/data'), 'tagged');
same(array(array(), 1), array($read('notify-detail.log'), preg_match('/ Schedule '.$id.': Scheduled snapshots of 4 of 4 dataset\(s\) taken$/m', (string)file_get_contents(zfsmLogFile()))), 'logged, not notified');

// Sydney's clock goes back at 16:00 UTC on 4 April 2026, so it shows 02:30:01 twice: before the change a taken name is a problem
// as ever; after it, cron's run then leaves out each dataset with the name, and one a second later takes them all.
$zone = date_default_timezone_get();
date_default_timezone_set('Australia/Sydney');
$local = array('snap_utc' => 0) + $cfg;
$reset();
same(array(0, 1, array('warning: ZFS Snapshot')), array(zfsmScheduleRun($id, $local, 1775316601), zfsmScheduleRun($id, $local, 1775316601), $read('notify.log')),
	'the run at 02:30:01, and one then again: its names taken, a problem as ever');
$reset();
same(array(0, array(), array(), 1), array(zfsmScheduleRun($id, $local, 1775320201), $takes(), $read('notify-detail.log'),
	preg_match('/ Schedule '.$id.': Scheduled snapshots of 0 of 0 dataset\(s\) taken\. Left out, as each has a snapshot of the name this run gives, from before the clock went back \(tank\/data, tank\/docker, tank\/vm, and 1 more\)$/m', (string)file_get_contents(zfsmLogFile()))),
	'the one cron starts at 02:30:01 after the change takes nothing, notifies nothing (not that it works again), and logs why');
// One that left out the rest of what it read but could not read tank/vm warns as ever; one after it that takes backup/media, its snapshot
// destroyed in between, works again.
$again = zfsmNewSnapshotName($local, 1775316601);
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_COVER_FAIL=tank/vm');
same(array(1, array(array('warning: Scheduled snapshots of 0 of 0 datasets taken. Not every dataset could be read. Skipped: tank/data and 2 more. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'),
	array('- Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/data, tank/docker, backup/media)', '- Not every dataset could be read: cannot open \'tank/vm\': Input/output error'))),
	array(zfsmScheduleRun($id, $local, 1775320201), $notices()), 'one cron starts then with tank/vm unreadable warns');
putenv('ZFSM_TEST_COVER_FAIL');
$pool('marks', array_values(preg_grep('/^backup\/media@'.$again.'\t/', $read('pool/marks'), PREG_GREP_INVERT)));
$reset();
same(array(0, array("snapshot -o zfs.master:schedule=snapshots backup/media@$again"), array(array('normal: Scheduled snapshots of 1 of 1 datasets taken. Skipped: tank/data and 2 more. It works again after 1 run(s) with a problem.'),
	array('- Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/data, tank/docker, tank/vm)'))),
	array(zfsmScheduleRun($id, $local, 1775320201), $takes(), $notices()),
	'and one then that takes backup/media works again');
$reset();
same(array(0, 2), array(zfsmScheduleRun($id, $local, 1775320202), count($takes())), 'one cron starts a second later takes them');
date_default_timezone_set($zone);

// A pool whose command fails: one at a time, the rest taken, and the one that can't be named; notified once.
$reset();
putenv('ZFSM_TEST_SNAP_FAIL=tank/data');
same(1, zfsmScheduleRun($id, $cfg, $t + 3600), 'a run with a problem');
putenv('ZFSM_TEST_SNAP_FAIL');
$n = $name($t + 3600);
same(5, count($takes()), 'the pool\'s command, then each of its datasets, and the other pool\'s');
$all = function() { return array_merge(...array_map(function($dataset) { return array_keys(zfsmKeepSnapshots($dataset) ? array_column(zfsmKeepSnapshots($dataset), 'tag', 'name') : array()); }, array('tank', 'tank/data', 'tank/docker', 'tank/vm', 'backup/media'))); };
same(array("tank/docker@$n", "tank/vm@$n", "backup/media@$n"), array_values(preg_grep('/@'.preg_quote($n, '/').'$/', $all())), 'the rest are taken');
same(array(array('warning: ZFS Snapshot'), array(array('warning: Scheduled snapshots of 3 of 4 datasets taken. Not taken: tank/data. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'),
	array("- Could not take tank/data@$n (cannot create snapshot 'tank/data@$n': out of space)"))), array($read('notify.log'), $notices()), 'notified, naming it, then why on a line of its own');
same(1, $in_log("Scheduled snapshots of 3 of 4 dataset(s) taken. Could not take tank/data@$n (cannot create snapshot 'tank/data@$n': out of space)"), 'and logged on one');
// A name too long after one dataset: that one is not sent, the rest go in one command; with none left, no command. The pool is put back.
$reset();
$kept = array_map(function($file) use ($work) { return file_get_contents($work.'/pool/'.$file); }, array('marks' => 'marks', 'props' => 'props'));
$long = 'tank/'.str_repeat('d', 240);
$m = $name($t + 5400);
same(array(array(array('tank'), array("$long@$m (with its dataset and @ a name may be up to 255 long)")), array("snapshot -o zfs.master:schedule=snapshots tank@$m")),
	array(zfsmScheduleSnapshotTake(array('tank', $long), $m), $takes()), 'a dataset the name is too long after is said, the rest taken at one moment');
same(array(array(array(), array("$long@$m (with its dataset and @ a name may be up to 255 long)")), array("snapshot -o zfs.master:schedule=snapshots tank@$m")),
	array(zfsmScheduleSnapshotTake(array($long), $m), $takes()), 'and alone, nothing is sent');
putenv('ZFSM_TEST_SNAP_FAIL=tank/data');
$m = $name($t + 6000);
same(array(array('tank'), array("$long@$m (with its dataset and @ a name may be up to 255 long)", "tank/data@$m (cannot create snapshot 'tank/data@$m': out of space)")),
	zfsmScheduleSnapshotTake(array('tank', 'tank/data', $long), $m), 'one at a time after a failed command, it is still said');
putenv('ZFSM_TEST_SNAP_FAIL');
foreach ($kept as $file => $text) file_put_contents($work.'/pool/'.$file, $text);
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 7200), 'the next run works');
same(array(array('normal: Scheduled snapshots of 4 of 4 datasets taken. It works again after 1 run(s) with a problem.'), array()), $notices(), 'and says so, with no lines');

// A run while the one before still goes: none taken; only logged until an hour of clock minutes from that one's start, then notified. One whose lock can't be opened says so.
$own_lock = zfsmJobDir('schedule').'/'.$id.'.lock';
$held = zfsmJobLock($own_lock);
same(true, is_resource($held), 'a run lets go of its lock');
$skipped = function() use ($id) { return preg_match_all('/ Schedule '.$id.': Scheduled snapshots not taken: the run before is still going$/m', (string)file_get_contents(zfsmLogFile())); };
$own_start = $t + 9000;
foreach (array('5 seconds' => 5, '59 minutes and 59 seconds' => 3599) as $when => $after) {
	$reset();
	$logged_before = $skipped();
	touch($own_lock, $own_start);
	same(array(0, array(), array(), 0, $logged_before + 1), array(zfsmScheduleRun($id, $cfg, $own_start + $after), $takes(), $read('notify.log'), zfsmScheduleFailures($id), $skipped()),
		'a run '.$when.' after the one before started takes none, notifies and counts nothing, and logs why');
}
$reset();
touch($own_lock, $own_start + 50);
same(1, zfsmScheduleRun($id, $cfg, $own_start + 3605), 'a run 60 clock minutes after the one before started, 3555 seconds on');
zfsmJobUnlock($held);
same(array(array(), array('warning: Scheduled snapshots not taken: the run before is still going, 1 hour(s) after it started. This run was skipped. Later problems of this schedule are only logged until a run works again; Run Now still notifies.')),
	array($takes(), $read('notify-detail.log')), 'takes none, and says why');
same('warning: '.$wiki.'the-run-before-is-still-going', $linked(), 'with its View link');
// A probe's shared lock (zfsmJobRunning, from Run Now or a name check: zfsmScheduleNameTaker) as cron's run starts: the run waits it out.
// A try whose probe let go before the run (a slow CI runner) is not counted: up to 5 tries, and one must meet the probe.
$met = false;
for ($try = 0; $try < 5 && !$met; $try++) {
	$probe = proc_open(array(PHP_BINARY, '-r', '$f = fopen($argv[1], "c"); flock($f, LOCK_SH); echo "held\n"; usleep(300000); flock($f, LOCK_UN);', '--', $own_lock), array(1 => array('pipe', 'w')), $pipes);
	same("held\n", fgets($pipes[1]), 'the probe holds the lock');
	// The same try as the run's first (zfsmJobLock), just before it: it fails only while the probe still holds the lock.
	$check = fopen($own_lock, 'c');
	$met = !flock($check, LOCK_EX | LOCK_NB);
	fclose($check);
	$ran = 0;
	$told = array();
	$locked = zfsmScheduleLockedRun(array('id' => $id), 'ZFS Snapshot', 'Scheduled snapshots not taken: ', function(...$said) use (&$told) { $told[] = $said; },
		function() use (&$ran) { $ran++; return 0; }, ZFSM_SCHEDULE_SNAPSHOT_GRACE, $own_start + 7300);
	fclose($pipes[1]);
	proc_close($probe);
	same(array(0, 1, array()), array($locked, $ran, $told), 'a run that meets a probe waits it out, still runs, and tells nothing of it');
}
same(true, $met, 'one of 5 tries met the probe');
$reset();
touch($work.'/plain-file');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/plain-file');
same(1, zfsmScheduleRun($id, $cfg, $t + 9000), 'a run whose lock file can\'t be opened');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
same(array(array(), array('warning: Scheduled snapshots not taken: the lock file could not be opened.')), array($takes(), $read('notify-detail.log')), 'takes none, and says why');

// Keep 2: only the snapshots it tagged count, the newest 2 of each stay; one held or cloned stays; a copy's tag never counts.
$copy_tag = zfsmKeepTag('', 'backup/data');
file_put_contents($work.'/pool/marks', "tank/data@c\t13\t30\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/data@c\tzfs.master:schedule\t$copy_tag\n", FILE_APPEND);
file_put_contents($work.'/pool/holds', "tank/vm@".$name($t + 3600)."\tkeep-me\n");
file_put_contents($work.'/pool/props', "tank/docker@".$name($t + 3600)."\tclones\ttank/clone\n", FILE_APPEND);
$reset();
same(0, zfsmScheduleRun($id, $cfg, $t + 10800), 'a run with Keep');
$keep_read = 'list -H -p -d 1 -t snapshot -o name,guid,createtxg,creation,userrefs,clones,zfs.master:schedule -s createtxg ';
same(array($keep_read.'tank/data tank/docker tank/vm', $keep_read.'backup/media'), array_values(preg_grep('/^list .*-t snapshot /', $read('calls.log'))), 'Keep reads only the datasets it took, one command per pool');
$tagged = function($dataset) use ($snaps) { return array_keys(array_filter($snaps($dataset), function($tag) { return $tag === 'snapshots'; })); };
same(array('tank/data@a', 'tank/data@b', 'tank/data@'.$name($t + 7200), 'tank/data@c', 'tank/data@'.$name($t + 10800)), array_keys($snaps('tank/data')), 'past the newest 2 go; by hand and the copy\'s stay');
same(array('tank/vm@'.$name($t + 3600), 'tank/vm@'.$name($t + 7200), 'tank/vm@'.$name($t + 10800)), $tagged('tank/vm'), 'a held one stays');
same(array('tank/docker@'.$name($t + 3600), 'tank/docker@'.$name($t + 7200), 'tank/docker@'.$name($t + 10800)), $tagged('tank/docker'), 'a cloned one stays');
same(array('backup/media@'.$name($t + 7200), 'backup/media@'.$name($t + 10800)), $tagged('backup/media'), 'and in the other pool');
same(array(), array_column(zfsmKeepSurplus('tank/data', 1, $copy_tag) ?? array(null), 'name'), 'a copy\'s Keep counts only its own');
// A pool whose snapshots can't be read keeps them: said and notified, the next run tries again.
$reset();
putenv('ZFSM_TEST_KEEP_LIST_FAIL=backup/media');
same(1, zfsmScheduleRun($id, $cfg, $t + 14400), 'a Keep that can\'t read a pool');
putenv('ZFSM_TEST_KEEP_LIST_FAIL');
$stay = 'Keep could not remove the snapshots of backup (they could not be read: cannot open \'backup/media\': Input/output error). They stay, and the next run tries again';
same(array(array('warning: Scheduled snapshots of 4 of 4 datasets taken. Keep could not remove: the snapshots of backup. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- '.$stay), 'warning: '.$wiki.'keep-could-not-remove-a-snapshot', 1),
	array_merge($notices(), array($linked(), $in_log('Scheduled snapshots of 4 of 4 dataset(s) taken. '.$stay))), 'says so, and links its section');
// Every part at once: each problem on a line of its own, up to five of each kind and how many more, before the rest.
same(array('Scheduled snapshots of 1 of 6 datasets (tank/a and below) taken. Not every dataset could be read. Not taken: tank/a and 5 more. Keep could not remove: tank/a/d@x and 1 more. Skipped: tank/a/e',
	array('The After command printed: no such container', 'tank/a is left out', 'Could not take tank/a/1@y (why)', 'Could not take tank/a/2@y (why)', 'Could not take tank/a/3@y (why)', 'Could not take tank/a/4@y (why)', 'and 1 more',
	'Keep could not remove tank/a/d@x (held). It stays, and the next run tries again', 'Keep could not remove the snapshots of tank (why). They stay, and the next run tries again', 'Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank/a/e)', 'Not every dataset could be read: why'), true),
	zfsmScheduleSnapshotNotice('Scheduled snapshots of 1 of 6 datasets (tank/a and below) taken', array('tank/a' => 'tank/a is left out'), array_map(function($n) { return "tank/a/$n@y (why)"; }, range(1, 5)),
		array('tank/a/d@x (held)', 'the snapshots of tank (why)'), array('tank/a/e'), 'why', array(array('The Before command failed (exit code 1)', '', false), array('The After command failed (exit code 1)', 'The After command printed: no such container', true))), 'each part a run can have');
// A text cut before the problem that has a section still links it, by its line.
zfsmScheduleNotice('ZFS Snapshot', zfsmNotifyText(str_repeat('word ', 120).$stay), 'warning', array('Short', array($stay)));
same('warning: '.$wiki.'keep-could-not-remove-a-snapshot', $linked(), 'a problem past the cut');
same(3, count($tagged('backup/media')), 'and removes none there');

// Datasets that can't be read: nothing taken, notified.
@unlink(zfsmScheduleStateFile($id));
$reset();
putenv('ZFSM_TEST_COVER_FAIL=1');
same(1, zfsmScheduleRun($id, $cfg, $t + 18000), 'a run that can\'t read the datasets');
putenv('ZFSM_TEST_COVER_FAIL');
same(array(array(), array('warning: Scheduled snapshots not taken: the datasets could not be read: cannot iterate filesystems: Input/output error. Later problems of this schedule are only logged until a run works again; Run Now still notifies.')),
	array($takes(), $read('notify-detail.log')), 'takes none, and says why');
same(array('saved' => true, 'why' => '', 'said' => 'Saved: a snapshot of each dataset every hour at :30; it keeps the newest 2 of each dataset\'s scheduled snapshots; not every dataset could be read: cannot iterate filesystems: Input/output error'),
	(function() use ($cfg) { putenv('ZFSM_TEST_COVER_FAIL=1'); $saved = zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, $cfg); putenv('ZFSM_TEST_COVER_FAIL'); return $saved; })(), 'a save says it could not count them');
putenv('ZFSM_TEST_COVER_FAIL=hang');
$began = microtime(true);
$saved = zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, $cfg, 1);
putenv('ZFSM_TEST_COVER_FAIL');
same(array(true, 'Saved: a snapshot of each dataset every hour at :30; it keeps the newest 2 of each dataset\'s scheduled snapshots; not every dataset could be read: zfs timed out', true),
	array($saved['saved'], $saved['said'], microtime(true) - $began < 10), 'a count that hangs stops at its limit');
// One dataset zfs can't read: the rest are taken and counted, and it is named.
$reset();
@unlink(zfsmScheduleStateFile($id));
putenv('ZFSM_TEST_COVER_FAIL=tank/vm');
same(1, zfsmScheduleRun($id, $cfg, $t + 21600), 'a run that can\'t read one dataset');
same('Saved: a snapshot of each of 3 dataset(s) every hour at :30; it keeps the newest 2 of each dataset\'s scheduled snapshots; not every dataset could be read: cannot open \'tank/vm\': Input/output error',
	zfsmScheduleSnapshotSave('', 'hourly', '', '', 2, $cfg)['said'], 'and a save counts the rest and names it');
putenv('ZFSM_TEST_COVER_FAIL');
$n = $name($t + 21600);
same(array("snapshot -o zfs.master:schedule=snapshots tank/data@$n tank/docker@$n", "snapshot -o zfs.master:schedule=snapshots backup/media@$n"), $takes(), 'takes the rest, every pool');
same(array(array('warning: Scheduled snapshots of 3 of 3 datasets taken. Not every dataset could be read. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array("- Not every dataset could be read: cannot open 'tank/vm': Input/output error")),
	$notices(), 'and says which it could not read');
// A read that hangs stops at its limit; a run with no dataset to take is logged only, so the last problem is not "worked again".
$job = zfsmScheduleRead()['valid'][$id];
putenv('ZFSM_TEST_COVER_FAIL=hang');
$began = microtime(true);
$ran = zfsmScheduleSnapshotRun($job, array($id => $job), $cfg, $t + 25200, zfsmScheduleNotifier($id), 1);
putenv('ZFSM_TEST_COVER_FAIL');
$logged = function($text) use ($id) { return preg_match('/ Schedule '.$id.': '.preg_quote($text, '/').'$/m', (string)file_get_contents(zfsmLogFile())); };
same(array(1, true, 1, 2), array($ran, microtime(true) - $began < 10, $logged('Scheduled snapshots not taken: the datasets could not be read: zfs timed out'), zfsmScheduleFailures($id)), 'a run whose read hangs');
$reset();
$listed = file_get_contents($work.'/pool/datasets');
$pool('datasets', array());
same(array(0, 1, array(), 2), array(zfsmScheduleRun($id, $cfg, $t + 28800), $logged('Scheduled snapshots not taken: no pool has a dataset it takes'), $read('notify-detail.log'), zfsmScheduleFailures($id)), 'a run with nothing to take');
file_put_contents($work.'/pool/datasets', $listed);
$reset();
same(array(1, 1, array()), array(zfsmScheduleRun($id, $slashed, $t + 32400), $logged('Scheduled snapshots not taken: '.$untaken), $takes()), 'a run whose names ZFS refuses takes none, and says why');

// Off: the record and its count go, the cron line too; the snapshots stay.
$reset();
$kept = $tagged('backup/media');
same(array('saved' => true, 'why' => '', 'said' => 'Snapshot Every Dataset is off; the snapshots it took stay'), zfsmScheduleSnapshotSave('', 'off', '', '', 0, $cfg), 'off');
same(array(array(), null, false, $kept, 2), array($stored(), is_file(zfsmScheduleCronFile()) ? file_get_contents(zfsmScheduleCronFile()) : null, is_file(zfsmScheduleStateFile($id)), $tagged('backup/media'), count($kept)), 'nothing left to run, the snapshots stay');

// A dataset's own (Main, Actions, Schedules): it and the datasets below it with none of their own follow it instead of the default.
$ran_as = function($id, $text) { return preg_match('/ Schedule '.$id.': '.preg_quote($text, '/').'$/m', (string)file_get_contents(zfsmLogFile())); };
$cron = function() { return (string)@file_get_contents(zfsmScheduleCronFile()); };
same(array('saved' => true, 'why' => '', 'said' => 'Saved: a snapshot of each of 1 dataset(s) (tank/data and below) every Monday at 05:00; it keeps the newest 1 of each dataset\'s scheduled snapshots'),
	zfsmScheduleSnapshotSave('tank/data', 'days', '05:00', '1', 1, $cfg), 'a dataset\'s own, counted');
$ids = array_column($stored(), 'id', 'dataset');
same(array_replace($every, array('id' => $ids['tank/data'], 'dataset' => 'tank/data', 'every' => 'days', 'minute' => 0, 'hour' => 5, 'days' => array(1), 'keep' => 1)), zfsmScheduleRead()['valid'][$ids['tank/data']], 'as its record');
same(array(1, 'off'), array(substr_count($cron(), "0 5 * * 1 $script run {$ids['tank/data']} &> /dev/null\n"), zfsmScheduleShown()['every']), 'its cron line; Snapshot Every Dataset stays Off');
// The default at the same time: two snapshot schedules never take one dataset's, so may share a minute.
same('Saved: a snapshot of each of 3 dataset(s) every Monday at 05:00; it keeps all it takes', zfsmScheduleSnapshotSave('', 'days', '05:00', '1', 0, $cfg)['said'], 'the default counts all but tank/data');
$ids = array_column($stored(), 'id', 'dataset');
$reset();
same(0, zfsmScheduleRun($ids[''], $cfg, $t + 32400), 'the default runs');
$n = $name($t + 32400);
same(array("snapshot -o zfs.master:schedule=snapshots tank/docker@$n tank/vm@$n", "snapshot -o zfs.master:schedule=snapshots backup/media@$n"), $takes(), 'and leaves out tank/data');
$reset();
$by_default = count($tagged('tank/data'));
same(0, zfsmScheduleRun($ids['tank/data'], $cfg, $t + 36000), 'the dataset\'s own runs');
$n = $name($t + 36000);
same(array(array("snapshot -o zfs.master:schedule=snapshots tank/data@$n"), true, array("tank/data@$n"), 1, array()),
	array($takes(), $by_default > 0, $tagged('tank/data'), $ran_as($ids['tank/data'], 'Scheduled snapshots of 1 of 1 dataset(s) (tank/data and below) taken'), $read('notify-detail.log')),
	'takes only it, keeps the newest 1 scheduled snapshot of it (those the default took too), logs it');

// None: tank/docker and below take none, and it has no cron line. One above with its own takes the rest under it.
same(array('saved' => true, 'why' => '', 'said' => 'Saved: no scheduled snapshots of tank/docker and below, but for datasets with their own; the snapshots taken stay'),
	zfsmScheduleSnapshotSave('tank/docker', 'none', '', '', 0, $cfg), 'None');
same('Saved: a snapshot of each of 2 dataset(s) (tank and below) every Tuesday at 06:00; it keeps all it takes', zfsmScheduleSnapshotSave('tank', 'days', '06:00', '2', 0, $cfg)['said'], 'one above, counting what follows it');
$ids = array_column($stored(), 'id', 'dataset');
same(array_replace($every, array('id' => $ids['tank/docker'], 'dataset' => 'tank/docker', 'every' => 'none', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0)), zfsmScheduleRead()['valid'][$ids['tank/docker']], 'None\'s record');
same(array(3, 0), array(substr_count($cron(), "$script run "), substr_count($cron(), $ids['tank/docker'])), 'no cron line for None');
$reset();
same(array(0, array()), array(zfsmScheduleRun($ids['tank/docker'], $cfg, $t + 39600), $takes()), 'a None run left in the crontab takes none');
same(1, preg_match('/ Schedule '.$ids['tank/docker'].' not started: it is None now$/m', (string)file_get_contents(zfsmLogFile())), 'and logs why');
$reset();
zfsmScheduleRun($ids['tank'], $cfg, $t + 43200);
zfsmScheduleRun($ids[''], $cfg, $t + 46800);
same(array('snapshot -o zfs.master:schedule=snapshots tank@'.$name($t + 43200).' tank/vm@'.$name($t + 43200), 'snapshot -o zfs.master:schedule=snapshots backup/media@'.$name($t + 46800)), $takes(), 'each dataset by the schedule it follows');

// Settings lists the default first, then by dataset, each with a Remove of its own but the default; the dialog starts at the dataset's
// own and says what Default follows. Last Run of the runs above is schedule_notify_test's: their dates say the year only until the clock reaches it.
array_map('unlink', glob(zfsmJobDir('schedule').'/*.last.json'));
$html = zfsmSchedulesHtml($cfg);
preg_match_all('/aria-label="Remove" data-id="([0-9a-f]{8})"/', $html, $removes);
same(array(array(array('Snapshots', 'Every dataset', '', 'every Monday at 05:00', 'Not since the server started', 'all', '[Run Now] [Edit]'), array('Snapshots', 'tank and below', '', 'every Tuesday at 06:00', 'Not since the server started', 'all', '[Run Now] [Edit] [Remove]'),
	array('Snapshots', 'tank/data and below', '', 'every Monday at 05:00', 'Not since the server started', 'the newest 1', '[Run Now] [Edit] [Remove]'), array('No snapshots', 'tank/docker and below', '', '', '', '', '[Edit] [Remove]')),
	array($ids['tank'], $ids['tank/data'], $ids['tank/docker'])), array(zfsmTestScheduleRows($html), $removes[1]), 'Settings\' rows, and whose each Remove is');
// Its snapshots' part; tests/schedule_dialog_test.php has the copies' and what Copy from offers.
$preview = function($zdataset) use ($cfg) { return array_diff_key(zfsmScheduleDialogPreview($zdataset, $cfg), array('copies' => true, 'folders' => true, 'others' => true)); };
$previews = array_map($preview, array('tank/data', 'tank/docker', 'tank/docker/0a1b', 'tank', 'backup'));
same(array(
	array('every' => 'days', 'filled' => false, 'time' => '05:00', 'days' => array(1), 'date' => 1, 'keep' => '1', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes', 'datasets' => '', 'below' => 'the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes', 'warning' => null, 'skipped' => '', 'take_over' => false, 'take_over_again' => false),
	array('every' => 'none', 'filled' => true, 'time' => '06:00', 'days' => array(2), 'date' => 1, 'keep' => '', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes', 'datasets' => '', 'below' => 'the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes', 'warning' => null, 'skipped' => '', 'take_over' => false, 'take_over_again' => false),
	array('every' => 'default', 'filled' => false, 'time' => '00:00', 'days' => range(0, 6), 'date' => 1, 'keep' => '', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'the snapshot schedule of tank/docker, None: no scheduled snapshots', 'datasets' => '', 'below' => 'the snapshot schedule of tank/docker, None: no scheduled snapshots', 'warning' => array('fact' => 'tank/docker/0a1b is mounted legacy', 'impact' => 'Scheduled snapshots and copies skip it', 'guide' => 'mounted-legacy'), 'skipped' => '', 'take_over' => false, 'take_over_again' => false),
	array('every' => 'days', 'filled' => false, 'time' => '06:00', 'days' => array(2), 'date' => 1, 'keep' => '', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'Snapshot Every Dataset, which leaves out a pool\'s own dataset: no scheduled snapshots', 'datasets' => '', 'below' => 'Snapshot Every Dataset, every Monday at 05:00; it keeps all it takes', 'warning' => null, 'skipped' => '', 'take_over' => false, 'take_over_again' => false),
	array('every' => 'default', 'filled' => true, 'time' => '05:00', 'days' => array(1), 'date' => 1, 'keep' => '', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'Snapshot Every Dataset, which leaves out a pool\'s own dataset: no scheduled snapshots', 'datasets' => '', 'below' => 'Snapshot Every Dataset, every Monday at 05:00; it keeps all it takes', 'warning' => null, 'skipped' => '', 'take_over' => false, 'take_over_again' => false),
), $previews, 'the dialog\'s start');
same(array('Invalid dataset name'), array_values($preview('tank/bad name!')['failed']), 'a name that is none');
// Each warning's section of the wiki's Warnings page, as GitHub names its heading: change the page and this together.
same(array('snapshot-preview', 'switched-away', 'read-only', 'mounted-legacy', 'sanoid-or-syncoid-snapshots', 'sanoid-or-syncoid-snapshots-after-take-over', 'snapshots-unread-after-take-over', null, null), array_map(function($row) { return zfsmScheduleSkippedWarning('tank/x', $row)['guide'] ?? null; },
	array(array('on', 'legacy', true, true, 'away'), array('on', 'legacy', true, false, 'away'), array('on', 'legacy', true), array('off', 'legacy', true), array('off', '/mnt/tank/x', true), array('off', '/mnt/tank/x', 'again'), array('off', '/mnt/tank/x', 'unread'), array('off', '/mnt/tank/x', null),
	array('off', '/mnt/tank/x', false, false, 'to'))),
	'a snapshot preview first, then set aside by a switch, Read Only, legacy, Sanoid\'s, before or after Take Over, or unread after it; none for one a run takes, a switched one too');

// A copy of a dataset can't start with a snapshot schedule of it or of one above it; None, other datasets' and Snapshot Every Dataset's
// on a pool's own dataset, which it leaves out, don't count.
$at = function($dataset, $hour, $days) use ($copy) { return array('id' => 'eeee0000', 'dataset' => $dataset, 'dest' => 'backup/c', 'every' => 'days', 'minute' => 0, 'hour' => $hour, 'days' => $days) + $copy; };
same(array('the snapshot schedule of tank (every Tuesday at 06:00) starts then too; pick another time', 'the snapshot schedule of tank/data (every Monday at 05:00) starts then too; pick another time', 'Snapshot Every Dataset (every Monday at 05:00) starts then too; pick another time', '', ''),
	array_map(function($try) { return zfsmScheduleSame(zfsmScheduleRead()['valid'], $try); }, array($at('tank/vm', 6, array(2)), $at('tank/data', 5, array(1)), $at('backup/media', 5, array(1)), $at('backup', 5, array(1)),
		$at('tank/docker', 0, range(0, 6)))), 'which a copy shares with');

// Refused, the store unchanged: a dataset no run can take, a name that is none, and a choice the other kind has.
$before = $stored();
$refused = array(
	array('backup/copy', 'days', 'Nothing was saved: backup/copy is Read Only. Scheduled snapshots and copies skip it'),
	array('tank/docker/0a1b', 'days', 'Nothing was saved: tank/docker/0a1b is mounted legacy. Scheduled snapshots and copies skip it'),
	array('tank/gone', 'hourly', 'Nothing was saved: tank/gone is gone'),
	array('tank/bad name!', 'days', 'Nothing was saved: that is no dataset name'),
	array('tank/bad name!', 'default', 'Nothing was saved: that is no dataset name'),
	array('', 'none', 'Nothing was saved: Repeat has no such choice now; reload the page and pick again'),
	array('tank/vm', 'off', 'Nothing was saved: Repeat has no such choice now; reload the page and pick again'),
);
same(array_column($refused, 2), array_map(function($try) use ($cfg) { return zfsmScheduleSnapshotSave($try[0], $try[1], '07:00', '3', 0, $cfg)['why']; }, $refused), 'what is wrong is said');
putenv('ZFSM_TEST_COVER_FAIL=1');
same('Nothing was saved: tank/vm could not be read: cannot iterate filesystems: Input/output error', zfsmScheduleSnapshotSave('tank/vm', 'days', '07:00', '3', 0, $cfg)['why'], 'and one that could not be read');
putenv('ZFSM_TEST_COVER_FAIL');
same($before, $stored(), 'none saved');

// Its dataset gone: the run says to remove it. Default removes it, its count too; Off removes only the default.
same('Saved: a snapshot of each of 1 dataset(s) (tank/vm and below) every Wednesday at 07:00; it keeps all it takes', zfsmScheduleSnapshotSave('tank/vm', 'days', '07:00', '3', 0, $cfg)['said'], 'tank/vm\'s own');
$ids = array_column($stored(), 'id', 'dataset');
$reset();
$pool('datasets', array_values(array_diff(explode("\n", trim($listed)), array("tank/vm\tvolume"))));
same(1, zfsmScheduleRun($ids['tank/vm'], $cfg, $t + 50400), 'a run whose dataset is gone');
file_put_contents($work.'/pool/datasets', $listed);
same(array(array(), array('warning: Scheduled snapshots of tank/vm not taken: tank/vm is gone. Remove its schedule in Settings. Later problems of this schedule are only logged until a run works again; Run Now still notifies.')),
	array($takes(), $read('notify-detail.log')), 'says to remove it');
// Its pool not imported (a stopped array exports it): only logged, as for the default.
$reset();
$pool('datasets', array("backup\tfilesystem", "backup/copy\tfilesystem"));
same(array(0, 1, array()), array(zfsmScheduleRun($ids['tank/data'], $cfg, $t + 54000), $ran_as($ids['tank/data'], 'Scheduled snapshots of tank/data not taken: its pool is not imported'),
	$read('notify-detail.log')), 'a run whose pool is not imported');
file_put_contents($work.'/pool/datasets', $listed);
// A dataset in another pool that can't be read is no problem of tank/data's; one above it is.
$reset();
putenv('ZFSM_TEST_COVER_FAIL=backup/copy');
same(array(0, array()), array(zfsmScheduleRun($ids['tank/data'], $cfg, $t + 57600), $read('notify-detail.log')), 'a run, with a dataset in another pool unread');
putenv('ZFSM_TEST_COVER_FAIL=tank');
same(array(1, array(array('warning: Scheduled snapshots of 1 of 1 datasets (tank/data and below) taken. Not every dataset could be read. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- Not every dataset could be read: cannot open \'tank\': Input/output error'))),
	array(zfsmScheduleRun($ids['tank/data'], $cfg, $t + 61200), $notices()), 'and with the dataset above it unread');
putenv('ZFSM_TEST_COVER_FAIL');
@unlink(zfsmScheduleStateFile($ids['tank/data']));
// None keeps its id, not its count of runs with a problem: it never runs to clear it.
$problem = function() use ($cfg) { return strpos(zfsmSchedulesHtml($cfg), 'run(s) in a row with a problem') !== false; };
same(array(1, true), array(zfsmScheduleFailures($ids['tank/vm']), $problem()), 'the gone run is counted, and Settings says so');
zfsmScheduleSnapshotSave('tank/vm', 'none', '', '', 0, $cfg);
same(array($ids['tank/vm'], false, false), array(array_column($stored(), 'id', 'dataset')['tank/vm'], is_file(zfsmScheduleStateFile($ids['tank/vm'])), $problem()), 'None keeps its id, not its count');
// A run going as None is saved records its problem after: still none shown.
zfsmScheduleSnapshotSave('tank/vm', 'hourly', '', '', 0, $cfg);
$notify = zfsmScheduleNotifier($ids['tank/vm']);
zfsmScheduleSnapshotSave('tank/vm', 'none', '', '', 0, $cfg);
$notify('ZFS Snapshot', 'Scheduled snapshots of tank/vm not taken: tank/vm is gone.', 'warning');
same(array(1, false), array(zfsmScheduleFailures($ids['tank/vm']), $problem()), 'a problem a run records after None is saved is not shown');
touch(zfsmScheduleStateFile($ids['tank/vm']));
same(array('saved' => true, 'why' => '', 'said' => 'Saved: tank/vm follows the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes'), zfsmScheduleSnapshotSave('tank/vm', 'default', '', '', 0, $cfg), 'Default');
same(array(false, false, 0), array(isset(array_column($stored(), 'id', 'dataset')['tank/vm']), is_file(zfsmScheduleStateFile($ids['tank/vm'])), substr_count($cron(), $ids['tank/vm'])), 'removes it, its count and its cron line');
same('Snapshot Every Dataset is off; the snapshots it took stay', zfsmScheduleSnapshotSave('', 'off', '', '', 0, $cfg)['said'], 'Off');
$own = array_column($stored(), 'dataset');
sort($own);
same(array(array('tank', 'tank/data', 'tank/docker'), 'off', 'Snapshot Every Dataset, which is off: no scheduled snapshots'),
	array($own, zfsmScheduleShown()['every'], $preview('backup')['inherited']), 'leaves the datasets\' own');
same('Saved: tank follows Snapshot Every Dataset, which is off: no scheduled snapshots', zfsmScheduleSnapshotSave('tank', 'default', '', '', 0, $cfg)['said'], 'Default with nothing above');

// Rename: the schedules of it and below, a Replicate repeat too, follow it, ids kept, and one left at the new name gives way, its count too.
$pool('datasets', array_merge(explode("\n", trim($listed)), array("tank/data/sub\tfilesystem")));
zfsmScheduleSnapshotSave('tank/data/sub', 'hourly', '', '', 0, $cfg);
zfsmScheduleChange(function($jobs) use ($every) {
	return $jobs + array('5a5a5a5a' => array('id' => '5a5a5a5a', 'dataset' => 'tank/new') + $every, '5b5b5b5b' => array('id' => '5b5b5b5b', 'dataset' => 'tank/new/sub', 'every' => 'none') + $every);
});
zfsmScheduleChange(function($jobs) use ($copy) {
	return $jobs + array('c1c1c1c1' => array('id' => 'c1c1c1c1', 'dataset' => 'tank/data/kid', 'dest' => 'backup/kid') + $copy, 'c2c2c2c2' => array('id' => 'c2c2c2c2', 'dataset' => 'tank/new/old', 'dest' => 'backup/old') + $copy);
});
touch(zfsmScheduleStateFile('c2c2c2c2'));
touch(zfsmScheduleStateFile('5a5a5a5a'));
touch(zfsmScheduleStateFile('5b5b5b5b'));
$ids = array_column($stored(), 'id', 'dataset');
$own = function() use ($stored) { $by = array_column($stored(), 'id', 'dataset'); ksort($by); return $by; };
same(array('succeeded' => array('tank/new' => 0), 'failed' => array()), renameDataset('tank/data', 'tank/new', 0, $cfg), 'a rename');
same(array(array('tank/docker' => $ids['tank/docker'], 'tank/new' => $ids['tank/data'], 'tank/new/kid' => 'c1c1c1c1', 'tank/new/sub' => $ids['tank/data/sub']), 4, false, false, false),
	array($own(), count($stored()), is_file(zfsmScheduleStateFile('5a5a5a5a')), is_file(zfsmScheduleStateFile('5b5b5b5b')), is_file(zfsmScheduleStateFile('c2c2c2c2'))),
	'its schedules and those below follow it, a Replicate repeat with its copy where it was');
same('backup/kid', array_column($stored(), 'dest', 'id')['c1c1c1c1'], 'the repeat still copies to where it did');
$inode = fileinode(zfsmScheduleFile());
same(array(array('succeeded' => array('tank/vm2' => 0), 'failed' => array()), $inode), array(renameDataset('tank/vm', 'tank/vm2', 0, $cfg), fileinode(zfsmScheduleFile())), 'one with none writes nothing');
$lock = zfsmJobLock(zfsmJobDir('schedule').'/settings.lock', false);
same(array('succeeded' => array('tank/newer' => 0), 'failed' => array('Schedules of tank/new' => 'not moved to tank/newer (Another change to the schedules is being saved; try again): Remove them in Settings and set them again under Actions, Schedules or Replicate')),
	renameDataset('tank/new', 'tank/newer', 0, $cfg), 'one whose schedules could not be moved says so');
zfsmJobUnlock($lock);
// Destroy: they go, counts too.
$pool('datasets', array("tank\tfilesystem", "tank/new\tfilesystem", "tank/new/sub\tfilesystem", "tank/docker\tfilesystem"));
touch(zfsmScheduleStateFile($ids['tank/data']));
same(array('succeeded' => array('tank/new' => 0), 'failed' => array()), destroyDataset('tank/new', 1), 'a destroy');
same(array(array('tank/docker' => $ids['tank/docker']), false), array($own(), is_file(zfsmScheduleStateFile($ids['tank/data']))), 'its schedules and those below go, a Replicate repeat too');

// A name may end in a space, which zfs keeps: such a dataset and snapshot are found by it, the mountpoint read, and it renames.
$pool('datasets', array("tank\tfilesystem", "tank/share \tfilesystem"));
$pool('marks', array("tank/share @a \t21\t30"));
$pool('props', array("tank/share \tmountpoint\t/mnt/tank/share "));
same(array(true, true, '/mnt/tank/share '), array(zfsmDatasetExists('tank/share '), zfsmSnapshotExists('tank/share @a '), getDatasetProperty('tank', 'tank/share ', 'mountpoint')),
	'a dataset and snapshot whose names end in a space are found, the mountpoint too');
same(array('succeeded' => array('tank/shared' => 0), 'failed' => array()), renameDataset('tank/share ', 'tank/shared', 0, $cfg), 'and renamed');

// Sanoid's or Syncoid's snapshots leave a dataset to that tool: no run takes it, its own can't be saved, a run of one it has says so,
// the dialog says why. One below it without them is still taken; a Snapshots Prefix that starts as theirs do names the plugin's own.
$pool('datasets', array("tank\tfilesystem", "tank/sanoid\tfilesystem", "tank/sanoid/kid\tfilesystem", "tank/synced\tvolume", "tank/plain\tfilesystem"));
$pool('marks', array("tank/sanoid@autosnap_2026-11-17_00:00:01_hourly\t21\t30", "tank/sanoid@by-hand\t26\t35", "tank/synced@syncoid_nas_2026-11-17:00:00:01-GMT00:00\t22\t31", "tank/plain@by-hand\t24\t33"));
file_put_contents(zfsmScheduleFile(), '[]');
$covered = function($prefix) use ($cfg, $every) { return zfsmScheduleCovered(zfsmScheduleCoverRead(array('snap_prefix' => $prefix) + $cfg, 30), $every, array($every)); };
same(array(array(array('tank' => array('tank/sanoid/kid', 'tank/plain')), ''), array(array('tank' => array('tank/sanoid', 'tank/sanoid/kid', 'tank/plain')), '')),
	array($covered('auto'), $covered('autosnap_')), 'Snapshot Every Dataset leaves them out, not the one below; with a Snapshots Prefix of autosnap_ those names are its own');
putenv('ZFSM_TEST_NAMES_FAIL=1');
same(array(array('tank' => array('tank/sanoid', 'tank/sanoid/kid', 'tank/synced', 'tank/plain')), 'cannot iterate filesystems: Input/output error'), $covered('auto'),
	'names it can\'t read: each dataset listed is taken, and why is given');
putenv('ZFSM_TEST_NAMES_FAIL');
putenv('ZFSM_TEST_NAMES_PARTIAL=tank/sanoid@autosnap');
same(array(array(array('tank' => array('tank/sanoid', 'tank/sanoid/kid', 'tank/plain')), 'cannot iterate filesystems: Input/output error'),
	'the snapshots of tank/sanoid could not be read, so it may be left to Sanoid or Syncoid'), array($covered('auto'), zfsmScheduleRepeatRead('tank/sanoid', array('snap_prefix' => 'auto') + $cfg, 30)['unread']),
	'names listed in part at exit 0: one with none of theirs listed is unread, so taken; one with theirs listed is not; and why is given');
putenv('ZFSM_TEST_NAMES_PARTIAL');
putenv('ZFSM_TEST_COVER_PARTIAL=tank/plain');
same(array('tank/plain could not be read: cannot iterate filesystems: Input/output error', 'cannot iterate filesystems: Input/output error'),
	array(zfsmScheduleSnapshotNot('tank/plain', zfsmScheduleCoverRead($cfg, 30)), $covered('auto')[1]), 'one the dataset read left out at exit 0 is unread, not gone, and a run says why');
putenv('ZFSM_TEST_COVER_PARTIAL');
same('Saved: a snapshot of each of 2 dataset(s) every Wednesday at 08:00; it keeps all it takes', zfsmScheduleSnapshotSave('', 'days', '08:00', '3', 0, $cfg)['said'], 'and counts the rest');
$sanoid = 'tank/sanoid has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot';
same(array('Nothing was saved: '.$sanoid, 'Nothing was saved: tank/synced has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', ''),
	array(zfsmScheduleSnapshotSave('tank/sanoid', 'hourly', '', '', 0, $cfg)['why'], zfsmScheduleSnapshotSave('tank/synced', 'days', '08:00', '1', 0, $cfg)['why'], zfsmScheduleSnapshotSave('tank/sanoid', 'none', '', '', 0, $cfg)['why']),
	'its own is refused, None is not');
zfsmScheduleSnapshotSave('tank/sanoid', 'default', '', '', 0, $cfg);
$reset();
$previews = array_map($preview, array('tank/sanoid', 'tank/sanoid/kid', 'tank/gone'));
same(array(array(array('fact' => 'tank/sanoid has Sanoid or Syncoid snapshots', 'impact' => 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', 'guide' => 'sanoid-or-syncoid-snapshots'), null, null),
	array('', '', 'tank/gone could not be read: cannot open \'tank/gone\': dataset does not exist')), array(array_column($previews, 'warning'), array_column($previews, 'skipped')),
	'the dialog warns of one no run takes, and says why of one gone');
$reads = function($dataset) { return array('list -H -o name,readonly,zfs.master:takeover,zfs.master:preview,zfs.master:switch,mountpoint -t filesystem,volume -d 1 '.$dataset, 'list -H -o name -s name -t snapshot -d 1 '.$dataset); };
same(array_merge($reads('tank/sanoid'), $reads('tank/sanoid/kid'), array($reads('tank/gone')[0])), $read('calls.log'), 'from reads of it and those just below, its names alone, and no read of names for one gone');
putenv('ZFSM_TEST_COVER_FAIL=tank/sanoid');
same('tank/sanoid could not be read: cannot open \'tank/sanoid\': Input/output error', $preview('tank/sanoid')['skipped'], 'one it can\'t read, with one below it can, says only why');
putenv('ZFSM_TEST_COVER_FAIL');
$ids = array_column($stored(), 'id', 'dataset');
$reset();
same(0, zfsmScheduleRun($ids[''], $cfg, $t + 64800), 'the default runs');
$n = $name($t + 64800);
same(array("snapshot -o zfs.master:schedule=snapshots tank/sanoid/kid@$n tank/plain@$n"), $takes(), 'and takes none of theirs');
// One whose own was saved before it had them: the run says so.
$pool('marks', array("tank/synced@syncoid_nas_2026-11-17:00:00:01-GMT00:00\t22\t31"));
same('', zfsmScheduleSnapshotSave('tank/plain', 'days', '09:00', '4', 0, $cfg)['why'], 'tank/plain\'s own');
file_put_contents($work.'/pool/marks', "tank/plain@autosnap_2026-11-17_00:00:01_daily\t25\t34\n", FILE_APPEND);
$ids = array_column($stored(), 'id', 'dataset');
$reset();
same(array(1, array(), array('warning: Scheduled snapshots of tank/plain not taken: tank/plain has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot. Take it over in its Schedules, or remove its schedule in Settings. Later problems of this schedule are only logged until a run works again; Run Now still notifies.')),
	array(zfsmScheduleRun($ids['tank/plain'], $cfg, $t + 68400), $takes(), $read('notify-detail.log')), 'a run of its own says so, and that Take Over lifts it');
// One with datasets below takes them, and says why not its own.
$pool('marks', array());
same('', zfsmScheduleSnapshotSave('tank/sanoid', 'days', '10:00', '5', 0, $cfg)['why'], 'tank/sanoid\'s own');
$pool('marks', array("tank/sanoid@autosnap_2026-11-17_00:00:01_hourly\t21\t30"));
$ids = array_column($stored(), 'id', 'dataset');
$reset();
$n = $name($t + 72000);
same(array(1, array("snapshot -o zfs.master:schedule=snapshots tank/sanoid/kid@$n"), array(array('warning: Scheduled snapshots of 1 of 1 datasets (tank/sanoid and below) taken. Not taken: tank/sanoid. Later problems of this schedule are only logged until a run works again; Run Now still notifies.'), array('- '.$sanoid))),
	array(zfsmScheduleRun($ids['tank/sanoid'], $cfg, $t + 72000), $takes(), $notices()), 'one with datasets below takes them, and says why not its own');

// A run puts its schedule's note on each snapshot it takes, one at a time too (Run Now runs the same); a dataset's own schedule uses its own.
$pool('datasets', array("tank\tfilesystem", "tank/plain2\tfilesystem", "tank/notes\tfilesystem", "tank/notes/a\tfilesystem"));
$pool('marks', array());
$pool('props', array());
$noted = function($n) use ($read) { return array_column(array_map(function($line) { return explode("\t", $line, 3); }, preg_grep('/@'.preg_quote($n, '/')."\tzfs\.master:note\t/", $read('pool/props'))), 2, 0); };
same(array('', ''), array(zfsmScheduleSnapshotSave('', 'hourly', '', '', 0, $cfg, 1, array(), 'Hourly auto')['why'], zfsmScheduleSnapshotSave('tank/notes', 'days', '11:07', '3', 0, $cfg, 1, array(), 'Before the update')['why']),
	'the default and a dataset\'s own, each with a note');
$ids = array_column($stored(), 'id', 'dataset');
$reset();
$n = $name($t + 75600);
same(array(0, array("tank/plain2@$n" => 'Hourly auto')), array(zfsmScheduleRun($ids[''], $cfg, $t + 75600), $noted($n)), 'each snapshot the default takes has its note');
putenv('ZFSM_TEST_SNAP_FAIL=tank/notes/a');
$n = $name($t + 79200);
same(array(1, array("tank/notes@$n" => 'Before the update')), array(zfsmScheduleRun($ids['tank/notes'], $cfg, $t + 79200), $noted($n)), 'one at a time after a failed command, the dataset\'s own note');
putenv('ZFSM_TEST_SNAP_FAIL');

echo "snapshot schedule tests passed\n";
