<?php
// Replicate once to a ZFS host: the fake ssh (fixtures/fake_ssh) runs each line in a real sh on the host's own id, sudo and zfs, which
// pass to the fake zfs's pool (ZFSM_TEST_REPL_DIR), as a host sending to itself would.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

function publish($channel, $message) {}

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$work = sys_get_temp_dir().'/zfsm-replicate-host-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/pool', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
mkdir($work.'/docroot/plugins/dynamix/scripts', 0755, true);
copy(__DIR__.'/fixtures/unraid/notify', $work.'/docroot/plugins/dynamix/scripts/notify');
chmod($work.'/docroot/plugins/dynamix/scripts/notify', 0755);
$GLOBALS['docroot'] = $work.'/docroot';
putenv('ZFSM_TEST_NOTIFY_LOG='.$work.'/notify.log');
putenv('ZFSM_TEST_NOTIFY_DETAIL_LOG='.$work.'/notify-detail.log');
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$names = function($dataset, $types) { return array_column(zfsmReplicaMarks($dataset, $types) ?? array(), 'name'); };
$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/vol\tvolume", "tank/enc\tfilesystem", "backup\tfilesystem"));
$pool('marks', array("tank/data@a\t11\t10", "tank/data@b\t12\t20", "tank/vol@v\t31\t30", "tank/enc@e\t41\t40"));
$pool('props', array("tank/enc\tencryption\taes-256-gcm"));
$pool('holds', array());
$cfg = array('snap_prefix' => 'repl-', 'snap_pattern' => 'YmdHis', 'snap_utc' => 1);

// This server's tools, and the host's: its id, sudo and zfs, whose version it says and whose other commands go to the fake pool.
// ZFSM_TEST_HOST_REFUSE names a property the user's zfs allow lacks: its receive warns of that -o and exits 0, as OpenZFS 2.4.4 does.
mkdir($work.'/bin', 0700);
foreach (array('zfs', 'zpool') as $fake) copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
mkdir($work.'/hostbin');
$host_tool = function($name, $body) use ($work) {
	file_put_contents($work.'/hostbin/'.$name, "#!/bin/sh\n".$body);
	chmod($work.'/hostbin/'.$name, 0755);
};
$host_tool('id', "echo \"\${ZFSM_TEST_HOST_UID:-1000}\"\n");
// sudo warns of itself on each run: of a host whose name /etc/hosts lacks and, as sudo 1.9.13 says it, of a bad file in /etc/sudoers.d.
$host_tool('sudo', "[ \"\$1\" = -n ] || exit 2\nshift\n[ -n \"\${ZFSM_TEST_HOST_SUDO:-}\" ] || { echo 'sudo: a password is required' >&2; exit 1; }\n"
	."printf '%s\\n' 'sudo: unable to resolve host box: Name or service not known' '/etc/sudoers.d/zbad:1:9: syntax error' 'this is not a rule' '        ^~~' >&2\nexec \"\$@\"\n");
// ZFSM_TEST_HOST_LIST_FAIL: each zfs list there fails, as on a pool with an I/O error; ZFSM_TEST_HOST_HOLDER_FAIL: each read of a holder's mark.
$host_tool('zfs', "[ \"\$*\" = version ] && { printf 'zfs-2.2.6-1\\nzfs-kmod-2.2.6-1\\n'; exit 0; }\n"
	."[ \"\$1\" = list ] && [ -n \"\${ZFSM_TEST_HOST_LIST_FAIL:-}\" ] && { eval \"d=\\\${\$#}\"; printf \"cannot open '%s': Input/output error\\n\" \"\$d\" >&2; exit 1; }\n"
	."[ \"\$1\" = get ] && [ \"\$6\" = zfs.master:holder ] && [ -n \"\${ZFSM_TEST_HOST_HOLDER_FAIL:-}\" ] && { eval \"d=\\\${\$#}\"; printf \"cannot open '%s': Input/output error\\n\" \"\$d\" >&2; exit 1; }\n"
	."if [ \"\$1\" = receive ] && [ -n \"\${ZFSM_TEST_HOST_REFUSE:-}\" ]; then\n"
	."\tn=\$#; o=\n\twhile [ \"\$n\" -gt 0 ]; do a=\$1; shift; n=\$((n - 1))\n"
	."\t\tif [ \"\$a\" = -o ]; then o=1; continue; fi\n"
	."\t\tif [ -n \"\$o\" ]; then o=; case \"\$a\" in \"\$ZFSM_TEST_HOST_REFUSE\"=*) continue ;; esac; set -- \"\$@\" -o \"\$a\"; continue; fi\n"
	."\t\tset -- \"\$@\" \"\$a\"; last=\$a\n\tdone\n"
	."\tprintf 'cannot receive %s property on %s: permission denied\\n' \"\$ZFSM_TEST_HOST_REFUSE\" \"\$last\" >&2\nfi\n"
	."exec \"\$ZFSM_TEST_BIN_DIR/zfs\" \"\$@\"\n");
putenv('ZFSM_TEST_HOST_BIN='.$work.'/hostbin');
putenv('ZFSM_TEST_SSH_LOG='.$work.'/ssh.log');
putenv('ZFSM_TEST_FLASH_KEY='.$work.'/flash/ssh/id_ed25519');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same(true, isset(zfsmReplicaKeyMake()['key']), 'this server has its key, made by the real ssh-keygen');
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), 'this server trusts the server nas');
same('', zfsmReplicaHostAdd('box', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key)), 'and the ZFS host box, as its user backup');
$ssh = function() use ($read, $work) { $lines = $read('ssh.log'); @unlink($work.'/ssh.log'); return $lines; };
// What each line run on box said after the host, its user and its PATH: the zfs commands and their quoting as the host's sh read them.
$ran = function($lines) {
	$at = ' -- 10.0.20.12 '.ZFSM_REPLICA_HOST_PATH;
	return array_values(array_map(function($line) use ($at) { return substr($line, strpos($line, $at) + strlen($at)); }, array_filter($lines, function($line) use ($at) { return strpos($line, $at) !== false; })));
};
$reset = function() use ($work, $ssh) { foreach (array('notify.log', 'notify-detail.log') as $name) @unlink($work.'/'.$name); $ssh(); };

// The dialog offers the servers, then the ZFS hosts, whose copy is a full name; it asks none of them until one is picked.
$preview = zfsmReplicatePreview('tank/data', '', '', $cfg);
same(array(array('nas', 'box'), array('box'), false), array($preview['servers'], $preview['hosts'], isset($preview['servers_error'])), 'servers, then hosts, each by its name');
same(array(), $ssh(), 'and no ssh runs');
file_put_contents($work.'/flash/ssh/hosts.json', '{');
$preview = zfsmReplicatePreview('tank/data', '', '', $cfg);
same(array(array('nas'), array(), zfsmReplicaRemotesUnreadable('hosts')), array($preview['servers'], $preview['hosts'], $preview['servers_error'] ?? null), 'a hosts.json that is no list says so, and the servers stay');
same(zfsmReplicaRemotesUnreadable('hosts'), zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg, 'box')['error'], 'and a host is not "no such name" then');
unlink($work.'/flash/ssh/hosts.json');
same('', zfsmReplicaHostAdd('box', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key)), 'box added again');
same('No server or host here is named gone', zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg, 'gone')['error'], 'a name in neither list');
$servers = file_get_contents($work.'/flash/ssh/remotes.json');
file_put_contents($work.'/flash/ssh/remotes.json', '{');
same(array('box', 'backup'), array_values(array_intersect_key(zfsmReplicaRemoteNamed('box'), array('name' => 1, 'user' => 1))), 'a remotes.json that is no list still leaves box reachable');
same(zfsmReplicaRemotesUnreadable(), zfsmReplicaRemoteNamed('nas'), 'and a server it may hold is not "no such name"');
file_put_contents($work.'/flash/ssh/remotes.json', $servers);

// What Copy goes to takes there: a dataset inside one that exists, by its full name; the dataset's own name is no reason to refuse it.
putenv('ZFSM_TEST_HOST_UID=0');
same('The copy goes inside nope on server box, which doesn\'t exist', zfsmReplicatePreview('tank/data', 'b', 'nope/data', $cfg, 'box')['error'], 'a copy inside a dataset box lacks');
same('The copy needs a dataset name inside a pool, such as backup/data', zfsmReplicatePreview('tank/data', 'b', 'data', $cfg, 'box')['error'], 'a name with no pool');
putenv('ZFSM_TEST_HOST_LIST_FAIL=1');
same('Whether backup on server box exists could not be read: cannot open \'backup\': Input/output error', zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg, 'box')['error'], 'a dataset there that can\'t be read is not "missing"');
putenv('ZFSM_TEST_HOST_LIST_FAIL');
same('tank/data on server box already holds tank/data@b', zfsmReplicatePreview('tank/data', 'b', 'tank/data', $cfg, 'box')['error'], 'the dataset\'s own name on another machine is read there, not refused here');
$ssh();
$preview = zfsmReplicatePreview('tank/data', 'b', 'backup/host copy', $cfg, 'box');
same(array(true, 'full', 'backup/host copy', 'box', null), array($preview['can_proceed'], $preview['mode'] ?? $preview['error'], $preview['dest'] ?? null, $preview['server'], $preview['area']), 'a new copy there is a full send, with no area');
same(array("'list' '-H' '-o' 'name,type' 'backup'", "'list' '-H' '-o' 'name,type' 'backup/host copy'"), array_map(function($line) { return substr($line, 4); }, $ran($ssh())),
	'box is asked by zfs itself, as root, each argument quoted whole');

// A host with no zfs, one for folders alone, takes no copy to a dataset, and is told why; it is asked of zfs alone, never rsync.
rename($work.'/hostbin/zfs', $work.'/zfs-off');
// A fake answers as sh does with none there: without one, a zfs of this machine's own would run.
$host_tool('zfs', "echo 'sh: 1: zfs: not found' >&2\nexit 127\n");
$no_zfs = 'box has no zfs that backup can run (sh: 1: zfs: not found); copies to datasets need OpenZFS 2.0 or later';
same($no_zfs, zfsmReplicatePreview('tank/data', 'b', 'backup/host copy', $cfg, 'box')['error'], 'the dialog says box has no zfs');
same(1, zfsmRunReplicate('tank/data', 'b', 'backup/host copy', null, false, 'box'), 'and a run to box fails');
same(array('warning: Replication of tank/data to backup/host copy on server box not started: '.$no_zfs), $read('notify-detail.log'), 'and says so');
same(array(), preg_grep('/rsync/', $ssh()), 'rsync is not asked of');
same(array(), glob(zfsmJobDir('replica-send').'/ssh-*'), 'and no connection or key copy stays');
rename($work.'/zfs-off', $work.'/hostbin/zfs');

// A first run as root sends in full; the copy is read-only and unmounted, and the bookmark names box.
$reset();
same(0, zfsmRunReplicate('tank/data', 'b', 'backup/host copy', null, false, 'box'), 'a run to box');
$lines = $ssh();
same(array("zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/host copy'"), array_values(preg_grep('/^zfs .receive/', $ran($lines))), 'its receive runs zfs there, as here, with no checker');
same(array('backup/host copy@b'), $names('backup/host copy', 'snapshot'), 'the copy holds b');
same(array('readonly' => 'on', 'canmount' => 'noauto'), array_combine(array('readonly', 'canmount'), array_map(function($p) { return trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $p, 'backup/host copy'))['output']); }, array('readonly', 'canmount'))), 'read-only and unmounted');
same(array('tank/data#'.zfsmReplicaBookmarkPrefix('box@backup/host copy').'b'), $names('tank/data', 'bookmark'), 'and the dataset a bookmark for box\'s copy');
same(array('normal: Replication of tank/data@b to backup/host copy on server box finished (in full).'), $read('notify-detail.log'), 'the notification names box as a server');
same(array('server' => 'box', 'dest' => 'backup/host copy'), zfsmReplicaLastDestination(zfsmReplicaMarks('tank/data')), 'and the dialog offers that copy next');
$target = zfsmReplicaTargetOpen('box');
same("ssh 10.0.20.12 zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/host copy'", zfsmReplicaTargetReceiveText($target, array('dest' => 'backup/host copy', 'holder' => false, 'type' => 'filesystem', 'how' => '', 'raw' => false, 'origin' => null, 'restart' => false)),
	'the log shows the line box ran, after its PATH');
zfsmReplicaDisconnect($target);

// Through sudo, the next run sends the changes, and the note of its snapshot arrives whole: quotes, a line break and all.
$reset();
putenv('ZFSM_TEST_HOST_UID=1000');
putenv('ZFSM_TEST_HOST_SUDO=1');
runProcess('zfs', array('snapshot', 'tank/data@c'));
$note = "It's the \"weekly\" one\nkept off site, ü";
same(array(), zfsmSnapshotNoteSet('tank/data@c', $note)['failed'], 'c has a note');
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/host copy', null, false, 'box'), 'the next run, as backup through sudo');
$lines = $ran($ssh());
same(array("sudo -n zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/host copy'"), array_values(preg_grep('/^sudo -n zfs .receive/', $lines)), 'its receive goes through sudo -n');
same(array('normal: Replication of tank/data@c to backup/host copy on server box finished (changes since b).'), $read('notify-detail.log'), 'it sends only the changes since b');
same(array('backup/host copy@c' => $note), zfsmSnapshotNotes('backup/host copy', false), 'and the copy\'s c has the note as written');

// Without sudo, on zfs allow that lacks canmount: zfs receive only warns, so the run reads the copy back and says what to run there.
$reset();
putenv('ZFSM_TEST_HOST_SUDO');
putenv('ZFSM_TEST_HOST_REFUSE=canmount');
same(0, zfsmRunReplicate('tank/data', 'c', 'backup/allowed', null, false, 'box'), 'a run as backup on zfs allow');
putenv('ZFSM_TEST_HOST_REFUSE');
same(array('backup/allowed@c'), $names('backup/allowed', 'snapshot'), 'the copy landed');
same(array('warning: Replication of tank/data@c to backup/allowed on server box finished (in full). backup/allowed on server box did not get canmount=noauto, which its user may not set there: '
	.'on the host run zfs allow backup canmount backup, then zfs set canmount=noauto backup/allowed.'), $read('notify-detail.log'), 'and the notification says what its user may not set, and what to run');
same(true, in_array('tank/data#'.zfsmReplicaBookmarkPrefix('box@backup/allowed').'c', $names('tank/data', 'bookmark'), true), 'its bookmark is made, as the copy holds c');
$reset();
putenv('ZFSM_TEST_HOST_REFUSE=zfs.master:raw');
same(0, zfsmRunReplicate('tank/enc', 'e', 'backup/enc copy', null, false, 'box', null, null, array('decrypt' => true)), 'an encrypted dataset sent decrypted, on zfs allow without userprop');
putenv('ZFSM_TEST_HOST_REFUSE');
same(array('warning: Replication of tank/enc@e to backup/enc copy on server box finished (in full). backup/enc copy on server box did not get zfs.master:raw=off, which its user may not set there: '
	.'on the host run zfs allow backup userprop backup, then zfs set zfs.master:raw=off \'backup/enc copy\'.'), $read('notify-detail.log'), 'the copy lacks the mark of a decrypted copy, and the run says so, its name typed as sh reads it');
$reset();
same(0, zfsmRunReplicate('tank/vol', 'v', 'backup/vol', null, false, 'box'), 'a volume\'s copy, with every setting taken');
same(array('normal: Replication of tank/vol@v to backup/vol on server box finished (in full).'), $read('notify-detail.log'), 'is read back as a volume: volmode, not canmount');

// The read back that fails, as on a copy gone since: the run says so, as it can't tell.
$target = zfsmReplicaTargetOpen('box');
same('Whether backup/gone on server box got readonly=on, canmount=noauto could not be read: cannot open \'backup/gone\': dataset does not exist',
	zfsmReplicaHostHeld($target, array('dest' => 'backup/gone', 'type' => 'filesystem', 'how' => '', 'raw' => false)), 'a read that fails says why');
putenv('ZFSM_TEST_HOST_SAYS=fish: Unknown command');
same(false, zfsmReplicaHostZstd($target), 'a host whose shell no longer runs the line has no zstd');
putenv('ZFSM_TEST_HOST_SAYS');
zfsmReplicaDisconnect($target);

// zstd: the stream goes through this server's zstd and the host's, which its shell finds.
$zstd = trim((string)shell_exec('command -v zstd'));
same(true, $zstd !== '', 'zstd is installed, as tests/ci_php.sh installs it');
symlink($zstd, $work.'/bin/zstd');
$reset();
runProcess('zfs', array('snapshot', 'tank/data@d'));
same(0, zfsmRunReplicate('tank/data', 'd', 'backup/host copy', null, false, 'box'), 'a run with zstd at both ends');
same(array("zstd -d -q -c | zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/host copy'"), array_values(preg_grep("/'receive' /", $ran($ssh()))), 'box reads it through zstd -d');
same(array('backup/host copy@b', 'backup/host copy@c', 'backup/host copy@d'), $names('backup/host copy', 'snapshot'), 'and the copy holds d');

// A copy below a decrypted copy inherits its mark: only the copy's own counts, as the next run reads it (zfsmReplicaTargetCrypt).
$reset();
$pool('datasets', array_merge($read('pool/datasets'), array("backup/dec\tfilesystem")));
$pool('props', array_merge($read('pool/props'), array("backup/dec\tzfs.master:raw\toff")));
putenv('ZFSM_TEST_HOST_REFUSE=zfs.master:raw');
same(0, zfsmRunReplicate('tank/enc', 'e', 'backup/dec/child', null, false, 'box', null, null, array('decrypt' => true)), 'a decrypted copy below another, on zfs allow without userprop');
putenv('ZFSM_TEST_HOST_REFUSE');
same(1, preg_match('/^warning: .* backup\/dec\/child on server box did not get zfs\.master:raw=off, /', implode('', $read('notify-detail.log'))), 'the run says it lacks its own mark: '.implode('', $read('notify-detail.log')));

// A repeat to box: saved with its full name there, its first run started as Replicate starts one (the php here only says it started).
// Settings' files and Unraid's crontab rebuild go under the test's own root.
$GLOBALS['zfsm_root'] = $work.'/root';
foreach (array('/boot/config/plugins/zfs.master', '/usr/local/sbin', '/var/log') as $dir) mkdir($work.'/root'.$dir, 0700, true);
file_put_contents($work.'/root/usr/local/sbin/update_cron', "#!/bin/sh\n");
chmod($work.'/root/usr/local/sbin/update_cron', 0755);
$reset();
putenv('ZFSM_TEST_HOST_UID=0');
file_put_contents($work.'/php', "#!/bin/sh\nprintf '%s\\n' \"\$*\" > ".escapeshellarg($work.'/started.log')."\necho started\n");
chmod($work.'/php', 0755);
$GLOBALS['zfsm_php'] = $work.'/php';
$t = 1800000000;
$added = zfsmScheduleAdd('tank/data', '', 'backup/rep', 'box', 'hourly', '', array(), 1, $cfg, null, array(), $t - 1770);
unset($GLOBALS['zfsm_php']);
$job = array_values(zfsmScheduleRead()['valid'])[0] ?? array();
same(array(array(), 'box', 'backup/rep', 1), array($added['failed'], $job['server'] ?? null, $job['dest'] ?? null, $job['keep'] ?? null), 'a repeat to box is saved, its copy named in full');
same(1, preg_match('/ tank\/data repl-[0-9]+ backup\/rep new box 0 /', implode('', $read('started.log'))), 'and its first run started: '.implode('', $read('started.log')));
$sent = function($k) use ($cfg, $t) { return zfsmNewSnapshotName($cfg, $t + 3600 * $k); };
$copy = function() use ($names) { return array_map(function($name) { return substr($name, strlen('backup/rep@')); }, $names('backup/rep', 'snapshot')); };
$has = function($k) use ($names, $sent) { return in_array('tank/data@'.$sent($k), $names('tank/data', 'snapshot'), true); };
$log = function() { return (string)@file_get_contents(zfsmLogFile()); };

// Keep removes a snapshot from the copy on box first, then from the dataset: by guid, through the same zfs line a run uses.
$reset();
same(array(0, 0), array(zfsmScheduleRun($job['id'], $cfg, $t), zfsmScheduleRun($job['id'], $cfg, $t + 3600)), 'two runs to box');
same(array(array($sent(1)), false, true), array($copy(), $has(0), $has(1)), 'Keep 1 leaves the newest on both');
same(array("zfs 'list' '-H' '-p' '-d' '1' '-t' 'snapshot' '-o' 'name,guid,createtxg,creation,userrefs,clones,zfs.master:schedule' '-s' 'createtxg' 'backup/rep'",
	"zfs 'get' '-H' '-p' '-o' 'value' 'guid' 'backup/rep@".$sent(0)."'", "zfs 'destroy' 'backup/rep@".$sent(0)."'"), array_values(preg_grep("/'(destroy|guid)' |zfs\.master:schedule' /", $ran($ssh()))),
	'box lists the copy\'s snapshots, then destroys the twin after reading its guid');
same(1, substr_count($log(), 'Removed backup/rep@'.$sent(0).' on server box (not among the newest 1 its schedule keeps)'), 'the log names box');
$pool('holds', array('backup/rep@'.$sent(1)."\tmine"));
$reset();
same(0, zfsmScheduleRun($job['id'], $cfg, $t + 7200), 'a run while the twin on box is held');
same(array(array($sent(1), $sent(2)), true, array()), array($copy(), $has(1), $read('notify-detail.log')), 'the held twin stays, and its source with it, as Keep leaves held ones: nothing is notified');
$pool('holds', array());

// Copy Keeps on box's copy: the dataset keeps by its Keep alone, the copy by its own rules, sparing the one just sent.
same(array('saved' => true, 'why' => ''), zfsmScheduleRepeatChange($job['id'], zfsmScheduleWhen($job), 'hourly', '', '', 1, 1, $cfg), 'Edit gives it Copy Keeps 1');
same(0, zfsmScheduleRun($job['id'], $cfg, $t + 10800), 'the next run');
same(array(array($sent(3)), false, false, true), array($copy(), $has(1), $has(2), $has(3)), 'box keeps the one just sent, the dataset its newest');
same(1, substr_count($log(), 'Removed backup/rep@'.$sent(1).' on server box (not among the newest 1 its schedule keeps in the copy)'), 'each removal on box says why');

// A copy on box that can't be read keeps every snapshot of the dataset that may have a twin there.
same(array('saved' => true, 'why' => ''), zfsmScheduleRepeatChange($job['id'], zfsmScheduleWhen($job), 'hourly', '', '', 1, null, $cfg), 'Copy Keeps emptied');
$reset();
putenv('ZFSM_TEST_KEEP_LIST_FAIL=backup/rep');
same(0, zfsmScheduleRun($job['id'], $cfg, $t + 14400), 'a run whose list of the copy on box fails');
putenv('ZFSM_TEST_KEEP_LIST_FAIL');
same(array(array($sent(3), $sent(4)), true), array($copy(), $has(3)), 'nothing goes');
same(1, preg_match('/^warning: .*Keep could not read the snapshots of backup\/rep on server box/', implode('', $read('notify-detail.log'))), 'and the run says so: '.implode('', $read('notify-detail.log')));

// Copies under a dataset on box (Schedules): Save takes Copy Under there by its full name, and Copy Keeps, which a server with ZFS Master
// NG refuses; it asks box nothing.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/cu\tfilesystem", "tank/cu/kid\tfilesystem")));
$reset();
// A minute to read the datasets: on a busy machine the fake zfs is slower than a page's limit.
$dialog = function($zdataset, $copies) use ($cfg) {
	return zfsmScheduleDialogSave($zdataset, array('every' => 'default', 'time' => '', 'days' => '', 'keep' => 0),
		$copies + array('every' => 'hourly', 'time' => '', 'days' => '', 'keep' => 1, 'copy_keeps' => null, 'under' => 'backup/cu', 'server' => 'box'), $cfg, 60);
};
$own = function($zdataset) { foreach (zfsmScheduleRead()['valid'] as $job) if ($job['dataset'] === $zdataset && zfsmScheduleCopiesUnder($job)) return $job; return null; };
same(array('Nothing was saved: Replication: under Copy Under, name a dataset on box by its full name, such as backup',
	'Nothing was saved: Replication: leave Snapshots to keep in the copy empty: what a copy on a server with ZFS Master NG keeps, its Keep Replicas decides'),
	array($dialog('tank/cu/kid', array('under' => '2026/cu'))['why'], $dialog('tank/cu/kid', array('server' => 'nas', 'copy_keeps' => 1))['why']), 'a name no pool there takes, and Copy Keeps for nas');
same(null, $own('tank/cu/kid'), 'and nothing is saved');
$saved = $dialog('tank/cu/kid', array('copy_keeps' => 1));
same(array('dest' => 'backup/cu/', 'server' => 'box', 'copy_keeps' => 1), array_intersect_key($own('tank/cu/kid') ?? array(), array_flip(array('dest', 'server', 'copy_keeps'))), 'saved on box with its Copy Keeps: '.$saved['why']);
same(array(), $ssh(), 'Save asks box nothing');
// A server in neither list, or hosts.json unread, is said so, not that Copy Keeps is for no server; a part saved as it was isn't checked again.
same('Nothing was saved: Replication: No server or host here is named gone', $dialog('tank/cu/kid', array('server' => 'gone', 'copy_keeps' => 1))['why'], 'a server in neither list is named so');
$hosts_json = file_get_contents($work.'/flash/ssh/hosts.json');
file_put_contents($work.'/flash/ssh/hosts.json', '{');
same('Nothing was saved: Replication: '.zfsmReplicaRemotesUnreadable('hosts'), $dialog('tank/cu/kid', array('keep' => 2, 'copy_keeps' => 1))['why'], 'a changed part on box says hosts.json is unread');
$as_saved = array('every' => 'hourly', 'time' => '', 'days' => '', 'keep' => 1, 'copy_keeps' => 1, 'under' => 'backup/cu', 'server' => 'box');
$snapped = zfsmScheduleDialogSave('tank/cu/kid', array('every' => 'hourly', 'time' => '', 'days' => '', 'keep' => 3), $as_saved, $cfg);
file_put_contents($work.'/flash/ssh/hosts.json', $hosts_json);
same(array(true, true), array($snapped['saved'], $dialog('tank/cu/kid', array('copy_keeps' => 1))['saved']), 'a change to Snapshots alone saves, its Replication as saved: '.$snapped['why']);
$shown = zfsmScheduleDialogCopies('tank/cu/kid', zfsmScheduleRead()['valid'], zfsmScheduleCoverRead($cfg, ZFSM_SCHEDULE_COVER_WAIT));
same(array('box', array('nas', 'box'), array('box'), '1', ''), array($shown['server'], $shown['servers'], $shown['hosts'], $shown['copy_keeps'], $shown['skipped']), 'the dialog shows it, the servers then the hosts');
same(array('<option value="nas">nas</option><option value="box" data-host selected>box</option>', '<option value="nas">nas</option><option value="box" data-host>box</option>'),
	array(zfsmReplicaServerOptions('box'), zfsmReplicaServerOptions('')), 'so does Settings\' Server, each host marked');

// Its Copy Under must be on box, as here: a run says so once, and makes nothing there.
$kid = $own('tank/cu/kid')['id'];
$failed = function() use ($read) { return implode('', $read('notify-detail.log')); };
same(1, zfsmScheduleRun($kid, $cfg, $t + 18000), 'a run while box lacks backup/cu');
same(1, preg_match('/^warning: Scheduled copies not made: backup\/cu on server box does not exist, or is a volume: make it there first\. /', $failed()), 'says so: '.$failed());
same(array(), array_values(preg_grep("/'(create|receive)' /", $ran($ssh()))), 'and makes nothing there');
$reset();
putenv('ZFSM_TEST_HOST_LIST_FAIL=1');
same(1, zfsmScheduleRun($kid, $cfg, $t + 18900), 'a run while box can\'t list');
putenv('ZFSM_TEST_HOST_LIST_FAIL');
// Logged, as a second problem in a row is (zfsmScheduleSnapshotTell).
same(1, substr_count($log(), 'Scheduled copies not made: whether backup/cu on server box is there could not be read: cannot open ?backup/cu?: Input/output error'), 'an unread Copy Under is not "missing"');

// Once it is: box makes the levels above the copy as holders, by zfs there, and takes the copy.
$pool('datasets', array_merge($read('pool/datasets'), array("backup/cu\tfilesystem")));
$reset();
same(0, zfsmScheduleRun($kid, $cfg, $t + 21600), 'the run once box has backup/cu');
$lines = $ran($ssh());
same(array("zfs 'create' '-o' 'canmount=off' '-o' 'readonly=on' '-o' 'zfs.master:holder=on' 'backup/cu/tank'", "zfs 'create' '-o' 'canmount=off' '-o' 'readonly=on' '-o' 'zfs.master:holder=on' 'backup/cu/tank/cu'"),
	array_values(preg_grep("/'create' /", $lines)), 'box makes the two holders above it');
same(array(1, array('backup/cu/tank/cu/kid@'.zfsmNewSnapshotName($cfg, $t + 21600)), 'normal: 1 of 1 datasets copied to backup/cu on server box. It works again after 2 run(s) with a problem.'),
	array(count(preg_grep("/'receive' .*'backup\/cu\/tank\/cu\/kid'$/", $lines)), $names('backup/cu/tank/cu/kid', 'snapshot'), $failed()), 'and receives the copy below them, and says it works again');
$box = zfsmReplicaTargetOpen('box');
same(array(true, true, false), array(zfsmReplicaHolder($box, 'backup/cu/tank'), zfsmReplicaHolder($box, 'backup/cu/tank/cu'), zfsmReplicaHolder($box, 'backup/cu/tank/cu/kid')), 'holders read there: the levels, not the copy');
zfsmReplicaDisconnect($box);
$reset();
same(0, zfsmScheduleRun($kid, $cfg, $t + 23400), 'a second run');
same(array(array('backup/cu/tank/cu/kid@'.zfsmNewSnapshotName($cfg, $t + 23400)), 1), array($names('backup/cu/tank/cu/kid', 'snapshot'), count(preg_grep("/^zfs 'destroy' .*'backup\/cu\/tank\/cu\/kid@/", $ran($ssh())))),
	'its Copy Keeps of 1 keeps the newest copy on box, destroyed there, as here');

// tank/cu's own copies, under the same Copy Under: its copy lands over its holder with -F, the copy below stays, the mark is cleared there.
$saved = $dialog('tank/cu', array());
same(true, $saved['saved'], 'tank/cu gets copies on box: '.$saved['why']);
$cu = $own('tank/cu')['id'];
// Many copies below its holder, as Replicate Every Dataset leaves when a pool's own copy comes after its datasets': box lists past 4 KB.
$pool('datasets', array_merge($read('pool/datasets'), array_map(function($i) { return sprintf("backup/cu/tank/cu/c%03d\tfilesystem", $i); }, range(1, 200))));
$holderLines = function() use ($ran, $ssh) { return array_values(preg_grep("/'(receive|inherit)' |name,mounted|encryption/", $ran($ssh()))); };
$read_crypt = "zfs 'get' '-H' '-p' '-o' 'property,value,source' 'encryption,encryptionroot,keystatus,zfs.master:raw' 'backup/cu/tank/cu'";
$read_mounted = "zfs 'list' '-H' '-o' 'name,mounted' '-t' 'filesystem,volume' '-r' 'backup/cu/tank/cu'";
$said = 'backup/cu/tank/cu on server box is an empty dataset that holds the copies below it, and ';
$reset();
putenv('ZFSM_TEST_CRYPT_FAIL=backup/cu/tank/cu');
same(1, zfsmScheduleRun($cu, $cfg, $t + 24300), 'a run of tank/cu while box can\'t read its holder\'s encryption');
putenv('ZFSM_TEST_CRYPT_FAIL');
same(array(array($read_crypt), true), array($holderLines(), strpos($log(), $said.'whether it is encrypted could not be read') !== false), 'is refused, as read on box');
$unread_mark = ', and whether it is an empty dataset that holds the copies below it could not be read: cannot open ?backup/cu/tank/cu?: Input/output error';
putenv('ZFSM_TEST_HOST_HOLDER_FAIL=1');
same(1, zfsmScheduleRun($cu, $cfg, $t + 24600), 'a run while box can\'t read its holder\'s mark');
putenv('ZFSM_TEST_HOST_HOLDER_FAIL');
same(true, strpos($log(), 'backup/cu/tank/cu on server box already exists and holds no snapshot'.$unread_mark) !== false, 'says so, not that it can\'t be updated without destroying it');
$reset();

// Cut off part-way over the holder, its copy carries on: not while a copy below is mounted, which the receive would unmount; then from the token.
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, zfsmScheduleRun($cu, $cfg, $t + 25200), 'a run of tank/cu cut off part-way');
putenv('ZFSM_TEST_SEND_CUT');
same(array($read_crypt, $read_mounted, "zstd -d -q -c | zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-F' '-o' 'canmount=noauto' 'backup/cu/tank/cu'"),
	$holderLines(), 'the holder read on box (not encrypted, none below mounted), received over with -F');
putenv('ZFSM_TEST_HOST_HOLDER_FAIL=1');
same(1, zfsmScheduleRun($cu, $cfg, $t + 25500), 'a run while box can\'t read the mark of the holder it carries on into');
putenv('ZFSM_TEST_HOST_HOLDER_FAIL');
same(true, strpos($log(), 'backup/cu/tank/cu on server box holds a stopped replication'.$unread_mark) !== false, 'says so, and does not carry on without -F');
$reset();
$unmounted = $read('pool/props');
$pool('props', array_merge($unmounted, array("backup/cu/tank/cu/kid\tmounted\tyes")));
same(1, zfsmScheduleRun($cu, $cfg, $t + 26100), 'a run while the copy below it is mounted on box');
same(array(array($read_mounted), true), array($holderLines(), strpos($log(), $said.'backup/cu/tank/cu/kid below it is mounted, which receiving this copy over it would unmount') !== false), 'does not carry on, as read on box');
$pool('props', $unmounted);
$reset();
same(0, zfsmScheduleRun($cu, $cfg, $t + 27000), 'a run once it is not');
same(array($read_mounted, "zstd -d -q -c | zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-F' '-o' 'canmount=noauto' 'backup/cu/tank/cu'", "zfs 'inherit' 'zfs.master:holder' 'backup/cu/tank/cu'",
	"zstd -d -q -c | zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/cu/tank/cu'"), $holderLines(), 'carries on into the holder with -F, clears its mark there, then sends the newer snapshot');
same(array(array('backup/cu/tank/cu@'.zfsmNewSnapshotName($cfg, $t + 27000)), true, 'normal: 1 of 1 datasets copied to backup/cu on server box. It works again after 5 run(s) with a problem.'),
	array($names('backup/cu/tank/cu', 'snapshot'), zfsmDatasetExists('backup/cu/tank/cu/kid'), $failed()), 'the copy landed, keeping what its source keeps, and the one below stays');

// A rename: the copy on box follows it there, as here, and a level box lacks is made a holder first. Its bookmarks take the new names,
// a stopped run's hold too, and a repeat set in Replicate that sends below the copy on box follows it.
$pool('datasets', array_merge($read('pool/datasets'), array("tank/deep9\tfilesystem")));
$hold = function($zdataset, $zdest) use ($cfg, $t) { return $zdataset.'@'.zfsmNewSnapshotName($cfg, $t + 27000)."\t".zfsmKeepHoldTag(zfsmKeepTag('box', $zdest)); };
// The repeat sending into the copy on box, below: its bookmark and a stopped run's hold, named for where it sends. Other tools'
// bookmarks are left as they are.
$kid = 'tank/cu/kid@'.zfsmNewSnapshotName($cfg, $t + 23400);
$pool('marks', array_merge($read('pool/marks'), array("tank/cu#syncoid_box_2026-12-16\t".zfsmReplicaMarks('tank/cu')[0]['guid']."\t1", "tank/cu#zfsm_daily_2026-12-16\t".zfsmReplicaMarks('tank/cu')[0]['guid']."\t2", 'tank/cu/kid#'.zfsmReplicaBookmarkPrefix('box@backup/cu/tank/cu/x').zfsmNewSnapshotName($cfg, $t + 23400)."\t".zfsmReplicaMarks('tank/cu/kid')[0]['guid']."\t1")));
$pool('holds', array($hold('tank/cu', 'backup/cu/tank/cu'), $kid."\t".zfsmKeepHoldTag(zfsmKeepTag('box', 'backup/cu/tank/cu/x'))));
// tank/deep9's own copies due on box, so the level is read for encryption there; this server's own backup/cu/tank/cu, sent on, is no reason
// to keep box's copy of that name.
$saved = $dialog('tank/deep9', array());
same(true, $saved['saved'], 'tank/deep9 gets copies on box: '.$saved['why']);
$repeat = function($id, $zdataset, $dest, $server) { return array($id => array('id' => $id, 'dataset' => $zdataset, 'dest' => $dest, 'server' => $server, 'every' => 'daily', 'hour' => 3, 'day' => 0)); };
zfsmScheduleChange(function($jobs) use ($repeat) { return $jobs + $repeat('4f5a6b7c', 'tank/cu/kid', 'backup/cu/tank/cu/x', 'box') + $repeat('4f5a6b7d', 'backup/cu/tank/cu', 'usb/cu', ''); });
$reset();
same(array('succeeded' => array('tank/deep9/cu' => 0), 'failed' => array()), renameDataset('tank/cu', 'tank/deep9/cu', 0, $cfg), 'a rename into a dataset whose copy box lacks');
$exists = function($zdest) { return "zfs 'list' '-H' '-o' 'name,type' '$zdest'"; };
same(array($exists('backup/cu/tank/cu'), "zfs 'list' '-H' '-p' '-d' '1' '-t' 'snapshot' '-o' 'name,guid,createtxg' '-s' 'createtxg' 'backup/cu/tank/cu'", $exists('backup/cu/tank/deep9/cu'),
	$exists('backup/cu/tank'), $exists('backup/cu/tank/deep9'), "zfs 'get' '-H' '-p' '-o' 'property,value,source' 'encryption,encryptionroot,keystatus,zfs.master:raw' 'backup/cu/tank'",
	$exists('backup'), $exists('backup/cu'), $exists('backup/cu/tank/deep9'),
	"zfs 'create' '-o' 'canmount=off' '-o' 'readonly=on' '-o' 'zfs.master:holder=on' 'backup/cu/tank/deep9'", "zfs 'rename' 'backup/cu/tank/cu' 'backup/cu/tank/deep9/cu'"),
	$ran($ssh()), 'box reads the copy and its new name, makes the level it lacks a holder, and renames the copy, each by zfs there');
$mark = function($zdataset, $zdest, $at) use ($cfg, $t) { return $zdataset.'#'.zfsmReplicaBookmarkPrefix('box@'.$zdest).zfsmNewSnapshotName($cfg, $t + $at); };
same(array(array('tank/deep9/cu#syncoid_box_2026-12-16', 'tank/deep9/cu#zfsm_daily_2026-12-16', $mark('tank/deep9/cu', 'backup/cu/tank/deep9/cu', 27000)), array($mark('tank/deep9/cu/kid', 'backup/cu/tank/deep9/cu/kid', 23400), $mark('tank/deep9/cu/kid', 'backup/cu/tank/deep9/cu/x', 23400))),
	array($names('tank/deep9/cu', 'bookmark'), $names('tank/deep9/cu/kid', 'bookmark')), 'their bookmarks take the copies\' new names, the repeat\'s into it too');
same(array(array('tank/deep9/cu/kid@'.zfsmNewSnapshotName($cfg, $t + 23400)."\t".zfsmKeepHoldTag(zfsmKeepTag('box', 'backup/cu/tank/deep9/cu/x')), $hold('tank/deep9/cu', 'backup/cu/tank/deep9/cu')), 'backup/cu/tank/deep9/cu/x'),
	array($read('pool/holds'), array_column(zfsmScheduleRead()['valid'], 'dest', 'id')['4f5a6b7c']), 'the holds take the copies\' new names, and the repeat sends below it there');
zfsmScheduleChange(function($jobs) { return array_diff_key($jobs, array('4f5a6b7d' => 1)); });
zfsmScheduleRemove($own('tank/deep9')['id'], $cfg);
// With its snapshot gone from the source, the bookmark keeps the next run incremental.
$pool('holds', array());
$pool('marks', array_values(preg_grep('~^tank/deep9/cu@~', $read('pool/marks'), PREG_GREP_INVERT)));
$reset();
same(0, zfsmScheduleRun($cu, $cfg, $t + 28800), 'the next run');
same(array(array('backup/cu/tank/deep9/cu@'.zfsmNewSnapshotName($cfg, $t + 27000), 'backup/cu/tank/deep9/cu@'.zfsmNewSnapshotName($cfg, $t + 28800)), 1), array($names('backup/cu/tank/deep9/cu', 'snapshot'), count(preg_grep("/'receive' .*'backup\/cu\/tank\/deep9\/cu'$/", $ran($ssh())))),
	'sends the changes to the renamed copy on box');
// A copy on box that another schedule sends copies into stays; so does one box refuses to rename, or one on a box that can't be asked.
// Each says why, and a stopped run's hold takes the new name all the same, as the next run lands there.
$stopped = function($zdataset, $zdest) use ($cfg, $t) { return $zdataset.'@'.zfsmNewSnapshotName($cfg, $t + 28800)."\t".zfsmKeepHoldTag(zfsmKeepTag('box', $zdest)); };
$pool('holds', array($stopped('tank/deep9/cu', 'backup/cu/tank/deep9/cu')));
zfsmScheduleChange(function($jobs) use ($repeat) { return $jobs + $repeat('4f5a6b7e', 'tank/data', 'backup/cu/tank/deep9/cu/y', 'box'); });
putenv('ZFSM_TEST_HOLD_FAIL=1');
same(array('Copy backup/cu/tank/deep9/cu on server box' => 'left where it is, as a schedule sends copies into it (the copy to backup/cu/tank/deep9/cu/y on server box), so the next copy of the renamed dataset is a full one; a stopped run\'s holds on its snapshots move to backup/cu/tank/cu3, but not all its holds were: tank/cu3@'.zfsmNewSnapshotName($cfg, $t + 28800).' (cannot hold snapshot \'tank/cu3@'.zfsmNewSnapshotName($cfg, $t + 28800).'\': permission denied); the repeats set in Replicate that send into it still do'),
	renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'], 'a copy another schedule sends into on box, whose hold could not move');
putenv('ZFSM_TEST_HOLD_FAIL');
zfsmScheduleChange(function($jobs) { return array_diff_key($jobs, array('4f5a6b7e' => 1)); });
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
$reset();
// The repeat into it still sends there, so its stopped run's hold keeps its name.
$kidHeld = function($zdataset) use ($cfg, $t) { return $zdataset.'@'.zfsmNewSnapshotName($cfg, $t + 23400)."\t".zfsmKeepHoldTag(zfsmKeepTag('box', 'backup/cu/tank/deep9/cu/x')); };
$pool('holds', array_merge($read('pool/holds'), array($kidHeld('tank/deep9/cu/kid'))));
putenv('ZFSM_TEST_RENAME_FAIL=backup/cu/tank/deep9/cu');
same(array('Copy backup/cu/tank/deep9/cu on server box' => 'not renamed with it: cannot rename \'backup/cu/tank/deep9/cu\': dataset is busy. It stays under its old name, so the next copy of the renamed dataset is a full one; the repeats set in Replicate that send into it still do'),
	renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'], 'a rename box refuses, and the repeat sending into the copy there is named');
putenv('ZFSM_TEST_RENAME_FAIL');
same(array($kidHeld('tank/cu3/kid'), $stopped('tank/cu3', 'backup/cu/tank/cu3')), $read('pool/holds'), 'the stopped run\'s hold takes the name the next run lands at, the repeat\'s keeps its');
same(array("zfs 'rename' 'backup/cu/tank/deep9/cu' 'backup/cu/tank/cu3'", $exists('backup/cu/tank/deep9/cu')), array_slice($ran($ssh()), -2), 'whether it moved all the same is read on box');
$ssh();
same(array(array(), array($exists('backup/cu/tank/cu3'), $exists('backup'))), array(renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg)['failed'], $ran($ssh())),
	'renamed back, to where its copy is: box has no copy of that name, in a pool it has');
same(array($kidHeld('tank/deep9/cu/kid'), $stopped('tank/deep9/cu', 'backup/cu/tank/deep9/cu')), $read('pool/holds'), 'and the hold takes back the name its copy has');
$pool('holds', array());
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.12 port 22: Connection refused');
$unasked = renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'];
putenv('ZFSM_TEST_SSH_FAIL');
unlink(zfsmReplicaDownFile('box'));
same(array('Copy backup/cu/tank/deep9/cu on server box' => 'any copy there keeps its name, with those below it, as box could not be asked (Nothing answers SSH at 10.0.20.12 port 22: turn SSH on there, or check the port. ssh said: ssh: connect to host 10.0.20.12 port 22: Connection refused); a run that copies tank/cu3 there may send everything'),
	$unasked, 'a box that can\'t be asked');
same(array(true, false), array(zfsmDatasetExists('backup/cu/tank/deep9/cu'), zfsmDatasetExists('backup/cu/tank/cu3')), 'and nothing is renamed there');
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
$hosts_json = file_get_contents($work.'/flash/ssh/hosts.json');
file_put_contents($work.'/flash/ssh/hosts.json', '{');
same(array('Copy backup/cu/tank/deep9/cu on server box' => 'any copy there keeps its name, with those below it, as box could not be asked ('.rtrim(zfsmReplicaRemotesUnreadable('hosts'), '.').'); a run that copies tank/cu3 there may send everything'),
	renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'], 'nor while hosts.json is unread, as box may be a ZFS host');
file_put_contents($work.'/flash/ssh/hosts.json', $hosts_json);
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
// A level above its new name box can't read: zfs rename never ran there, so whether it moved is not asked.
putenv('ZFSM_TEST_LIST_FAIL=backup/cu/tank');
$unread = renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'];
putenv('ZFSM_TEST_LIST_FAIL');
same(array(array('Copy backup/cu/tank/deep9/cu on server box' => 'not renamed with it: the datasets above its new name could not be read. It stays under its old name, so the next copy of the renamed dataset is a full one; the repeats set in Replicate that send into it still do'), $exists('backup/cu/tank')),
	array($unread, array_slice(array_values(preg_grep("/'list' '-H' '-o' 'name,type'/", $ran($ssh()))), -1)[0]), 'a level box can\'t read, and no read after it');
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
// A rename box makes but then fails, after which it can't read the copy's old name or its new one, or that read stops at the limit:
// neither name is claimed.
foreach (array('backup/cu/tank/deep9/cu', 'backup/cu/tank/cu3', 'backup/cu/tank/deep9/cu:124') as $unreadable) {
	putenv('ZFSM_TEST_RENAME_UNMOUNTED=backup/cu/tank/deep9/cu');
	putenv('ZFSM_TEST_RENAME_UNREAD='.$unreadable);
	$unknown = renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'];
	putenv('ZFSM_TEST_RENAME_UNMOUNTED');
	putenv('ZFSM_TEST_RENAME_UNREAD');
	unlink($work.'/pool/unread');
	same(array('Copy backup/cu/tank/deep9/cu on server box' => 'perhaps renamed with it: cannot mount \'/mnt/backup/cu/tank/cu3\': mountpoint is not a directory. Whether it has its old name or its new one could not be read: check which before its next copy; the repeats set in Replicate that send into it still do'),
		$unknown, 'a rename box may have made, '.$unreadable.' unread');
	same(array(), renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg)['failed'], 'and back, its copy with it');
}
// A rename box makes but then fails: it moved, and why is said.
putenv('ZFSM_TEST_RENAME_UNMOUNTED=backup/cu/tank/deep9/cu');
same(array('Copy backup/cu/tank/deep9/cu on server box' => 'renamed with it, but cannot mount \'/mnt/backup/cu/tank/cu3\': mountpoint is not a directory'),
	renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg)['failed'], 'a rename box makes but then fails');
putenv('ZFSM_TEST_RENAME_UNMOUNTED');
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
// A box whose pool hangs, its read stopped at the limit: the rename says so, and goes on.
putenv('ZFSM_TEST_EXISTS_TIMEOUT=backup/cu/tank/deep9/cu');
$hung = renameDataset('tank/deep9/cu', 'tank/cu3', 0, $cfg);
putenv('ZFSM_TEST_EXISTS_TIMEOUT');
same(array('succeeded' => array('tank/cu3' => 0), 'failed' => array('Copy backup/cu/tank/deep9/cu on server box' => 'not renamed with it, as whether it can move could not be read: ssh timed out; the repeats set in Replicate that send into it still do')),
	$hung, 'a box that hangs');
renameDataset('tank/cu3', 'tank/deep9/cu', 0, $cfg);
// The dataset above it, whose copy on box is the holder made for it: the holder moves there, the copy inside it.
$ssh();
same(array(), renameDataset('tank/deep9', 'tank/deep10', 0, $cfg)['failed'], 'a rename of the dataset above it');
same(array("zfs 'get' '-H' '-p' '-o' 'source' 'zfs.master:holder' 'backup/cu/tank/deep9'", "zfs 'rename' 'backup/cu/tank/deep9' 'backup/cu/tank/deep10'"),
	array_values(preg_grep("/'(zfs.master:holder|rename)' /", $ran($ssh()))), 'box reads that it is a holder, and renames it there');
renameDataset('tank/deep10', 'tank/deep9', 0, $cfg);
// A repeat into its copy on box needs room for its bookmark at the dest it follows to there: nothing is renamed, and box is not asked.
$deep = str_repeat('g', 72);
zfsmScheduleChange(function($jobs) use ($repeat, $deep) { return $jobs + $repeat('4f5a6b7f', 'tank/deep9/cu/kid', 'backup/cu/tank/deep9/cu/'.$deep, 'box'); });
$ssh();
same(array(array('succeeded' => array(), 'failed' => array('tank/deep9/cu-more' => 'Nothing was renamed: the names of tank/deep9/cu-more/kid and its copy backup/cu/tank/deep9/cu-more/'.$deep
	.' on server box would be too long for the bookmark a copy keeps; pick a shorter name')), array()), array(renameDataset('tank/deep9/cu', 'tank/deep9/cu-more', 0, $cfg), $ran($ssh())),
	'a repeat on box with no room at its new dest');
zfsmScheduleChange(function($jobs) { return array_diff_key($jobs, array('4f5a6b7f' => 1)); });

// Making a gone copy again makes the datasets above it on box, as here; one that can't be read there stops it.
$reset();
$told = array();
$scheduled = array('notify' => function($title, $text, $type) use (&$told) { $told[] = $type.': '.$text; }, 'wait' => 0, 'gone' => 'remove its schedule in Settings', 'hold' => function() { return ''; });
putenv('ZFSM_TEST_HOST_LIST_FAIL=1');
same(1, zfsmRunReplicate('tank/data', 'sched4', 'backup/deep/rep', null, true, 'box', array('remake' => true) + $scheduled, 0), 'a remake while box can\'t list');
putenv('ZFSM_TEST_HOST_LIST_FAIL');
same(array(array(), false), array(array_values(preg_grep("/'(create|receive)' /", $ran($ssh()))), zfsmDatasetExists('backup/deep')), 'makes nothing');
same(0, zfsmRunReplicate('tank/data', 'sched3', 'backup/deep/rep', null, true, 'box', array('remake' => true) + $scheduled, 0), 'a repeat that makes its copy again inside a dataset box lacks');
same(array("zfs 'create' '-o' 'canmount=off' '-o' 'readonly=on' '-o' 'zfs.master:holder=on' 'backup/deep'"), array_values(preg_grep("/'create' /", $ran($ssh()))), 'box makes backup/deep to hold it');
same(array('backup/deep/rep@sched3'), $names('backup/deep/rep', 'snapshot'), 'and takes the copy');

// Replace a copy on box that no longer matches, as one here: refused as here, it goes aside by zfs there, and back when the send fails.
// A trusted server's copy is never replaced, and that server is not asked.
$reset();
runProcess('zfs', array('snapshot', 'tank/data@rp1'));
same(0, zfsmRunReplicate('tank/data', 'rp1', 'backup/rp', null, false, 'box'), 'a copy on box to replace');
file_put_contents($work.'/pool/marks', "backup/rp@stray\t9901\t99000\n", FILE_APPEND);
runProcess('zfs', array('snapshot', 'tank/data@rp2'));
$rp_plan = function() use ($cfg) {
	$plan = zfsmReplicatePreview('tank/data', 'rp2', 'backup/rp', $cfg, 'box', false, array('replace' => true));
	return $plan['can_proceed'] ? array($plan['mode'], preg_match('/^backup\/rp_replaced_\d{8}_\d{4}$/D', (string)$plan['replace'])) : $plan['error'];
};
$rp_prop = function($line) use ($work) { file_put_contents($work.'/pool/props', $line."\n", FILE_APPEND); };
$rp_prop("backup/rp\treadonly\toff");
$off = $rp_plan();
$rp_prop("backup/rp\treadonly\ton");
$rp_prop("backup/rp\tmounted\tyes");
$mounted = $rp_plan();
$rp_prop("backup/rp\tmounted\tno");
file_put_contents($work.'/pool/datasets', "backup/rp/sub\tfilesystem\n", FILE_APPEND);
$below = $rp_plan();
file_put_contents($work.'/pool/datasets', str_replace("backup/rp/sub\tfilesystem\n", '', file_get_contents($work.'/pool/datasets')));
putenv('ZFSM_TEST_PROP_FAIL=backup/rp readonly');
$unread = $rp_plan();
putenv('ZFSM_TEST_PROP_FAIL');
$jobs_saved = file_get_contents(zfsmScheduleFile());
file_put_contents(zfsmScheduleFile(), json_encode(array_merge(json_decode($jobs_saved, true), array(array('id' => '0b0b0b0b', 'dataset' => 'tank/vol', 'dest' => 'backup/rp', 'server' => 'box',
	'every' => 'hourly', 'minute' => 5, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0)))));
$named = $rp_plan();
file_put_contents(zfsmScheduleFile(), $jobs_saved);
$u = "backup/rp@stray is not on this dataset, so backup/rp on server box can't be updated without destroying it";
same(array($u.'; it is not read-only, so it is not replaced: only a read-only copy is', $u.'; backup/rp on server box is mounted, so it is not replaced: unmount it first',
	$u.'; backup/rp/sub is below it, so it is not replaced: only a copy with nothing below it is', $u."; whether it is read-only could not be read: cannot get property for 'backup/rp': Input/output error",
	$u.'; it has the name a schedule gives the copy of tank/vol, so it is not replaced: give this copy another name', array('full', 1)),
	array($off, $mounted, $below, $unread, $named, $rp_plan()), 'one on box is replaced only when read-only, unmounted, with nothing below it and not the name a schedule gives another copy there');
$ssh();
$rp_plan();
same(array("zfs 'get' '-H' '-p' '-o' 'value' 'readonly' 'backup/rp'", "zfs 'list' '-H' '-o' 'name,mounted' '-t' 'filesystem,volume' '-r' 'backup/rp'"),
	array_values(preg_grep("/^zfs '(get' .* 'readonly'|list' '-H' '-o' 'name,mounted')/", $ran($ssh()))), 'box reads whether its copy is read-only, mounted or has datasets below it, by its own zfs');
same(array('U; only a copy on this server or a host is replaced', array()), array(zfsmReplicaPlanReplace(array('dest' => 'data'), array('server' => 'nas', 'area' => 'backup/replicas/tower'), 'tank/data', 'U', ''), $ssh()),
	'one on the trusted server nas is not, and nas is not asked');

$reset();
same(0, zfsmRunReplicate('tank/data', 'rp2', 'backup/rp', null, false, 'box', null, null, array('replace' => true)), 'a run replaces the copy on box');
$on_box = $ran($ssh());
$renames = array_values(preg_grep("/^zfs 'rename' /", $on_box));
$aside = preg_match("/^zfs 'rename' 'backup\/rp' '(backup\/rp_replaced_\d{8}_\d{4})'$/D", $renames[0] ?? '', $match) === 1 ? $match[1] : 'no rename aside on box: '.implode('; ', $on_box);
same(array(1, array("zstd -d -q -c | zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/rp'")), array(count($renames), array_values(preg_grep("/'receive' /", $on_box))),
	'box renames it aside by its own zfs, then receives a new copy: '.$aside);
same(array(array('backup/rp@rp2'), array($aside.'@rp1', $aside.'@stray')), array($names('backup/rp', 'snapshot'), $names($aside, 'snapshot')), 'the old copy keeps its snapshots there');
same(array('normal: Replication of tank/data@rp2 to backup/rp on server box finished (in full). The old copy is now '.$aside.' on server box: destroy it when you no longer need it.'),
	$read('notify-detail.log'), 'the notification names the old copy and its server');
same(1, substr_count($log(), 'Replication of tank/data to backup/rp on server box replaces the copy, which no longer matched; the old copy is now '.$aside."\n"), 'and so does the log');

runProcess('zfs', array('rename', $aside, 'backup/rp-old'));
file_put_contents($work.'/pool/marks', "backup/rp@stray2\t9902\t99100\n", FILE_APPEND);
$stray = array('backup/rp@rp2', 'backup/rp@stray2');
$replace = function() { return zfsmRunReplicate('tank/data', 'rp2', 'backup/rp', null, false, 'box', null, null, array('replace' => true)); };
$reset();
putenv('ZFSM_TEST_RENAME_FAIL=backup/rp');
same(1, $replace(), 'a rename box refuses fails the run');
putenv('ZFSM_TEST_RENAME_FAIL');
$told_rp = $read('notify-detail.log');
same(array(1, array(), $stray), array(preg_match('/^warning: Replication of tank\/data to backup\/rp on server box not started: backup\/rp on server box could not be renamed to backup\/rp_replaced_\d{8}_\d{4}, '
	.'so it is not replaced: cannot rename \'backup\/rp\': dataset is busy$/D', $told_rp[0] ?? ''), preg_grep("/'receive' /", $ran($ssh())), $names('backup/rp', 'snapshot')),
	'before it sends, saying box\'s why, and the copy stays as it was: '.implode(' | ', $told_rp));
$reset();
putenv('ZFSM_TEST_SEND_FAIL=1');
same(1, $replace(), 'a send that fails');
$told_rp = $read('notify-detail.log');
same(array(2, 1, $stray), array(count(preg_grep("/^zfs 'rename' /", $ran($ssh()))), preg_match('/ The old copy is back at backup\/rp on server box\.$/D', $told_rp[0] ?? ''), $names('backup/rp', 'snapshot')),
	'box renames it aside, then back, and the notification says so: '.implode(' | ', $told_rp));
same(1, substr_count($log(), "Replication of tank/data to backup/rp on server box failed, so the old copy is back at backup/rp\n"), 'and the log');
$reset();
putenv('ZFSM_TEST_RENAME_FAIL=backup/rp_replaced_*');
same(1, $replace(), 'and one whose rename back box refuses');
putenv('ZFSM_TEST_RENAME_FAIL');
putenv('ZFSM_TEST_SEND_FAIL');
$told_rp = $read('notify-detail.log');
same(1, preg_match('/ The old copy is now (backup\/rp_replaced_\d{8}_\d{4}) on server box, as renaming it back failed: cannot rename \'\1\': dataset is busy\.$/D', $told_rp[0] ?? '', $match),
	'says where the old copy is there: '.implode(' | ', $told_rp));
runProcess('zfs', array('rename', $match[1], 'backup/rp'));
// Box unread after the send: the rename back is tried, and zfs there refuses a name that is taken.
$target = zfsmReplicaTargetOpen('box');
runProcess('zfs', array('rename', 'backup/rp', 'backup/rp_replaced_x'));
runProcess('zfs', array('create', 'backup/rp_replaced_y'));
putenv('ZFSM_TEST_HOST_LIST_FAIL=1');
$free = zfsmReplicateAsideAfter(array('replace' => 'backup/rp_replaced_x', 'dest' => 'backup/rp'), 'tank/data', $target, 1, 'It failed.');
$taken = zfsmReplicateAsideAfter(array('replace' => 'backup/rp_replaced_y', 'dest' => 'backup/rp'), 'tank/data', $target, 1, 'It failed.');
putenv('ZFSM_TEST_HOST_LIST_FAIL');
zfsmReplicaDisconnect($target);
same(array('It failed. The old copy is back at backup/rp on server box.', 'It failed. The old copy is now backup/rp_replaced_y on server box, as renaming it back failed: cannot rename \'backup/rp_replaced_y\': dataset already exists.', $stray),
	array($free, $taken, $names('backup/rp', 'snapshot')), 'whether its name is free not read on box: renamed back where it is free, kept aside where it is not');
// Cut off part-way: the new copy stays at the name for the next run to carry on, the old one aside.
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $replace(), 'a send to box cut off part-way');
putenv('ZFSM_TEST_SEND_CUT');
$told_rp = $read('notify-detail.log');
same(array(1, 'resume'), array(preg_match('/Replicate it again to carry on from where it stopped\. The old copy is now backup\/rp_replaced_\d{8}_\d{4} on server box\.$/D', $told_rp[0] ?? ''),
	zfsmReplicatePreview('tank/data', 'rp2', 'backup/rp', $cfg, 'box')['mode'] ?? null), 'the old copy stays aside there, and the next run carries on: '.implode(' | ', $told_rp));
$reset();

// After Make Permanent: the copy on box rolls back by zfs there, to the newest snapshot it shares with the dataset, whose mark for that copy allows it.
runProcess('zfs', array('create', 'tank/roll'));
runProcess('zfs', array('snapshot', 'tank/roll@a'));
same(0, zfsmRunReplicate('tank/roll', 'a', 'backup/roll', null, false, 'box'), 'a copy on box');
runProcess('zfs', array('snapshot', 'tank/roll@b'));
same(0, zfsmRunReplicate('tank/roll', 'b', 'backup/roll', null, false, 'box'), 'and its changes');
same(array(0, 0, 0), array(runProcess('zfs', array('destroy', 'tank/roll@b'))['code'], runProcess('zfs', array('destroy', 'tank/roll#'.zfsmReplicaBookmarkPrefix('box@backup/roll').'b'))['code'],
	runProcess('zfs', array('bookmark', 'tank/roll@a', 'tank/roll#zfsmr_'.bin2hex('box@backup/roll')))['code']), 'b gone with the aside, and Make Permanent\'s mark for box\'s copy');
runProcess('zfs', array('bookmark', 'backup/roll@b', 'backup/roll#onward'));
runProcess('zfs', array('snapshot', 'tank/roll@c'));
$reset();
putenv('ZFSM_TEST_CALL_LOG='.$work.'/calls.log');
same(0, zfsmRunReplicate('tank/roll', 'c', 'backup/roll', null, false, 'box'), 'its next run');
putenv('ZFSM_TEST_CALL_LOG');
same(array(), array_values(preg_grep('~ -t snapshot,bookmark .* backup/roll$~', $read('calls.log'))), 'nothing read here by the name of the copy, which only box holds');
$box = $ran($ssh());
same(array("zfs 'get' '-H' '-p' '-o' 'name,value' 'clones' 'backup/roll@b'", "zfs 'get' '-H' '-p' '-o' 'value' 'guid' 'backup/roll@a'", "zfs 'rollback' '-r' 'backup/roll@a'"), array_values(preg_grep('/^zfs .(get|rollback). .*backup\/roll@/', $box)),
	'rolls the copy back by zfs on box, once what it destroys has no clone and it is the snapshot read');
same(1, count(preg_grep("/^zfs 'list' .*'bookmark' .*'backup\\/roll'$/", $box)), 'its bookmarks read by zfs on box');
same(array(array('backup/roll@a', 'backup/roll@c'), array('tank/roll#'.zfsmReplicaBookmarkPrefix('box@backup/roll').'c')), array($names('backup/roll', 'snapshot'), $names('tank/roll', 'bookmark')),
	'the copy holds a and c; the mark gone');
same(array(array(), array('normal: Replication of tank/roll@c to backup/roll on server box finished (changes since a). The copy was first rolled back to a, destroying b, #onward.')),
	array($names('backup/roll', 'bookmark'), $read('notify-detail.log')), 'its bookmark at b gone too; and told');
$reset();

// Hundreds of newer snapshots there, as hourly ones make, whose clones line by line are a longer answer than ssh's errors get.
$many = array_map(function($n) { return 'backup/roll@hourly_2026-12-25_'.str_pad((string)$n, 12, '0', STR_PAD_LEFT); }, range(1, 200));
$marks = file_get_contents($work.'/pool/marks');
file_put_contents($work.'/pool/marks', implode('', array_map(function($name, $n) { return $name."\t7".$n."\t9".$n."\n"; }, $many, array_keys($many))), FILE_APPEND);
$box = zfsmReplicaTargetOpen('box');
same('', zfsmReplicaRollWhyNot($box, 'backup/roll', array_map(function($name) { return array('name' => $name); }, $many)), 'still read, so the copy can roll back');
zfsmReplicaDisconnect($box);
file_put_contents($work.'/pool/marks', $marks);
$reset();

// The first copy of a clone there is a clone too, once box holds a copy of the dataset it was made from (replicate_clone_test.php).
runProcess('zfs', array('clone', 'tank/roll@c', 'tank/kept roll'));
runProcess('zfs', array('snapshot', 'tank/kept roll@k'));
$ssh();
$plan = zfsmReplicatePreview('tank/kept roll', 'k', 'backup/kept roll', $cfg, 'box');
same(array('clone', 'tank/roll@c', 'backup/roll@c'), array($plan['mode'] ?? $plan['error'], $plan['base'] ?? null, $plan['origin'] ?? null), 'the preview says so');
putenv("ZFSM_TEST_HOST_DROP_AT=zfs.master:raw' 'backup'");
same('The encryption root of backup on server box could not be read: The connection to box dropped', zfsmReplicatePreview('tank/kept roll', 'k', 'backup/kept roll', $cfg, 'box')['error'] ?? null, 'the connection lost as its key is read: refused, saying so');
putenv('ZFSM_TEST_HOST_DROP_AT');
@unlink(zfsmReplicaDownFile('box'));
$ssh();
same(0, zfsmRunReplicate('tank/kept roll', 'k', 'backup/kept roll', null, false, 'box'), 'and it runs');
same(1, count(preg_grep("~(^|\| )zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' '-o' 'origin=backup/roll@c' 'backup/kept roll'$~", $ran($ssh()))), 'received by zfs on box with its origin named');
same('backup/roll@c', trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', 'origin', 'backup/kept roll'))['output']), 'as a clone');
$reset();

// A server's copy, one name, is no copy on a ZFS host that took its name since.
same(array('', ''), array(zfsmReplicaRemoteRemove('nas'), zfsmReplicaHostAdd('nas', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key))), 'nas removed, and a ZFS host named nas added');
same(1, zfsmRunReplicate('tank/data', 'sched2', 'sched copy', null, true, 'nas', $scheduled, 0), 'a scheduled run of a copy on the server nas');
same(array(array(), array(
	'warning: Replication of tank/data to backup/deep/rep on server box not started: Whether backup/deep on server box exists could not be read: cannot open \'backup/deep\': Input/output error',
	'normal: Replication of tank/data@sched3 to backup/deep/rep on server box finished (in full). Made to hold the copy: backup/deep.',
	'warning: Replication of tank/data to sched copy on server nas not started: The copy needs a dataset name inside a pool, such as backup/data')),
	array(preg_grep("/'(receive|create)' /", $ran($ssh())), $told), 'each says what it did, or why not');

echo "replicate_host_test.php: passed\n";
