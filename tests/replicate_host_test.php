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
// sudo warns of itself on each run, as on a host whose name /etc/hosts lacks.
$host_tool('sudo', "[ \"\$1\" = -n ] || exit 2\nshift\n[ -n \"\${ZFSM_TEST_HOST_SUDO:-}\" ] || { echo 'sudo: a password is required' >&2; exit 1; }\n"
	."echo 'sudo: unable to resolve host box: Name or service not known' >&2\nexec \"\$@\"\n");
// ZFSM_TEST_HOST_LIST_FAIL: each zfs list there fails, as on a pool with an I/O error.
$host_tool('zfs', "[ \"\$*\" = version ] && { printf 'zfs-2.2.6-1\\nzfs-kmod-2.2.6-1\\n'; exit 0; }\n"
	."[ \"\$1\" = list ] && [ -n \"\${ZFSM_TEST_HOST_LIST_FAIL:-}\" ] && { eval \"d=\\\${\$#}\"; printf \"cannot open '%s': Input/output error\\n\" \"\$d\" >&2; exit 1; }\n"
	// Real zfs answers get -o property,value with inherited values too, where the repo's fake gives local ones only.
	."[ \"\$1\" = get ] && [ \"\$5\" = property,value ] && { eval \"d=\\\${\$#}\"; out=\$(\"\$ZFSM_TEST_BIN_DIR/zfs\" get -H -p -o property,value,source \"\$6\" \"\$d\") || exit \$?; printf '%s\\n' \"\$out\" | cut -f1,2; exit 0; }\n"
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
same('No server or ZFS host here is named gone', zfsmReplicatePreview('tank/data', 'b', 'backup/data', $cfg, 'gone')['error'], 'a name in neither list');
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
same("ssh 10.0.20.12 zfs 'receive' '-s' '-u' '-o' 'readonly=on' '-o' 'canmount=noauto' 'backup/host copy'", zfsmReplicaTargetReceiveText($target, array('dest' => 'backup/host copy', 'holder' => false, 'type' => 'filesystem', 'how' => '', 'raw' => false)),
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
	.'on the host run zfs allow backup userprop backup, then zfs set zfs.master:raw=off backup/enc\\ copy.'), $read('notify-detail.log'), 'the copy lacks the mark of a decrypted copy, and the run says so, its name typed as sh reads it');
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

// A repeat to a host waits for a later version: nothing is saved and nothing runs.
$reset();
same(array('tank/data' => 'Nothing was scheduled: a repeat can\'t send to a ZFS host yet; pick Once'), zfsmScheduleAdd('tank/data', '', 'backup/host copy', 'box', 'hourly', '', array(), 0, $cfg)['failed'], 'a repeat to box');
same(array(), $ssh(), 'and asks box nothing, as its first run never starts');
// A schedule saved to a server whose name a ZFS host took since: its run is refused, and sends nothing.
same(array('', ''), array(zfsmReplicaRemoteRemove('nas'), zfsmReplicaHostAdd('nas', '10.0.20.12', 22, 'backup', $host_key, zfsmKeyFingerprint($host_key))), 'nas removed, and a ZFS host named nas added');
$reset();
$told = array();
same(1, zfsmRunReplicate('tank/data', 'sched1', 'backup/sched copy', null, true, 'nas', array('notify' => function($title, $text, $type) use (&$told) { $told[] = $type.': '.$text; }, 'wait' => 0,
	'gone' => 'remove its schedule in Settings', 'hold' => function() { return ''; }), 0), 'a scheduled run to the host nas');
same(array(array(), array(), array('warning: Replication of tank/data to backup/sched copy on server nas not started: nas is a ZFS host, which takes no scheduled copies yet: remove its schedule in Settings')),
	array($names('backup/sched copy', 'snapshot'), $ssh(), $told), 'sends nothing, asks nas nothing, and says why');

echo "replicate_host_test.php: passed\n";
