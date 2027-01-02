<?php

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require __DIR__.'/fixtures/schedule_rows.php';

$routes = array(
	'createdataset' => array('cmd' => 'createdataset', 'data' => array('zpool' => 'tank', 'name' => 'new', 'mount' => 'yes', 'encryption' => 'no', 'quota' => '', 'quotaunit' => 'G')),
	'editdatasetproperty' => array('cmd' => 'editdatasetproperty', 'zdataset' => 'tank/data', 'property' => 'compression', 'value' => 'zstd'),
	'snapshotdataset' => array('cmd' => 'snapshotdataset', 'zdataset' => 'tank/data', 'recursive' => '1'),
	'snapshotdataset_utc' => array('cmd' => 'snapshotdataset', 'zdataset' => 'tank/data', 'recursive' => '0'),
	'snapshotclash' => array('cmd' => 'snapshotdataset', 'zdataset' => 'tank/data', 'recursive' => '0'),
	'snapshotdatasetnote' => array('cmd' => 'snapshotdataset', 'zdataset' => 'tank/data', 'recursive' => '0', 'note' => ' Before the update '),
	'snapshotnote' => array('cmd' => 'snapshotnote', 'snapshot' => 'tank/data@daily', 'note' => " Before the update \n"),
	'snapshotnotewrong' => array('cmd' => 'snapshotnote', 'snapshot' => 'tank/data@daily', 'note' => "before\tafter"),
	'rollbacksnapshot' => array('cmd' => 'rollbacksnapshot', 'snapshot' => 'tank/data@daily', 'destroy_newer' => '0'),
	'renamesnapshot' => array('cmd' => 'renamesnapshot', 'snapshot' => 'tank/data@daily', 'newname' => 'renamed'),
	'destroysnapshot' => array('cmd' => 'destroysnapshot', 'snapshot' => 'tank/data@daily', 'recursive' => '0'),
	'destroydataset' => array('cmd' => 'destroydataset', 'zdataset' => 'tank/data', 'force' => '1'),
	'previewrewrite' => array('cmd' => 'previewrewrite', 'zdataset' => 'tank/vol'),
	'rewritedataset' => array('cmd' => 'rewritedataset', 'zdataset' => 'tank/vol'),
	'previewrewritefolder' => array('cmd' => 'previewrewrite', 'directory' => '/no/dataset'),
	'rewritefolder' => array('cmd' => 'rewritedataset', 'directory' => '/no/dataset'),
	'previewreplicate' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data'),
	'previewreplicateopen' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => '', 'opening' => '1'),
	'replicatedataset' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'nowhere/data'),
	'previewcryptopen' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => '', 'opening' => '1'),
	'previewdecrypt' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'decrypt' => '1'),
	'replicatedecrypt' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'decrypt' => '1'),
	'scheduledecrypt' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'decrypt' => '1'),
	'previewsendwrong' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'decrypt' => 'yes'),
	'replicatesendwrong' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'decrypt' => ' 1'),
	'schedulesendwrong' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'decrypt' => '2'),
	'scheduleremake' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'remake' => '1'),
	'previewreplace' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'replace' => '1'),
	'previewremakewrong' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'remake' => 'on'),
	'previewreplacewrong' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'replace' => 'yes'),
	'replicatereplacewrong' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'replace' => 'yes'),
	'schedulereplace' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'replace' => '1'),
	'scheduletickswrong' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'decrypt' => 'yes', 'remake' => 'on'),
	'schedulepicked' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => 'b', 'destination' => 'backup/data', 'every' => 'days', 'time' => '03:00', 'days' => '0,1,2,3,4,5,6'),
	'schedulenowhere' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'nowhere/data', 'every' => 'days', 'time' => '13:00', 'days' => '2'),
	'schedulekeep' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'nowhere/data', 'every' => 'days', 'time' => '03:00', 'days' => '0,1,2,3,4,5,6', 'keep' => 'x5'),
	'scheduleremove' => array('cmd' => 'scheduleremove', 'id' => '../x'),
	'scheduleremovesaved' => array('cmd' => 'scheduleremove', 'id' => '0a1b2c3d'),
	'scheduleremovesaid' => array('cmd' => 'scheduleremove', 'id' => '0a1b2c3d'),
	'schedulerun' => array('cmd' => 'schedulerun', 'id' => '../x'),
	'schedulerunsaved' => array('cmd' => 'schedulerun', 'id' => '0a1b2c3d'),
	'schedulelist' => array('cmd' => 'schedulelist'),
	'schedulecopykeeps' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'copy_keeps' => 'x5'),
	'schedulerepeat' => array('cmd' => 'schedulerepeat', 'id' => '0a1b2c3d', 'when' => 'every day at 03:07', 'every' => 'days', 'time' => '04:30', 'days' => '1,3', 'keep' => ' 7D ', 'copy_keeps' => ' ALL '),
	'schedulerepeatwrong' => array('cmd' => 'schedulerepeat', 'id' => '0a1b2c3d', 'when' => 'every day at 03:07', 'every' => 'days', 'time' => '04:30', 'days' => '1,3', 'keep' => '', 'copy_keeps' => 'x5'),
	'schedulesnapshots' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '3'),
	'schedulesnapshotstiers' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => ' 24 7D, 4w '),
	'schedulesnapshotswrong' => array('cmd' => 'schedulesnapshots', 'every' => 'days', 'time' => '', 'days' => '9', 'keep' => 'x5'),
	'schedulesnapshotsown' => array('cmd' => 'schedulesnapshots', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => ''),
	'schedulecopies' => array('cmd' => 'schedulecopies', 'under' => 'backup', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '3', 'copy_keeps' => ' 30D '),
	'schedulesends' => array('cmd' => 'replicatedataset', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'sends' => 'some'),
	'previewsends' => array('cmd' => 'previewreplicate', 'zdataset' => 'tank/data', 'snapshot' => '', 'destination' => 'backup/data', 'sends' => 'all'),
	'schedulerepeatsends' => array('cmd' => 'schedulerepeat', 'id' => '0a1b2c3d', 'when' => 'every day at 03:07', 'every' => 'days', 'time' => '04:30', 'days' => '1,3', 'keep' => '', 'copy_keeps' => '', 'sends' => 'all'),
	'schedulecopiessends' => array('cmd' => 'schedulecopies', 'under' => 'backup', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '3', 'copy_keeps' => '', 'sends' => 'newest'),
	'scheduledatasetsends' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'default', 'time' => '', 'days' => '', 'keep' => '', 'before' => 'docker stop app',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => '2', 'copy_keeps' => '30d', 'under' => 'backup', 'sends' => 'all'),
	'schedulesnapshotsleaveout' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'leave_out' => ' data , x* , data'),
	'schedulesnapshotsleaveoutshape' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'leave_out' => array('data')),
	'schedulesnapshotsnote' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'note' => ' Hourly auto '),
	'schedulesnapshotsnotewrong' => array('cmd' => 'schedulesnapshots', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'note' => "before\tafter"),
	'schedulecopiesleaveoutwrong' => array('cmd' => 'schedulecopies', 'under' => 'backup', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'leave_out' => 'tank/data'),
	'schedulecopiesnowhere' => array('cmd' => 'schedulecopies', 'under' => 'nowhere', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => ''),
	'schedulecopiesserver' => array('cmd' => 'schedulecopies', 'under' => 'copies', 'every' => 'hourly', 'time' => '', 'days' => '', 'keep' => '', 'server' => 'gone'),
	'scheduledataset' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => '',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => ' 24 7D ', 'copy_keeps' => 'all', 'under' => 'backup'),
	'scheduledatasetnote' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => '', 'note' => 'Before the update', 'before' => ' docker stop app', 'after' => 'docker start app',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => '', 'copy_keeps' => 'all', 'under' => 'backup'),
	'scheduledatasetconvert' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => '', 'convert' => '1', 'convert_out' => 'films, tv_*', 'convert_vms' => '1', 'reviewed' => '1', 'turns_on' => '7.1',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => '', 'copy_keeps' => 'all', 'under' => 'backup'),
	'scheduledatasetscope' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => '', 'datasets' => 'below',
		'copy_every' => 'days', 'copy_time' => '05:00', 'copy_days' => '1', 'copy_keep' => '', 'under' => 'backup', 'copy_datasets' => 'self'),
	'scheduledatasetscopewrong' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '04:00', 'days' => '1', 'keep' => '', 'datasets' => 'below',
		'copy_every' => 'days', 'copy_time' => '05:00', 'copy_days' => '1', 'copy_keep' => '', 'under' => 'backup', 'copy_datasets' => 'kids'),
	'previewscheduleconvert' => array('cmd' => 'previewscheduleconvert', 'zdataset' => 'tank/data', 'convert_out' => 'films', 'convert_vms' => '1'),
	'previewscheduleconvertwrong' => array('cmd' => 'previewscheduleconvert', 'zdataset' => 'tank/data', 'convert_out' => 'a/b'),
	'scheduledatasetwrong' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'days', 'time' => '', 'days' => '', 'keep' => '',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => 'x5', 'under' => 'backup'),
	'scheduledatasetserver' => array('cmd' => 'scheduledataset', 'zdataset' => 'tank/data', 'every' => 'default', 'time' => '', 'days' => '', 'keep' => '',
		'copy_every' => 'hourly', 'copy_time' => '', 'copy_days' => '', 'copy_keep' => '', 'under' => 'copies', 'server' => 'gone'),
	'previewschedules' => array('cmd' => 'previewschedules', 'zdataset' => 'tank/data'),
	'schedulefolder' => array('cmd' => 'schedulefolder', 'zdataset' => 'tank/data', 'id' => '', 'every' => 'hourly', 'folder' => '/mnt/nowhere', 'time' => '', 'days' => '', 'copy' => 'mirror'),
	'schedulefolderkeepwrong' => array('cmd' => 'schedulefolder', 'zdataset' => 'tank/data', 'id' => '', 'every' => 'hourly', 'folder' => '/mnt/nowhere', 'time' => '', 'days' => '', 'copy' => 'versions',
		'keep' => '7x'),
	'schedulefolderout' => array('cmd' => 'schedulefolderout', 'zdataset' => 'tank/data', 'folder' => '/mnt/disk1/backup'),
	'schedulefolders' => array('cmd' => 'schedulefolders', 'every' => 'days', 'folder' => '/mnt/nowhere', 'time' => '03:00', 'days' => '1', 'copy' => 'mirror'),
	'schedulefolderskeepwrong' => array('cmd' => 'schedulefolders', 'every' => 'days', 'folder' => '/mnt/nowhere', 'time' => '03:00', 'days' => '1', 'copy' => 'versions', 'keep' => '7x'),
	'schedulefoldersleaveoutwrong' => array('cmd' => 'schedulefolders', 'every' => 'hourly', 'folder' => '/mnt/nowhere', 'time' => '', 'days' => '', 'leave_out' => 'tank/data', 'copy' => 'mirror'),
	// Its folder on a host: none here has that name, and a Leave Out asks none.
	'schedulefolderhost' => array('cmd' => 'schedulefolder', 'zdataset' => 'tank/data', 'id' => '', 'every' => 'hourly', 'folder' => '/srv/b', 'time' => '', 'days' => '', 'copy' => 'mirror', 'server' => 'gone'),
	'schedulefoldershost' => array('cmd' => 'schedulefolders', 'every' => 'hourly', 'folder' => '/srv/b', 'time' => '', 'days' => '', 'copy' => 'mirror', 'server' => 'gone'),
	'schedulefolderouthost' => array('cmd' => 'schedulefolderout', 'zdataset' => 'tank/data', 'folder' => '/srv/b', 'server' => 'gone'),
	'schedulefoldersoff' => array('cmd' => 'schedulefolders', 'every' => 'off', 'folder' => '', 'time' => '', 'days' => ''),
	'previewschedulesbad' => array('cmd' => 'previewschedules', 'zdataset' => 'tank/bad name!'),
	'previewtakeover' => array('cmd' => 'previewtakeover', 'zdataset' => 'tank/data'),
	// The plan previewtakeover's review of this pool shows (zfsmTakeOverPreview).
	'previewsnapshot' => array('cmd' => 'previewsnapshot', 'snapshot' => 'tank/data@b', 'children' => '1'),
	'previewsnapshotwrong' => array('cmd' => 'previewsnapshot', 'snapshot' => 'tank/data@b', 'children' => 'yes'),
	'discardpreview' => array('cmd' => 'discardpreview', 'zdataset' => 'tank/data-preview-b'),
	'keeppreview' => array('cmd' => 'keeppreview', 'zdataset' => 'tank/data-preview-b'),
	'previewswitch' => array('cmd' => 'previewswitch', 'snapshot' => 'tank/data@b'),
	'previewswitchback' => array('cmd' => 'previewswitchback', 'zdataset' => 'tank/data-switched-2026-12-22'),
	'switchback' => array('cmd' => 'switchback', 'zdataset' => 'tank/data-switched-2026-12-22'),
	'switchbackkey' => array('cmd' => 'switchback', 'zdataset' => 'tank/data-switched-2026-12-22', 'passphrase' => 'secret'),
	'previewpermanent' => array('cmd' => 'previewpermanent', 'zdataset' => 'tank/data-switched-2026-12-22'),
	'makepermanent' => array('cmd' => 'makepermanent', 'zdataset' => 'tank/data-switched-2026-12-22'),
	// Switch: the review's token, filled in below, but the stale one's.
	'switchsnapshot' => array('cmd' => 'switchsnapshot', 'snapshot' => 'tank/data@b'),
	'switchsnapshotbusy' => array('cmd' => 'switchsnapshot', 'snapshot' => 'tank/data@b'),
	'switchsnapshotwrong' => array('cmd' => 'switchsnapshot', 'snapshot' => 'tank/data@b', 'token' => 'stale'),
	'switchsnapshotmarked' => array('cmd' => 'switchsnapshot', 'snapshot' => 'tank/data@b', 'token' => 'stale'),
	'switchsnapshotkey' => array('cmd' => 'switchsnapshot', 'snapshot' => 'tank/data@b', 'passphrase' => 'secret'),
	'takeover' => array('cmd' => 'takeover', 'zdataset' => 'tank/data', 'plan' => '08a2b4f9d5d97e8e5c6805090b86fc671cd442437a6fba7b28620fc1a3aa3f55'),
	'replicaremove' => array('cmd' => 'replicaremove', 'name' => 'old', 'list' => 'remotes', 'server' => 'old', 'folder_server' => ''),
	'replicaremovehost' => array('cmd' => 'replicaremove', 'name' => 'box', 'list' => 'hosts', 'server' => '', 'folder_server' => 'box'),
	'replicaremovewrong' => array('cmd' => 'replicaremove', 'name' => 'box', 'list' => 'keys', 'server' => ''),
);
$replication = array('schedulelist', 'scheduleremovesaid', 'previewreplicate', 'previewreplicateopen', 'replicatedataset', 'previewcryptopen', 'previewdecrypt', 'replicatedecrypt', 'scheduledecrypt', 'previewsendwrong', 'replicatesendwrong', 'schedulesendwrong', 'scheduleremake', 'previewreplace', 'previewremakewrong', 'previewreplacewrong', 'replicatereplacewrong', 'schedulereplace', 'scheduletickswrong', 'schedulepicked', 'schedulenowhere', 'schedulekeep', 'schedulecopykeeps', 'schedulerepeat', 'schedulerepeatwrong', 'schedulesends', 'previewsends', 'schedulerepeatsends', 'schedulecopiessends', 'scheduledatasetsends', 'schedulesnapshots', 'schedulesnapshotstiers', 'schedulesnapshotsleaveout', 'schedulesnapshotsleaveoutshape', 'schedulesnapshotsnote', 'schedulesnapshotsnotewrong', 'schedulecopiesleaveoutwrong', 'schedulesnapshotswrong', 'schedulesnapshotsown', 'schedulecopies', 'schedulecopiesnowhere', 'schedulecopiesserver', 'scheduledataset', 'scheduledatasetwrong', 'scheduledatasetserver', 'scheduledatasetnote', 'scheduledatasetconvert', 'scheduledatasetscope', 'scheduledatasetscopewrong', 'previewscheduleconvert', 'previewscheduleconvertwrong', 'previewschedules', 'previewschedulesbad', 'schedulefolder', 'schedulefolderkeepwrong', 'schedulefolderout', 'schedulefolders', 'schedulefolderskeepwrong', 'schedulefoldersleaveoutwrong', 'schedulefolderhost', 'schedulefoldershost', 'schedulefolderouthost', 'schedulefoldersoff', 'previewtakeover', 'takeover', 'previewsnapshot', 'previewsnapshotwrong', 'discardpreview', 'keeppreview', 'previewswitch', 'previewswitchback', 'switchback', 'switchbackkey', 'previewpermanent', 'makepermanent', 'switchsnapshot', 'switchsnapshotbusy', 'switchsnapshotwrong', 'switchsnapshotmarked', 'switchsnapshotkey', 'replicaremove', 'replicaremovehost', 'replicaremovewrong', 'schedulerun', 'schedulerunsaved');

$route = $argv[1] ?? '';
// tests/run_http_inventory_tests.sh runs every route this names.
if ($route === '--list') exit(implode("\n", array_keys($routes))."\n");
if (!isset($routes[$route])) exit(2);
$docroot = getenv('ZFSM_TEST_DOCROOT') ?: '/usr/local/emhttp';
$_SERVER['DOCUMENT_ROOT'] = $docroot;
$_POST = $routes[$route];
if ($route === 'createdataset') {
	putenv('ZFSM_TEST_MISSING_DATASET=tank/new');
	$mount = sys_get_temp_dir().'/zfsm-route-new';
	if (!is_dir($mount)) mkdir($mount);
	putenv('ZFSM_TEST_DATASET_MOUNT='.$mount);
}

// The replication routes run on the fake's small pool (tests/replicate_test.php and tests/schedule_test.php cover the runs themselves).
if (in_array($route, $replication, true)) {
	$pool = sys_get_temp_dir().'/zfsm-route-repl-'.getmypid();
	@mkdir($pool);
	// For Replace, a read-only copy that went its own way.
	$replaced = $route === 'previewreplace';
	// Preview's: tank/data's child with the same snapshot, and a preview made of them to discard or keep.
	$made = in_array($route, array('discardpreview', 'keeppreview'), true);
	$previewing = $route === 'previewsnapshot' ? "tank\tfilesystem\ntank/data/kid\tfilesystem\n" : ($made ? "tank\tfilesystem\ntank/data-preview-b\tfilesystem\n" : (in_array($route, array('previewswitch', 'switchsnapshot', 'switchsnapshotbusy', 'switchsnapshotwrong', 'switchsnapshotmarked', 'switchsnapshotkey'), true) ? "tank\tfilesystem\n" : ''));
	file_put_contents($pool.'/datasets', "tank/data\tfilesystem\nbackup\tfilesystem\nbackup/media\tfilesystem\n".($replaced ? "backup/data\tfilesystem\n" : '').$previewing);
	file_put_contents($pool.'/marks', "tank/data@a\t11\t10\ntank/data@b\t12\t20\n".($replaced ? "backup/data@x\t99\t30\n" : '')
		.(in_array($route, array('previewtakeover', 'takeover'), true) ? "tank/data@autosnap_2026-11-17_00:00:01_hourly\t13\t30\n" : '')
		.($route === 'previewsnapshot' ? "tank/data/kid@b\t14\t20\n" : ''));
	// Encrypted for Send's Decrypted; its key not loaded where only Decrypted is then refused, which shows the choice got there. Switch's an
	// encryption root, whose passphrase the fake takes only as the route's; Switch back's too, its aside's key not loaded, as after a reboot.
	$crypt = array('switchsnapshotkey' => "tank/data\tencryption\taes-256-gcm\ntank/data\tkeylocation\tprompt\n",
		'switchbackkey' => "tank/data\tencryption\taes-256-gcm\ntank/data\tkeylocation\tprompt\ntank/data-switched-2026-12-22\tencryption\taes-256-gcm\ntank/data-switched-2026-12-22\tencryptionroot\ttank/data\ntank/data-switched-2026-12-22\tkeystatus\tunavailable\n", 'previewcryptopen' => "tank/data\tencryption\taes-256-gcm\n", 'previewdecrypt' => "tank/data\tencryption\taes-256-gcm\n", 'replicatedecrypt' => "tank/data\tencryption\taes-256-gcm\ntank/data\tkeystatus\tunavailable\n");
	file_put_contents($pool.'/props', $crypt[$route] ?? ($route === 'scheduledecrypt' ? $crypt['replicatedecrypt'] : ($replaced ? "backup/data\treadonly\ton\n" : ''))
		.($made ? "tank/data-preview-b\torigin\ttank/data@b\ntank/data-preview-b\tzfs.master:preview\t1700000000\ntank/data-preview-b\tmountpoint\t/mnt/zfsm-preview/tank/data-preview-b\n"
			."tank/data@b\tclones\ttank/data-preview-b\n" : '').(strpos($route, 'switchsnapshot') === 0 ? "tank/data\tmounted\tyes\n" : ''));
	// One below it switched already, named with zfs's busy words, which Switch's refusal names.
	if ($route === 'switchsnapshotmarked') {
		file_put_contents($pool.'/datasets', "tank/data/my dataset is busy\tfilesystem\n", FILE_APPEND);
		file_put_contents($pool.'/props', "tank/data/my dataset is busy\tzfs.master:switch\tto\n", FILE_APPEND);
	}
	// Switch back's: tank/data switched to b, what it held set aside.
	if (in_array($route, array('previewswitchback', 'switchback', 'switchbackkey', 'previewpermanent', 'makepermanent'), true)) {
		file_put_contents($pool.'/datasets', "tank\tfilesystem\ntank/data-switched-2026-12-22\tfilesystem\n", FILE_APPEND);
		file_put_contents($pool.'/props', "tank/data\tzfs.master:switch\tto\ntank/data-switched-2026-12-22\torigin\ttank/data@b\ntank/data-switched-2026-12-22\tzfs.master:switch\taway\n", FILE_APPEND);
	}
	// Convert New Folders' review reads the folders where tank/data is mounted.
	if ($route === 'previewscheduleconvert') {
		mkdir($pool.'/at/films', 0755, true);
		mkdir($pool.'/at/music');
		file_put_contents($pool.'/props', "tank/data\tmountpoint\t$pool/at\ntank/data\tmounted\tyes\n", FILE_APPEND);
	}
	putenv('ZFSM_TEST_REPL_DIR='.$pool);
	if (in_array($route, array('previewswitch', 'previewswitchback', 'previewpermanent'), true)) putenv('ZFSM_TEST_CALL_LOG='.$pool.'/calls.log');
	// scheduleremake's and schedulereplace's first run, and schedulerunsaved's run, start in the background, on this PHP.
	if (in_array($route, array('scheduleremake', 'schedulereplace', 'schedulerunsaved'), true)) $GLOBALS['zfsm_php'] = PHP_BINARY;
}

// A schedule to remove, or a snapshot schedule saved (the default or a dataset's own), on the tmpfs the runner mounts on /boot/config. No update_cron here, so
// Unraid's crontab is not rebuilt.
if (in_array($route, array('scheduleremake', 'schedulereplace', 'schedulelist', 'scheduleremovesaved', 'schedulerepeat', 'schedulerepeatwrong', 'schedulesends', 'previewsends', 'schedulerepeatsends', 'schedulecopiessends', 'scheduledatasetsends', 'schedulesnapshots', 'schedulesnapshotstiers', 'schedulesnapshotsleaveout', 'schedulesnapshotsleaveoutshape', 'schedulesnapshotsnote', 'schedulesnapshotsown', 'schedulecopies', 'scheduledataset', 'scheduledatasetnote', 'scheduledatasetconvert', 'scheduledatasetscope', 'scheduledatasetscopewrong', 'scheduledatasetserver', 'schedulefolder', 'schedulefolderkeepwrong', 'schedulefolderout', 'schedulefolders', 'schedulefolderskeepwrong', 'schedulefoldersleaveoutwrong', 'schedulefolderhost', 'schedulefoldershost', 'schedulefolderouthost', 'schedulefoldersoff', 'replicaremove', 'replicaremovehost', 'replicaremovewrong', 'schedulerunsaved'), true)) {
	zfsmTestScratch('/boot/config');
	putenv('ZFSM_TEST_JOB_DIR='.sys_get_temp_dir().'/zfsm-route-jobs-'.getmypid());
	@mkdir('/boot/config/plugins/zfs.master', 0700, true);
	// schedulerunsaved's cron run is 12 hours off: Run Now refuses a press near one.
	if (in_array($route, array('schedulelist', 'scheduleremovesaved', 'schedulerepeat', 'schedulerepeatwrong', 'schedulerepeatsends', 'schedulerunsaved'), true)) file_put_contents('/boot/config/plugins/zfs.master/schedules.json', json_encode(array(array('id' => '0a1b2c3d', 'dataset' => 'tank/data', 'dest' => 'backup/data', 'server' => '', 'every' => 'daily', 'hour' => $route === 'schedulerunsaved' ? ((int)date('G') + 12) % 24 : 3, 'day' => 0))));
	register_shutdown_function(function() { @unlink('/boot/config/plugins/zfs.master/schedules.json'); });
}
// tank/data's own Dated versions in a folder Copy Every Dataset to a Folder mirrors into, under a root of this test's own.
if ($route === 'scheduleremovesaid') {
	$GLOBALS['zfsm_root'] = $pool.'/root';
	putenv('ZFSM_TEST_JOB_DIR='.$pool.'/jobs');
	foreach (array('/boot/config/plugins/zfs.master', '/usr/local/sbin', '/proc/self', '/mnt/disk1/up/tank_data/2024-01-01_0000') as $folder) mkdir($pool.'/root'.$folder, 0755, true);
	file_put_contents($pool.'/root/usr/local/sbin/update_cron', "#!/bin/sh\nexit 0\n");
	chmod($pool.'/root/usr/local/sbin/update_cron', 0755);
	file_put_contents($pool.'/root/proc/self/mounts', '/dev/md1p1 '.realpath($pool.'/root/mnt/disk1')." xfs rw 0 0\ntank/data /mnt/tank/data zfs rw 0 0\n");
	$folders = array('dest' => '/mnt/disk1/up', 'server' => '', 'every' => 'days', 'minute' => 0, 'hour' => 3, 'days' => range(0, 6), 'keep' => 0);
	file_put_contents($pool.'/root/boot/config/plugins/zfs.master/schedules.json', json_encode(array(array('id' => 'e0e0e0e0', 'dataset' => '', 'folder' => 'mirror') + $folders,
		array('id' => '0a1b2c3d', 'dataset' => 'tank/data', 'folder' => 'versions') + $folders)));
	register_shutdown_function(function() use ($pool) { exec('rm -rf '.escapeshellarg($pool.'/root')); });
}
if (in_array($route, array('replicaremove', 'replicaremovehost', 'replicaremovewrong'), true)) {
	@mkdir('/boot/config/plugins/zfs.master/ssh', 0700);
	$key = 'ssh-ed25519 '.base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20".str_repeat("\x01", 32));
	file_put_contents('/boot/config/plugins/zfs.master/ssh/remotes.json', json_encode(array_map(function($name) use ($key) { return array('name' => $name, 'host' => '10.0.20.11', 'port' => 22, 'key' => $key); }, array('nas', 'old'))));
	file_put_contents('/boot/config/plugins/zfs.master/ssh/hosts.json', json_encode(array(array('name' => 'box', 'host' => '10.0.20.21', 'port' => 22, 'user' => 'backup', 'key' => $key))));
	register_shutdown_function(function() { @unlink('/boot/config/plugins/zfs.master/ssh/remotes.json'); @unlink('/boot/config/plugins/zfs.master/ssh/hosts.json'); });
}

// These need a token from the review the dialogs show first.
require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
if ($route === 'rollbacksnapshot') $_POST['token'] = zfsmRollbackPreview($_POST['snapshot'])['token'];
if ($route === 'destroydataset') $_POST['token'] = zfsmDestroyPreview($_POST['zdataset'], $_POST['force'])['token'];
if ($route === 'destroysnapshot') $_POST['token'] = zfsmDestroyPreview($_POST['snapshot'], $_POST['recursive'])['token'];
if (in_array($route, array('switchsnapshot', 'switchsnapshotbusy', 'switchsnapshotkey'), true)) $_POST['token'] = zfsmSwitchPlan($_POST['snapshot'], time())['token'];
if ($route === 'switchsnapshotkey' || $route === 'switchbackkey') putenv('ZFSM_TEST_PASSPHRASE=secret');
if ($route === 'switchback' || $route === 'switchbackkey') $_POST['token'] = zfsmSwitchBackPlan($_POST['zdataset'])['token'];
if ($route === 'makepermanent') $_POST['token'] = zfsmSwitchPermanentPlan($_POST['zdataset'])['token'];
if ($route === 'switchsnapshotbusy') putenv('ZFSM_TEST_UNMOUNT_FAIL=tank/data');

// A snapshot schedule of tank/data on every minute, and Snapshots Pattern with no seconds: Take Snapshot is refused at any second.
if ($route === 'snapshotclash') {
	zfsmTestScratch('/boot/config');
	putenv('ZFSM_TEST_JOB_DIR='.sys_get_temp_dir().'/zfsm-route-jobs-'.getmypid());
	putenv('ZFSM_TEST_SNAP_PATTERN=Y-m-d-Hi');
	@mkdir('/boot/config/plugins/zfs.master', 0700, true);
	file_put_contents('/boot/config/plugins/zfs.master/schedules.json', json_encode(array(array('id' => '0a1b2c3d', 'dataset' => 'tank/data', 'dest' => '', 'server' => '', 'every' => 'cron', 'cron' => '* * * * *', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0))));
	register_shutdown_function(function() { @unlink('/boot/config/plugins/zfs.master/schedules.json'); });
}
// Perth is UTC+8 all year, so a name on the wrong clock is 8 hours off.
if ($route === 'snapshotdataset_utc') {
	putenv('ZFSM_TEST_SNAP_UTC=1');
	date_default_timezone_set('Australia/Perth');
}
// The note routes: the commands that reach the fake zfs.
$commands = sys_get_temp_dir().'/zfsm-route-commands-'.getmypid();
if (isset($_POST['note'])) {
	putenv('ZFSM_TEST_LOG='.$commands);
	register_shutdown_function(function() use ($commands) { @unlink($commands); });
}
$started = time();
ob_start();
require $docroot.'/plugins/zfs.master/backend/ZFSMAdmin.php';
$output = ob_get_clean();
$answer = json_decode($output, true);
if ($route === 'snapshotdataset_utc') {
	$utc = array_map(function($second) { return 'tank/data@'.gmdate('Y-m-d-His', $second); }, range($started, time()));
	if (!in_array(array_keys($answer['succeeded'] ?? array())[0] ?? '', $utc, true)) {
		fwrite(STDERR, 'a snapshot taken with UTC names set was not named in UTC: '.$output."\n");
		exit(1);
	}
}
// scheduleremake's and schedulereplace's first run, in the background, lets go of its lock before the pool is read or removed.
for ($waited = 0; in_array($route, array('scheduleremake', 'schedulereplace'), true) && $waited < 100 && zfsmJobRunning(zfsmJobLockFile('tank/data', 'replicate')); $waited++) usleep(50000);
// schedulerunsaved's makes the copy, then lets go of the schedule's lock.
$copied = function() use ($route) { return $route === 'schedulerunsaved' && strpos((string)file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), "backup/data\t") !== false && !zfsmJobRunning(zfsmScheduleLockFile('0a1b2c3d')); };
for ($waited = 0; $route === 'schedulerunsaved' && $waited < 100 && !$copied(); $waited++) usleep(50000);
// Replication: the preview plans a first, full copy; a start or schedule whose copy has nowhere to go says why and starts nothing,
// and a schedule names no snapshot of its own, as each run takes one. A remove or Run Now of something that is no schedule's id says so;
// Run Now of a saved one starts its run.
// Snapshot schedules say what they saved, and the list; one that can't be saved says why and saves nothing. The dialog's start, or why not.
if (in_array($route, $replication, true) || strpos($route, 'scheduleremove') === 0) {
	$failed = $answer['failed']['tank/data'] ?? '';
	// The answer's list as Settings shows it, the rows of $dataset (tests/fixtures/schedule_rows.php); an hourly run's minute as :MM.
	$shown = function($dataset) use ($answer) {
		return array_map(function($row) { return preg_replace('/ at :[0-5][0-9]$/', ' at :MM', $row); }, zfsmTestScheduleRowsOf($answer['schedules_html'] ?? '', $dataset));
	};
	$sends = function() { return array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'sends'); };
	// What a switch's review says when nobody uses what it unmounts.
	$nobody = array('stop' => array(), 'vms' => array(), 'vm_seconds' => 60);
	$ok = array(
		'previewreplicate' => ($answer['snapshots'] ?? null) === array('b', 'a') && ($answer['can_proceed'] ?? null) === true && ($answer['mode'] ?? '') === 'full'
			&& !array_key_exists('warning', $answer) && !array_key_exists('encrypted', $answer) && ($answer['how'] ?? null) === '',
		'previewdecrypt' => ($answer['can_proceed'] ?? null) === true && ($answer['raw'] ?? null) === false && ($answer['how'] ?? '') === 'choice',
		'replicatedecrypt' => $failed === 'The key of tank/data is not loaded, so only Raw can send it: unlock it first',
		'scheduledecrypt' => $failed === 'Nothing was scheduled: The key of tank/data is not loaded, so only Raw can send it: unlock it first' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'previewsendwrong' => $answer === array('can_proceed' => false, 'error' => 'Send has no such choice now; reload the page'),
		'replicatesendwrong' => $failed === 'Send has no such choice now; reload the page' && ($answer['succeeded'] ?? null) === array(),
		'schedulesendwrong' => $failed === 'Nothing was scheduled: Send has no such choice now; reload the page' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'scheduleremake' => isset($answer['succeeded']['tank/data']) && array_column(zfsmScheduleRead()['valid'] ?? array(), 'remake') === array(true),
		'previewreplace' => ($answer['can_proceed'] ?? null) === true && preg_match('/^backup\/data_replaced_[0-9]{8}_[0-9]{4}$/D', $answer['replace'] ?? '') === 1,
		'previewremakewrong' => $answer === array('can_proceed' => false, 'error' => 'If the copy is gone, make it again has no such choice now; reload the page'),
		'previewreplacewrong' => $answer === array('can_proceed' => false, 'error' => 'Replace a copy that no longer matches has no such choice now; reload the page'),
		'replicatereplacewrong' => $failed === 'Replace a copy that no longer matches has no such choice now; reload the page' && ($answer['succeeded'] ?? null) === array(),
		'schedulereplace' => isset($answer['succeeded']['tank/data']) && array_column(zfsmScheduleRead()['valid'] ?? array(), 'replace') === array(true),
		'scheduletickswrong' => $failed === 'Nothing was scheduled: Send has no such choice now; reload the page; If the copy is gone, make it again has no such choice now; reload the page'
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'previewreplicateopen' => ($answer['snapshots'] ?? null) === array('b', 'a') && array_key_exists('warning', $answer) && $answer['warning'] === null
			&& ($answer['encrypted'] ?? null) === false,
		'previewcryptopen' => ($answer['encrypted'] ?? null) === true && ($answer['can_proceed'] ?? null) === false,
		'replicatedataset' => $failed === 'The copy goes inside nowhere, which doesn\'t exist',
		'schedulepicked' => $failed === 'Nothing was scheduled: a schedule takes a new snapshot each run, so pick Take one now',
		'schedulenowhere' => $failed === 'Nothing was scheduled: The copy goes inside nowhere, which doesn\'t exist' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulekeep' => $failed === 'Nothing was scheduled: under Snapshots to keep in the source, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'scheduleremove' => $answer === array('error' => 'No such schedule'),
		'schedulerun' => $answer === array('error' => 'Not started: no such schedule; it may have been removed already. Reload the page'),
		'schedulerunsaved' => $answer === array('said' => 'Started: a notification says when it is done.') && $copied(),
		'schedulelist' => array_keys($answer) === array('schedules_html')
			// A record from before minutes takes one from its id (ZFSMSchedule.php's reader): 0a1b, :07.
			&& $shown('tank/data') === array(array('Copy', 'tank/data', 'backup/data', 'every day at 03:07', 'Not since the server started', 'all', '[Run Now] [Edit] [Remove]')),
		'schedulecopykeeps' => $failed === 'Nothing was scheduled: under Snapshots to keep in the copy, give all to keep every snapshot, or give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep what its source keeps' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulerepeat' => strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0
			&& $shown('tank/data') === array(array('Copy', 'tank/data', 'backup/data', 'every Monday and Wednesday at 04:30', 'Not since the server started', '7 daily | In the copy: all its snapshots', '[Run Now] [Edit] [Remove]'))
			&& array_map(null, ...array_map(function($key) { return array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), $key); }, array('id', 'keep', 'copy_keeps'))) === array(array('0a1b2c3d', '7d', 0)),
		'schedulesends' => $failed === 'Nothing was scheduled: Sends has no such choice now; reload the page and pick again' && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		// The two there go before the new one, oldest first.
		'previewsends' => ($answer['can_proceed'] ?? null) === true && ($answer['snapshot'] ?? null) === 'tank/data@a' && array_key_exists('own', $answer) && $answer['own'] === null,
		'schedulerepeatsends' => $shown('tank/data') === array(array('Copy, all snapshots', 'tank/data', 'backup/data', 'every Monday and Wednesday at 04:30', 'Not since the server started', 'all | In the copy: all its snapshots', '[Run Now] [Edit] [Remove]'))
			&& strpos($answer['schedules_html'], ' data-sends="all" ') !== false && $sends() === array('all'),
		'schedulecopiessends' => preg_match('/^Saved: a copy of each of 1 dataset\(s\) under backup every hour at :[0-5][0-9]; it sends each dataset\'s newest snapshot and takes none; each copy keeps all its snapshots$/D', $answer['said'] ?? '') === 1
			&& $shown('Every dataset') === array(array('Copies, the newest snapshot', 'Every dataset', 'under backup', 'every hour at :MM', 'Not since the server started', 'In the copy: all its snapshots', '[Run Now] [Edit]')) && $sends() === array('newest'),
		'scheduledatasetsends' => preg_match('/; it sends every snapshot since the last copy and keeps the newest 2 of the snapshots of each dataset it copies; each copy keeps 30 daily;? /', ($answer['said'] ?? '').' ') === 1 && $sends() === array('all'),
		'schedulerepeatwrong' => $answer === array('error' => 'Nothing was saved: under Snapshots to keep in the copy, give all to keep every snapshot, or give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep what its source keeps')
			&& array_keys(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true)[0]) === array('id', 'dataset', 'dest', 'server', 'every', 'hour', 'day'),
		'scheduleremovesaved' => strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0 && ($answer['schedules_html'] ?? null) === 'None yet'
			&& file_get_contents('/boot/config/plugins/zfs.master/schedules.json') === "[]\n",
		'scheduleremovesaid' => array_keys($answer) === array('said', 'schedules_html') && $answer['said'] === 'Copy Every Dataset to a Folder can\'t copy tank/data and below: '
			.'/mnt/disk1/up/tank_data holds dated versions, which a mirror could remove. Press Leave Out in the Schedules of tank/data, or move the dated versions elsewhere'
			&& $shown('tank/data and below') === array() && count(zfsmScheduleRead()['valid']) === 1,
		'schedulesnapshots' => preg_match('/^Saved: a snapshot of each of 2 dataset\(s\) every hour at :[0-5][0-9]; it keeps the newest 3 of each dataset\'s scheduled snapshots$/D', $answer['said'] ?? '') === 1
			&& strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0 && $shown('Every dataset') === array(array('Snapshots', 'Every dataset', '', 'every hour at :MM', 'Not since the server started', 'the newest 3', '[Run Now] [Edit]'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'dest') === array(''),
		'schedulesnapshotstiers' => preg_match('/^Saved: a snapshot of each of 2 dataset\(s\) every hour at :[0-5][0-9]; it keeps the newest 24, 7 daily and 4 weekly of each dataset\'s scheduled snapshots$/D', $answer['said'] ?? '') === 1
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'keep') === array('24 7d 4w'),
		'schedulesnapshotswrong' => $answer === array('error' => 'Nothing was saved: set the time it starts at; tick at least one day; under Snapshots to keep, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulesnapshotsown' => ($answer['said'] ?? '') === 'Saved: a snapshot of each of 1 dataset(s) (tank/data and below) every Monday at 04:00; it keeps all it takes'
			&& $shown('tank/data and below') === array(array('Snapshots', 'tank/data and below', '', 'every Monday at 04:00', 'Not since the server started', 'all', '[Run Now] [Edit] [Remove]'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'dataset') === array('tank/data'),
		'schedulecopies' => preg_match('/^Saved: a copy of each of 1 dataset\(s\) under backup every hour at :[0-5][0-9]; it keeps the newest 3 of the snapshots of each dataset it copies; each copy keeps 30 daily$/D', $answer['said'] ?? '') === 1
			&& $shown('Every dataset') === array(array('Copies', 'Every dataset', 'under backup', 'every hour at :MM', 'Not since the server started', 'the newest 3 | In the copy: 30 daily', '[Run Now] [Edit]'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'dest') === array('backup/')
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'copy_keeps') === array('30d'),
		'schedulesnapshotsleaveout' => preg_match('/^Saved: a snapshot of each of 1 dataset\(s\) every hour at :[0-5][0-9]; it keeps all it takes\. Leave Out leaves out 1 dataset\(s\); nothing matches x\*$/D', $answer['said'] ?? '') === 1
			&& $shown('Every dataset') === array(array('Snapshots', 'Every dataset | Leaves out data, x*', '', 'every hour at :MM', 'Not since the server started', 'all', '[Run Now] [Edit]'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'leave_out') === array(array('data', 'x*')),
		'schedulesnapshotsleaveoutshape' => preg_match('/^Saved: a snapshot of each of 2 dataset\(s\) every hour at :[0-5][0-9]; it keeps all it takes$/D', $answer['said'] ?? '') === 1
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'leave_out') === array(),
		'schedulesnapshotsnote' => preg_match('/^Saved: a snapshot of each of 2 dataset\(s\) every hour at :[0-5][0-9]; it keeps all it takes$/D', $answer['said'] ?? '') === 1
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'note') === array('Hourly auto'),
		'schedulesnapshotsnotewrong' => $answer === array('error' => 'Nothing was saved: under Note, write the note as plain text, with no tabs or other control characters')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulecopiesleaveoutwrong' => $answer === array('error' => 'Nothing was saved: under Leave Out, give a name without its pool, such as appdata, not tank/data')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulecopiesnowhere' => $answer === array('error' => 'Nothing was saved: nowhere does not exist on this server') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulecopiesserver' => $answer === array('error' => 'Nothing was saved: No server or host here is named gone') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'scheduledataset' => preg_match('/^Saved: a snapshot of each of 1 dataset\(s\) \(tank\/data and below\) every Monday at 04:00; it keeps all it takes\. Saved: a copy of each of 1 dataset\(s\) \(tank\/data and below\) under backup every hour at :[0-5][0-9]; it keeps the newest 24 and 7 daily of the snapshots of each dataset it copies; each copy keeps all its snapshots$/D', $answer['said'] ?? '') === 1
			&& $shown('tank/data and below') === array(array('Snapshots', 'tank/data and below', '', 'every Monday at 04:00', 'Not since the server started', 'all', '[Run Now] [Edit] [Remove]'),
				array('Copies', 'tank/data and below', 'under backup', 'every hour at :MM', 'Not since the server started', 'the newest 24 and 7 daily | In the copy: all its snapshots', '[Run Now] [Edit] [Remove]'))
			&& array_map(null, ...array_map(function($key) { return array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), $key); }, array('dest', 'keep'))) === array(array('', 0), array('backup/', '24 7d'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'copy_keeps') === array(0),
		'scheduledatasetnote' => strpos($answer['said'] ?? '', 'Saved: a snapshot of each of 1 dataset(s) (tank/data and below) every Monday at 04:00; it keeps all it takes. Saved: a copy') === 0
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'note', 'dest') === array('' => 'Before the update')
			&& array_map('zfsmScheduleCommandsOf', json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true))[0] === array('before' => 'docker stop app', 'after' => 'docker start app'),
		'scheduledatasetconvert' => strpos($answer['said'] ?? '', 'Saved: a snapshot') === 0 && array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'convert', 'dest') === array('' => '7.1', 'backup/' => '7.1')
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'convert_out', 'dest') === array('' => array('films', 'tv_*'), 'backup/' => array('films', 'tv_*'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'convert_vms', 'dest') === array('' => true, 'backup/' => true),
		'scheduledatasetscope' => strpos($answer['said'] ?? '', 'Saved: a snapshot of each of 1 dataset(s) (tank/data only) every Monday at 04:00') === 0
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'leave_out', 'dest') === array('' => 'below', 'backup/' => 'self'),
		'scheduledatasetscopewrong' => $answer === array('error' => 'Nothing was saved: Replication: Datasets has no such choice now; reload the page and pick again') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'previewscheduleconvert' => array_diff_key($answer, array('blocker' => 0, 'turns_on' => 0)) === array('folders' => array('music'), 'stop' => array(), 'vms' => array(), 'vm_seconds' => 60, 'left' => array(), 'clones' => false),
		'previewscheduleconvertwrong' => ($answer['failed'] ?? null) === array('tank/data' => 'Under Leave Out Folders, a/b is not the name of a folder; give names such as downloads or backup_*, split by commas'),
		'scheduledatasetwrong' => $answer === array('error' => 'Nothing was saved: Snapshots: set the time it starts at; tick at least one day. Replication: under Snapshots to keep in the source, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, or nothing to keep all')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'scheduledatasetserver' => $answer === array('error' => 'Nothing was saved: Replication: No server or host here is named gone') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'previewschedules' => $answer === array('every' => 'default', 'filled' => false, 'time' => '00:00', 'days' => range(0, 6), 'date' => 1, 'keep' => '', 'note' => '', 'before' => '', 'after' => '', 'convert' => false, 'convert_vms' => false, 'convert_out' => '', 'inherited' => 'Snapshot Every Dataset, which is off: no scheduled snapshots', 'datasets' => '', 'below' => 'Snapshot Every Dataset, which is off: no scheduled snapshots', 'warning' => null, 'skipped' => '', 'take_over' => false, 'take_over_again' => false,
			'copies' => array('every' => 'default', 'filled' => false, 'time' => '00:00', 'days' => range(0, 6), 'date' => 1, 'keep' => '', 'copy_keeps' => '', 'sends' => '', 'under' => '', 'server' => '', 'servers' => array(), 'hosts' => array(), 'inherited' => 'Replicate Every Dataset, which is off: no scheduled copies', 'datasets' => '', 'below' => 'Replicate Every Dataset, which is off: no scheduled copies', 'skipped' => ''),
			'folders' => array('own' => array(), 'above' => array(), 'servers' => array(), 'hosts' => array()), 'others' => array()),
		'schedulefolder' => $answer === array('error' => 'Nothing was saved: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/nowhere')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefolderout' => strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0
			&& $shown('tank/data and below') === array(array('No folder copies', 'tank/data and below', '/mnt/disk1/backup', '', '', '', '[Edit] [Remove]'))
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/schedules.json'), true), 'folder', 'every') === array('none' => 'none'),
		'schedulefolderkeepwrong' => $answer === array('error' => 'Nothing was saved: under Versions to keep, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, '
			.'or nothing to keep all') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefolders' => $answer === array('error' => 'Nothing was saved: the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/nowhere')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefolderskeepwrong' => $answer === array('error' => 'Nothing was saved: under Versions to keep, give a number up to 9999, periods such as 7d 4w 12m (h, d, w, m or y, each once), both, '
			.'or nothing to keep all') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefoldersleaveoutwrong' => $answer === array('error' => 'Nothing was saved: under Leave Out, give a name without its pool, such as appdata, not tank/data')
			&& !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefolderhost' => $answer === array('error' => 'Nothing was saved: No host here is named gone') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefoldershost' => $answer === array('error' => 'Nothing was saved: No host here is named gone') && !is_file('/boot/config/plugins/zfs.master/schedules.json'),
		'schedulefolderouthost' => strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0
			&& $shown('tank/data and below') === array(array('No folder copies', 'tank/data and below', '/srv/b on server gone', '', '', '', '[Edit] [Remove]')),
		'schedulefoldersoff' => ($answer['said'] ?? '') === 'Copy Every Dataset to a Folder is off; the copies it made stay'
			&& strpos($answer['error'] ?? '', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (') === 0 && ($answer['schedules_html'] ?? null) === 'None yet',
		'previewschedulesbad' => ($answer['failed'] ?? null) === array('request' => 'Invalid dataset name'),
		'previewtakeover' => $answer === array('can_proceed' => true, 'again' => false, 'below' => '', 'datasets' => array('tank/data'), 'marks' => array('tank/data'), 'read_only' => '', 'copies' => array(),
			'keep' => 'Their 1 Sanoid or Syncoid snapshot joins the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes it as it ages past its rules: snapshot schedules (tank/data). No snapshot schedule takes tank/data yet, so it stays until one does, or until a copy schedule takes snapshots of it and you press Take Over Again.', 'moves' => '', 'rollbacks' => '', 'stays' => '', 'unset' => '', 'along' => '', 'allow' => array(), 'moving' => array(), 'plan' => $routes['takeover']['plan']),
		'takeover' => $answer === array('said' => 'tank/data taken over from Sanoid and Syncoid; 1 of their snapshots joins Keep', 'error' => '')
			&& preg_match("/^tank\\/data\tzfs\\.master:takeover\t[0-9]+$/m", file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/props')) === 1
			&& preg_match("/^tank\\/data@[^\t]+\tzfs\\.master:schedule\tsnapshots$/m", file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/props')) === 1,
		// Preview with its child (children 1), at the path Snapshots Admin shows; Discard Preview removes one.
		'previewsnapshot' => $answer === array('succeeded' => array('tank/data-preview-b' => 'Preview ready at /mnt/zfsm-preview/tank/data-preview-b. Discard it from Main when you are done.'),
			'failed' => array(), 'path' => '/mnt/zfsm-preview/tank/data-preview-b', 'left' => array())
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), "tank/data-preview-b/kid\tfilesystem\n") !== false,
		// A tick that is no choice makes nothing.
		'previewsnapshotwrong' => $answer === array('succeeded' => array(), 'failed' => array('tank/data@b' => 'Include child datasets has no such choice now; reload the page'))
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'preview') === false,
		'discardpreview' => $answer === array('succeeded' => array('tank/data-preview-b' => 'Success'), 'failed' => array())
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'preview') === false,
		// Keep: the mark goes, the dataset stays.
		'keeppreview' => $answer === array('succeeded' => array('tank/data-preview-b' => 'Kept as a regular dataset; its mountpoint stays /mnt/zfsm-preview/tank/data-preview-b. '
			.'Schedules and Replicate no longer leave it out. Snapshots to keep can\'t remove the snapshot it was made from, tank/data@b, while it is there.'), 'failed' => array())
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/props'), 'zfs.master:preview') === false
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), "tank/data-preview-b\tfilesystem\n") !== false,
		// Switch's review: what goes back and where what it holds now goes, named for today; no properties, and nothing changed.
		'previewswitch' => preg_match('/^[0-9a-f]{64}$/', (string)($answer['token'] ?? '')) === 1 && array_diff_key($answer, array('token' => true))
			=== array('error' => '', 'dataset' => 'tank/data', 'aside' => 'tank/data-switched-'.date('Y-m-d'), 'switched' => array('tank/data'), 'across' => array(), 'key' => '', 'sharing' => array()) + $nobody
			&& preg_grep('/^(?!list |get )/', file(getenv('ZFSM_TEST_CALL_LOG'), FILE_IGNORE_NEW_LINES)) === array(),
		// Switch back's review: what goes back, and the preview that what it holds now becomes; nothing changed.
		'previewswitchback' => preg_match('/^[0-9a-f]{64}$/', (string)($answer['token'] ?? '')) === 1 && array_diff_key($answer, array('token' => true))
			=== array('error' => '', 'dataset' => 'tank/data', 'snapshot' => 'tank/data@b', 'aside' => 'tank/data-switched-2026-12-22', 'preview' => 'tank/data-preview-b',
				'switched' => array('tank/data'), 'across' => array(), 'key' => '', 'sharing' => array()) + $nobody
			&& preg_grep('/^(?!list |get )/', file(getenv('ZFSM_TEST_CALL_LOG'), FILE_IGNORE_NEW_LINES)) === array(),
		// Make Permanent's review: the aside goes, what that frees; nothing changed.
		'previewpermanent' => preg_match('/^[0-9a-f]{64}$/', (string)($answer['token'] ?? '')) === 1 && array_diff_key($answer, array('token' => true))
			=== array('error' => '', 'dataset' => 'tank/data', 'snapshot' => 'tank/data@b', 'aside' => 'tank/data-switched-2026-12-22', 'datasets' => array('tank/data-switched-2026-12-22'),
				'snapshots' => array(), 'reclaim' => 4096, 'copies' => array(), 'by_hand' => array()) + $nobody
			&& preg_grep('/^(?!list |get )/', file(getenv('ZFSM_TEST_CALL_LOG'), FILE_IGNORE_NEW_LINES)) === array(),
		// Switch back: what tank/data held before its switch back in its place, what it held until now a preview.
		'switchback' => $answer === array('succeeded' => array('tank/data-switched-2026-12-22' => 'Switched tank/data back. What it held until now is in tank/data-preview-b, '
			.'at /mnt/zfsm-preview/tank/data-preview-b, a snapshot preview: Keep as Dataset or Discard Preview on Main.'), 'failed' => array()),
		// Make Permanent: the aside gone, tank/data no longer marked.
		'makepermanent' => $answer === array('succeeded' => array('tank/data-switched-2026-12-22' => 'Made the switch to tank/data@b permanent: tank/data-switched-2026-12-22 is destroyed, '
			.'and with it what tank/data held before the switch.'), 'failed' => array())
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'switched') === false
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/props'), 'zfs.master:switch') === false,
		// Switch: tank/data back at b, what it held aside under the previews; tank/data busy, with who uses it, or a review not this one's, changes nothing;
		// a refusal naming one whose name holds zfs's busy words gets no busy note.
		'switchsnapshot' => $answer === array('succeeded' => array('tank/data@b' => 'Switched to tank/data@b. What tank/data held until now is in tank/data-switched-'.date('Y-m-d')
			.', at /mnt/zfsm-preview/tank/data-switched-'.date('Y-m-d').'. Scheduled ZFS copies of each dataset switched wait until it is switched back or made permanent.'), 'failed' => array())
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'tank/data-switched-'.date('Y-m-d')."\tfilesystem\n") !== false,
		'switchsnapshotbusy' => $answer === array('succeeded' => array(), 'failed' => array('tank/data@b' => "cannot unmount '/mnt/tank/data': pool or dataset is busy. "
			.'No process using it could be found; a reboot may clear a stale mount. Nothing was switched')) && strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'switched') === false,
		'switchsnapshotwrong' => $answer === array('succeeded' => array(), 'failed' => array('tank/data@b' => 'What this would switch has changed since you reviewed it. Nothing was switched; please review it again.'))
			&& strpos(file_get_contents(getenv('ZFSM_TEST_REPL_DIR').'/datasets'), 'switched') === false,
		'switchsnapshotmarked' => $answer === array('succeeded' => array(), 'failed' => array('tank/data@b' => 'Nothing was switched: tank/data/my dataset is busy, below tank/data, is part of a switch to an older snapshot: Switch Back or Make Permanent first')),
		// An encryption root switched back with the passphrase it posts, which loads the aside's key.
		'switchbackkey' => array_keys($answer['succeeded'] ?? array()) === array('tank/data-switched-2026-12-22'),
		// An encryption root, switched with the passphrase it posts.
		'switchsnapshotkey' => array_keys($answer['succeeded'] ?? array()) === array('tank/data@b'),
		// A server removed while Server has it chosen stays there, chosen: Save says why not.
		'replicaremove' => array_keys($answer) === array('servers_html', 'server_options', 'folder_options') && $answer['server_options'] === '<option value="nas">nas</option><option value="box" data-host>box</option><option value="old" selected>old</option>'
			&& $answer['folder_options'] === '<option value="box" data-host>box</option>'
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/ssh/remotes.json'), true), 'name') === array('nas') && substr_count($answer['servers_html'], '<tbody>') === 2 && strpos($answer['servers_html'], '<td>nas</td>') !== false && strpos($answer['servers_html'], '<td>box</td><td>backup@<wbr>10.0.20.21<') !== false,
		// A host goes from hosts.json alone; the servers stay.
		'replicaremovehost' => array_keys($answer) === array('servers_html', 'server_options', 'folder_options') && substr_count($answer['servers_html'], '<tbody>') === 2 && strpos($answer['servers_html'], '<td>box</td>') === false && $answer['folder_options'] === '<option value="box" selected>box</option>'
			&& json_decode(file_get_contents('/boot/config/plugins/zfs.master/ssh/hosts.json'), true) === array()
			&& array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/ssh/remotes.json'), true), 'name') === array('nas', 'old'),
		// A list neither file is: nothing is removed.
		'replicaremovewrong' => $answer === array('error' => 'Not a list of servers or hosts') && array_column(json_decode(file_get_contents('/boot/config/plugins/zfs.master/ssh/hosts.json'), true), 'name') === array('box'),
	)[$route];
	if (!$ok) {
		fwrite(STDERR, $route.' answered: '.$output."\n");
		exit(1);
	}
	echo $route." route passed\n";
	exit(0);
}
if ($route === 'snapshotclash') {
	if (($answer['succeeded'] ?? null) !== array() || preg_match('/^Snapshots Pattern could give the run at .+ of the snapshot schedule of tank\/data the same snapshot name as this snapshot\. Add the seconds \(s\) to Snapshots Pattern$/D', $answer['failed']['tank/data'] ?? '') !== 1) {
		fwrite(STDERR, $route.' answered: '.$output."\n");
		exit(1);
	}
	echo $route." route passed\n";
	exit(0);
}
// A note reaches zfs trimmed, on the snapshot named or the one Take Snapshot takes; one with a tab is refused before zfs runs.
if (isset($_POST['note'])) {
	$sent = array_values(preg_grep('/^(set|inherit|snapshot) /', is_file($commands) ? file($commands, FILE_IGNORE_NEW_LINES) : array()));
	$saved = array_keys($answer['succeeded'] ?? array());
	$ok = array(
		'snapshotnote' => $saved === array('tank/data@daily') && ($answer['failed'] ?? null) === array() && $sent === array('set zfs.master:note=Before the update tank/data@daily'),
		'snapshotnotewrong' => ($answer['succeeded'] ?? null) === array() && ($answer['failed'] ?? null) === array('tank/data@daily' => 'Nothing was changed: write the note as plain text, with no tabs or other control characters') && $sent === array(),
		'snapshotdatasetnote' => count($saved) === 1 && ($answer['failed'] ?? null) === array() && $sent === array('snapshot -o zfs.master:note=Before the update '.$saved[0]),
	)[$route];
	if (!$ok) {
		fwrite(STDERR, $route.' answered: '.$output.' and sent: '.implode(' | ', $sent)."\n");
		exit(1);
	}
	echo $route." route passed\n";
	exit(0);
}
// The rewrite routes on the fixture's volume, which has no files, and on a folder in no dataset: each answers why instead of starting anything.
if (in_array($route, array('previewrewrite', 'rewritedataset', 'previewrewritefolder', 'rewritefolder'), true)) {
	$folder = substr($route, -6) === 'folder';
	$said = $answer['error'] ?? $answer['failed'][$folder ? '/no/dataset' : 'tank/vol'] ?? '';
	if ($said !== ($folder ? 'Directory is outside a mounted ZFS filesystem' : 'Only an existing filesystem dataset has files to rewrite')) {
		fwrite(STDERR, $route.' answered: '.$output."\n");
		exit(1);
	}
	echo $route." route passed\n";
	exit(0);
}
if (!is_array($answer) || !isset($answer['succeeded'], $answer['failed']) || count($answer['failed']) !== 0 || count($answer['succeeded']) === 0) {
	fwrite(STDERR, $route.' failed: '.$output."\n");
	exit(1);
}
echo $route." route passed\n";
