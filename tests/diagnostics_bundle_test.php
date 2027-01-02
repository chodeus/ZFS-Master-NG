<?php
// The diagnostics zip through the real collectors, rewrite, zip and scripts/diagnostics.php, on a made-up server whose every
// private name holds "canary" in some case: one search of the unpacked zip finds a leak.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
// This test's script runs write zips into /boot/logs, and only while it is empty, so nothing there is another's. The test removes the
// zips it made, by their names.
zfsmTestScratch('/boot/logs');
if (array_diff(scandir('/boot/logs'), array('.', '..'))) {
	fwrite(STDERR, "FAILED: /boot/logs must be empty\n");
	exit(1);
}
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';
require_once __DIR__.'/../zfs.master/include/ZFSMDiagnostics.php';
// The log lines below are made by the plugin's own function for them.
require_once __DIR__.'/../zfs.master/include/ZFSMImpact.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

function has($needle, $text, $message) {
	if (strpos($text, $needle) !== false) return;
	fwrite(STDERR, "FAILED: $message\nExpected to find: $needle\nIn: $text\n");
	exit(1);
}

// Words and digits only: the second net keeps the plugin's own paths under it as they are on a server.
$work = sys_get_temp_dir().'/zfsm-test-'.getmypid().'-'.random_int(100000, 999999);
$root = $work.'/root';
mkdir($work.'/bin', 0700, true);
$made = array('/boot/logs/canarytower-diagnostics-20260102-1000.zip');
// The script's own pruning may have removed one already: PHP remembers the file as it last saw it.
$clear_logs = function() use (&$made) { clearstatcache(); foreach ($made as $zip) if (is_file($zip)) @unlink($zip); };
register_shutdown_function(function() use ($work, $clear_logs) { exec('rm -rf '.escapeshellarg($work)); $clear_logs(); });
// The fixture's zfs and zpool behind wrappers that give its datasets, snapshots, senders and values names a leak would show.
$real = getenv('ZFSM_TEST_BIN_DIR');
file_put_contents($work.'/bin/zfs', "#!/bin/sh\nn=\$#\nwhile [ \"\$n\" -gt 0 ]; do a=\$(printf '%s' \"\$1\" | sed 's#tank/CanaryDs One#tank/data#g; s#tank/Canary failed Vol#tank/vol#g'); shift; set -- \"\$@\" \"\$a\"; n=\$((n - 1)); done\n"
	."out=\$(".escapeshellarg($real.'/zfs')." \"\$@\" 2>&1); code=\$?\n"
	."[ -n \"\$out\" ] && printf '%s\\n' \"\$out\" | sed 's#tank/data#tank/CanaryDs One#g; s#tank/vol#tank/Canary failed Vol#g; s#/nas2#/canarysender#g; s#@daily#@Canary Daily failed copy#g; s#\\tmedia\\t#\\tCanary Role\\t#g; s#\\tstorage\\t#\\troot@canaryhost:backup/CanaryRemote\\t#g; s#^tank\\torg.example:role#tank\\tcom.canaryclient:canary_plan#'\nexit \$code\n");
file_put_contents($work.'/bin/zpool', "#!/bin/sh\n".escapeshellarg($real.'/zpool')." \"\$@\"; code=\$?\n[ \"\$1\" = get ] && [ \$code -eq 0 ] && if [ \"\$4\" = property ]; then printf 'comment\\n'; else printf 'comment\\tCanary Comment\\tlocal\\n'; fi\nexit \$code\n");
foreach (array('ps', 'diagnostics') as $fake) copy(__DIR__.'/fixtures/bin/'.$fake, $work.'/bin/'.$fake);
foreach (glob($work.'/bin/*') as $fake) chmod($fake, 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/jobs');
putenv('ZFSM_TEST_PS='.$work.'/ps.txt');
putenv('ZFSM_TEST_DIAG_LOGS='.$root.'/boot/logs');
$GLOBALS['zfsm_root'] = $root;
$GLOBALS['zfsm_ssh_dir'] = $root.'/boot/config/plugins/zfs.master/ssh';
$GLOBALS['zfsm_ident_file'] = $root.'/boot/config/ident.cfg';
$GLOBALS['zfsm_uptime'] = $work.'/uptime';
file_put_contents($work.'/uptime', "864000.00 800000.00\n");
// A resume token as zfs writes one: anyone can ask zfs which snapshot it names.
$resume = '1-c740b4779-118-789c636064000310a500c4ec50360710e72765a52697303030419460caa7a515a79680647ce0f26c48f2499525a9c5405ac3c9fabfe92fcf4d2cc140cbbd9a5c0e4b1ca4e';
// Pids above Linux's pid limit (4194304), so never this test's own, which the collector leaves out.
file_put_contents($work.'/ps.txt', "9004242 30 zfs send -R tank/CanaryDs One@Canary Daily failed copy\n9004243 5 /usr/bin/php -q /usr/local/emhttp/plugins/zfs.master/scripts/rewrite.php tank/CanaryDs One\n9004244 9 rsync -a /mnt/tank/CanaryDs One/CanaryRsync/ /mnt/x\n9004245 3 zfs send -P -v -t $resume\n9004246 3 zfs send -vt $resume\n9004247 3 zfs send -t$resume\n9004248 3 zfs send -Pvt$resume\n");

$put = function($path, $text) use ($root) {
	if (!is_dir(dirname($root.$path))) mkdir(dirname($root.$path), 0755, true);
	file_put_contents($root.$path, $text);
};
$private_key = "-----BEGIN OPENSSH PRIVATE KEY-----\nCanaryPrivateKeyBytesCanaryPrivateKeyBytes\n-----END OPENSSH PRIVATE KEY-----";
$public_key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICanaryKeyCanaryKeyCanaryKeyCanaryKeyCanaryKeyCana';
// Whole ed25519 keys, so the sending side reads them as keys: this server's own, and the host key it pinned for a server it sends to.
$send_key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICanarySendKeyCanarySendKeyCanarySendKeyCana';
$remote_key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAICanaryHostKeyCanaryHostKeyCanaryHostKeyCana';
// The lines the plugin writes, in its own formats: the action lines through zfsmActionLogLines, the job lines of
// include/ZFSMRewrite.php, ZFSMReplicate.php and ZFSMReplicaServe.php, the refusals of ZFSMReplicaPlan.php and ZFSMUsers.php's busy text.
// Switch's texts, as zfsmSwitchRun gives them, each spaced name in it unknown to the collectors.
define('ZFSM_TEST_SWITCH_SAID', array_merge(array_map(function($said) { return 'Nothing was switched: '.$said; }, array(
	'tank/CanarySw One is a volume; Rollback takes a volume back', 'tank/CanarySw One is locked. Unlock it first',
	'tank/CanarySw One is Read Only, as each copy is, and only a writable dataset can be switched', 'tank/CanarySw One is a snapshot preview, or inside one: Keep as Dataset first',
	'The mountpoint of tank/CanarySw One is none, and only a dataset ZFS mounts can be switched', 'The mountpoint of tank/CanarySw One is legacy, and only a dataset ZFS mounts can be switched',
	'tank/CanarySw One is part of a switch to an older snapshot: Switch Back or Make Permanent first', 'tank/CanarySw One/CanarySw Kid, below tank/CanarySw One, is part of a switch to an older snapshot: Switch Back or Make Permanent first',
	'tank/CanarySw One is in use, and a switch unmounts it and each below it. Using it now: (stopped looking after 3 seconds, there may be more). Stop them first',
	'Every name from tank/CanarySw One-switched-2026-12-22 to -99 is taken',
	'What tank/CanarySw One holds now would move to tank/CanarySw One-switched-2026-12-22, and the longest name in it, of a dataset or a snapshot, would be longer than the 255 characters ZFS allows',
	'tank/CanarySw One is an encryption root, and a switch must load its key again: enter its passphrase', "Key load error: Incorrect key provided for 'tank/CanarySw One'.", 'Key load error: Failed to open key material file: No such file or directory',
	'Key load error: Invalid hex character detected.', 'a replication of tank/CanarySw One/CanarySw Kid is running', 'the replication lock of tank/CanarySw One/CanarySw Kid could not be opened',
	'tank/CanarySw One/CanarySw Kid uses the key of tank/CanarySw One, which a switch unloads, and is mounted with a legacy mountpoint, which zfs can\'t unmount: unmount it first',
	'tank/CanarySw Keep/CanarySw Leg, below tank/CanarySw Keep, is mounted with a legacy mountpoint, which zfs can\'t unmount, and tank/CanarySw Keep uses the key of '
		.'tank/CanarySw One, which a switch unloads: unmount it first',
	'tank/CanarySw Keep uses the key of tank/CanarySw One, which a switch unloads. tank/CanarySw Keep is in use, and a switch unmounts it and each below it. Using it now: '
		.'(stopped looking after 3 seconds, there may be more). Stop them first',
	"Which datasets use the key of tank/CanarySw One could not be read: cannot open 'tank/CanarySw Keep': Input/output error")), array(
	"Key load error: Incorrect key provided for 'tank/CanarySw One'. Nothing was switched",
	"cannot promote 'tank/CanarySw One/CanarySw Kid': permission denied. Undoing it stopped at tank/CanarySw One (zfs destroy: cannot destroy 'tank/CanarySw One': Input/output error), and what the switch did before that is not undone",
	"tank/CanarySw One/CanarySw Kid could not be mounted: cannot mount '/mnt/tank/CanarySw One/CanarySw Kid': directory is not empty. Nothing was switched, but tank/CanarySw One/CanarySw Kid could not be mounted",
	"cannot unmount '/mnt/tank/CanarySw One': pool or dataset is busy. tank/CanarySw Keep is mounted inside the folder of tank/CanarySw One, but is not below it by name, so zfs leaves it mounted: move its mountpoint or unmount it first. Nothing was switched")));
// What a run logs of its schedule's commands that failed, as they do here: what each printed stays out of the log.
define('ZFSM_TEST_COMMANDS_SAID', implode('', array_map(function($command) { return '. '.$command[0]; }, zfsmScheduleCommandsAround(array('id' => '0a1b2c3e', 'before' => 'echo CanaryPrinted; exit 3', 'after' => 'CanaryProgram'),
	function() { return array(array('tank/CanaryOwn Ds@a'), array()); })[1])));
// Switch's note on a key it could not unload, as zfsmSwitchRun gives it.
define('ZFSM_TEST_SWITCH_NOTE', "The key of tank/CanarySw One-switched-2026-12-22 could not be unloaded, so what it holds still opens after Lock, until a reboot: "
	."Key unload error: 'tank/CanarySw One-switched-2026-12-22' is busy. No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.");
// Switch back's, as zfsmSwitchBackRun gives them: its refusals naming the aside, the dataset, a part of either and the preview, and its undo.
define('ZFSM_TEST_SWITCH_BACK_SAID', array_merge(array_map(function($said) { return 'Nothing was switched back: '.$said; }, array(
	'tank/CanarySb Aside is not set aside by a switch to an older snapshot',
	'tank/CanarySb Aside/CanarySb Kid is inside tank/CanarySb Aside, set aside by a switch to an older snapshot: Switch back on tank/CanarySb Aside',
	'tank/CanarySb Aside is set aside, but no dataset was switched in its place, so there is nothing to switch back',
	'tank/CanarySb One is inside tank/CanarySb Aside, and Switch back renames both: rename tank/CanarySb One out of it first',
	'What tank/CanarySb One/CanarySb Kid held before its switch is in tank/CanarySb Aside/CanarySb Kid, and their names no longer match: first rename tank/CanarySb One/CanarySb Kid '
		.'to tank/CanarySb One/CanarySb Two, or tank/CanarySb Aside/CanarySb Kid to tank/CanarySb Aside/CanarySb Two',
	// A name at the line's end runs to it, a last word of 'first' too.
	'What tank/CanarySb One/CanarySb Kid held before its switch is in tank/CanarySb Aside/CanarySb Kid, and their names no longer match: first rename tank/CanarySb One/CanarySb Kid '
		.'to tank/CanarySb One/CanarySb Do first',
	'tank/CanarySb One/CanarySb New and tank/CanarySb Aside/CanarySb New would both be named tank/CanarySb One/CanarySb New once switched back: rename one of them first',
	// An unknown name with 'and' in it runs on to the next name's pool.
	'tank/CanarySb One/CanarySb Nu and 2024 and tank/CanarySb Aside/CanarySb Nu and 2024 would both be named tank/CanarySb One/CanarySb Nu and 2024 once switched back: rename one of them first',
	'Every preview name of tank/CanarySb One@CanarySbSnap is taken, up to -99. Discard some first',
	'tank/CanarySb One is in use, and Switch back unmounts it and each below it. Using it now: (stopped looking after 3 seconds, there may be more). Stop them first',
	'tank/CanarySb One is an encryption root, and Switch back may have to load its key again: enter its passphrase', 'a replication of tank/CanarySb Aside/CanarySb Kid is running',
	'tank/CanarySb Aside/CanarySb Kid uses the key of tank/CanarySb One, which Switch back unloads, and is mounted with a legacy mountpoint, which zfs can\'t unmount: unmount it first',
	'tank/CanarySb Keep/CanarySb Leg, below tank/CanarySb Keep, is mounted with a legacy mountpoint, which zfs can\'t unmount, and tank/CanarySb Keep uses the key of '
		.'tank/CanarySb One, which Switch back unloads: unmount it first',
	'What tank/CanarySb One/CanarySb Nob holds now would move to tank/CanarySb Aside/CanarySb Nob, and the longest name in it, of a dataset or a snapshot, would be longer '
		.'than the 255 characters ZFS allows',
	'tank/CanarySb Keep uses the key of tank/CanarySb One, which Switch back unloads. tank/CanarySb Keep is in use, and Switch back unmounts it and each below it. Using it now: '
		.'(stopped looking after 3 seconds, there may be more). Stop them first')), array(
	'What this would switch back has changed since you reviewed it. Nothing was switched back; please review it again.',
	"tank/CanarySb Aside could not be read: cannot get property for 'tank/CanarySb Aside': Input/output error. Nothing was switched back",
	"Key load error: Incorrect key provided for 'tank/CanarySb Aside'. Nothing was switched back",
	"cannot promote 'tank/CanarySb Aside/CanarySb Kid': permission denied. Undoing it stopped at tank/CanarySb One (zfs inherit: cannot inherit mountpoint for "
		."'tank/CanarySb One': permission denied), and what the switch back did before that is not undone",
	"tank/CanarySb One-preview-CanarySbSnap/CanarySb Kid could not be mounted: cannot mount '/mnt/zfsm-preview/tank/CanarySb One-preview-CanarySbSnap/CanarySb Kid': directory "
		."is not empty. Nothing was switched back, but tank/CanarySb One/CanarySb Kid could not be mounted",
	"tank/CanarySb One/CanarySb Kid could not be unmounted: cannot unmount '/mnt/tank/CanarySb One/CanarySb Kid': pool or dataset is busy. Nothing was switched back",
	// An undo that goes on past the aside's key, which it could not unload.
	"cannot rename 'tank/CanarySb One': dataset is busy. Nothing was switched back. The key of tank/CanarySb Aside could not be unloaded, so what it holds still opens after Lock, "
		."until a reboot: Key unload error: 'tank/CanarySb Aside' is busy. No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.")));
// Switch back's note on the dataset's key it could not unload, as zfsmSwitchBackRun gives it.
define('ZFSM_TEST_SWITCH_BACK_NOTE', "The key of tank/CanarySb One could not be unloaded, so what it held until now still opens after Lock, until a reboot: "
	."Key unload error: 'tank/CanarySb One' is busy. No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.");
// Make Permanent's, as zfsmSwitchPermanentRun gives them, each with the subject it fails: its refusals, naming the aside, the dataset, a part of
// either, a snapshot and a hold, and the steps that stop it.
define('ZFSM_TEST_PERMANENT_SAID', array_merge(array_map(function($said) { return array('tank/CanaryMp Aside', 'Nothing was made permanent: '.$said); }, array(
	'tank/CanaryMp Aside is not set aside by a switch to an older snapshot',
	'tank/CanaryMp Aside/CanaryMp Kid is inside tank/CanaryMp Aside, set aside by a switch to an older snapshot: Make Permanent on tank/CanaryMp Aside',
	'tank/CanaryMp Aside is set aside, but no dataset was switched in its place, so there is nothing to make permanent',
	'tank/CanaryMp One/CanaryMp In is inside tank/CanaryMp Aside, which Make Permanent destroys: rename tank/CanaryMp One/CanaryMp In out of it first',
	'What tank/CanaryMp One/CanaryMp Kid held before its switch is in tank/CanaryMp Aside/CanaryMp Kid, and their names no longer match: first rename tank/CanaryMp One/CanaryMp Kid '
		.'to tank/CanaryMp One/CanaryMp Two',
	'tank/CanaryMp Aside is in use, and Make Permanent unmounts it and each below it. Using it now: (stopped looking after 3 seconds, there may be more). Stop them first',
	"The snapshots of tank/CanaryMp Aside could not be read: cannot open 'tank/CanaryMp Aside': Input/output error",
	'tank/CanaryMp Aside@CanaryMpSnap has a clone, tank/CanaryMp Peek; discard or destroy that first',
	"The holds on the snapshots of tank/CanaryMp Aside could not be read: cannot get holds for 'tank/CanaryMp Aside/CanaryMp Kid@CanaryMpSnap': permission denied",
	'tank/CanaryMp Aside/CanaryMp Kid@CanaryMpSnap is held, and Make Permanent destroys it: release its hold in Snapshots Admin first',
	'tank/CanaryMp Aside/CanaryMp Kid@CanaryMpSnap has a hold of another tool, CanaryMpTag, and Make Permanent destroys it: release that hold first',
	'a replication of tank/CanaryMp Aside/CanaryMp Kid is running', 'the datasets at and below tank/CanaryMp One could not be read: cannot iterate filesystems: Input/output error',
	"tank/CanaryMp Aside could not be read: cannot get property for 'tank/CanaryMp Aside': Input/output error", 'tank/CanaryMp Aside is gone')), array(
	array('tank/CanaryMp Aside', 'What Make Permanent would do has changed since you reviewed it. Nothing was made permanent; please review it again.'),
	array('tank/CanaryMp Aside/CanaryMp Kid@CanaryMpSnap', "cannot release hold from snapshot 'tank/CanaryMp Aside/CanaryMp Kid@CanaryMpSnap': permission denied. Make Permanent again finishes it"),
	array('tank/CanaryMp One/CanaryMp Kid', "cannot inherit zfs.master:switch for 'tank/CanaryMp One/CanaryMp Kid': permission denied. Make Permanent again finishes it"),
	array('tank/CanaryMp Aside/CanaryMp Kid', "cannot destroy 'tank/CanaryMp Aside/CanaryMp Kid': Input/output error. Make Permanent again finishes it"),
	array('tank/CanaryMp Aside/CanaryMp Kid', "cannot unmount '/mnt/zfsm-preview/tank/CanaryMp Aside/CanaryMp Kid': pool or dataset is busy. No process using it could be found; a reboot "
		.'may clear a stale mount. Make Permanent again finishes it'))));
$action = function($title, $subject, $failed = null) {
	return zfsmActionLogLines($title, $failed === null ? array('succeeded' => array($subject => 0)) : array('failed' => array($subject => $failed)))[0];
};
$note = function($subject, $said) { return zfsmActionLogLines('ZFS Dataset Rename', array('said' => array($subject => $said)))[0]; };
// Replace's refusal of a copy that has the name a schedule gives one it makes now or later (zfsmReplicaPlanReplace, zfsmScheduleCopyText).
// A Dated version's name (zfsmFolderVersionOpen), on 2026-01-$day at $hour:00.
$version = function($day, $hour) { return date(ZFSM_FOLDER_VERSION_DATE, mktime($hour, 0, 0, 1, $day, 2026)); };
$rp_line = function($id, $named) {
	return 'Schedule '.$id.': Replication of tank/CanaryRpSrc to tank/CanaryRpTo not started: tank/CanaryRpTo@CanaryPrefix_1 is not on this dataset, so tank/CanaryRpTo '
		.'can\'t be updated without destroying it; it has the name a schedule gives '.$named.', so it is not replaced: give this copy another name';
};
$log_lines = array(
	$action('ZFS Snapshot Destroy', 'tank/CanaryGone@CanarySnap', "cannot destroy 'tank/CanaryGone@CanarySnap': dataset is busy"),
	'Rewrite of tank/CanaryDs One started: zfs rewrite -r tank/CanaryDs One',
	'Rewrite of /mnt/tank/CanaryDs One/Canary Old Folder started: zfs rewrite -r -x -v /mnt/tank/CanaryDs One/Canary Old Folder',
	'Rewrite of /mnt/tank/CanaryDs One/Canary Old Folder stopped: the array is stopping. Start it again once the array is up: it begins with the first file',
	'Rewrite of /mnt/tank/CanaryDs One/Canary Old Folder not started: the array is stopping',
	'Rewrite of /mnt/tank/CanaryDs One/Canary Old Folder failed after 1 file rewritten: signal 9 ended zfs rewrite',
	'Rewrite of /mnt/tank/CanaryDs One/Canary Old Folder finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. First not rewritten (Text file busy): /mnt/tank/CanaryDs One/Canary Old Folder/CanaryFilm.mkv',
	'Rewrite of tank/CanaryDs One stopped: the array is stopping. Start it again once the array is up: it begins with the first file',
	$action('ZFS Dataset Rewrite', 'tank/CanaryDs One', 'A rewrite of tank/CanaryDs One is already running'),
	$action('ZFS Dataset Rewrite', 'tank/CanaryDs One', 'A rewrite of /mnt/tank/CanaryDs One/Canary Old Folder is already running'),
	$action('ZFS Directory Move', '/mnt/tank/CanaryDs One/Canary Old Folder', 'A rewrite of tank/CanaryDs One is running and would miss the files in this folder. Try again once it is done'),
	$action('ZFS Directory Move', '/mnt/tank/CanaryDs One/Canary Old Folder', 'A rewrite of /mnt/tank/CanaryDs One/Canary Old Folder is running and would miss the files in this folder. Try again once it is done'),
	'Rewrite of tank/CanaryDs One finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. Free space: 1.2 TiB before, 1.4 TiB now. First not rewritten (Text file busy): /mnt/tank/CanaryDs One/Canary Old Folder/CanaryFilm.mkv',
	$action('ZFS Directory Delete', '/mnt/tank/CanaryDs One/Canary Link', 'Only a real folder can be changed here; this one is a link to /mnt/tank/CanaryDs One/Canary Old Folder'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. The copy did not verify (3 differing, first: >f+++++++++ Canary Sub/Canary Film.mkv)'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. The folder changed while it was copied (2 differing, first: .d..t...... CanarySub/)'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. The folder changed while it was copied (Canary Sub/Canary Film.mkv)'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', "Nothing was converted, and the folder is as it was. Whether the folder changed while it was copied could not be read: find: '/mnt/tank/CanaryDs One/Canary Old Folder_zfsm_tmp_20261229193737/Canary Sub': Input/output error"),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. The new dataset could not take the place of the folder: cannot unmount \'/mnt/tank/CanaryDs One/Canary Old Folder_zfsm_new_20260102030405\': pool or dataset is busy'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. The new dataset could not be removed, so destroy it before you convert this folder again: cannot destroy \'tank/CanaryDs One/Canary Old Folder\': dataset is busy. rsync failed with exit code 23'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'The new dataset could not take the place of the folder: cannot mount \'tank/CanaryDs One/Canary Old Folder\': mount failed. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: /mnt/tank/CanaryDs One/Canary Old Folder_zfsm_tmp_20260102030405'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: container canarycontainer is using /mnt/tank/CanaryDs One/Canary Old Folder/canary.db'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: this server has it or part of it mounted at /mnt/tank/CanaryDs One/Canary Bound; '
		.'this server has a disk image mounted from /mnt/user/CanaryDs One/Canary Old Folder/canary_libvirt.img; container canarycontainer has it or part of it mounted'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: container canarycontainer is using /canarydata/Canary Old Folder/canary.db; '
		.'process canary_backup.sh (pid 9) is using /mnt/tank/CanaryDs One/Canary Old Folder/Canary Film.mkv; and 12 more'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: '
		.'/mnt/tank/CanaryDs One/Canary Old Folder/Canary Open.db is open through /mnt/user; a computer on the network (process smbd, pid 9) is using /mnt/user/CanaryDs One/Canary Old Folder; (stopped looking after 10 seconds, there may be more)'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'This folder is in use. Using it now: process canary_backup.sh (pid 9) is using /mnt/tank/CanaryDs One/Canary Old Folder/Canary Film.mkv; /mnt/tank/CanaryDs One/Canary Old Folder/Canary Open.db is open through /mnt/user'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'tank/CanaryDs One is Read Only, as each copy is, and only a folder of a writable dataset can be converted'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'An earlier convert of this folder was cut short; the folder is as it was. Destroy the dataset it left, then convert the folder again: tank/CanaryDs One/Canary Old Folder'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'A convert, or something else that stops containers or VMs, runs now. Try again once that one is done'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder_zfsm_tmp_20260102030405', 'The old folder could not be removed, or only in part. The dataset has every file'),
	zfsmActionLogLines('ZFS Directory Convert', array('failed' => array('container canarycontainer' => 'It was stopped for the convert and is not started again: Error response from daemon: driver failed programming external connectivity on endpoint canarycontainer: port is already allocated'),
		'said' => array('Containers running again' => 'canarystack, canary_web')))[0],
	zfsmActionLogLines('ZFS Directory Convert', array('said' => array('Containers running again' => 'canarystack, canary_web')))[0],
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. A container could not be stopped: Error response from daemon: cannot stop container: canarycontainer: permission denied'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: this server has it or part of it mounted at /mnt/tank/CanaryDs One/Canary Bound; '
		.'VM Canary Windows is using /mnt/tank/CanaryDs One/Canary Old Folder/canary_vdisk.img'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Nothing was converted, and the folder is as it was. VM Canary Windows could not be forced off: error: Failed to destroy domain \'Canary Windows\' error: Failed to terminate process 4242 with SIGKILL: Device or resource busy'),
	zfsmActionLogLines('ZFS Directory Convert', array('failed' => array('VM Canary Windows' => 'It was stopped for the convert and is not started again: error: Failed to start domain \'Canary Windows\' error: Cannot access storage file \'/mnt/user/CanaryDs One/Canary Old Folder/canary_vdisk.img\': No such file or directory')))[0],
	zfsmActionLogLines('ZFS Directory Convert', array('said' => array('VMs forced off, as they did not shut down in time' => 'Canary Windows, canary_vm')))[0],
	zfsmActionLogLines('ZFS Directory Convert', array('said' => array('VMs running again' => 'Canary Windows, canary_vm')))[0],
	$action('ZFS Snapshot Rollback', 'tank/CanaryDs One@CanarySnapA', 'Nothing was rolled back: what uses it has changed since you reviewed it, so please review it again. Using it now: container canarycontainer may be using it through /mnt/user; '
		.'VM Canary Windows is using /dev/zd0; process canary_backup.sh (pid 9) is using /mnt/tank/CanaryDs One/Canary Open.db; and 2 more'),
	$action('ZFS Snapshot Rollback', 'tank/CanaryDs One@CanarySnapA', 'Nothing was rolled back: it is still in use. Using it now: container canarycontainer has it mounted. Stop what uses it, then try again'),
	zfsmActionLogLines('ZFS Snapshot Rollback', array('failed' => array('container canarycontainer' => 'It was stopped for the rollback and is not started again: Error response from daemon: driver failed programming external connectivity on endpoint canarycontainer: port is already allocated')))[0],
	$action('ZFS Snapshot Switch', 'tank/CanaryDs One@CanarySnapA', 'Nothing was switched: what uses it has changed since you reviewed it, so please review it again. Using it now: container canarycontainer has it mounted; VM Canary Windows is using /mnt/tank/CanaryDs One/canary_vdisk.img'),
	$action('ZFS Snapshot Switch', 'tank/CanaryDs One@CanarySnapA', 'Nothing was switched: tank/CanaryDs One is in use, and a switch unmounts it and each below it. Using it now: process canary_backup.sh (pid 9) is using /mnt/tank/CanaryDs One/Canary Old Folder. Stop them first'),
	...array_map(function($title, $what) { return zfsmActionLogLines($title, array('failed' => array('container canarycontainer' => 'It was stopped for '.$what.' and is not started again: /mnt/tank/CanaryDs One/Canary Old Folder is not in its place, so it would write to an empty folder there')))[0]; }, ZFSM_STOPS_TITLES, array_keys(ZFSM_STOPS_TITLES)),
	zfsmActionLogLines('ZFS Dataset Lock', array('said' => array('Containers left off, to start after Unlock' => 'canarystack, canary_web')))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('failed' => array('VM Canary Windows' => 'It was stopped for the destroy and is not started again: A disk of it is gone: /mnt/user/CanaryDs One/Canary Old Folder/canary_vdisk.img')))[0],
	// A schedule's converts (zfsmScheduleConvertEach, zfsmScheduleConvertLeft).
	'Schedule 0a1b2c3d: '.$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary New Folder'),
	'Schedule 0a1b2c3d: '.$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary New Folder', 'Nothing was converted, and the folder is as it was. What it stops could not be written to /var/run/zfs.master/convert, so none was stopped'),
	'Schedule 0a1b2c3d: '.zfsmActionLogLines('ZFS Directory Convert', array('said' => array('Containers running again' => 'canarystack, canary_web')))[0],
	'Schedule 0a1b2c3d: ZFS Directory Convert: a convert, or something else that stops containers or VMs, runs now, so the next run converts the new folders',
	'Schedule 0a1b2c3d: ZFS Directory Convert: the folders in tank/CanaryDs One could not be read, so the next run looks again',
	$action('ZFS Dataset Destroy', 'tank/Canary Old Stuff'),
	'Replication of tank/CanaryDs One@CanarySnapA to tank/CanaryKept (changes since tank/CanaryOrigin@CanaryMade, as a clone of tank/CanaryOrigCopy@CanaryMade) started: zfs send -i tank/CanaryOrigin@CanaryMade tank/CanaryDs One@CanarySnapA | zfs receive -s -o origin=tank/CanaryOrigCopy@CanaryMade tank/CanaryKept',
	'Replication of tank/CanaryDs One@CanarySnapA to tank/CanaryCopy (changes since CanaryBase) started: zfs send -i tank/CanaryDs One@CanaryBase tank/CanaryDs One@CanarySnapA | zfs receive -s tank/CanaryCopy',
	'Replication request from 203.0.113.77 refused: tank/CanaryElse/x is not inside tank/CanaryDs One/canarysender (zfsm-replica 1 exists '.bin2hex('tank/CanaryDs One/CanaryHex').')',
	'Convert: cloning /mnt/tank/CanaryDs One/Canary Artist - Album (2019) failed, so rsync copies it: cp failed',
	// A folder with spaces that one action was refused for and another did.
	$action('ZFS Directory Delete', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Destructive Mode is disabled in ZFS Master NG settings'),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryDs One/Canary Old Folder'),
	// As deleteDirectory and zfsmNestedMountProblem refuse it, the error naming the folder again.
	$action('ZFS Directory Delete', '/mnt/tank/CanaryDs One/Canary Old Folder', "rmdir: failed to remove '/mnt/tank/CanaryDs One/Canary Old Folder': Directory not empty"),
	$action('ZFS Directory Delete', '/mnt/tank/CanaryDs One/Canary Old Folder', 'Another filesystem is mounted inside this directory at /mnt/tank/CanaryDs One/Canary Old Folder/Canary Inner; unmount or move it first'),
	// Promote's refusals (zfsmPreviewPromoteWhy, zfsmSwitchPromoteWhy), naming the dataset again.
	$action('ZFS Dataset Promote', 'tank/CanaryPro Pv', 'Nothing was promoted: tank/CanaryPro Pv is a snapshot preview: promoting it would move the older snapshots of its origin into it'),
	$action('ZFS Dataset Promote', 'tank/CanaryPro Sw', 'Nothing was promoted: tank/CanaryPro Sw is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched'),
	$action('ZFS Dataset Promote', 'tank/CanaryPro Cl', 'Nothing was promoted: tank/CanaryPro Cl is a clone of tank/CanaryPro Src@CanaryPro Snap, and tank/CanaryPro Src is part of a switch to an older snapshot: promoting it would move snapshots the switch needs into it. Switch Back or Make Permanent first'),
	// Destroy's refusal of what a switch needs (zfsmSwitchDestroyWhy): the dataset, and one below it.
	$action('ZFS Dataset Destroy', 'tank/CanaryDes Sw', 'tank/CanaryDes Sw is part of a switch to an older snapshot: Switch Back or Make Permanent first'),
	$action('ZFS Dataset Destroy', 'tank/CanaryDes Box', 'tank/CanaryDes Box/CanaryDes Aside, below tank/CanaryDes Box, is part of a switch to an older snapshot: Switch Back or Make Permanent first'),
	// Unlock's, as zfsmMountUnlocked gives them, with a busy one in its folder as the route explains it.
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One', 'unlocked, but not mounted, as a dataset mounted in its folder could not be unmounted'),
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One', "unlocked, but which datasets are mounted in its folder could not be read: cannot open 'canarypool/CanaryUl Other': Input/output error"),
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One', 'unlocked, but which datasets are mounted in its folder could not be read: the mounts in /proc/self/mountinfo could not be read'),
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One/CanaryUl Kid', "cannot unmount '/mnt/tank/CanaryUl One/CanaryUl Kid': pool or dataset is busy. Using it now: process canary_ul.sh (pid 9) "
		.'is using /mnt/tank/CanaryUl One/CanaryUl Kid'),
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One/CanaryUl Kid', "unmounted, but not mounted again: cannot mount '/mnt/tank/CanaryUl One/CanaryUl Kid': directory is not empty"),
	$action('ZFS Dataset Unlock', 'tank/CanaryUl One/CanaryUl Kid/CanaryUl In', 'unmounted, and not mounted again, as the one whose folder holds it could not be mounted'),
	// Switch's refusals, failures and undo (zfsmSwitchRun), naming the dataset, one below it and the aside.
	...array_map(function($said) use ($action) { return $action('ZFS Snapshot Switch', 'tank/CanarySw One@CanarySwSnap', $said); }, ZFSM_TEST_SWITCH_SAID),
	zfsmActionLogLines('ZFS Snapshot Switch', array('said' => array('tank/CanarySw One@CanarySwSnap' => ZFSM_TEST_SWITCH_NOTE)))[0],
	...array_map(function($said) use ($action) { return $action('ZFS Snapshot Switch Back', 'tank/CanarySb Aside', $said); }, ZFSM_TEST_SWITCH_BACK_SAID),
	zfsmActionLogLines('ZFS Snapshot Switch Back', array('said' => array('tank/CanarySb Aside' => ZFSM_TEST_SWITCH_BACK_NOTE)))[0],
	...array_map(function($said) use ($action) { return $action('ZFS Make Permanent', $said[0], $said[1]); }, ZFSM_TEST_PERMANENT_SAID),
	// A folder's name holding what ends a dataset's in a log line.
	'Convert: cloning /mnt/tank/CanaryDs One/Canary Mix | Live (in full) failed, so rsync copies it: cp failed',
	'Replication from 2001:db8::77 into tank/CanaryDs One/canarysender/CanaryIn received',
	// One an array stop ended (zfsmServeReplica).
	'Replication from 2001:db8::77 into tank/CanaryDs One/canarysender/CanaryStopIn stopped: the array here is stopping. The next run of the sender carries on.',
	// A copy that no longer matched, renamed aside (zfsmReplicateAside).
	'Replication of tank/CanaryDs One to tank/CanaryCopy replaces the copy, which no longer matched; the old copy is now tank/CanaryCopy_replaced_20261124_1251',
	'Replication of tank/CanaryDs One to tank/CanaryCopy failed, so the old copy is back at tank/CanaryCopy',
	'Replication of tank/CanaryDs One to tank/CanaryAhead replaces the copy, which held a newer snapshot than the one sent; the old copy is now tank/CanaryAhead_replaced_20261124_1252',
	// A copy rolled back after Make Permanent (zfsmReplicateRollBack), and one zfs refused to roll back.
	'Replication of tank/CanaryDs One to tank/CanaryRolled Copy rolls the copy back to CanaryRollTo, destroying CanaryGoneA, CanaryGoneB, which this dataset does not have',
	'Replication of tank/CanaryDs One to tank/CanaryRolled Copy not started: tank/CanaryRolled Copy could not be rolled back to CanaryRollTo: cannot destroy ?tank/CanaryRolled Copy@CanaryGoneA?: dataset is busy',
	'Replication of tank/CanaryDs One to tank/CanaryRolled Copy not started: tank/CanaryRolled Copy could not be rolled back to CanaryRollTo: tank/CanaryRolled Copy@CanaryHeldSnap is held, and the rollback would destroy it: release its hold first',
	// The mark that let it roll back, left after its run landed: the copy's name in it as hex (zfsmReplicaRollName).
	'Replication of tank/CanaryDs One@CanaryRollC to tank/CanaryRolled Copy finished (changes since CanaryRollTo). The mark that let this copy roll back could not be removed: cannot destroy '
		.'?tank/CanaryDs One#zfsmr_'.bin2hex('tank/CanaryRolled Copy').'?: Input/output error.',
	// A copy's own copy whose mark could not take Make Permanent's place (zfsmReplicateRollCarry), and a trusted server's copy to roll back there (zfsmReplicaRollThere).
	'Replication of tank/CanaryDs One to tank/CanaryRolled Copy not started: tank/CanaryRolled Copy could not be rolled back to CanaryRollTo: cannot create bookmark '
		.'?tank/CanaryRolled Copy#zfsmr_'.bin2hex('tank/CanaryChain Copy').'?: permission denied',
	'Replication of tank/CanaryDs One to CanaryRemoteCopy on server canary.backup not started: remotepool/CanaryArea/CanaryTower/CanaryRemoteCopy on server canary.backup could not be rolled back to '
		.'CanaryRemoteTo: a server with ZFS Master NG rolls back nothing it is sent, so roll it back there, destroying CanaryRemoteGoneA, CanaryRemoteGoneB, and the next replication adds to it',
	// One on a ZFS host, its names spaced.
	'Replication of tank/CanaryDs One to hostpool/CanaryHostDir/CanaryRp Copy on server canaryhostbox replaces the copy, which no longer matched; the old copy is now hostpool/CanaryHostDir/CanaryRp Copy_replaced_20261216_2015',
	'Replication of tank/CanaryDs One to hostpool/CanaryHostDir/CanaryRp Copy on server canaryhostbox failed, so the old copy is back at hostpool/CanaryHostDir/CanaryRp Copy',
	// Its refusals there: a rename the host refused, and a copy mounted there.
	'Replication of tank/CanaryDs One to hostpool/CanaryHostDir/CanaryRp Busy on server canaryhostbox not started: hostpool/CanaryHostDir/CanaryRp Busy on server canaryhostbox could not be renamed to '
		."hostpool/CanaryHostDir/CanaryRp Busy_replaced_20261216_2016, so it is not replaced: cannot rename 'hostpool/CanaryHostDir/CanaryRp Busy': permission denied",
	'Replication of tank/CanaryDs One to hostpool/CanaryHostDir/CanaryRp Mnt on server canaryhostbox not started: hostpool/CanaryHostDir/CanaryRp Mnt@CanaryStray is not on this dataset, so '
		.'hostpool/CanaryHostDir/CanaryRp Mnt on server canaryhostbox can\'t be updated without destroying it; hostpool/CanaryHostDir/CanaryRp Mnt on server canaryhostbox is mounted, so it is not replaced: unmount it first',
	// Keep Replicas on what was received: what it removed, what stayed and why, and a read that failed.
	'Removed tank/CanaryDs One/canarysender/CanaryIn@CanaryRecvOld (not among the newest 2 Keep Replicas keeps)',
	"Replication from 2001:db8::77 into tank/CanaryDs One/canarysender/CanaryIn received: Keep Replicas could not remove tank/CanaryDs One/canarysender/CanaryIn@CanaryRecvStayed (cannot destroy 'tank/CanaryDs One/canarysender/CanaryIn@CanaryRecvStayed': Input/output error). It stays, and the next receive tries again",
	'Replication from 2001:db8::77 into tank/CanaryDs One/canarysender/CanaryRecvUnread received: Keep Replicas could not read the snapshots of tank/CanaryDs One/canarysender/CanaryRecvUnread',
	$action('ZFS Replication', 'tank/CanaryDs One', 'ssh: connect to host canarynas port 22: Connection refused, as root@canaryhost:backup/CanaryRemote'),
	$action('ZFS Dataset Destroy', 'tank/Canary failed Vol'),
	'ZFS Master NG dataset inventory failed for otherpool: zfs timed out',
	$action('ZFS Snapshot Destroy', 'tank/CanaryDs One@CanaryA,CanaryB,CanaryC'),
	$action('ZFS Snapshot Destroy', 'Snapshots of 2 datasets', 'The snapshots this would delete have changed since you reviewed them'),
	$action('ZFS Snapshot Destroy', 'Snapshots of 3 datasets', 'The dry run of tank/CanaryDryGone failed: ZFS reported nothing to destroy'),
	$action('ZFS Dataset Destroy', 'tank/Canary Gone finished movies'),
	'Replication of exportedpool/CanaryVol@CanaryA to exportedpool/CanaryCopy (in full) started: zfs send -P -v -L exportedpool/CanaryVol@CanaryA | zfs receive -s -u -o volmode=none exportedpool/CanaryCopy',
	'Replication of tank/CanaryDs One@CanarySnapA to tank/CanaryCopy (carried on from where it stopped) started: zfs send -P -v -t '.$resume.' | zfs receive -s tank/CanaryCopy',
	// To a server since removed from remotes.json: only "on server" names it, and the word net alone would keep its "backup".
	'Replication of tank/CanaryDs One@CanarySnapA to remotepool/CanaryArea/CanaryTower/CanaryRemoteCopy on server canary.backup (in full) started: zfs send -P -v -L tank/CanaryDs One@CanarySnapA | ssh 10.0.20.99 zfsm-replica 1 receive '.bin2hex('remotepool/CanaryArea/CanaryTower/CanaryRemoteCopy'),
	// A clone's first copy to another server names its origin there as a second hex value.
	'Replication request from 203.0.113.77 refused: No receive can start (zfsm-replica 1 receive '.bin2hex('remotepool/CanaryArea/CanaryTower/CanaryRemoteCopy').' '.bin2hex('remotepool/CanaryArea/CanaryTower/CanaryOrigin@CanarySnapA').' whole)',
	$action('ZFS Replication', 'tank/CanaryDs One', 'Replication to CanaryTyped/Name on server canary.backup not started: On canary.backup the copy goes inside remotepool/CanaryArea/CanaryTower, so give it one name with no slash, such as Canary Name'),
	// To a ZFS host (hosts.json): its receive line as the run logs it, quoted, and lines that name the user it logs in as.
	'Replication of tank/CanaryDs One@CanarySnapA to hostpool/CanaryHostDir/CanaryHost Copy on server canaryhostbox (in full) started: zfs send -P -v -L tank/CanaryDs One@CanarySnapA | '
		.zfsmReplicaTargetReceiveText(array('server' => 'canaryhostbox', 'run' => 'sudo', 'remote' => array('host' => '203.0.113.7')), array('dest' => 'hostpool/CanaryHostDir/CanaryHost Copy', 'holder' => false, 'type' => 'filesystem', 'how' => '', 'raw' => false, 'origin' => null, 'restart' => false)),
	'Replication of tank/CanaryDs One@CanarySnapA to hostpool/CanaryHostDir/CanaryHost Copy on server canaryhostbox finished (in full). hostpool/CanaryHostDir/CanaryHost Copy on server canaryhostbox did not get canmount=noauto, '
		.'which its user may not set there: on the host run zfs allow canaryuser canmount hostpool/CanaryHostDir, then zfs set canmount=noauto hostpool/CanaryHostDir/CanaryHost\\ Copy',
	'Replication of tank/CanarySrc to hostpool/CanaryHostDir on server canaryhostbox not started: '.zfsmReplicaHostShellError(array('user' => 'canaryuser', 'name' => 'canaryhostbox'), array('Welcome to canaryhostbox', ZFSM_REPLICA_HOST_PROBE), true),
	// Names the word net alone keeps, as each is one of its words: a server removed since, and this server's name before a rename.
	$action('ZFS Replication', 'tank/CanaryDs One', 'Replication to CanaryGone on server media not started: media does not accept this server\'s key: copy its Key Line, in Settings here, into its root user\'s SSH authorized keys, and Apply there'),
	'Replication of tank/CanarySrc to Canary Name on server canary.backup not started: The key line on canary.backup is for remote, but this server is CanaryNas: canary.backup needs this server\'s own line in its place. Copies already in remote\'s area stay there, and this server\'s area starts with full copies',
	'Replication of tank/CanarySrc to Canary Name on server canary.backup not started: Nothing answers SSH at 10.0.20.99 port 22: turn SSH on there (Settings, Management Access, Use SSH), or check the port',
	// Names with nothing to mark them: a container and a process in the busy text, a refusal's example, a name that was refused.
	$action('ZFS Dataset Destroy', 'tank/CanaryDs One', "cannot destroy 'tank/CanaryDs One': dataset is busy. Using it now: container canarycontainer has it mounted; process canary_backup.sh (pid 9) may be using it through /mnt/user. Stop what uses it, then try again"),
	$action('ZFS Replication', 'tank/CanaryDs One', 'The copy needs a dataset name inside a pool, such as backup/CanaryLeaf'),
	$action('ZFS Dataset Destroy', 'tank/CanaryDs One', "cannot destroy 'tank/CanaryDs One': dataset is busy. Using it now: container chrome has it mounted. Stop what uses it, then try again"),
	$action('ZFS Replication', 'tank/CanaryDs One', "The copy goes inside bakup/CanaryTyped, which doesn't exist"),
	$action('ZFS Replication', 'tank/CanaryDs One', 'Nothing was scheduled: the copy to tank/Canary Sched Two (every day at 03:07) starts then too; pick another time'),
	$action('ZFS Replication', 'tank/CanaryDs One', 'Nothing was scheduled: Snapshots Pattern would give the run at Wed 2 Dec 23:00 of the snapshot schedule of tank/CanaryClash Own the same snapshot name as this run; add the time to it in Settings'),
	// Take one now and Take Snapshot refused, as a scheduled run could take the name: a copy to a server, and copies under a dataset.
	$action('ZFS Replication', 'tank/CanaryDs One', 'Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copy to Canary Clash Copy on server canary.clash the same snapshot name as this run. Try again in 10 seconds'),
	$action('ZFS Snapshot Create', 'tank/CanaryDs One', 'Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copies of tank/CanaryClash Under and below the same snapshot name as this snapshot. Try again in a minute, or add the seconds (s) to Snapshots Pattern'),
	// Run Now: who started a run, and the end of one that only logged, as older versions log it.
	'Schedule 0a1b2c3d: started by Run Now in Settings',
	'Schedule 0a1b2c3d: Run Now is done',
	// A script's call (zfsmScheduleCall): the run it started, and one refused for a name a run of copies under a dataset takes.
	'Schedule 0a1b2c3d: started by a script',
	'Schedule 0a1b2c3d not started by a script: Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copies of tank/CanaryCall Under and below the same snapshot name as this run. Try again in 10 seconds',
	// A snapshot note zfs refused: the snapshot is named, the note never is.
	$action('ZFS Snapshot Note', 'tank/CanaryDs One@CanaryNoted', "cannot set property for 'tank/CanaryDs One@CanaryNoted': permission denied"),
	'Replication of tank/CanarySrc to canarytyped/CanaryDest not started: The copy goes inside canarytyped/CanaryDest, which doesn\'t exist',
	$action('ZFS Dataset Creation', "tank/Canary's CanaryFiles (CanarySmith 2024)", 'Invalid dataset name'),
	'ZFS Master NG backend exception: '.$private_key,
	// Snapshot Every Dataset: the first few it could not take, each with why, and a pool whose snapshots its Keep could not read.
	"Schedule 0a1b2c3f: Scheduled snapshots of 3 of 5 dataset(s) taken. Could not take tank/CanarySnapSched@CanaryPrefix_1 (cannot create snapshot 'tank/CanarySnapSched@CanaryPrefix_1': out of space); "
		."tank/CanaryDs One@CanaryPrefix_1 (cannot create snapshot 'tank/CanaryDs One@CanaryPrefix_1': dataset is busy). Keep could not remove the snapshots of tank (they could not be read: cannot open 'tank': Input/output error). They stay, and the next run tries again",
	// One cron starts again where the clock went back: the datasets it left out.
	'Schedule 0a1b2c3f: Scheduled snapshots of 0 of 0 dataset(s) taken. Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank, tank/CanaryAgainA, tank/CanaryAgain B, and 2 more)',
	// Skip When Nothing Changed: a dataset's own schedule that took none, and the pools a run left out.
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryIdle Ds not taken: no dataset it covers changed since its last ones',
	'Schedule 0a1b2c3f: Scheduled snapshots of 2 of 2 dataset(s) taken. Left out, as no dataset it covers there changed since its last ones (tank)',
	'Schedule 0a1b2c41: Replication of tank/CanaryIdle Ds to tank/CanaryIdle To not started: the dataset did not change since its last copy',
	'Schedule 0a1b2c40: Scheduled copies of tank/CanaryIdle Ds not made: no dataset it covers changed since its last ones',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryIdle Ds and below not made: no dataset it covers changed since its last ones',
	// A dataset's own snapshot schedule: its dataset in running text, and why it takes none of one, in zfsmScheduleSkipped's words.
	'Schedule 0a1b2c3e: Scheduled snapshots of 2 of 2 dataset(s) (tank/CanaryOwn Ds and below) taken',
	'Schedule 0a1b2c3e: Scheduled snapshots of 2 of 2 dataset(s) (tank/CanaryOwn Ds and below) taken'.ZFSM_TEST_COMMANDS_SAID,
	'Schedule 0a1b2c3e: Scheduled snapshots of 1 of 1 dataset(s) (tank/CanaryOwn Ds only) taken',
	'Schedule 0a1b2c3e: Scheduled snapshots of 3 of 3 dataset(s) (those below tank/CanaryOwn Ds) taken',
	'Schedule 0a1b2c3e: Scheduled copies of tank/CanaryCmd Own only: still running'.ZFSM_TEST_COMMANDS_SAID,
	'Schedule 0a1b2c3e: Scheduled copies of those below tank/CanaryCmd Own: still running'.ZFSM_TEST_COMMANDS_SAID,
	'Schedule 0a1b2c3d not started by a script: Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copies of tank/CanaryCall Under only the same snapshot name as this run. Try again in 10 seconds',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnRo not taken: '.zfsmScheduleSkipped('tank/CanaryOwnRo', array('on', '/mnt/tank/CanaryOwnRo', false)).'. Remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnGone not taken: tank/CanaryOwnGone is gone. Remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnLeg not taken: '.zfsmScheduleSkipped('tank/CanaryOwnLeg', array('off', 'legacy', false)).'. Remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnPv not taken: '.zfsmScheduleSkipped('tank/CanaryOwnPv', array('off', '/mnt/zfsm-preview/tank/CanaryOwnPv', false, true)).'. Remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwn Sw not taken: '.zfsmScheduleSkipped('tank/CanaryOwn Sw', array('off', '/mnt/zfsm-preview/tank/CanaryOwn Sw', false, false, 'away')).'. Remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnSan not taken: '.zfsmScheduleSkipped('tank/CanaryOwnSan', array('off', '/mnt/tank/CanaryOwnSan', true)).'. Take it over in its Schedules, or remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwn Again not taken: '.zfsmScheduleSkipped('tank/CanaryOwn Again', array('off', '/mnt/tank/CanaryOwn Again', 'again')).'. Take it over in its Schedules, or remove its schedule in Settings',
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwn Unread not taken: '.zfsmScheduleSkipped('tank/CanaryOwn Unread', array('off', '/mnt/tank/CanaryOwn Unread', 'unread')).'. Remove its schedule in Settings',
	// Take Over's: a dataset taken over, and one that could not be.
	'tank/CanaryTk Done taken over from Sanoid and Syncoid, with 2 dataset(s) below it',
	'tank/CanaryTk Solo taken over from Sanoid and Syncoid',
	"tank/CanaryTk Fail could not all be taken over: cannot set property for 'tank/CanaryTk Fail/kid': permission denied",
	'tank/CanaryTk Ro taken over from Sanoid and Syncoid; 1 copy below it set Read Only',
	'tank/CanaryTk Kp taken over from Sanoid and Syncoid, with 2 dataset(s) below it; 3 copies below it set Read Only; 14 of their snapshots join Keep',
	// Again: what it moved, then what it rolled back, those names not quoted.
	"tank/CanaryTk Ag taken over from Sanoid and Syncoid; moved 'tank/CanaryMv Ag' to 'tank/CanaryMv Under/CanaryTk Ag'; rolled back tank/CanaryMv Ah (4 KiB), hostpool/CanaryHostDir/CanaryHm Ai on server canaryhostbox (12.5 MiB)",
	"tank/CanaryTk Nt was not taken over: the Sanoid and Syncoid snapshots of tank/CanaryTk Nt/a b could not join Keep: cannot set property for 'tank/CanaryTk Nt/a b@autosnap_2026-12-01_00:00:01_daily': permission denied",
	"tank/CanaryDs One was not taken over: a bookmark of tank/CanaryDs One@syncoid_CanaryHost_2026-12-01:00:00:01-GMT00:00 could not be made: cannot create bookmark 'tank/CanaryDs One#syncoid_CanaryHost_2026-12-01:00:00:01-GMT00:00': permission denied",
	"tank/CanaryTk Rf could not be taken over: tank/CanaryTk Rf/copy could not be set Read Only: cannot set property for 'tank/CanaryTk Rf/copy': permission denied",
	"tank/CanaryTk Rp could not all be taken over: cannot set property for 'tank/CanaryTk Rp': permission denied. Set Read Only already: tank/CanaryTk Rp/a b, tank/CanaryTk Rp/c, tank/CanaryTk Rp/d, and 1 more",
	"Moved 'tank/CanaryMv Old below it is mounted' to 'tank/CanaryMv Under/CanaryMv Src', a copy of 'tank/CanaryMv Src' that Syncoid made",
	"tank/CanaryMv Src taken over, but 'tank/CanaryMv Busy' did not move: cannot rename 'tank/CanaryMv Busy': dataset is busy. It is unmounted and Read Only where it was; 'tank/CanaryMv Two' did not move: "
		."whether it can move could not be read: cannot open 'tank/CanaryMv Two/kid': Input/output error. The first scheduled copy of 'tank/CanaryMv Src', and of 'tank/CanaryMv Kid', may send everything",
	"tank/CanaryMv One taken over, but 'tank/CanaryMv Cp' did not move: cannot unmount '/mnt/tank/CanaryMv Cp': pool or dataset is busy. Unmounted already: 'tank/CanaryMv Cp/a.b', 'tank/CanaryMv Cp/c d'. "
		.'The first scheduled copy of \'tank/CanaryMv One\' may send everything',
	"tank/CanaryMv Mf could not all be taken over: cannot set property for 'tank/CanaryMv Mf': permission denied; moved already: 'tank/CanaryMv Mc' to 'tank/CanaryMv Under/CanaryMv Mf'",
	"tank/CanaryMv Mg could not all be taken over: cannot set property for 'tank/CanaryMv Mg': permission denied. Set Read Only already: 'tank/CanaryMv Ro x'; moved already: 'tank/CanaryMv Md' to 'tank/CanaryMv Under/CanaryMv Mg'. "
		."'tank/CanaryMv Me' did not move: cannot rename 'tank/CanaryMv Me': dataset is busy. It is unmounted and Read Only where it was",
	"tank/CanaryMv Sa taken over, but 'tank/CanaryMv Sb' did not move: 'tank/CanaryMv Sb/c d' below it changed after the review. It is unmounted and Read Only where it was; "
		."'tank/CanaryMv Sc' did not move: the newest snapshot the review saw of 'tank/CanaryMv Sc/e f' below it could not be found again. It is unmounted and Read Only where it was. "
		.'The first scheduled copy of \'tank/CanaryMv Sa\' may send everything',
	"tank/CanaryMv Th taken over, but 'tank/CanaryMv At', where the scheduled copies go already, was not set as copies made here are: cannot set property for 'tank/CanaryMv At': permission denied",
	'tank/CanaryMv Ua taken over; moved \'tank/CanaryMv Uc Moved: 12\' to \'tank/CanaryMv Under/CanaryMv Ua\', \'tank/CanaryMv Ud\' to \'tank/CanaryMv Under/CanaryMv Ue\', '
		."but 'tank/CanaryMv Ub' did not move: cannot rename 'tank/CanaryMv Ub': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/CanaryMv Ua' may send everything",
	'tank/CanaryMv Ti taken over, but \'tank/CanaryMv Au\', where the scheduled copies go already, is unmounted and Read Only, but \'tank/CanaryMv Au/g h\' below it changed after the review',
	'tank/CanaryMv Tj taken over; moved \'tank/CanaryMv Aw\' to \'tank/CanaryMv Under/CanaryMv Tj\', but \'tank/CanaryMv Av\', where the scheduled copies go already, was not set as copies made here are: '
		."cannot unmount '/mnt/tank/CanaryMv Av': pool or dataset is busy. Unmounted already: 'tank/CanaryMv Av/i j'",
	"tank/CanaryMv Sd taken over, but 'tank/CanaryMv Se' did not move: cannot set property for 'tank/CanaryMv Se/k l': permission denied. Unmounted already: 'tank/CanaryMv Se/k l', 'tank/CanaryMv Se'. "
		.'Set Read Only already: \'tank/CanaryMv Se\'. The first scheduled copy of \'tank/CanaryMv Sd\' may send everything',
	"tank/CanaryMv Sf taken over; moved 'tank/CanaryMv Sg' to 'tank/CanaryMv Under/CanaryMv Sf', but 'tank/CanaryMv Sg' moved with an error: cannot mount '/mnt/tank/CanaryMv Under/CanaryMv Sf': mountpoint is not a directory",
	"Rolled back 'tank/CanaryMv Rb' to 'tank/CanaryMv Rb@CanaryRbSnap', a copy of 'tank/CanaryMv Rs' that Syncoid made, dropping 85.3 KiB written after it",
	// And on a ZFS host, each copy named with its server.
	"Moved 'hostpool/CanaryHostDir/CanaryHm Old' to 'hostpool/CanaryHostCu/CanaryHm Src' on server canaryhostbox, a copy of 'tank/CanaryHm Src' that Syncoid made",
	"Rolled back 'hostpool/CanaryHostDir/CanaryHm Rb' to 'hostpool/CanaryHostDir/CanaryHm Rb@CanaryHmSnap' on server canaryhostbox, a copy of 'tank/CanaryHm Src' that Syncoid made, dropping 85.3 KiB written after it",
	"tank/CanaryHm Src taken over, but 'hostpool/CanaryHostDir/CanaryHm Busy' on server canaryhostbox did not move: cannot rename 'hostpool/CanaryHostDir/CanaryHm Busy': permission denied. "
		."It is unmounted and Read Only where it was. The first scheduled copy of 'tank/CanaryHm Src' may send everything",
	"tank/CanaryMv Rc taken over, but 'tank/CanaryMv Rd' did not move: 'tank/CanaryMv Rd/m n' below it could not be rolled back to its newest snapshot, CanaryRdSnap: "
		."cannot rollback 'tank/CanaryMv Rd/m n': dataset is busy. It is unmounted and Read Only where it was. Rolled back already: 'tank/CanaryMv Rd'. The first scheduled copy of 'tank/CanaryMv Rc' may send everything",
	"tank/CanaryFs The first scheduled copy of 123456789 taken over, but 'tank/CanaryFs Cp' did not move: cannot rename 'tank/CanaryFs Cp': dataset is busy. It is unmounted and Read Only where it was. "
		.'The first scheduled copy of \'tank/CanaryFs The first scheduled copy of 123456789\' may send everything',
	"tank/CanaryFt. The first scheduled copy of 123456789 taken over, but 'tank/CanaryFt Cp' did not move: cannot rename 'tank/CanaryFt Cp': dataset is busy. It is unmounted and Read Only where it was. "
		.'The first scheduled copy of \'tank/CanaryFt. The first scheduled copy of 123456789\' may send everything',
	'Schedule 0a1b2c3e: Scheduled snapshots of 1 of 1 dataset(s) (tank/CanaryOwnSelf and below) taken. Not taken: '.zfsmScheduleSkipped('tank/CanaryOwnSelf', array('off', '/mnt/tank/CanaryOwnSelf', true)),
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOwnOff not taken: its pool is not imported',
	// An older log says why in its old words; a repeat set in Replicate that leaves its dataset out.
	'Schedule 0a1b2c3e: Scheduled snapshots of tank/CanaryOldRo not taken: tank/CanaryOldRo is read-only, as a copy received here is: a snapshot in it stops the next replication into it; remove its schedule in Settings',
	'Schedule 0a1b2c41: Replication of tank/CanaryRepRo to tank/CanaryRepTo not started: '.zfsmScheduleSkipped('tank/CanaryRepRo', array('on', '/mnt/tank/CanaryRepRo', null)).'. Remove its schedule in Settings',
	'Schedule 0a1b2c42: Replication of tank/CanaryRepUn to tank/CanaryRepTo not started: '.zfsmScheduleSnapshotNot('tank/CanaryRepUn', array('code' => 1, 'output' => "cannot open 'tank/CanaryRepUn': Input/output error")),
	'Schedule 0a1b2c43: Replication of tank/CanaryRepNm to tank/CanaryRepTo not started: '.zfsmScheduleNamesUnreadText('tank/CanaryRepNm'),
	// One a switch holds: a repeat's, and those under a dataset.
	// What a clone's first copy could not read (ZFSMReplicaClone.php).
	"Replication of tank/CanaryRep Sw to tank/CanaryRepTo not started: The origin of tank/CanaryRep Sw could not be read: cannot get property for 'tank/CanaryRep Sw': Input/output error",
	'Replication of tank/CanaryRep Sw to tank/CanaryRepTo not started: The encryption of tank/CanaryRepTo could not be read: permission denied',
	'Replication of tank/CanaryRep Sw to tank/CanaryRepTo not started: The encryption root of tank/CanaryRep Sw could not be read: zfs get failed (exit 1)',
	'Schedule 0a1b2c41: Replication of tank/CanaryRep Sw to tank/CanaryRepTo not started: tank/CanaryRep Sw is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back or made permanent',
	'Schedule 0a1b2c41: Replication of tank/CanaryRep Sw to tank/CanaryRepTo not started: whether tank/CanaryRep Sw is part of a switch to an older snapshot could not be read: cannot get property: Input/output error',
	'Schedule 0a1b2c40: '.zfsmScheduleCopiesSaid('tank/CanaryUnder', '1 of 1', '', zfsmScheduleCopiesReasons(array(), array(), array(), array('tank/CanaryOver A', 'tank/CanaryOverB'), array(), '', array('tank/CanarySw A', 'tank/CanarySwB')), array()),
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 1 dataset(s) copied. Not every dataset could be read: whether each of (tank/CanarySwU A, tank/CanarySwUB) is part of a switch to an older snapshot: cannot iterate filesystems: Input/output error',
	// Replicate Every Dataset: how many it copied, those waiting for the copy above them, a holder it could not make, one in a copy's place.
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 8 dataset(s) copied. Not copied yet, because the copy of the dataset above each is missing (tank/CanaryWaitA, tank/CanaryWait B, tank/CanaryWaitC, and 2 more). '
		."The dataset to hold the copies below tank/CanaryUnder/tank/CanaryHold could not be made: cannot create 'tank/CanaryUnder/tank/CanaryHold': out of space",
	// Leave Out's count after how many a run took or copied, before the names.
	"Schedule 0a1b2c3f: Scheduled snapshots of 3 of 5 dataset(s) taken, 2 left out by Leave Out. Could not take tank/CanaryLeaveSnap@CanaryPrefix_1 (cannot create snapshot 'tank/CanaryLeaveSnap@CanaryPrefix_1': out of space)",
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 8 dataset(s) copied, 2 left out by Leave Out. Not copied yet, because the copy of the dataset above each is missing (tank/CanaryLeaveWait)',
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 0 of 2 dataset(s) copied. Not copied yet, because the copy of the dataset above each is missing (tank/CanarySan Top/kid, tank/CanarySanB/kid); waiting for Take Over: tank/CanarySan Top, tank/CanarySanB',
	'Replication of tank/CanaryCpSrc to tank/CanaryUnder/tank/CanaryCpSrc not started: tank/CanaryUnder/tank/CanaryCpSrc only holds the copies of datasets below this one, made while it was not copied; its own copy cannot go there without destroying them',
	// A dataset gone, or not read, before its copy; a holder an encrypted copy can't go onto; a stopped run whose bookmark would be too long.
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 8 dataset(s) copied. tank/CanaryLost is gone, so it was not copied',
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 8 dataset(s) copied. whether tank/CanaryLostUn is still there could not be read, so it was not copied',
	'Replication of tank/CanaryEnc to tank/CanaryUnder/tank/CanaryEnc not started: tank/CanaryUnder/tank/CanaryEnc is an empty dataset that holds the copies below it. It is encrypted, so zfs cannot receive this copy over it',
	'Replication of tank/CanaryMnt to tank/CanaryUnder/tank/CanaryMnt not started: tank/CanaryUnder/tank/CanaryMnt is an empty dataset that holds the copies below it, and tank/CanaryUnder/tank/CanaryMnt/CanaryMntKid below it is mounted, which receiving this copy over it would unmount: unmount it first',
	"Replication of tank/CanaryStuck to tank/CanaryStuckTo not started: tank/CanaryStuckTo holds a stopped replication that can't carry on: the names are too long for the bookmark that keeps the next replication incremental",
	"Replication of tank/CanaryStuck to tank/CanaryStuckOn not started: tank/CanaryStuckOn holds a part-received replication that can't be resumed (cannot open 'tank/CanaryStuck@CanaryGoneSnap': dataset does not exist); zfs receive -A on that dataset discards it",
	'Replication of tank/CanaryStuck to tank/CanaryStuckBy not started: tank/CanaryStuckBy holds a part-received replication of tank/CanaryOther@CanaryOtherSnap, not of this dataset',
	"ZFS Dataset Rename: tank/CanaryLk Two failed: Nothing was renamed: the datasets at and below tank/CanaryLk One could not be read: cannot open 'tank/CanaryLk One': Input/output error",
	'ZFS Dataset Rename: Schedules of tank/CanaryMvFrom failed: not moved to tank/CanaryMvTo (Another change to the schedules is being saved; try again): Remove them in Settings and set them again under Actions, Schedules or Replicate',
	"ZFS Dataset Rename: Copy tank/CanaryUnder/tank/CanaryMvCopy failed: not renamed with it: cannot rename 'tank/CanaryUnder/tank/CanaryMvCopy': dataset is busy. It stays under its old name, so the next copy of the renamed dataset is a full one",
	'ZFS Dataset Rename: Copy tank/CanaryUnder/tank/CanaryMvRep failed: the repeats set in Replicate that send into it still send to tank/CanaryUnder/tank/CanaryMvRep (Another change to the schedules is being saved; try again): set them again under Actions, Replicate',
	// A rename a default's Leave Out matches on one side only: its entry, and the dataset's name last.
	$note('Snapshot Every Dataset', 'its Leave Out (CanaryLoName) matched only the old name, so it no longer leaves out tank/CanaryLoOut'),
	$note('Replicate Every Dataset', 'its Leave Out (CanaryLo*) matches the new name, so it now leaves out tank/CanaryLo In'),
	$note('the folder copies of tank/CanaryFm New and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm New from its next run; the copy of the old name '
		.'stays as it was until you remove it: /mnt/user/CanaryFm Share/tank_CanaryFm Old'),
	$note('the folder copies of tank/CanaryFm Short and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm Short from its next run'),
	$note('the folder copies of tank/CanaryFm Gone and below', 'its folder is not there now, so it copies nothing until you set its folder again: /mnt/user/CanaryFm Share/CanaryFm Dir'),
	$note('the folder copies of tank/CanaryFm Two and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm Two from its next run; the copy of the old name stays as it was until '
		.'you remove it: /mnt/user/CanaryFm Share/tank_CanaryFm Was; its folder is not there now, so it copies nothing until you set its folder again: /mnt/user/CanaryFm Gone Dir'),
	$rp_line('0a1b2c44', 'the copy of tank/CanaryRp Ro, once tank/CanaryRp Ro is no longer Read Only'),
	$rp_line('0a1b2c45', 'the copy of tank/CanaryRp Leg, once tank/CanaryRp Leg is no longer mounted legacy'),
	$rp_line('0a1b2c52', 'the copy of tank/CanaryRp Pv, once tank/CanaryRp Pv is no longer a snapshot preview'),
	$rp_line('0a1b2c53', 'the copy of tank/CanaryRp Sw, once tank/CanaryRp Sw is no longer set aside by a switch'),
	$rp_line('0a1b2c46', 'the copy of tank/CanaryRp San, once tank/CanaryRp San no longer has Sanoid or Syncoid snapshots'),
	$rp_line('0a1b2c47', 'the copy of tank/CanaryRpLo, once Leave Out (CanaryLoName) no longer leaves it out'),
	$rp_line('0a1b2c48', 'the dataset that holds the copies of the datasets in tank'),
	$rp_line('0a1b2c49', 'the copy of tank/CanaryRp Both, once tank/CanaryRp Both is no longer Read Only and no longer has Sanoid or Syncoid snapshots'),
	$rp_line('0a1b2c4a', 'the copy of tank/CanaryRp LoRo, once Leave Out (CanaryLoName) no longer leaves it out and tank/CanaryRp LoRo is no longer Read Only'),
	$rp_line('0a1b2c4b', 'the copy of tank/CanaryRp Un, which a run may not make now ('.zfsmScheduleSnapshotNot('tank/CanaryRp Un', array('code' => 1, 'output' => "cannot open 'tank/CanaryRp Un': Input/output error")).')'),
	$rp_line('0a1b2c4c', 'the copy of tank/CanaryRpLoUn, once Leave Out (CanaryLoName) no longer leaves it out ('.zfsmScheduleSnapshotNot('tank/CanaryRpLoUn', array('code' => 1, 'output' => "cannot open 'tank/CanaryRpLoUn': Input/output error")).')'),
	$rp_line('0a1b2c4d', 'the copy of tank/CanaryRp Nm, which a run may not make now ('.zfsmScheduleNamesUnreadText('tank/CanaryRp Nm').')'),
	$rp_line('0a1b2c4e', 'the copy of tank/CanaryRp RoNm, once tank/CanaryRp RoNm is no longer Read Only ('.zfsmScheduleNamesUnreadText('tank/CanaryRp RoNm').')'),
	$rp_line('0a1b2c4f', 'the copy of tank/CanaryRp Tko, once tank/CanaryRp Tko '.zfsmScheduleSkipReasons(array('off', '', true))['sanoid-or-syncoid-snapshots']['until']),
	$rp_line('0a1b2c50', 'the copy of tank/CanaryRp Ag, once tank/CanaryRp Ag '.zfsmScheduleSkipReasons(array('off', '', 'again'))['sanoid-or-syncoid-snapshots-after-take-over']['until']),
	$rp_line('0a1b2c51', 'the copy of tank/CanaryRp Ur, once tank/CanaryRp Ur '.zfsmScheduleSkipReasons(array('off', '', 'unread'))['snapshots-unread-after-take-over']['until']),
	// A schedule's Keep: what it removed, what stayed and why, and holds a run could not put on or take off.
	'Removed tank/CanaryDs One@CanaryKeepOld (not among the newest 3, 7 daily and 4 weekly its schedule keeps)',
	// Snapshots Prefix can put any words in a snapshot's name, Keep's own among them.
	'Removed tank/CanaryDs One@CanaryPfx: cannot destroy private 1 stays too (not among the newest 3, 7 daily and 4 weekly its schedule keeps)',
	'Replication of tank/CanaryDs One to tank/CanaryCopy: Keep could not read the snapshots of tank/CanaryCopy',
	// A copy a check on the array held (zfsmReplicateHeld), and copies under a dataset it held.
	'Replication of tank/CanaryDs One to tank/CanaryCopy: snapshot taken, not sent while a Parity-Check runs; the first run after the check sends the changes',
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 8 dataset(s) copied. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/CanaryWaitA, tank/CanaryWait B)',
	// Of a schedule whose Sends is the newest snapshot: held too, nothing to send, and a snapshot whose name is too long.
	'Replication of tank/CanaryDs One to tank/CanaryCopy: not sent while a Parity-Check runs; the first run after the check sends the changes',
	'Replication of tank/CanaryDs One to tank/CanaryCopy not started: tank/CanaryCopy already holds tank/CanaryDs One@CanarySendsHeld',
	'Replication of tank/CanaryDs One to tank/CanaryCopy not started: '.ZFSM_REPLICA_TOO_LONG.': tank/CanaryDs One@CanarySendsLong',
	// Names the copy has of others: one the run is for, and those Sends leaves out.
	'Replication of tank/CanaryDs One to tank/CanaryCopy not started: tank/CanaryCopy already holds another snapshot by the name of tank/CanaryDs One@CanarySendsTwin; rename or destroy one of the two',
	'Replication of tank/CanaryDs One to tank/CanaryCopy leaves out, as the copy already holds another snapshot by the name of each (tank/CanaryDs One@CanarySendsOut, tank/CanaryDs One@CanarySends Out2)',
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 1 of 1 dataset(s) copied. Left out, as each copy already holds the newest snapshot of its dataset (tank/CanaryWaitA, tank/CanaryWait B). '
		.'Not sent while a parity operation runs; the first run after the check sends the changes (tank/CanaryWaitC)',
	// With their schedule's commands failed, alone and before a reason that names datasets.
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 8 of 8 dataset(s) copied'.ZFSM_TEST_COMMANDS_SAID,
	'Schedule 0a1b2c40: Scheduled copies of tank/CanaryCmd Own and below: still running'.ZFSM_TEST_COMMANDS_SAID,
	'Schedule 0a1b2c40: Scheduled copies under tank/CanaryUnder: 0 of 8 dataset(s) copied'.ZFSM_TEST_COMMANDS_SAID.'. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/CanaryCmdA, tank/CanaryCmd B)',
	"Replication of tank/CanaryDs One@CanarySnapA to tank/CanaryCopy finished (changes since CanaryBase). A hold for this copy may still be on tank/CanaryDs One@CanaryKeepHeld (cannot release hold from snapshot 'tank/CanaryDs One@CanaryKeepHeld': permission denied); tank/CanaryDs One@CanaryPfx: cannot destroy private 2 (cannot release hold from snapshot 'tank/CanaryDs One@CanaryPfx: cannot destroy private 2': permission denied). They stay until a run that lands takes the hold off.",
	"Replication of tank/CanaryDs One to tank/CanaryCopy: Keep could not remove tank/CanaryCopy@CanaryKeepCopy (cannot destroy 'tank/CanaryCopy@CanaryKeepCopy': Input/output error), so its source stays too: tank/CanaryDs One@CanaryKeepCopy. They stay, and the next run tries again",
	'Removed tank/CanaryCopy@CanaryKeepCopy (not among the newest 3 its schedule keeps in the copy)',
	// On the copy (zfsmKeepCopyPrune), alone and after the source's line; older logs have Copy Keeps there.
	"Replication of tank/CanaryDs One to tank/CanaryCopy: Copy Keeps could not remove tank/CanaryCopy@CanaryCopyKept (cannot destroy 'tank/CanaryCopy@CanaryCopyKept': Input/output error). It stays, and the next run tries again",
	'Replication of tank/CanaryDs One to tank/CanaryCopy: Keep could not read the snapshots of tank/CanaryDs One. Copy Keeps could not read the snapshots of tank/CanaryCopy',
	'Replication of tank/CanaryDs One to tank/CanaryCopy: Keep could not read the snapshots of tank/CanaryDs One. Keep could not read the snapshots of tank/CanaryCopy',
	"Replication of tank/CanaryDs One@CanarySnapA to tank/CanaryCopy (changes since CanaryBase) failed: cut. The snapshot it carries on from could not be held: tank/CanaryDs One@CanarySnapA (cannot hold snapshot 'tank/CanaryDs One@CanarySnapA': permission denied). If Keep or a removal by hand takes it first, this copy cannot carry on.",
	// Folder copies (ZFSMFolder*.php): what a run left out and why, what it could not copy, a folder that is not there, a snapshot that stays.
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 2 of 3 dataset(s) copied. Left out: tank/CanaryDs One/CanaryFdVol is a volume, which holds no files; '
		.'tank/CanaryDs One/CanaryFd Away is mounted outside tank/CanaryDs One, so its copy has no place; tank/CanaryDs One/CanaryFd None has no mountpoint. '
		.'tank/CanaryDs One/CanaryFd Kid was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 0 of 1 dataset(s) copied. Left out: tank/CanaryDs One/CanaryFd Off is not mounted; tank/CanaryDs One/CanaryFd Ro is Read Only. '
		.'tank/CanaryDs One was not copied all through: rsync error: error in file IO (code 11)',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 1 of 1 dataset(s) copied. tank/CanaryDs One was copied, but not its own files at the place of '
		.'tank/CanaryDs One/CanaryFd Held, tank/CanaryDs One/CanaryFd Held2',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 0 of 2 dataset(s) copied. Left out: tank/CanaryDs One/CanaryFd Hv is a volume, which holds no files. '
		.'Not copied while a Parity-Check runs, as each reads or writes an array disk; the first run after it copies them: tank/CanaryDs One, tank/CanaryDs One/CanaryFd Hold',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 1 of 2 dataset(s) copied. tank/CanaryDs One/CanaryFd Next and the datasets after it were not copied: the array is stopping',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 1 of 1 dataset(s) copied. tank/CanaryDs One/CanaryFd Part was copied, but not every file: rsync: [sender] send_files failed to open '
		.'"/mnt/tank/CanaryDs One/CanaryFd Part/.zfs/snapshot/zfsm-folder-0a1b2c60/Canary Secret": Permission denied (13)',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below not made: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/Canary Backup',
	// On a host (ZFSMFolderHost.php).
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below on server canaryhostbox not made: the folder is not there, or its login there may not open it: is the disk or pool it is on mounted? Folder: /srv/Canary Srv',
	'Schedule 0a1b2c61: Folder copies of every dataset on server canaryhostbox: 0 of 2 dataset(s) copied. tank/CanaryDs One/CanaryFd Hm was not copied: the folder of its copy could not be made: Permission denied; '
		.'tank/CanaryDs One/CanaryFd Hd was not copied all through: The connection to canaryhostbox dropped. It can be tried again in 5 seconds',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below on server canaryhostbox: 0 of 1 dataset(s) copied. tank/CanaryDs One and below were not copied: its folder could not be read: The connection to canaryhostbox dropped',
	'Schedule 0a1b2c60: Folder copies of tank/CanaryDs One and below: 1 of 1 dataset(s) copied. tank/CanaryDs One was copied, but its snapshot could not be destroyed: cannot destroy snapshot tank/CanaryDs One@zfsm-folder-0a1b2c60: dataset is busy',
	// Copy Every Dataset to a Folder: Leave Out's count, two datasets whose copies clash, one that clashes with a dataset's own, none to copy; a rename's note with Leave Out's.
	'Schedule 0a1b2c61: Folder copies of every dataset: 3 of 5 dataset(s) copied, 1 left out by Leave Out. Left out: tank/CanaryEv Vol is a volume, which holds no files. '
		.'tank/CanaryEv_Ab c and tank_CanaryEv/Ab c were not copied, as their copies would go into one folder: rename one, or leave one out',
	'Schedule 0a1b2c61: Folder copies of every dataset: 1 of 2 dataset(s) copied. tank/CanaryEv_Bc d was not copied, as the folder copy of tank_CanaryEv/Bc d goes into the same folder: '
		.'rename one, or leave tank/CanaryEv_Bc d out',
	'Schedule 0a1b2c61: Folder copies of every dataset not made: no pool has a dataset it copies',
	// Dated versions (ZFSMFolderVersions.php): one not made, not carried on or not named, Versions to keep and what rm said, the mirror guard.
	'Schedule 0a1b2c62: Folder copies of tank/CanaryDs One and below: 1 of 2 dataset(s) copied. tank/CanaryDs One made no new version: one of '.$version(2, 3).' is there already',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 0 of 2 dataset(s) copied. tank/CanaryVr Top and below were not copied: the version a stopped run left could not be carried on',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Version '.$version(2, 3).' of tank/CanaryVr Top could not be named: the next run carries it on',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Versions to keep removed 2 version(s) of tank/CanaryVr Top; 3 more at the next runs. Version '.$version(1, 0)
		." of tank/CanaryVr Top was not removed: rm: cannot remove '/mnt/disk1/Canary Backup/tank_CanaryVr Top/".$version(1, 0)."/CanaryVr Mnt': Device or resource busy",
	// On a host: what it said of a rename, a list, and a removal there.
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below on server canaryhostbox: 0 of 2 dataset(s) copied. tank/CanaryVr Top and below were not copied: the version a stopped run left could not be carried on (Permission denied)',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below on server canaryhostbox: 2 of 2 dataset(s) copied. Version '.$version(2, 3).' of tank/CanaryVr Top could not be named: the next run carries it on (File exists)',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below on server canaryhostbox: 2 of 2 dataset(s) copied. Versions to keep removed none: the folder of tank/CanaryVr Top could not be read: The connection to canaryhostbox dropped',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below on server canaryhostbox: 2 of 2 dataset(s) copied. Version '.$version(1, 1).' of tank/CanaryVr Top was not removed: Read-only file system',
	// As rm of coreutils 9 says it; each line of the plugin's log ends at 500 characters (zfsmSafeText).
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Version '.$version(1, 1)." of tank/CanaryVr Top was not removed: rm: skipping '/mnt/disk1/Canary Backup/"
		.'tank_CanaryVr Top/'.$version(1, 1)."/CanaryVr Mnt', since it's on a different device; Version ".$version(1, 2)." of tank/CanaryVr Top was not removed: rm: skipping '/mnt/disk1/Canary Backup/"
		.'tank_CanaryVr Top/'.$version(1, 2)."/CanaryVr Mnt', since it's on a different device",
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Version '.$version(1, 3).' of tank/CanaryVr Top was not removed: another filesystem is mounted at or inside it: unmount that first',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/CanaryVr Top. Version '.$version(2, 3)
		.' of tank/CanaryVr Top could not be named: the next run carries it on',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/CanaryVr Top',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 2 of 2 dataset(s) copied. Versions to keep removes 4 more at the next runs',
	'Schedule 0a1b2c62: Folder copies of tank/CanaryVr Top and below: 1 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/CanaryVr Top. Not copied while a Parity-Check runs, '
		.'as each reads or writes an array disk; the first run after it copies them: tank/CanaryVr Top/CanaryVr Held',
	'Schedule 0a1b2c63: Folder copies of tank/CanaryVr Top and below: 0 of 2 dataset(s) copied. tank/CanaryVr Top and below were not copied: its folder holds dated versions, which a mirror could '
		.'remove: pick Dated versions, or another Folder',
	'Schedule 0a1b2c63: Folder copies of tank/CanaryVr Top and below: 0 of 2 dataset(s) copied. tank/CanaryVr Top and below were not copied: its folder could not be read, so it may hold '
		.'dated versions a mirror could remove',
	'Schedule 0a1b2c61: Folder copies of every dataset: 4 of 7 dataset(s) copied. Version '.$version(2, 3).' of tank/CanaryVr Top is not complete: the next run carries it on',
	$note('Copy Every Dataset to a Folder', 'its Leave Out (CanaryLoEv) matched only the old name, so it no longer leaves out tank/CanaryLoEv Was; copies into /mnt/disk1/Canary Every/tank_CanaryLoEv Now from its next run'),
	$note('Copy Every Dataset to a Folder', 'its next run copies none of tank/CanaryEv_Cd e, as tank/CanaryEv_Cd e and tank_CanaryEv/Cd e would go into one folder: rename one, or leave one out'),
	$note('Copy Every Dataset to a Folder', 'its next run copies none of tank/CanaryEv_Ro g, as tank/CanaryEv_Ro g is Read Only'),
	$note('Copy Every Dataset to a Folder', 'its next run copies none of tank/CanaryEv_Vh h, as the folder of tank/CanaryEv_Vh h holds dated versions, which a mirror could remove'),
	$note('the folder copies of tank/CanaryFm Kids and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm Kids from its next run, but not tank/CanaryFm Kids/CanaryKa a and below, as the folder of '
		.'tank/CanaryFm Kids/CanaryKa a holds dated versions, which a mirror could remove; tank/CanaryFm Kids/CanaryKb b and below, as the folder of tank/CanaryFm Kids/CanaryKb b could not be read, so it may '
		.'hold dated versions a mirror could remove'),
	$note('the folder copies of tank/CanaryFm Kid and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm Kid from its next run, but not tank/CanaryFm Kid/CanaryKc c and below, as the folder of '
		.'tank/CanaryFm Kid/CanaryKc c holds dated versions, which a mirror could remove; the copy of the old name stays as it was until you remove it: /mnt/user/CanaryFm Share/tank_CanaryFm Kin'),
	$note('the folder copies of tank/CanaryFm Kid and below', 'copies into /mnt/user/CanaryFm Share/tank_CanaryFm Kid from its next run; the dated versions of the old name were kept for you to remove: /mnt/user/CanaryFm Share/tank_CanaryFm Kio'),
	$note('the folder copies of tank/CanaryFm Far and below', 'copies into /srv/Canary Srv/tank_CanaryFm Far on server canaryhostbox from its next run; the dated versions of the old name on server canaryhostbox, if there are any, '
		.'were kept for you to remove: /srv/Canary Srv/tank_CanaryFm Fao'),
	$note('the folder copies of tank/CanaryFm Fay and below', 'copies into /srv/Canary Srv/tank_CanaryFm Fay on server canaryhostbox from its next run; the copy of the old name on server canaryhostbox, if there is one, '
		.'stays as it was until you remove it: /srv/Canary Srv/tank_CanaryFm Faz'),
	// What a Destroy and a Lock that failed could not put back (zfsmMountBack), and what the Destroy had destroyed (zfsmDestroyGone).
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('Destroyed before it failed' => 'tank/CanaryMb Gone, tank/CanaryMb Two, tank/CanaryMb Two@CanaryMbSnap, and 3 more')))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('Whether anything was destroyed could not be read' => "cannot open 'tank/CanaryMb One': Input/output error")))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('Unmounted, and not mounted again, as their mountpoint is legacy' => 'tank/CanaryMb Gone, tank/CanaryMb Two')))[0],
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: what is mounted could not be read: zfs list failed (exit 1)'),
	zfsmActionLogLines('ZFS Discard Preview', array('said' => array('tank/CanaryMb One' => "not discarded, but not mounted: cannot mount '/mnt/tank/CanaryMb One': directory is not empty")))[0],
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: container canarycontainer has it mounted. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', "Nothing was destroyed: cannot unmount '/mnt/tank/CanaryMb One': pool or dataset is busy. Using it now: process canary_backup.sh (pid 9) is using /mnt/tank/CanaryMb One. Stop what uses it, then try again"),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: process canary_backup.sh (pid 9) is using /dev/zd16. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', "Nothing was destroyed: cannot unmount '/mnt/tank/CanaryMb One': pool or dataset is busy. Using it now: container canarycontainer is using /up/CanaryMb One/CanaryMb Kid. Stop what uses it, then try again"),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: /dev/zd16p1 is mounted at /mnt/disks/CanaryMb Two; container canarycontainer has it mounted. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: /dev/zd16p1 is mounted at /mnt/disks/CanaryMb Two. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: /dev/zd16p1 is open as /dev/mapper/canarymapped. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: it is in use. Using it now: /dev/zd16 is open for iSCSI as canarytarget. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', "Nothing was destroyed: cannot unmount '/mnt/tank/CanaryMb One': pool or dataset is busy. Using it now: this server has a disk image open for iSCSI from /mnt/tank/CanaryMb One/CanaryMb Kid.img. Stop what uses it, then try again"),
	$action('ZFS Directory Convert', '/mnt/tank/CanaryMb Two', 'It is in use. Using it now: this server has a disk image open for iSCSI from /mnt/tank/CanaryMb Two/CanaryMb Kid.img; container canarycontainer has it mounted. Stop what uses it, then try again'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', "Nothing was destroyed: cannot unmount '/mnt/tank/CanaryMb One': pool or dataset is busy. Using it now: this server has a disk image mounted from /mnt/tank/CanaryMb One/docker.img. Stop what uses it, then try again"),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: whether something holds it could not be read (stopped looking after 30 seconds, there may be more)'),
	$action('ZFS Dataset Destroy', 'tank/CanaryMb One', 'Nothing was destroyed: whether something holds it could not be read (zfs could not list its mountpoints, so open files were not checked)'),
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('tank/CanaryMb One' => "not destroyed, but not mounted: cannot mount '/mnt/tank/CanaryMb One': directory is not empty")))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('tank/CanaryMb One/CanaryMb Kid' => "not mounted, as 'tank/CanaryMb One' could not be mounted")))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('tank/CanaryMb One' => 'not destroyed, but whether it is still mounted could not be read: zfs list failed (exit 1)')))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('tank/CanaryMb Two' => "cannot mount '/mnt/tank/CanaryMb Two': directory is not empty")))[0],
	zfsmActionLogLines('ZFS Dataset Lock', array('said' => array('tank/CanaryMb One/CanaryMb Kid' => "not mounted while 'tank/CanaryMb One' is locked")))[0],
	zfsmActionLogLines('ZFS Dataset Lock', array('said' => array('tank/CanaryMb One' => 'not locked, but whether it is still mounted could not be read: zfs list failed (exit 1)')))[0],
	zfsmActionLogLines('ZFS Dataset Destroy', array('said' => array('the folder copies of tank/CanaryFm Kid and below' => 'the dated versions of tank/CanaryFm Kid were kept for you to remove: /mnt/user/CanaryFm Share/tank_CanaryFm Kid; '
		.'the dated versions of tank/CanaryFm Kid were kept for you to remove: /mnt/disk1/Canary Every/tank_CanaryFm Kid')))[0],
	'ZFS Folder Copies: Folder copies of tank/CanaryFm Kid and below: 1 of 1 dataset(s) copied. Dated versions kept for you to remove in or below the folder(s) of tank/CanaryFm Kid/CanaryKa a; tank/CanaryFm Kid/CanaryKb b; tank/CanaryFm Kid/CanaryKc c; and 2 more',
	'ZFS Folder Copies: Folder copies of tank/CanaryFm Kid and below: 1 of 1 dataset(s) copied. Dated versions kept for you to remove in or below the folder(s) of tank/CanaryFm Kid/CanaryKa a; Kept what is mounted in or below the folder(s) of '
		.'tank/CanaryFm Kid/CanaryKb b; tank/CanaryFm Kid/CanaryKc c. tank/CanaryFm Kid was copied, but not every file: could not make way for new symlink: x',
	$note('Copy Every Dataset to a Folder', 'its next run copies none of tank/CanaryEv_Vu i, as the folder of tank/CanaryEv_Vu i could not be read, so it may hold dated versions a mirror could remove'),
	$note('Copy Every Dataset to a Folder', 'its next run copies none of tank/CanaryEv_De f, as tank/CanaryEv_De f and the folder copy of tank_CanaryEv/De f would go into one folder: rename one, '
		.'or leave tank/CanaryEv_De f out; the copy of the old name stays as it was until you remove it: /mnt/disk1/Canary Every/tank_CanaryEv Old'),
);
$build = function() use ($work, $root, $put, $private_key, $public_key, $send_key, $remote_key, $log_lines) {
	exec('rm -rf '.escapeshellarg($root).' '.escapeshellarg($work.'/jobs'));
	clearstatcache(true);
	$put('/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\nrefresh_interval=\"60\"\nexclusion=\"^.*CanaryPattern.*$\"\nmystery=\"CanaryValue one\n\nCanaryValue two\"\nsnap_prefix=\"CanaryPrefix_\"\ndirectory_listing=\"tank/CanaryDs One\ntank/CanaryGone Two\nghostpool/CanaryGhost\nCanaryBare\nCanaryClient/photos\"\nsize_units=\"Canary Customer\"\nCanary stray note\nCanaryOwnSetting=\"1\"\n[CanarySection]\n");
	$put('/boot/config/ssh/root/authorized_keys', 'restrict,from="203.0.113.77",command="/usr/local/emhttp/plugins/zfs.master/scripts/replica-serve.php canarysender" '.$public_key." Canary Laptop\n");
	// A server this one sends to: in a row of its file, only the collector's zfsmDiagKnowWord makes its bare name a token.
	$put('/boot/config/plugins/zfs.master/ssh/remotes.json', json_encode(array(array('name' => 'canarybackup', 'host' => '203.0.113.9', 'port' => 2222, 'key' => $remote_key))));
	// A ZFS host: its name and the user it logs in as are tokens wherever a line names them.
	$put('/boot/config/plugins/zfs.master/ssh/hosts.json', json_encode(array(array('name' => 'canaryhostbox', 'host' => '203.0.113.7', 'port' => 22, 'user' => 'canaryuser', 'key' => $remote_key))));
	$put('/boot/config/plugins/zfs.master/ssh/id_ed25519', "CanaryPrivateKey\n");
	// Schedules here and to a server not in remotes.json, and a record the plugin can't use: only their collector names them. No note is listed.
	$put('/boot/config/plugins/zfs.master/schedules.json', json_encode(array(array('id' => '0a1b2c3d', 'dataset' => 'tank/CanaryDs One', 'dest' => 'backup/CanarySchedCopy', 'server' => '', 'every' => 'daily', 'hour' => 3, 'day' => 0),
		array('id' => '0a1b2c3e', 'dataset' => 'tank/CanarySchedSrc', 'dest' => 'CanarySchedRemote', 'server' => 'canaryschedserver', 'every' => 'hourly', 'hour' => 0, 'day' => 0), array('id' => 'zz', 'dataset' => 'tank/CanaryOdd'),
		array('id' => '0a1b2c3f', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 30, 'hour' => 0, 'days' => range(0, 6), 'keep' => 2, 'note' => 'CanarySchedNote'),
		array('id' => '0a1b2c60', 'dataset' => 'tank/CanaryDs One', 'dest' => '/mnt/disk1/Canary Backup', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror'),
		array('id' => '0a1b2c61', 'dataset' => '', 'dest' => '/mnt/disk1/Canary Every', 'server' => '', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'folder' => 'mirror',
		'leave_out' => array('CanaryLoEv')),
		array('id' => '0a1b2c63', 'dataset' => 'tank/CanaryDs One', 'dest' => '/srv/Canary Far', 'server' => 'canaryhostbox', 'on' => '/srv', 'every' => 'hourly', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => '7d', 'folder' => 'versions'))));
	$put('/boot/config/plugins/zfs.master/ssh/id_ed25519.pub', $send_key." zfs.master@CanaryNas\n");
	$put('/boot/config/ident.cfg', "NAME=\"CanaryNas\"\n");
	$put('/var/log/syslog', "Jan  2 10:00:00 CanaryTower zfs.master[41]: ".$log_lines[0]."\n");
	// Through the plugin's own writer, so each line is as the plugin's log holds it: one line, its quotes replaced, cut at its limit.
	foreach ($log_lines as $line) zfsmLog($line, LOG_NOTICE);
	$put('/var/log/phplog', "[02-Jan-2026] PHP Warning: scandir(/mnt/tank/CanaryDs One/Canary's Stuff): Failed to open directory in /usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php on line 9\n"
		."[02-Jan-2026] PHP Warning: scandir(/mnt/tank/CanaryDs One/Canary\tprivate): Failed to open directory in /usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php on line 9\n");
	$put('/var/log/nginx/error.log', "2026/01/02 10:00:00 [error] 1#1: *1 FastCGI sent in stderr: \"PHP message: x\" while reading, client: 203.0.113.77, server: , request: \"POST /plugins/zfs.master/backend/ZFSMAdmin.php?zdataset=tank%2FCanaryQuery&csrf_token=CANARYTOKEN HTTP/1.1\", host: \"canary.example.com\", referrer: \"http://canary.example.com/Main\"\n");
	$put('/etc/ssh/ssh_host_ed25519_key.pub', 'ssh-ed25519 '.base64_encode(str_repeat('k', 51))." root@CanaryTower\n");
	$put('/etc/unraid-version', "version=\"7.4.0\"\n");
	$put('/proc/self/mounts', "tank /mnt/tank zfs rw 0 0\n");
	$put('/proc/self/mountinfo', "102 1 0:45 / /mnt/tank rw shared:50 - zfs tank rw\n106 1 0:49 / /var/run/zfs.master.rewrite\\040CanaryRunMount rw shared:54 - zfs tank/CanaryRunMount rw\n104 102 0:47 / /mnt/tank/Canary\\040Mount rw shared:52 - zfs tank/Canary\\040Mount rw\n105 1 0:48 / /mnt/mountedpool/CanaryMounted rw shared:53 - zfs mountedpool/CanaryMounted rw\n"
		// The kernel writes a carriage return in a path as it is.
		."107 102 0:50 / /mnt/tank/CanaryCR\rCanaryTail rw shared:56 - zfs tank/CanaryCR rw\n");
	$put('/var/local/emhttp/var.ini', "mdState=\"STARTED\"\nfsState=\"Started\"\nNAME=\"CanaryNas\"\n");
	$put('/var/local/emhttp/disks.ini', "[\"tank\"]\nname=\"tank\"\ntype=\"Cache\"\nfsType=\"zfs\"\n[\"otherpool\"]\nname=\"otherpool\"\ntype=\"Cache\"\nfsType=\"zfs\"\n");
	mkdir($root.'/tmp');
	// A receive slot's lock from before slots were named by the area's guid holds a hash of its name; one named by its guid holds none.
	mkdir($work.'/jobs/replica-serve', 0700, true);
	touch($work.'/jobs/replica-serve/'.hash('sha256', 'tank/CanaryArea/canarysender').'.0.lock');
	touch($work.'/jobs/replica-serve/4711.2.lock');
};
$settings = array('refresh_interval' => '60', 'znapzend_data' => '1', 'exclusion' => '^.*CanaryPattern.*$', 'mystery' => 'CanaryValue one', 'snap_prefix' => 'CanaryPrefix_', 'directory_listing' => "tank/CanaryDs One\ntank/CanaryGone Two\nghostpool/CanaryGhost\nCanaryBare\nCanaryClient/photos", 'replica_accept' => 'tank/CanaryDs One', 'size_units' => 'Canary Customer');
// A run on that server, rewritten and packed: [the zip's path or null, why not, the folder its zip was unpacked into].
$bundle = function($name, $unraid = true, $fresh = true) use ($work, $build, $settings) {
	if ($fresh) $build();
	$dir = $work.'/'.$name;
	same(true, zfsmDiagRun($dir, zfsmDiagContext(array('general' => $settings), $unraid)), 'every file of '.$name.' is written');
	same(true, zfsmDiagAnonymizeDir($dir), 'and rewritten');
	list($zip, $why) = zfsmDiagPack($dir);
	if ($zip !== null) {
		exec('unzip -q '.escapeshellarg($zip).' -d '.escapeshellarg($dir.'-unpacked').' 2>&1', $said, $code);
		same(0, $code, 'the zip of '.$name.' unpacks: '.implode(' ', $said));
	}
	return array($zip, $why, $dir.'-unpacked');
};
// Every file under $dir but Unraid's own zip, as path => text.
$ours = function($dir) {
	$files = array();
	foreach (zfsmDiagFilesUnder($dir) as $file) if (preg_match('~^unraid/[^/]+\.zip$~D', $file) !== 1) $files[$file] = file_get_contents($dir.'/'.$file);
	return $files;
};
$leaks = function($files) {
	$found = array();
	foreach ($files as $file => $text) if (stripos($file.$text, 'canary') !== false) $found[] = $file.': '.implode(' | ', preg_grep('/canary/i', explode("\n", $text)));
	return $found;
};

// The zip: no private thing in the plugin's files, and each kind of thing stands as its token.
list($zip, $why, $out) = $bundle('full');
same(1, preg_match('~^'.preg_quote($root, '~').'/boot/logs/zfs\.master-diagnostics-\d{8}-\d{6}\.zip$~D', (string)$zip), 'the zip is in /boot/logs under the plugin\'s name: '.$zip.$why);
same(array(array(), ''), array(glob($root.'/boot/logs/*.part'), $why), 'and nothing of its packing is left beside it, with nothing left undone to say');
$files = $ours($out);
same(array(), $leaks($files), 'no name, address, host or key is in the plugin\'s files');
// A lock left from before receive slots were named by the area's guid: its hash of the area's name is in no file, as it is a name.
$hashed = hash('sha256', 'tank/CanaryArea/canarysender');
same(array(array(), 1, 1), array(array_keys(array_filter($files, function($text) use ($hashed) { return strpos($text, $hashed) !== false; })),
	preg_match('~/jobs/replica-serve/4711\.2\.lock: free$~m', $files['plugin/jobs.txt']), preg_match('~^/tmp(?:/name-[0-9a-f]{8,}){4}$~m', $files['plugin/jobs.txt'])),
	'a lock named by a hash of a name is tokens, one named by a guid stays as it is: '.$files['plugin/jobs.txt']);
foreach (array_merge(array_column(zfsmDiagCollectors(), 0), array('names.txt', 'README.txt', 'summary.txt', 'collectors.txt')) as $file) same(true, isset($files[$file]), $file.' is in the zip');
// The token the run gave $name: it must have met the name, and names.txt must have the token with the name's shape.
$token = function($name) use ($files) {
	same(true, isset($GLOBALS['zfsm_diag_names']['tokens'][$name]), 'the run gave a token to '.$name);
	has(zfsmDiagToken($name)."\t".zfsmDiagShape($name)."\n", $files['names.txt'], 'names.txt has that token and the name\'s shape');
	return zfsmDiagToken($name);
};
$ds = $token('CanaryDs One');
same(true, strpos($files['names.txt'], $ds."\t12 characters, 12 bytes, 1 space(s), mixed case\n") !== false, 'a name\'s shape is its length, its spaces and its case');
has("tank/$ds\tfilesystem\t", $files['zfs/datasets.txt'], 'a dataset is its pool and a token');
has("\t/mnt/tank/$ds\t", $files['zfs/datasets.txt'], 'the same token in its mount point');
has('["tank/'.$ds.'","tank/'.$token('CanaryGone Two').'","'.$token('ghostpool').'/'.$token('CanaryGhost').'","'.$token('CanaryBare').'","'.$token('CanaryClient').'/'.$token('photos').'"]', $files['plugin/settings-effective.txt'],
	'and in the settings that name it; a first word that is no pool this run knows is a token, alone or before a slash');
has('Directory Listing names a dataset that does not exist: '.zfsmDiagToken('CanaryBare')."\n", $files['summary.txt'], 'as it is in its finding');
has('Directory Listing names a dataset that does not exist: '.$token('ghostpool').'/'.$token('CanaryGhost')."\n", $files['summary.txt'], 'a pool only a setting names is no pool: its name is a token too');
has("\t-\tzfs\tmountedpool/".$token('CanaryMounted')."\trw\n", $files['zfs/mounts.txt'], 'and so does a pool only a mount names');
has("9004243\t5\t/usr/bin/php -q /usr/local/emhttp/plugins/zfs.master/scripts/rewrite.php tank/$ds\n", $files['plugin/jobs.txt'], 'a system path stays as it is, and the dataset after it is a token');
has('Directory Listing names a dataset that does not exist: tank/'.zfsmDiagToken('CanaryGone Two')."\n", $files['summary.txt'], 'a finding names a dataset by its token');
has('"name":"tank/'.$ds.'"', $files['plugin/inventory.json.txt'], 'and so does the Main tab\'s read');
has('"org.example:role":"'.zfsmDiagToken('Canary Role').'"', $files['plugin/inventory.json.txt'], 'where a user property\'s value is a token too');
has("tank/$ds\torg.example:role\t".$token('Canary Role')."\tlocal\n", $files['zfs/user-properties.txt'], 'a value its owner wrote is a token');
has("tank\tcom.".$token('canaryclient').':'.$token('canary')."_plan\t".$token('root@canaryhost:backup/CanaryRemote')."\tlocal\n", $files['zfs/user-properties.txt'], 'and so is one that names another server and its dataset; the words of a property\'s name that are its owner\'s are tokens');
has('"com.'.zfsmDiagToken('canaryclient').':'.zfsmDiagToken('canary').'_plan":', $files['plugin/inventory.json.txt'], 'as they are where the Main tab\'s read names the property');
has("comment\t".$token('Canary Comment')."\tlocal\n", $files['zfs/zpool-get-all.txt'], 'a pool\'s comment is a token');
$mount = $token('Canary Mount');
has("\t/mnt/tank/$mount\trw\tshared:52\t-\tzfs\ttank/$mount\trw\n", $files['zfs/mounts.txt'], 'a mount whose name holds a space is one token, in its folder and its dataset');
has("refresh_interval=\"60\"\nexclusion = ".$token('^.*CanaryPattern.*$')."\n".$token('mystery')." = ".$token('CanaryValue one')."\nsnap_prefix = ".$token('CanaryPrefix_')."\ndirectory_listing = ".$token('tank/CanaryDs One')."\nsize_units = ".$token('Canary Customer')."\n".$token('Canary stray note')."\n".$token('CanaryOwnSetting')." = ".$token('1')."\n".$token('[CanarySection]')."\n", $files['plugin/settings-saved.cfg.txt'],
	'the saved settings keep a known setting at the value the plugin uses; a pattern, a prefix, a list of datasets, an unknown setting, a value the plugin corrects and a line that sets nothing are each one token, with the lines a value runs on to left out');
has("snap_prefix\t\"".zfsmDiagToken('CanaryPrefix_')."\"\t\"\"\tsaved\n", $files['plugin/settings-effective.txt'], 'the prefix its owner wrote is a token where the settings are listed as used');
has($token('canarysender').' ('.$token('Canary Laptop').'): restrict: ok, from: ok, name: ok', $files['plugin/replication-receive.txt'], 'a sender and its key\'s comment are tokens');
has("tank/$ds/".zfsmDiagToken('canarysender')."\texec\toff\tlocal\n", $files['plugin/replication-receive.txt'], 'the same token in the sender\'s area');
same(1, preg_match('~^'.preg_quote($token('canarybackup'), '~')."\tip-[0-9a-f]{8}\t2222\t".preg_quote((string)zfsmKeyFingerprint($remote_key), '~').'$~m', $files['plugin/replication-send.txt']),
	'a server this one sends to is a token, its address too, and its pinned host key is its fingerprint: '.$files['plugin/replication-send.txt']);
same(1, preg_match('~^'.preg_quote($token('canaryhostbox'), '~')."\tip-[0-9a-f]{8}\t22\t".preg_quote($token('canaryuser'), '~')."\t".preg_quote((string)zfsmKeyFingerprint($remote_key), '~').'$~m', $files['plugin/replication-send.txt']),
	'a ZFS host is listed the same way, with the user it logs in as a token');
$log = $files['plugin/log.txt'];
$gone = 'tank/'.$token('CanaryGone').'@'.$token('CanarySnap');
has("ZFS Snapshot Destroy: $gone failed: cannot destroy ?$gone?: dataset is busy\n", $log, 'a name that is gone is a token too, and the words after it stay');
has('Jan  2 10:00:00 '.$token('CanaryTower').' zfs.master[41]: ZFS Snapshot Destroy: '.$gone, $log, 'the server\'s own name, as the system log has it, is a token');
$noted = "tank/$ds@".$token('CanaryNoted');
has("ZFS Snapshot Note: $noted failed: cannot set property for ?$noted?: permission denied\n", $log, 'a note zfs refused names its snapshot by tokens, as any other action');
has("Rewrite of tank/$ds started: zfs rewrite -r tank/$ds\n", $log, 'a known name with a space ends where it ends');
has("Rewrite of tank/$ds stopped: the array is stopping. Start it again", $log, 'and before what an array stop left undone');
has("Rewrite of tank/$ds finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. Free space: 1.2 TiB before, 1.4 TiB now. First not rewritten (Text file busy): /mnt/tank/$ds/", $log, 'and before how many files it left out, and why');
$films = '/mnt/tank/'.$ds.'/'.$token('Canary Old Folder');
foreach (array('started: zfs rewrite -r -x -v '.$films, 'stopped: the array is stopping. Start it again once the array is up: it begins with the first file', 'not started: the array is stopping',
	'failed after 1 file rewritten: signal 9 ended zfs rewrite', 'finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. First not rewritten (Text file busy): '.$films.'/') as $words) {
	has('Rewrite of '.$films.' '.$words, $log, 'a folder\'s rewrite, its path a token and the words after it as logged');
}
foreach (array("tank/$ds", $films) as $what) {
	has("ZFS Dataset Rewrite: tank/$ds failed: A rewrite of $what is already running\n", $log, 'nor starts while one runs');
	has("ZFS Directory Move: $films failed: A rewrite of $what is running and would miss the files in this folder. Try again once it is done\n", $log, 'nor lets a folder go');
}
has("ZFS Directory Convert: $films failed: This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: this server has it or part of it mounted at /mnt/tank/$ds/", $log, 'a folder in use: why it was not converted');
foreach (array('; this server has a disk image mounted from /mnt/user/', '; container '.$token('canarycontainer').' has it or part of it mounted'."\n", ' Using it now: container '.$token('canarycontainer').' is using /',
	'; process '.$token('canary_backup').".sh (pid 9) is using $films/", "; and 12 more\n", "; $films/", ' is open through /mnt/user; a computer on the network (process smbd, pid 9) is using ', '; (stopped looking after 10 seconds, there may be more)'."\n") as $words) has($words, $log, 'and what uses it, each name a token');
$name = 'tank/'.$ds.'/'.$token('Canary Old Folder').'?';
foreach (array('?'.$name.": dataset is busy. rsync failed with exit code 23\n", '?'.$name.": mount failed. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: /mnt/tank/$ds/",
	' failed: The old folder could not be removed, or only in part. The dataset has every file'."\n", ' failed: tank/'.$ds.' is Read Only, as each copy is, and only a folder', ' convert the folder again: tank/'.$ds.'/'.$token('Canary Old Folder')."\n") as $words) has($words, $log, 'a convert that failed says what to do');
has(' failed: A convert, or something else that stops containers or VMs, runs now. Try again once that one is done'."\n", $log, 'and that another one runs');
has('ZFS Directory Convert: a convert, or something else that stops containers or VMs, runs now, so the next run converts the new folders'."\n", $log, 'and that a schedule waits for it');
foreach (array('ZFS Directory Convert: container '.$token('canarycontainer').' failed: It was stopped for the convert and is not started again: Error response from daemon: ', ': port is already allocated'."\n",
	'ZFS Directory Convert: Containers running again: '.$token('canarystack').', '.$token('canary_web')."\n",
	' A container could not be stopped: Error response from daemon: cannot stop container: '.$token('canarycontainer').": permission denied\n") as $words) has($words, $log, 'and which containers it stopped, each name a token');
$canary_vm = $token('Canary').' '.$token('Windows');
foreach (array('; VM '.$canary_vm.' is using /mnt/tank/', ' VM '.$canary_vm.' could not be forced off: error: ', ': VM '.$canary_vm.' failed: It was stopped for the convert and is not started again: error: ',
	': VMs forced off, as they did not shut down in time: '.$canary_vm.', '.$token('canary_vm')."\n", ': VMs running again: '.$canary_vm.', '.$token('canary_vm')."\n") as $words) has($words, $log, 'and which VMs, each word of a name a token');
$rolled = "ZFS Snapshot Rollback: tank/$ds@".$token('CanarySnapA').' failed: Nothing was rolled back: ';
foreach (array($rolled.'what uses it has changed since you reviewed it, so please review it again. Using it now: container '.$token('canarycontainer').' may be using it through /mnt/user; VM '.$canary_vm.' is using /dev/'.$token('zd0').'; process '.$token('canary_backup').".sh (pid 9) is using /mnt/tank/$ds/", "; and 2 more\n",
	$rolled.'it is still in use. Using it now: container '.$token('canarycontainer').' has it mounted. Stop what uses it, then try again'."\n",
	'ZFS Snapshot Rollback: container '.$token('canarycontainer').' failed: It was stopped for the rollback and is not started again: Error response from daemon: ') as $words) has($words, $log, 'and what a rollback stopped, or was refused for');
has("ZFS Snapshot Switch: tank/$ds@".$token('CanarySnapA').' failed: Nothing was switched: what uses it has changed since you reviewed it, so please review it again. Using it now: container '.$token('canarycontainer').' has it mounted; VM '.$canary_vm." is using /mnt/tank/$ds/", $log, 'what a switch was refused for');
has(" is in use, and a switch unmounts it and each below it. Using it now: process ".$token('canary_backup').".sh (pid 9) is using /mnt/tank/$ds/".$token('Canary Old Folder').". Stop them first\n", $log, 'or refused as a program uses it');
foreach (ZFSM_STOPS_TITLES as $what => $title) has($title.': container '.$token('canarycontainer').' failed: It was stopped for '.$what." and is not started again: /mnt/tank/$ds/".$token('Canary Old Folder')." is not in its place, so it would write to an empty folder there\n", $log, 'and what '.$what.' left stopped');
has('ZFS Dataset Lock: Containers left off, to start after Unlock: '.$token('canarystack').', '.$token('canary_web')."\n", $log, 'and what a lock left off');
has('ZFS Dataset Destroy: VM '.$canary_vm.' failed: It was stopped for the destroy and is not started again: A disk of it is gone: /mnt/user/', $log, 'or a destroy, as its disk went');
has(' failed: Only a real folder can be changed here; this one is a link to /mnt/tank/', $log, 'a folder action refused for a link says so');
has(": started by Run Now in Settings\n", $log, 'the words of Run Now\'s start stay as logged');
has(": Run Now is done\n", $log, 'and those of its end');
has(": started by a script\n", $log, 'and of a script\'s');
has(' not started by a script: Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copies of tank/'.$token('CanaryCall Under')
	.' and below the same snapshot name as this run. Try again in 10 seconds'."\n", $log, 'a call refused keeps its words after the dataset it names');
has("ZFS Dataset Destroy: tank/".$token('Canary failed Vol')." succeeded\n", $log, 'a known name is whole though one of the plugin\'s own words is in it');
has("ZFS Dataset Destroy: tank/".$token('Canary Old Stuff')." succeeded\n", $log, 'a name with a space that is gone ends at the plugin\'s own word');
has("ZFS Dataset Destroy: tank/".$token('Canary Gone finished movies')." succeeded\n", $log, 'and one of the plugin\'s words in it ends it only with what follows that word in a log line');
has("ZFS Master NG dataset inventory failed for otherpool: zfs timed out\n", $log, 'a pool Unraid lists keeps its name where it stands alone, imported or not');
has('ssh: connect to host '.$token('canarynas').' port 22: Connection refused, as '.$token('root@canaryhost:backup/CanaryRemote')."\n", $log, 'this server\'s name as Unraid has it is a token; another server, its user and its dataset are one token, the one they have as a property\'s value');
has("ZFS Snapshot Destroy: tank/$ds@".$token('CanaryA').','.$token('CanaryB').','.$token('CanaryC')." succeeded\n", $log, 'each snapshot of a list is a token');
has("ZFS Snapshot Destroy: Snapshots of 2 datasets failed: The snapshots this would delete have changed since you reviewed them\n", $log, 'several datasets\' refusal names none');
has('ZFS Snapshot Destroy: Snapshots of 3 datasets failed: The dry run of tank/'.$token('CanaryDryGone')." failed: ZFS reported nothing to destroy\n", $log, 'or the one whose dry run failed, with why');
$exported = 'exportedpool/'.$token('CanaryVol').'@'.zfsmDiagToken('CanaryA');
has("Replication of $exported to exportedpool/".$token('CanaryCopy')." (in full) started: zfs send -P -v -L $exported | zfs receive -s -u -o volmode=none exportedpool/".zfsmDiagToken('CanaryCopy')."\n", $log, 'a pool nothing lists is known once a log line names its dataset, in the command the line repeats too');
has(' started: zfs send -P -v -t (a resume token, left out) | zfs receive -s tank/'.zfsmDiagToken('CanaryCopy')."\n", $log, 'a resume token is left out');
$remote = 'remotepool/'.$token('CanaryArea').'/'.$token('CanaryTower').'/'.$token('CanaryRemoteCopy');
same(1, preg_match('~ to '.preg_quote($remote.' on server '.$token('canary.backup').' (in full) started: zfs send -P -v -L tank/'.$ds.'@'.zfsmDiagToken('CanarySnapA').' | ssh ', '~').'ip-[0-9a-f]{8} '
	.preg_quote('zfsm-replica 1 receive (as hex) '.$remote, '~').'\n~', $log), 'a copy on another server: its pool stays as a pool here does, its server is a token though no longer in remotes.json, and its request is read from hex: '.$log);
has('(zfsm-replica 1 receive (as hex) '.$remote.' remotepool/'.$token('CanaryArea').'/'.$token('CanaryTower').'/'.$token('CanaryOrigin').'@'.zfsmDiagToken('CanarySnapA')." whole)\n", $log, 'a clone\'s request there: both its names are read from hex');
has('ZFS Replication: tank/'.$ds.' failed: Replication to '.$token('CanaryTyped').'/'.$token('Name').' on server '.zfsmDiagToken('canary.backup').' not started: On '.zfsmDiagToken('canary.backup').' the copy goes inside remotepool/'.$token('CanaryArea').'/'.zfsmDiagToken('CanaryTower').', so give it one name with no slash, such as '.$token('Canary Name')."\n", $log,
	'a refusal to send there: its area is its pool and tokens, and the name it gives as its example is one token');
has('ZFS Replication: tank/'.$ds.' failed: Replication to '.$token('CanaryGone').' on server '.zfsmDiagToken('media').' not started: '.zfsmDiagToken('media').' does not accept this server?s key: copy its Key Line, in Settings here', $log,
	'a server removed since is a token wherever the start that failed names it, though it is one of the word net\'s words');
has(' not started: The key line on '.zfsmDiagToken('canary.backup').' is for '.zfsmDiagToken('remote').', but this server is '.zfsmDiagToken('CanaryNas').': ', $log, 'this server\'s name before a rename is a token');
has('. Copies already in '.zfsmDiagToken('remote').'?s area stay there', $log, 'wherever the line names it');
has('Replication of tank/'.$token('CanarySrc').' to '.$token('Canary Name').' on server '.zfsmDiagToken('canary.backup').' not started: Nothing answers SSH at ', $log, 'the name it was given there, spaces and all, ends the dataset\'s; the server is the same token');
has(' to tank/'.zfsmDiagToken('CanaryCopy').' (changes since '.$token('CanaryBase').') started: zfs send -i tank/'.$ds.'@'.zfsmDiagToken('CanaryBase'), $log, 'a snapshot the plugin names by its short name alone is a token, the one it has after its dataset');
has('Replication of tank/'.$ds.' to tank/'.zfsmDiagToken('CanaryCopy').' replaces the copy, which no longer matched; the old copy is now tank/'.$token('CanaryCopy_replaced_20261124_1251')."\n", $log,
	'a copy renamed aside: each name is a token, and the words between them stay');
has('Replication of tank/'.$ds.' to tank/'.zfsmDiagToken('CanaryCopy').' failed, so the old copy is back at tank/'.zfsmDiagToken('CanaryCopy')."\n", $log, 'and one renamed back');
has('Replication of tank/'.$ds.' to tank/'.$token('CanaryAhead').' replaces the copy, which held a newer snapshot than the one sent; the old copy is now tank/'.$token('CanaryAhead_replaced_20261124_1252')."\n", $log,
	'and one that was ahead');
has('Replication of tank/'.$ds.' to tank/'.$token('CanaryRolled Copy').' rolls the copy back to '.$token('CanaryRollTo').', destroying '.$token('CanaryGoneA').', '.$token('CanaryGoneB')
	.", which this dataset does not have\n", $log, 'a copy rolled back: each name is a token, and the words between them stay');
has('Replication of tank/'.$ds.' to tank/'.$token('CanaryRolled Copy').' not started: tank/'.$token('CanaryRolled Copy').' could not be rolled back to '.$token('CanaryRollTo')
	.': cannot destroy ?tank/'.$token('CanaryRolled Copy').'@'.$token('CanaryGoneA')."?: dataset is busy\n", $log, 'and one zfs refused: its why stays');
has(' could not be rolled back to '.$token('CanaryRollTo').': tank/'.$token('CanaryRolled Copy').'@'.$token('CanaryHeldSnap').' is held, and the rollback would destroy it: release its hold first'."\n", $log,
	'one held there: its name a token, the words stay');
has(' (changes since '.$token('CanaryRollTo').'). The mark that let this copy roll back could not be removed: cannot destroy ?tank/'.$ds.'#'.$token('zfsmr_'.bin2hex('tank/CanaryRolled Copy'))
	."?: Input/output error.\n", $log, 'the mark left: its name a token, the copy\'s hex in it too, and the words stay');
same(false, strpos($log, bin2hex('CanaryRolled')), 'the copy\'s name as hex nowhere');
has(' could not be rolled back to '.$token('CanaryRollTo').': cannot create bookmark ?tank/'.$token('CanaryRolled Copy').'#'.$token('zfsmr_'.bin2hex('tank/CanaryChain Copy'))."?: permission denied\n", $log,
	'its own copy\'s mark not made: the name a token, the hex of that copy\'s name in it too');
same(false, strpos($log, bin2hex('CanaryChain')), 'that copy\'s name as hex nowhere');
has(' not started: '.$remote.' on server '.$token('canary.backup').' could not be rolled back to '.$token('CanaryRemoteTo').': a server with ZFS Master NG rolls back nothing it is sent, so roll it back there, destroying '
	.$token('CanaryRemoteGoneA').', '.$token('CanaryRemoteGoneB').", and the next replication adds to it\n", $log, 'a copy to roll back on its server: its names tokens, the words stay');

has(' refused: tank/'.$token('CanaryElse').'/'.$token('x').' is not inside tank/'.$ds.'/'.zfsmDiagToken('canarysender').' (zfsm-replica 1 exists (as hex) tank/'.$ds.'/'.$token('CanaryHex').')', $log, 'a dataset a request names as hex is read and replaced');
has('Convert: cloning /mnt/tank/'.$ds.'/'.$token('Canary Artist - Album (2019)')." failed, so rsync copies it: cp failed\n", $log, 'a folder\'s path ends where the plugin\'s words follow it, and the why after them stays');
$folder = $token('Canary Old Folder');
has("ZFS Directory Delete: /mnt/tank/$ds/$folder failed: Destructive Mode is disabled in ZFS Master NG settings\n", $log, 'a folder with spaces that an action was refused for is one token, and the refusal stays');
has("ZFS Directory Convert: /mnt/tank/$ds/$folder succeeded\n", $log, 'and the action that worked names it by the same token');
has("ZFS Directory Delete: /mnt/tank/$ds/$folder failed: rmdir: failed to remove ?/mnt/tank/$ds/$folder?: Directory not empty\n", $log, 'a folder an error quotes ends at its closing quote: the same token, and the why stays');
has("ZFS Directory Delete: /mnt/tank/$ds/$folder failed: Another filesystem is mounted inside this directory at /mnt/tank/$ds/$folder/".$token('Canary Inner')."; unmount or move it first\n", $log,
	'a mount inside it ends before the refusal\'s last words');
has('ZFS Dataset Promote: tank/'.$token('CanaryPro Pv').' failed: Nothing was promoted: tank/'.$token('CanaryPro Pv')
	." is a snapshot preview: promoting it would move the older snapshots of its origin into it\n", $log, 'Promote\'s refusal of a preview keeps its why');
has('ZFS Dataset Promote: tank/'.$token('CanaryPro Sw').' failed: Nothing was promoted: tank/'.$token('CanaryPro Sw')
	." is set aside by a switch to an older snapshot: promoting it would take the older snapshots back from the dataset switched\n", $log, 'and of a switch\'s aside');
has('ZFS Dataset Promote: tank/'.$token('CanaryPro Cl').' failed: Nothing was promoted: tank/'.$token('CanaryPro Cl').' is a clone of tank/'.$token('CanaryPro Src').'@'.$token('CanaryPro Snap')
	.', and tank/'.$token('CanaryPro Src')." is part of a switch to an older snapshot: promoting it would move snapshots the switch needs into it. Switch Back or Make Permanent first\n", $log, 'and of a clone of a snapshot a switch holds');
has('ZFS Dataset Destroy: tank/'.$token('CanaryDes Sw').' failed: tank/'.$token('CanaryDes Sw')." is part of a switch to an older snapshot: Switch Back or Make Permanent first\n", $log, 'Destroy\'s refusal of one a switch needs keeps its why');
has('ZFS Dataset Destroy: tank/'.$token('CanaryDes Box').' failed: tank/'.$token('CanaryDes Box').'/'.$token('CanaryDes Aside').', below tank/'.$token('CanaryDes Box')
	.", is part of a switch to an older snapshot: Switch Back or Make Permanent first\n", $log, 'and of one holding it');
$switch = array("'" => '?', 'CanarySw One' => $token('CanarySw One'), 'CanarySw Kid' => $token('CanarySw Kid'), 'CanarySw Keep' => $token('CanarySw Keep'), 'CanarySw Leg' => $token('CanarySw Leg'), 'CanarySwSnap' => $token('CanarySwSnap'),
	'CanarySw One-switched-2026-12-22' => $token('CanarySw One-switched-2026-12-22'));
foreach (ZFSM_TEST_SWITCH_SAID as $said) has(strtr("ZFS Snapshot Switch: tank/CanarySw One@CanarySwSnap failed: $said\n", $switch), $log, 'Switch\'s words stay: '.$said);
has(strtr('ZFS Snapshot Switch: tank/CanarySw One@CanarySwSnap: '.ZFSM_TEST_SWITCH_NOTE."\n", $switch), $log, 'and its note on a key it could not unload');
// Under the previews' folder, which is no pool, each part of the path is a folder's name.
$back = array("'" => '?', '/mnt/zfsm-preview/tank/' => '/mnt/'.$token('zfsm-preview').'/'.$token('tank').'/');
foreach (array('CanarySb One', 'CanarySb Kid', 'CanarySb Keep', 'CanarySb Leg', 'CanarySb Nob', 'CanarySb Aside', 'CanarySb Two', 'CanarySb Do first', 'CanarySb New', 'CanarySb Nu and 2024', 'CanarySbSnap', 'CanarySb One-preview-CanarySbSnap') as $name) $back[$name] = $token($name);
foreach (ZFSM_TEST_SWITCH_BACK_SAID as $said) has(strtr("ZFS Snapshot Switch Back: tank/CanarySb Aside failed: $said\n", $back), $log, 'Switch back\'s words stay: '.$said);
has(strtr('ZFS Snapshot Switch Back: tank/CanarySb Aside: '.ZFSM_TEST_SWITCH_BACK_NOTE."\n", $back), $log, 'and its note on a key it could not unload');
$made = array("'" => '?', '/mnt/zfsm-preview/tank/' => '/mnt/'.$token('zfsm-preview').'/'.$token('tank').'/');
foreach (array('CanaryMp One', 'CanaryMp Kid', 'CanaryMp In', 'CanaryMp Two', 'CanaryMp Aside', 'CanaryMp Peek', 'CanaryMpSnap', 'CanaryMpTag') as $name) $made[$name] = $token($name);
foreach (ZFSM_TEST_PERMANENT_SAID as list($subject, $said)) has(strtr("ZFS Make Permanent: $subject failed: $said\n", $made), $log, 'Make Permanent\'s words stay: '.$said);
has('Convert: cloning /mnt/tank/'.$ds.'/'.$token('Canary Mix | Live (in full)')." failed, so rsync copies it: cp failed\n", $log, 'a folder\'s name keeps the words that would end a dataset\'s');
// Keep's words after a name stay: what it removed and why, what stayed and why; a name holding Keep's own words stays one token.
$copy = 'tank/'.zfsmDiagToken('CanaryCopy');
has("Removed tank/$ds@".zfsmDiagToken('CanaryKeepOld')." (not among the newest 3, 7 daily and 4 weekly its schedule keeps)\n", $log, 'a removal keeps its why');
has("Removed tank/$ds@".zfsmDiagToken('CanaryPfx: cannot destroy private 1 stays too')." (not among the newest 3, 7 daily and 4 weekly its schedule keeps)\n", $log, 'and a snapshot named with Keep\'s words stays one name');
has("Replication of tank/$ds to $copy: Keep could not read the snapshots of $copy\n", $log, 'a read that failed keeps what failed');
has("Replication of tank/$ds to $copy: snapshot taken, not sent while a Parity-Check runs; the first run after the check sends the changes\n", $log, 'a held copy keeps its name and why');
has("Replication of tank/$ds to $copy: not sent while a Parity-Check runs; the first run after the check sends the changes\n", $log, 'one of a run that takes no snapshot too');
has("Replication of tank/$ds to $copy not started: $copy already holds tank/$ds@".zfsmDiagToken('CanarySendsHeld')."\n", $log, 'a copy that holds the newest snapshot keeps its name and why');
has("Replication of tank/$ds to $copy not started: $copy already holds another snapshot by the name of tank/$ds@".zfsmDiagToken('CanarySendsTwin')."; rename or destroy one of the two\n", $log, 'a snapshot whose name the copy has');
has("Replication of tank/$ds to $copy leaves out, as the copy already holds another snapshot by the name of each (tank/$ds@".zfsmDiagToken('CanarySendsOut').", tank/$ds@".zfsmDiagToken('CanarySends Out2').")\n", $log, 'and those left out for it');
has("Replication of tank/$ds to $copy not started: ".ZFSM_REPLICA_TOO_LONG.": tank/$ds@".zfsmDiagToken('CanarySendsLong')."\n", $log, 'and a snapshot whose name is too long');
has("Replication of tank/$ds to $copy: Keep could not remove $copy@".zfsmDiagToken('CanaryKeepCopy')." (cannot destroy ?$copy@".zfsmDiagToken('CanaryKeepCopy')."?: Input/output error), so its source stays too: tank/$ds@".zfsmDiagToken('CanaryKeepCopy').". They stay, and the next run tries again\n", $log,
	'a removal that failed keeps what stayed and why');
has("Replication of tank/$ds to $copy: Copy Keeps could not remove $copy@".zfsmDiagToken('CanaryCopyKept')." (cannot destroy ?$copy@".zfsmDiagToken('CanaryCopyKept')."?: Input/output error). It stays, and the next run tries again\n", $log,
	'and Copy Keeps\' words after the copy');
has("Replication of tank/$ds to $copy: Keep could not read the snapshots of tank/$ds. Copy Keeps could not read the snapshots of $copy\n", $log, 'each read that failed');
has("Replication of tank/$ds to $copy: Keep could not read the snapshots of tank/$ds. Keep could not read the snapshots of $copy\n", $log, 'also in today\'s words');
has("Removed $copy@".zfsmDiagToken('CanaryKeepCopy')." (not among the newest 3 its schedule keeps in the copy)\n", $log, 'as a removal from the copy');
$pfx = "tank/$ds@".zfsmDiagToken('CanaryPfx: cannot destroy private 2');
has("may still be on tank/$ds@".zfsmDiagToken('CanaryKeepHeld')." (cannot release hold from snapshot ?tank/$ds@".zfsmDiagToken('CanaryKeepHeld')."?: permission denied); $pfx (cannot release hold from snapshot ?$pfx?: permission denied). They stay until a run that lands takes the hold off.\n", $log,
	'a hold left on keeps zfs\'s why, a name with Keep\'s words too');
has("could not be held: tank/$ds@".zfsmDiagToken('CanarySnapA')." (cannot hold snapshot ?tank/$ds@".zfsmDiagToken('CanarySnapA')."?: permission denied). If Keep or a removal by hand takes it first, this copy cannot carry on.\n", $log, 'and one not put on');
// Snapshot Every Dataset's run: each snapshot it could not take is its dataset's token and the snapshot's, and every why stays;
// in running text its id is a word the plugin doesn't use, so a token too.
$snap = zfsmDiagToken('CanaryPrefix_1');
has("Schedule ".zfsmDiagToken('0a1b2c3f').": Scheduled snapshots of 3 of 5 dataset(s) taken. Could not take tank/".$token('CanarySnapSched')."@$snap (cannot create snapshot ?tank/".$token('CanarySnapSched')."@$snap?: out of space); tank/$ds@$snap (cannot create snapshot ?tank/$ds@$snap?: dataset is busy). "
	."Keep could not remove the snapshots of tank (they could not be read: cannot open ?tank?: Input/output error). They stay, and the next run tries again\n", $log, 'a snapshot run\'s line');
has("\n0a1b2c3f\t(every dataset)\t(snapshots only)\tevery hour at :30\t2\t0\t(none since the server started)\n", $files['plugin/replication-schedules.txt'], 'its row');
// A dataset's own: its name a token, and the plugin's words after it in clear.
$own = 'Schedule '.zfsmDiagToken('0a1b2c3e').': Scheduled snapshots ';
has($own.'of 2 of 2 dataset(s) (tank/'.$token('CanaryOwn Ds')." and below) taken\n", $log, 'an own schedule\'s run says whose datasets it took');
has($own.'of 2 of 2 dataset(s) (tank/'.$token('CanaryOwn Ds').' and below) taken'.ZFSM_TEST_COMMANDS_SAID."\n", $log, 'and which of its commands failed');
has($own.'of 1 of 1 dataset(s) (tank/'.$token('CanaryOwn Ds')." only) taken\n", $log, 'one of This dataset only');
has($own.'of 3 of 3 dataset(s) (those below tank/'.$token('CanaryOwn Ds').") taken\n", $log, 'and of Only those below');
has('Scheduled copies of tank/'.$token('CanaryCmd Own').' only: still running'.ZFSM_TEST_COMMANDS_SAID."\n", $log, 'This dataset only, before its copies are sent');
has('Scheduled copies of those below tank/'.$token('CanaryCmd Own').': still running'.ZFSM_TEST_COMMANDS_SAID."\n", $log, 'and Only those below');
has('of the copies of tank/'.$token('CanaryCall Under')." only the same snapshot name as this run. Try again in 10 seconds\n", $log, 'and one a call can\'t share a name with');
has($own.'of tank/'.$token('CanaryOwnRo').' not taken: tank/'.$token('CanaryOwnRo').' is Read Only. Scheduled snapshots and copies skip it. Remove its schedule in Settings'."\n",
	$log, 'and why it took none');
has($own.'of tank/'.$token('CanaryOwnGone').' not taken: tank/'.$token('CanaryOwnGone')." is gone. Remove its schedule in Settings\n", $log, 'of one gone');
has($own.'of tank/'.$token('CanaryOwnLeg').' not taken: tank/'.$token('CanaryOwnLeg')." is mounted legacy. Scheduled snapshots and copies skip it. Remove its schedule in Settings\n", $log, 'of one mounted legacy');
has($own.'of tank/'.$token('CanaryOwnPv').' not taken: tank/'.$token('CanaryOwnPv')." is a snapshot preview. Scheduled snapshots and copies skip it. Remove its schedule in Settings\n", $log, 'of a snapshot preview');
has($own.'of tank/'.$token('CanaryOwn Sw').' not taken: tank/'.$token('CanaryOwn Sw')." is set aside by a switch to an older snapshot. Scheduled snapshots and copies skip it. Remove its schedule in Settings\n", $log, 'of a switch\'s aside');
has($own.'of tank/'.$token('CanaryOwnSan').' not taken: tank/'.$token('CanaryOwnSan')." has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot. Take it over in its Schedules, or remove its schedule in Settings\n", $log, 'of one with Sanoid\'s snapshots');
has($own.'of 1 of 1 dataset(s) (tank/'.$token('CanaryOwnSelf').' and below) taken. Not taken: tank/'.$token('CanaryOwnSelf')." has Sanoid or Syncoid snapshots. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot\n",
	$log, 'and one that took those below but not its own');
has($own.'of tank/'.$token('CanaryOwn Again').' not taken: tank/'.$token('CanaryOwn Again')." has a Sanoid or Syncoid snapshot taken after Take Over. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot. Take it over in its Schedules, or remove its schedule in Settings\n",
	$log, 'of one with Sanoid\'s snapshots taken after Take Over');
has($own.'of tank/'.$token('CanaryOwn Unread').' not taken: tank/'.$token('CanaryOwn Unread')." was taken over, but its snapshots could not be read. Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot. Remove its schedule in Settings\n",
	$log, 'of one taken over whose snapshots could not be read');
has('tank/'.$token('CanaryTk Done')." taken over from Sanoid and Syncoid, with 2 dataset(s) below it\n", $log, 'a dataset taken over with those below it');
has('tank/'.$token('CanaryTk Solo')." taken over from Sanoid and Syncoid\n", $log, 'and one alone');
has('tank/'.$token('CanaryTk Fail').' could not all be taken over: cannot set property for ?tank/'.$token('CanaryTk Fail').'/'.$token('kid')."?: permission denied\n", $log, 'and one that could not be');
has('tank/'.$token('CanaryTk Ro')." taken over from Sanoid and Syncoid; 1 copy below it set Read Only\n", $log, 'one with a copy below it set Read Only');
has('tank/'.$token('CanaryTk Kp')." taken over from Sanoid and Syncoid, with 2 dataset(s) below it; 3 copies below it set Read Only; 14 of their snapshots join Keep\n", $log, 'one whose Sanoid and Syncoid snapshots joined Keep');
$nt = 'tank/'.$token('CanaryTk Nt').'/'.$token('a b');
has('tank/'.$token('CanaryTk Nt').' was not taken over: the Sanoid and Syncoid snapshots of '.$nt.' could not join Keep: cannot set property for ?'.$nt.'@'.zfsmDiagToken('autosnap_2026-12-01_00:00:01_daily')."?: permission denied\n",
	$log, 'and one whose snapshots could not join Keep, naming which dataset\'s');
$bm_sync = zfsmDiagToken('syncoid_CanaryHost_2026-12-01:00:00:01-GMT00:00');
has('tank/'.$ds.' was not taken over: a bookmark of tank/'.$ds.'@'.$bm_sync.' could not be made: cannot create bookmark ?tank/'.$ds.'#'.$bm_sync."?: permission denied\n",
	$log, 'and one whose Syncoid snapshot could not be bookmarked, the host in its name hidden too');
has('tank/'.$token('CanaryTk Rf').' could not be taken over: tank/'.$token('CanaryTk Rf').'/'.$token('copy').' could not be set Read Only: cannot set property for ?tank/'.$token('CanaryTk Rf').'/'.$token('copy')."?: permission denied\n",
	$log, 'and one whose copy could not be set Read Only');
$rp = 'tank/'.$token('CanaryTk Rp');
has($rp." could not all be taken over: cannot set property for ?".$rp."?: permission denied. Set Read Only already: ".$rp.'/'.$token('a b').', '.$rp.'/'.$token('c').', '.$rp.'/'.$token('d').", and 1 more\n",
	$log, 'and the copies it set Read Only before it failed');
$mv = function($name) use ($token) { return 'tank/'.$token('CanaryMv '.$name); };
same("cannot open 'tank/".zfsmDiagToken('CanaryQt Old below it is mounted')."': busy", zfsmDiagAnonText("cannot open 'tank/CanaryQt Old below it is mounted': busy"),
	'a name zfs quotes is whole to its closing quote, though it holds words the log uses');
has('Moved ?'.$mv('Old below it is mounted').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Src').'?, a copy of ?'.$mv('Src')."? that Syncoid made\n", $log, 'a copy Take Over moved, where to, and of which, each name quoted and whole, the old one holding words the log uses');
has($mv('Src').' taken over, but ?'.$mv('Busy').'? did not move: cannot rename ?'.$mv('Busy').'?: dataset is busy. It is unmounted and Read Only where it was; ?'.$mv('Two').'? did not move: '
	.'whether it can move could not be read: cannot open ?'.$mv('Two').'/'.$token('kid').'?: Input/output error. The first scheduled copy of ?'.$mv('Src').'?, and of ?'.$mv('Kid')."?, may send everything\n",
	$log, 'and copies that did not move, each with why');
has($mv('One').' taken over, but ?'.$mv('Cp').'? did not move: cannot unmount ?/mnt/tank/'.$token('CanaryMv Cp').'?: pool or dataset is busy. Unmounted already: ?'.$mv('Cp').'/'.$token('a.b').'?, ?'
	.$mv('Cp').'/'.$token('c d').'?. The first scheduled copy of ?'.$mv('One')."? may send everything\n", $log, 'one alone, those below it it unmounted, its source last');
has($mv('Sa').' taken over, but ?'.$mv('Sb').'? did not move: ?'.$mv('Sb').'/'.$token('c d').'? below it changed after the review. It is unmounted and Read Only where it was; ?'.$mv('Sc').'? did not move: '
	.'the newest snapshot the review saw of ?'.$mv('Sc').'/'.$token('e f').'? below it could not be found again. It is unmounted and Read Only where it was. The first scheduled copy of ?'.$mv('Sa')."? may send everything\n",
	$log, 'and copies not as the review saw them, naming which');
has($mv('Mf').' could not all be taken over: cannot set property for ?'.$mv('Mf').'?: permission denied; moved already: ?'.$mv('Mc').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Mf')."?\n",
	$log, 'and the copies it moved before the mark failed');
has($mv('Mg').' could not all be taken over: cannot set property for ?'.$mv('Mg').'?: permission denied. Set Read Only already: ?'.$mv('Ro x').'?; moved already: ?'.$mv('Md').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Mg').'?. '
	.'?'.$mv('Me').'? did not move: cannot rename ?'.$mv('Me')."?: dataset is busy. It is unmounted and Read Only where it was\n", $log, 'and those that did not move, each with why');
has($mv('Th').' taken over, but ?'.$mv('At').'?, where the scheduled copies go already, was not set as copies made here are: cannot set property for ?'.$mv('At')."?: permission denied\n",
	$log, 'and one there already that could not be set as a copy made here');
has($mv('Ua').' taken over; moved ?'.$mv('Uc Moved: 12').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Ua').'?, ?'.$mv('Ud').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Ue').'?, but '
	.'?'.$mv('Ub').'? did not move: cannot rename ?'.$mv('Ub').'?: dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of ?'.$mv('Ua')."? may send everything\n", $log,
	'and each that moved, a name holding words the log uses whole, then those that did not');
has($mv('Ti').' taken over, but ?'.$mv('Au').'?, where the scheduled copies go already, is unmounted and Read Only, but ?'.$mv('Au').'/'.$token('g h')."? below it changed after the review\n",
	$log, 'and one there already that changed after the review');
has($mv('Tj').' taken over; moved ?'.$mv('Aw').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Tj').'?, but ?'.$mv('Av').'?, where the scheduled copies go already, was not set as copies made here are: '
	.'cannot unmount ?/mnt/tank/'.$token('CanaryMv Av').'?: pool or dataset is busy. Unmounted already: ?'.$mv('Av').'/'.$token('i j')."?\n", $log, 'and each moved with one there already left unmounted');
has($mv('Sd').' taken over, but ?'.$mv('Se').'? did not move: cannot set property for ?'.$mv('Se').'/'.$token('k l').'?: permission denied. Unmounted already: ?'.$mv('Se').'/'.$token('k l').'?, ?'.$mv('Se')
	.'?. Set Read Only already: ?'.$mv('Se').'?. The first scheduled copy of ?'.$mv('Sd')."? may send everything\n", $log, 'and one partly set, each name it set ended where the next sentence starts');
has($mv('Sf').' taken over; moved ?'.$mv('Sg').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryMv Sf').'?, but ?'.$mv('Sg').'? moved with an error: cannot mount ?/mnt/tank/'.$token('CanaryMv Under').'/'
	.$token('CanaryMv Sf')."?: mountpoint is not a directory\n", $log, 'and one moved with an error');
has('Rolled back ?'.$mv('Rb').'? to ?'.$mv('Rb').'@'.$token('CanaryRbSnap').'?, a copy of ?'.$mv('Rs')."? that Syncoid made, dropping 85.3 KiB written after it\n", $log,
	'a copy Take Over rolled back, to which snapshot, and of which, each name quoted and whole');
has($mv('Rc').' taken over, but ?'.$mv('Rd').'? did not move: ?'.$mv('Rd').'/'.$token('m n').'? below it could not be rolled back to its newest snapshot, '.$token('CanaryRdSnap')
	.': cannot rollback ?'.$mv('Rd').'/'.$token('m n').'?: dataset is busy. It is unmounted and Read Only where it was. Rolled back already: ?'.$mv('Rd').'?. The first scheduled copy of ?'.$mv('Rc')."? may send everything\n",
	$log, 'and one that could not be rolled back, its snapshot named alone hidden too, with those rolled back already');
$hm = function($name) use ($token) { return 'hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryHm '.$name); };
$box = ' on server '.$token('canaryhostbox');
has('Moved ?'.$hm('Old').'? to ?hostpool/'.$token('CanaryHostCu').'/'.$token('CanaryHm Src').'?'.$box.', a copy of ?tank/'.$token('CanaryHm Src')."? that Syncoid made\n", $log,
	'a copy Take Over moved on a ZFS host: each name whole, and the host a token');
has('Rolled back ?'.$hm('Rb').'? to ?'.$hm('Rb').'@'.$token('CanaryHmSnap').'?'.$box.', a copy of ?tank/'.$token('CanaryHm Src')."? that Syncoid made, dropping 85.3 KiB written after it\n", $log,
	'and one it rolled back there');
has('tank/'.$token('CanaryHm Src').' taken over, but ?'.$hm('Busy').'?'.$box.' did not move: cannot rename ?'.$hm('Busy').'?: permission denied. It is unmounted and Read Only where it was. '
	.'The first scheduled copy of ?tank/'.$token('CanaryHm Src')."? may send everything\n", $log, 'and one that did not move there, with why');
has('tank/'.$token('CanaryTk Ag').' taken over from Sanoid and Syncoid; moved ?'.$mv('Ag').'? to ?tank/'.$token('CanaryMv Under').'/'.$token('CanaryTk Ag').'?; rolled back '.$mv('Ah').' (4 KiB), '.$hm('Ai').$box." (12.5 MiB)\n", $log,
	'and what Take Over Again moved and rolled back, here and there, with how much each had changed');
$rp = 'hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryRp Copy');
has('Replication of tank/'.$ds.' to '.$rp.$box.' replaces the copy, which no longer matched; the old copy is now hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryRp Copy_replaced_20261216_2015')."\n", $log,
	'a copy renamed aside on a ZFS host: each name is a token, spaces and all, and its server too');
has('Replication of tank/'.$ds.' to '.$rp.$box.' failed, so the old copy is back at '.$rp."\n", $log, 'and one renamed back there');
$rp = 'hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryRp Busy');
has('Replication of tank/'.$ds.' to '.$rp.$box.' not started: '.$rp.$box.' could not be renamed to hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryRp Busy_replaced_20261216_2016')
	.', so it is not replaced: cannot rename ?'.$rp."?: permission denied\n", $log, 'and one the host would not rename');
$rp = 'hostpool/'.$token('CanaryHostDir').'/'.$token('CanaryRp Mnt');
has('Replication of tank/'.$ds.' to '.$rp.$box.' not started: '.$rp.'@'.$token('CanaryStray').' is not on this dataset, so '.$rp.$box.' can?t be updated without destroying it; '.$rp.$box
	." is mounted, so it is not replaced: unmount it first\n", $log, 'and one mounted there, its snapshot read as one though its name has a space');
// A folder copy's row: its folder's path alone in its field, a disk's name in clear and each name below it a token.
has("\n0a1b2c60\ttank/$ds (folder copies, mirror)\t/mnt/disk1/".$token('Canary Backup')."\tevery hour at :00\t0\t0\t(none since the server started)\n", $files['plugin/replication-schedules.txt'], 'a folder copy\'s row');
has("\n0a1b2c61\t(every dataset) (folder copies, mirror)\t/mnt/disk1/".$token('Canary Every')."\tevery hour at :00\t0\t0\t(none since the server started)\n", $files['plugin/replication-schedules.txt'], 'and Copy Every Dataset to a Folder\'s');
has("\n0a1b2c63\ttank/$ds (folder copies, versions on server ".$token('canaryhostbox').")\t/".$token('srv').'/'.$token('Canary Far')."\tevery hour at :00\t7d\t0\t(none since the server started)\n", $files['plugin/replication-schedules.txt'],
	'and one on a host, its name a token');
// Folder copies: each dataset a token and the plugin's words after it in clear, a folder on a disk its disk and tokens, rsync's quoted path ends at its quote.
$fd = 'Schedule '.zfsmDiagToken('0a1b2c60').': Folder copies of tank/'.$ds.' and below';
has($fd.': 2 of 3 dataset(s) copied. Left out: tank/'.$ds.'/'.$token('CanaryFdVol').' is a volume, which holds no files; tank/'.$ds.'/'.$token('CanaryFd Away')
	.' is mounted outside tank/'.$ds.', so its copy has no place; tank/'.$ds.'/'.$token('CanaryFd None').' has no mountpoint. tank/'.$ds.'/'.$token('CanaryFd Kid')
	." was not copied: its snapshot could not be read (is the dataset mounted?), so its copy was left as it was\n", $log, 'a folder copy\'s run');
has($fd.': 0 of 1 dataset(s) copied. Left out: tank/'.$ds.'/'.$token('CanaryFd Off').' is not mounted; tank/'.$ds.'/'.$token('CanaryFd Ro').' is Read Only. tank/'.$ds
	." was not copied all through: rsync error: error in file IO (code 11)\n", $log, 'and one rsync stopped, with two left out');
has($fd.': 1 of 1 dataset(s) copied. tank/'.$ds.' was copied, but not its own files at the place of tank/'.$ds.'/'.$token('CanaryFd Held').', tank/'.$ds.'/'.$token('CanaryFd Held2')
	."\n", $log, 'and files of the dataset where those below it have their folders');
has($fd.': 0 of 2 dataset(s) copied. Left out: tank/'.$ds.'/'.$token('CanaryFd Hv').' is a volume, which holds no files. Not copied while a Parity-Check runs, as each reads or writes an '
	.'array disk; the first run after it copies them: tank/'.$ds.', tank/'.$ds.'/'.$token('CanaryFd Hold')."\n", $log, 'and those a parity check held');
has($fd.': 1 of 2 dataset(s) copied. tank/'.$ds.'/'.$token('CanaryFd Next')." and the datasets after it were not copied: the array is stopping\n", $log, 'and one the array stopped');
has($fd.': 1 of 1 dataset(s) copied. tank/'.$ds.'/'.$token('CanaryFd Part').' was copied, but not every file: rsync: [sender] '.zfsmDiagToken('send_files').' failed to open ?/mnt/tank/'.$ds.'/'.$token('CanaryFd Part')
	.'/'.implode('/', array_map('zfsmDiagToken', array('.zfs', 'snapshot', 'zfsm-folder-0a1b2c60', 'Canary Secret')))."?: Permission denied (13)\n", $log, 'and rsync\'s why');
has($fd.' not made: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/disk1/'.$token('Canary Backup')."\n", $log, 'a folder that is not there');
$on = ' on server '.$token('canaryhostbox');
$dropped = 'The connection to '.$token('canaryhostbox').' dropped';
has($fd.$on.' not made: the folder is not there, or its login there may not open it: is the disk or pool it is on mounted? Folder: /'.$token('srv').'/'.$token('Canary Srv')."\n", $log, 'nor one on a host');
has('Schedule '.zfsmDiagToken('0a1b2c61').': Folder copies of every dataset'.$on.': 0 of 2 dataset(s) copied. tank/'.$ds.'/'.$token('CanaryFd Hm').' was not copied: the folder of its copy could not be made: Permission denied; '
	.'tank/'.$ds.'/'.$token('CanaryFd Hd').' was not copied all through: '.$dropped.". It can be tried again in 5 seconds\n", $log, 'what a host refused, and a connection lost');
has($fd.$on.': 0 of 1 dataset(s) copied. tank/'.$ds.' and below were not copied: its folder could not be read: '.$dropped."\n", $log, 'and a folder there not read');
// Copy Every Dataset to a Folder: names that clash each whole, the words between and after them in clear.
$fe = 'Schedule '.zfsmDiagToken('0a1b2c61').': Folder copies of every dataset';
$ev = $token('tank_CanaryEv');
has($fe.': 3 of 5 dataset(s) copied, 1 left out by Leave Out. Left out: tank/'.$token('CanaryEv Vol').' is a volume, which holds no files. tank/'.$token('CanaryEv_Ab c').' and '.$ev.'/'.$token('Ab c')
	." were not copied, as their copies would go into one folder: rename one, or leave one out\n", $log, 'a run of every dataset, two whose copies clash');
has($fe.': 1 of 2 dataset(s) copied. tank/'.$token('CanaryEv_Bc d').' was not copied, as the folder copy of '.$ev.'/'.$token('Bc d').' goes into the same folder: rename one, or leave tank/'
	.$token('CanaryEv_Bc d')." out\n", $log, 'and one that clashes with a dataset\'s own');
has($fe." not made: no pool has a dataset it copies\n", $log, 'and none to copy');
// Dated versions: the plugin's words, and a version's name as the time it is, stay in clear around each name.
$fv = 'Schedule '.zfsmDiagToken('0a1b2c62').': Folder copies of tank/';
$vt = $token('CanaryVr Top');
has($fv.$ds.' and below: 1 of 2 dataset(s) copied. tank/'.$ds." made no new version: one of 2026-01-02_0300 is there already\n", $log, 'a version a run did not make');
has($fv.$vt.' and below: 0 of 2 dataset(s) copied. tank/'.$vt." and below were not copied: the version a stopped run left could not be carried on\n", $log, 'one a stopped run left');
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Version 2026-01-02_0300 of tank/'.$vt." could not be named: the next run carries it on\n", $log, 'one not named');
$fh = $fv.$vt.' and below on server '.$token('canaryhostbox').': ';
has($fh.'0 of 2 dataset(s) copied. tank/'.$vt." and below were not copied: the version a stopped run left could not be carried on (Permission denied)\n", $log, 'one a stopped run left on a host');
has($fh.'2 of 2 dataset(s) copied. Version 2026-01-02_0300 of tank/'.$vt." could not be named: the next run carries it on (File exists)\n", $log, 'one not named there');
has($fh.'2 of 2 dataset(s) copied. Versions to keep removed none: the folder of tank/'.$vt.' could not be read: The connection to '.$token('canaryhostbox')." dropped\n", $log, 'a list there not read');
has($fh.'2 of 2 dataset(s) copied. Version 2026-01-01_0100 of tank/'.$vt." was not removed: Read-only file system\n", $log, 'and one there not removed');
$at = '/mnt/disk1/'.$token('Canary Backup').'/'.$token('tank_CanaryVr Top').'/';
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Versions to keep removed 2 version(s) of tank/'.$vt.'; 3 more at the next runs. Version 2026-01-01_0000 of tank/'.$vt.' was not removed: rm: cannot remove ?'
	.$at.$token('2026-01-01_0000').'/'.$token('CanaryVr Mnt')."?: Device or resource busy\n", $log, 'Versions to keep, and why rm left one, as coreutils 8 says it');
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Version 2026-01-01_0100 of tank/'.$vt.' was not removed: rm: skipping ?'.$at.$token('2026-01-01_0100').'/'.$token('CanaryVr Mnt').'?, since it?s on a different '
	.'device; Version 2026-01-01_0200 of tank/'.$vt.' was not removed: rm: skipping ?'.$at.$token('2026-01-01_0200').'/'.$token('CanaryVr Mnt')."?, since it?s on a different device\n", $log,
	'and two, as coreutils 9 says it');
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Version 2026-01-01_0300 of tank/'.$vt." was not removed: another filesystem is mounted at or inside it: unmount that first\n", $log, 'and one with a filesystem mounted in it');
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/'.$vt.'. Version 2026-01-02_0300 of tank/'.$vt." could not be named: the next run carries it on\n", $log,
	'a name before a full stop and a version\'s words');
has($fv.$vt.' and below: 2 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/'.$vt."\n", $log, 'and at the line\'s end');
has($fv.$vt." and below: 2 of 2 dataset(s) copied. Versions to keep removes 4 more at the next runs\n", $log, 'and with none removed');
has($fv.$vt.' and below: 1 of 2 dataset(s) copied. Versions to keep removed 1 version(s) of tank/'.$vt.'. Not copied while a Parity-Check runs, as each reads or writes an array disk; the first run '
	.'after it copies them: tank/'.$vt.'/'.$token('CanaryVr Held')."\n", $log, 'and before those a parity check held');
has('Schedule '.zfsmDiagToken('0a1b2c63').': Folder copies of tank/'.$vt.' and below: 0 of 2 dataset(s) copied. tank/'.$vt.' and below were not copied: its folder holds dated versions, which a '
	."mirror could remove: pick Dated versions, or another Folder\n", $log, 'a mirror the dated versions in its folder stopped');
has('Schedule '.zfsmDiagToken('0a1b2c63').': Folder copies of tank/'.$vt.' and below: 0 of 2 dataset(s) copied. tank/'.$vt.' and below were not copied: its folder could not be read, so '
	."it may hold dated versions a mirror could remove\n", $log, 'and one its folder could not be read');
has($fe.': 4 of 7 dataset(s) copied. Version 2026-01-02_0300 of tank/'.$vt." is not complete: the next run carries it on\n", $log, 'a version a stopped run left');
has('ZFS Dataset Rename: Copy Every Dataset to a Folder: its Leave Out ('.$token('CanaryLoEv').') matched only the old name, so it no longer leaves out tank/'.$token('CanaryLoEv Was')
	.'; copies into /mnt/disk1/'.$token('Canary Every').'/'.$token('tank_CanaryLoEv Now')." from its next run\n", $log, 'and a rename\'s note with Leave Out\'s');
$cd = 'tank/'.$token('CanaryEv_Cd e');
has('Copy Every Dataset to a Folder: its next run copies none of '.$cd.', as '.$cd.' and '.$ev.'/'.$token('Cd e')." would go into one folder: rename one, or leave one out\n", $log,
	'and a rename\'s note on a clash');
$ro = 'tank/'.$token('CanaryEv_Ro g');
has('Copy Every Dataset to a Folder: its next run copies none of '.$ro.', as '.$ro." is Read Only\n", $log, 'and on one the run leaves out');
$vh = 'tank/'.$token('CanaryEv_Vh h');
has('Copy Every Dataset to a Folder: its next run copies none of '.$vh.', as the folder of '.$vh." holds dated versions, which a mirror could remove\n", $log, 'and on one whose place holds dated versions');
$kids = 'tank/'.$token('CanaryFm Kids');
$ka = $kids.'/'.$token('CanaryKa a');
$kb = $kids.'/'.$token('CanaryKb b');
has('the folder copies of '.$kids.' and below: copies into /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Kids').' from its next run, but not '.$ka.' and below, as the folder of '.$ka
	.' holds dated versions, which a mirror could remove; '.$kb.' and below, as the folder of '.$kb.' could not be read, so it may hold dated versions a mirror could remove'."\n", $log, 'and those below it a Mirror can\'t copy');
$kid = 'tank/'.$token('CanaryFm Kid');
$kc = $kid.'/'.$token('CanaryKc c');
has('the folder copies of '.$kid.' and below: copies into /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Kid').' from its next run, but not '.$kc.' and below, as the folder of '.$kc
	.' holds dated versions, which a mirror could remove; the copy of the old name stays as it was until you remove it: /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Kin')."\n",
	$log, 'with an old copy that stays');
$old = "were kept for you to remove: /mnt/user/".$token('CanaryFm Share').'/';
has(' from its next run; the dated versions of the old name '.$old.$token('tank_CanaryFm Kio')."\n", $log, 'with dated versions of it that stay');
$far = function($name) use ($token) { return '/'.$token('srv').'/'.$token('Canary Srv').'/'.$token('tank_CanaryFm '.$name); };
$at = ' on server '.$token('canaryhostbox');
has(' and below: copies into '.$far('Far').$at.' from its next run; the dated versions of the old name'.$at.', if there are any, were kept for you to remove: '.$far('Fao')."\n", $log, 'and there');
has(' and below: copies into '.$far('Fay').$at.' from its next run; the copy of the old name'.$at.', if there is one, stays as it was until you remove it: '.$far('Faz')."\n", $log, 'with an old copy there');
has('ZFS Dataset Destroy: the folder copies of '.$kid.' and below: the dated versions of '.$kid.' '.$old.$token('tank_CanaryFm Kid').'; the dated versions of '.$kid.' were kept for you to remove: /mnt/disk1/'
	.$token('Canary Every').'/'.$token('tank_CanaryFm Kid')."\n", $log, 'and those of one destroyed, in two folders');
has('dataset(s) copied. Dated versions kept for you to remove in or below the folder(s) of '.$kid.'/'.$token('CanaryKa a').'; '.$kid.'/'.$token('CanaryKb b').'; '.$kc."; and 2 more\n", $log, 'and as a run says it');
has('for you to remove in or below the folder(s) of '.$kid.'/'.$token('CanaryKa a').'; Kept what is mounted in or below the folder(s) of '.$kid.'/'.$token('CanaryKb b').'; '.$kc.'. '.$kid." was copied, but not every file: ", $log,
	'and what it kept as it is mounted');
$vu = 'tank/'.$token('CanaryEv_Vu i');
has('Copy Every Dataset to a Folder: its next run copies none of '.$vu.', as the folder of '.$vu." could not be read, so it may hold dated versions a mirror could remove\n", $log, 'or can\'t be read');
$de = 'tank/'.$token('CanaryEv_De f');
has('Copy Every Dataset to a Folder: its next run copies none of '.$de.', as '.$de.' and the folder copy of '.$ev.'/'.$token('De f').' would go into one folder: rename one, or leave '.$de
	.' out; the copy of the old name stays as it was until you remove it: /mnt/disk1/'.$token('Canary Every').'/'.$token('tank_CanaryEv Old')."\n", $log, 'and on one with a dataset\'s own');
has($fd.': 1 of 1 dataset(s) copied. tank/'.$ds.' was copied, but its snapshot could not be destroyed: cannot destroy snapshot tank/'.$ds.'@'.zfsmDiagToken('zfsm-folder-0a1b2c60')
	.": dataset is busy\n", $log, 'a snapshot that stays, and zfs\'s reason');
$fs = 'tank/'.$token('CanaryFs The first scheduled copy of 123456789');
has($fs.' taken over, but ?tank/'.$token('CanaryFs Cp').'? did not move: cannot rename ?tank/'.$token('CanaryFs Cp').'?: dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of ?'.$fs
	."? may send everything\n", $log, 'an old source name holding the full-send sentence is whole each time');
$ft = 'tank/'.$token('CanaryFt. The first scheduled copy of 123456789');
has($ft.' taken over, but ?tank/'.$token('CanaryFt Cp').'? did not move: cannot rename ?tank/'.$token('CanaryFt Cp').'?: dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of ?'.$ft
	."? may send everything\n", $log, 'and one with a full stop before that sentence');
has($own.'of tank/'.$token('CanaryOwnOff')." not taken: its pool is not imported\n", $log, 'of one whose pool is not imported');
has($own.'of tank/'.$token('CanaryOldRo').' not taken: tank/'.$token('CanaryOldRo').' is read-only, as a copy received here is: a snapshot in it stops the next replication into it; remove its schedule in Settings'."\n",
	$log, 'and one in the old words');
has('Schedule '.zfsmDiagToken('0a1b2c41').': Replication of tank/'.$token('CanaryRepRo').' to tank/'.$token('CanaryRepTo').' not started: tank/'.$token('CanaryRepRo')
	." is Read Only. Scheduled snapshots and copies skip it. Remove its schedule in Settings\n", $log, 'a repeat that leaves its dataset out');
has('Schedule '.zfsmDiagToken('0a1b2c42').': Replication of tank/'.$token('CanaryRepUn').' to tank/'.$token('CanaryRepTo').' not started: tank/'.$token('CanaryRepUn')
	.' could not be read: cannot open ?tank/'.$token('CanaryRepUn')."?: Input/output error\n", $log, 'one whose dataset could not be read');
has('Schedule '.zfsmDiagToken('0a1b2c43').': Replication of tank/'.$token('CanaryRepNm').' to tank/'.$token('CanaryRepTo').' not started: the snapshots of tank/'
	.$token('CanaryRepNm')." could not be read, so it may be left to Sanoid or Syncoid\n", $log, 'and one whose snapshot names could not be read');
foreach (array('The origin of tank/'.$token('CanaryRep Sw'), 'The encryption of tank/'.$token('CanaryRepTo'), 'The encryption root of tank/'.$token('CanaryRep Sw')) as $what)
	has('Replication of tank/'.$token('CanaryRep Sw').' to tank/'.$token('CanaryRepTo').' not started: '.$what.' could not be read: ', $log, 'what a clone\'s first copy could not read');
has('Schedule '.zfsmDiagToken('0a1b2c41').': Replication of tank/'.$token('CanaryRep Sw').' to tank/'.$token('CanaryRepTo').' not started: tank/'.$token('CanaryRep Sw')
	." is part of a switch to an older snapshot, so its ZFS copies wait until it is switched back or made permanent\n", $log, 'a repeat a switch holds');
has('Schedule '.zfsmDiagToken('0a1b2c41').': Replication of tank/'.$token('CanaryRep Sw').' to tank/'.$token('CanaryRepTo').' not started: whether tank/'.$token('CanaryRep Sw')
	." is part of a switch to an older snapshot could not be read: cannot get property: Input/output error\n", $log, 'and one whose mark could not be read');
$under = 'tank/'.$token('CanaryUnder');
// Below Copy Under a copy's path names its pool again, as a dataset there: a token too.
$cp = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryCpSrc');
$hold = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryHold');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 8 dataset(s) copied. Not copied yet, because the copy of the dataset above each is missing (tank/".$token('CanaryWaitA').', tank/'.$token('CanaryWait B').', tank/'.$token('CanaryWaitC').', and 2 more). '
	."The dataset to hold the copies below $hold could not be made: cannot create ?$hold?: out of space\n", $log, 'a run of copies under a dataset: each name a token, the plugin\'s words in clear');
has("Schedule ".zfsmDiagToken('0a1b2c3f').": Scheduled snapshots of 3 of 5 dataset(s) taken, 2 left out by Leave Out. Could not take tank/".$token('CanaryLeaveSnap')."@$snap (cannot create snapshot ?tank/".$token('CanaryLeaveSnap')."@$snap?: out of space)\n",
	$log, 'Leave Out\'s count in a snapshot run\'s line');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 0 of 2 dataset(s) copied. Not copied yet, because the copy of the dataset above each is missing (tank/".$token('CanarySan Top').'/'.$token('kid')
	.', tank/'.$token('CanarySanB').'/'.$token('kid').'); waiting for Take Over: tank/'.$token('CanarySan Top').', tank/'.$token('CanarySanB')."\n", $log, 'a copies run names the datasets whose Take Over others wait for: each a token');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 8 dataset(s) copied, 2 left out by Leave Out. Not copied yet, because the copy of the dataset above each is missing (tank/".$token('CanaryLeaveWait').")\n",
	$log, 'and in a run of copies\' line');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 8 dataset(s) copied. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/".$token('CanaryWaitA').', tank/'.$token('CanaryWait B').")\n", $log, 'copies under it a check held');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 1 dataset(s) copied. Left out, as each copy already holds the newest snapshot of its dataset (tank/".$token('CanaryWaitA').', tank/'.$token('CanaryWait B')
	.'). Not sent while a parity operation runs; the first run after the check sends the changes (tank/'.$token('CanaryWaitC').")\n", $log, 'copies under it with nothing newer to send');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 8 of 8 dataset(s) copied".ZFSM_TEST_COMMANDS_SAID."\n", $log, 'which of the commands around them failed');
has('Schedule '.zfsmDiagToken('0a1b2c40').': Scheduled copies of tank/'.$token('CanaryCmd Own').' and below: still running'.ZFSM_TEST_COMMANDS_SAID."\n", $log, 'and before the copies are sent');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 0 of 8 dataset(s) copied".ZFSM_TEST_COMMANDS_SAID.'. Snapshot taken, not sent while a parity operation runs; the first run after the check sends the changes (tank/'.$token('CanaryCmdA').', tank/'.$token('CanaryCmd B').")\n", $log, 'and the datasets named after that');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 1 dataset(s) copied. Not copied while part of a switch to an older snapshot, until each is switched back or made permanent (tank/".$token('CanarySw A')
	.', tank/'.$token('CanarySwB').'); waiting for Take Over: tank/'.$token('CanaryOver A').', tank/'.$token('CanaryOverB')."\n", $log, 'copies under it a switch holds, and the datasets whose Take Over they wait for');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 1 dataset(s) copied. Not every dataset could be read: whether each of (tank/".$token('CanarySwU A')
	.', tank/'.$token('CanarySwUB').") is part of a switch to an older snapshot: cannot iterate filesystems: Input/output error\n", $log, 'and those whose marks could not be read');
has('ZFS Dataset Rename: Snapshot Every Dataset: its Leave Out ('.$token('CanaryLoName').') matched only the old name, so it no longer leaves out tank/'.$token('CanaryLoOut')."\n",
	$log, 'a rename\'s Leave Out note: its entry and the dataset are tokens, its words stay');
has('ZFS Dataset Rename: Replicate Every Dataset: its Leave Out ('.$token('CanaryLo').'*) matches the new name, so it now leaves out tank/'.$token('CanaryLo In')."\n",
	$log, 'and a prefix keeps its *');
has('ZFS Dataset Rename: the folder copies of tank/'.$token('CanaryFm New').' and below: copies into /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm New')
	.' from its next run; the copy of the old name stays as it was until you remove it: /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Old')."\n", $log, 'and a rename\'s word on a folder copy');
has('ZFS Dataset Rename: the folder copies of tank/'.$token('CanaryFm Short').' and below: copies into /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Short')
	." from its next run\n", $log, 'with no old copy');
has('ZFS Dataset Rename: the folder copies of tank/'.$token('CanaryFm Two').' and below: copies into /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Two')
	.' from its next run; the copy of the old name stays as it was until you remove it: /mnt/user/'.$token('CanaryFm Share').'/'.$token('tank_CanaryFm Was')
	.'; its folder is not there now, so it copies nothing until you set its folder again: /mnt/user/'.$token('CanaryFm Gone Dir')."\n", $log, 'and two of one dataset');
has('ZFS Dataset Rename: the folder copies of tank/'.$token('CanaryFm Gone').' and below: its folder is not there now, so it copies nothing until you set its folder again: /mnt/user/'
	.$token('CanaryFm Share').'/'.$token('CanaryFm Dir')."\n", $log, 'or that its folder is gone');
$rp_seen = function($id, $named) use ($token, $snap) {
	$to = 'tank/'.$token('CanaryRpTo');
	// The log's quote ends the run, so "can" stays in the token before it: a name can end in that word.
	return 'Schedule '.zfsmDiagToken($id).': Replication of tank/'.$token('CanaryRpSrc')." to $to not started: $to@$snap is not on this dataset, so tank/".$token('CanaryRpTo can').'?t be updated without destroying it; '
		.'it has the name a schedule gives '.$named.", so it is not replaced: give this copy another name\n";
};
foreach (array(array('0a1b2c44', 'the copy of tank/'.$token('CanaryRp Ro').', once tank/'.$token('CanaryRp Ro').' is no longer Read Only'),
	array('0a1b2c45', 'the copy of tank/'.$token('CanaryRp Leg').', once tank/'.$token('CanaryRp Leg').' is no longer mounted legacy'),
	array('0a1b2c52', 'the copy of tank/'.$token('CanaryRp Pv').', once tank/'.$token('CanaryRp Pv').' is no longer a snapshot preview'),
	array('0a1b2c53', 'the copy of tank/'.$token('CanaryRp Sw').', once tank/'.$token('CanaryRp Sw').' is no longer set aside by a switch'),
	array('0a1b2c46', 'the copy of tank/'.$token('CanaryRp San').', once tank/'.$token('CanaryRp San').' no longer has Sanoid or Syncoid snapshots'),
	array('0a1b2c47', 'the copy of tank/'.$token('CanaryRpLo').', once Leave Out ('.$token('CanaryLoName').') no longer leaves it out'),
	array('0a1b2c48', 'the dataset that holds the copies of the datasets in tank'),
	array('0a1b2c49', 'the copy of tank/'.$token('CanaryRp Both').', once tank/'.$token('CanaryRp Both').' is no longer Read Only and no longer has Sanoid or Syncoid snapshots'),
	array('0a1b2c4a', 'the copy of tank/'.$token('CanaryRp LoRo').', once Leave Out ('.$token('CanaryLoName').') no longer leaves it out and tank/'.$token('CanaryRp LoRo').' is no longer Read Only'),
	array('0a1b2c4b', 'the copy of tank/'.$token('CanaryRp Un').', which a run may not make now (tank/'.$token('CanaryRp Un').' could not be read: cannot open ?tank/'.$token('CanaryRp Un').'?: Input/output error)'),
	array('0a1b2c4c', 'the copy of tank/'.$token('CanaryRpLoUn').', once Leave Out ('.$token('CanaryLoName').') no longer leaves it out (tank/'.$token('CanaryRpLoUn').' could not be read: cannot open ?tank/'.$token('CanaryRpLoUn').'?: Input/output error)'),
	array('0a1b2c4d', 'the copy of tank/'.$token('CanaryRp Nm').', which a run may not make now (the snapshots of tank/'.$token('CanaryRp Nm').' could not be read, so it may be left to Sanoid or Syncoid)'),
	array('0a1b2c4e', 'the copy of tank/'.$token('CanaryRp RoNm').', once tank/'.$token('CanaryRp RoNm').' is no longer Read Only (the snapshots of tank/'.$token('CanaryRp RoNm').' could not be read, so it may be left to Sanoid or Syncoid)'),
	array('0a1b2c4f', 'the copy of tank/'.$token('CanaryRp Tko').', once tank/'.$token('CanaryRp Tko').' no longer has Sanoid or Syncoid snapshots (or is taken over)'),
	array('0a1b2c50', 'the copy of tank/'.$token('CanaryRp Ag').', once tank/'.$token('CanaryRp Ag').' is taken over again'),
	array('0a1b2c51', 'the copy of tank/'.$token('CanaryRp Ur').', once tank/'.$token('CanaryRp Ur').' can be read again')) as list($id, $named)) {
	has($rp_seen($id, $named), $log, 'Replace\'s refusal names a copy made later: each name a token, the words after it in clear ('.$id.')');
}
has('Schedule '.zfsmDiagToken('0a1b2c3f').': Scheduled snapshots of 0 of 0 dataset(s) taken. Left out, as each has a snapshot of the name this run gives, from before the clock went back (tank, tank/'.$token('CanaryAgainA').', tank/'.$token('CanaryAgain B').", and 2 more)\n",
	$log, 'a run cron started again where the clock went back: each name a token, the pool in clear');
has('Schedule '.zfsmDiagToken('0a1b2c3e').': Scheduled snapshots of tank/'.$token('CanaryIdle Ds')." not taken: no dataset it covers changed since its last ones\n", $log, 'a run that left out all: its dataset a token, the words after it in clear');
has("taken. Left out, as no dataset it covers there changed since its last ones (tank)\n", $log, 'the pools a run left out, in clear');
$idle = 'tank/'.$token('CanaryIdle Ds');
foreach (array('0a1b2c41' => 'Replication of '.$idle.' to tank/'.$token('CanaryIdle To').' not started: the dataset did not change since its last copy',
	'0a1b2c40' => 'Scheduled copies of '.$idle.' not made: no dataset it covers changed since its last ones',
	'0a1b2c60' => 'Folder copies of '.$idle.' and below not made: no dataset it covers changed since its last ones') as $id => $said) has('Schedule '.zfsmDiagToken($id).': '.$said."\n", $log, 'copies that left out all: '.$said);
has('Replication of tank/'.$token('CanaryCpSrc')." to $cp not started: $cp only holds the copies of datasets below this one, made while it was not copied; its own copy cannot go there without destroying them\n", $log, 'and one in a copy\'s place');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 8 dataset(s) copied. tank/".$token('CanaryLost')." is gone, so it was not copied\n", $log, 'a dataset gone before its copy');
has('Schedule '.zfsmDiagToken('0a1b2c40').": Scheduled copies under $under: 1 of 8 dataset(s) copied. whether tank/".$token('CanaryLostUn')." is still there could not be read, so it was not copied\n", $log, 'or not read');
$enc = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryEnc');
has('Replication of tank/'.$token('CanaryEnc')." to $enc not started: $enc is an empty dataset that holds the copies below it. It is encrypted, so zfs cannot receive this copy over it\n", $log, 'an encrypted holder');
$mnt = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryMnt');
has('Replication of tank/'.$token('CanaryMnt')." to $mnt not started: $mnt is an empty dataset that holds the copies below it, and $mnt/".$token('CanaryMntKid')." below it is mounted, which receiving this copy over it would unmount: unmount it first\n", $log, 'a holder with a copy below it mounted');
has('Replication of tank/'.$token('CanaryStuck').' to tank/'.$token('CanaryStuckTo').' not started: tank/'.$token('CanaryStuckTo')." holds a stopped replication that can?t carry on: the names are too long for the bookmark that keeps the next replication incremental\n", $log, 'a stopped run that can\'t carry on');
has('Replication of tank/'.$token('CanaryStuck').' to tank/'.$token('CanaryStuckOn').' not started: tank/'.$token('CanaryStuckOn')." holds a part-received replication that can?t be resumed (cannot open ?tank/".$token('CanaryStuck').'@'.$token('CanaryGoneSnap')."?: dataset does not exist); zfs receive -A on that dataset discards it\n", $log, 'one that can\'t be resumed');
has('Replication of tank/'.$token('CanaryStuck').' to tank/'.$token('CanaryStuckBy').' not started: tank/'.$token('CanaryStuckBy').' holds a part-received replication of tank/'.$token('CanaryOther').'@'.$token('CanaryOtherSnap').", not of this dataset\n", $log, 'one of another dataset');
has('ZFS Dataset Rename: tank/'.$token('CanaryLk Two').' failed: Nothing was renamed: the datasets at and below tank/'.$token('CanaryLk One').' could not be read: cannot open ?tank/'.$token('CanaryLk One')."?: Input/output error\n", $log, 'a rename whose datasets could not be read for their locks');
has('ZFS Dataset Rename: Schedules of tank/'.$token('CanaryMvFrom').' failed: not moved to tank/'.$token('CanaryMvTo').' (Another change to the schedules is being saved; try again): Remove them in Settings and set them again under Actions, Schedules or Replicate'."\n",
	$log, 'a rename whose schedules were not moved');
$mv = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryMvCopy');
has("ZFS Dataset Rename: Copy $mv failed: not renamed with it: cannot rename ?$mv?: dataset is busy. It stays under its old name, so the next copy of the renamed dataset is a full one\n", $log, 'and a copy left behind');
$rep = $under.'/'.zfsmDiagToken('tank').'/'.$token('CanaryMvRep');
has("ZFS Dataset Rename: Copy $rep failed: the repeats set in Replicate that send into it still send to $rep (Another change to the schedules is being saved; try again): set them again under Actions, Replicate\n",
	$log, 'and repeats that could not follow it');
// Keep Replicas on a copy received here, which the next receive tries again.
$in = 'tank/'.$ds.'/'.zfsmDiagToken('canarysender').'/';
has('Removed '.$in.$token('CanaryIn').'@'.zfsmDiagToken('CanaryRecvOld')." (not among the newest 2 Keep Replicas keeps)\n", $log, 'a removal here keeps its why');
same(array(1, 1), array(preg_match('~ into '.$in.$token('CanaryIn').' received: Keep Replicas could not remove '.$in.$token('CanaryIn').'@'.zfsmDiagToken('CanaryRecvStayed').' \(cannot destroy ~', $log),
	preg_match('~ into '.$in.$token('CanaryRecvUnread').' received: Keep Replicas could not read the snapshots of '.$in.$token('CanaryRecvUnread').'\n~', $log)), 'and what stayed or could not be read');
has(' into '.$in.$token('CanaryStopIn')." stopped: the array here is stopping. The next run of the sender carries on.\n", $log, 'and one an array stop ended, its words kept');
same(array(1, 1), array(preg_match('/Replication request from ip-[0-9a-f]{8} refused: /', $log), preg_match('~Replication from ip-[0-9a-f]{8} into tank/'.$ds.'/'.zfsmDiagToken('canarysender').'/'.$token('CanaryIn').' received\n~', $log)), 'an address is a token: '.$log);
// No rule marks these names: they are tokens because they are no words of the plugin's.
has('Using it now: container '.$token('canarycontainer').' has it mounted; process '.$token('canary_backup').'.sh (pid 9) may be using it through /mnt/user. Stop what uses it, then try again'."\n", $log, 'a container and a process in the busy text are tokens');
has('such as backup/'.$token('CanaryLeaf')."\n", $log, 'the name in a refusal\'s example is a token');
has('Nothing was scheduled: the copy to tank/'.$token('Canary Sched Two').' (every day at 03:07) starts then too; pick another time'."\n", $log, 'a copy that starts in the same minute is one token, and the words after it stay');
has('ZFS Replication: tank/'.$ds.' failed: Nothing was scheduled: Snapshots Pattern would give the run at Wed 2 Dec 23:00 of the snapshot schedule of tank/'.$token('CanaryClash Own')
	.' the same snapshot name as this run; add the time to it in Settings'."\n", $log, 'a refusal for a snapshot name keeps its words after a snapshot schedule\'s dataset');
has('ZFS Replication: tank/'.$ds.' failed: Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copy to '.$token('Canary Clash Copy').' on server '.zfsmDiagToken('canary.clash')
	.' the same snapshot name as this run. Try again in 10 seconds'."\n", $log, 'and after a copy and its server, each a token');
has('ZFS Snapshot Create: tank/'.$ds.' failed: Snapshots Pattern could give the run at Wed 2 Dec 23:00 of the copies of tank/'.$token('CanaryClash Under')
	.' and below the same snapshot name as this snapshot. Try again in a minute, or add the seconds (s) to Snapshots Pattern'."\n", $log, 'and after a dataset with a space, and below');
has(".sh (pid 9) is using /mnt/tank/".$token('CanaryUl One').'/'.$token('CanaryUl Kid')."\n", $log, 'a path that ends the busy text');
has('Using it now: container '.$token('chrome')." has it mounted. Stop what uses it, then try again\n", $log, 'a word of a browser\'s report is a name in the log: only that report takes those words');
$mb = 'tank/'.$token('CanaryMb One');
foreach (array('Destroyed before it failed: tank/'.$token('CanaryMb Gone').', tank/'.$token('CanaryMb Two').', tank/'.$token('CanaryMb Two').'@'.$token('CanaryMbSnap').', and 3 more',
	"Whether anything was destroyed could not be read: cannot open ?$mb?: Input/output error", 'Unmounted, and not mounted again, as their mountpoint is legacy: tank/'.$token('CanaryMb Gone').', tank/'.$token('CanaryMb Two'),
	$mb.' failed: Nothing was destroyed: what is mounted could not be read: zfs list failed (exit 1)', $mb.' failed: Nothing was destroyed: it is in use. Using it now: container '.$token('canarycontainer').' has it mounted. Stop what uses it, then try again',
	$mb." failed: Nothing was destroyed: cannot unmount ?/mnt/$mb?: pool or dataset is busy. Using it now: process ".$token('canary_backup').".sh (pid 9) is using /mnt/$mb. Stop what uses it, then try again", $mb.": not destroyed, but not mounted: cannot mount ?/mnt/$mb?: directory is not empty",
	'tank/'.$token('CanaryMb Two').': cannot mount ?/mnt/tank/'.$token('CanaryMb Two').'?: directory is not empty',
	$mb.'/'.$token('CanaryMb Kid').": not mounted, as ?$mb? could not be mounted", $mb.': not destroyed, but whether it is still mounted could not be read: zfs list failed (exit 1)') as $said) has("ZFS Dataset Destroy: $said\n", $log, 'a failed destroy\'s notes keep their words');
has("ZFS Dataset Destroy: $mb failed: Nothing was destroyed: it is in use. Using it now: process ".$token('canary_backup').".sh (pid 9) is using /dev/".$token('zd16').". Stop what uses it, then try again\n", $log, 'a volume\'s device ends before the full stop');
has('Using it now: container '.$token('canarycontainer').' is using /'.$token('up').'/'.$token('CanaryMb One').'/'.$token('CanaryMb Kid').". Stop what uses it, then try again\n", $log, 'a path as a container has it is a folder\'s, names and all');
foreach (array('; container '.$token('canarycontainer').' has it mounted', '') as $more) has('Using it now: /dev/'.$token('zd16p1').' is mounted at /mnt/disks/'.$token('CanaryMb Two')."$more. Stop what uses it, then try again\n", $log, 'a volume\'s file system');
has('Using it now: /dev/'.$token('zd16p1').' is open as /dev/mapper/'.$token('canarymapped').". Stop what uses it, then try again\n", $log, 'or a device made on it');
has('Using it now: this server has a disk image mounted from /mnt/tank/'.$token('CanaryMb One')."/", $log, 'or a disk image in it');
has('Using it now: /dev/'.$token('zd16').' is open for iSCSI as '.$token('canarytarget').". Stop what uses it, then try again\n", $log, 'or the iSCSI target, its name for it a token');
foreach (array('CanaryMb One' => '', 'CanaryMb Two' => '; container '.$token('canarycontainer').' has it mounted') as $name => $more) has('Using it now: this server has a disk image open for iSCSI from /mnt/tank/'.$token($name).'/'.$token('CanaryMb Kid.img')."$more. Stop what uses it, then try again\n", $log, 'which can have an image open');
foreach (array('stopped looking after 30 seconds, there may be more', 'zfs could not list its mountpoints, so open files were not checked') as $why) has("$mb failed: Nothing was destroyed: whether something holds it could not be read ($why)\n", $log, 'who uses it could not be read');
has("ZFS Discard Preview: $mb: not discarded, but not mounted: cannot mount ?/mnt/$mb?: directory is not empty\n", $log, 'and a failed discard\'s');
has("ZFS Dataset Lock: $mb/".$token('CanaryMb Kid').": not mounted while ?$mb? is locked\n", $log, 'one below a locked one too');
has("ZFS Dataset Lock: $mb: not locked, but whether it is still mounted could not be read: zfs list failed (exit 1)\n", $log, 'and a failed lock\'s');
has('The copy goes inside '.$token('bakup').'/'.$token('CanaryTyped').', which doesn?t exist'."\n", $log, 'a dataset the user typed, of a pool there is not, is tokens');
has('Replication of tank/'.$token('CanarySrc').' to '.$token('canarytyped').'/'.$token('CanaryDest').' not started: The copy goes inside '.$token('canarytyped').'/'.$token('CanaryDest').', which doesn?t exist'."\n", $log,
	'a scheduled run\'s mistyped destination is tokens, and still ends the name before it: a line that did not start proves no pool');
has('ZFS Dataset Creation: tank/'.$token('Canary').'?s '.$token('CanaryFiles').' ('.$token('CanarySmith').' 2024) failed: Invalid dataset name'."\n", $log, 'a name that was refused is tokens past the character that ended it for the rules');
has("ZFS Master NG backend exception: (a private key, left out)\n", $log, 'a private key is left out');
has('request: "POST /plugins/zfs.master/backend/ZFSMAdmin.php?(left out) HTTP/1.1", host: (left out), referrer: (left out)', $files['plugin/php-errors.txt'], 'a request\'s query and the site\'s name are left out');
has('scandir(/mnt/tank/'.$ds.'/'.$token("Canary\tprivate): Failed to open directory").' in /usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php on line 9'."\n", $files['plugin/php-errors.txt'], 'in running text a tab is part of a folder\'s name: only the line\'s end ends its path');
has('scandir(/mnt/tank/'.$ds.'/'.$token('Canary\'s Stuff): Failed to open directory').' in /usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php on line 9'."\n", $files['plugin/php-errors.txt'], 'a folder in a PHP error is replaced, and where PHP raised it stays');
has("9004242\t30\tzfs send -R tank/$ds@".$token('Canary Daily failed copy')."\n", $files['zfs/processes.txt'], 'a running command\'s dataset and snapshot are tokens, a known snapshot whole');
same(array(), preg_grep('~'.explode('-', $resume)[3].'~', explode("\n", $files['zfs/processes.txt'])), 'no resume token is in the process list');
has("9004245\t3\tzfs send -P -v -t (a resume token, left out)\n9004246\t3\tzfs send -".$token('vt')." (a resume token, left out)\n9004247\t3\tzfs send -t(a resume token, left out)\n"
	."9004248\t3\tzfs send -".$token('Pvt')."(a resume token, left out)\n", $files['zfs/processes.txt'], 'and its resume token is left out, after -t in every form');
has("zfs/timings.txt\tok\t", $files['collectors.txt'], 'the files\' own names stay');
has("names.txt       each token in these files", $files['README.txt'], 'README.txt says what names.txt is');
// Unraid's own zip: as Unraid made it, and moved, so it is not left on the flash drive as well.
same("Unraid made this, and its syslog names tank/CanaryDs One\n", @file_get_contents($out.'/unraid/canarytower-diagnostics-20260102-1000.zip'), 'Unraid\'s zip is in the zip byte for byte');
same(array(basename($zip)), array_values(array_diff(scandir($root.'/boot/logs'), array('.', '..'))), 'and no longer in /boot/logs, where only the plugin\'s zip is');
has('Unraid\'s own diagnostics are the zip in this folder, 57 bytes, as Unraid made them.', $files['unraid/diagnostics.txt'], 'its file says so');

// A pool named as one of the folders: the files' own names are not taken for its datasets, and its datasets still are.
zfsmDiagStart();
array_map('zfsmDiagKnowPool', array('zfs', 'tank'));
same("zfs/timings.txt\tok\nzfs/".zfsmDiagToken('secret')."\n", zfsmDiagAnonText("zfs/timings.txt\tok\nzfs/secret\n"), 'a pool named zfs');
mkdir($work.'/readme');
zfsmDiagWrite($work.'/readme', 'README.txt', zfsmDiagReadme());
same(array(true, zfsmDiagReadme()), array(zfsmDiagAnonymizeDir($work.'/readme'), file_get_contents($work.'/readme/README.txt')), 'README.txt, which holds no name, is written again after the rewrite: its "zfs/" is not that pool');
// What is no address, host or path stays as it is.
$plain = "feature@async_destroy\tenabled\nscan: scrub repaired 0B in 00:01:02 on 2026.11.11.3; ZFSMOperations::run v1.2.3.4 300.1.2.3\n/usr/local/emhttp/plugins/zfs.master/scripts/alerts.php\nhttps://raw.githubusercontent.com/chodeus/ZFS-Master-NG/beta/zfs.master.plg\n";
same($plain, zfsmDiagAnonText($plain), 'a pool feature, a time, a version, a class, a system path and a link are left alone');
$cron = "7 * * * * /usr/local/emhttp/plugins/zfs.master/scripts/alerts.php check &> /dev/null\n";
same($cron, zfsmDiagAnonRunning($cron), 'and a command line in running text keeps its system paths: in a field, a system path takes the whole field');
same('/dev/zvol/zfs/'.zfsmDiagToken('vm')."\n/dev/null", zfsmDiagAnonText("/dev/zvol/zfs/vm\n/dev/null"), 'a volume\'s device names its dataset; /dev/null does not');
// Under a system folder the system's and the plugin's own paths stay; any other name is a token, a word or a number too, as a dataset can be mounted there.
same(array('/usr/local/'.zfsmDiagToken('ClientA')."\t/usr/bin/php\t/usr/local/emhttp/plugins/zfs.master/scripts/alerts.php\t/etc/".zfsmDiagToken('ClientB').'/'.zfsmDiagToken('root').'@'.zfsmDiagToken('10.0.0.5')."\t/dev/".zfsmDiagToken('ClientC')."\t/usr/local/".zfsmDiagToken('SHA256:ClientE'),
		'tank/'.zfsmDiagToken('a')."\tmountpoint\t/usr/local/".zfsmDiagToken('client')."\tlocal\ntank/".zfsmDiagToken('b')."\tmountpoint\t/usr/local/".zfsmDiagToken('12345')."\tlocal\n/usr/bin/".zfsmDiagToken('client')."\t/proc/self/mountinfo\t/usr/local/emhttp/plugins/zfs.master/".zfsmDiagToken('client'),
		'{"m":"/usr/local/'.zfsmDiagToken('Client A').'","n":"/usr/local/'.zfsmDiagToken('12345').'"}', '/usr/local/'.zfsmDiagToken('ClientA').' failed, /usr/local/'.zfsmDiagToken('client').' too, zpool import -d /dev/disk/by-id/'.zfsmDiagToken('ata-ClientF').' tank',
		'include(/usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php): failed', '/plugins/zfs.master/backend/ZFSMAdmin.php?(left out)'),
	array(zfsmDiagAnonText("/usr/local/ClientA\t/usr/bin/php\t/usr/local/emhttp/plugins/zfs.master/scripts/alerts.php\t/etc/ClientB/root@10.0.0.5\t/dev/ClientC\t/usr/local/SHA256:ClientE"),
		zfsmDiagAnonText("tank/a\tmountpoint\t/usr/local/client\tlocal\ntank/b\tmountpoint\t/usr/local/12345\tlocal\n/usr/bin/client\t/proc/self/mountinfo\t/usr/local/emhttp/plugins/zfs.master/client"),
		zfsmDiagAnonJson('{"m":"/usr/local/Client A","n":"/usr/local/12345"}'), zfsmDiagAnonRunning('/usr/local/ClientA failed, /usr/local/client too, zpool import -d /dev/disk/by-id/ata-ClientF tank'),
		zfsmDiagAnonRunning('include(/usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php): failed'), zfsmDiagAnonText('/plugins/zfs.master/backend/ZFSMAdmin.php?csrf_token=ClientD')),
	'a folder under a system folder is a token, a word or a number too, in a row, a JSON value and running text; the system\'s and the plugin\'s own paths stay, a page\'s query is left out');
// A name can hold a carriage return: in a row it is no line's end, so the name after it is in the token too.
same(array('tank/'.zfsmDiagToken('a')."\tmountpoint\t/mnt/tank/".zfsmDiagToken("Client\rSecret")."\tlocal\n", 'tank/'.zfsmDiagToken('a')."\t/mnt/tank/".zfsmDiagToken("Client\rSecret")."\tlz4", 1),
	array(zfsmDiagAnonText(zfsmDiagFreeRows("tank/a\tmountpoint\t/mnt/tank/Client\rSecret\tlocal\n", "tank/a\tmountpoint\n")), zfsmDiagAnonText("tank/a\t/mnt/tank/Client\rSecret\tlz4"),
		count(zfsmDiagAllRows(array('tank' => array('code' => 0, 'output' => "tank/a\t/mnt/tank/Client\rSecret\tlz4\n"))))),
	'a carriage return in a property\'s value or a dataset\'s mountpoint is part of its name, and its row is one row');
// Skip When Nothing Changed's read, as the debug log has it: the snapshot's name after written@ is a token too, as its prefix is typed.
same(1, preg_match('~^ok in 0\.012 s: zfs get -H -p -o value [^ ]*written[^ ]* tank/[^ ]+$|^ok in 0\.012 s: zfs get -H -p -o value \S+ tank/\S+$~', $seen = zfsmDiagAnonRunning('ok in 0.012 s: zfs get -H -p -o value written@CanaryPre-2027 tank/CanaryWr')), $seen);
same(false, strpos($seen, 'Canary'), 'no name in '.$seen);
// Every system path the plugin's own code names stays whole: zfsmDiagSystemKnown has them all.
$named = array();
foreach (zfsmDiagFilesUnder(__DIR__.'/../zfs.master') as $file) {
	if (preg_match('~^(?!assets/).*\.(?:php|page|js)$~D', $file) !== 1) continue;
	preg_match_all('~[\'"](/(?:'.ZFSM_DIAG_SYSTEM.')/[A-Za-z0-9_./+-]*)~', file_get_contents(__DIR__.'/../zfs.master/'.$file), $found);
	$named = array_merge($named, $found[1]);
}
$named = array_values(array_unique($named));
same(array(true, $named), array(count($named) > 20, array_map('zfsmDiagAnonText', $named)), 'every system path the plugin names stays whole');
zfsmDiagStart();
// Lines as the plugin log and syslog hold them. A scheduled run's saved destination, a request from another server and a failed command
// can name a pool that never was, and a name can hold a success word.
$at = '2026-01-02 10:00:00 notice [41] ';
$said = $at."ZFS Snapshot: gonepool/a@b succeeded\n"
	.$at."Replication of gonepool/a@b to otherpool/a finished (in full). The bookmark for the next run could not be made: I/O error on read/write. The next run needs the snapshot of this run to send only the changes.\n"
	.$at."Replication of gonepool/Jobs finished 2024 to typedpool/a not started: The copy goes inside typedpool/a, which doesn?t exist\n"
	.$at."Replication of gonepool/Jobs finished.2024 to dottedpool/a not started: The copy goes inside dottedpool/a, which doesn?t exist\n"
	."Jan  2 10:00:01 Tower zfs.master[41]: Replication request from 203.0.113.7 refused: askedpool/x is not inside otherpool/area (zfsm-replica 1 exists 616263)\n"
	.$at."Rewrite of gonepool/a finished: 5 files rewritten, 1 file or folder not. Rewrite Files on its row shows which. First not rewritten (Text file busy): /mnt/gonepool/a/Lord of folderword/x.mkv\n";
zfsmDiagLearnPools($said, "2026-01-02 10:00:03 debug [41] exit 1 in 0.100 s: zfs rename gonepool/a debugpool/b\n");
same(array(array('gonepool' => true, 'otherpool' => true), array('typedpool' => true, 'dottedpool' => true, 'askedpool' => true, 'folderword' => true), 'zfs list gonepool/'.zfsmDiagToken('a').' otherpool/'.zfsmDiagToken('a')),
	array(zfsmDiagKnownPools(), array_diff_key($GLOBALS['zfsm_diag_names']['roots'], zfsmDiagKnownPools()), zfsmDiagAnonText('zfs list gonepool/a otherpool/a')),
	'a pool is learned only from a line with a success and no failure, then found anywhere; another line\'s names only end names');
// A host's user, by each line that names it, once the host is gone from hosts.json; root stays.
$gone = array('name' => 'gonebox', 'host' => '203.0.113.8', 'port' => 22);
$tool = function($user, $tool, $part) use ($gone) { return zfsmReplicaHostRead($gone + array('user' => $user), array('code' => 0, 'output' => ZFSM_REPLICA_HOST_PROBE."\nLinux\n".$part), array($tool))[$tool]['error']; };
$said = implode("\n", array_map(function($why) use ($at) { return $at.'Replication of tank/a@b to backup/a on server gonebox not started: '.$why; }, array(
	zfsmReplicaHostShellError($gone + array('user' => 'shelluser'), array('Welcome', ZFSM_REPLICA_HOST_PROBE), true),
	$tool('nozfsuser', 'zfs', "allow\nnothing\nsh: 1: zfs: not found\nexit 127"),
	$tool('norsyncuser', 'rsync', "root\nsh: 1: rsync: not found\nexit 127"),
	$tool('sudouser', 'zfs', "sudo\nzfs 2\nexit 0"),
	$tool('oddrsyncuser', 'rsync', "sudo\nrsync\nexit 0"),
	// As versions before this one logged it.
	'zfs version failed as failuser on gonebox, so its OpenZFS could not be read (2.0 or later is needed): zfs: not found',
	zfsmReplicaSshAdvice($gone + array('user' => 'keysuser'), array('code' => 255, 'output' => 'keysuser@203.0.113.8: Permission denied (publickey).')),
	'backup/a on server gonebox did not get canmount=noauto, which its user may not set there: on the host run zfs allow allowuser canmount backup, then zfs set canmount=noauto backup/a',
	'backup/a on server gonebox did not get canmount=noauto, which its user may not set there: on the host run zfs allow root canmount backup, then zfs set canmount=noauto backup/a')))."\n";
zfsmDiagLearnPools($said, '');
same(array('shelluser', 'nozfsuser', 'norsyncuser', 'sudouser', 'oddrsyncuser', 'failuser', 'keysuser', 'allowuser'), array_values(array_filter(array('shelluser', 'nozfsuser', 'norsyncuser', 'sudouser', 'oddrsyncuser', 'failuser', 'keysuser', 'allowuser', 'root'), function($user) { return isset($GLOBALS['zfsm_diag_names']['words'][$user]); })),
	'each user a host\'s line names is a word the bundle replaces: '.$said);
// Property rows: a value can hold tabs and line breaks, so the rows are read against the same read without its values.
$heads = "tank/a\torg.znapzend:src_plan\ntank/a\tcom.clientacme:owner_tab\ntank/a\tcompression\ntank/a\tmountpoint\ntank/a\tkeylocation\ntank/b\tkeylocation\ntank/b\tsharenfs\ntank/b\tcompression\n";
$values = "tank/a\torg.znapzend:src_plan\t1d=>1h,1w=>1d\tlocal\ntank/a\tcom.clientacme:owner_tab\tfirst\tSecret After\tlocal\ntank/a\tcompression\tlz4\tlocal\ntank/a\tmountpoint\t/mnt/tank/My Data\tlocal\n"
	."tank/a\tkeylocation\thttps://user:pw@keys.example/a\tlocal\ntank/b\tkeylocation\tprompt\treceived\ntank/b\tsharenfs\trw=@10.0.0.0/24\tlocal\ntank/b\tcompression\tPrivate Owner\tlocal\n";
same("tank/a\torg.znapzend:src_plan\t1d=>1h,1w=>1d\tlocal\ntank/a\tcom.".zfsmDiagToken('clientacme').":owner_tab\t".zfsmDiagToken("first\tSecret After")."\tlocal\ntank/a\tcompression\tlz4\tlocal\ntank/a\tmountpoint\t/mnt/tank/My Data\tlocal\n"
	."tank/a\tkeylocation\t(set)\tlocal\ntank/b\tkeylocation\tprompt\treceived\ntank/b\tsharenfs\t".zfsmDiagToken('rw=@10.0.0.0/24')."\tlocal\ntank/b\tcompression\t".zfsmDiagToken('Private Owner')."\tlocal\n", zfsmDiagFreeRows($values, $heads),
	'a user property\'s value and a share\'s options are tokens, a plan and OpenZFS\'s own values stay, a value with a tab is hidden whole, a key\'s place is only "set"; a word of a user property\'s name that is not the plugin\'s is a token; a value with a space is no value of OpenZFS\'s');
same('com.'.zfsmDiagToken('clientacme').':'.zfsmDiagToken('disk47'), zfsmDiagPropertyName('com.clientacme:disk47'), 'a word of a user property\'s name shaped as one of Unraid\'s mounts is a token');
same("tank/c\tkeylocation\tnone\tlocal\ntank/d\tkeylocation\t-\t-\ntank/e\tkeylocation\t(set)\treceived\n",
	zfsmDiagFreeRows("tank/c\tkeylocation\tnone\tlocal\ntank/d\tkeylocation\t-\t-\ntank/e\tkeylocation\tfile:///root/ClientA.key\treceived\n", "tank/c\tkeylocation\ntank/d\tkeylocation\ntank/e\tkeylocation\n"),
	'a key\'s place: OpenZFS\'s own none and - stay, any other is only "set"');
$left_out = "(a value here holds a line break, or a property changed while they were read: the values are left out)\ntank/a\tcom.".zfsmDiagToken('clientacme').":owner_tab\ntank/a\tcompression\n";
$two = "tank/a\tcom.clientacme:owner_tab\ntank/a\tcompression\n";
same(array($left_out, $left_out, $left_out, $left_out, $left_out), array(
	zfsmDiagFreeRows("tank/a\tcom.clientacme:owner_tab\tline one\nSecret Two\tlocal\ntank/a\tcompression\tlz4\tlocal\n", $two),
	zfsmDiagFreeRows("tank/a\tcom.clientacme:owner_tab\tfirst\tlocal\ntank/a\tcompression\tPrivate\tlocal\ntank/a\tcompression\tlz4\tlocal\n", $two),
	zfsmDiagFreeRows("tank/a\tcom.clientacme:owner_tab\tfirst\ntank/a\tcompression\tPrivate\tlocal\n", $two),
	zfsmDiagFreeRows("tank/a\tcom.clientacme:owner_tab\tfirst\tlocal\ntank/a\tcompressratio\t1.00x\t-\n", $two),
	zfsmDiagFreeRows("tank/a\tcom.clientacme:owner_tab\tfirst\tlocal\n", $two),
), 'no value is shown when a line more than the rows is there (a value with a line break, though each of its lines looks like a row), a line with no source, another row than the one read, or a row less');
same(array('', "(a value here holds a line break, or a property changed while they were read: the values are left out)\n"), array(zfsmDiagFreeRows('', ''), zfsmDiagFreeRows("tank/a\tcompression\tlz4\tlocal\n", '')), 'no rows is no text; rows where the read of their names gave none are not shown');
same("size\t1.00T\t-\ncomment\t".zfsmDiagToken('Private pool')."\tlocal\norg:".zfsmDiagToken('contact')."\t".zfsmDiagToken('Alice Smith')."\tlocal\nfeature@lz4_compress\tactive\tlocal\nunsupported@com.example:x\tinactive\tlocal\n",
	zfsmDiagFreeRows("size\t1.00T\t-\ncomment\tPrivate pool\tlocal\norg:contact\tAlice Smith\tlocal\nfeature@lz4_compress\tactive\tlocal\nunsupported@com.example:x\tinactive\tlocal\n", "size\ncomment\norg:contact\nfeature@lz4_compress\nunsupported@com.example:x\n"),
	'a pool\'s comment and user properties are hidden as a dataset\'s are; its features are OpenZFS\'s own');
same("compatibility\toff\tdefault\ncompatibility\tlegacy\tlocal\ncompatibility\t".zfsmDiagToken('ClientA/profile')."\tlocal\ncompatibility\t".zfsmDiagToken('openzfs-2.1-linux,ClientB')."\tlocal\n"
	."tank/a\tcontext\t".zfsmDiagToken('system_u:object_r:clienta_t:s0')."\tlocal\ntank/a\tmlslabel\tnone\tlocal\n",
	zfsmDiagFreeRows("compatibility\toff\tdefault\ncompatibility\tlegacy\tlocal\ncompatibility\tClientA/profile\tlocal\ncompatibility\topenzfs-2.1-linux,ClientB\tlocal\ntank/a\tcontext\tsystem_u:object_r:clienta_t:s0\tlocal\ntank/a\tmlslabel\tnone\tlocal\n",
		"compatibility\ncompatibility\ncompatibility\ncompatibility\ntank/a\tcontext\ntank/a\tmlslabel\n"),
	'a pool\'s compatibility files, a relative path among them, and an SELinux label are tokens; OpenZFS\'s own off, legacy and none stay');
zfsmDiagStart();
array_map('zfsmDiagKnowPool', array('zfs', 'tank'));
same('/mnt/user/'.zfsmDiagToken('Share').'/'.zfsmDiagToken('x'), zfsmDiagAnonText('/mnt/user/Share/x'), 'Unraid\'s own folder under /mnt stays, a share does not');
$shared = array('/tmp/ClientA/notes', '/boot/config/shares/Private.cfg', '/var/lib/Secret Thing', '/root/ClientB');
same(array('/tmp/'.zfsmDiagToken('ClientA').'/'.zfsmDiagToken('notes'), '/boot/'.zfsmDiagToken('config').'/'.zfsmDiagToken('shares').'/'.zfsmDiagToken('Private.cfg'), '/var/'.zfsmDiagToken('lib').'/'.zfsmDiagToken('Secret Thing'), '/root/'.zfsmDiagToken('ClientB')),
	array_map('zfsmDiagAnonText', $shared), 'under /tmp, /boot, /var and /root anyone keeps files: a path there that is not the plugin\'s own is a folder\'s');
$test_root = $GLOBALS['zfsm_root'];
$GLOBALS['zfsm_root'] = '';
zfsmDiagStart();
$private = array('/boot/config/plugins/ClientA/notes', '/var/log/syslog-private', '/boot/logs/tower-diagnostics-20260102-1000.zip', '/boot/config/plugins/zfs.masterClientA/notes', '/boot/config/plugins/zfs.master.plgClient',
	'/tmp/zfs.master-diag.ClientA/notes', '/var/run/zfs.master.ClientA', '/var/log/packages/zfs.master-ClientA',
	'/var/run/zfs.master.rewrite/ClientA', '/tmp/zfs.master-diag.0123456789abcdef/ClientA', '/boot/config/plugins/zfs.master/ClientA', '/boot/config/plugins/zfs.master/ssh/ClientA', '/var/run/zfs.master.replica-send/ssh-ClientA',
	'/var/run/zfs.master.replica-send/down-'.bin2hex('ClientA'));
$tokens = function($path) { return preg_replace_callback('~[^/]+~', function($part) { return zfsmDiagToken($part[0]); }, $path); };
same(array('/boot'.$tokens('/config/plugins/ClientA/notes'), '/var'.$tokens('/log/syslog-private'), '/boot'.$tokens('/logs/tower-diagnostics-20260102-1000.zip'), '/boot'.$tokens('/config/plugins/zfs.masterClientA/notes'), '/boot'.$tokens('/config/plugins/zfs.master.plgClient'),
	'/tmp'.$tokens('/zfs.master-diag.ClientA/notes'), '/var'.$tokens('/run/zfs.master.ClientA'), '/var'.$tokens('/log/packages/zfs.master-ClientA'),
	'/var'.$tokens('/run/zfs.master.rewrite/ClientA'), '/tmp'.$tokens('/zfs.master-diag.0123456789abcdef/ClientA'), '/boot'.$tokens('/config/plugins/zfs.master/ClientA'),
	'/boot'.$tokens('/config/plugins/zfs.master/ssh/ClientA'), '/var'.$tokens('/run/zfs.master.replica-send/ssh-ClientA'), '/var'.$tokens('/run/zfs.master.replica-send/down-'.bin2hex('ClientA'))),
	array_map('zfsmDiagAnonText', $private), 'only the paths the plugin makes are its own, whole: not a name that only starts as one of them, nor another name inside one of its folders');
$plugins_own = '/boot/config/plugins/ /boot/config/plugins/zfs.master/zfs.master-2026.11.11.3-x86_64-1.txz /var/log/syslog.2 /var/run/zfs.master.rewrite/123.lock /tmp/zfs.master-diag.0123456789abcdef/plugin/log.txt /boot/logs'
	.' /var/log/packages/zfs.master-2026.11.11.3-x86_64-1 /var/run/zfs.master.alerts.json.lock /var/run/zfs.master.diagnostics/pack.lock'
	.' /boot/config/plugins/zfs.master/ssh/remotes.json /boot/config/plugins/zfs.master/ssh/new-0123abcd.pub /var/run/zfs.master.replica-send/settings.lock /var/run/zfs.master.replica-send/ssh-0123456789ab/known_hosts'
	.' /var/run/zfs.master.replica-send/ssh-0123456789ab/cm /boot/config/plugins/zfs.master/schedules.json /boot/config/plugins/zfs.master/schedules.cron /var/run/zfs.master.schedule/0a1b2c3d.json /var/run/zfs.master.schedule/0a1b2c3d.lock /var/run/zfs.master.schedule/settings.lock /var/run/zfs.master.convert/'.md5('/mnt/tank/ClientA').'.lock';
same(explode(' ', $plugins_own), array_map('zfsmDiagAnonText', explode(' ', $plugins_own)), 'the plugin\'s own paths stay, each a field of its own');
// In a row a field is the whole path: one of the plugin's names with a space and more after it is a folder's, not the plugin's.
same('/var/'.zfsmDiagToken('run').'/'.zfsmDiagToken('zfs.master.rewrite ClientA')."\tlocal", zfsmDiagAnonText("/var/run/zfs.master.rewrite ClientA\tlocal"), 'a field that only starts with one of the plugin\'s names is a folder\'s');
// Every job folder the source names (zfsmJobDir, zfsmJobLockFile) is one of the names the plugin makes: a new job is added there too.
preg_match_all("~zfsmJob(?:Dir\\('|LockFile\\(\\$\\w+, ')([a-z-]+)'~", implode('', array_map('file_get_contents', glob(dirname(__DIR__).'/zfs.master/{include,backend,scripts}/*.php', GLOB_BRACE))), $jobs);
$job_dirs = array_map(function($job) { return '/var/run/zfs.master.'.$job.'/123.lock'; }, array_unique($jobs[1]));
same(array(true, $job_dirs), array(count($job_dirs) >= 4, array_map('zfsmDiagAnonText', $job_dirs)), 'each job\'s folder stays: '.implode(' ', $job_dirs));
// And each file the Settings page's run keeps in its folder (zfsmDiagJobFile).
preg_match_all("~zfsmDiagJobFile\\('([a-z.]+)'\\)~", implode('', array_map('file_get_contents', glob(dirname(__DIR__).'/zfs.master/{include,backend,scripts}/*.php', GLOB_BRACE))), $job_files);
$job_files = array_map(function($file) { return '/var/run/zfs.master.diagnostics/'.$file; }, array_unique($job_files[1]));
same(array(true, $job_files), array(count($job_files) >= 4, array_map('zfsmDiagAnonText', $job_files)), 'each file of the page\'s run stays: '.implode(' ', $job_files));
$GLOBALS['zfsm_root'] = $test_root;
zfsmDiagStart();
array_map('zfsmDiagKnowPool', array('zfs', 'tank'));
$kept = $root.'/var/log/syslog.1 '.$root.'/boot/config/plugins/zfs.master/zfs.master.cfg '.$root.'/var/run/zfs.master.alerts.json.lock /usr/local/emhttp/plugins/zfs.master/include/ZFSMHelpers.php /dev/null';
same(explode(' ', $kept), array_map('zfsmDiagAnonText', explode(' ', $kept)), 'a path the collectors list, a log of it that was turned over and a system path stay as they are, each a field of its own');
same($kept, zfsmDiagAnonText($kept, "\r\n"), 'and so in running text, where a space ends one');
same('{"tank/'.zfsmDiagToken('a').'":["/mnt/zfs/'.zfsmDiagToken('b c').'",5,true]}', zfsmDiagAnonJson('{"tank\/a":["\/mnt\/zfs\/b c",5,true]}'), 'JSON is read, so a name written with \\/ is found, in a key too');
same('{"tank/'.zfsmDiagToken('a').'": broken', zfsmDiagAnonJson('{"tank\/a": broken'), 'and text that is no JSON is still searched, its \\/ read as /');
same('{"org.example:host":"'.zfsmDiagToken('10.0.20.11').'","org.example:keep":"5","org.example:size":"10G","org.example:who":"'.zfsmDiagToken('123Bob').'"}', zfsmDiagAnonJson('{"org.example:host":"10.0.20.11","org.example:keep":"5","org.example:size":"10G","org.example:who":"123Bob"}'),
	'of a user property\'s values only a number, alone or with a unit of size or time, stays: an address and a word that starts with digits are tokens');
// One decoded value is one field: a folder's name in it can hold a tab or a line break, and its path runs to the value's end.
// In a file's rows a tab still ends a field.
same(array('{"d":"/mnt/tank/'.zfsmDiagToken("Client\tSecret").'","e":"/mnt/tank/'.zfsmDiagToken("Two\nLines").'"}', '/mnt/tank/'.zfsmDiagToken('a')."\tlocal"),
	array(zfsmDiagAnonJson(json_encode(array('d' => "/mnt/tank/Client\tSecret", 'e' => "/mnt/tank/Two\nLines"))), zfsmDiagAnonText("/mnt/tank/a\tlocal")),
	'a folder\'s path in one JSON value takes its tabs and line breaks; in a row a tab ends it');
// A message in one value is lines: a path in it ends at its line's end, and what the next line names is read as itself.
$message = "cannot open '/mnt/tank/a': gone\nPHP Warning in /usr/local/emhttp/webGui/include/Helpers.php on line 5\n".zfsmStatePath('/var/run/zfs.master.lock').' held';
same(json_encode(array('e' => "cannot open '/mnt/tank/".zfsmDiagToken('a')."': gone\nPHP Warning in /usr/local/emhttp/webGui/include/Helpers.php on line 5\n".zfsmStatePath('/var/run/zfs.master.lock').' held'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
	zfsmDiagAnonJson(json_encode(array('e' => $message), JSON_UNESCAPED_SLASHES)),
	'a message of many lines in one value keeps its later lines: the plugin\'s own path and a system path stay, and a quoted folder ends at its quote');
$line = 'This run did not wait for a plugin update to finish installing, as it could not lock '.zfsmStatePath('/var/run/zfs.master.install.lock');
same($line, zfsmDiagAnonText($line), 'the install lock\'s path in a log line stays: it is the plugin\'s own');
// A message is running text in any JSON file: the second net takes the words after the plugin's own path, as in an inventory's error.
$own = zfsmStatePath('/var/run/zfs.master.rewrite');
same('{"data":{"errors":{"tank":"failed '.$own.' '.zfsmDiagToken('CanaryClient').' busy"}}}',
	zfsmDiagAnonJson(json_encode(array('data' => array('errors' => array('tank' => 'failed '.$own.' CanaryClient busy'))), JSON_UNESCAPED_SLASHES)),
	'in a JSON file of no running text, a message\'s word after the plugin\'s own path is a token');
same(json_encode(array('e' => "failed\t/tmp/".implode('/', array_map('zfsmDiagToken', explode('/', substr($own, 5)."\tCanaryClient")))), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
	zfsmDiagAnonJson(json_encode(array('e' => "failed\t$own\tCanaryClient"), JSON_UNESCAPED_SLASHES)), 'and one with a tab is too: the path runs to the line\'s end, a tab and all');
same('{"encryption":"aes-256-gcm","devices":"raidz1-0\nsda","'.$own.'":1}', zfsmDiagAnonJson(json_encode(array('encryption' => 'aes-256-gcm', 'devices' => "raidz1-0\nsda", $own => 1), JSON_UNESCAPED_SLASHES)),
	'a value with no space is one field: zfs\'s own words in it stay, and the plugin\'s own path, whole');
// A path after a colon or in a file URI is a path; a link's // and an IPv6 prefix start none.
same(array('{"errors":["failed:/mnt/tank/'.zfsmDiagToken('ClientA').'"],"u":"file:///mnt/tank/'.zfsmDiagToken('ClientB').'"}',
		"failed:/mnt/tank/".zfsmDiagToken('ClientA')."\tfile:///usr/local/emhttp/webGui/include/Helpers.php\thttps://example.org/a/b\t".zfsmDiagToken('fe80::', 'ip')."/10"),
	array(zfsmDiagAnonJson('{"errors":["failed:/mnt/tank/ClientA"],"u":"file:///mnt/tank/ClientB"}'), zfsmDiagAnonText("failed:/mnt/tank/ClientA\tfile:///usr/local/emhttp/webGui/include/Helpers.php\thttps://example.org/a/b\tfe80::/10")),
	'a folder after a colon or file:// is a token; a system path in a file URI, a link and an IPv6 prefix stay');
mkdir($work.'/colon');
zfsmDiagWrite($work.'/colon', 'e.json.txt', '{"errors":["failed:/mnt/tank/ClientA"]}');
same(array(true, '{"errors":["failed:/mnt/tank/'.zfsmDiagToken('ClientA').'"]}'."\n"), array(zfsmDiagAnonymizeDir($work.'/colon'), file_get_contents($work.'/colon/e.json.txt')), 'and so in a run\'s JSON file');
same(null, zfsmDiagFilesUnder($work.'/not-there'), 'a folder that can\'t be listed has no files: it is no empty folder');
// The word list is read once a run, so a failed read is tried in a PHP of its own, on a copy of the plugin with one file unreadable.
$words_in = function($plugin, $as = '') {
	$php = 'require "'.$plugin.'/backend/ZFSMOperations.php"; require "'.$plugin.'/include/ZFSMDiagnostics.php"; zfsmDiagStart();'
		.' echo json_encode(array(zfsmDiagVocabulary() === null, zfsmDiagKnownWords("failed busy"), zfsmDiagAnonJson("{\"e\":\"failed busy\"}"), zfsmDiagAnonText("/usr/bin/php")), JSON_UNESCAPED_SLASHES);';
	exec($as.escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($php).' 2>&1', $said, $code);
	return array($code, implode("\n", $said));
};
exec('cp -a '.escapeshellarg(__DIR__.'/../zfs.master').' '.escapeshellarg($work.'/vocab').' && chmod -R a+rX '.escapeshellarg($work.'/vocab'), $unused, $copied);
file_put_contents($work.'/vocab/include/ZZEmpty.php', '');
same(array(0, array(0, '[false,"failed busy","{\"e\":\"failed busy\"}","/usr/bin/php"]')), array($copied, $words_in($work.'/vocab')), 'a copy of the plugin reads its words, an empty file of it too, and its system paths');
symlink('/proc/self/mem', $work.'/vocab/include/ZZUnreadable.php');
same(array(0, '[true,null,null,"/usr/bin/php"]'), $words_in($work.'/vocab'), 'a file of the plugin\'s that can\'t be read leaves no word list, so no running text can be searched; its system paths stay, as its files are listed');
$php = 'require "'.$work.'/vocab/backend/ZFSMOperations.php"; require "'.$work.'/vocab/include/ZFSMDiagnostics.php"; zfsmDiagStart();'
	.' $first = zfsmDiagVocabulary() === null; unlink("'.$work.'/vocab/include/ZZUnreadable.php"); echo json_encode(array($first, zfsmDiagVocabulary() === null));';
exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($php).' 2>&1', $said, $code);
same(array(0, '[true,true]'), array($code, implode("\n", $said)), 'a failed read of the word list stays failed for the run, once the file can be read again too');
// Root lists any folder: as nobody, a folder of mode 000 can't be. Each case first shows nobody gets in while nothing is locked.
chmod($work, 0711);
$nobody = 'setpriv --reuid=65534 --regid=65534 --clear-groups ';
same(array(0, '[false,"failed busy","{\"e\":\"failed busy\"}","/usr/bin/php"]'), $words_in($work.'/vocab', $nobody), 'nobody reads the copy\'s words');
mkdir($work.'/vocab/include/ZZLocked', 0000);
same(array(0, '[true,null,null,null]'), $words_in($work.'/vocab', $nobody), 'a folder of the plugin\'s that can\'t be listed leaves no word list either, and no list of system paths, so no path can be searched');
$rewrite = function() use ($work, $nobody) {
	$php = 'require "'.__DIR__.'/../zfs.master/backend/ZFSMOperations.php"; require "'.__DIR__.'/../zfs.master/include/ZFSMDiagnostics.php"; zfsmDiagStart(); var_export(zfsmDiagAnonymizeDir("'.$work.'/unlisted"));';
	exec($nobody.escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg($php).' 2>&1', $said, $code);
	return array($code, implode("\n", $said), is_file($work.'/unlisted/names.txt'));
};
mkdir($work.'/unlisted/plugin', 0700, true);
file_put_contents($work.'/unlisted/summary.txt', "kept\n");
exec('chown -R 65534:65534 '.escapeshellarg($work.'/unlisted'));
same(array(0, 'true', true), $rewrite(), 'nobody rewrites a work folder it can list');
unlink($work.'/unlisted/names.txt');
chmod($work.'/unlisted/plugin', 0000);
same(array(0, 'false', false), $rewrite(), 'a work folder that can\'t be listed to its end is not rewritten, and no names.txt is written');
same('(zfsm-replica 1 exists (as hex) gonepool/'.zfsmDiagToken('Secret Share').'/'.zfsmDiagToken('x').')', zfsmDiagAnonText('(zfsm-replica 1 exists '.bin2hex('gonepool/Secret Share/x').')'), 'a request for a dataset of a pool nothing knows is not written out as text');
foreach (array('receive-zstd', 'send-xz') as $verb) same('(zfsm-replica 1 '.$verb.' (as hex) gonepool/'.zfsmDiagToken('Secret Share').'/'.zfsmDiagToken('x').')',
	zfsmDiagAnonText('(zfsm-replica 1 '.$verb.' '.bin2hex('gonepool/Secret Share/x').')'), 'nor one whose verb has a hyphen: '.$verb.', known or not');
$secret = 'gonepool/'.zfsmDiagToken('Secret Share');
foreach (array('gonepool/Secret Share@a' => $secret.'@'.zfsmDiagToken('a'), 'gonepool@Secret Share' => 'gonepool@'.zfsmDiagToken('Secret Share')) as $origin => $shown) same('receive (as hex) '.$secret.' '.$shown.' whole) failed', substr(
	zfsmDiagAnonText('zfsm-replica 1 receive '.bin2hex('gonepool/Secret Share').' '.bin2hex($origin).' whole) failed'), 15), 'nor a clone\'s origin, the second name of a receive: '.$origin);
same('zfsm-replica 1 exists (as hex) '.$secret.' failed', zfsmDiagAnonText('zfsm-replica 1 exists '.bin2hex('gonepool/Secret Share').' failed'), 'a word that starts as hex does is no name');
same(array('on', '1d=>1h,1w=>1d', '5', '-', '10G', '1.5x', zfsmDiagToken('my media'), zfsmDiagToken('123Bob'), zfsmDiagToken('2024Tax')), array_map('zfsmDiagFreeValue', array('on', '1d=>1h,1w=>1d', '5', '-', '10G', '1.5x', 'my media', '123Bob', '2024Tax')),
	'of the values an owner can write, a switch, a plan and a number with a unit stay; a word that starts with digits is no number');
// A setting or a finding that names a dataset with nothing around it: its pool stays, and one word alone only when it is a pool.
same(array('tank/'.zfsmDiagToken('a b').'/'.zfsmDiagToken('c'), 'tank', zfsmDiagToken('Media'), zfsmDiagToken('Secret Team').'/'.zfsmDiagToken('photos'), zfsmDiagToken('ghostpool').'/'.zfsmDiagToken('x')),
	array_map('zfsmDiagNamed', array('tank/a b/c', 'tank', 'Media', 'Secret Team/photos', 'ghostpool/x')), 'a dataset named alone keeps its pool; a first word that is no pool this run knows is a token, alone or before a slash');
zfsmDiagKnowPool('zzvault-zzbackup');
$pooled = 'imported zzvault-zzbackup, then zzvault-zzbackup/'.zfsmDiagToken('x').' and zzvault-zzbackup.';
same(array($pooled, zfsmDiagToken('xzzvault').'-'.zfsmDiagToken('zzbackup')), array(zfsmDiagKnownWords($pooled), zfsmDiagKnownWords('xzzvault-zzbackup')), 'a pool\'s name passes the second net whole, - and . and all, and only whole');
// The second net, for running text: a word the plugin itself does not use is a token; numbers, tokens and fingerprints pass.
$sentence = 'Using it now: container plexserver42 has it mounted (pid 9), 10G in 30s, the 2nd of 3; '.zfsmDiagToken('kept').' SHA256:'.str_repeat('Ab+/', 10).'xyz d41d8cd98f00b204e9800998ecf8427e';
same(str_replace('plexserver42', zfsmDiagToken('plexserver42'), $sentence), zfsmDiagKnownWords($sentence), 'a word that is no word of the plugin\'s is a token; its own words, numbers, tokens and checksums stay');
// A user agent is read by its own grammar, never by the shared rules: browsers' agents stay whole, other text is tokens.
$agents = array('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7; rv:121.0) Gecko/20100101 Firefox/121.0',
	'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36 Vivaldi/6.5.3206.48');
same(array_merge($agents, array('Mozilla/5.0 (Linux; Android 14; '.zfsmDiagToken('Pixel 8').') Mobile', zfsmDiagToken('ClientAcme').' '.zfsmDiagToken('tank/data'))),
	array_map('zfsmDiagUserAgent', array_merge($agents, array('Mozilla/5.0 (Linux; Android 14; Pixel 8) Mobile', 'ClientAcme tank/data'))), 'a browser\'s user agent stays whole; any other piece of one is a token');
// Outside a user agent no browser's name or version shape is let through: an address is a token wherever it stands.
same(array(1, 'id '.zfsmDiagToken('192_168_1_20')), array(preg_match('~^via host/ip-[0-9a-f]{8}, Version/ip-[0-9a-f]{8}$~D', (string)zfsmDiagAnonText('via host/192.168.1.20, Version/10.0.0.5')), zfsmDiagKnownWords('id 192_168_1_20')),
	'an address after any name is a token, and digits joined by _ are no number');
same(array('container '.zfsmDiagToken('safari').' has it mounted', 'Mozilla/5.0 Safari/537.36'), array(zfsmDiagKnownWords('container safari has it mounted'), zfsmDiagKnownWords('Mozilla/5.0 Safari/537.36', ZFSM_DIAG_BROWSER_WORDS)),
	'a browser\'s words pass only in the browser\'s report: a container named for one is a token elsewhere');
same(zfsmDiagToken('name-0123abcd').' SHA256:'.zfsmDiagToken('Zebra77'), zfsmDiagKnownWords('name-0123abcd SHA256:Zebra77'), 'text that only looks like a token or a fingerprint is not one: a token is one this run made, a fingerprint has its length');
same(array('at 2026-11-15T10:00:00Z, 2026-11-15T18:00:00+08:00 and 2026-11-15T10:00Z', 'at 2026-11-'.zfsmDiagToken('15T10').':00:00 or 2026-11-'.zfsmDiagToken('15T10').':00:'.zfsmDiagToken('00Zx')),
	array(zfsmDiagKnownWords('at 2026-11-15T10:00:00Z, 2026-11-15T18:00:00+08:00 and 2026-11-15T10:00Z'), zfsmDiagKnownWords('at 2026-11-15T10:00:00 or 2026-11-15T10:00:00Zx')),
	'a time stays whole, in UTC or at an offset; one with no zone, or joined to a word, is numbers and tokens');
// Unraid's dates in each of its formats (my_date), then a month's name and am or pm that no date or time holds.
same(array('Sunday, 15 November 2026, 22:00; Sunday, 2026 November 15, 10:00 pm; Sunday, November 15, 2026, 10:00:00 pm; Sun 15 Nov 2026 10:00 PM',
	zfsmDiagToken('June').' and '.zfsmDiagToken('April').' at 10 '.zfsmDiagToken('PM').', 10:00 '.zfsmDiagToken('pmz')),
	array(zfsmDiagKnownWords('Sunday, 15 November 2026, 22:00; Sunday, 2026 November 15, 10:00 pm; Sunday, November 15, 2026, 10:00:00 pm; Sun 15 Nov 2026 10:00 PM'),
		zfsmDiagKnownWords('June and April at 10 PM, 10:00 pmz')),
	'a date and a time as Unraid writes them stay; a month\'s name with no number after it, and am or pm with no time before it, are tokens');
// The browser's report as zfsmDiagReport sends it: Unraid's theme classes, the record's times, a date as Unraid shows it and the browser's
// own errors stay; a class and a name that are no one's words are tokens, as is a theme's word in another plugin's column header.
$stamp = '2026-11-15T10:00:00.123Z';
$record = array('status' => array('at' => $stamp, 'text' => 'Last refresh at Sunday, 15 November 2026 10:00 PM', 'error' => false),
	'errors' => array(array('at' => $stamp, 'text' => "Uncaught TypeError: Cannot read properties of undefined (reading 'canaryProp')", 'where' => 'ZFSMFrontEnd.js:12')),
	'render' => array('at' => $stamp, 'milliseconds' => 40, 'pools' => 1, 'rows' => 3, 'headers' => array('Name', 'Sidebar'), 'icons' => array('unmeasured' => 'TypeError: canaryBox is null')));
$report = array('userAgent' => 'Mozilla/5.0 (X11; Linux x86_64) Chrome/120.0.0.0 Safari/537.36', 'window' => array(1280, 800), 'pixelRatio' => 1.25,
	'theme' => 'Theme--black Theme--sidebar Theme--nav-top Theme--width-boxed canaryclass', 'kept' => array('zfsm-diagnostics' => $record), 'leftOut' => 0);
$shown = $report;
$shown['kept']['zfsm-diagnostics']['render']['headers'][1] = zfsmDiagToken('Sidebar');
$shown['theme'] = 'Theme--black Theme--sidebar Theme--nav-top Theme--width-boxed '.zfsmDiagToken('canaryclass');
$shown['kept']['zfsm-diagnostics']['errors'][0]['text'] = str_replace('canaryProp', zfsmDiagToken('canaryProp'), $record['errors'][0]['text']);
$shown['kept']['zfsm-diagnostics']['render']['icons']['unmeasured'] = 'TypeError: '.zfsmDiagToken('canaryBox').' is null';
same($shown, json_decode((string)zfsmDiagAnonBrowser(json_encode($report)), true), 'the browser\'s report keeps Unraid\'s theme, its times, dates and errors, in its own order; the theme\'s words pass in the theme alone');
same(array('key (a key, SHA256:'.rtrim(base64_encode(hash('sha256', base64_decode(substr($public_key, 12)), true)), '=').') '.zfsmDiagToken('canaryuser@canaryhost'), "cut short (a private key, left out)\nthe next line", 'at backup:tank/'.zfsmDiagToken('Colon')),
	array(zfsmDiagAnonText('key '.$public_key.' canaryuser@canaryhost'), zfsmDiagAnonText("cut short -----BEGIN OPENSSH PRIVATE KEY-----; CutKeyBody\nthe next line"), zfsmDiagAnonText('at backup:tank/Colon')),
	'a key is its fingerprint and its comment a token; a private key whose end was cut off is left out, and the next line stays; a dataset right after a colon is found');
$print = 'SHA256:/'.str_repeat('Ab+/', 10).'xy';
same(array("pinned\t".$print."\t".zfsmDiagAnonText('/mnt/user/CanaryShare'), 'host key '.$print.'.'),
	array(zfsmDiagAnonText("pinned\t".$print."\t/mnt/user/CanaryShare"), zfsmDiagAnonRunning('host key '.$print.'.')),
	'a fingerprint whose base64 holds "/" after ":" or "+" stays whole, in a row and in running text; the path beside it is still a path');
same(1, preg_match('/^from (ip-[0-9a-f]{8}) and \1, then ip-[0-9a-f]{8}$/D', (string)zfsmDiagAnonText('from 203.0.113.77 and 203.0.113.77, then 2001:db8::77')), 'an address is a token, the same one each time');
same(array('2 characters, 3 bytes, non-ASCII, lower case', '2 bytes, not valid UTF-8, no letters', '3 characters, 3 bytes, upper case'), array_map('zfsmDiagShape', array("\xc3\xa9a", "\xff1", 'A-B')), 'a shape says what is not ASCII or not UTF-8, and the case');
// Two names whose tokens would start alike get different ones.
zfsmDiagStart();
$first = zfsmDiagToken('one');
$GLOBALS['zfsm_diag_names']['shapes']['name-'.substr(hash_hmac('sha256', 'two', $GLOBALS['zfsm_diag_names']['salt']), 0, 8)] = 'taken';
same(array(15, $first, $first), array(strlen(zfsmDiagToken('two')), zfsmDiagToken('one'), zfsmDiagToken($first)), 'a token that is taken grows; a name keeps its token, and a token stands for itself');
// Another run's tokens are not this one's.
zfsmDiagStart();
same(false, zfsmDiagToken('one') === $first, 'each run has its own salt');

// Unraid's diagnostics not asked for, failing, hanging, or naming no zip of its own: the plugin's zip is still made and says so.
list($zip, $why, $out) = $bundle('without', false);
same(array(true, array(), "Unraid's own diagnostics were not asked for.\n"), array($zip !== null, glob($out.'/unraid/*.zip'), file_get_contents($out.'/unraid/diagnostics.txt')), 'Unraid\'s diagnostics left out when not asked for');
has("unraid/diagnostics.txt\tok\t", file_get_contents($out.'/collectors.txt'), 'which is no failure');
// Only ident.cfg names the server: the send report's own name is still a token.
$build();
$put('/var/local/emhttp/var.ini', "mdState=\"STARTED\"\nfsState=\"Started\"\n");
$put('/boot/config/ident.cfg', "NAME=\"CanaryIdentOnly\"\n");
list($zip, $why, $out) = $bundle('ident-only', false, false);
$files = $ours($out);
same(array(array(), "this server's name as a sender: ".zfsmDiagToken('CanaryIdentOnly')), array($leaks($files), strtok($files['plugin/replication-send.txt'], "\n")),
	'the server\'s name that only ident.cfg holds is a token in the send report');
foreach (array('fail' => array('read failed', 'its script ended with exit code 1'), 'silent' => array('read failed', 'its script named no zip of its own in '), 'elsewhere' => array('read failed', 'its script named no zip of its own in '), 'link' => array('read failed', 'its script named no zip of its own in '), 'hang' => array('timed out', 'its script ran out of time')) as $mode => $expected) {
	putenv('ZFSM_TEST_DIAG='.$mode);
	// Its five minutes are two seconds here; the other limits shrink with them, so their reads time out too.
	if ($mode === 'hang') $GLOBALS['zfsm_diag_scale'] = 1 / 150;
	list($zip, $why, $out) = $bundle('unraid-'.$mode);
	unset($GLOBALS['zfsm_diag_scale']);
	putenv('ZFSM_TEST_DIAG');
	if ($mode === 'elsewhere') same(true, is_file($root.'/boot/canarytower-diagnostics-20260102-1000.zip'), 'a zip outside /boot/logs is not taken for Unraid\'s, nor moved');
	same(array(true, array()), array($zip !== null, glob($out.'/unraid/*.zip')), 'the zip is made without Unraid\'s when its script is '.$mode.': '.$why);
	has("unraid/diagnostics.txt\t".$expected[0]."\t", file_get_contents($out.'/collectors.txt'), 'the file\'s result when Unraid\'s script is '.$mode);
	has('Unraid\'s own diagnostics could not be made: '.$expected[1], file_get_contents($out.'/unraid/diagnostics.txt'), 'the file says why');
	has("- Unraid's own diagnostics could not be made, so they are not with these files\n", file_get_contents($out.'/summary.txt'), 'and the summary has the finding');
	same(array(), $leaks($ours($out)), 'no name of the server leaks through what Unraid\'s script printed');
}

// A dataset a setting names on a pool that does not exist, where a collector writes it as zfs answers: its first word is a token
// there too, the one the settings list gives it.
$build();
$elsewhere = array_values(array_filter(zfsmDiagCollectors(), function($collector) { return in_array($collector[0], array('plugin/settings-effective.txt', 'plugin/replication-receive.txt'), true); }));
zfsmDiagRun($work.'/elsewhere', zfsmDiagContext(array('general' => array('replica_accept' => 'CanaryClient/photos') + $settings), false), $elsewhere);
same(true, zfsmDiagAnonymizeDir($work.'/elsewhere'), 'the files of a setting on no pool are rewritten');
$received = file_get_contents($work.'/elsewhere/plugin/replication-receive.txt');
same(array(false, true, true), array(stripos($received, 'canary'), strpos($received, 'accept replicas into: '.zfsmDiagToken('CanaryClient').'/'.zfsmDiagToken('photos')."\n") !== false,
	strpos($received, zfsmDiagToken('CanaryClient').'/'.zfsmDiagToken('photos')."\tmountpoint\t") !== false), 'it is tokens in the settings and in zfs\'s rows alike: '.$received);

// A file that can't be rewritten: nothing is packed. One whose read fails, one that can't be written, text that can't be searched.
$unpacked = function($break) use ($work, $build, $settings) {
	$build();
	$dir = $work.'/broken-'.bin2hex(random_bytes(3));
	zfsmDiagRun($dir, zfsmDiagContext(array('general' => $settings), false));
	$break($dir);
	try {
		return zfsmDiagAnonymizeDir($dir);
	} catch (Throwable $error) {
		return get_class($error).': '.$error->getMessage();
	}
};
same(false, $unpacked(function($dir) { unlink($dir.'/plugin/log.txt'); symlink('/proc/self/mem', $dir.'/plugin/log.txt'); }), 'a file that can\'t be read to its end stops the rewrite');
// Read-only in this test's own mount namespace: the file reads, and its write fails.
$read_only = '';
same(false, $unpacked(function($dir) use (&$read_only) {
	$read_only = $dir.'/zfs';
	exec('mount --bind '.escapeshellarg($read_only).' '.escapeshellarg($read_only).' && mount -o remount,ro,bind '.escapeshellarg($read_only).' 2>&1', $said, $code);
	same(0, $code, 'a folder of the run is made read-only: '.implode(' ', $said));
}), 'so does one that can\'t be written');
exec('umount '.escapeshellarg($read_only));
same(false, $unpacked(function($dir) { exec('rm -rf '.escapeshellarg($dir)); }), 'and a folder that is gone');
// A search that fails, here on a pattern that can't be read: its warning is not this test's to stop at.
zfsmDiagStart();
zfsmDiagAnonText('');
$GLOBALS['zfsm_diag_names']['pattern'] = '~(~';
$reported = error_reporting(0);
$unsearched = array(zfsmDiagAnonText('Rewrite of tank/CanaryDs One started'), zfsmDiagAnonJson('{"name":"tank/CanaryDs One"}'));
error_reporting($reported);
same(array(null, null), $unsearched, 'text that could not be searched is not kept as it was');

// The newest three zips are kept. Only names the plugin makes are removed, never a link, and what a killed run left goes after an hour.
$logs = $root.'/boot/logs';
exec('rm -rf '.escapeshellarg($logs));
mkdir($logs, 0755, true);
foreach (array('zfs.master-diagnostics-20250101-000001.zip', 'zfs.master-diagnostics-20250101-000002.zip', 'zfs.master-diagnostics-20250101-000003.zip', 'zfs.master-diagnostics-20250101-000004.zip', 'zfs.master-diagnostics-20250101-0000.zip', 'tower-diagnostics-20250101-0000.zip', 'zfs.master-diag.00000000000000aa.part', 'zfs.master-diag.00000000000000bb.part', 'zfs.master-diag.other.part') as $name) file_put_contents($logs.'/'.$name, $name);
file_put_contents($work.'/linked', 'kept');
symlink($work.'/linked', $logs.'/zfs.master-diagnostics-20240101-000000.zip');
touch($logs.'/zfs.master-diag.00000000000000aa.part', time() - 7200);
touch($logs.'/zfs.master-diag.other.part', time() - 7200);
same('', zfsmDiagKeepNewest($logs, 3, 'zfs.master-diagnostics-20250101-000004.zip'), 'every zip that had to go went');
$left = array_values(array_diff(scandir($logs), array('.', '..')));
same(array('tower-diagnostics-20250101-0000.zip', 'zfs.master-diag.00000000000000bb.part', 'zfs.master-diag.other.part', 'zfs.master-diagnostics-20240101-000000.zip', 'zfs.master-diagnostics-20250101-0000.zip', 'zfs.master-diagnostics-20250101-000002.zip', 'zfs.master-diagnostics-20250101-000003.zip', 'zfs.master-diagnostics-20250101-000004.zip'), $left, 'the newest three stay, with every file that is not the plugin\'s zip, a link, and a part less than an hour old');
same('kept', file_get_contents($work.'/linked'), 'and what a link points to is not touched');
list($zip, $why) = $bundle('fourth', false, false);
same(array('zfs.master-diagnostics-20240101-000000.zip', 'zfs.master-diagnostics-20250101-000003.zip', 'zfs.master-diagnostics-20250101-000004.zip', basename((string)$zip)), array_values(preg_grep('/^zfs\.master-diagnostics-\d{8}-\d{6}\.zip$/', scandir($logs))), 'a new zip takes the oldest one\'s place: '.$why);
// A zip or a killed run's part that can't be removed is named, not passed over: here another file is mounted over each, the part's
// an old one so it is due. Through a link, nothing is removed.
$stuck = array('zfs.master-diag.00000000000000cc.part' => $work.'/old', 'zfs.master-diagnostics-20230101-000000.zip' => $work.'/linked');
file_put_contents($work.'/old', 'old');
touch($work.'/old', time() - 7200);
foreach ($stuck as $name => $over) {
	file_put_contents($logs.'/'.$name, 'stuck');
	exec('mount --bind '.escapeshellarg($over).' '.escapeshellarg($logs.'/'.$name));
}
same('older zips could not be removed from '.$logs.': zfs.master-diag.00000000000000cc.part, zfs.master-diagnostics-20230101-000000.zip', zfsmDiagKeepNewest($logs, 3, basename((string)$zip)), 'a zip or a part that could not be removed is named');
foreach ($stuck as $name => $over) exec('umount '.escapeshellarg($logs.'/'.$name));
unlink($logs.'/zfs.master-diag.00000000000000cc.part');
// A folder that can't be listed (here a file in its place) is said to be, not taken for one with nothing to remove.
same(array('older zips could not be looked for in '.$work.'/linked, so none were removed', 'older zips could not be looked for in '.$work.'/missing, so none were removed'),
	array(zfsmDiagKeepNewest($work.'/linked', 3, basename((string)$zip)), zfsmDiagKeepNewest($work.'/missing', 3, basename((string)$zip))), 'a failed look for older zips is said, a folder that is not there too');
symlink($logs, $work.'/logs-link');
same(array('older zips were not removed: '.$work.'/logs-link is reached through a link', true), array(zfsmDiagKeepNewest($work.'/logs-link', 3, basename((string)$zip)), is_file($logs.'/zfs.master-diagnostics-20230101-000000.zip')),
	'a folder reached through a link is not this one: nothing is removed there, and that is said');
unlink($logs.'/zfs.master-diagnostics-20230101-000000.zip');
// Another process swaps the folder for a link after this one resolved it (PHP keeps that): retention and each removal check again.
mkdir($work.'/swap-target');
foreach (array('000001', '000002', '000003', '000004') as $at) file_put_contents($work.'/swap-target/zfs.master-diagnostics-20220101-'.$at.'.zip', 'elsewhere');
$swapped = function ($run) use ($logs, $work) {
	clearstatcache(true, $logs);
	realpath($logs);
	exec('mv '.escapeshellarg($logs).' '.escapeshellarg($work.'/logs-real').' && ln -s '.escapeshellarg($work.'/swap-target').' '.escapeshellarg($logs));
	$said = $run();
	exec('rm '.escapeshellarg($logs).' && mv '.escapeshellarg($work.'/logs-real').' '.escapeshellarg($logs));
	clearstatcache(true);
	return $said;
};
same(array('older zips were not removed: '.$logs.' is reached through a link', null, 4),
	array($swapped(fn() => zfsmDiagKeepNewest($logs, 3, 'none')), $swapped(fn() => zfsmDiagRemoveLog($logs, 'zfs.master-diagnostics-20220101-000001.zip')), count(glob($work.'/swap-target/*.zip'))),
	'a folder swapped for a link by another process after this one resolved it: nothing there is removed');
// Naming is one run at a time: while another run holds the lock, a zip waits as its .part, and takes its name once it is let go.
$pack_lock = zfsmJobDir('diagnostics').'/pack.lock';
if (!is_dir(dirname($pack_lock))) mkdir(dirname($pack_lock), 0700, true);
$holder = fopen($pack_lock, 'c');
flock($holder, LOCK_EX);
file_put_contents($logs.'/waiting.part', 'packed');
$child = 'require '.var_export(dirname(__DIR__).'/zfs.master/backend/ZFSMOperations.php', true).'; require '.var_export(dirname(__DIR__).'/zfs.master/include/ZFSMDiagnostics.php', true).'; echo json_encode(zfsmDiagPublish($argv[1], $argv[2]));';
$naming = proc_open(array(PHP_BINARY, '-n', '-r', $child, $logs.'/waiting.part', $logs), array(1 => array('pipe', 'w')), $pipes);
usleep(1500000);
$waited = array(proc_get_status($naming)['running'], is_file($logs.'/waiting.part'));
flock($holder, LOCK_UN);
$named = json_decode((string)stream_get_contents($pipes[1]), true);
proc_close($naming);
same(array(array(true, true), true, ''), array($waited, is_file((string)($named[0] ?? '')), $named[1] ?? null), 'a zip waits for its name while another run names one, then takes its own: '.json_encode($named));
unlink($named[0]);
// A clock that went back: the zip just written is kept though three have later names. A name another run took is not taken again.
foreach (array('20990101-000001', '20990101-000002', '20990101-000003') as $later) file_put_contents($logs.'/zfs.master-diagnostics-'.$later.'.zip', 'later');
list($zip, $why) = $bundle('clock', false, false);
same(array(true, array('zfs.master-diagnostics-20990101-000002.zip', 'zfs.master-diagnostics-20990101-000003.zip')), array(is_file((string)$zip), array_values(preg_grep('/-2099/', scandir($logs)))), 'the zip just written stays, with the two newest others: '.$why);
for ($second = time(); $second < time() + 30; $second++) touch($logs.'/zfs.master-diagnostics-'.date('Ymd-His', $second).'.zip');
$taken = scandir($logs);
list($zip, $why) = $bundle('taken', false, false);
same(array(true, false, 1), array(is_file((string)$zip) && filesize((string)$zip) > 0, in_array(basename((string)$zip), $taken, true), preg_match('/^zfs\.master-diagnostics-\d{8}-\d{6}\.zip$/D', basename((string)$zip))), 'a run takes a name no zip has yet: '.$zip.$why);
// A zip that can't be written: none is left, nor the part of one, and the run says why.
mkdir($work.'/nozip');
file_put_contents($work.'/nozip/zip', "#!/bin/sh\necho part > \"\$2\"\necho 'zip I/O error: No space left on device' >&2\nexit 14\n");
chmod($work.'/nozip/zip', 0755);
$path = getenv('PATH');
putenv('PATH='.$work.'/nozip:'.$path);
list($zip, $why) = $bundle('full-drive');
putenv('PATH='.$path);
same(array(null, 'zip I/O error: No space left on device', array('canarytower-diagnostics-20260102-1000.zip')), array($zip, $why, array_values(array_diff(scandir($logs), array('.', '..')))), 'a zip that can\'t be written is reported, nothing of it is left, and Unraid\'s zip stays where Unraid put it');
// Unraid's zip that can't be removed once it is packed (here a file is mounted over it), or in a /boot/logs reached through a link: the zip is made, and that Unraid's is still there is said.
$unraid_zip = $logs.'/canarytower-diagnostics-20260102-1000.zip';
file_put_contents($work.'/stuck', '');
exec('mount --bind '.escapeshellarg($work.'/stuck').' '.escapeshellarg($unraid_zip));
list($zip, $why) = $bundle('unraid-stuck', true, false);
exec('umount '.escapeshellarg($unraid_zip));
same(array(true, 'Unraid\'s own zip was not removed from '.$logs.', so it is there as well', true), array(is_file((string)$zip), $why, is_file($unraid_zip)), 'Unraid\'s zip that could not be removed is said');
rename($logs, $work.'/real-logs');
symlink($work.'/real-logs', $logs);
list($zip, $why) = $bundle('logs-linked', true, false);
same(array(true, 'Unraid\'s own zip was not removed from '.$logs.', so it is there as well'."\n".'older zips were not removed: '.$logs.' is reached through a link', true),
	array(is_file((string)$zip), $why, is_file($work.'/real-logs/canarytower-diagnostics-20260102-1000.zip')), 'in a /boot/logs reached through a link nothing is removed, and that is said');
unlink($logs);
rename($work.'/real-logs', $logs);
// A place for the zips that can't be made.
exec('rm -rf '.escapeshellarg($logs));
symlink('/dev/null', $logs);
list($zip, $why) = $bundle('no-logs', false, false);
unlink($logs);
same(array(null, $logs.' could not be made'), array($zip, $why), 'no folder for the zip: no zip, and why');

// From a terminal: the script prints the rewritten files and the zip's path, and the zip holds no name either.
$docroot = getenv('ZFSM_TEST_DOCROOT');
if (!is_string($docroot) || !is_file($docroot.'/plugins/zfs.master/scripts/diagnostics.php')) {
	fwrite(STDERR, "FAILED: the script needs ZFSM_TEST_DOCROOT with the plugin, as run_http_inventory_tests.sh sets it\n");
	exit(1);
}
$script = $docroot.'/plugins/zfs.master/scripts/diagnostics.php';
file_put_contents('/var/log/syslog', "Jan  2 10:00:00 CanaryTower zfs.master[41]: ".implode("\nJan  2 10:00:01 CanaryTower zfs.master[41]: ", array_map('zfsmSafeText', $log_lines))."\n");
// Unraid's display settings: a time and a theme written by hand, and a setting the plugin does not use.
putenv('ZFSM_TEST_DISPLAY='.json_encode(array('date' => '%A, %d.%m.%Y', 'time' => 'CanaryClock %R', 'number' => ', ', 'theme' => 'canarytheme', 'background' => 'CanaryBackground.png')));
$clear_logs();
// Debug Log on, with a line of its own that names a dataset of a pool since exported: the run learns that pool from it, and adds
// no debug line of its own. In this test's container only, like /var/log/syslog above.
@mkdir('/boot/config/plugins/zfs.master', 0700, true);
file_put_contents('/boot/config/plugins/zfs.master/zfs.master.cfg', "[general]\ndebug_log=\"1\"\n");
// The second line's command failed: the word it names is no pool, so it is a token like any other.
$debug_line = "2026-01-02 10:00:02 debug [41] exit 0 in 0.200 s: zfs destroy -r gonepool/private\n2026-01-02 10:00:03 debug [41] exit 1 in 0.100 s: zfs rename tank/a CanaryTyped/docs\n";
file_put_contents('/var/log/zfs.master.debug.log', $debug_line);
// The sending side's commands as runProcess logs them: the key's folder on the flash drive and its RAM copy are the plugin's own paths.
// Digits only in their random parts: the second net makes a token of a word of hex letters, as of any word the plugin does not use.
$GLOBALS['zfsm_root'] = '';
$GLOBALS['zfsm_debug'] = true;
$copy = '/var/run/zfs.master.replica-send/ssh-012345678901';
zfsmDebugCommand('/usr/bin/ssh-keygen', array('-q', '-t', 'ed25519', '-N', '', '-C', 'zfs.master@tower', '-f', '/boot/config/plugins/zfs.master/ssh/new-01234567'), 'exit 0', microtime(true));
zfsmDebugCommand('/usr/bin/ssh', zfsmReplicaSshArgs(array('host' => '203.0.113.9', 'port' => 2222), array('key' => $copy.'/id_ed25519', 'known_hosts' => $copy.'/known_hosts'), 'hello'), 'exit 255', microtime(true));
zfsmScheduleCommandWrong(array('id' => '01234567', 'before' => 'echo CanaryPrinted'), 'before');
unset($GLOBALS['zfsm_debug']);
$GLOBALS['zfsm_root'] = $test_root;
$debug_line = file_get_contents('/var/log/zfs.master.debug.log');
// The older log's last line cut short, as a full /var/log leaves it: its success must not prove the pool the newer log's first line names.
file_put_contents('/var/log/zfs.master.log.1', '2026-01-02 10:00:00 notice [41] Replication of tank/a@b to tank/x finished (in fu');
file_put_contents('/var/log/zfs.master.log', "2026-01-02 10:00:01 error [41] Replication of tank/a to canaryjoin/x not started: The copy goes inside canaryjoin/x, which doesn?t exist\n");
register_shutdown_function(function() { foreach (array('/var/log/zfs.master.debug.log', '/var/log/zfs.master.log', '/var/log/zfs.master.log.1') as $file) @unlink($file); @unlink('/boot/config/plugins/zfs.master/zfs.master.cfg'); });
$run = function($options, $arguments = '', $at = null) use ($docroot) {
	$at = $at ?? $docroot;
	exec('ZFSM_TEST_DOCROOT='.escapeshellarg($at).' ZFSM_TEST_DIAG_LOGS=/boot/logs '.escapeshellarg(PHP_BINARY).' -n '.$options.' '.escapeshellarg($at.'/plugins/zfs.master/scripts/diagnostics.php').' '.$arguments.' 2>&1', $printed, $code);
	return array($code, implode("\n", $printed));
};
// A server's time zone, as Unraid's PHP sets it.
list($code, $printed) = $run('-ddate.timezone=Australia/Perth');
same(array(0, false), array($code, stripos($printed, 'canary')), 'the script ends well and prints no name: '.$printed);
has("zfs/timings.txt\tok\t", $printed, 'it prints each file\'s result');
has("\nFINDINGS (", $printed, 'the summary');
same(1, preg_match('~\n\nDiagnostics zip: (/boot/logs/zfs\.master-diagnostics-\d{8}-\d{6}\.zip)$~D', $printed, $said), 'and last the zip\'s path: '.$printed);
$made[] = $said[1];
exec('unzip -q '.escapeshellarg($said[1]).' -d '.escapeshellarg($work.'/from-script').' 2>&1', $unzipped, $code);
same(array(0, array(), true), array($code, $leaks($ours($work.'/from-script')), is_file($work.'/from-script/unraid/canarytower-diagnostics-20260102-1000.zip')), 'the script\'s zip unpacks, holds no name, and has Unraid\'s zip: '.implode(' ', $unzipped));
has('Rewrite of tank/name-', file_get_contents($work.'/from-script/plugin/log.txt'), 'the system log\'s lines are in it, rewritten');
$script_summary = file_get_contents($work.'/from-script/summary.txt');
same(false, strpos($script_summary, 'lock is held'), 'the run\'s own lock is no finding: '.$script_summary);
same(1, preg_match('~^ZFS Master NG diagnostics, \d{4}-\d\d-\d\d \d\d:\d\d:\d\d \+08:00\n~', $script_summary), 'the summary\'s time keeps its zone: '.$script_summary);
has("/diagnostics/run.lock: held (this run)\n", file_get_contents($work.'/from-script/plugin/jobs.txt'), 'the run\'s lock is held, by the run');
same(array(1, $debug_line), array(preg_match('~ s: zfs destroy -r gonepool/name-[0-9a-f]{8}$~m', file_get_contents($work.'/from-script/plugin/log.txt')), file_get_contents('/var/log/zfs.master.debug.log')),
	'a pool a debug line names is learned, so all its dataset\'s name is a token; and the run wrote no debug line of its own');
$script_log = file_get_contents($work.'/from-script/plugin/log.txt');
same(array(1, 1, false), array(preg_match('~ s: ssh-keygen .* -f /boot/config/plugins/zfs\.master/ssh/new-01234567$~m', $script_log),
	preg_match('~ s: ssh -F none -T -i '.preg_quote($copy, '~').'/id_ed25519 .*UserKnownHostsFile='.preg_quote($copy, '~').'/known_hosts ~m', $script_log), strpos($script_log, '203.0.113.9')),
	'the sending side\'s key paths stay as they are in a debug line, and the address it asks does not: '.implode(' | ', preg_grep('/ s: ssh/', explode("\n", $script_log))));
same(1, preg_match('~ Schedule 01234567: its Before command ended in \d+\.\d{3} s: exit 0$~m', $script_log), 'a schedule\'s command has its result in one, never its text');
has("== display settings the plugin uses\ndate=%A, %d.%m.%Y\ntime=(not shown: not in the shape of Unraid's choices)\nnumber=, \nscale=(not set)\ntheme=(not shown: not in the shape of Unraid's choices)\n\n",
	file_get_contents($work.'/from-script/unraid/context.txt'), 'only the display settings the plugin uses, and none written by hand');
same(array(), glob('/tmp/zfs.master-diag.*'), 'the work folder is removed');
$clear_logs();
list($code, $printed) = $run('', '--no-unraid');
same(array(0, 1), array($code, preg_match('~\nDiagnostics zip: (\S+)$~D', $printed, $said)), 'the script ends well with --no-unraid: '.$printed);
$made[] = $said[1];
exec('unzip -q '.escapeshellarg($said[1]).' -d '.escapeshellarg($work.'/without-unraid'));
same(array("Unraid's own diagnostics were not asked for.\n", array()), array(file_get_contents($work.'/without-unraid/unraid/diagnostics.txt'), glob($work.'/without-unraid/unraid/*.zip')), '--no-unraid leaves Unraid\'s script unrun');
$clear_logs();
// A file the owner added to an installed release, and a PHP error in it: the file's words are not the plugin's, so its name is a token.
$added = $work.'/added';
mkdir($added.'/webGui/include', 0700, true);
mkdir($added.'/plugins');
foreach (array('Helpers.php', 'publish.php') as $file) symlink(realpath($docroot.'/webGui/include/'.$file), $added.'/webGui/include/'.$file);
exec('cp -R '.escapeshellarg($docroot.'/plugins/zfs.master/.').' '.escapeshellarg($added.'/plugins/zfs.master'), $copied, $code);
same(0, $code, 'the plugin is copied: '.implode(' ', $copied));
$sums = '';
foreach (zfsmDiagFilesUnder($added.'/plugins/zfs.master') as $file) $sums .= md5_file($added.'/plugins/zfs.master/'.$file).'  '.$file."\n";
file_put_contents($added.'/plugins/zfs.master/manifest.md5', $sums);
file_put_contents($added.'/plugins/zfs.master/include/CanaryAdded.php', "<?php\nclass CanaryAdded {}\n");
file_put_contents('/var/log/phplog', "[02-Jan-2026] PHP Warning: x in /usr/local/emhttp/plugins/zfs.master/include/CanaryAdded.php on line 2\n");
list($code, $printed) = $run('', '--no-unraid', $added);
unlink('/var/log/phplog');
same(array(0, false, 1), array($code, stripos($printed, 'canary'), preg_match('~\nDiagnostics zip: (\S+)$~D', $printed, $said)), 'the script ends well and prints no name of an added file: '.$printed);
$made[] = $said[1];
exec('unzip -q '.escapeshellarg($said[1]).' -d '.escapeshellarg($work.'/from-added'));
$from_added = $ours($work.'/from-added');
same(array(array(), 1, 1), array($leaks($from_added), preg_match('~^not in the release: include/name-[0-9a-f]{8,}\.php$~m', $from_added['plugin/install.txt']),
	preg_match('~^\[02-Jan-2026\] PHP Warning: x in /usr/local/emhttp/plugins/zfs\.master/include/name-[0-9a-f]{8,} on line 2$~m', $from_added['plugin/php-errors.txt'])),
	'an added file is a token in the file check and in a PHP error, and is nowhere else: '.$from_added['plugin/install.txt'].$from_added['plugin/php-errors.txt']);
$clear_logs();
// Text that can't be searched (PCRE gives up at once): the script shows no file and makes no zip, and says why.
list($code, $printed) = $run('-d pcre.jit=0 -d pcre.backtrack_limit=1', '--no-unraid');
same(array(1, false, array()), array($code, strpos($printed, "file\tresult\tseconds"), glob('/boot/logs/zfs.master-*')), 'a rewrite that fails shows no file and makes no zip: '.substr($printed, 0, 400));
has('The names in the files could not all be replaced', $printed, 'and says so');
$clear_logs();
// A run held in its slow zpool status: by then its work folder is made and locked, which the folder alone does not show.
$slow_run = function($name) use ($script, $work) {
	putenv('ZFSM_TEST_ZPOOL_STATUS_SLOW=1');
	putenv('ZFSM_TEST_ZPOOL_STATUS_STARTED='.$work.'/'.$name.'.started');
	$going = proc_open(array(PHP_BINARY, '-n', $script, '--no-unraid'), array(1 => array('file', $work.'/'.$name.'.out', 'w'), 2 => array('file', $work.'/'.$name.'.out', 'a')), $pipes);
	putenv('ZFSM_TEST_ZPOOL_STATUS_SLOW');
	putenv('ZFSM_TEST_ZPOOL_STATUS_STARTED');
	for ($waited = 0; $waited < 200 && !is_file($work.'/'.$name.'.started'); $waited++) usleep(50000);
	same(true, is_file($work.'/'.$name.'.started'), 'the run reached its collectors before its work folder is touched');
	return $going;
};
// The work folder goes under the run: the script rewrites, shows and packs nothing.
$going = $slow_run('vanished');
exec('rm -rf /tmp/zfs.master-diag.*');
do {
	usleep(100000);
	$status = proc_get_status($going);
} while ($status['running']);
proc_close($going);
$printed = file_get_contents($work.'/vanished.out');
same(array(1, false, array(), array()), array($status['exitcode'], strpos($printed, "file\tresult\tseconds"), glob('/boot/logs/zfs.master-*'), glob('/tmp/zfs.master-diag.*')), 'a run whose work folder went under it rewrites, shows and packs nothing, and leaves no work folder: '.substr($printed, 0, 600));
has('The work folder changed under the run, so nothing was rewritten, shown or packed', $printed, 'and says so');
// A folder put in place of the run's under it: the run leaves it as it is, and says so.
$going = $slow_run('swapped');
$swapped = (string)(glob('/tmp/zfs.master-diag.*')[0] ?? '');
same(true, $swapped !== '', 'the run made its work folder');
exec('rm -rf '.escapeshellarg($swapped));
mkdir($swapped, 0700);
file_put_contents($swapped.'/theirs', 'not the run\'s');
while (proc_get_status($going)['running']) usleep(100000);
proc_close($going);
same(array(true, array('.', '..', 'theirs')), array(strpos((string)file_get_contents($work.'/swapped.out'), "The work folder is not this run's any more, so it was left as it is: $swapped") !== false, scandir($swapped)),
	'a folder put in place of the run\'s gets nothing of the run\'s, is left as it is, and the run says so: '.substr((string)file_get_contents($work.'/swapped.out'), 0, 300));
exec('rm -rf '.escapeshellarg($swapped));
unlink('/var/log/syslog');
$clear_logs();

echo "diagnostics bundle tests passed\n";
