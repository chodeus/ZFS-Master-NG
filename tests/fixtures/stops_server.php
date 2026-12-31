<?php
// For the tests of what stops and starts again, in their scope: a /proc of its own at $proc, and the containers and VMs of fixtures/docker and fixtures/virsh, all under $work.
// It needs $work, $root, $proc and same(), and $children, whose processes the test ends.

$id = function($letter) { return str_repeat($letter, 64); };
$uuid = function($letter) { return preg_replace('/^(.{8})(.{4})(.{4})(.{4})/', '$1-$2-$3-$4-', str_repeat($letter, 32)); };
$own = readlink('/proc/self/ns/mnt');
// One process of $proc: $has 'open' (files) and 'mounts' (its own namespace's; none: the server's), 'comm', 'cgroup' and 'cmdline'. Pids above Linux's pid_max.
$process = function($number, $has) use ($proc, $own) {
	$base = $proc.'/'.(4194400 + $number);
	mkdir($base.'/ns', 0777, true);
	mkdir($base.'/fd');
	symlink(isset($has['mounts']) ? 'mnt:['.(4026990000 + $number).']' : $own, $base.'/ns/mnt');
	foreach ($has['open'] ?? array() as $fd => $file) symlink($file, $base.'/fd/'.($fd + 3));
	if (isset($has['mounts'])) file_put_contents($base.'/mountinfo', implode("\n", $has['mounts'])."\n");
	foreach (array('comm' => "app\n", 'cgroup' => "0::/\n", 'cmdline' => '') as $file => $else) file_put_contents($base.'/'.$file, $has[$file] ?? $else);
	return $base;
};
$in_container = function($letter, $mounts, $open = array()) use ($id) {
	return array('cgroup' => '0::/docker/'.$id($letter)."\n", 'mounts' => array_merge(array('90 80 0:94 / / rw - overlay overlay rw'), $mounts), 'open' => $open);
};
$in_vm = function($letter, $open) use ($uuid) { return array('comm' => "qemu-system-x86\n", 'cmdline' => implode("\0", array('/usr/bin/qemu-system-x86_64', '-name', 'guest=Debian,debug-threads=on', '-uuid', $uuid($letter), '')), 'open' => $open); };
// The server afresh, with $server's mounts and $processes on it, each container (letter => its line in fixtures/docker) and VM (in fixtures/virsh) running.
$serves = function($server, $processes, $containers = array(), $vms = array()) use ($work, $proc, $process, $id, $uuid) {
	exec('rm -rf '.implode(' ', array_map(function($folder) use ($work) { return escapeshellarg($work.'/'.$folder).'/*'; }, array('docker', 'vms', 'root/proc', 'state/convert'))).' '.escapeshellarg($work.'/titles').' '.escapeshellarg($work.'/notified'));
	mkdir($proc.'/self');
	file_put_contents($proc.'/self/mountinfo', implode("\n", $server)."\n");
	foreach ($containers as $letter => $container) {
		file_put_contents($work.'/docker/'.$id($letter), $container."\n");
		touch($work.'/docker/'.$id($letter).'.up');
	}
	foreach ($vms as $letter => $vm) file_put_contents($work.'/vms/'.$uuid($letter), $vm."\n");
	foreach ($processes as $number => $one) $process($number, $one);
	$GLOBALS['zfsm_feed'] = array();
};
// As the one with $beside (its file in fixtures/docker or fixtures/virsh) ends, $script runs, then process $number is gone.
$ends = function($beside, $number, $script = '') use ($work, $proc, &$children) {
	$gone = $script.' rm -rf '.escapeshellarg($proc.'/'.(4194400 + $number)).';';
	$children[] = $child = proc_open(array('sh', '-c', 'trap '.escapeshellarg($gone.' exit').' TERM; echo ready; while :; do sleep 0.05; done'), array(1 => array('pipe', 'w')), $pipes);
	same("ready\n", fgets($pipes[1]), 'the process that ends it started');
	file_put_contents($work.'/'.$beside.'.pid', proc_get_status($child)['pid']."\n");
};
$log = function() use ($work) { return is_file($work.'/docker/log') ? file($work.'/docker/log', FILE_IGNORE_NEW_LINES) : array(); };
// The answer to $post, as the page gets it.
$posts = function($post) use ($root) {
	$run = '(function($given) { list($GLOBALS["zfsm_root"], $GLOBALS["docroot"], $_POST) = $given; $docroot = $_SERVER["DOCUMENT_ROOT"] = getenv("ZFSM_TEST_DOCROOT"); require $docroot."/plugins/zfs.master/backend/ZFSMAdmin.php"; })(json_decode($argv[1], true));';
	$output = shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, '-n', '-r', $run, '--', json_encode(array($root, $GLOBALS['docroot'], $post))))));
	same(true, is_array($answer = json_decode((string)$output, true)), 'an answer that can be read: '.$output);
	return $answer;
};
