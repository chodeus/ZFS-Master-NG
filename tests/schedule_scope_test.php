<?php
// Datasets of a dataset's own snapshots and copies under a dataset (include/ZFSMScheduleScope.php): This dataset only and Only those below, through the
// real store, Save, runs, a rename and a destroy, with the fake zfs's pools (ZFSM_TEST_REPL_DIR).

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

// Unraid's nchan publish, which a run calls as it sends.
function publish($channel, $message) {
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-scope-'.getmypid().'-'.bin2hex(random_bytes(4));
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
$root = $work.'/root';
$GLOBALS['zfsm_root'] = $root;
$GLOBALS['zfsm_ssh_dir'] = $work.'/ssh';
mkdir($root.'/boot/config/plugins/zfs.master', 0700, true);
mkdir($root.'/usr/local/sbin', 0700, true);
mkdir($root.'/var/log', 0700, true);
file_put_contents($root.'/usr/local/sbin/update_cron', "#/bin/bash\n");
require_once __DIR__.'/fixtures/schedules_stored.php';
require_once __DIR__.'/fixtures/schedule_rows.php';

$cfg = array('snap_prefix' => 'auto-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1, 'replica_accept' => '', 'replica_keep' => 0);
$t = 1800000000;
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
// A server as new: no schedule, log or run before, and tank/a with a dataset two levels below it, one with its own schedule and one with None.
$fresh = function($more = array(), $props = array(), $marks = array()) use ($work, $pool) {
	exec('rm -rf '.escapeshellarg($work.'/state').' '.escapeshellarg(zfsmScheduleFile()).' '.escapeshellarg(zfsmLogFile()).' '.escapeshellarg($work.'/calls.log').' '.escapeshellarg($work.'/notify.log'));
	clearstatcache();
	$pool('datasets', array_map(function($name) { return $name."\tfilesystem"; }, array_merge(array('tank', 'tank/a', 'tank/a/x', 'tank/a/x/y', 'tank/a/own', 'tank/a/off', 'tank/b', 'usb', 'backup'), $more)));
	$pool('props', $props);
	$pool('marks', $marks);
	$pool('holds', array());
};
$part = function($every, $time = '', $datasets = '', $under = '') {
	return array('every' => $every, 'time' => $time, 'days' => $every === 'days' ? '0,1,2,3,4,5,6' : '', 'keep' => 0, 'copy_keeps' => null, 'under' => $under, 'server' => '', 'datasets' => $datasets);
};
$default = $part('default');
$save = function($zdataset, $snapshots, $copies) use ($cfg) { return zfsmScheduleDialogSave($zdataset, $snapshots, $copies, $cfg); };
$saved = function($zdataset, $snapshots, $copies) use ($save) { same('', $save($zdataset, $snapshots, $copies)['why'], 'saved for '.$zdataset); };
$job = function($zdataset, $kind = 'zfsmScheduleSnapshotsOnly') { return array_values(zfsmScheduleOwn(zfsmTestStored(), $zdataset, $kind))[0] ?? null; };
// The datasets a run of $id took a snapshot of, or in $into the copies made, each a holder said as one.
$ran = function($id, $at, $code = 0) use ($work, $cfg, $read) {
	@unlink($work.'/calls.log');
	same($code, zfsmScheduleRun($id, $cfg, $at), 'the run of '.$id.': '.@file_get_contents(zfsmLogFile()));
	$took = array();
	foreach (preg_grep('/^snapshot /', $read('calls.log')) as $line) if (preg_match_all('~ ([^ @]+)@~', $line, $names)) $took = array_merge($took, $names[1]);
	return $took;
};
$under = function($into) use ($read) {
	$made = array();
	foreach ($read('pool/datasets') as $line) {
		$name = explode("\t", $line)[0];
		if (strpos($name, $into.'/') === 0) $made[] = substr($name, strlen($into) + 1).(zfsmReplicaHolder(array('server' => ''), $name) ? ' (holder)' : '');
	}
	sort($made, SORT_STRING);
	return $made;
};

// Snapshots: what the dataset's own run and Snapshot Every Dataset's take, each dataset once, with a dataset made after Save.
$everything = array('tank/a', 'tank/a/x', 'tank/a/x/y', 'tank/a/new', 'tank/b');
$own_takes = array('' => array('tank/a', 'tank/a/x', 'tank/a/x/y', 'tank/a/new'), 'below' => array('tank/a'), 'self' => array('tank/a/x', 'tank/a/x/y', 'tank/a/new'));
$others = array('' => array('tank/b'), 'below' => array('tank/a/x', 'tank/a/x/y', 'tank/b', 'tank/a/new'), 'self' => array('tank/b'));
$said = array('' => 4, 'below' => 1, 'self' => 3);
foreach (array(false, true) as $on) foreach ($own_takes as $out => $takes) {
	$case = ($out === '' ? 'both' : 'without '.$out).($on ? ', Snapshot Every Dataset on' : '');
	$fresh();
	if ($on) same('', zfsmScheduleSnapshotSave('', 'days', '03:00', '0,1,2,3,4,5,6', 0, $cfg)['why'], 'the default saved');
	$saved('tank/a/own', $part('days', '04:00'), $default);
	$saved('tank/a/off', $part('none'), $default);
	$answer = $save('tank/a', $part('days', '05:00', $out), $default);
	same(array('', 1), array($answer['why'], preg_match('/^Saved: a snapshot of each of '.($said[$out] - ($out === 'below' ? 0 : 1)).' dataset\(s\) /', $answer['said'])), $case.', Save counts what a run takes: '.$answer['said']);
	same($out === '' ? 'none' : $out, $job('tank/a')['leave_out'] ?? 'none', $case.', the record');
	file_put_contents($work.'/pool/datasets', "tank/a/new\tfilesystem\n", FILE_APPEND);
	same($takes, $ran($job('tank/a')['id'], $t), $case.', its own run');
	same(array('tank/a/own'), $ran($job('tank/a/own')['id'], $t + 60), $case.', the one below with its own');
	if ($on) same($others[$out], $ran($job('')['id'], $t + 120), $case.', the default\'s run');
	// Settings' list shows the record, with no Leave Out line of a default's.
	same(array(1, false), array(count(zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), array('' => 'tank/a and below', 'below' => 'tank/a only', 'self' => 'Below tank/a')[$out])), strpos(zfsmSchedulesHtml($cfg), 'Leaves out')), $case.', listed');
}

// Copies under usb, with Replicate Every Dataset under backup: what each makes, and an empty holder in place of a dataset it leaves out.
$made = array('' => array(array('tank (holder)', 'tank/a', 'tank/a/x', 'tank/a/x/y'), array('tank (holder)', 'tank/b')),
	'below' => array(array('tank (holder)', 'tank/a'), array('tank (holder)', 'tank/a (holder)', 'tank/a/x', 'tank/a/x/y', 'tank/b')),
	'self' => array(array('tank (holder)', 'tank/a (holder)', 'tank/a/x', 'tank/a/x/y'), array('tank (holder)', 'tank/b')));
foreach ($made as $out => $expected) {
	$fresh();
	same('', zfsmScheduleCopiesSave('backup', 'days', '03:00', '0,1,2,3,4,5,6', 0, $cfg)['why'], 'Replicate Every Dataset saved');
	$saved('tank/a/own', $default, $part('none'));
	$saved('tank/a/off', $default, $part('none'));
	$saved('usb', $default, $part('none'));
	$saved('tank/a', $default, $part('days', '05:00', $out, 'usb'));
	$ran($job('tank/a', 'zfsmScheduleCopiesUnder')['id'], $t);
	$ran($job('', 'zfsmScheduleCopiesUnder')['id'], $t + 60);
	same($expected, array($under('usb'), $under('backup')), 'copies '.($out === '' ? 'of both' : 'without '.$out));
}

// Each Keep counts the snapshots of only the datasets its schedule takes.
$keeps = array();
foreach (array('', 'below', 'self') as $out) {
	$fresh();
	zfsmScheduleSnapshotSave('', 'days', '03:00', '0,1,2,3,4,5,6', 2, $cfg);
	$saved('tank/a', array('keep' => 1) + $part('days', '05:00', $out), $default);
	$ran($job('')['id'], $t);
	$ran($job('tank/a')['id'], $t + 60);
	$shown = zfsmKeepShown(array('tank/a@any', 'tank/a/x@any'), $cfg);
	foreach (array('tank/a', 'tank/a/x') as $zdataset) $keeps[$out][] = array_values(array_unique(array_column(array_filter($shown, function($name) use ($zdataset) {
		return strpos($name, $zdataset.'@') === 0; }, ARRAY_FILTER_USE_KEY), 'title')));
}
$of = function($what, $keep) { return array('Snapshots to keep of '.$what.': the newest '.$keep); };
$mine = $of('the snapshot schedule of tank/a', 1);
$every = $of('Snapshot Every Dataset', 2);
same(array('' => array($mine, $mine), 'below' => array($mine, $every), 'self' => array(array(), $mine)), $keeps, 'whose Keep a dataset goes by');

// Two at one minute: refused only where both can take one dataset.
$at = function($snapshots, $copies) use ($fresh, $save, $part) {
	$fresh();
	return $save('tank/a', $part('days', '05:00', $snapshots), $part('days', '05:00', $copies, 'usb'))['why'];
};
$clash = 'Nothing was saved: Replication: the snapshot schedule of tank/a (every day at 05:00) starts then too; pick another time';
same(array($clash, $clash, $clash, $clash, $clash, '', ''), array($at('', ''), $at('', 'below'), $at('self', ''), $at('below', 'below'), $at('self', 'self'), $at('below', 'self'), $at('self', 'below')),
	'snapshots and copies of one dataset at one minute');
// Snapshot Every Dataset reaches those below past This dataset only: its minute is taken for copies that take them too.
$past = function($copies) use ($fresh, $save, $part, $cfg) {
	$fresh();
	zfsmScheduleSnapshotSave('', 'days', '05:00', '0,1,2,3,4,5,6', 0, $cfg);
	return $save('tank/a', $part('days', '06:00', 'below'), $part('days', '05:00', $copies, 'usb'))['why'];
};
$starts = 'Nothing was saved: Replication: Snapshot Every Dataset (every day at 05:00) starts then too; pick another time';
same(array($starts, $starts, ''), array($past(''), $past('self'), $past('below')), 'the default beside copies of those below');
// A Replicate repeat of the dataset itself, to another place at that minute, or making the copy its Copy Under would.
$repeat = function($dest, $out) use ($fresh, $save, $part, $default) {
	$fresh();
	$repeats = array('0000000a' => array('id' => '0000000a', 'dataset' => 'tank/a', 'dest' => $dest, 'server' => '', 'every' => 'days', 'minute' => 0, 'hour' => 5, 'days' => range(0, 6), 'keep' => 0));
	same(array('', $repeats), array(zfsmScheduleChange(function() use ($repeats) { return $repeats; })['why'], zfsmScheduleRead()['valid']), 'the repeat stored');
	return $save('tank/a', $default, $part('days', '05:00', $out, 'usb'))['why'];
};
same(array('Nothing was saved: Replication: the copy to backup/a (every day at 05:00) starts then too; pick another time', '', 'Nothing was saved: Replication: tank/a has a schedule of its own for that copy', ''),
	array($repeat('backup/a', ''), $repeat('backup/a', 'self'), $repeat('usb/tank/a', ''), $repeat('usb/tank/a', 'self')), 'beside a repeat of the dataset');

// By hand: a snapshot of the dataset alone can take the name of only a run that takes it.
$hand = function($out) use ($fresh, $saved, $part, $default, $cfg) {
	$fresh();
	$saved('tank/a', $part('days', '05:00', $out), $default);
	$five = strtotime('2027-01-15 05:00:00') - 20;
	return array_map(function($what) use ($cfg, $five) { return zfsmScheduleHandClash($what[0], $what[1], array('snap_pattern' => 'YmdHi') + $cfg, $five + 20, 'this snapshot') !== ''; },
		array(array('tank/a', false), array('tank/a', true), array('tank/a/x', false)));
};
same(array('' => array(true, true, true), 'below' => array(true, true, false), 'self' => array(false, true, true)), array_map($hand, array('' => '', 'below' => 'below', 'self' => 'self')),
	'a snapshot by hand of tank/a, of it and below, of tank/a/x, in the minute of the run');

// Past This dataset only, the default takes those below: a snapshot by hand of it and below can take the name of the default's run.
$fresh();
same('', zfsmScheduleSnapshotSave('', 'days', '05:00', '0,1,2,3,4,5,6', 0, $cfg)['why'], 'the default saved');
$saved('tank/a', $part('days', '06:00', 'below'), $default);
same(array(false, true), array_map(function($below) use ($cfg) { return zfsmScheduleHandClash('tank/a', $below, array('snap_pattern' => 'YmdHi') + $cfg, strtotime('2027-01-15 05:00:00'), 'this snapshot') !== ''; },
	array(false, true)), 'by hand, of tank/a alone and with those below');

// What leaves out the dataset itself does not stop a schedule of only those below; gone, it still does.
$theirs = array("tank/a@autosnap_2027-01-15_00:00:00_daily\t9101\t900");
$tries = array();
foreach (array('sanoid' => array(array(), $theirs), 'read only' => array(array("tank/a\treadonly\ton", "tank/a/x\treadonly\toff", "tank/a/x/y\treadonly\toff"), array())) as $why => list($props, $marks)) {
	foreach (array('', 'self') as $out) {
		$fresh(array(), $props, $marks);
		$saved('tank/a/own', $part('none'), $default);
		$saved('tank/a/off', $part('none'), $default);
		$answer = $save('tank/a', $part('days', '05:00', $out), $default);
		$tries[$why.' '.$out] = $answer['why'] !== '' ? $answer['why'] : array((bool)strpos($answer['said'], 'Take Over'), $ran($job('tank/a')['id'], $t, $why === 'sanoid' && $out === '' ? 1 : 0), preg_match('/Not taken: tank\/a /', file_get_contents(zfsmLogFile())));
	}
}
same(array('sanoid ' => array(true, array('tank/a/x', 'tank/a/x/y'), 1), 'sanoid self' => array(false, array('tank/a/x', 'tank/a/x/y'), 0),
	'read only ' => 'Nothing was saved: Snapshots: tank/a is Read Only. Scheduled snapshots and copies skip it', 'read only self' => array(false, array('tank/a/x', 'tank/a/x/y'), 0)), $tries, 'a dataset runs would skip');
$fresh();
same('Nothing was saved: Snapshots: tank/gone is gone', $save('tank/gone', $part('days', '05:00', 'self'), $default)['why'], 'one that is gone');
same('Nothing was saved: Replication: usb is in pool usb, where its copy would go', $save('usb', $default, $part('days', '05:00', 'self', 'usb'))['why'], 'one in the pool it copies into');

// Copies of only those below don't wait for the Take Over of the dataset itself: a holder goes in its place.
$waits = array();
foreach (array('' => 1, 'self' => 0) as $out => $code) {
	$fresh(array(), array(), $theirs);
	$saved('tank/a', $default, $part('days', '05:00', $out, 'usb'));
	$ran($job('tank/a', 'zfsmScheduleCopiesUnder')['id'], $t, $code);
	$waits[$out] = $under('usb');
}
same(array('' => array('tank (holder)'), 'self' => array('tank (holder)', 'tank/a (holder)', 'tank/a/off', 'tank/a/own', 'tank/a/x', 'tank/a/x/y')), $waits, 'copies below one with Sanoid snapshots');

// Nothing below to take is no problem; one below that follows it and is left out is.
$log = function() { return preg_replace('/^.*?: (?=Scheduled)/', '', file(zfsmLogFile(), FILE_IGNORE_NEW_LINES)[0]); };
$fresh();
$saved('tank/b', $part('days', '05:00', 'self'), $default);
$none = array(zfsmScheduleRun($job('tank/b')['id'], $cfg, $t), $log());
$pool('datasets', array_merge($read('pool/datasets'), array("tank/b/z\tfilesystem")));
$pool('props', array("tank/b/z\tmountpoint\tlegacy"));
@unlink(zfsmLogFile());
array_push($none, zfsmScheduleRun($job('tank/b')['id'], $cfg, $t + 60), $log());
same(array(0, 'Scheduled snapshots of tank/b not taken: no dataset below it follows its schedule', 1, 'Scheduled snapshots of tank/b not taken: tank/b/z is mounted legacy. Scheduled snapshots and copies skip it'), $none,
	'a run with none to take');

// Its dataset gone since: a problem, with what to do.
same('', zfsmScheduleChange(function($jobs) use ($job) { return array($job('tank/b')['id'] => array('dataset' => 'tank/gone') + $job('tank/b')); })['why'], 'stored for one that is gone');
@unlink(zfsmLogFile());
same(array(1, 'Scheduled snapshots of tank/gone not taken: tank/gone is gone. Remove its schedule in Settings'), array(zfsmScheduleRun($job('tank/gone')['id'], $cfg, $t + 120), $log()), 'a run of one that is gone');

// A saved schedule changed to This dataset only hands those below to the one above, which may then start with the other part, in either part.
foreach (array(array('06:00', '05:00', 'below', ''), array('05:00', '06:00', '', 'below')) as list($snapshots, $copies, $snap_out, $copy_out)) {
	$fresh();
	if ($snap_out !== '') zfsmScheduleSnapshotSave('', 'days', '05:00', '0,1,2,3,4,5,6', 0, $cfg);
	else zfsmScheduleCopiesSave('backup', 'days', '05:00', '0,1,2,3,4,5,6', 0, $cfg);
	$saved('tank/a', $part('days', $snapshots), $part('days', $copies, '', 'usb'));
	$before = file_get_contents(zfsmScheduleFile());
	$why = $save('tank/a', $part('days', $snapshots, $snap_out), $part('days', $copies, $copy_out, 'usb'))['why'];
	$pair = $snap_out !== '' ? array('Snapshot Every Dataset', 'the copies of tank/a and below') : array('Replicate Every Dataset', 'the snapshot schedule of tank/a');
	same(true, in_array($why, array('Nothing was saved: for '.$pair[0].', '.$pair[1].' (every day at 05:00) starts then too; pick another time', 'Nothing was saved: for '.$pair[1].', '.$pair[0].' (every day at 05:00) starts then too; pick another time'), true), 'handed to one that starts with the other part: '.$why);
	same($before, file_get_contents(zfsmScheduleFile()), 'and the file stays as it was');
}

// Two whose copies meet only below a dataset that takes This dataset only: refused whichever is saved second, or when that choice is made on the one
// between them.
$fresh(array('a', 'a/x'));
$set = function($jobs) { $by = array(); foreach ($jobs as $n => $one) $by['bbbb000'.$n] = $one + array('id' => 'bbbb000'.$n, 'server' => '', 'every' => 'days', 'minute' => $n, 'hour' => 5, 'days' => range(0, 6), 'keep' => 0); return $by; };
$meet = function(...$jobs) use ($set) { $by = $set($jobs); $last = array_pop($by); return zfsmScheduleSame($by, $last); };
$every = array('dataset' => '', 'dest' => 'usb/');
$takes = array('dataset' => 'tank/a', 'dest' => 'backup/');
$only = $takes + array('leave_out' => 'below');
$pool = array('dataset' => 'a', 'dest' => 'usb/tank/');
$names = function($theirs, $what, $mine) { return 'copies of datasets below '.$theirs.' ('.$what.', every day at 05:00) have the names this would give those of datasets below '.$mine.'; remove that schedule in Settings first, or pick another Copy Under'; };
$first = $names('tank/a', 'Replicate Every Dataset', 'a');
same(array($first, $names('a', 'the copies of a and below', 'tank/a'), '', ''),
	array($meet($every, $only, $pool), $meet($pool, $only, $every), $meet($every, $only, array('leave_out' => 'below') + $pool), $meet($every, $takes, $pool)), 'where copies meet below This dataset only');
same(array(1, ''), array(preg_match('/^for .*, copies of datasets below (tank\/)?a \(.* have the names this would give/', zfsmScheduleNewClash($set(array($every, $takes, $pool)), $set(array($every, $only, $pool)), $cfg)),
	zfsmScheduleNewClash($set(array($every, $only, $pool)), $set(array($every, $takes, $pool)), $cfg)), 'nor made on the one between them');
// Replicate Every Dataset may copy under the copy of a pool's own dataset that takes This dataset only, as nothing below it is copied there.
$own = array('dataset' => 'tank', 'dest' => 'usb/');
$into = array('dataset' => '', 'dest' => 'usb/tank/');
same(array('', '', 1, 1), array($meet($own + array('leave_out' => 'below'), $into), $meet($into, $own + array('leave_out' => 'below')), preg_match('/^Copy Under usb\/tank is the copy of tank /', $meet($own, $into)),
	preg_match('/^Replicate Every Dataset copies under usb\/tank /', $meet($into, $own))), 'under the copy of one');

// A new name too long for the bookmark a copy keeps is refused only where the dataset is copied.
$long = 'tank/'.str_repeat('n', 225);
$renamed = array();
foreach (array('', 'self') as $out) {
	$fresh();
	$saved('tank/b', $default, $part('days', '05:00', $out, 'usb'));
	$renamed[$out] = array_values(renameDataset('tank/b', $long, 0, $cfg)['failed']);
}
same(array('' => array('Nothing was renamed: the names of '.$long.' and its copy usb/'.$long.' would be too long for the bookmark a copy keeps; pick a shorter name'), 'self' => array()), $renamed, 'renamed to a long name');

// A rename takes the choice and the copies along, the holders of those left out too; a destroy removes it.
foreach (array('below' => array(array('tank (holder)', 'tank/z'), array('tank (holder)', 'tank/b', 'tank/z (holder)', 'tank/z/w', 'tank/z/w/y')),
	'self' => array(array('tank (holder)', 'tank/z (holder)', 'tank/z/w', 'tank/z/w/y'), array('tank (holder)', 'tank/b'))) as $out => $expected) {
	$fresh();
	zfsmScheduleCopiesSave('backup', 'days', '03:00', '0,1,2,3,4,5,6', 0, $cfg);
	foreach (array('tank/a/own', 'tank/a/off', 'usb') as $off) $saved($off, $default, $part('none'));
	$saved('tank/a', $part('days', '06:00', $out), $part('days', '05:00', $out, 'usb'));
	$ran($job('tank/a', 'zfsmScheduleCopiesUnder')['id'], $t);
	$ran($job('', 'zfsmScheduleCopiesUnder')['id'], $t + 60);
	same(array(array(), array()), array(renameDataset('tank/a', 'tank/z', 0, $cfg)['failed'], renameDataset('tank/z/x', 'tank/z/w', 0, $cfg)['failed']), 'renamed, without '.$out);
	same(array($out, $out, $expected), array($job('tank/z')['leave_out'], $job('tank/z', 'zfsmScheduleCopiesUnder')['leave_out'], array($under('usb'), $under('backup'))), 'after a rename, without '.$out);
	same(array(), destroyDataset('tank/z', 1)['failed'], 'destroyed');
	same(array(null, null), array($job('tank/z'), $job('tank/z', 'zfsmScheduleCopiesUnder')), 'its schedules go with it');
}
// On another server: a rename says each copy that stays, of the dataset and of those below it that follow another.
$record = array('id' => 'aaaa0001', 'dataset' => 'tank/a', 'dest' => 'one/', 'server' => 'near', 'every' => 'days', 'minute' => 0, 'hour' => 5, 'days' => range(0, 6), 'keep' => 0);
$jobs = array('aaaa0001' => $record + array('leave_out' => 'below'), 'aaaa0002' => array('id' => 'aaaa0002', 'dataset' => '', 'dest' => 'two/', 'server' => 'far') + $record);
same(array('near' => array('aaaa0001'), 'far' => array('aaaa0002')), array_map(function($on) { return array_column($on, 'id'); }, zfsmScheduleCopiesOnServers('tank/a', $jobs)), 'copies on two servers');
$jobs['aaaa0001']['leave_out'] = 'self';
same(array('near'), array_keys(zfsmScheduleCopiesOnServers('tank/a', $jobs)), 'and on one');

// The record: either word, only on a dataset's own that repeats; Save refuses any other, and None keeps none.
$with = function($out, $more = array()) use ($record) { return array('leave_out' => $out) + $more + array('dest' => '', 'server' => '') + $record; };
same(array(true, true, true, false, false, false, false, false, false), array_map('zfsmScheduleValid', array($with('below'), $with('self'), $with('self', array('dest' => 'backup/')), $with(''), $with('both'),
	$with('self', array('dataset' => '')), $with('self', array('every' => 'none')), $with('self', array('dest' => 'backup/a')), $with(array('self')))), 'which records are valid');
$fresh();
same('Nothing was saved: Snapshots: Datasets has no such choice now; reload the page and pick again', $save('tank/a', $part('days', '05:00', 'both'), $default)['why'], 'a choice the page does not offer');
$saved('tank/a', $part('none', '', 'self'), $part('none', '', 'below'));
same(array(false, false), array(isset($job('tank/a')['leave_out']), isset($job('tank/a', 'zfsmScheduleCopiesUnder')['leave_out'])), 'None has no such choice');
// Convert New Folders makes datasets below, which This dataset only leaves out: refused beside it in either part.
$convert = function($snapshots, $copies) use ($part, $cfg) {
	return zfsmScheduleDialogSave('tank/a', $part('days', '05:00', $snapshots) + array('convert' => true, 'reviewed' => true, 'turns_on' => ''), $part('days', '06:00', $copies, 'usb'), array('destructive_mode' => 1) + $cfg)['why'];
};
$refused = 'Nothing was saved: Convert New Folders makes datasets below tank/a, which This dataset only leaves out. Untick it or pick another choice under Datasets';
same(array($refused, $refused, ''), array($convert('below', ''), $convert('self', 'below'), $convert('self', '')), 'beside Convert New Folders');

// What the pages say of each choice, in both parts: Save's answer, the dialog opened again, Settings' row and the run's log line.
$preview = function($zdataset) use ($cfg) {
	$preview = zfsmScheduleDialogPreview($zdataset, $cfg);
	return array(array_intersect_key($preview, array('datasets' => 0, 'below' => 0)), array_intersect_key($preview['copies'], array('datasets' => 0, 'below' => 0)));
};
$off = array('Snapshot Every Dataset, which is off: no scheduled snapshots', 'Replicate Every Dataset, which is off: no scheduled copies');
$taken = array('' => array('3', 'tank/a and below', 'tank/a and below', '2'), 'below' => array('1', 'tank/a only', 'tank/a only', '1'), 'self' => array('2', 'those below tank/a', 'Below tank/a', '2'));
foreach ($taken as $out => list($count, $whose, $row)) {
	$fresh();
	$saved('tank/a/own', $part('days', '05:00'), $part('none'));
	$saved('tank/a/off', $part('none'), $part('none'));
	$answer = $save('tank/a', $part('days', '05:00', $out), $part('days', '06:00', $out, 'usb'));
	same(array(true, 1, 1), array($answer['saved'], substr_count($answer['said'], 'Saved: a snapshot of each of '.$count.' dataset(s) ('.$whose.') every day at 05:00'),
		substr_count($answer['said'], 'Saved: a copy of each of '.$count.' dataset(s) ('.$whose.') under usb every day at 06:00')), 'Save\'s answer, without '.$out.': '.$answer['said']);
	$follow = '. Datasets below without their own schedule follow ';
	same($out === 'below' ? array(2, 1, 1) : array(0, 0, 0), array_map(function($text) use ($answer) { return substr_count($answer['said'], $text); }, array($follow, $follow.$off[0], $follow.$off[1])), 'and what those below follow now, only when it leaves them');
	same(array(array('datasets' => $out, 'below' => $off[0]), array('datasets' => $out, 'below' => $off[1])), $preview('tank/a'), 'the dialog opened again, without '.$out);
	same(array('Snapshots', 'Copies'), array_column(zfsmTestScheduleRowsOf(zfsmSchedulesHtml($cfg), $row), 0), 'its rows in Settings, without '.$out);
	same(1, substr_count(zfsmSchedulesHtml($cfg), ' data-what="The copies of '.$whose.' under usb, every day at 06:00" data-with-keep'), 'and Run Now there, without '.$out);
	@unlink(zfsmLogFile());
	same(0, zfsmScheduleRun($job('tank/a')['id'], $cfg, $t), 'its run');
	same('Scheduled snapshots of '.$count.' of '.$count.' dataset(s) ('.$whose.') taken', $log(), 'and its log line, without '.$out);
}
// What those below follow past This dataset only: the schedule above; else the default, a pool's own dataset's too, which that leaves out itself.
$fresh();
zfsmScheduleSnapshotSave('', 'days', '03:00', '0,1,2,3,4,5,6', 0, $cfg, ZFSM_SCHEDULE_COUNT_WAIT, array('b'));
$saved('tank/a', $part('days', '05:00', 'below'), $default);
$saved('tank/a/x', $part('days', '06:00', 'below'), $default);
$every = 'Snapshot Every Dataset, every day at 03:00; it keeps all it takes';
same(array($every, $every, $every.'. Its Leave Out leaves out b', 'Snapshot Every Dataset, which leaves them out (Leave Out: b): no scheduled snapshots'),
	array_map(function($zdataset) use ($preview) { return $preview($zdataset)[0]['below']; }, array('tank/a', 'tank/a/x', 'tank', 'tank/b')), 'what those below follow');
$saved('tank/a', $part('days', '05:00', 'self'), $default);
same(array('the snapshot schedule of tank/a, every day at 05:00; it keeps all it takes', 'below'), array($preview('tank/a/x')[0]['below'], $preview('tank/a/x')[0]['datasets']), 'and below Only those below');
// Copies: a pool's own dataset has the default's Leave Out beside it, and no run copies those in the pool its copies go to.
$fresh(array('backup/media'));
zfsmScheduleCopiesSave('backup', 'days', '03:00', '0,1,2,3,4,5,6', 0, $cfg, null, '', ZFSM_SCHEDULE_COUNT_WAIT, array('b', 'c*'));
$every = 'Replicate Every Dataset, under backup every day at 03:00; it keeps all its snapshots';
$none = 'Replicate Every Dataset, which leaves out pool backup, where its copies go: no scheduled copies';
same(array($every, $every.'. Its Leave Out leaves out b, c*', $none, $none),
	array_map(function($zdataset) use ($preview) { return $preview($zdataset)[1]['below']; }, array('tank/a', 'tank', 'backup/media', 'backup')), 'what copies of those below follow');
$answer = $save('backup/media', $default, $part('days', '06:00', 'below', 'usb'))['said'];
same(1, substr_count($answer, 'Datasets below without their own schedule follow '.$none), 'and in Save\'s answer: '.$answer);
same($none, zfsmScheduleDialogPreview('backup/media', $cfg)['copies']['inherited'], 'Default says so too');
// Copies' After that failed is told before they are sent, by whose they are.
foreach (array('' => 'tank/a and below', 'below' => 'tank/a only', 'self' => 'those below tank/a') as $out => $whose) {
	$told = array();
	zfsmScheduleCommandsTellNow(($out === '' ? array() : array('leave_out' => $out)) + $record, array(array('After failed', 'x', true)), function($title, $text) use (&$told) { $told[] = $text; return true; });
	same(array('Scheduled copies of '.$whose.': still running. After failed.'), $told, 'a failed After, without '.$out);
}

echo "schedule scope tests passed\n";
