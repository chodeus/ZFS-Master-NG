<?php
// A clone's first copy (include/ZFSMReplicaClone.php) through the real runProcess and scripts, on the fake zfs's small pool (ZFSM_TEST_REPL_DIR), which
// takes and refuses each stream as zfs 2.4.4 did. On a ZFS host: replicate_host_test.php.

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

$work = sys_get_temp_dir().'/zfsm-replicate-clone-'.getmypid().'-'.bin2hex(random_bytes(4));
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

$pool = function($file, $lines) use ($work) { file_put_contents($work.'/pool/'.$file, $lines ? implode("\n", $lines)."\n" : ''); };
$read = function($name) use ($work) { return is_file($work.'/'.$name) ? file($work.'/'.$name, FILE_IGNORE_NEW_LINES) : array(); };
$names = function($dataset, $types) { return array_column(zfsmReplicaMarks($dataset, $types) ?? array(), 'name'); };
$calls = function($verb) use ($read) { return array_values(array_filter($read('calls.log'), function($line) use ($verb) { return strpos($line, $verb.' ') === 0 && strpos($line, ' -n ') === false; })); };
$reset = function() use ($work) { foreach (array('notify.log', 'notify-detail.log', 'calls.log') as $name) @unlink($work.'/'.$name); };
$get = function($property, $name) { return trim(runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $property, $name))['output']); };
// tank/data with a preview of its a, kept as the dataset tank/keep, which has k of its own; tank/enc and tank/ekeep the same, encrypted.
$fresh = function() use ($pool, $reset, $work) {
	$pool('datasets', array("tank\tfilesystem", "tank/data\tfilesystem", "tank/keep\tfilesystem", "tank/enc\tfilesystem", "tank/ekeep\tfilesystem", "tank/copies\tfilesystem", "backup\tfilesystem", "backup/locked\tfilesystem"));
	$pool('marks', array("tank/data@a\t11\t10", "tank/data@b\t12\t20", "tank/keep@k\t21\t30", "tank/enc@e\t41\t40", "tank/ekeep@k\t51\t50"));
	$pool('props', array("tank/keep\torigin\ttank/data@a", "tank/data@a\tclones\ttank/keep", "tank/enc\tencryption\taes-256-gcm", "tank/ekeep\tencryption\taes-256-gcm", "tank/ekeep\tencryptionroot\ttank/enc",
		"tank/ekeep\torigin\ttank/enc@e", "tank/enc@e\tclones\ttank/ekeep", "backup/locked\tencryption\taes-256-gcm"));
	$pool('holds', array());
	foreach (array('txg', 'tokens') as $file) @unlink($work.'/pool/'.$file);
	$reset();
};
$run = function($zdataset, $snapshot, $zdest, $choices = array()) { return zfsmRunReplicate($zdataset, $snapshot, $zdest, null, false, '', null, null, $choices); };
$mode = function($zdataset, $snapshot, $zdest, $with = array()) { $plan = zfsmReplicatePlan($zdataset, $snapshot, $zdest, $with); return $plan['can_proceed'] ? $plan['mode'] : $plan['error']; };

// With no copy of tank/data there, everything goes, as before.
$fresh();
same('full', $mode('tank/keep', 'k', 'backup/keep'), 'no copy of the dataset it was made from: in full');

// With one that holds a, only the changes since a go, into a clone of that copy's a.
same(0, $run('tank/data', 'a', 'backup/data'), 'tank/data@a is copied');
$reset();
$plan = zfsmReplicatePlan('tank/keep', 'k', 'backup/keep');
same(array(true, 'clone', 'tank/data@a', 'backup/data@a', 1000), array($plan['can_proceed'], $plan['mode'], $plan['base'], $plan['origin'], $plan['size']), 'the plan names the snapshot and its copy, with the size of the changes');
same(array('send -P -v -n -L -i tank/data@a tank/keep@k'), array_values(preg_grep('/^send /', $read('calls.log'))), 'estimated as it is sent');
same(array(), preg_grep('/^list .*snapshot,bookmark .*-r|^list .*-r .*snapshot,bookmark /', $read('calls.log')), 'and the dialog waits for no list of the whole pool');
$reset();
same(0, $run('tank/keep', 'k', 'backup/keep'), 'it runs');
same(array(array('send -P -v -L -i tank/data@a tank/keep@k'), array('receive -s -u -o readonly=on -o canmount=noauto -o origin=backup/data@a backup/keep')), array($calls('send'), $calls('receive')), 'the changes, received with their origin named');
same(array('backup/data@a', array('backup/keep@k')), array($get('origin', 'backup/keep'), $names('backup/keep', 'snapshot')), 'the copy is a clone of the copy of a and holds k');
same(array('normal: Replication of tank/keep@k to backup/keep finished (changes since tank/data@a, as a clone of backup/data@a).'), $read('notify-detail.log'), 'the notification says so');
same(array(array('hold '.zfsmKeepHoldTag(zfsmKeepTag('', 'backup/keep')).' tank/keep@k'), array()), array($calls('hold'), $read('pool/holds')), 'only its own snapshot is held for the run, and nothing after it');
same(array('tank/keep#'.zfsmReplicaBookmarkPrefix('backup/keep').'k'), $names('tank/keep', 'bookmark'), 'its bookmark is there for the next run');
runProcess('zfs', array('snapshot', 'tank/keep@l'));
$reset();
same(0, $run('tank/keep', 'l', 'backup/keep'), 'the next run');
same(array(array('send -P -v -L -i tank/keep@k tank/keep@l'), array('receive -s -u -o readonly=on -o canmount=noauto backup/keep')), array($calls('send'), $calls('receive')), 'goes on from its own k, as any copy');

// The copy keeps that snapshot while the clone's copy is there, though Copy Keeps would remove it; the next one goes on it as before.
same(0, $run('tank/data', 'b', 'backup/data'), 'tank/data@b is copied');
same(array('', array('backup/data@a', 'backup/data@b')), array(zfsmKeepEvery('backup/data', '1', 'Keep Replicas', '', 'receive'), $names('backup/data', 'snapshot')), 'Keep Replicas 1 leaves a, with nothing to report');
// Another copy of tank/data, newer but without a: the one that holds it is found.
same(0, $run('tank/data', 'b', 'backup/newer'), 'a second copy, of b alone');
same('backup/data@a', zfsmReplicatePlan('tank/keep', 'k', 'backup/keep2')['origin'], 'the copy that holds a is the one used');

// One of them that can't be read is passed over while another serves.
putenv('ZFSM_TEST_MARKS_FAIL=backup/newer');
same('clone', $mode('tank/keep', 'k', 'backup/keep2'), 'the newer copy unread');
putenv('ZFSM_TEST_MARKS_FAIL');

// Make Permanent's mark lets backup/data roll back to a, but not over a snapshot a clone there was made from.
runProcess('zfs', array('clone', 'backup/data@b', 'backup/made'));
runProcess('zfs', array('destroy', 'tank/data#'.zfsmReplicaBookmarkPrefix('backup/data').'b'));
runProcess('zfs', array('destroy', 'tank/data#'.zfsmReplicaBookmarkPrefix('backup/newer').'b'));
runProcess('zfs', array('destroy', 'tank/data@b'));
runProcess('zfs', array('bookmark', 'tank/data@a', zfsmReplicaRollName('tank/data', 'backup/data')));
runProcess('zfs', array('snapshot', 'tank/data@c'));
same('backup/data could not be rolled back to a: backup/data@b has a clone, backup/made, and the rollback would destroy it: delete that first', $mode('tank/data', 'c', 'backup/data'), 'refused, naming the clone');
putenv('ZFSM_TEST_EACH_FAIL=clones');
same('backup/data could not be rolled back to a: whether its newer snapshots have clones could not be read: cannot get property for \'backup/data@b\': Input/output error', $mode('tank/data', 'c', 'backup/data'), 'nor unread');
putenv('ZFSM_TEST_EACH_FAIL');
runProcess('zfs', array('destroy', 'backup/made'));
same('incremental', $mode('tank/data', 'c', 'backup/data'), 'with that clone gone it rolls back, and a, cloned too, stays');

// The copy must be in the pool the new one goes to, as a clone is in its origin's.
$fresh();
same(0, $run('tank/data', 'a', 'tank/copies/data'), 'a copy in the dataset\'s own pool');
same('full', $mode('tank/keep', 'k', 'backup/keep'), 'helps no copy in another pool');

// With a copy of a in the source's own pool, zfs send -t may take that one as the base and refuse for good: such a run is received without -s, so
// one stopped part-way leaves nothing, and the next starts again.
$reset();
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'tank/copies/keep'), 'a run beside it, cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array(array('receive -u -o readonly=on -o canmount=noauto -o origin=tank/copies/data@a tank/copies/keep'), true), array($calls('receive'), zfsmDatasetMissing('tank/copies/keep')), 'leaves nothing there');
same(array(0, 'tank/copies/data@a'), array($run('tank/keep', 'k', 'tank/copies/keep'), $get('origin', 'tank/copies/keep')), 'and the next one lands, as a clone of that copy, not of tank/data@a');
same(0, $run('tank/data', 'a', 'backup/data'), 'a copy in the other pool too');
$reset();
same(array(0, array('receive -u -o readonly=on -o canmount=noauto -o origin=backup/data@a backup/keep')), array($run('tank/keep', 'k', 'backup/keep'), $calls('receive')), 'a run there starts again as well while the first is there');

// A copy of a there that no bookmark names, as another tool makes, or as tank/data is of what it was copied from: found by its guid.
$fresh();
same(0, $run('tank/data', 'a', 'backup/data'), 'tank/data@a is copied');
file_put_contents($work.'/pool/datasets', "tank/twin\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/twin@a\t11\t10\n", FILE_APPEND);
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'backup/keep'), 'a run cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array(true, 0, 'backup/data@a'), array(zfsmDatasetMissing('backup/keep'), $run('tank/keep', 'k', 'backup/keep'), $get('origin', 'backup/keep')), 'leaves nothing either, and the next one lands');

// Also with only a bookmark of a left on it, once that snapshot is gone.
$fresh();
same(0, $run('tank/data', 'a', 'backup/data'), 'tank/data@a is copied');
file_put_contents($work.'/pool/datasets', "tank/twin\tfilesystem\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/twin#kept\t11\t10\n", FILE_APPEND);
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'backup/keep'), 'a run cut off');
putenv('ZFSM_TEST_SEND_CUT');
same(array(true, 0, 'backup/data@a'), array(zfsmDatasetMissing('backup/keep'), $run('tank/keep', 'k', 'backup/keep'), $get('origin', 'backup/keep')), 'leaves nothing, and the next one lands');

// A snapshot's name may end in a space, as a dataset's may.
$fresh();
runProcess('zfs', array('snapshot', 'tank/data@sp '));
runProcess('zfs', array('clone', 'tank/data@sp ', 'tank/spaced'));
runProcess('zfs', array('snapshot', 'tank/spaced@k'));
same(0, $run('tank/data', 'sp ', 'backup/data'), 'tank/data@"sp " is copied');
$plan = zfsmReplicatePlan('tank/spaced', 'k', 'backup/spaced');
same(array('clone', 'backup/data@sp '), array($plan['mode'] ?? $plan['error'], $plan['origin'] ?? null), 'its clone goes as one');

// With only the bookmark this plugin made on tank/data itself, a run stopped part-way carries on, and the copy is still that clone.
$fresh();
same(0, $run('tank/data', 'a', 'backup/data'), 'tank/data@a is copied');
putenv('ZFSM_TEST_GUIDS_FAIL=1');
same(true, zfsmReplicaCloneTwin('tank/data@a'), 'whether there is one unread: as if there were');
putenv('ZFSM_TEST_GUIDS_FAIL=tank/copies');
same(true, zfsmReplicaCloneTwin('tank/data@a'), 'one dataset there unread, which zfs passes over: the same');
putenv('ZFSM_TEST_GUIDS_FAIL');
same(false, zfsmReplicaCloneTwin('tank/data@a'), 'all read: none');
putenv('ZFSM_TEST_SEND_CUT=1');
same(1, $run('tank/keep', 'k', 'backup/keep'), 'a run cut off');
putenv('ZFSM_TEST_SEND_CUT');
same('resume', $mode('tank/keep', 'k', 'backup/keep'), 'leaves what the next one carries on');
$reset();
same(array(0, 'backup/data@a', array('receive -s -u -o readonly=on -o canmount=noauto backup/keep')), array($run('tank/keep', 'k', 'backup/keep'), $get('origin', 'backup/keep'), $calls('receive')), 'which lands');

// Encrypted, raw: a clone of a raw copy, with its key. Not once either is otherwise: the clone's own key changed, or the copy made decrypted.
same(0, $run('tank/enc', 'e', 'backup/enc'), 'tank/enc is copied raw');
$reset();
same(0, $run('tank/ekeep', 'k', 'backup/ekeep'), 'then its clone');
same(array(array('send -P -v -w -i tank/enc@e tank/ekeep@k'), array('receive -s -u -o readonly=on -o canmount=noauto -o origin=backup/enc@e backup/ekeep')), array($calls('send'), $calls('receive')), 'raw, as a clone');
same(array('backup/enc', array('encryption' => 'aes-256-gcm', 'root' => 'backup/enc', 'keystatus' => 'unavailable', 'decrypted' => false)), array($get('encryptionroot', 'backup/ekeep'), zfsmReplicaTargetCrypt(array('server' => ''), 'backup/ekeep')[0]), 'locked with the key of tank/enc\'s copy');
same('full', $mode('tank/ekeep', 'k', 'backup/ekeep2', array('decrypt' => true)), 'picked Decrypted, it is no clone of a raw copy');
$props = $read('pool/props');
$pool('props', array_merge($props, array("backup/enc\tkeystatus\tavailable")));
same('full', $mode('tank/ekeep', 'k', 'backup/enc/ekeep', array('decrypt' => true)), 'nor inside that copy with its key loaded, which would lock both');
$pool('props', $props);
file_put_contents($work.'/pool/props', "tank/ekeep\tencryptionroot\ttank/ekeep\n", FILE_APPEND);
same('full', $mode('tank/ekeep', 'k', 'backup/ekeep2'), 'with a key of its own (zfs change-key), in full, which keeps that key');

// Not raw: into a dataset with the same key as the copy, or both plain; else a clone would be plain where a copy in full is encrypted.
$fresh();
same(0, $run('tank/data', 'a', 'backup/data'), 'tank/data@a is copied, plain');
same('full', $mode('tank/keep', 'k', 'backup/locked/keep'), 'into an encrypted dataset its clone goes in full, which that dataset\'s key locks');
same(0, $run('tank/data', 'a', 'backup/locked/data'), 'copied there too');
same(array('clone', 'backup/locked/data@a'), array_values(array_intersect_key(zfsmReplicatePlan('tank/keep', 'k', 'backup/locked/keep'), array('mode' => 1, 'origin' => 1))), 'it is a clone of the copy with that key');
same(0, $run('tank/enc', 'e', 'backup/locked/enc', array('decrypt' => true)), 'tank/enc is copied there decrypted');
$reset();
same(0, $run('tank/ekeep', 'k', 'backup/locked/ekeep', array('decrypt' => true)), 'then its clone');
same(array('receive -s -u -o readonly=on -o canmount=noauto -o zfs.master:raw=off -o origin=backup/locked/enc@e backup/locked/ekeep'), $calls('receive'), 'decrypted, as a clone, and marked');
same('full', $mode('tank/ekeep', 'k', 'backup/locked/raw'), 'picked Raw, it is no clone of a decrypted copy');

// What can't be read refuses the run: in full it would send everything, though the dialog said only the changes.
foreach (array('ZFSM_TEST_PROP_FAIL=tank/keep origin' => "The origin of tank/keep could not be read: cannot get property for 'tank/keep': Input/output error",
	'ZFSM_TEST_MARKS_FAIL=tank/data' => 'The snapshots of tank/data could not be read', 'ZFSM_TEST_MARKS_FAIL=backup/locked/data' => 'The snapshots of backup/locked/data could not be read',
	'ZFSM_TEST_CRYPT_FAIL=backup/locked/data' => "The encryption of backup/locked/data could not be read: cannot get property for 'backup/locked/data': permission denied",
	'ZFSM_TEST_CRYPT_FAIL=backup/locked' => "The encryption root of backup/locked could not be read: cannot get property for 'backup/locked': permission denied") as $fail => $why) {
	putenv($fail);
	same($why, $mode('tank/keep', 'k', 'backup/locked/keep'), $fail);
	putenv(strstr($fail, '=', true));
}
// A copy a bookmark still names, gone since, is no copy that can't be read.
runProcess('zfs', array('destroy', '-r', 'backup/locked/data'));
same('full', $mode('tank/keep', 'k', 'backup/locked/keep'), 'with that copy destroyed, in full');

// A trusted server whose older checker takes no clone's stream: its plan stays in full, and no copy is read for it (replica_clone_server_test.php).
$reset();
same(array(array('mode' => 'full'), array()), array(zfsmReplicaPlanClone(array('mode' => 'full'), array('server' => 'nas', 'area' => 'tank/copies', 'can' => array('zstd', 'holder', 'crypt', 'note')), 'tank/keep'), preg_grep('/ origin /', $read('calls.log'), PREG_GREP_INVERT)), 'to a trusted server in full');

// A volume's clone: no /dev/zvol device either.
file_put_contents($work.'/pool/datasets', "tank/vol\tvolume\ntank/vkeep\tvolume\n", FILE_APPEND);
file_put_contents($work.'/pool/marks', "tank/vol@v\t61\t60\ntank/vkeep@k\t62\t61\n", FILE_APPEND);
file_put_contents($work.'/pool/props', "tank/vkeep\torigin\ttank/vol@v\n", FILE_APPEND);
same(0, $run('tank/vol', 'v', 'backup/vol'), 'a volume is copied');
$reset();
same(array(0, array('receive -s -u -o readonly=on -o volmode=none -o origin=backup/vol@v backup/vkeep')), array($run('tank/vkeep', 'k', 'backup/vkeep'), $calls('receive')), 'its clone goes as one, with no device');

echo "replicate_clone_test.php: passed\n";
