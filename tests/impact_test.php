<?php
// Destroy and rollback reviews through the real code and real /proc, with fake zfs output.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}
function env($settings) { foreach ($settings as $key => $value) putenv($key.'='.$value); }

// Saved settings: Unraid 6.9 parses the file as written; 6.12+ decodes entities and strips tags first.
$readers = array('6.9' => function($text) { return parse_ini_string($text, true); }, '6.12+' => function($text) { return @parse_ini_string(strip_tags(html_entity_decode($text)), true); });
$kept = array('directory_listing' => "tank/a\ncache/R&D\ntank/b", 'snap_prefix' => 'say "hi"', 'exclusion' => 'C:\\temp\\ cost $5 (?!x)');
foreach ($readers as $version => $read) {
	$saved = $read(zfsmConfigText(array('general' => $kept)));
	same(array('tank/a', 'cache/R&D', 'tank/b'), preg_split('/\r\n|\r|\n/', $saved['general']['directory_listing']), "each directory listing entry keeps its own line, & included ($version)");
	same($kept['snap_prefix'], $saved['general']['snap_prefix'], "a quote survives a save ($version)");
	same($kept['exclusion'], $saved['general']['exclusion'], "backslashes and a bare \$ survive a save ($version)");
}
foreach (array("before\rafter", "a\"\nevil = \"1", "tank/a\n#hidden", 'a&quot;b', 'R&amp;D', 'x&#92;', 'pre${HOME}post', 'x<b') as $unsafe) {
	same(null, zfsmConfigText(array('general' => array('snap_prefix' => $unsafe, 'after' => 'kept'))), 'refused, it would not read back as written: '.json_encode($unsafe));
}

// Dates without Unraid's helpers fall back to one plain format, and every dataset and snapshot gets one.
same(date('Y-m-d H:i', 1793700000), zfsmTime(1793700000), 'fallback date format');
$tree = array('creation' => 1, 'snapshots' => array(array('creation' => 2)), 'child' => array('tank/a' => array('creation' => 3, 'snapshots' => array(array('creation' => 4)), 'child' => array())));
zfsmAddTimeText($tree);
same(array(zfsmTime(1), zfsmTime(2), zfsmTime(3), zfsmTime(4)), array($tree['creation_text'], $tree['snapshots'][0]['creation_text'], $tree['child']['tank/a']['creation_text'], $tree['child']['tank/a']['snapshots'][0]['creation_text']), 'every level gets its date text');

// Destroy preview
$preview = zfsmDestroyPreview('tank/data', 0);
same(array('tank/data'), $preview['objects'], 'plain destroy lists the dataset');
same(4096.0, $preview['reclaim'], 'ZFS gives no reclaim figure for a dataset, so its used space stands in');
same(2048.0, zfsmDestroyPreview('tank/data@a,b', 0)['reclaim'], 'reclaim is parsed for snapshots');
env(array('ZFSM_TEST_USED_FAIL' => '1'));
same(null, zfsmDestroyPreview('tank/data', 0)['reclaim'], 'an unknown size is not shown as zero');
env(array('ZFSM_TEST_USED_FAIL' => '0'));
same(false, zfsmDestroyPreview('tank', 1)['can_proceed'], 'a pool root is refused');
same(true, zfsmDestroyPreview('tank@daily', 0)['can_proceed'], 'a snapshot of a pool root is fine');
same(true, $preview['can_proceed'], 'nothing blocks a plain destroy');
$recursive = zfsmDestroyPreview('tank/data', 1);
same(array('tank/data', 'tank/data/child', 'tank/data@daily'), $recursive['objects'], 'recursive lists children and snapshots');
same(false, $preview['token'] === $recursive['token'], 'a different scope is a different token');

same(true, zfsmValidDestroyTarget('tank/a b@x,y z'), 'a snapshot list with spaces is valid');
same(array(true, false), array(zfsmValidDestroyTarget('tank/a@x,'.str_repeat('y', 248)), zfsmValidDestroyTarget('tank/a@x,'.str_repeat('y', 249))), 'a snapshot name in the list may be up to 255 long with its dataset');
foreach (array('tank/a;b', 'tank@x@y', 'tank@x,,y', 'tank@', '../tank', '-r', '') as $bad) {
	same(false, zfsmDestroyPreview($bad, 0)['can_proceed'], 'invalid target refused: '.$bad);
}

env(array('ZFSM_TEST_DESTROY_REFUSED' => '1'));
$refused = zfsmDestroyPreview('tank/data', 0);
same(false, $refused['can_proceed'], 'a refused dry run blocks');
same(true, strpos($refused['error'], 'has children') !== false, 'the reason ZFS gave is shown');
same("cannot destroy 'tank/data': filesystem has children; use '-r' to destroy the following datasets: tank/data/child", $refused['error'], 'and reads as one line');
env(array('ZFSM_TEST_DESTROY_REFUSED' => '0'));

env(array('ZFSM_TEST_CLONE' => 'tank/data@daily'));
foreach (array(array('tank/data', 1), array('tank/data@daily', 0)) as list($target, $recursive)) {
	$cloned = zfsmDestroyPreview($target, $recursive);
	same(array(false, '', array('tank/clone')), array($cloned['can_proceed'], $cloned['error'], $cloned['clones']), $target.': a clone blocks and is named, without ZFS\'s advice to destroy it (-R)');
}
same('Clones or holds block this. Nothing was changed; please review it again.', zfsmDeleteSnapshotsReviewed('tank/data@daily', 0, '')['failed']['tank/data@daily'], 'and no token deletes it');
env(array('ZFSM_TEST_CLONE' => ''));

env(array('ZFSM_TEST_HOLDS' => '1'));
$held = zfsmDestroyPreview('tank/data', 1);
same(false, $held['can_proceed'], 'a hold blocks');
same(array('tank/data@daily'), $held['held'], 'the held snapshot is named');
same(true, empty(zfsmDestroyReviewed('tank/data', 1, $held['token'])['succeeded']), 'a blocked review cannot be confirmed with its own token');
env(array('ZFSM_TEST_HOLDS' => '0'));

env(array('ZFSM_TEST_ORIGIN_FAIL' => '1'));
$unreadable = zfsmDestroyPreview('tank/data', 0);
same(false, $unreadable['can_proceed'], 'an unreadable clone list blocks: a failed read is not an empty result');
same('', $unreadable['token'], 'and gives no token to confirm with');
env(array('ZFSM_TEST_ORIGIN_FAIL' => '0'));

// A confirmation only counts for what was reviewed
$log = sys_get_temp_dir().'/zfsm-impact-log';
@unlink($log);
env(array('ZFSM_TEST_LOG' => $log));
// The fake logs only commands that run; a dry run exits before it logs.
$destroys = function() use ($log) { return is_file($log) ? preg_match_all('/^destroy /m', (string)file_get_contents($log)) : 0; };
$token = zfsmDestroyPreview('tank/data', 1)['token'];
env(array('ZFSM_TEST_DESTROY_EXTRA' => 'tank/data/newchild'));
same(true, empty(zfsmDestroyReviewed('tank/data', 1, $token)['succeeded']), 'a stale review is refused');
same(0, $destroys(), 'and nothing is destroyed');
env(array('ZFSM_TEST_DESTROY_EXTRA' => ''));
same(true, empty(zfsmDestroyReviewed('tank/data', 1, '')['succeeded']), 'no token is refused');
same(true, empty(zfsmDestroyReviewed('tank/data', 0, $token)['succeeded']), 'a token for a different scope is refused');
same(0, $destroys(), 'still nothing destroyed');
same(false, empty(zfsmDestroyReviewed('tank/data', 1, $token)['succeeded']), 'the matching review destroys');
same(1, $destroys(), 'exactly once');

// A bulk snapshot delete is one reviewed list, deleted in one command.
$bulk = zfsmDestroyPreview('tank/data@a,daily', 0);
same(array('tank/data@a', 'tank/data@daily'), $bulk['objects'], 'a snapshot list is reviewed one snapshot at a time');
env(array('ZFSM_TEST_HOLDS' => '1'));
same(array('tank/data@daily'), zfsmDestroyPreview('tank/data@a,daily', 0)['held'], 'a held snapshot in the list is named, which blocks it');
env(array('ZFSM_TEST_HOLDS' => '0'));
@unlink($log);
same(true, empty(zfsmDeleteSnapshotsReviewed('tank/data@a,daily', 0, '')['succeeded']), 'a list without its token is refused');
same('', (string)@file_get_contents($log), 'and nothing is deleted');
same(false, empty(zfsmDeleteSnapshotsReviewed('tank/data@a,daily', 0, $bulk['token'])['succeeded']), 'the reviewed list is deleted');
same("destroy tank/data@a,daily\n", (string)@file_get_contents($log), 'in one command, so ZFS deletes all of it or none');
// Several datasets' snapshots: one review for all, each dataset's on its own line, then one command each.
$several = "tank/data@a,daily\ntank/data/child@a";
$review = zfsmDestroyPreview($several, 0);
same(array(array('tank/data@a', 'tank/data@daily', 'tank/data/child@a'), 4096.0, true), array($review['objects'], $review['reclaim'], $review['can_proceed']), 'one review holds them all, their space added up');
env(array('ZFSM_TEST_HOLDS' => '1'));
same(array(array('tank/data@daily'), false), array(zfsmDestroyPreview($several, 0)['held'], zfsmDestroyPreview($several, 0)['can_proceed']), 'a hold in one blocks all');
env(array('ZFSM_TEST_HOLDS' => '0', 'ZFSM_TEST_HELD_BELOW' => 'tank/data/child@a'));
same(array(array('tank/data/child@a'), false), array(zfsmDestroyPreview($several, 0)['held'], zfsmDestroyPreview($several, 0)['can_proceed']), 'in the last one too');
env(array('ZFSM_TEST_HELD_BELOW' => '', 'ZFSM_TEST_CLONE' => 'tank/data@a'));
$cloned = zfsmDestroyPreview("tank/data@a\ntank/data/child@a", 0);
same(array(array('tank/clone'), array(), false, ''), array($cloned['clones'], $cloned['objects'], $cloned['can_proceed'], $cloned['token']), 'so does a clone, whichever has it, and the others\' snapshots are not said to be all it deletes');
env(array('ZFSM_TEST_CLONE' => '', 'ZFSM_TEST_DESTROY_REFUSED' => '1'));
same(0, strpos(zfsmDestroyPreview($several, 0)['error'], "The dry run of tank/data failed: cannot destroy 'tank/data@a,daily'"), 'a dry run that fails says whose');
env(array('ZFSM_TEST_DESTROY_REFUSED' => '0'));
@unlink($log);
same(array('Snapshots of 2 datasets' => 'The snapshots this would delete have changed since you reviewed them. Nothing was deleted; please review them again.'), zfsmDeleteSnapshotsReviewed($several, 0, $bulk['token'])['failed'],
	'a token of one dataset\'s review does not delete them');
same('', (string)@file_get_contents($log), 'so nothing is deleted');
same(array('succeeded' => array('tank/data@a,daily' => 0, 'tank/data/child@a' => 0), 'failed' => array()), zfsmDeleteSnapshotsReviewed($several, 0, $review['token']), 'the reviewed ones are deleted, each dataset answered for');
same("destroy tank/data@a,daily\ndestroy tank/data/child@a\n", (string)@file_get_contents($log), 'one command for each dataset');
foreach (array("tank/data@a\ntank/data@b" => 'Invalid list of snapshots', "tank/data@a\ntank/other" => 'Invalid list of snapshots', "tank/data@a\n" => 'Invalid dataset or snapshot name',
	"tank/data@a\ntank2/data@a" => 'These snapshots are not all of one pool') as $bad => $why) same(array($why, ''), array(zfsmDestroyPreview($bad, 0)['error'], zfsmDestroyPreview($bad, 0)['token']), 'not such a list: '.zfsmJson($bad));
same(array('tank/data', 'tank', 'tank/a', ''), array(zfsmCommonDataset(array('tank/data/x', 'tank/data', 'tank/data/y/z')), zfsmCommonDataset(array('tank/data', 'tank/database')), zfsmCommonDataset(array('tank/a')), zfsmCommonDataset(array('tank/a', 'other/a'))),
	'the dataset above them all, by whole names');
foreach (array('tank/data,x', 'tank/a@b,c@d') as $bad) same(true, empty(deleteDatasetSnapshot($bad)['succeeded']), 'not a snapshot list: '.$bad);
// The snapshot route skips Destructive Mode, so a dataset's own valid token must not destroy it there.
@unlink($log);
$dataset_token = zfsmDestroyPreview('tank/data', 0)['token'];
same(true, empty(zfsmDeleteSnapshotsReviewed('tank/data', 0, $dataset_token)['succeeded']), 'a dataset is refused by the snapshot path');
same('', (string)@file_get_contents($log), 'and nothing is destroyed');

// Deleting the newest snapshot of a Read Only dataset: the review names it, as a copy builds on it (zfsmCopyBases); unread, it refuses.
same(array(), zfsmDestroyPreview('tank/data@daily', 0)['copy_bases'], 'a dataset that is not Read Only has none');
env(array('ZFSM_TEST_READONLY' => 'on'));
$newest = zfsmDestroyPreview('tank/data@a,daily', 0);
same(array(array('tank/data@daily'), true), array($newest['copy_bases'], $newest['can_proceed']), 'a Read Only one names its newest among those deleted, and may go ahead');
env(array('ZFSM_TEST_NEWER' => 'later'));
same(array(), zfsmDestroyPreview('tank/data@daily', 0)['copy_bases'], 'not while a newer snapshot stays');
env(array('ZFSM_TEST_NEWER' => '', 'ZFSM_TEST_READONLY' => ''));
$plain_token = zfsmDestroyPreview('tank/data@daily', 0)['token'];
env(array('ZFSM_TEST_COPY_READ_FAIL' => '1'));
$unread = zfsmDestroyPreview('tank/data@daily', 0);
same(array('Unable to check whether this deletes the newest snapshot of a copy', false, ''), array($unread['error'], $unread['can_proceed'], $unread['token']), 'a check that fails blocks, with no token');
@unlink($log);
same(true, empty(zfsmDeleteSnapshotsReviewed('tank/data@daily', 0, $plain_token)['succeeded']), 'nor goes ahead with one from before');
same('', (string)@file_get_contents($log), 'so nothing is deleted');
same(true, zfsmDestroyPreview('tank/data', 0)['can_proceed'], 'a dataset\'s destroy does not check');
env(array('ZFSM_TEST_ORIGIN_FAIL' => '1'));
same('Unable to check for clones and holds', zfsmDestroyPreview('tank/data@daily', 0)['error'], 'a review that failed first says why');
env(array('ZFSM_TEST_COPY_READ_FAIL' => '0', 'ZFSM_TEST_ORIGIN_FAIL' => '0'));

// A review counts the Sanoid and Syncoid snapshots it would remove, by how their names start.
same(2, zfsmDestroyPreview('tank/data@autosnap_2026-11-06_00:00:01_hourly,manual,syncoid_tower_2026-11-06:00:00:01-GMT08:00', 0)['automatic'], 'a bulk delete counts its Sanoid and Syncoid snapshots');
same(0, zfsmDestroyPreview('tank/data@daily,my_autosnap_x', 0)['automatic'], 'only a name that starts that way counts');
same(0, zfsmDestroyPreview('tank/autosnap_data', 0)['automatic'], 'a dataset named like one is not a snapshot');

// The boot pool is the pool of the ZFS dataset mounted at /boot.
$mounts = sys_get_temp_dir().'/zfsm-impact-mounts';
file_put_contents($mounts, "/dev/sda1 /boot vfat rw,noatime 0 0\n");
same('', zfsmBootPool($mounts), 'a USB stick at /boot is no boot pool');
file_put_contents($mounts, "overlay /boot overlay rw 0 0\n");
same('', zfsmBootPool($mounts), 'only a ZFS dataset at /boot names a pool');
same(null, zfsmBootPool($mounts.'-missing'), 'an unreadable mount list is not a list without a boot pool');
file_put_contents($mounts, "rootfs / rootfs rw 0 0\ncache/boot /mnt/boot zfs rw 0 0\nflash/boot\\040files /boot zfs rw,xattr 0 0\ncache/appdata /mnt/cache/appdata zfs rw 0 0\n");
same('flash', zfsmBootPool($mounts), 'the dataset mounted at /boot names its pool');
$GLOBALS['zfsm_mounts'] = $mounts;
same('flash', zfsmDestroyPreview('flash/boot files@daily', 0)['boot_pool'], 'a review on the boot pool names it');
same('flash', zfsmRollbackPreview('flash/boot files@daily')['boot_pool'], 'so does a rollback there');
same('', zfsmDestroyPreview('cache/boot', 0)['boot_pool'], 'another pool is not the boot pool');
file_put_contents($mounts, '');
same(null, zfsmBootPool($mounts), 'an empty mount list is a failed read: / is always mounted');
foreach (array('a destroy' => zfsmDestroyPreview('tank/data', 0), 'a rollback' => zfsmRollbackPreview('tank/data@daily')) as $kind => $blind) {
	same(array('Unable to read the mount list', false, ''), array($blind['error'], $blind['can_proceed'], $blind['token']), $kind.' review stops without the mount list');
}
unset($GLOBALS['zfsm_mounts']);
@unlink($mounts);

// Two newest snapshots both review as "nothing newer", so only the target tells their confirmations apart.
same(false, zfsmImpactToken('tank/a@x', 'plain', array(), array()) === zfsmImpactToken('tank/b@x', 'plain', array(), array()), 'a token confirms only the target that was reviewed');
// A leaf dataset lists the same with or without force, but force also unmounts: its token must not confirm a forced destroy.
env(array('ZFSM_TEST_LEAF' => '1'));
$plain = zfsmDestroyPreview('tank/data', 0);
same(zfsmDestroyPreview('tank/data', 1)['objects'], $plain['objects'], 'a leaf lists the same either way');
same(true, empty(zfsmDestroyReviewed('tank/data', 1, $plain['token'])['succeeded']), 'a review without force cannot confirm a forced destroy');
env(array('ZFSM_TEST_LEAF' => '0'));

// Rollback preview
$rollback = zfsmRollbackPreview('tank/data@daily');
same(array('tank/data@new', 'tank/data#mark'), $rollback['newer'], 'newer snapshots and bookmarks, compared as numbers: 1000 and 101 are after 100, 99 is not');
same(true, $rollback['can_proceed'], 'nothing blocks');
env(array('ZFSM_TEST_TXG_BOOKMARK' => 'zfsm-folder-0f0f0f0f'));
same($rollback['newer'], zfsmRollbackPreview('tank/data@daily')['newer'], 'a folder copy\'s own bookmark is not named: it goes unasked');
env(array('ZFSM_TEST_TXG_BOOKMARK' => ''));
same(array(), zfsmRollbackPreview('tank/data#x@y')['newer'], 'invalid name lists nothing');
same(false, zfsmRollbackPreview('tank/data@gone')['can_proceed'], 'a snapshot that vanished is refused');
env(array('ZFSM_TEST_CLONE' => 'tank/data@new'));
$blocked = zfsmRollbackPreview('tank/data@daily');
same(false, $blocked['can_proceed'], 'a clone of a newer snapshot blocks');
same(true, empty(zfsmRollbackReviewed('tank/data@daily', 1, $blocked['token'])['succeeded']), 'a blocked rollback cannot be confirmed with its own token');
env(array('ZFSM_TEST_CLONE' => ''));
env(array('ZFSM_TEST_TXG_FAIL' => '1'));
same(false, zfsmRollbackPreview('tank/data@daily')['can_proceed'], 'an unreadable list blocks');
env(array('ZFSM_TEST_TXG_FAIL' => '0'));
env(array('ZFSM_TEST_TXG_EXTRA' => 'syncoid_tower_2026-11-06:01:00:00-GMT08:00'));
same(1, zfsmRollbackPreview('tank/data@daily')['automatic'], 'a rollback counts the Syncoid snapshot it would remove');
// syncoid --no-sync-snap --create-bookmark names the bookmark after the snapshot it sent, usually Sanoid's.
env(array('ZFSM_TEST_TXG_BOOKMARK' => 'autosnap_2026-11-06_01:00:00_hourly'));
same(2, zfsmRollbackPreview('tank/data@daily')['automatic'], 'and the bookmark of a Sanoid snapshot, which rollback -r removes too');
env(array('ZFSM_TEST_TXG_EXTRA' => '', 'ZFSM_TEST_TXG_BOOKMARK' => ''));
$token = zfsmRollbackPreview('tank/data@daily')['token'];
env(array('ZFSM_TEST_TXG_EXTRA' => 'justnow'));
same(true, empty(zfsmRollbackReviewed('tank/data@daily', 1, $token)['succeeded']), 'a snapshot taken after the review refuses the rollback');
env(array('ZFSM_TEST_TXG_EXTRA' => ''));
same(false, empty(zfsmRollbackReviewed('tank/data@daily', 1, $token)['succeeded']), 'the matching review rolls back');
env(array('ZFSM_TEST_HOLDS' => '1'));
$held_newer = zfsmRollbackPreview('tank/data@old');
same(false, $held_newer['can_proceed'], 'zfs rollback -r would stop partway at a held newer snapshot, so the review blocks');
same(array('tank/data@daily'), $held_newer['held'], 'the held snapshot is named');
same(true, zfsmRollbackPreview('tank/data@daily')['can_proceed'], 'a hold on the target itself is not in the way');
$refused = zfsmRollbackReviewed('tank/data@old', 1, $held_newer['token']);
same(true, strpos(reset($refused['failed']), 'holds block') !== false, 'a blocked rollback says why: '.json_encode($refused));
env(array('ZFSM_TEST_HOLDS' => '0'));
env(array('ZFSM_TEST_ORIGIN_FAIL' => '1'));
same(false, zfsmRollbackPreview('tank/data@daily')['can_proceed'], 'an unreadable clone list blocks a rollback');
env(array('ZFSM_TEST_TXG_EXTRA' => 'latest'));
same(true, zfsmRollbackPreview('tank/data@latest')['can_proceed'], 'a rollback with nothing newer needs no clone list');
env(array('ZFSM_TEST_TXG_EXTRA' => ''));
$refused = zfsmDestroyReviewed('tank/data', 0, 'x');
same('Unable to check for clones and holds', reset($refused['failed']), 'a failed read is not reported as a changed review');
env(array('ZFSM_TEST_ORIGIN_FAIL' => '0'));
$refused = zfsmDestroyReviewed('tank/data', 0, 'x');
same(true, strpos(reset($refused['failed']), 'has changed') !== false, 'a stale token still says the list changed');
same(true, zfsmTxgIsNewer('18446744073709551615', '18446744073709551614'), 'near the top of 64 bits');

// Mount table parsing
$mountinfo = "36 35 0:30 / /mnt/x rw - zfs tank/data2 rw\n37 35 0:31 / /mnt/y rw - tmpfs tank/data rw\n";
same(array(), zfsmDatasetMounts($mountinfo, 'tank/data'), 'a similar name and another filesystem type do not match');
same(array(array('tank/data/child', '/x', array(), null)), zfsmDatasetMounts("36 35 0:30 / /x rw shared:1 - zfs tank/data/child rw\n", 'tank/data'), 'a child counts');
same(array(array('tank/data@snap', '/x', array(), null)), zfsmDatasetMounts("36 35 0:30 / /x rw - zfs tank/data@snap rw\n", 'tank/data'), 'a mounted snapshot counts');
same(array(array('tank/My Share', '/x', array(), null)), zfsmDatasetMounts("36 35 0:30 / /x rw - zfs tank/My\\040Share rw\n", 'tank/My Share'), 'a space in the name is decoded');
$shfs = "97 80 0:44 /data /media rw,relatime - fuse.shfs shfs rw,user_id=0\n";
same(true, zfsmMountinfoHasShare($shfs, array('/data')), 'a bind of the share');
same(true, zfsmMountinfoHasShare("97 80 0:44 /data/tv /tv rw - fuse.shfs shfs rw\n", array('/data')), 'a bind inside the share');
same(false, zfsmMountinfoHasShare($shfs, array('/dat')), 'a similar share name');
same(false, zfsmMountinfoHasShare("97 80 0:44 / /mnt/user rw - fuse.shfs shfs rw\n", array('/data')), 'binding all of /mnt/user is not a user of every share');
same(false, zfsmMountinfoHasShare("36 35 0:30 /data /x rw - zfs tank/data rw\n", array('/data')), 'only shfs counts here');
// A carriage return is no line end: a mountpoint, a bind's root or a property's value may hold one.
same(true, zfsmMountinfoHasShare("97 80 0:44 /da\rta /tv rw - fuse.shfs shfs rw\n", array("/da\rta")), 'a bind whose root holds a carriage return');
env(array('ZFSM_TEST_USERS_MOUNT' => "/mnt/cache/da\rta"));
same(array(array("/mnt/cache/da\rta" => '', "/mnt/user/da\rta" => "/mnt/cache/da\rta"), array("/da\rta"), array()), zfsmDatasetPaths('tank/data'), 'a mountpoint holding a carriage return is one path');
env(array('ZFSM_TEST_USERS_MOUNT' => ''));
same(array(array('name' => 'tank/a', 'mountpoint' => "/mnt/a\rb"), array('name' => 'tank/c', 'mountpoint' => "/mnt/c\r")), zfsmParseTable("tank/a\t/mnt/a\rb\ntank/c\t/mnt/c\r\n", array('name', 'mountpoint')), 'a carriage return stays in its row, as a value\'s last byte too');
same(array('/data', '/data/tv'), zfsmShareViews(array('/mnt/cache/data', '/mnt/cache/data/tv', '/mnt/cache', '/elsewhere/data')), 'share views: a pool root is no share');
same(array(), zfsmShareViews(array('/mnt/zfsm-preview/tank/data-preview-b', '/mnt/zfsm-preview/tank/data-preview-b/kid')), 'a snapshot preview\'s folder is no share');
same('a?b?; c?d', zfsmSafeText("a<b>\nc'd"), 'unsafe characters, and a new line becomes a separator');
same(500, strlen(zfsmSafeText(str_repeat('x', 900))), 'length cap');
same(array('T: tank succeeded', 'T: tank/x failed: nope', 'T: tank/y failed: see the dialog', 'T: tank/z: moved'),
	zfsmActionLogLines('T', array('succeeded' => array('tank' => 0), 'failed' => array('tank/x' => 'nope', 'tank/y' => array('a')), 'said' => array('tank/z' => 'moved'))),
	'one log line per subject, and a note with no failed');
same(array('abc' => 'plex', 'def' => 'my app'), zfsmContainerNames("abc plex\ndef my app\n"), 'container names');

// Who is using it: a real process with its working directory inside the mount
$children = array();
// A failed check exits at once; its sleepers must not outlive the test.
register_shutdown_function(function() use (&$children) { foreach ($children as $child) if (is_resource($child)) proc_terminate($child); });
$mount = sys_get_temp_dir().'/zfsm-users-'.getmypid();
mkdir($mount.'/in<b>ner', 0777, true);
env(array('ZFSM_TEST_USERS_MOUNT' => $mount));
$sleeper = proc_open(array('sleep', '20'), array(), $pipes, $mount.'/in<b>ner');
same(true, is_resource($sleeper), 'the test process started');
$children[] = $sleeper;
usleep(200000);
$status = proc_get_status($sleeper);
$users = zfsmDatasetUsers('tank/data');
$found = array_filter($users, function($user) use ($status) { return strpos($user, '(pid '.$status['pid'].')') !== false; });
same(1, count($found), 'the process using the mount is named: '.json_encode($users));
same(false, strpos(implode(' ', $users), '<'), 'a file name cannot put markup in the report: '.json_encode($users));

// Writes under /mnt/user, which on an Unraid server holds the user shares.
zfsmTestScratch('/mnt/user');
mkdir('/mnt/user/zfsm-share/inner', 0777, true);
mkdir('/mnt/zfsm-pool/zfsm-share', 0777, true);
env(array('ZFSM_TEST_USERS_MOUNT' => '/mnt/zfsm-pool/zfsm-share'));
$through = proc_open(array('sleep', '20'), array(), $pipes, '/mnt/user/zfsm-share/inner');
same(true, is_resource($through), 'the share test process started');
$children[] = $through;
usleep(200000);
$through_pid = proc_get_status($through)['pid'];
$found = function() use ($through_pid) { return count(array_filter(zfsmDatasetUsers('tank/data'), function($user) use ($through_pid) { return strpos($user, '(pid '.$through_pid.')') !== false; })); };
same(0, $found(), 'a process in a user share\'s folder that is on another disk does not use the dataset');
mkdir('/mnt/zfsm-pool/zfsm-share/inner');
same(1, $found(), 'and one in a folder it has is named');
proc_terminate($through);
proc_close($through);
exec('rm -rf /mnt/user/zfsm-share /mnt/zfsm-pool');
env(array('ZFSM_TEST_USERS_MOUNT' => $mount));

// Destroy's review says so before it starts; a snapshot's does not look.
$review = zfsmDestroyReview('tank/data', 0);
same(array(true, true), array($review['can_proceed'], strpos($review['users'], 'sleep (pid '.$status['pid'].') is using ') !== false), 'the review of a dataset in use: '.json_encode($review['users']));
same('', zfsmDestroyReview('tank/data@daily', 0)['users'], 'a snapshot\'s review');
env(array('ZFSM_TEST_USERS_LIST_FAIL' => '1'));
same(array(true, ''), array(count(zfsmDatasetUsers('tank/data')) > 0, zfsmDestroyReview('tank/data', 0)['users']), 'a check that could not be made is not a user');
env(array('ZFSM_TEST_USERS_LIST_FAIL' => '0'));

env(array('ZFSM_TEST_DESTROY_BUSY' => '1'));
$busy = zfsmExplainBusy(destroyDataset('tank/data', 0), 'tank/data');
same(true, strpos(reset($busy['failed']), 'Using it now') !== false && strpos(reset($busy['failed']), 'sleep') !== false, 'a busy failure says who: '.json_encode($busy));
same(1, preg_match("/^cannot unmount '[^']+': pool or dataset is busy; cannot destroy 'tank\\/data': dataset is busy\\. Using it now: [^.]*\\. Stop what uses it, then try again$/", reset($busy['failed'])), 'a busy failure says what to do, without the dry-run list: '.json_encode($busy));
$snapshot = reset(zfsmDeleteSnapshotsReviewed('tank/data@daily', 0, zfsmDestroyPreview('tank/data@daily', 0)['token'])['failed']);
same(1, preg_match('/dataset is busy\. Using it now: [^.]*$/', $snapshot), 'a snapshot\'s names who uses its dataset, as who holds the snapshot is not known: '.$snapshot);
proc_terminate($sleeper);
proc_close($sleeper);
usleep(100000);
$quiet = zfsmExplainBusy(destroyDataset('tank/data', 0), 'tank/data');
same(true, strpos(reset($quiet['failed']), 'No process') !== false, 'and says so when it finds nobody: '.json_encode($quiet));
env(array('ZFSM_TEST_DESTROY_BUSY' => '0', 'ZFSM_TEST_USERS_MOUNT' => ''));
$other = zfsmExplainBusy(array('succeeded' => array(), 'failed' => array('x' => 'permission denied')), 'tank/data');
same('permission denied', $other['failed']['x'], 'other failures are left alone');
$named = zfsmExplainBusy(array('succeeded' => array(), 'failed' => array('tank/busybox' => "cannot unmount '/mnt/tank/busybox': permission denied")), 'tank/busybox');
same("cannot unmount '/mnt/tank/busybox': permission denied", $named['failed']['tank/busybox'], 'and one whose name holds busy');
$quoted = zfsmExplainBusy(array('succeeded' => array(), 'failed' => array('tank/my dataset is busy' => "Key load error: Incorrect key provided for 'tank/my dataset is busy'.")), 'tank/my dataset is busy');
same("Key load error: Incorrect key provided for 'tank/my dataset is busy'.", $quoted['failed']['tank/my dataset is busy'], 'and one whose name holds dataset is busy');
$plain = zfsmExplainBusy(array('succeeded' => array(), 'failed' => array('tank/my is busy@b' => 'Nothing was switched: tank/my is busy is locked. Unlock it first')), 'tank/my is busy');
same('Nothing was switched: tank/my is busy is locked. Unlock it first', $plain['failed']['tank/my is busy@b'], 'and the plugin\'s own words naming it');
foreach (array("Key unload error: 'tank/data' is busy.", 'cannot destroy snapshot tank/data@s: dataset is busy', "cannot mount 'tank/data': mountpoint or dataset is busy") as $said) {
	$explained = zfsmExplainBusy(array('succeeded' => array(), 'failed' => array('tank/data' => $said)), 'tank/data');
	same(1, preg_match('/^'.preg_quote(rtrim($said, '.'), '/').'\. (?:Using it now|No process)/', $explained['failed']['tank/data']), 'zfs\'s busy is explained: '.json_encode($explained));
}
// Nobody found: a key unload says what else holds a key; an unmount names a dataset mounted inside the folder but not below it by name (Edit
// Dataset can put one there), as the host's mounts list it.
env(array('ZFSM_TEST_USERS_MOUNT' => $mount.'/z'));
same("Key unload error: 'tank/data/z' is busy. No process using its files could be found: a volume that uses its key may be open, such as a running VM's disk.",
	zfsmBusyExplained("Key unload error: 'tank/data/z' is busy.", 'tank/data/z'), 'a busy key unload: what else may hold its key');
$GLOBALS['zfsm_root'] = $mount.'/root';
mkdir($mount.'/root/proc/self', 0777, true);
$mountinfo = function($lines) use ($mount) { file_put_contents($mount.'/root/proc/self/mountinfo', implode("\n", $lines)."\n"); };
$ours = array('40 30 0:40 / /mnt/tank/data/z rw - zfs tank/data/z rw', '41 40 0:41 / /mnt/tank/data/z/c rw - zfs tank/data/z/c rw',
	'42 40 0:42 / /mnt/tank/data/z/.zfs/snapshot/s ro - zfs tank/data/z@s ro', '43 30 0:43 / /mnt/tank/data/zz rw - zfs tank/data/zz rw');
$busy = "cannot unmount '/mnt/tank/data/z/c': pool or dataset is busy";
$nobody = $busy.'. No process using it could be found; a reboot may clear a stale mount.';
$mountinfo(array_merge($ours, array('44 41 0:44 / /mnt/tank/data/z/c/my\\040a rw - zfs tank/data/my\\040a rw')));
same($busy.'. tank/data/my a is mounted inside the folder of tank/data/z/c, but is not below it by name, so zfs leaves it mounted: move its mountpoint or unmount it first.',
	zfsmBusyExplained($busy, 'tank/data/z'), 'one mounted inside its folder, not below it by name, is named with the nearest folder');
same("cannot destroy snapshot tank/data/z@s: dataset is busy. No process using it could be found; a reboot may clear a stale mount.",
	zfsmBusyExplained('cannot destroy snapshot tank/data/z@s: dataset is busy', 'tank/data/z'), 'a busy destroy, as of a held snapshot: none named');
$elsewhere = "cannot unmount '/mnt/tank/data/z/d': pool or dataset is busy";
same($elsewhere.'. No process using it could be found; a reboot may clear a stale mount.', zfsmBusyExplained($elsewhere, 'tank/data/z'), 'one mounted inside another folder than the busy one is not named');
$mountinfo(array("40 30 0:40 / /mnt/tank/Dean's\\040Files rw - zfs tank/data/z rw", "44 41 0:44 / /mnt/tank/Dean's\\040Files/a rw - zfs tank/a rw"));
same(1, preg_match('/busy\. tank\/a is mounted inside the folder of tank\/data\/z, /', zfsmBusyExplained("cannot unmount '/mnt/tank/Dean's Files': pool or dataset is busy", 'tank/data/z')), 'a folder with an apostrophe');
env(array('ZFSM_TEST_DESTROY_BUSY' => '1'));
$mountinfo(array('40 30 0:40 / /mnt/tank/data/z/child rw - zfs tank/data/z/child rw', '44 41 0:44 / /mnt/tank/data/z/child/a rw - zfs tank/a rw'));
same("cannot unmount '/mnt/tank/data/z/child': pool or dataset is busy; cannot destroy 'tank/data/z': dataset is busy. tank/a is mounted inside the folder of tank/data/z/child, but is not below it by name, so zfs leaves it mounted: move its mountpoint or unmount it first.",
	zfsmExplainBusy(destroyDataset('tank/data/z', 1), 'tank/data/z')['failed']['tank/data/z'], 'a destroy that zfs itself found busy names it');
env(array('ZFSM_TEST_DESTROY_BUSY' => '0'));
$mountinfo($ours);
same($nobody, zfsmBusyExplained($busy, 'tank/data/z'), 'those below it by name, its snapshots and a folder whose name only starts the same are not');
unlink($mount.'/root/proc/self/mountinfo');
same($nobody, zfsmBusyExplained($busy, 'tank/data/z'), 'the mounts unread: none named');
unset($GLOBALS['zfsm_root']);
env(array('ZFSM_TEST_USERS_MOUNT' => ''));

// A process that exits between its two /proc reads must not hide the rest of its namespace. Fake pids above Linux's pid_max (4194304), so
// none is this PHP's own (zfsmDatasetUsers skips getmypid()).
$proc = sys_get_temp_dir().'/zfsm-proc-'.getmypid();
foreach (array('4194400', '4194401') as $fake_pid) {
	mkdir($proc.'/'.$fake_pid.'/ns', 0777, true);
	symlink('mnt:[4026999999]', $proc.'/'.$fake_pid.'/ns/mnt');
	file_put_contents($proc.'/'.$fake_pid.'/comm', "app\n");
}
file_put_contents($proc.'/4194401/mountinfo', "36 25 0:32 / /mnt/tank/data rw,relatime - zfs tank/data rw\n");
same(array('process app (pid 4194401) has it mounted'), zfsmDatasetUsers('tank/data', $proc), 'the next process in a namespace answers for one that exited');
// A failed mountpoint list is not an empty one.
env(array('ZFSM_TEST_USERS_LIST_FAIL' => '1'));
same(array('(zfs could not list its mountpoints, so open files were not checked)', 'process app (pid 4194401) has it mounted'), zfsmDatasetUsers('tank/data', $proc), 'a failed mountpoint list says so');
env(array('ZFSM_TEST_DESTROY_BUSY' => '1'));
$unlisted = zfsmExplainBusy(destroyDataset('tank/data', 0), 'tank/data');
same(false, strpos(reset($unlisted['failed']), 'No process'), 'a failed list must not report that nobody uses it: '.json_encode($unlisted));
env(array('ZFSM_TEST_USERS_LIST_FAIL' => '0', 'ZFSM_TEST_DESTROY_BUSY' => '0'));
// The mounts of a server and of containers on it, as Unraid 7.4.1 has them: which of them an unmount on the server leaves in use.
mkdir($proc.'/self', 0777, true);
$server = "45 1 0:2 /mnt /mnt rw shared:1 - rootfs rootfs rw\n60 45 0:48 / /mnt/tank rw shared:16 - zfs tank rw\n61 60 0:102 / /mnt/tank/data rw shared:54 - zfs tank/data rw\n";
file_put_contents($proc.'/self/mountinfo', $server);
mkdir($proc.'/4194401/fd', 0777, true);
$used = function($mountinfo, $open = '') use ($proc) {
	file_put_contents($proc.'/4194401/mountinfo', $mountinfo);
	@unlink($proc.'/4194401/fd/3');
	if ($open !== '') symlink($open, $proc.'/4194401/fd/3');
	return zfsmDatasetUsers('tank/data', $proc);
};
$root = "90 80 0:94 / / rw master:27 - overlay overlay rw\n";
$slave = $root."91 90 0:48 / /up ro master:16 - zfs tank rw\n92 91 0:102 / /up/data ro master:54 - zfs tank/data rw\n";
same(array(), $used($slave), 'a container that maps a folder above with Slave lets go of it with the server');
same(array('process app (pid 4194401) is using /up/data/file'), $used($slave, '/up/data/file'), 'but not while it has a file open there');
same(array(), $used($slave, '/up/other/file'), 'one open elsewhere does not count');
same(array('process app (pid 4194401) has it mounted'), $used($root."92 90 0:102 / /data ro master:54 - zfs tank/data rw\n"), 'one that maps the dataset itself with Slave keeps it');
same(array('process app (pid 4194401) has it mounted'), $used(str_replace(array(' master:16', ' master:54'), '', $slave)), 'so does one that maps a folder above without Slave');
same(array('process app (pid 4194401) has it mounted'), $used($slave."93 90 0:102 / /data ro - zfs tank/data rw\n"), 'and one that maps it both ways');
same(array('process app (pid 4194401) has it mounted'), $used($slave."93 91 0:102 / /up/alias rw master:54 - zfs tank/data rw\n"), 'or maps it to another folder in that one: only the one at the server\'s place goes');
$deep = $root."91 90 0:2 /mnt /pools rw master:1 - rootfs rootfs rw\n92 91 0:48 / /pools/tank rw master:16 - zfs tank rw\n93 92 0:102 / /pools/tank/data rw master:54 - zfs tank/data rw\n";
same(array(), $used($deep), 'one that maps /mnt itself with Slave lets go of it too');
file_put_contents($proc.'/self/mountinfo', strstr($server, '61 60', true));
same(array('process app (pid 4194401) has it mounted'), $used($slave), 'and one that still has it when the server does not');
file_put_contents($proc.'/self/mountinfo', $server);
same(array('process app (pid 4194401) has it mounted'), $used(str_replace('tank/data rw', 'tank/data/kid rw', $slave)), 'or has another one of those below it');
exec('rm -rf '.escapeshellarg($proc));

// Who would stay on a renamed folder (zfsmFolderUsers): /proc as it is on Unraid 7.4.1 with a container of each kind and a VM, whose namespace is a
// copy of the server's. /mnt/user, a tmpfs here, stands for the pool the folder is in.
$folder = '/mnt/user/zfsm-share/app';
mkdir($folder, 0777, true);
$device = trim((string)shell_exec('mountpoint -d /mnt/user'));
same(1, preg_match('/^\d+:\d+$/', $device), 'the device of /mnt/user, as mountinfo writes it: '.$device);
$pool = "52 45 $device / /mnt/user rw shared:8 - zfs tank rw";
$copy = "52 45 $device / /mnt/user rw master:8 - zfs tank rw";
foreach (array('db', 'disk.img', 'film.mkv', 'vdisk1.img', 'docker.img', 'late') as $file) touch($folder.'/'.$file);
$shares = '63 45 0:51 / /mnt/zfsm-user rw - fuse.shfs shfs rw';
$docker = "64 1 $device /zfsm-share/app /var/lib/docker rw - zfs tank rw";
$GLOBALS['zfsm_root'] = $proc.'-root';
$used = function($processes, $mounts, $images = array()) use ($proc, $folder, &$kinds) {
	exec('rm -rf '.escapeshellarg($proc).' '.escapeshellarg($proc.'-root'));
	mkdir($proc.'/self', 0777, true);
	file_put_contents($proc.'/self/mountinfo', implode("\n", $mounts)."\n");
	foreach ($images as $number => $image) {
		mkdir($proc.'-root/sys/class/block/loop'.$number.'/loop', 0777, true);
		file_put_contents($proc.'-root/sys/class/block/loop'.$number.'/loop/backing_file', $image."\n");
	}
	foreach ($processes as $number => $process) {
		$base = $proc.'/'.(4194400 + $number);
		mkdir($base.'/ns', 0777, true);
		mkdir($base.'/fd');
		symlink($process['namespace'] ?? readlink('/proc/self/ns/mnt'), $base.'/ns/mnt');
		symlink('/', $base.'/cwd');
		file_put_contents($base.'/comm', ($process['name'] ?? 'app')."\n");
		if (isset($process['command'])) file_put_contents($base.'/cmdline', implode("\0", $process['command'])."\0");
		file_put_contents($base.'/cgroup', '0::'.(isset($process['container']) ? '/docker/'.str_repeat($process['container'], 64) : '/')."\n");
		if (isset($process['mounts'])) file_put_contents($base.'/mountinfo', implode("\n", $process['mounts'])."\n");
		foreach ($process['open'] ?? array() as $fd => $file) symlink($file, $base.'/fd/'.$fd);
	}
	$kinds = zfsmFolderUsers($folder, $proc);
	return $kinds === null ? null : array_keys($kinds);
};
$container = function($letter, $mounts, $open = array()) { return array('namespace' => 'mnt:['.$letter.']', 'container' => $letter, 'mounts' => $mounts, 'open' => $open); };
same(array(), $used(array(array()), array($pool, $shares)), 'nobody uses it');
same(array('container aaaaaaaaaaaa has it or part of it mounted', 'container bbbbbbbbbbbb may be using it through /mnt/user', 'container cccccccccccc is using /data/app/db', 'container ffffffffffff has a folder above it mounted, and would find it empty'), $used(array(
	$container('a', array("70 1 $device /zfsm-share/app /config rw - zfs tank rw"), array('/config/log')),
	$container('a', array("70 1 $device /zfsm-share/app /config rw - zfs tank rw"), array('/config/log')),
	$container('b', array('71 1 0:51 /zfsm-share/app/sub /config rw - fuse.shfs shfs rw')),
	$container('c', array("72 1 $device /zfsm-share /data rw master:8 - zfs tank rw"), array('/data/other/db')),
	$container('c', array("72 1 $device /zfsm-share /data rw master:8 - zfs tank rw"), array('/dev/null', '/data/app/db')),
	$container('c', array("72 1 $device /zfsm-share /data rw master:8 - zfs tank rw"), array('/data/app/log')),
	$container('d', array("73 1 $device /zfsm-share /data rw shared:9 master:8 - zfs tank rw", '74 1 0:51 / /shares rw - fuse.shfs shfs rw'), array('/data/application/db', '/app/db', '/shares/zfsm-share/app/on another disk')),
	$container('e', array("75 1 $device /zfsm-share/application /config rw - zfs tank rw", '76 1 0:99 /zfsm-share/app /other rw - zfs other rw'), array('/config/db', '/other/db')),
	$container('f', array("77 1 $device /zfsm-share /data rw - zfs tank rw")),
	array('namespace' => 'mnt:[in f]') + $container('f', array("78 1 $device /zfsm-share /config rw - zfs tank rw")),
), array($pool, $shares)), 'a container it is mounted in, through the pool or the user shares, with a file open in it, or that would not see a dataset made there; each once, and no other');
same(array(str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), str_repeat('f', 64)), array_values($kinds), 'each with the container a convert would stop');
$private = "52 45 $device / /mnt/user rw - zfs tank rw";
same(array('container aaaaaaaaaaaa has a folder above it mounted, and would find it empty'), $used(array($container('a', array($private))), array($pool)), 'a container\'s own mount of it at the path the server has it');
same(array(), $used(array(array('namespace' => 'mnt:[vm]', 'mounts' => array($private))), array($private)), 'a VM\'s copy of a mount the server does not share, as outside /mnt');
same(array($folder.'/db is open through /mnt/user', 'a computer on the network (process smbd, pid 4194401) is using /mnt/zfsm-user/zfsm-share/app'), $used(array(
	array('name' => 'shfs', 'open' => array($folder.'/db')),
	array('name' => 'smbd[192.0.2.10', 'open' => array('/mnt/zfsm-user/zfsm-share/app')),
), array($pool, $shares)), 'a file open through the user shares names no process to stop, and one open over the network says so');
same(array('shfs', ''), array_values($kinds), 'and neither is a container');
same(array('process app (pid 4194400) is using /mnt/zfsm-user/zfsm-share/app/disk.img', 'process app (pid 4194401) is using '.$folder.'/film.mkv', 'VM Windows 11 is using '.$folder.'/vdisk1.img'), $used(array(
	array('open' => array('/mnt/zfsm-user/zfsm-share/app/disk.img')),
	array('open' => array($folder.'/film.mkv')),
	array('namespace' => 'mnt:[gone]'),
	array('namespace' => 'mnt:[vm]', 'mounts' => array($copy, $shares), 'open' => array($folder.'/vdisk1.img'), 'name' => 'qemu-system-x86', 'command' => array('/usr/local/sbin/qemu-system-x86_64', '-name', 'guest=Windows 11,debug-threads=on', '-uuid', '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0')),
), array($pool, $shares)), 'each process of this server, through the user shares too, and a VM by its disk; one that just exited is no user');
same(array('', '', '0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0'), array_values($kinds), 'and the VM a convert would shut down');
same(array('this server has it or part of it mounted at /var/lib/docker', 'process app (pid 4194400) is using /var/lib/docker/image/db'), $used(array(
	array('open' => array('/var/lib/docker/image/db')),
	array('namespace' => 'mnt:[vm]', 'mounts' => array($copy, $docker)),
), array($pool, $docker)), 'the folder Docker keeps its data in: this server has it mounted, a VM\'s copy of that mount does not count');
same(array('', ''), array_values($kinds), 'which no container is stopped for');
same(array('this server has a disk image mounted from '.$folder.'/libvirt.img', 'this server has a disk image mounted from /mnt/zfsm-user/zfsm-share/app/docker.img'),
	$used(array(), array($pool, $shares), array($folder.'/libvirt.img', '/boot/bzmodules', '/mnt/zfsm-user/zfsm-share/app/docker.img', $folder.'lication/docker.img')), 'a mounted disk image, by either path');
// What the kernel's iSCSI target has open, its info as Linux 7.3 writes it: an image file has two spaces in its name, one was given through a link, one is in a folder beside this one, one is a volume.
$used(array(), array($pool, $shares));
symlink($folder, $proc.'-link');
$target = $proc.'-root/sys/kernel/config/target/core';
$head = "Status: DEACTIVATED  Max Queue Depth: 0  SectorSize: 512  HwMaxSectors: 16384\n        ";
foreach (array('fileio_0/games' => 'TCM FILEIO ID: 0        File: '.$folder."/my  Size: 1  Mode: disk.img  Size: 16777216  Mode: O_DSYNC Async: 0\n",
	'fileio_1/shared' => "TCM FILEIO ID: 1        File: /mnt/zfsm-user/zfsm-share/app/docker.img  Size: 16777216  Mode: Buffered-WCE Async: 0\n",
	'fileio_3/typed' => 'TCM FILEIO ID: 3        File: '.$proc."-link//late  Size: 16777216  Mode: O_DSYNC Async: 0\n",
	'fileio_2/beside' => 'TCM FILEIO ID: 2        File: '.$folder."lication/docker.img  Size: 16777216  Mode: O_DSYNC Async: 0\n",
	'iblock_0/vol' => "iBlock device: zd0  UDEV PATH: /dev/zd0  readonly: 0\n  exclusive: 1\n        Major: 230 Minor: 0  CLAIMED: IBLOCK\n",
	'iblock_1/new' => "  readonly: 0\n  exclusive: 1\n        Major: 0 Minor: 0\n") as $name => $info) {
	mkdir($target.'/'.$name, 0777, true);
	file_put_contents($target.'/'.$name.'/info', $head.$info);
}
mkdir($target.'/alua/lu_gps/default_lu_gp', 0777, true);
$open = 'this server has a disk image open for iSCSI from ';
same(array($open.$folder.'/my  Size: 1  Mode: disk.img' => '', $open.'/mnt/zfsm-user/zfsm-share/app/docker.img' => '', $open.$folder.'/late' => ''), zfsmFolderUsers($folder, $proc), 'a disk image the iSCSI target has open, by each path; no container is stopped for it');
// The folder's file is on each one after the first 4096 as they are listed, whatever that order is.
$open = array_fill(0, 4200, '/dev/null');
same(array(), $used(array(array('open' => $open)), array($pool)), 'a process with many files open elsewhere');
foreach (array_slice(glob($proc.'/4194400/fd/*', GLOB_NOSORT), 4096) as $fd) $open[(int)basename($fd)] = $folder.'/late';
same(array('process app (pid 4194400) is using '.$folder.'/late'), $used(array(array('open' => $open)), array($pool)), 'each open file is looked at: a process on Unraid can have over 5000');
same(null, zfsmFolderUsers($folder, $proc, -1), 'not all looked at in time is not nobody');
$used(array(array()), array($pool, $shares, $docker));
same(array('this server has it or part of it mounted at /var/lib/docker', '(stopped looking after -1 seconds, there may be more)'), array_keys(zfsmFolderUsers($folder, $proc, -1)), 'and those found by then are named');
same(null, $used(array(), array('30 1 0:99 / / rw - zfs other rw')), 'nor is a folder that is in none of the mounts');
same(null, zfsmFolderUsers($folder.'/gone', $proc), 'nor one that is gone');
unset($GLOBALS['zfsm_root']);
exec('rm -rf '.escapeshellarg($proc).' '.escapeshellarg($proc.'-root').' /mnt/user/zfsm-share');

echo "destroy and rollback review tests passed\n";
