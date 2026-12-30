<?php
// Stops the running containers that use a folder and starts the same ones again, as Unraid does its own (rc.docker): by the docker command, as
// Unraid's DockerClient gives up on a stop after a minute.

// The running containers by their full ID: name, whether a stop and a start give it back as it was ('keeps'), the ID of the one whose network it is
// on ('' for its own), and when it started. Empty when Docker can't say.
function zfsmContainersRunning() {
	$listed = zfsmReadWithin(10, 'docker', array('ps', '-q', '--no-trunc'));
	$ids = $listed['code'] === 0 ? zfsmLines($listed['output']) : array();
	if (!$ids) return array();
	$format = '{{.Id}} {{.State.Paused}} {{.HostConfig.AutoRemove}} {{.HostConfig.NetworkMode}} {{.State.StartedAt}} {{.Name}}';
	$running = array();
	foreach (zfsmLines(zfsmReadWithin(10, 'docker', array_merge(array('container', 'inspect', '--format', $format), $ids))['output']) as $line) {
		if (preg_match('~^([0-9a-f]{64}) (true|false) (true|false) (?:container:([0-9a-f]{64})|\S*) (\S+) /(\S+)$~', $line, $is) !== 1) continue;
		$running[$is[1]] = array('name' => $is[6], 'keeps' => $is[2] === 'false' && $is[3] === 'false', 'on' => $is[4], 'since' => $is[5]);
	}
	return $running;
}

// Unraid's autostart: each container's name => [its place in the list, the seconds to wait after it].
function zfsmContainersAutostart() {
	$auto = array();
	foreach (@file(zfsmStatePath('/var/lib/docker/unraid-autostart'), FILE_IGNORE_NEW_LINES) ?: array() as $place => $line) {
		$parts = explode(' ', trim($line));
		$auto[$parts[0]] = array($place, (int)($parts[1] ?? 0));
	}
	return $auto;
}

// The containers to stop for those with $ids to let go of a folder, in the order they start again (zfsmContainersOrder), with those on their networks, which
// lose it with them. null when one would not come back as it was.
function zfsmContainersToStop($ids) {
	$running = zfsmContainersRunning();
	$ids = array_fill_keys($ids, true);
	do {
		$count = count($ids);
		foreach ($running as $id => $container) if (isset($ids[$container['on']])) $ids[$id] = true;
	} while (count($ids) > $count);
	$auto = zfsmContainersAutostart();
	$stop = array();
	foreach (array_keys($ids) as $id) {
		$container = $running[$id] ?? array('keeps' => false);
		// Docker starts none on the network of one that is gone.
		if (!$container['keeps'] || ($container['on'] !== '' && !isset($running[$container['on']]))) return null;
		list($place, $wait) = $auto[$container['name']] ?? array(PHP_INT_MAX, 0);
		$stop[$id] = array('place' => $place, 'wait' => $wait, 'on' => $running[$container['on']]['name'] ?? '') + $container;
	}
	return zfsmContainersOrder($stop);
}

// $containers in the order they start again: one on another's network after that one, which it stops before; else as Unraid's autostart has them, then as
// they started. 'level': how many of them it is on the network of, one through another.
function zfsmContainersOrder($containers) {
	$on = array_column($containers, 'on', 'name');
	foreach ($containers as $id => $container) {
		$level = 0;
		for ($name = $container['on']; isset($on[$name]) && $level < count($on); $name = $on[$name]) $level++;
		$containers[$id]['level'] = $level;
	}
	uasort($containers, function($a, $b) { return array($a['level'], $a['place'], $a['since']) <=> array($b['level'], $b['place'], $b['since']); });
	return $containers;
}

// Runs docker with $args on those of $containers (zfsmContainersToStop) with $ids; '' when it worked, else what it said, with their names for their IDs.
function zfsmContainersDocker($args, $ids, $containers) {
	$result = runProcess('docker', array_merge($args, $ids));
	if (($result['code'] ?? 1) === 0) return '';
	// It prints the ID of each that did work too, and says once more which did not start.
	$result['output'] = preg_replace('/^(?:[0-9a-f]{64}|(?:Error: )?failed to start containers: .*)$/m', '', $result['output'] ?? '');
	return strtr(zfsmCommandError($result, 'docker '.$args[0].' failed'), array_map(function($container) { return $container['name']; }, $containers));
}

// Stops $containers (zfsmContainersToStop), each with the time Unraid gives it; '' when all did. $asked: those Docker was asked to stop.
function zfsmContainersStop($containers, &$asked = array()) {
	$config = @parse_ini_file(zfsmStatePath('/boot/config/docker.cfg'));
	$seconds = (int)($config['DOCKER_TIMEOUT'] ?? 0) ?: 10;
	$levels = array();
	foreach ($containers as $id => $container) $levels[$container['level']][] = $id;
	krsort($levels);
	foreach ($levels as $ids) {
		$asked = array_intersect_key($containers, $asked + array_flip($ids));
		$why = zfsmContainersDocker(array('stop', '-t', (string)$seconds), $ids, $containers);
		if ($why !== '') return 'A container could not be stopped: '.$why;
	}
	return '';
}

// Of $containers, each that would write to an empty folder now (zfsmMapLost), or may: its name => why it is not started. $mounts: zfsmStopsMounts before.
function zfsmContainersLost($containers, $mounts) {
	if (!$containers || !$mounts) return array();
	$now = array_column(zfsmMountinfoRows((string)@file_get_contents(zfsmStatePath('/proc/self/mountinfo'))), 3);
	$gone = array_map('zfsmDatasetGone', array_diff_key($mounts, array_flip($now)));
	$lost = array_fill_keys(array_column($containers, 'name'), 'Docker did not say which folders it maps, and one of them may be gone');
	foreach (zfsmLines(zfsmReadWithin(60, 'docker', array_merge(array('container', 'inspect', '--format', '{{.Name}} {{json .Mounts}}'), array_column($containers, 'name')))['output']) as $line) {
		list($name, $maps) = explode(' ', ltrim($line, '/'), 2) + array(1 => '');
		$maps = json_decode($maps, true);
		if (!is_array($maps)) continue;
		unset($lost[$name]);
		foreach ($maps as $map) {
			$away = zfsmMapLost($map['Source'] ?? '', array_keys($mounts), $gone);
			if ($away !== '') $lost[$name] = $away.' is not in its place, so it would write to an empty folder there';
		}
	}
	return $lost;
}

// Whether $source, in /mnt/user, is on another disk or pool than the one $mount is on.
function zfsmShareElsewhere($source, $mount) {
	if (!zfsmUnderAny($source, array('/mnt/user'))) return false;
	$not = array(explode('/', $mount)[2] ?? '', 'user', 'user0', 'disks', 'remotes', 'addons', 'rootshare', basename(ZFSM_PREVIEW_ROOT));
	foreach (array_diff(array_map('basename', glob('/mnt/*', GLOB_ONLYDIR) ?: array()), $not) as $disk) if (file_exists('/mnt/'.$disk.substr($source, strlen('/mnt/user')))) return true;
	return false;
}

// What a container that maps the folder $source, by that path or through /mnt/user, would find empty: one of $gone, the mount points of $mounts no longer
// mounted, or $source itself in one that is, which Docker makes anew; '' for nothing. One whose dataset is destroyed (true in $gone) is no loss
// to who maps a folder above it, or a share's folder that is on another disk too.
function zfsmMapLost($source, $mounts, $gone) {
	// A tmpfs has none.
	if ($source === '') return '';
	foreach ($mounts as $mount) {
		$views = array_merge(array($mount), preg_filter('/^/', '/mnt/user', zfsmShareViews(array($mount))));
		$in = zfsmUnderAny($source, $views);
		$holds = array_filter($views, function($view) use ($source) { return zfsmUnderAny($view, array($source)); });
		$kept = !empty($gone[$mount]) && (!$in || zfsmShareElsewhere($source, $mount));
		if (isset($gone[$mount]) && !$kept && ($in || $holds)) return $mount;
		// Each folder at a pool's root is a share.
		if (($in || (dirname($mount) === '/mnt' && zfsmUnderAny($source, array('/mnt/user')))) && !file_exists($source)) return $source;
	}
	return '';
}

// Starts $containers (zfsmContainersToStop) again but those of $failed, name => why; adds each that did not start. By name: Unraid's Update makes a stopped
// container anew, under another ID, and leaves it stopped.
function zfsmContainersStart($containers, $failed = array()) {
	$start = array_filter($containers, function($container) use ($failed) { return !isset($failed[$container['name']]); });
	$last = array_key_last($start);
	foreach ($start as $id => $container) {
		$why = zfsmArrayStopping() ? 'The array is stopping' : zfsmContainersDocker(array('start'), array($container['name']), $containers);
		if ($why !== '') {
			$failed[$container['name']] = $why;
			continue;
		}
		zfsmContainerRoute($container['name']);
		for ($left = $id === $last ? 0 : $container['wait']; $left > 0 && !zfsmArrayStopping(); $left--) sleep(1);
	}
	return $failed;
}

// Unraid gives a container on br0 its route to each WireGuard tunnel at every start (addRoute, in its own process as it brings Unraid's helpers
// with it); 6.9 has none.
function zfsmContainerRoute($name) {
	$docroot = $GLOBALS['docroot'] ?? '/usr/local/emhttp';
	if (!glob(zfsmStatePath('/etc/wireguard').'/wg*.cfg')) return;
	$run = '$docroot = $_SERVER["DOCUMENT_ROOT"] = $argv[1]; require "$docroot/plugins/dynamix.docker.manager/include/DockerClient.php"; if (function_exists("addRoute")) addRoute($argv[2]);';
	runProcess($GLOBALS['zfsm_php'] ?? '/usr/bin/php', array('-r', $run, '--', $docroot, $name));
}
