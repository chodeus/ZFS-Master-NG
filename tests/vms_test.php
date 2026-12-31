<?php

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

// Which VMs a convert shuts down, which it forces off, and how they start again (include/ZFSMVms.php), on fixtures/virsh.
$work = sys_get_temp_dir().'/zfsm-vms-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array('/bin', '/vms', '/proc', '/root/var/local/emhttp', '/root/var/log', '/root/boot/config') as $dir) mkdir($work.$dir, 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('bin/zfs' => 'zfs', 'bin/zpool' => 'zpool', 'virsh' => 'virsh') as $fixture => $name) {
	copy(__DIR__.'/fixtures/'.$fixture, $work.'/bin/'.$name);
	chmod($work.'/bin/'.$name, 0755);
}
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_VIRSH='.$work.'/vms');
require __DIR__.'/fixtures/fake_bin_guard.php';
$GLOBALS['zfsm_root'] = $root;
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$id = function($letter) { return preg_replace('/^(.{8})(.{4})(.{4})(.{4})/', '$1-$2-$3-$4-', str_repeat($letter, 32)); };
// $vms: letter => what fixtures/virsh holds of it.
$has = function($vms) use ($work, $id) {
	exec('rm -rf '.escapeshellarg($work.'/vms').'/*');
	foreach ($vms as $letter => $vm) file_put_contents($work.'/vms/'.$id($letter), $vm."\n");
};
$beside = function($letter, $what, $text) use ($work, $id) { file_put_contents($work.'/vms/'.$id($letter).'.'.$what, $text."\n"); };
$log = function() use ($work) {
	$lines = file_exists($work.'/vms/log') ? file($work.'/vms/log', FILE_IGNORE_NEW_LINES) : array();
	@unlink($work.'/vms/log');
	return $lines;
};
$array = function($state) use ($root) { file_put_contents($root.'/var/local/emhttp/var.ini', 'fsState="'.$state."\"\n"); };
$gives = function($seconds) use ($root) { file_put_contents($root.'/boot/config/domain.cfg', "SERVICE=\"enable\"\nHOSTSHUTDOWN=\"shutdown\"\nTIMEOUT=\"$seconds\"\n"); };
$array('Started');

// Which VM a process runs, by the command line libvirt gave it.
$runs = function($command) use ($work) {
	file_put_contents($work.'/proc/cmdline', implode("\0", $command)."\0");
	return zfsmProcessVm($work.'/proc');
};
$qemu = '/usr/local/sbin/qemu-system-x86_64';
same(array($id('a'), 'Windows 11'), $runs(array($qemu, '-name', 'guest=Windows 11,debug-threads=on', '-S', '-machine', 'pc-q35-9.2', '-uuid', $id('a'), '-display', 'none')), 'as Unraid 7.4.1 has it');
same(array($id('b'), 'a, b=c'), $runs(array('/usr/bin/qemu', '-name', 'guest=a,, b=c', '-uuid', $id('b'))), 'a name with a comma, which is doubled');
same(array_fill(0, 5, array('', '')), array_map($runs, array(array($qemu, '-name', 'guest=by hand'), array($qemu, '-uuid', $id('a')), array($qemu, '-uuid', 'none', '-name', 'guest=by hand'),
	array('/usr/bin/backup', '-name', 'guest=Windows 11', '-uuid', $id('a')), array(''))), 'not one without a UUID or a name, nor another program');
same(array('', ''), zfsmProcessVm($work.'/gone'), 'nor one that ended');

// Those that would come back as they were.
$has(array('a' => 'yes running Windows 11', 'b' => 'yes running Home Assistant', 'c' => 'yes paused Debian', 'd' => 'no running Until Off', 'e' => 'yes off Old'));
$both = array($id('a') => array('name' => 'Windows 11', 'vm' => true), $id('b') => array('name' => 'Home Assistant', 'vm' => true));
same(array($both, array_slice($both, 1)), array(zfsmVmsToStop(array($id('b'), $id('a'))), zfsmVmsToStop(array($id('b')))), 'on and kept once off');
same(array_fill(0, 4, null), array_map(function($letter) use ($id) { return zfsmVmsToStop(array($id('a'), $id($letter))); }, array('c', 'd', 'e', 'f')), 'not one paused, gone once off, off, or that libvirt does not know');
touch($work.'/vms/down');
same(array(null, null), array(zfsmVmsToStop(array($id('a'))), zfsmVmsListed()), 'nor any while libvirt does not answer');
unlink($work.'/vms/down');
same(array(), $log(), 'nothing is stopped by looking');

// The time each gets, as Settings > VM Manager has it.
$times = array(zfsmVmsSeconds());
foreach (array('', '0', '240') as $seconds) {
	$gives($seconds);
	$times[] = zfsmVmsSeconds();
}
same(array(60, 60, 60, 240), $times, 'Unraid\'s own time without a setting');

// Each asked to shut down, and waited for; none that did is forced off.
$beside('b', 'slow', '2');
$asked = array();
$began = microtime(true);
same(array('', $both, array('shutdown Windows 11', 'shutdown Home Assistant')), array(zfsmVmsStop($both, $asked), $asked, $log()), 'they shut down');
$took = microtime(true) - $began;
same(true, $took >= 2 && $took < 20, 'once the last is off, not at the end of their time: '.$took);
same(array($id('c'), $id('d')), array_keys(zfsmVmsListed()), 'and no other');
same(array(array(), array('start Windows 11', 'start Home Assistant')), array(zfsmVmsStart($asked), $log()), 'they start');

// One that does not in its time is forced off, and marked so; so is one that can't be asked.
$gives('2');
$forced = array($id('a') => $both[$id('a')], $id('b') => $both[$id('b')] + array('forced' => true));
foreach (array('slow' => '60', 'shutdown' => 'internal error') as $how => $text) {
	$has(array('a' => 'yes running Windows 11', 'b' => 'yes running Home Assistant'));
	$beside('b', $how, $text);
	$asked = array();
	$began = microtime(true);
	same(array('', $forced, array('shutdown Windows 11', 'shutdown Home Assistant', 'destroy Home Assistant'), array()), array(zfsmVmsStop($both, $asked), $asked, $log(), zfsmVmsListed()), 'one that does not shut down: '.$how);
	$took = microtime(true) - $began;
	same(true, $took >= 2 && $took < 20, 'after its time, no sooner: '.$took);
}

// One that can't be forced off ends it, and stays on.
$has(array('b' => 'yes running Home Assistant'));
$beside('b', 'slow', '60');
$beside('b', 'destroy', 'Device or resource busy');
$one = array_slice($both, 1);
$asked = array();
$left_on = array($id('b') => $one[$id('b')] + array('on' => true));
same(array('VM Home Assistant could not be forced off: error: Failed to destroy domain \'Home Assistant\': Device or resource busy', $left_on), array(zfsmVmsStop($one, $asked), $asked), 'one that can\'t be forced off');
$log();
same(array(array('Home Assistant' => 'It is still shutting down, so start it once it is off'), array()), array(zfsmVmsStart($asked), $log()), 'it can still go off, so it is not said to be on');
same(array(array(), array()), array(zfsmVmsStart($one), $log()), 'one the user turned on meanwhile is as it was');
// So can another that was asked; one off by the time they start is started.
$has(array('a' => 'yes running Windows 11', 'b' => 'yes running Home Assistant'));
foreach (array('a', 'b') as $letter) $beside($letter, 'slow', '60');
$beside('a', 'destroy', 'Device or resource busy');
$asked = array();
zfsmVmsStop($both, $asked);
same(array('Windows 11' => true, 'Home Assistant' => true), array_column($asked, 'on', 'name'), 'each that is still on');
file_put_contents($work.'/vms/'.$id('b'), "yes off Home Assistant\n");
$log();
same(array(array('Windows 11' => 'It is still shutting down, so start it once it is off'), array('start Home Assistant')), array(zfsmVmsStart($asked), $log()), 'and one that went off since starts');
$has(array('b' => 'yes running Home Assistant'));
$beside('b', 'slow', '60');
// It shut down by itself as it was to be forced off.
$beside('b', 'destroy', 'domain is not running');
file_put_contents($work.'/bin/virsh.real', file_get_contents($work.'/bin/virsh'));
chmod($work.'/bin/virsh.real', 0755);
file_put_contents($work.'/bin/virsh', "#!/bin/sh\n[ \"\$1\" != destroy ] || echo 'yes off Home Assistant' > ".escapeshellarg($work.'/vms/'.$id('b'))."\nexec ".escapeshellarg($work.'/bin/virsh.real')." \"\$@\"\n");
$asked = array();
same(array('', $one), array(zfsmVmsStop($one, $asked), $asked), 'one that is off by then was not forced');
rename($work.'/bin/virsh.real', $work.'/bin/virsh');
$log();

// A start that fails is said, and the others still start.
$has(array('a' => 'yes off Windows 11', 'b' => 'yes off Home Assistant'));
$beside('a', 'start', 'Cannot access storage file');
same(array(array('Windows 11' => 'error: Failed to start domain \'Windows 11\': Cannot access storage file'), array('start Windows 11', 'start Home Assistant')), array(zfsmVmsStart($both), $log()), 'one that does not start');
$has(array());
same(array('Windows 11' => 'error: failed to get domain \''.$id('a').'\''), zfsmVmsStart(array_slice($both, 0, 1)), 'nor one removed meanwhile');

// The array stops meanwhile: Unraid shuts them down itself, so none is forced off, or started.
$gives('30');
$has(array('a' => 'yes running Windows 11', 'b' => 'yes running Home Assistant'));
$beside('a', 'slow', '60');
$array('Stopping');
$asked = array();
$began = microtime(true);
same(array('', $both, array('shutdown Windows 11', 'shutdown Home Assistant')), array(zfsmVmsStop($both, $asked), $asked, $log()), 'none is forced off while the array stops');
same(true, microtime(true) - $began < 20, 'nor waited for');
same(array(array_fill_keys(array('Windows 11', 'Home Assistant'), 'The array is stopping'), array()), array(zfsmVmsStart($both), $log()), 'and none is said to be on again, nor started');

echo "vms tests passed\n";
