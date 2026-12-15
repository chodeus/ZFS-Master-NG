<?php
// The servers (remotes.json) and ZFS hosts (hosts.json) this server sends copies to: one list of names across both, each record with
// its pinned host key, a ZFS host's with the user ssh logs in as.

// Add refuses a name the other list has: copies, schedules and diagnostics know each by its name alone.
define('ZFSM_REPLICA_LISTS', array('remotes' => array('a server', 'servers'), 'hosts' => array('a ZFS host', 'ZFS hosts')));
define('ZFSM_REPLICA_NO_LIST', 'Not a list of servers or ZFS hosts');

// Records in hosts.json carry the user they log in as; a server's in remotes.json never do (zfsmReplicaRemotesRead).
function zfsmReplicaIsHost($remote) {
	return isset($remote['user']);
}

// A user name as POSIX allows it in a portable name; never a leading '-', which ssh would read as an option.
function zfsmReplicaHostUserValid($user) {
	return is_string($user) && preg_match('/^[A-Za-z_][A-Za-z0-9_.-]{0,31}$/D', $user) === 1;
}

// Whether $entry is a whole record of $list: a server's, or a ZFS host's, which adds the user it logs in as.
function zfsmReplicaEntryValid($entry, $list) {
	return zfsmReplicaRemoteValid($entry) && ($list !== 'hosts' || zfsmReplicaHostUserValid($entry['user'] ?? null));
}

// The trusted servers ($list 'hosts': ZFS hosts) by name, null when the list can't be read; an entry in any other shape is left out, never half-used.
function zfsmReplicaRemotes($list = 'remotes') {
	return zfsmReplicaRemotesRead($list)['valid'] ?? null;
}

// One record of $list, or a string saying why there is none: a file that can't be read is not "no such server".
// Only a name a server can have is looked up, or said back.
function zfsmReplicaRemote($name, $list = 'remotes') {
	if (!zfsmReplicaSenderName($name)) return ucfirst(ZFSM_REPLICA_LISTS[$list][0]).'\'s name is '.ZFSM_REPLICA_NAME_RULE;
	$remotes = zfsmReplicaRemotes($list);
	if ($remotes === null) return zfsmReplicaRemotesUnreadable($list);
	return $remotes[$name] ?? 'No '.substr(ZFSM_REPLICA_LISTS[$list][0], 2).' here is named '.$name;
}

// The record named $name in either list (a ZFS host's has its user), or why there is none: a list that can't be read may hold it.
function zfsmReplicaRemoteNamed($name) {
	if (!zfsmReplicaSenderName($name)) return zfsmReplicaRemote($name);
	$unread = '';
	foreach (array_keys(ZFSM_REPLICA_LISTS) as $list) {
		$remotes = zfsmReplicaRemotes($list);
		if (isset($remotes[$name])) return $remotes[$name];
		if ($remotes === null && $unread === '') $unread = zfsmReplicaRemotesUnreadable($list);
	}
	return $unread !== '' ? $unread : 'No server or ZFS host here is named '.$name;
}

function zfsmReplicaRemotesUnreadable($list = 'remotes') {
	return zfsmReplicaSshDir().'/'.$list.'.json could not be read as a list of '.ZFSM_REPLICA_LISTS[$list][1].'; fix or remove it first';
}

// <$list>.json as 'valid' records by name and 'other' entries, kept as they are for a write; null when it exists but isn't a list.
function zfsmReplicaRemotesRead($list = 'remotes') {
	$file = zfsmReplicaSshDir().'/'.$list.'.json';
	if (!file_exists($file)) return array('valid' => array(), 'other' => array());
	$text = (string)@file_get_contents($file);
	// Read as objects first: as arrays, {} is an empty list and one server's record a list of its fields.
	if (!is_array(json_decode($text))) return null;
	$read = array('valid' => array(), 'other' => array());
	foreach (json_decode($text, true) as $remote) {
		if (!zfsmReplicaEntryValid($remote, $list) || isset($read['valid'][$remote['name']])) {
			$read['other'][] = $remote;
			continue;
		}
		$read['valid'][$remote['name']] = array('name' => $remote['name'], 'host' => zfsmReplicaAddress($remote['host']), 'port' => $remote['port'])
			+ ($list === 'hosts' ? array('user' => $remote['user']) : array()) + array('key' => $remote['key']);
	}
	return $read;
}

// $change gets $list's records and returns them changed, or a string saying why not; under the settings lock, written whole with the
// entries in other shapes as they were. A file that can't be read is never written over: it holds the pinned host keys.
function zfsmReplicaRemotesChange($change, $list = 'remotes') {
	$lock = zfsmReplicaSettingsLock();
	if (is_string($lock)) return $lock;
	try {
		$dir = zfsmReplicaSshDir();
		$read = zfsmReplicaRemotesRead($list);
		if ($read === null) return zfsmReplicaRemotesUnreadable($list);
		$remotes = $change($read['valid']);
		if (is_string($remotes)) return $remotes;
		// A second record under a name goes when that name does, so a removed server can't come back with another host key.
		$other = array_filter($read['other'], function($entry) use ($remotes, $list) { return !zfsmReplicaEntryValid($entry, $list) || isset($remotes[$entry['name']]); });
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return 'Could not make '.$dir;
		$saved = zfsmWriteFileAtomic($dir.'/'.$list.'.json', zfsmJson(array_merge(array_values($remotes), $other), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
		return $saved ? '' : 'Could not save '.$dir.'/'.$list.'.json';
	} finally {
		zfsmJobUnlock($lock);
	}
}

function zfsmReplicaRemoteAdd($name, $host, $port, $key, $fingerprint) {
	return zfsmReplicaListAdd(array('name' => $name, 'host' => zfsmReplicaAddress($host), 'port' => $port, 'key' => $key), $fingerprint, 'remotes');
}

function zfsmReplicaHostAdd($name, $host, $port, $user, $key, $fingerprint) {
	return zfsmReplicaListAdd(array('name' => $name, 'host' => zfsmReplicaAddress($host), 'port' => $port, 'user' => $user, 'key' => $key), $fingerprint, 'hosts');
}

// $remote added to $list only with the fingerprint the page showed, so the key saved is the one compared; a name already used in
// either list must be removed first.
function zfsmReplicaListAdd($remote, $fingerprint, $list) {
	if (!zfsmReplicaSenderName($remote['name'])) return 'Name it with '.ZFSM_REPLICA_NAME_RULE;
	if (!zfsmReplicaEntryValid($remote, $list)) return $list === 'hosts' ? 'Give the host\'s IP address, SSH port, the user to log in as, and the host key read from it' : 'Give the server\'s IP address, SSH port and the host key read from it';
	if (!is_string($fingerprint) || zfsmKeyFingerprint($remote['key']) !== $fingerprint) return 'The host key is not the one shown; read it again';
	$other = $list === 'hosts' ? 'remotes' : 'hosts';
	return zfsmReplicaRemotesChange(function($remotes) use ($remote, $list, $other) {
		$others = zfsmReplicaRemotesRead($other);
		if ($others === null) return zfsmReplicaRemotesUnreadable($other);
		$in = isset($remotes[$remote['name']]) ? $list : (isset($others['valid'][$remote['name']]) ? $other : null);
		if ($in !== null) return $remote['name'].' is already '.ZFSM_REPLICA_LISTS[$in][0].' here; remove it first to change it';
		$remotes[$remote['name']] = $remote;
		return $remotes;
	}, $list);
}

function zfsmReplicaRemoteRemove($name, $list = 'remotes') {
	if (!zfsmReplicaSenderName($name)) return ucfirst(ZFSM_REPLICA_LISTS[$list][0]).'\'s name is '.ZFSM_REPLICA_NAME_RULE;
	$why = zfsmReplicaRemotesChange(function($remotes) use ($name, $list) {
		if (!isset($remotes[$name])) return 'No '.substr(ZFSM_REPLICA_LISTS[$list][0], 2).' here is named '.$name;
		unset($remotes[$name]);
		return $remotes;
	}, $list);
	// One added again under the name starts without the old one's wait (zfsmReplicaDown).
	if ($why === '') @unlink(zfsmReplicaDownFile($name));
	return $why;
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
