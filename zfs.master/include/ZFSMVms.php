<?php
// Shuts down the running VMs that use a folder and starts the same ones again. As Unraid does when the array stops (rc.libvirt), each is asked first, and
// forced off once VM Manager's time for that is over. By the virsh command, and by UUID, which a VM keeps when it is renamed.

define('ZFSM_VMS_FORCED', 'VMs forced off, as they did not shut down in time');
define('ZFSM_VM_UUID', '/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D');

// The VM that the process at $base runs, as libvirt starts it: [its UUID, its name]; ['', ''] for any other process.
function zfsmProcessVm($base) {
	$command = explode("\0", (string)@file_get_contents($base.'/cmdline'));
	$after = function($option) use ($command) { $at = array_search($option, $command, true); return $at === false ? '' : $command[$at + 1] ?? ''; };
	$uuid = strpos(basename($command[0]), 'qemu') === 0 ? $after('-uuid') : '';
	// A comma in the name is doubled there.
	if (preg_match(ZFSM_VM_UUID, $uuid) !== 1 || preg_match('/^guest=((?:[^,]|,,)+)/', $after('-name'), $name) !== 1) return array('', '');
	return array($uuid, str_replace(',,', ',', $name[1]));
}

// The VMs that virsh lists with $which, all that are on for none: UUID => name; null when it can't say, as while VMs are switched off in Unraid.
function zfsmVmsListed($which = array()) {
	$listed = zfsmReadWithin(10, 'virsh', array_merge(array('list', '--uuid', '--name'), $which));
	if ($listed['code'] !== 0) return null;
	$vms = array();
	foreach (zfsmLines($listed['output']) as $line) if (preg_match('/^(\S{36}) (.*\S)/', $line, $is) === 1) $vms[$is[1]] = $is[2];
	return $vms;
}

// Of $stops (zfsmStopsFor's), the VMs.
function zfsmVmsOf($stops) {
	return array_filter($stops, function($one) { return isset($one['vm']); });
}

// The VMs with $uuids, as zfsmVmsStop takes them. null when one would not come back as it was: paused, or gone once it is off.
function zfsmVmsToStop($uuids) {
	$running = array_intersect_key(zfsmVmsListed(array('--state-running', '--persistent')) ?? array(), array_flip($uuids));
	if (count($running) < count($uuids)) return null;
	return array_map(function($name) { return array('name' => $name, 'vm' => true); }, $running);
}

// The seconds Unraid gives a VM to shut down (Settings > VM Manager).
function zfsmVmsSeconds() {
	$config = @parse_ini_file(zfsmStatePath('/boot/config/domain.cfg'));
	return (int)($config['TIMEOUT'] ?? 0) ?: 60;
}

// Shuts down $vms (zfsmVmsToStop); '' when all are off, or the array stops, which shuts them down itself. $asked: those asked to, 'forced' on each forced off.
function zfsmVmsStop($vms, &$asked) {
	$asked += $vms;
	// One that can't be asked is forced off below, as Unraid does it.
	foreach (array_keys($vms) as $uuid) runProcess('virsh', array('shutdown', $uuid));
	for ($until = microtime(true) + zfsmVmsSeconds(); $on = array_intersect_key($vms, zfsmVmsListed() ?? $vms); usleep(500000)) {
		if (zfsmArrayStopping()) return '';
		if (microtime(true) >= $until) break;
	}
	foreach ($on as $uuid => $vm) {
		$result = runProcess('virsh', array('destroy', $uuid));
		if (($result['code'] ?? 1) === 0) $asked[$uuid]['forced'] = true;
		elseif (isset(($on = zfsmVmsListed() ?? $vms)[$uuid])) {
			foreach (array_intersect_key($vms, $on) as $id => $its) $asked[$id]['on'] = true;
			return 'VM '.$vm['name'].' could not be forced off: '.zfsmCommandError($result, 'virsh destroy failed');
		}
	}
	return '';
}

// Starts $vms (zfsmVmsToStop) again; the name of each that did not start => why.
function zfsmVmsStart($vms) {
	$failed = array();
	foreach ($vms as $uuid => $vm) {
		if (zfsmArrayStopping()) {
			$failed[$vm['name']] = 'The array is stopping';
			continue;
		}
		// virsh refuses one that is on. One zfsmVmsStop left on ('on') was asked to shut down, so it can still go off.
		if (isset((zfsmVmsListed() ?? array())[$uuid])) {
			if (isset($vm['on'])) $failed[$vm['name']] = 'It is still shutting down, so start it once it is off';
			continue;
		}
		$result = runProcess('virsh', array('start', $uuid));
		if (($result['code'] ?? 1) === 0) continue;
		$why = zfsmCommandError($result, 'virsh start failed');
		$gone = preg_match("~Cannot access storage file '(.+?)'[^']*: No such file or directory~", $why, $disk) === 1;
		$failed[$vm['name']] = $gone ? 'A disk of it is gone: '.$disk[1] : $why;
	}
	return $failed;
}
