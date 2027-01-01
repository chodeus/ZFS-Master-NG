<?php

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';

// name => [POST, Destructive Mode, exclusion pattern, expected]
$cases = array(
	'rollback_newer' => array(array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/data@daily', 'destroy_newer' => '1'), '0', '', 'blocked'),
	'destroy_recursive' => array(array('cmd' => 'destroysnapshot', 'snapshot' => 'tank/data@daily', 'recursive' => '1'), '0', '', 'blocked'),
	'destroy_dataset' => array(array('cmd' => 'destroydataset', 'zdataset' => 'tank/data', 'force' => '0'), '0', '', 'blocked'),
	'rename_dataset' => array(array('cmd' => 'renamedataset', 'zdataset' => 'tank/data', 'newname' => 'tank/data2', 'force' => '0'), '0', '', 'blocked'),
	'edit_property' => array(array('cmd' => 'editdatasetproperty', 'zdataset' => 'tank/data', 'property' => 'compression', 'value' => 'lz4'), '0', '', 'blocked'),
	'convert' => array(array('cmd' => 'convertdirectory', 'directory' => '/mnt/tank/data', 'pool' => 'tank', 'clone' => '1', 'stop' => ''), '0', '', 'blocked'),
	'preview_schedule_convert' => array(array('cmd' => 'previewscheduleconvert', 'zdataset' => 'tank/data'), '0', '', 'blocked'),
	'make_permanent' => array(array('cmd' => 'makepermanent', 'zdataset' => 'tank/data', 'token' => 'stale'), '0', '', 'blocked'),
	'edit_with_mode' => array(array('cmd' => 'editdatasetproperty', 'zdataset' => 'tank/data', 'property' => 'compression', 'value' => 'lz4'), '1', '', 'allowed'),
	'rename_snapshot' => array(array('cmd' => 'renamesnapshot', 'snapshot' => 'tank/data@daily', 'newname' => 'weekly'), '0', '', 'allowed'),
	'note_snapshot' => array(array('cmd' => 'snapshotnote', 'snapshot' => 'tank/data@daily', 'note' => ''), '0', '', 'allowed'),
	'rollback_plain' => array(array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/data@daily', 'destroy_newer' => '0'), '0', '', 'allowed'),
	'destroy_plain' => array(array('cmd' => 'destroysnapshot', 'snapshot' => 'tank/data@daily', 'recursive' => '0'), '0', '', 'allowed'),
	'newer_with_mode' => array(array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/data@daily', 'destroy_newer' => '1'), '1', '', 'allowed'),
	'invalid_exclusion' => array(array('cmd' => 'inventory'), '1', 'tank/(', 'warned'),
	'lua_exclusion' => array(array('cmd' => 'inventory'), '1', 'tank/d%a+$', 'filtered'),
	'encrypt_other_value' => array(array('cmd' => 'createdataset', 'data' => array('zpool' => 'tank', 'name' => 'secure', 'mount' => 'yes', 'encryption' => 'on', 'passphrase' => '')), '0', '', 'refused'),
	'encrypt_inherit_passphrase' => array(array('cmd' => 'createdataset', 'data' => array('zpool' => 'tank', 'name' => 'secure', 'mount' => 'yes', 'encryption' => 'yes', 'passphrase' => 'inherit')), '0', '', 'refused'),
	'encrypt_no_passphrase' => array(array('cmd' => 'createdataset', 'data' => array('zpool' => 'tank', 'name' => 'secure', 'mount' => 'yes', 'encryption' => 'yes', 'passphrase' => '')), '0', '', 'refused'),
	'snapshot_route_dataset' => array(array('cmd' => 'destroysnapshot', 'snapshot' => 'tank/data', 'recursive' => '0'), '0', '', 'not_snapshot'),
	'destroy_several' => array(array('cmd' => 'destroysnapshot', 'snapshot' => "tank/data@daily\ntank/data/child@daily", 'recursive' => '0'), '0', '', 'allowed'),
	'destroy_several_dataset' => array(array('cmd' => 'destroysnapshot', 'snapshot' => "tank/data@daily\ntank/data/child", 'recursive' => '0', 'token' => 'any'), '0', '', 'not_list'),
	'destroy_unreviewed' => array(array('cmd' => 'destroysnapshot', 'snapshot' => 'tank/data@daily', 'recursive' => '0', 'token' => 'stale'), '0', '', 'unreviewed'),
	'preview_destroy' => array(array('cmd' => 'previewdestroy', 'target' => 'tank/data', 'force' => '0'), '0', '', 'previewed'),
	'preview_rollback' => array(array('cmd' => 'previewrollback', 'snapshot' => 'tank/data@daily'), '0', '', 'previewed'),
	'diff_snapshot' => array(array('cmd' => 'diffsnapshot', 'snapshot' => 'tank/data@daily'), '0', '', 'diffed'),
	'preview_convert' => array(array('cmd' => 'previewconvert', 'directory' => '/mnt/tank/no such folder', 'pool' => 'tank'), '0', '', 'review_refused'),
	'accept_inside_pool' => array(array('cmd' => 'validateaccept', 'dataset' => 'backup/replicas'), '0', '', 'accept_valid'),
	'accept_pool_top' => array(array('cmd' => 'validateaccept', 'dataset' => 'backup'), '0', '', 'accept_invalid'),
	'accept_padded' => array(array('cmd' => 'validateaccept', 'dataset' => " backup/replicas \n"), '0', '', 'accept_valid'),
	'accept_missing' => array(array('cmd' => 'validateaccept', 'dataset' => 'tank/secure'), '0', '', 'accept_missing'),
	'accept_unread' => array(array('cmd' => 'validateaccept', 'dataset' => 'tank/locked'), '0', '', 'accept_unread'),
	'keep_read' => array(array('cmd' => 'validatekeep', 'keep' => ' 24 7D, 4w '), '0', '', 'keep_read'),
	'keep_unread' => array(array('cmd' => 'validatekeep', 'keep' => ' 7d 7d '), '0', '', 'keep_unread'),
	'snapname_refused' => array(array('cmd' => 'validatesnapname', 'pattern' => '\\x/', 'prefix' => 'a', 'utc' => '1'), '0', '', 'snapname_refused'),
	'snapname_read' => array(array('cmd' => 'validatesnapname', 'pattern' => 'Y-m-d-His', 'prefix' => 'auto-', 'utc' => '0'), '0', '', 'snapname_read'),
	'snapname_blank' => array(array('cmd' => 'validatesnapname', 'pattern' => '', 'prefix' => '', 'utc' => ''), '0', '', 'snapname_read'),
	'names' => array(array('cmd' => 'datasetnames'), '0', '', array('names' => array('tank', 'tank/data', 'backup/My copies'))),
	'names_excluded' => array(array('cmd' => 'datasetnames'), '0', 'tank/d%a+$', array('names' => array('tank', 'backup/My copies'))),
	'names_unread' => array(array('cmd' => 'datasetnames'), '0', '', array('names' => null)),
);

// ZFSMAdmin.php sets its own $name, so the case name needs another variable.
$case = $argv[1] ?? '';
if (!isset($cases[$case])) exit(2);
list($post, $destructive, $exclusion, $expected) = $cases[$case];
putenv('ZFSM_TEST_DESTRUCTIVE='.$destructive);
putenv('ZFSM_TEST_EXCLUSION='.$exclusion);
putenv('ZFSM_TEST_LAZY=0');
putenv('ZFSM_TEST_MISSING_DATASET=tank/secure');
putenv('ZFSM_TEST_LIST_FAIL='.($case === 'names_unread' ? 'filesystem' : 'tank/locked'));
$docroot = getenv('ZFSM_TEST_DOCROOT') ?: '/usr/local/emhttp';
$_SERVER['DOCUMENT_ROOT'] = $docroot;
$_POST = $post;

require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
if (($_POST['cmd'] ?? '') === 'rollbacksnapshot') $_POST['token'] = zfsmRollbackPreview($_POST['snapshot'])['token'];
if (($_POST['cmd'] ?? '') === 'destroysnapshot' && !isset($_POST['token'])) $_POST['token'] = zfsmDestroyPreview($_POST['snapshot'], $_POST['recursive'])['token'];

ob_start();
require $docroot.'/plugins/zfs.master/backend/ZFSMAdmin.php';
$answer = json_decode(ob_get_clean(), true);

$passed = false;
if ($expected === 'blocked') $passed = empty($answer['succeeded']) && strpos(implode(' ', $answer['failed'] ?? array()), 'Destructive Mode') !== false;
if ($expected === 'refused') $passed = empty($answer['succeeded']) && preg_match('/passphrase|Yes or No/', implode(' ', $answer['failed'] ?? array())) === 1;
if ($expected === 'previewed') $passed = !empty($answer['can_proceed']) && !empty($answer['token']);
if ($expected === 'review_refused') $passed = ($answer['can_proceed'] ?? null) === false && ($answer['error'] ?? '') !== '';
if ($expected === 'diffed') $passed = count($answer['changes'] ?? array()) === 5 && ($answer['truncated'] ?? null) === false && ($answer['changes'][1]['path'] ?? '') === '/mnt/tank/data/café';
if ($expected === 'not_snapshot') $passed = empty($answer['succeeded']) && strpos(implode(' ', $answer['failed'] ?? array()), 'Snapshot does not exist') !== false;
if ($expected === 'not_list') $passed = $answer['succeeded'] === array() && $answer['failed'] === array('Snapshots of 2 datasets' => 'Invalid list of snapshots');
if ($expected === 'unreviewed') $passed = empty($answer['succeeded']) && strpos(implode(' ', $answer['failed'] ?? array()), 'please review') !== false;
if ($expected === 'allowed') $passed = !empty($answer['succeeded']) && empty($answer['failed']);
$accept = array('accept_valid' => array('valid' => true, 'missing' => false), 'accept_invalid' => array('valid' => false, 'missing' => null),
	'accept_missing' => array('valid' => true, 'missing' => true), 'accept_unread' => array('valid' => true, 'missing' => null));
if (is_string($expected) && isset($accept[$expected])) $passed = $answer === $accept[$expected];
if (is_array($expected)) $passed = $answer === $expected;
if ($expected === 'keep_read') $passed = $answer === array('warning' => '');
if ($expected === 'keep_unread') $passed = $answer === array('warning' => '"7d 7d" is not read, so all stay: give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all');
if ($expected === 'snapname_read') $passed = $answer === array('warning' => '');
if ($expected === 'snapname_refused') $passed = $answer === array('warning' => 'Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses, such as @ax/: a name may hold only letters, digits, spaces and _ . : -, and with its dataset and @ be up to 255 long');
if ($expected === 'warned') $passed = !empty($answer['data']['warning']) && isset($answer['data']['datasets']['tank']['child']['tank/data']);
if ($expected === 'filtered') $passed = !isset($answer['data']['datasets']['tank']['child']['tank/data']) && isset($answer['data']['datasets']['tank']['child']['tank/vol']);
if (!$passed) {
	fwrite(STDERR, $case.' failed: '.json_encode($answer)."\n");
	exit(1);
}
echo $case." gate passed\n";
