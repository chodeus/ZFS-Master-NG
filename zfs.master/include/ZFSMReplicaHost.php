<?php
// Sending copies to a ZFS host without this plugin (TrueNAS, Proxmox, Linux, Unraid without it): its record in hosts.json adds the
// user ssh logs in as, and each request is one sh line run by that user's shell, with zfs as root, through sudo, or on zfs allow.

// Records in hosts.json carry the user they log in as; a server's in remotes.json never do (zfsmReplicaRemotesRead).
function zfsmReplicaIsHost($remote) {
	return isset($remote['user']);
}

// A user name as POSIX allows it in a portable name; never a leading '-', which ssh would read as an option.
function zfsmReplicaHostUserValid($user) {
	return is_string($user) && preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,31}$/D', $user) === 1;
}

// One ZFS host, or a string saying why there is none: a file that can't be read is not "no such host".
function zfsmReplicaHost($name) {
	if (!zfsmReplicaSenderName($name)) return 'A ZFS host\'s name is '.ZFSM_REPLICA_NAME_RULE;
	$hosts = zfsmReplicaRemotes('hosts');
	if ($hosts === null) return zfsmReplicaRemotesUnreadable('hosts');
	return $hosts[$name] ?? 'No ZFS host here is named '.$name;
}

function zfsmReplicaHostAdd($name, $host, $port, $user, $key, $fingerprint) {
	return zfsmReplicaListAdd(array('name' => $name, 'host' => zfsmReplicaAddress($host), 'port' => $port, 'user' => $user, 'key' => $key), $fingerprint, 'hosts');
}

// Ahead of every line: a user's ssh PATH often lacks the sbin folders zfs is in (sudo has its own secure_path).
define('ZFSM_REPLICA_HOST_PATH', 'PATH="$PATH:/usr/sbin:/sbin:/usr/local/sbin"; export PATH; ');

// The first line of a host's answer to the probe (zfsmReplicaHostProbe).
define('ZFSM_REPLICA_HOST_PROBE', 'zfsm-host 1');

// The line that asks how zfs runs there and its version: root, then sudo when it answers without a password, else the user itself,
// which then needs zfs allow on each dataset copies go into.
function zfsmReplicaHostProbe() {
	return 'echo '.ZFSM_REPLICA_HOST_PROBE.'; '.ZFSM_REPLICA_HOST_PATH
		.'if [ "$(id -u)" = 0 ]; then echo root; exec zfs version; fi; '
		.'if out=$(sudo -n zfs version 2>/dev/null); then echo sudo; printf \'%s\n\' "$out"; else echo allow; exec zfs version; fi';
}

// The probe's answer as array('run' => root, sudo or allow, 'version' => the lower of zfs's and its kernel module's), or array('error' => why).
function zfsmReplicaHostRead($host, $answer) {
	$lines = zfsmLines(str_replace("\r", '', (string)($answer['output'] ?? '')));
	$as = ' as '.$host['user'].' on '.$host['name'];
	if (($answer['code'] ?? 1) === 255) return array('error' => $answer['error'] ?? zfsmCommandError($answer, 'No answer from '.$host['name']));
	if (($lines[0] ?? '') !== ZFSM_REPLICA_HOST_PROBE || !in_array($lines[1] ?? '', array('root', 'sudo', 'allow'), true)) {
		return array('error' => 'The login shell of '.$host['user'].' on '.$host['name'].' did not run the check as sh would: it must be sh, bash or zsh. It said: '.(end($lines) ?: '(nothing)'));
	}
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
	return array('run' => $lines[1], 'version' => $versions[0]);
}

// A connection to $host, kept for more requests, that has read how zfs runs there: array('remote', 'files', 'run', 'version'), or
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
	return array('said' => $ready.', without sudo (it asks for a password, or is not there): give '.$host['user'].' zfs allow create,mount,receive,'
		.'readonly,canmount,volmode,userprop,destroy,rename on each dataset copies go into there');
}

// Settings' Test on a server or a ZFS host: array('said' => what is ready), or array('error' => why not).
function zfsmReplicaTestSaid($remote) {
	if (zfsmReplicaIsHost($remote)) return zfsmReplicaHostTest($remote);
	$hello = zfsmReplicaHello($remote);
	return isset($hello['area']) ? array('said' => 'Ready: copies go into '.$hello['area']) : $hello;
}

// Both lists as Settings shows them, for an answer that may change either.
function zfsmReplicaListsHtml() {
	return array('servers_html' => zfsmReplicaRemotesHtml(zfsmReplicaRemotes()), 'hosts_html' => zfsmReplicaRemotesHtml(zfsmReplicaRemotes('hosts'), 'hosts'));
}
