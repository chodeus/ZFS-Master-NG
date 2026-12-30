<?php

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

// Which containers a convert stops, in what order, and how they start again (include/ZFSMContainers.php), on fixtures/docker.
$work = sys_get_temp_dir().'/zfsm-containers-'.getmypid().'-'.bin2hex(random_bytes(4));
$root = $work.'/root';
foreach (array('/bin', '/docker', '/root/var/lib/docker', '/root/var/local/emhttp', '/root/var/log', '/root/boot/config', '/root/etc/wireguard') as $dir) mkdir($work.$dir, 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('zfs', 'zpool') as $name) copy(__DIR__.'/fixtures/bin/'.$name, $work.'/bin/'.$name);
copy(__DIR__.'/fixtures/docker', $work.'/bin/docker');
foreach (glob($work.'/bin/*') as $file) chmod($file, 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_DOCKER='.$work.'/docker');
require __DIR__.'/fixtures/fake_bin_guard.php';
$GLOBALS['zfsm_root'] = $root;
$GLOBALS['zfsm_php'] = PHP_BINARY;
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

$id = function($letter) { return str_repeat($letter, 64); };
// $containers: letter => what fixtures/docker holds of it. Returns the IDs.
$docker = function($containers) use ($work, $id) {
	exec('rm -rf '.escapeshellarg($work.'/docker').'/*');
	foreach ($containers as $letter => $container) {
		file_put_contents($work.'/docker/'.$id($letter), $container."\n");
		touch($work.'/docker/'.$id($letter).'.up');
	}
};
$log = function() use ($work) {
	$lines = file_exists($work.'/docker/log') ? file($work.'/docker/log', FILE_IGNORE_NEW_LINES) : array();
	@unlink($work.'/docker/log');
	return $lines;
};
$array = function($state) use ($root) { file_put_contents($root.'/var/local/emhttp/var.ini', 'fsState="'.$state."\"\n"); };
$autostart = function($lines) use ($root) { file_put_contents($root.'/var/lib/docker/unraid-autostart', implode("\n", $lines)."\n"); };
$names = function($containers) { return $containers === null ? null : array_column($containers, 'name'); };
$array('Started');

// a's network carries b's, and b's carries c's; d and e are not in the autostart list, e the first to have started.
$server = array(
	'a' => 'false false bridge 2026-12-01T00:00:03.5Z vpn',
	'b' => 'false false container:'.$id('a').' 2026-12-01T00:00:04Z torrent',
	'c' => 'false false container:'.$id('b').' 2026-12-01T00:00:05Z ratio',
	'd' => 'false false br0 2026-12-01T00:00:02Z db',
	'e' => 'false false host 2026-12-01T00:00:01Z agent',
	'f' => 'false false bridge 2026-12-01T00:00:00Z films',
	'0' => 'false false none 2026-12-01T00:00:00Z not_touched',
);
$docker($server);
$autostart(array('ratio', 'films 1', 'gone 30', 'vpn 2'));
$found = zfsmContainersToStop(array($id('d'), $id('a'), $id('e'), $id('f')));
same(array('films', 'vpn', 'agent', 'db', 'torrent', 'ratio'), $names($found), 'those on a stopped one\'s network stop with it and start after it; else as Unraid starts them, then as they started');
same(array('', '', '', '', 'vpn', 'torrent'), array_column($found, 'on'), 'and each names the one whose network it is on');
same(array('ratio'), $names(zfsmContainersToStop(array($id('c')))), 'one on another\'s network stops alone');
$autostart(array('torrent', 'vpn'));
same(array('vpn', 'torrent', 'ratio'), $names(zfsmContainersToStop(array($id('b'), $id('a')))), 'one that uses the folder and is on the network of another that does starts after that one');
$autostart(array('ratio', 'films 1', 'gone 30', 'vpn 2'));
same(array(), $log(), 'nothing is stopped by looking');

// Stopped from the last level up, each with Unraid's time for it, else Docker's own; started one by one, with Unraid's wait after each but the last.
file_put_contents($root.'/boot/config/docker.cfg', "DOCKER_ENABLED=\"yes\"\nDOCKER_TIMEOUT=\"60\"\n");
same(array('', array('stop -t 60 ratio', 'stop -t 60 torrent', 'stop -t 60 films', 'stop -t 60 vpn', 'stop -t 60 agent', 'stop -t 60 db')), array(zfsmContainersStop($found), $log()), 'they stop');
same(array($id('0')), array_keys(zfsmContainersRunning()), 'and no other');
$began = microtime(true);
same(array(array(), array('start films', 'start vpn', 'start agent', 'start db', 'start torrent', 'start ratio')), array(zfsmContainersStart($found), $log()), 'they start');
$took = microtime(true) - $began;
same(true, $took >= 3 && $took < 20, 'after the waits Unraid has for them: '.$took);
unlink($root.'/boot/config/docker.cfg');
$autostart(array('films 60'));
$one = zfsmContainersToStop(array($id('f')));
$began = microtime(true);
same(array('', array(), array('stop -t 10 films', 'start films')), array(zfsmContainersStop($one), zfsmContainersStart($one), $log()), 'without a setting they get ten seconds');
same(true, microtime(true) - $began < 20, 'and there is no wait after the last');

// None is stopped that would not come back as it was.
$refused = array();
foreach (array('true false bridge 2026-12-01T00:00:00Z paused', 'false true bridge 2026-12-01T00:00:00Z removed_when_stopped', 'false false container:'.$id('9').' 2026-12-01T00:00:00Z on_one_that_is_gone') as $kind) {
	$docker(array('a' => $server['a'], 'd' => $kind));
	$refused[] = zfsmContainersToStop(array($id('a'), $id('d')));
}
$docker(array('a' => $server['a'], 'b' => 'true false container:'.$id('a').' 2026-12-01T00:00:00Z paused'));
$refused[] = zfsmContainersToStop(array($id('a')));
$refused[] = zfsmContainersToStop(array($id('d')));
touch($work.'/docker/down');
$refused[] = zfsmContainersToStop(array($id('a')));
same(array_fill(0, 6, null), $refused, 'paused, removed once stopped, on the network of one that is gone, on a paused one\'s network, not running, and Docker not answering');

// A stop that fails ends there; a start that fails is said, and the others still start.
$docker(array_intersect_key($server, array('a' => 0, 'b' => 0, 'd' => 0)));
$autostart(array());
$found = zfsmContainersToStop(array($id('a'), $id('d')));
file_put_contents($work.'/docker/'.$id('b').'.stop', "tried to kill container, but did not receive an exit event\n");
$asked = array();
same(array('A container could not be stopped: Error response from daemon: cannot stop container: torrent: tried to kill container, but did not receive an exit event', array('stop -t 10 torrent'), array('torrent')),
	array(zfsmContainersStop($found, $asked), $log(), $names($asked)), 'a failed stop names its container, and none it is on is stopped');
unlink($work.'/docker/'.$id('b').'.stop');
same(array('', array('db', 'vpn', 'torrent')), array(zfsmContainersStop($found, $asked), $names($asked)), 'each asked to stop, as they start');
file_put_contents($work.'/docker/'.$id('d').'.start', "address already in use\n");
$log();
same(array(array('db' => 'Error response from daemon: cannot start container: db: address already in use'), array('start db', 'start vpn', 'start torrent')), array(zfsmContainersStart($found), $log()), 'a failed start is said, by name');

// Updated in Unraid's Docker page meanwhile: made anew under another ID, and left stopped, or started since by hand.
foreach (array('', '.up') as $up) {
	$docker(array('d' => $server['d']));
	$found = zfsmContainersToStop(array($id('d')));
	zfsmContainersStop($found);
	rename($work.'/docker/'.$id('d'), $work.'/docker/'.$id('8'));
	if ($up !== '') touch($work.'/docker/'.$id('8').$up);
	$log();
	same(array(array(), array('start db'), array($id('8'))), array(zfsmContainersStart($found), $log(), array_keys(zfsmContainersRunning())), 'one updated while it was stopped');
}
unlink($work.'/docker/'.$id('8'));
same(array('db' => 'Error response from daemon: No such container: db'), zfsmContainersStart($found), 'one removed meanwhile');
$docker(array_intersect_key($server, array('a' => 0, 'b' => 0, 'd' => 0)));
$found = zfsmContainersToStop(array($id('a'), $id('d')));
$log();

// Once the array is stopping none starts, and the wait after one ends.
$array('Stopping');
same(array(array('db' => 'The array is stopping', 'vpn' => 'The array is stopping', 'torrent' => 'The array is stopping'), array()), array(zfsmContainersStart($found), $log()), 'none starts while the array is stopping');
$array('Started');
$autostart(array('films 60', 'db'));
$docker(array_intersect_key($server, array('d' => 0, 'f' => 0)));
$found = zfsmContainersToStop(array($id('d'), $id('f')));
file_put_contents($work.'/docker/'.$id('f').'.run', 'echo \'fsState="Stopping"\' > '.escapeshellarg($root.'/var/local/emhttp/var.ini')."\n");
$began = microtime(true);
same(array(array('db' => 'The array is stopping'), array('start films')), array(zfsmContainersStart($found), $log()), 'nor the next one');
same(true, microtime(true) - $began < 20, 'without the wait');
$array('Started');

// Its route to each WireGuard tunnel is Unraid's to give, as at each start of its own: only where there is a tunnel, and where Unraid gives one.
$docroot = $work.'/docroot';
mkdir($docroot.'/plugins/dynamix.docker.manager/include', 0700, true);
$GLOBALS['docroot'] = $docroot;
$client = $docroot.'/plugins/dynamix.docker.manager/include/DockerClient.php';
$routes = function($body) use ($client, $work, $id) {
	file_put_contents($client, '<?php '.$body);
	@unlink($work.'/routes');
	zfsmContainersStart(zfsmContainersToStop(array($id('d'))));
	return @file_get_contents($work.'/routes');
};
$adds = 'function addRoute($ct) { global $docroot; file_put_contents('.var_export($work.'/routes', true).', "$ct $docroot $_SERVER[DOCUMENT_ROOT]\n", FILE_APPEND); }';
$given = array($routes($adds));
touch($root.'/etc/wireguard/wg0.cfg');
$given[] = $routes($adds);
$given[] = $routes('');
same(array(false, 'db '.$docroot.' '.$docroot."\n", false), $given, 'the route');

echo "containers tests passed\n";
