<?php
// A clone's first copy to a trusted server (include/ZFSMReplicaClone.php): the real plan and run through the fake ssh (fixtures/fake_ssh), which runs the
// real checker (include/ZFSMReplicaServe.php) on the same fake pool, as a server sending to itself does. Here and on a ZFS host: replicate_clone_test.php, replicate_host_test.php.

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

$work = sys_get_temp_dir().'/zfsm-cloneserver-'.getmypid().'-'.bin2hex(random_bytes(4));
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

// nas accepts into backup/replicas, where this server, tower, has backup/replicas/tower.
mkdir($work.'/bin', 0700);
foreach (array('zfs', 'zpool') as $fake) copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_SSH_LOG='.$work.'/ssh.log');
putenv('ZFSM_TEST_PHP='.PHP_BINARY);
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
putenv('ZFSM_TEST_SENDER=tower');
putenv('ZFSM_TEST_FLASH_KEY='.$work.'/flash/ssh/id_ed25519');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same(true, isset(zfsmReplicaKeyMake()['key']), 'this server has its key, made by the real ssh-keygen');
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 22, $host_key, zfsmKeyFingerprint($host_key)), 'and trusts nas');

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$calls = function($verb) use ($read) { return array_values(array_filter($read('calls.log'), function($line) use ($verb) { return strpos($line, $verb.' ') === 0 && strpos($line, ' -n ') === false; })); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log', 'ssh.log') as $name) @unlink($work.'/'.$name); };
$get = function($property, $name) { return trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name))['output']); };
$snaps = function($dataset) { return array_column(zfsmReplicaMarks($dataset, 'snapshot') ?? array(), 'name'); };
// tank/data with a preview of its a kept as the dataset tank/keep; tank/enc and tank/ekeep the same, encrypted. The area's properties are hello's.
$area = 'backup/replicas/tower';
$fresh = function() use ($pool, $reset, $work) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/keep\tfilesystem", "tank/enc\tfilesystem", "tank/ekeep\tfilesystem", "backup\tfilesystem", "backup/replicas\tfilesystem"));
	$pool('marks', array("tank/data@a\t11\t10", "tank/data@b\t12\t20", "tank/keep@k\t21\t30", "tank/enc@e\t41\t40", "tank/ekeep@k\t51\t50"));
	$pool('props', array("tank/keep\torigin\ttank/data@a", "tank/data@a\tclones\ttank/keep", "tank/enc\tencryption\taes-256-gcm", "tank/ekeep\tencryption\taes-256-gcm", "tank/ekeep\tencryptionroot\ttank/enc",
		"tank/ekeep\torigin\ttank/enc@e", "tank/enc@e\tclones\ttank/ekeep"));
	$pool('holds', array());
	foreach (array('txg', 'tokens') as $file) @unlink($work.'/pool/'.$file);
	$reset();
};
// The requests nas got since $reset, their names decoded.
$asked = function() use ($read) {
	return array_values(array_map(function($line) {
		return preg_replace_callback('/ ([0-9a-f]{2,})(?= |$)/', function($hex) { return ' '.hex2bin($hex[1]); }, substr($line, strpos($line, 'zfsm-replica 1 ') + 15));
	}, preg_grep('/zfsm-replica 1 /', $read('ssh.log'))));
};
$run = function($zdataset, $snapshot, $path, $choices = array()) { return zfsmRunReplicate($zdataset, $snapshot, $path, null, false, 'nas', null, null, $choices); };
$plan = function($zdataset, $snapshot, $path, $with = array()) {
	$target = zfsmReplicaTargetOpen('nas');
	try {
		return zfsmReplicatePlan($zdataset, $snapshot, $path, array('target' => $target) + $with);
	} finally {
		zfsmReplicaDisconnect($target);
	}
};
$mode = function($zdataset, $snapshot, $path, $with = array()) use ($plan) { $made = $plan($zdataset, $snapshot, $path, $with); return $made['can_proceed'] ? $made['mode'] : $made['error']; };
$receive = 'receive -s -u -o readonly=on -x mountpoint -x volmode -x setuid -x devices -x exec -x sharenfs -x sharesmb -x snapdev';

// In full while nas has no copy of the dataset it was made from; then the changes alone, into a clone of that copy's snapshot.
$fresh();
same('full', $mode('tank/keep', 'k', 'keep'), 'nas has no copy of tank/data: in full');
same(0, $run('tank/data', 'a', 'data'), 'tank/data@a is copied to nas');
$reset();
$made = $plan('tank/keep', 'k', 'keep');
same(array('clone', 'tank/data@a', $area.'/data@a', 1000), array($made['mode'] ?? $made['error'], $made['base'], $made['origin'], $made['size']), 'the plan names the snapshot and its copy, with the size of the changes');
same(array('hello', 'exists '.$area.'/keep', 'exists '.$area, 'snapshots '.$area.'/data', 'crypt '.$area.'/data', 'crypt '.$area), $asked(), 'and asks nas once what it takes, and once for each key');
$reset();
same(0, $run('tank/keep', 'k', 'keep'), 'it runs');
same(array(array('send -P -v -L -i tank/data@a tank/keep@k'), array($receive.' -o origin='.$area.'/data@a -o zfs.master:raw=off '.$area.'/keep')), array($calls('send'), $calls('receive')), 'nas receives the changes with their origin named');
same(array($area.'/data@a', array($area.'/keep@k')), array($get('origin', $area.'/keep'), $snaps($area.'/keep')), 'the copy is a clone of the copy of a and holds k');
same(array('normal: Replication of tank/keep@k to '.$area.'/keep on server nas finished (changes since tank/data@a, as a clone of '.$area.'/data@a).'), $read('notify-detail.log'), 'the notification says so');
runProcess('zfs', array('snapshot', 'tank/keep@l'));
$reset();
same(array(0, array('send -P -v -L -i tank/keep@k tank/keep@l')), array($run('tank/keep', 'l', 'keep'), $calls('send')), 'the next run goes on from its own k');

// nas's Keep Replicas leaves the snapshot a clone's copy was made from, and says nothing of it.
putenv('ZFSM_TEST_REPLICA_KEEP=1');
$reset();
same(array(0, array($area.'/data@a', $area.'/data@b'), 1), array($run('tank/data', 'b', 'data'), $snaps($area.'/data'), count($read('notify-detail.log'))), 'a stays there, as the clone needs it');
putenv('ZFSM_TEST_REPLICA_KEEP');

// A run cut off carries on by its token, whose stream names no origin, and the copy is still that clone.
$fresh();
same(0, $run('tank/data', 'a', 'data'), 'tank/data@a is copied to nas');
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'keep'), 'a run cut off');
putenv('ZFSM_TEST_SEND_CUT');
same('resume', $mode('tank/keep', 'k', 'keep'), 'leaves what the next one carries on');
$reset();
same(array(0, array($receive.' -o zfs.master:raw=off '.$area.'/keep'), $area.'/data@a', array($area.'/keep@k')), array($run('tank/keep', 'k', 'keep'), $calls('receive'), $get('origin', $area.'/keep'), $snaps($area.'/keep')), 'which lands');

// With another copy of a in the source's pool, zfs send -t may never carry on (zfsmReplicaCloneTwin): received without -s, so a run cut off leaves nothing.
$fresh();
same(0, $run('tank/data', 'a', 'data'), 'tank/data@a is copied to nas');
file_put_contents($work.'/pool/datasets', "tank/twin\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/twin@a\t11\t10\n", FILE_APPEND);
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'keep'), 'a run cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array(array(str_replace(' -s ', ' ', $receive).' -o origin='.$area.'/data@a -o zfs.master:raw=off '.$area.'/keep'), true), array($calls('receive'), zfsmDatasetMissing($area.'/keep')), 'leaves nothing there');
same(array(0, $area.'/data@a'), array($run('tank/keep', 'k', 'keep'), $get('origin', $area.'/keep')), 'and the next one lands');

// Encrypted: raw, a clone of a raw copy, with its key; decrypted, no clone of one, and inside an encrypted area no clone of a plain copy.
$fresh();
same(0, $run('tank/enc', 'e', 'enc'), 'tank/enc is copied to nas raw');
$reset();
same(0, $run('tank/ekeep', 'k', 'ekeep'), 'then its clone');
same(array(array($receive.' -o origin='.$area.'/enc@e '.$area.'/ekeep'), $area.'/enc'), array($calls('receive'), $get('encryptionroot', $area.'/ekeep')), 'raw, as a clone, locked with the key of tank/enc\'s copy');
same('full', $mode('tank/ekeep', 'k', 'ekeep2', array('decrypt' => true)), 'picked Decrypted, in full');
file_put_contents($work.'/pool/props', "tank/ekeep\tencryptionroot\ttank/ekeep\n", FILE_APPEND);
same('full', $mode('tank/ekeep', 'k', 'ekeep2'), 'with a key of its own (zfs change-key), in full, which keeps that key');
same(0, $run('tank/data', 'a', 'data'), 'tank/data@a is copied to nas, plain');
same('clone', $mode('tank/keep', 'k', 'keep'), 'its clone is one there');
file_put_contents($work.'/pool/props', $area."\tencryption\taes-256-gcm\n", FILE_APPEND);
same('full', $mode('tank/keep', 'k', 'keep'), 'but in full once new copies there are encrypted, as a clone would stay plain');

// What nas can't say refuses the run: in full it would send everything, though the dialog said only the changes.
$fresh();
same(0, $run('tank/data', 'a', 'data'), 'tank/data@a is copied to nas');
foreach (array('ZFSM_TEST_MARKS_FAIL='.$area.'/data' => 'The snapshots of '.$area.'/data on server nas could not be read: cannot open \''.$area.'/data\': Input/output error',
	'ZFSM_TEST_CRYPT_FAIL='.$area.'/data' => 'The encryption of '.$area.'/data on server nas could not be read: cannot get property for \''.$area.'/data\': permission denied',
	'ZFSM_TEST_CRYPT_FAIL='.$area => 'The encryption root of '.$area.' on server nas could not be read: cannot get property for \''.$area.'\': permission denied') as $fail => $why) {
	putenv($fail);
	same($why, $mode('tank/keep', 'k', 'keep'), $fail);
	putenv(strstr($fail, '=', true));
}

// An older checker answers no clone for the area: its copy goes in full, as before, and nothing more is asked of it.
file_put_contents($work.'/old_serve.php', '<?php
exec(escapeshellarg(PHP_BINARY)." -n ".escapeshellarg('.var_export(__DIR__.'/fixtures/fake_ssh_serve.php', true).'), $out, $code);
foreach ($out as $line) if ($line !== "clone") echo $line, "\n";
exit($code);
');
putenv('ZFSM_TEST_SERVE='.$work.'/old_serve.php');
same('full', $mode('tank/keep', 'k', 'keep'), 'to an older nas in full');
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');

echo basename(__FILE__), ": passed\n";
