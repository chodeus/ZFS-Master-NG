<?php
// The commands of a dataset's own schedule of snapshots or of copies under a dataset (include/ZFSMScheduleCommands.php), run by the real bash and timeout around the fake zfs's small
// pool (ZFSM_TEST_REPL_DIR): what a record and Save take, the order they run in, and what a run does and says when one fails, hangs or the array stops.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

// An array stop comes as a signal, for which PHP needs pcntl, as Unraid's has it: started again with it where ZFSM_TEST_PCNTL names it.
$pcntl = getenv('ZFSM_TEST_PCNTL');
if ($pcntl && !function_exists('pcntl_async_signals')) {
	passthru(escapeshellarg(PHP_BINARY).' -n -d '.escapeshellarg('extension='.$pcntl).' '.escapeshellarg(__FILE__), $code);
	exit($code);
}

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/fixtures/schedule_rows.php';
require_once __DIR__.'/fixtures/schedules_stored.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-commands-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array($work.'/pool', $work.'/docroot/plugins/dynamix/scripts', $root.'/boot/config/plugins/zfs.master', $root.'/usr/local/sbin', $root.'/var/log') as $folder) mkdir($folder, 0755, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('REPL_DIR' => 'pool', 'JOB_DIR' => 'state', 'CALL_LOG' => 'calls.log', 'NOTIFY_LOG' => 'notify.log', 'NOTIFY_DETAIL_LOG' => 'notify-detail.log', 'NOTIFY_MESSAGE_LOG' => 'notify-message.log') as $name => $path) putenv('ZFSM_TEST_'.$name.'='.$work.'/'.$path);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
$GLOBALS['zfsm_root'] = $root;
file_put_contents($root.'/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
chmod($root.'/usr/local/sbin/update_cron', 0755);
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/app\tfilesystem\ntank/app/db\tfilesystem\n");

$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$job = array('id' => '0a1b2c3d', 'dataset' => 'tank/app', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 1);
$calls = $work.'/calls.log';
$says = function($word) use ($calls) { return 'echo '.$word.' >> '.$calls; };
$at = 1800000000;
// One run of the schedule with these commands, an hour after the last: 'did', this test's words and each snapshot command and destroy, by how
// many snapshots it names, and send, by its dataset, in order; 'log' and 'said', the log's and the notification's text; 'took', its seconds.
$run = function($lines, $again = false, $others = array()) use ($job, &$cfg, $work, $read, &$at) {
	$at += 3600;
	foreach (array('calls.log', 'notify.log', 'notify-detail.log', 'notify-message.log') as $name) @unlink($work.'/'.$name);
	@unlink(zfsmLogFile());
	if (!$again) @unlink(zfsmScheduleStateFile($job['id']));
	file_put_contents(zfsmScheduleFile(), json_encode(array_merge(array($lines + $job), $others)));
	$began = microtime(true);
	$code = zfsmScheduleRun($job['id'], $cfg, $at, 0);
	$took = microtime(true) - $began;
	$did = array();
	foreach ($read('calls.log') as $call) {
		if (preg_match('/^(snapshot|destroy) /', $call, $verb) === 1) $did[] = $verb[1].' '.substr_count($call, '@');
		elseif (preg_match('/^send -P -v (?!-n ).* (\S+)@/', $call, $sent) === 1) $did[] = 'send '.$sent[1];
		elseif (preg_match('/^[A-Z]+$/', $call) === 1) $did[] = $call;
	}
	$log = preg_filter('/^.*? Schedule 0a1b2c3d: /', '', file(zfsmLogFile(), FILE_IGNORE_NEW_LINES));
	return array('code' => $code, 'did' => $did, 'log' => array_values(preg_grep('/^Scheduled /', $log)), 'said' => $read('notify-detail.log'), 'lines' => explode('\n', implode('\n', $read('notify-message.log'))), 'took' => $took);
};
$parts = function($ran, ...$keys) { return array_values(array_intersect_key($ran, array_flip($keys))); };
$taken = 'Scheduled snapshots of 2 of 2 dataset(s) (tank/app and below) taken';
$later = '. Later problems of this schedule are only logged until a run works again; Run Now still notifies.';

// The record: only a dataset's own schedule of snapshots or of copies under a dataset that repeats has them, each as Save makes it.
$record = array('before' => 'docker stop app', 'after' => 'docker start app') + $job;
$records = array($record, array('after' => 'x') + $job, array('before' => str_repeat("\u{1F4BE}", 1000)) + $job, array('dest' => 'backup/') + $record, array('dest' => 'backup/', 'server' => 'box') + $record, array('dataset' => '') + $record, array('every' => 'none', 'minute' => 0, 'keep' => 0) + $record, array('dest' => 'backup/app') + $record,
	array('dest' => 'backup/', 'dataset' => '') + $record, array('dest' => '/', 'every' => 'none', 'minute' => 0, 'keep' => 0) + $record, array('dest' => '/mnt/disk1/backup', 'folder' => 'mirror', 'keep' => 0) + $record,
	array('before' => '') + $job, array('before' => ' x') + $job, array('before' => "a\nb") + $job, array('before' => "a\tb") + $job, array('before' => "\xff") + $job, array('before' => str_repeat('x', 1001)) + $job, array('before' => null) + $job, array('after' => array('x')) + $job);
same(array_merge(array_fill(0, 5, true), array_fill(0, 14, false)), array_map('zfsmScheduleValid', $records), 'which records may have commands');
same(true, zfsmScheduleValid(array('every' => 'none') + $job), 'a None without them is one');

// Save: trimmed, shown again, and gone with an empty line, None or Default; one that can't run on a line saves nothing.
$part = function($every, $before = '', $after = '') { return array('every' => $every, 'time' => '', 'days' => '', 'keep' => 0, 'before' => $before, 'after' => $after); };
$save = function($snapshots) use ($cfg) { return zfsmScheduleDialogSave('tank/app', $snapshots, array('every' => 'default', 'time' => '', 'days' => '', 'keep' => 0, 'copy_keeps' => null, 'under' => '', 'server' => ''), $cfg); };
$held = function() use ($cfg) {
	$shown = zfsmScheduleDialogPreview('tank/app', $cfg);
	return array(array_map('zfsmScheduleCommandsOf', zfsmTestStored() ?? array()), array($shown['before'], $shown['after']));
};
same(array('', array(array(array('before' => 'docker stop "my app"', 'after' => 'docker start "my app"')), array('docker stop "my app"', 'docker start "my app"'))),
	array($save($part('hourly', '  docker stop "my app" ', "docker start \"my app\"\n"))['why'], $held()), 'saved as typed, trimmed, and shown again');
same(array('Nothing was saved: Snapshots: under Before, write the command on one line, with no tabs or other control characters; under After, keep the command to 1000 characters or fewer', 'docker stop "my app"'),
	array($save($part('hourly', "one\ntwo", str_repeat('x', 1001)))['why'], $held()[1][0]), 'one that can\'t run is refused, and the ones it had stay');
same(array('', array(array(array('after' => 'docker start app')), array('', 'docker start app'))), array($save($part('hourly', ' ', 'docker start app'))['why'], $held()), 'an empty one is none');
same(array('', array(array(array()), array('', ''))), array($save($part('none', 'x', 'y'))['why'], $held()), 'None keeps none');
$save($part('hourly', 'x', 'y'));
same(array('', array(array(), array('', ''))), array($save($part('default', 'x', 'y'))['why'], $held()), 'nor does Default');

// Settings' row, and the dialogs of its Run Now and Remove, say it runs them.
$row = zfsmScheduleRowHtml($record, array($record['id'] => $record), $cfg, time());
same(array(1, 2), array(substr_count($row, '<div class="zfsm-sched-note">Runs commands around its snapshots</div>'), substr_count($row, 'data-what="The snapshot schedule of tank/app, every hour at :30, with its commands"')), 'said in its row, and by Run Now\'s dialog and Remove\'s');
same(0, preg_match('/commands/', zfsmScheduleRowHtml($job, array($job['id'] => $job), $cfg, time())), 'and not of one without');

// Before, one snapshot of them all, After, then Keep: no problem, and nothing told.
$run(array());
$both = array('before' => $says('BEFORE').'; echo stopped', 'after' => $says('AFTER').'; echo started');
$good = $run($both);
same(array(0, array('BEFORE', 'snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), array($taken), array()), $parts($good, 'code', 'did', 'log', 'said'), 'in order, Keep last, and only logged');

// As root's own shell: its folder, PATH and HOME, a shell's syntax, and none of the run's files open.
putenv('HOME=/nowhere');
$run(array('before' => 'pwd > '.$work.'/env && echo "$HOME $PATH" >> '.$work.'/env; ls /proc/$$/fd | sort >> '.$work.'/env'));
same(array('/root', '/root /usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin', '0', '1', '2'), $read('env'), 'as root\'s own shell has it');

// A Before that fails: the snapshots are taken, After runs, and the run is a problem that says so. What it printed goes in the notification alone.
$failed = $run(array('before' => $says('BEFORE').'; echo "No such container: app" >&2; exit 3') + $both);
$why = 'The Before command failed (exit code 3), so files may have been in use as the snapshots were taken';
same(array(1, array('BEFORE', 'snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), array($taken.'. '.$why), array('warning: '.str_replace('dataset(s)', 'datasets', $taken).'. '.$why.$later), array('- The Before command printed: No such container: app')),
	$parts($failed, 'code', 'did', 'log', 'said', 'lines'), 'Before failed');
$unknown = $run(array('before' => 'no-such-program'));
same(array(1, 1, 1), array($unknown['code'], count(preg_grep('/The Before command failed \(exit code 127\)/', $unknown['log'])), count(preg_grep('/printed: .*no-such-program: command not found/', $unknown['lines']))), 'one that is not there');
same(1, preg_match('/The Before command failed \(exit code 137\)/', $run(array('before' => 'kill -9 $$'))['log'][0]), 'one ended by a signal');

// An After that fails: what Before stopped may still be; with no Before it doesn't say so.
$failed = $run(array('after' => $says('AFTER').'; exit 1') + $both);
same(array(1, array('BEFORE', 'snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), array($taken.'. The After command failed (exit code 1), so what Before stopped may still be stopped')), $parts($failed, 'code', 'did', 'log'), 'After failed');
same(array($taken.'. The After command failed (exit code 1)'), $run(array('after' => 'exit 1'))['log'], 'After alone failed');

// Debug Log on: the notification's message, which holds what a command printed, is left out of it.
$GLOBALS['zfsm_debug'] = true;
$run(array('before' => 'echo Printed; exit 1'));
$GLOBALS['zfsm_debug'] = false;
$debug = (string)file_get_contents(zfsmDebugFile());
same(array(1, 1, false), array(count(preg_grep('/printed: Printed$/', $read('notify-message.log'))), preg_match('/: notify -e .* -m \(left out\) -i warning/', $debug), strpos($debug, 'Printed')), 'what it printed is not in the debug log');

// Told each time After fails, though another problem was told before it or it was itself, and the first of another kind says what later ones do.
$short = 'warning: '.str_replace('dataset(s)', 'datasets', $taken).'. The ';
$stopped = array($short.'After command failed (exit code 1), so what Before stopped may still be stopped.');
$bad = array('before' => array('before' => 'exit 1') + $both, 'after' => array('after' => 'exit 1') + $both);
same(array($stopped, $stopped, array($short.'Before command failed (exit code 1), so files may have been in use as the snapshots were taken'.$later), array(), $stopped, array()),
	array($run($bad['after'])['said'], $run($bad['after'], true)['said'], $run($bad['before'], true)['said'], $run($bad['before'], true)['said'], $run($bad['after'], true)['said'], $run($bad['before'], true)['said']), 'each failed After');
file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\nschedule_notify=\"none\"\n");
same(array(), $run($bad['after'])['said'], 'but none at Off');
unlink($root.'/boot/config/plugins/zfs.master/zfs.master.cfg');

// A snapshot that can't be taken: After still runs, and a Before that failed too says nothing of snapshots taken.
putenv('ZFSM_TEST_SNAP_FAIL=tank/app');
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/app\tfilesystem\n");
$untaken = $run($both);
same(array(1, 'BEFORE', 'AFTER'), array($untaken['code'], $untaken['did'][0], end($untaken['did'])), 'After runs when no snapshot could be taken');
same(1, preg_match('/^Scheduled snapshots of 0 of 1 dataset\(s\) \(tank\/app and below\) taken\. The Before command failed \(exit code 1\)\. Could not take tank\/app@/', $run(array('before' => 'exit 1') + $both)['log'][0]), 'a failed Before beside it');
putenv('ZFSM_TEST_SNAP_FAIL');

// Nothing to take: neither runs.
$props = file_get_contents($work.'/pool/props');
file_put_contents($work.'/pool/props', "tank/app\treadonly\ton\n", FILE_APPEND);
same(array(1, array()), $parts($run($both), 'code', 'did'), 'none run when the dataset can\'t be taken');
file_put_contents($work.'/pool/props', $props);
file_put_contents($work.'/pool/datasets', "tank\tfilesystem\ntank/app\tfilesystem\ntank/app/db\tfilesystem\n");

// Every dataset left out, as Sydney's clock went back between two runs at 02:30:01 (schedule_snapshot_test.php): neither runs.
$clock_back = function($lines) use ($run, $both, &$cfg, &$at) {
	$was = array($at, date_default_timezone_get());
	date_default_timezone_set('Australia/Sydney');
	$cfg['snap_utc'] = 0;
	$at = 1775316601 - 3600;
	$did = array($run($lines)['did'][0], $run($lines + $both)['did']);
	$cfg['snap_utc'] = 1;
	$at = $was[0];
	date_default_timezone_set($was[1]);
	return $did;
};
same(array('snapshot 2', array()), $clock_back(array()), 'none run when each has this run\'s snapshot');

// One that doesn't end, and ignores being asked to: ended with all it started, and the run goes on.
$GLOBALS['zfsm_command_wait'] = 1;
$hung = $run(array('before' => 'trap "" TERM; (trap "" TERM; echo $BASHPID > '.$work.'/hung; while :; do sleep 0.2; done) & wait; while :; do sleep 0.2; done') + $both);
unset($GLOBALS['zfsm_command_wait']);
same(array(1, array('snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), array($taken.'. The Before command did not end within 5 minutes and was stopped, so files may have been in use as the snapshots were taken')), $parts($hung, 'code', 'did', 'log'), 'a Before that hangs');
$pid = (int)($read('hung')[0] ?? 0);
$alive = function($pid) { return preg_match('/^State:\s+[^Z]/m', (string)@file_get_contents('/proc/'.$pid.'/status')) === 1; };
same(array(true, true, false), array($hung['took'] < 15, $pid > 0, $alive($pid)), 'soon, and what it started has ended too');
// One that ends when asked, with a program under it that doesn't.
$GLOBALS['zfsm_command_wait'] = 1;
$run(array('before' => '(trap "" TERM; echo $BASHPID > '.$work.'/under; while :; do sleep 0.2; done); echo done') + $both);
unset($GLOBALS['zfsm_command_wait']);
$pid = (int)($read('under')[0] ?? 0);
same(array(true, false), array($pid > 0, $alive($pid)), 'a program under one that ended');

// A program After leaves running, which prints when the run has ended: the run doesn't wait for it, and it goes on, holding nothing of the run's.
$left = $run(array('after' => '(sleep 3; echo late && echo late >&2 && echo printed > '.$work.'/late; exec sleep 60) & echo $! > '.$work.'/left; '.$says('AFTER')) + $both);
$pid = (int)($read('left')[0] ?? 0);
same(array(0, true, true, false), array($left['code'], $left['took'] < 20, is_dir('/proc/'.$pid), zfsmJobRunning(zfsmScheduleLockFile($job['id']))), 'a program After leaves running');
for ($until = microtime(true) + 10; !is_file($work.'/late') && microtime(true) < $until; usleep(100000)) clearstatcache();
same(array('printed'), $read('late'), 'and can still print');
exec('kill '.$pid);

// Another schedule's commands at the same time: this run's wait until they and the snapshots between them have ended.
$other = proc_open(array('flock', '-o', zfsmJobDir('schedule').'/commands.lock', 'sh', '-c', 'echo OTHER >> '.$calls.'.other; sleep 2; echo ENDED >> '.$calls), array(1 => array('file', '/dev/null', 'w')), $pipes);
for ($until = microtime(true) + 10; !is_file($calls.'.other') && microtime(true) < $until; usleep(10000)) clearstatcache();
same(array('ENDED', 'BEFORE', 'snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), $run($both)['did'], 'after another schedule\'s');
proc_close($other);

// More output than a pipe holds, and only its end told.
$loud = $run(array('before' => 'head -c 300000 /dev/zero | tr "\\0" x; echo; echo the end; exit 1'));
same(array(array($taken.'. The Before command failed (exit code 1), so files may have been in use as the snapshots were taken'), 1), array($loud['log'], preg_match('/^- The Before command printed: x+; the end$/', $loud['lines'][0])), 'a loud one');

// Copies under a dataset: the commands run around one snapshot of them all, before anything is sent.
$folders = "tank\tfilesystem\ntank/app\tfilesystem\ntank/app/db\tfilesystem\nbackup\tfilesystem\ndisk1\tfilesystem\n";
$copied = 'Scheduled copies under backup: 2 of 2 dataset(s) copied';
$fresh = function() use ($work, $folders) {
	file_put_contents($work.'/pool/datasets', $folders);
	foreach (array('marks', 'props', 'holds') as $file) file_put_contents($work.'/pool/'.$file, '');
};
// One run of the copies from the start, its destroys left out of 'did'; 'left', the dataset of each snapshot it leaves here, with a tag not the copies'.
$copy = function($lines) use ($run, $fresh) {
	$fresh();
	$ran = $run($lines + array('dest' => 'backup/'));
	$left = array();
	foreach (array('tank/app', 'tank/app/db') as $zdataset) foreach (zfsmKeepSnapshots($zdataset) as $snapshot) $left[] = $zdataset.($snapshot['tag'] === zfsmKeepTag('', 'backup/') ? '' : ' '.$snapshot['tag']);
	return array_replace($ran, array('did' => array_values(preg_grep('/^destroy/', $ran['did'], PREG_GREP_INVERT)), 'left' => $left));
};
$sent = array('BEFORE', 'snapshot 2', 'AFTER', 'send tank/app', 'send tank/app/db');
$both_left = array('tank/app', 'tank/app/db');
same(array(0, $sent, array($copied), array(), $both_left), $parts($copy($both), 'code', 'did', 'log', 'said', 'left'), 'copies, in order, and only logged');
same(array(0, $sent, array($copied), array(), $both_left), $parts($copy($both + array('every' => 'called', 'minute' => 0)), 'code', 'did', 'log', 'said', 'left'), 'by a script too');
same(array('snapshot 1', 'send tank/app', 'snapshot 1', 'send tank/app/db'), $copy(array())['did'], 'with no commands each takes its own');

$fresh();
same(array('snapshot 1', array()), $clock_back(array('dest' => 'backup/')), 'none run with nothing to copy');

// Save gives both parts that repeat the same ones, and the dialog shows them from either; so does each row in Settings.
$pair = function($snapshots, $copies, $before = 'docker stop app', $after = 'docker start app') use ($cfg, $part, $held) {
	$why = zfsmScheduleDialogSave('tank/app', $part($snapshots, $before, $after), array('copy_keeps' => null, 'under' => 'backup', 'server' => '') + $part($copies), $cfg)['why'];
	list($saved, $shown) = $held();
	$by = array_combine(array_column(zfsmTestStored(), 'dest'), $saved);
	ksort($by);
	return array($why, $by, $shown);
};
$lines = array('before' => 'docker stop app', 'after' => 'docker start app');
file_put_contents(zfsmScheduleFile(), '[]');
same(array('', array('backup/' => $lines), array_values($lines)), $pair('default', 'hourly'), 'the copies alone');
same(array('', array('' => $lines, 'backup/' => $lines), array_values($lines)), $pair('hourly', 'hourly'), 'both');
same(array('', array('' => array(), 'backup/' => $lines), array_values($lines)), $pair('none', 'hourly'), 'none for Snapshots at None');
same(array('Nothing was saved: Replication: under Before, write the command on one line, with no tabs or other control characters', 'docker stop app'), array($pair('none', 'hourly', "a\nb")[0], $held()[1][0]), 'one the copies can\'t run is refused');
same(array('', array('' => array(), '/' => array()), array('', '')), $pair('none', 'none'), 'none with neither');
// With the copies' pool offline, a new command saves on both.
$datasets = file_get_contents($work.'/pool/datasets');
$pair('hourly', 'hourly');
file_put_contents($work.'/pool/datasets', implode('', preg_grep('/^backup\t/', file($work.'/pool/datasets'), PREG_GREP_INVERT)));
$new = array('before' => 'docker stop db') + $lines;
$offline = $pair('hourly', 'hourly', $new['before']);
file_put_contents($work.'/pool/datasets', $datasets);
same(array('', array('' => $new, 'backup/' => $new), array_values($new)), $offline, 'a new command while Copy Under is offline');
same(1, substr_count(zfsmScheduleRowHtml(array('dest' => 'backup/') + $record, array(), $cfg, time()), 'Runs commands around its snapshots'), 'the row of the copies');

// One that fails: the copies are made, and the run says so, each time for a failed After.
$failed = $copy(array('before' => 'echo No such container; exit 1') + $both);
$why = '. The Before command failed (exit code 1), so files may have been in use as the snapshots were taken';
same(array(1, array_slice($sent, 1), array($copied.$why), array('warning: 2 of 2 datasets copied to backup'.$why.$later), array('- The Before command printed: No such container')), $parts($failed, 'code', 'did', 'log', 'said', 'lines'), 'Before failed');
$why = '. The After command failed (exit code 1), so what Before stopped may still be stopped';
$under = array('dest' => 'backup/');
$early = 'Scheduled copies of tank/app and below: still running'.$why;
foreach (array('once', 'and again') as $time) same(array(1, array($early, $copied.$why), array('warning: '.$early.'.')), $parts($run($bad['after'] + $under, $time !== 'once'), 'code', 'log', 'said'), 'After failed, told '.$time);
// Told and logged before the first copy is sent, which can take hours.
$order = function() use ($read) { return preg_replace('/ .*/', '', preg_grep('/^(warning: |send -P -v (?!-n ))/', $read('calls.log'))); };
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$calls);
$copy($bad['after']);
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
same(array('warning:', 'send', 'send'), array_values($order()), 'a failed After, before the sends');
same(1, preg_match('/ still running\. The After command failed .*\n.* Replication of tank\/app@.* started: /', (string)file_get_contents(zfsmLogFile())), 'in the log too: '.file_get_contents(zfsmLogFile()));
// Its result is told as well where every one is or another problem joins it, and neither at Off.
$result = 'warning: 2 of 2 datasets copied to backup'.$why.'.';
foreach (array('all' => array('warning: '.$early.'.', $result), 'none' => array()) as $level => $expected) {
	file_put_contents($root.'/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\nschedule_notify=\"$level\"\n");
	same($expected, $run($bad['after'] + $under)['said'], 'a failed After at '.$level);
}
unlink($root.'/boot/config/plugins/zfs.master/zfs.master.cfg');
putenv('ZFSM_TEST_SNAP_FAIL=tank/app/db');
$joined = $copy($bad['after'])['said'];
putenv('ZFSM_TEST_SNAP_FAIL');
same(array('warning: '.$early.'.', 'warning: 1 of 2 datasets copied to backup'.$why.'. Not copied: tank/app/db.'), $joined, 'with another problem');
// One Unraid did not take is told by the result.
$command = array(array('The After command failed', '', true));
$now = function($fail) use ($command, $job) {
	putenv('ZFSM_TEST_NOTIFY_FAIL='.$fail);
	$wrong = zfsmScheduleCommandsTellNow($job, $command, zfsmScheduleNotifier($job['id']));
	putenv('ZFSM_TEST_NOTIFY_FAIL');
	return $wrong[0][2];
};
same(array(true, 'told'), array($now(1), $now(0)), 'one Unraid did not take');

// None run while no copy can start, as the copy above is due from another schedule that has not run yet.
$fresh();
$parent = array('id' => '0a1b2c3f', 'dataset' => '', 'dest' => 'backup/', 'every' => 'days', 'minute' => 0, 'hour' => 3) + $job;
$waits = $run(array('dataset' => 'tank/app/db') + $under + $both, false, array($parent));
same(array(array(), 1), array($waits['did'], preg_match('/^Scheduled copies under backup: 0 of 1 dataset\(s\) copied\. Not copied yet, because the copy of the dataset above each is missing \(tank\/app\/db\)/', $waits['log'][0])), 'a copy that waits for the one above it: '.$waits['log'][0]);

// One whose snapshot could not be taken is not copied; the other is.
putenv('ZFSM_TEST_SNAP_FAIL=tank/app/db');
$untaken = $copy($both);
putenv('ZFSM_TEST_SNAP_FAIL');
same(array(1, 'send tank/app', array('Scheduled copies under backup: 1 of 2 dataset(s) copied'), array('tank/app')), array($untaken['code'], end($untaken['did']), array(strtok($untaken['log'][0], '.')), $untaken['left']), 'one with no snapshot');
same(1, preg_match("/^- tank\/app\/db: cannot create snapshot 'tank\/app\/db@auto-[0-9]+': out of space/", $untaken['lines'][0]), 'told why: '.$untaken['lines'][0]);

// One whose copy doesn't start leaves no snapshot: another replication of it runs, or it is set to None as Before runs.
$busy = proc_open(array('flock', '-o', zfsmJobLockFile('tank/app/db', 'replicate'), 'sh', '-c', 'echo >> '.$calls.'.busy; exec sleep 60'), array(1 => array('file', '/dev/null', 'w')), $pipes);
for ($until = microtime(true) + 10; !is_file($calls.'.busy') && microtime(true) < $until; usleep(10000)) clearstatcache();
same(array(1, array_slice($sent, 0, 4), array('tank/app')), $parts($copy($both), 'code', 'did', 'left'), 'one with another replication running');
// None run while the only copy to make has one running, as it takes no snapshot.
$alone = $run(array('dataset' => 'tank/app/db') + $under + $both);
same(array(1, array(), 1), array($alone['code'], $alone['did'], preg_match('/tank\/app\/db to backup\/tank\/app\/db not started: another replication of this dataset was still running/', $alone['log'][0])), 'the only one busy: '.$alone['log'][0]);
proc_terminate($busy);
$none = array('id' => '0a1b2c3e', 'dataset' => 'tank/app/db', 'dest' => '/', 'every' => 'none', 'minute' => 0, 'keep' => 0) + $job;
$set = array('dest' => 'backup/', 'before' => 'cp '.$work.'/none.json '.zfsmScheduleFile()) + $both + $job;
file_put_contents($work.'/none.json', json_encode(array($set, $none)));
same(array(0, array('snapshot 2', 'AFTER', 'send tank/app'), array('Scheduled copies under backup: 1 of 1 dataset(s) copied'), array('tank/app')), $parts($copy($set), 'code', 'did', 'log', 'left'), 'one set to None meanwhile');

// One held by a parity check that starts meanwhile keeps its snapshot, for the first run after the check, as with no commands.
mkdir($root.'/var/local/emhttp', 0755, true);
file_put_contents($work.'/var.ini', "mdState=\"STARTED\"\nfsState=\"Started\"\nmdResync=\"976762552\"\nmdResyncPos=\"1200\"\nmdResyncAction=\"check P\"\n");
$check = $copy(array('dest' => 'disk1/', 'before' => 'cp '.$work.'/var.ini '.$root.'/var/local/emhttp/var.ini') + $both);
unlink($root.'/var/local/emhttp/var.ini');
same(array(0, array('snapshot 2', 'AFTER'), array('Scheduled copies under disk1: 0 of 2 dataset(s) copied. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/app, tank/app/db)')),
	$parts($check, 'code', 'did', 'log'), 'held by a check');
same(array('tank/app '.zfsmKeepTag('', 'disk1/'), 'tank/app/db '.zfsmKeepTag('', 'disk1/')), $check['left'], 'its snapshots stay, tagged for that copy');
// One snapshot of each for the snapshot runs below to remove.
$run(array());
if (!function_exists('pcntl_async_signals')) {
	echo "schedule commands: the array stop's cases were not run (no ZFSM_TEST_PCNTL)\n";
	exit(0);
}
// An array stop during Before: it is ended at once, no snapshot is taken, and After runs. No notification goes out as the array stops.
zfsmJobStoppable();
$stop = 'kill -USR1 '.getmypid();
$stopped = $run(array('before' => $says('BEFORE').'; '.$stop.'; sleep 60') + $both);
same(array(array('BEFORE', 'AFTER'), array('Scheduled snapshots of 0 of 2 dataset(s) (tank/app and below) taken. The Before command was stopped, as the array is stopping. Stopped: the array is stopping. The next run takes the rest'), array(), true),
	array($stopped['did'], $stopped['log'], $stopped['said'], $stopped['took'] < 20), 'stopped during Before');
same(0, $stopped['code'], 'which is no problem of the schedule\'s');
// While it waits for another schedule's commands: neither runs.
$GLOBALS['zfsm_stopping'] = false;
$other = proc_open(array('flock', '-o', zfsmJobDir('schedule').'/commands.lock', 'sh', '-c', 'echo >> '.$calls.'.held; sleep 1; '.$stop.'; exec sleep 30'), array(1 => array('file', '/dev/null', 'w')), $pipes);
for ($until = microtime(true) + 10; !is_file($calls.'.held') && microtime(true) < $until; usleep(10000)) clearstatcache();
$stopped = $run($both);
same(array(array(), array('Scheduled snapshots of 0 of 2 dataset(s) (tank/app and below) taken. Stopped: the array is stopping. The next run takes the rest'), true), array($stopped['did'], $stopped['log'], $stopped['took'] < 15), 'stopped as it waits');
proc_terminate($other);
// During After: it gets a few seconds more, and one that needs longer is ended.
$GLOBALS['zfsm_stopping'] = false;
$stopped = $run(array('after' => $stop.'; sleep 2; '.$says('AFTER')) + $both);
same(array(array('BEFORE', 'snapshot 2', 'AFTER', 'destroy 1', 'destroy 1'), array($taken)), $parts($stopped, 'did', 'log'), 'stopped during an After that ends soon');
$GLOBALS['zfsm_stopping'] = false;
$stopped = $run(array('after' => $stop.'; sleep 60') + $both);
same(array(array($taken.'. The After command was stopped, as the array is stopping, so what Before stopped may still be stopped'), true), array($stopped['log'], $stopped['took'] < 20), 'stopped during one that doesn\'t');
// During After of a run that copies: nothing is sent, and the snapshots stay, as removing many could outlast the stop's grace.
$GLOBALS['zfsm_stopping'] = false;
$stopped = $copy(array('after' => $stop.'; '.$says('AFTER')) + $both);
same(array(array('BEFORE', 'snapshot 2', 'AFTER'), $both_left), $parts($stopped, 'did', 'left'), 'copies stopped during After');
echo "schedule commands: all passed\n";
