<?php
// Sending copies to a ZFS host without this plugin (TrueNAS, Proxmox, Linux, Unraid without it): its record in hosts.json adds the
// user ssh logs in as, and each request is one sh line run by that user's shell, with zfs as root, through sudo, or on zfs allow.

// Ahead of every line: a user's ssh PATH often lacks the sbin folders zfs is in (sudo has its own secure_path).
define('ZFSM_REPLICA_HOST_PATH', 'PATH="$PATH:/usr/sbin:/sbin:/usr/local/sbin"; export PATH; ');

// The first line of a host's answer to the probe (zfsmReplicaHostProbe).
define('ZFSM_REPLICA_HOST_PROBE', 'zfsm-host 1');

// The line that asks how zfs runs there and its version: root, then sudo when sudo -n zfs version works, else the user itself (after
// sudo's last line), which then needs zfs allow on each dataset copies go into.
function zfsmReplicaHostProbe() {
	return 'echo '.ZFSM_REPLICA_HOST_PROBE.'; '.ZFSM_REPLICA_HOST_PATH
		.'if [ "$(id -u)" = 0 ]; then echo root; exec zfs version; fi; '
		.'if out=$(sudo -n zfs version 2>&1); then echo sudo; printf \'%s\n\' "$out"; '
		.'else echo allow; printf \'%s\n\' "${out:-nothing}" | tail -n 1; exec zfs version; fi';
}

// Why the probe's answer lines can't be read, or null when the login shell ran the probe as sh does.
function zfsmReplicaHostShellError($host, $lines) {
	$shell = 'The login shell of '.$host['user'].' on '.$host['name'];
	if (array_search(ZFSM_REPLICA_HOST_PROBE, $lines, true) > 0) {
		return $shell.' printed a line before the check ran, so copies can\'t read its answers: '
			.'stop its startup files (such as ~/.bashrc) printing when ssh runs a command. It printed: '.$lines[0];
	}
	if (($lines[0] ?? '') === ZFSM_REPLICA_HOST_PROBE && in_array($lines[1] ?? '', array('root', 'sudo', 'allow'), true)) return null;
	return $shell.' did not run the check as sh would: it must be sh, bash or zsh. It said: '.(end($lines) ?: '(nothing)');
}

// The probe's answer as array('run' => root, sudo or allow, 'version' => the lower of zfs's and its kernel module's, 'sudo' => what
// sudo -n zfs version last said when it failed), or array('error' => why).
function zfsmReplicaHostRead($host, $answer) {
	$lines = zfsmLines(str_replace("\r", '', (string)($answer['output'] ?? '')));
	$as = ' as '.$host['user'].' on '.$host['name'];
	if (($answer['code'] ?? 1) === 255) return array('error' => $answer['error'] ?? zfsmCommandError($answer, 'No answer from '.$host['name']));
	$shell = zfsmReplicaHostShellError($host, $lines);
	if ($shell !== null) return array('error' => $shell);
	$sudo = $lines[1] === 'allow' ? array_splice($lines, 2, 1) : array();
	$through = $lines[1] === 'sudo' ? ' through sudo' : '';
	// Through sudo the answer is printf's, after a zfs version that worked.
	if (($answer['code'] ?? 1) !== 0) return array('error' => 'zfs version failed'.$as.', so its OpenZFS could not be read (2.0 or later is needed): '.end($lines));
	$versions = array();
	foreach (array_slice($lines, 2) as $line) {
		if (preg_match('/^zfs(?:-kmod)?-(\d+\.\d+\.\d+)/', $line, $match) === 1) $versions[] = $match[1];
	}
	if (!$versions) return array('error' => 'zfs version'.$as.$through.' did not say which OpenZFS it is: '.(end($lines) ?: '(nothing)'));
	usort($versions, 'version_compare');
	if (version_compare($versions[0], '2.0.0', '<')) return array('error' => $host['name'].' has OpenZFS '.$versions[0].'; copies need 2.0 or later');
	return array('run' => $lines[1], 'version' => $versions[0], 'sudo' => $sudo[0] ?? '');
}

// A connection to $host, kept for more requests, that has read how zfs runs there: array('remote', 'files', 'run', 'version', 'sudo'), or
// array('error' => why). zfsmReplicaDisconnect ends it.
function zfsmReplicaHostConnect($host) {
	$asked = zfsmReplicaLinkAsk($host, zfsmReplicaHostProbe());
	if (isset($asked['error'])) return $asked;
	list($link, $answer) = $asked;
	$read = zfsmReplicaHostRead($host, $answer);
	if (isset($read['error'])) {
		zfsmReplicaDisconnect($link);
		return $read;
	}
	@unlink(zfsmReplicaDownFile($host['name']));
	return $link + $read;
}

// Settings' Test on a ZFS host: how zfs runs there, or why it can't.
function zfsmReplicaHostTest($host) {
	$link = zfsmReplicaHostConnect($host);
	zfsmReplicaDisconnect($link);
	if (isset($link['error'])) return array('error' => $link['error']);
	$ready = 'Ready: OpenZFS '.$link['version'].', as '.$host['user'];
	if ($link['run'] === 'sudo') return array('said' => $ready.' through sudo');
	if ($link['run'] === 'root') return array('said' => $ready);
	return array('said' => $ready.', without sudo (sudo -n zfs version said: '.$link['sudo'].'): give '.$host['user'].' zfs allow create,mount,receive,'
		.'readonly,canmount,volmode,userprop,destroy,rename,rollback on each dataset copies go into there');
}

// The line that runs zfs with $args in the user's shell on the host $link reached, as its probe found zfs runs there; $before is a step
// zfs reads from. Quoted by hand: escapeshellarg drops bytes that a UTF-8 locale finds invalid.
function zfsmReplicaHostLine($link, $args, $before = '') {
	$quoted = array_map(function($arg) { return '\''.str_replace('\'', '\'\\\'\'', (string)$arg).'\''; }, $args);
	return ZFSM_REPLICA_HOST_PATH.$before.($link['run'] === 'sudo' ? 'sudo -n ' : '').'zfs '.implode(' ', $quoted);
}

// $answer from a ZFS host's zfs that ran, without what sudo says of itself on each run on some hosts (such as sudo: unable to resolve host).
function zfsmReplicaHostQuiet($link, $answer) {
	if (($link['run'] ?? '') !== 'sudo') return $answer;
	$answer['output'] = implode("\n", preg_grep('/^sudo: /', explode("\n", (string)$answer['output']), PREG_GREP_INVERT));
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

// $name as a line to type at the host's shell names it: its spaces escaped, as quotes in a log or notification become ? (zfsmSafeText), and a
// name holds no other character sh reads.
function zfsmReplicaHostTyped($name) {
	return str_replace(' ', '\\ ', $name);
}
