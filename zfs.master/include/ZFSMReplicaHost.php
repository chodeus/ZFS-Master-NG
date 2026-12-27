<?php
// Hosts over SSH without this plugin (TrueNAS, Proxmox, Linux, Unraid without it): each record in hosts.json adds the user ssh logs in as,
// and each request is one sh line run by that user's shell, with zfs as root, through sudo, or on zfs allow.

// Ahead of every line: a user's ssh PATH often lacks the sbin folders zfs is in (sudo has its own secure_path).
define('ZFSM_REPLICA_HOST_PATH', 'PATH="$PATH:/usr/sbin:/sbin:/usr/local/sbin"; export PATH; ');

// The first line of a host's answer to the probe (zfsmReplicaHostProbe).
define('ZFSM_REPLICA_HOST_PROBE', 'zfsm-host 1');

// What copies need on a host, by the tool that makes them there: the line that says its version, the pattern that reads it, the oldest that
// will do, what the copies go to, and the one system that will do when not any (a folder's mounts are read from Linux's /proc). 'sudo': that
// line through sudo, when a run has sudo start sh and not the tool.
define('ZFSM_REPLICA_HOST_TOOLS', array(
	'zfs' => array('ask' => 'zfs version', 'says' => '/^zfs(?:-kmod)?-(\d+\.\d+\.\d+)/', 'named' => 'OpenZFS', 'least' => '2.0', 'to' => 'datasets'),
	'rsync' => array('ask' => 'rsync --version', 'sudo' => 'sh -c \'rsync --version\'', 'says' => '/^rsync +version v?(\d+\.\d+\.\d+)/', 'named' => 'rsync', 'least' => '3.1', 'to' => 'folders', 'system' => 'Linux')));

// The line that asks the host's system, then each of $tools: how it runs there (root, through sudo, or as the user, after sudo's last line),
// its lines that start with its name (its version's), its last, and its exit code. The rest, sudo's own words too, could be past what an answer holds.
function zfsmReplicaHostProbe($tools) {
	$parts = array_map(function($tool) {
		$ask = ZFSM_REPLICA_HOST_TOOLS[$tool]['ask'];
		$sudo = ZFSM_REPLICA_HOST_TOOLS[$tool]['sudo'] ?? $ask;
		return 'if [ "$(id -u)" = 0 ]; then echo root; out=$('.$ask.' 2>&1); elif out=$(sudo -n '.$sudo.' 2>&1); then echo sudo; '
			.'else echo allow; printf \'%s\n\' "${out:-nothing}" | tail -n 1; out=$('.$ask.' 2>&1); fi; code=$?; printf \'%s\n\' "$out" | grep \'^'.$tool.'\'; printf \'%s\n\' "$out" | tail -n 1; echo "exit $code"';
	}, $tools);
	return 'echo '.ZFSM_REPLICA_HOST_PROBE.'; '.ZFSM_REPLICA_HOST_PATH.'uname -s; '.implode('; ', $parts);
}

// Why the probe's answer $lines can't be read; null when the login shell ran the probe as sh does, each part to its end ($whole).
function zfsmReplicaHostShellError($host, $lines, $whole) {
	$shell = 'The login shell of '.$host['user'].' on '.$host['name'];
	if (array_search(ZFSM_REPLICA_HOST_PROBE, $lines, true) > 0) {
		return $shell.' printed a line before the check ran, so copies can\'t read its answers: '
			.'stop its startup files (such as ~/.bashrc) printing when ssh runs a command. It printed: '.$lines[0];
	}
	if (($lines[0] ?? '') === ZFSM_REPLICA_HOST_PROBE && $whole) return null;
	return $shell.' did not run the check as sh would: it must be sh, bash or zsh. It said: '.(end($lines) ?: '(nothing)');
}

// The probe's answer on each of $tools (zfsmReplicaHostTool), or array('error' => why) when it can't be read.
function zfsmReplicaHostRead($host, $answer, $tools) {
	if (($answer['code'] ?? 1) === 255) return array('error' => $answer['error'] ?? zfsmCommandError($answer, 'No answer from '.$host['name']));
	if (isset($answer['long'])) return array('error' => $answer['error'].': stop its user\'s startup files (such as ~/.bashrc) printing when ssh runs a command');
	$lines = zfsmLines(str_replace("\r", '', (string)($answer['output'] ?? '')));
	preg_match_all('/^(root|sudo|allow)\n((?:.*\n)*?)exit (\d+)$/m', implode("\n", $lines), $parts, PREG_SET_ORDER);
	$shell = zfsmReplicaHostShellError($host, $lines, count($parts) === count($tools));
	if ($shell !== null) return array('error' => $shell);
	return array_combine($tools, array_map(function($tool, $part) use ($host, $lines) { return zfsmReplicaHostTool($host, $tool, $lines[1], $part); }, $tools, $parts));
}

// The lowest version a tool's $lines say, as zfs and its kernel module can differ; null when none does.
function zfsmReplicaHostVersion($need, $lines) {
	$versions = array();
	foreach ($lines as $line) {
		if (preg_match($need['says'], $line, $match) === 1) $versions[] = $match[1];
	}
	usort($versions, 'version_compare');
	return $versions[0] ?? null;
}

// One tool's $part of the probe's answer from a host whose system is $system: array('run' => root, sudo or allow, 'version',
// 'sudo' => what sudo last said when it failed), or array('error' => why no copies go there).
function zfsmReplicaHostTool($host, $tool, $system, $part) {
	$need = ZFSM_REPLICA_HOST_TOOLS[$tool];
	list(, $run, $said, $code) = $part;
	$lines = zfsmLines($said);
	$sudo = $run === 'allow' ? array_shift($lines) : '';
	$needs = '; copies to '.$need['to'].' need ';
	if ($system !== ($need['system'] ?? $system)) return array('error' => $host['name'].' runs '.$system.$needs.$need['system']);
	if ($code !== '0') {
		// 126 and 127: sh found none to run.
		$not = in_array($code, array('126', '127'), true) ? $host['name'].' has no '.$tool.' that '.$host['user'].' can run' : $need['ask'].' failed as '.$host['user'].' on '.$host['name'];
		return array('error' => $not.' ('.(end($lines) ?: 'it said nothing').')'.$needs.$need['named'].' '.$need['least'].' or later');
	}
	$version = zfsmReplicaHostVersion($need, $lines);
	if ($version === null) return array('error' => $need['ask'].' as '.$host['user'].' on '.$host['name'].($run === 'sudo' ? ' through sudo' : '').' did not say which '.$need['named'].' it is: '.($lines[0] ?? '(nothing)'));
	if (version_compare($version, $need['least'], '<')) return array('error' => $host['name'].' has '.$need['named'].' '.$version.$needs.$need['least'].' or later');
	return array('run' => $run, 'version' => $version, 'sudo' => $sudo);
}

// A connection to $host, kept for more requests, and what its probe read of $tools (zfsmReplicaHostRead): array('link', 'read'), or
// array('error' => why). zfsmReplicaDisconnect ends the link.
function zfsmReplicaHostLink($host, $tools) {
	$asked = zfsmReplicaLinkAsk($host, zfsmReplicaHostProbe($tools));
	if (isset($asked['error'])) return $asked;
	list($link, $answer) = $asked;
	$read = zfsmReplicaHostRead($host, $answer, $tools);
	if (isset($read['error'])) {
		zfsmReplicaDisconnect($link);
		return $read;
	}
	@unlink(zfsmReplicaDownFile($host['name']));
	return array('link' => $link, 'read' => $read);
}

// A connection to $host for the copies $tool makes there: array('remote', 'files', 'run', 'version', 'sudo'), or array('error' => why).
// zfsmReplicaDisconnect ends it.
function zfsmReplicaHostConnect($host, $tool = 'zfs') {
	$asked = zfsmReplicaHostLink($host, array($tool));
	if (isset($asked['error'])) return $asked;
	$read = $asked['read'][$tool];
	if (!isset($read['error'])) return $asked['link'] + $read;
	zfsmReplicaDisconnect($asked['link']);
	return $read;
}

// Settings' Test on a host: what copies it takes and as whom, or why none.
function zfsmReplicaHostTest($host) {
	$asked = zfsmReplicaHostLink($host, array_keys(ZFSM_REPLICA_HOST_TOOLS));
	if (isset($asked['error'])) return $asked;
	zfsmReplicaDisconnect($asked['link']);
	$takes = $not = array();
	foreach ($asked['read'] as $tool => $read) {
		$need = ZFSM_REPLICA_HOST_TOOLS[$tool];
		if (isset($read['error'])) $not[] = $read['error'];
		else $takes[zfsmReplicaHostAs($host, $tool, $read)][] = 'to '.$need['to'].' ('.$need['named'].' '.$read['version'].')';
	}
	if (!$takes) return array('error' => implode('. And ', $not));
	$ready = array_map(function($as, $to) { return 'copies '.implode(' and ', $to).', as '.$as; }, array_keys($takes), $takes);
	return array('said' => implode('. But ', array_merge(array('Ready: '.implode('. Also ', $ready)), $not)));
}

// Whom $tool runs as on $host, as $read found it, with what that leaves to do or changes.
function zfsmReplicaHostAs($host, $tool, $read) {
	if ($read['run'] !== 'allow') return $host['user'].($read['run'] === 'sudo' ? ' through sudo' : '');
	return $host['user'].' without sudo (sudo -n '.($tool === 'rsync' ? 'sh' : 'zfs version').' said: '.$read['sudo'].'): '.($tool === 'rsync' ? 'the files there will belong to '.$host['user']
		: 'give '.$host['user'].' zfs allow create,mount,receive,readonly,canmount,volmode,userprop,destroy,rename,rollback on each dataset copies go into there');
}

// The line that runs zfs with $args on the host $link reached; $before is a step zfs reads from.
function zfsmReplicaHostLine($link, $args, $before = '') {
	return zfsmReplicaHostRun($link, 'zfs', $args, $before);
}

// The line that runs $command with $args in the user's shell on the host $link reached, through sudo when its probe found it runs so.
// Quoted by hand: escapeshellarg drops bytes that a UTF-8 locale finds invalid.
function zfsmReplicaHostRun($link, $command, $args, $before = '') {
	$quoted = array_map(function($arg) { return '\''.str_replace('\'', '\'\\\'\'', (string)$arg).'\''; }, $args);
	return ZFSM_REPLICA_HOST_PATH.$before.($link['run'] === 'sudo' ? 'sudo -n ' : '').$command.' '.implode(' ', $quoted);
}

// $answer from a host's command that ran, without what sudo says of itself on each run on some hosts: sudo: unable to resolve host, or a bad
// line in its settings (the file and place, the line, and a mark under it).
function zfsmReplicaHostQuiet($link, $answer) {
	if (($link['run'] ?? '') !== 'sudo') return $answer;
	$answer['output'] = rtrim(preg_replace('~^(?:sudo: .*|/\S+:\d+:\d+: .*\n.*\n[ \t]*\^\~*)(?:\n|\z)~m', '', (string)$answer['output']), "\n");
	return $answer;
}

// Whether the host $link reached has zstd to read a compressed stream.
function zfsmReplicaHostZstd($link) {
	$answer = zfsmReplicaAsk($link, ZFSM_REPLICA_HOST_PATH.'command -v zstd');
	return $answer['code'] === 0 && trim((string)$answer['output']) !== '';
}

// After a receive on the host $link reached: '' when the copy took each -o of zfsmReplicateReceiveArgs, else what to run there. A user on
// zfs allow without one still gets the copy: zfs receive only warns of a property it can't set, and exits 0.
function zfsmReplicaHostHeld($link, $plan) {
	$want = array('readonly' => 'on') + ($plan['type'] === 'filesystem' ? array('canmount' => 'noauto') : array('volmode' => 'none'));
	if ($plan['how'] !== '' && !$plan['raw']) $want[ZFSM_REPLICA_RAW] = 'off';
	$where = zfsmReplicaTargetWhere($link, $plan['dest']);
	$answer = zfsmReplicaAsk($link, zfsmReplicaHostLine($link, array('get', '-H', '-p', '-o', 'property,value,source', implode(',', array_keys($want)), $plan['dest'])));
	$pairs = function($props) { return implode(', ', array_map(function($property) use ($props) { return $property.'='.$props[$property]; }, array_keys($props))); };
	if ($answer['code'] !== 0) return 'Whether '.$where.' got '.$pairs($want).' could not be read: '.rtrim($answer['error'], '.');
	$found = array();
	foreach (zfsmLines($answer['output']) as $line) {
		$field = explode("\t", $line);
		// Only a value set on the copy itself, not one inherited from a dataset above it, as zfsmReplicaTargetCrypt reads the mark.
		if (count($field) === 3 && $field[2] === 'local') $found[$field[0]] = $field[1];
	}
	$missed = array_diff_assoc($want, $found);
	if ($missed === array()) return '';
	$allow = implode(',', array_map(function($property) { return $property === ZFSM_REPLICA_RAW ? 'userprop' : $property; }, array_keys($missed)));
	return $where.' did not get '.$pairs($missed).', which its user may not set there: on the host run zfs allow '.$link['remote']['user'].' '.$allow.' '
		.zfsmReplicaHostTyped(substr($plan['dest'], 0, strrpos($plan['dest'], '/'))).', then zfs set '.str_replace(', ', ' ', $pairs($missed)).' '.zfsmReplicaHostTyped($plan['dest']);
}

// $name as a line to type at the host's shell names it: its spaces escaped, as quotes in the log become ? (zfsmSafeText), and a
// name holds no other character sh reads.
function zfsmReplicaHostTyped($name) {
	return str_replace(' ', '\\ ', $name);
}
