<?php
// Sending copies to other servers: this server's own key, the servers and ZFS hosts it trusts (each one's host key pinned when added),
// and ssh to the checker on a server (scripts/replica-serve.php, include/ZFSMReplicaServe.php), which runs one fixed zfs command per
// request, or to a ZFS host's shell (include/ZFSMReplicaHost.php).
require_once __DIR__.'/ZFSMJobs.php';

// On the flash drive, unencrypted, so the key and the pinned host keys survive a reboot. ssh refuses the flash drive's modes,
// so it reads RAM copies (zfsmReplicaKeyCopy): they protect nothing, the flash drive and its backups hold the key.
function zfsmReplicaSshDir() {
	return $GLOBALS['zfsm_ssh_dir'] ?? '/boot/config/plugins/zfs.master/ssh';
}

// Unraid's own settings file, which holds this server's name.
function zfsmReplicaIdentFile() {
	return $GLOBALS['zfsm_ident_file'] ?? '/boot/config/ident.cfg';
}

// The sender name in the key line on the servers it sends to; null when Unraid's server name breaks the sender-name rules there.
function zfsmReplicaThisName() {
	$ident = @parse_ini_file(zfsmReplicaIdentFile());
	$name = is_array($ident) ? (string)($ident['NAME'] ?? '') : '';
	return zfsmReplicaSenderName($name) ? $name : null;
}

// A public half without the private one is a make that stopped part-way: no key, so Settings offers to make it again.
function zfsmReplicaPublicKey() {
	$dir = zfsmReplicaSshDir();
	if (!is_file($dir.'/id_ed25519')) return null;
	$fields = preg_split('/\s+/', trim((string)@file_get_contents($dir.'/id_ed25519.pub')));
	if (count($fields) < 2 || zfsmKeyFingerprint($fields[0].' '.$fields[1]) === null) return null;
	return implode(' ', array_slice($fields, 0, 3));
}

// This server's public key and name for the line each server adds, read once; null until both are there.
function zfsmReplicaSender() {
	$public = zfsmReplicaPublicKey();
	$name = zfsmReplicaThisName();
	return $public === null || $name === null ? null : array('public' => $public, 'name' => $name);
}

// The lock every change to these settings holds, or why there is none.
function zfsmReplicaSettingsLock() {
	$dir = zfsmJobDir('replica-send');
	$lock = zfsmJobLock($dir.'/settings.lock');
	if ($lock === null) return 'Could not open the settings lock in '.$dir;
	return $lock === false ? 'Another change to these settings is being saved; try again' : $lock;
}

// Made once and never replaced here: a new key would leave every server's line naming the old one. The private half stays on this server.
function zfsmReplicaKeyMake() {
	$name = zfsmReplicaThisName();
	if ($name === null) return array('error' => 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE);
	$lock = zfsmReplicaSettingsLock();
	if (is_string($lock)) return array('error' => $lock);
	try {
		$dir = zfsmReplicaSshDir();
		if (is_file($dir.'/id_ed25519')) {
			$read = zfsmReplicaKeyReadBack();
			if (isset($read['error'])) return $read;
			if (isset($read['public'])) return zfsmReplicaPublicKey() !== null ? array('error' => 'This server already has its key') : zfsmReplicaPublicRestore($read['public'], $name);
			// Damaged: every line that names it is useless already. Kept aside, never deleted.
			if (!@rename($dir.'/id_ed25519', $dir.'/id_ed25519.damaged-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)))) return array('error' => 'The damaged key could not be moved aside in '.$dir);
		}
		if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return array('error' => 'Could not make '.$dir);
		$new = $dir.'/new-'.bin2hex(random_bytes(4));
		$made = runProcess('ssh-keygen', array('-q', '-t', 'ed25519', '-N', '', '-C', 'zfs.master@'.$name, '-f', $new));
		// The public half first: the private key in place is what "has its key" means.
		$placed = ($made['code'] ?? 1) === 0 && is_file($new) && @rename($new.'.pub', $dir.'/id_ed25519.pub') && @rename($new, $dir.'/id_ed25519');
		@unlink($new);
		@unlink($new.'.pub');
		if (!$placed) return array('error' => zfsmCommandError($made, 'The key could not be made'));
		return array('key' => zfsmReplicaPublicKey());
	} finally {
		zfsmJobUnlock($lock);
	}
}

// A lost or broken public half, $public as the private key reads back (zfsmReplicaKeyReadBack): the key stays the one every line names.
function zfsmReplicaPublicRestore($public, $name) {
	if (!zfsmWriteFileAtomic(zfsmReplicaSshDir().'/id_ed25519.pub', $public.' zfs.master@'.$name."\n")) return array('error' => 'The public half could not be saved');
	return array('key' => zfsmReplicaPublicKey());
}

// The private key's public half as ssh-keygen reads it back: array('public' => it), array('damaged' => true) for an empty key or one
// ssh-keygen refuses as no key, or array('error' => why) when it could not be read at all.
function zfsmReplicaKeyReadBack() {
	$file = zfsmReplicaSshDir().'/id_ed25519';
	clearstatcache(true, $file);
	if (@filesize($file) === 0) return array('damaged' => true);
	$files = zfsmReplicaKeyCopy();
	if ($files === null) return array('error' => 'The private key could not be copied to read its public half');
	try {
		$read = runProcess('ssh-keygen', array('-y', '-f', $files['key']));
	} finally {
		zfsmReplicaSshCleanup($files);
	}
	$fields = preg_split('/\s+/', trim((string)($read['output'] ?? '')));
	$public = count($fields) >= 2 ? $fields[0].' '.$fields[1] : '';
	if (($read['code'] ?? 1) === 0 && zfsmKeyFingerprint($public) !== null) return array('public' => $public);
	// OpenSSH's own line for a file that holds no key it can read: OpenSSL builds say libcrypto, LibreSSL builds the format.
	if (preg_match('/^Load key "[^"]*": (?:error in libcrypto|invalid format)$/m', str_replace("\r", '', (string)($read['output'] ?? ''))) === 1) return array('damaged' => true);
	return array('error' => zfsmCommandError($read, 'The public half could not be read back'));
}

// An IP address only: the from= in that server's key line must be an exact address (zfsmReplicaKeyFrom), so the route to it decides it.
function zfsmReplicaHostValid($host) {
	return zfsmReplicaAddress($host) !== null;
}

// The address in the short form ssh looks it up by in known_hosts (fd12::11, not fd12:0:0::11); null when it isn't an IP address.
function zfsmReplicaAddress($host) {
	$packed = is_string($host) && filter_var($host, FILTER_VALIDATE_IP) !== false ? @inet_pton($host) : false;
	return $packed === false ? null : inet_ntop($packed);
}

function zfsmReplicaPortValid($port) {
	return is_int($port) && $port >= 1 && $port <= 65535;
}

// Exactly "ssh-ed25519 <base64>": anything after it would reach known_hosts as more trusted keys.
function zfsmReplicaHostKeyValid($key) {
	return is_string($key) && preg_match('#^ssh-ed25519 [A-Za-z0-9+/]+={0,2}$#D', $key) === 1 && zfsmKeyFingerprint($key) !== null;
}

function zfsmReplicaRemoteValid($remote) {
	return is_array($remote) && zfsmReplicaSenderName($remote['name'] ?? null) && zfsmReplicaHostValid($remote['host'] ?? null)
		&& zfsmReplicaPortValid($remote['port'] ?? null) && zfsmReplicaHostKeyValid($remote['key'] ?? null);
}

// The trusted servers ($list 'hosts': ZFS hosts) by name, null when the list can't be read; an entry in any other shape is left out, never half-used.
function zfsmReplicaRemotes($list = 'remotes') {
	return zfsmReplicaRemotesRead($list)['valid'] ?? null;
}

// One trusted server, or a string saying why there is none: a file that can't be read is not "no such server".
// Only a name a server can have is looked up, or said back.
function zfsmReplicaRemote($name) {
	if (!zfsmReplicaSenderName($name)) return 'A server\'s name is '.ZFSM_REPLICA_NAME_RULE;
	$remotes = zfsmReplicaRemotes();
	if ($remotes === null) return zfsmReplicaRemotesUnreadable();
	return $remotes[$name] ?? 'No server here is named '.$name;
}

// A server and a ZFS host never share a name: copies, schedules and diagnostics know each by its name alone.
define('ZFSM_REPLICA_LISTS', array('remotes' => array('a server', 'servers'), 'hosts' => array('a ZFS host', 'ZFS hosts')));
define('ZFSM_REPLICA_NO_LIST', 'Not a list of servers or ZFS hosts');

function zfsmReplicaRemotesUnreadable($list = 'remotes') {
	return zfsmReplicaSshDir().'/'.$list.'.json could not be read as a list of '.ZFSM_REPLICA_LISTS[$list][1].'; fix or remove it first';
}

// Whether $entry is a whole record of $list: a server's, or a ZFS host's, which adds the user it logs in as.
function zfsmReplicaEntryValid($entry, $list) {
	return zfsmReplicaRemoteValid($entry) && ($list !== 'hosts' || zfsmReplicaHostUserValid($entry['user'] ?? null));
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

// The host key a server offers now, to compare with the one its own Settings page shows before it is added.
function zfsmReplicaScan($host, $port) {
	if (!zfsmReplicaHostValid($host) || !zfsmReplicaPortValid($port)) return array('error' => 'Give the server\'s IP address and its SSH port');
	$scan = runProcess('ssh-keyscan', array('-T', '10', '-t', 'ed25519', '-p', (string)$port, $host));
	// ssh-keyscan prints nothing and exits 1 for a wrong address and for SSH turned off alike.
	if (($scan['code'] ?? 1) !== 0) return array('error' => 'No host key came back from '.$host.' port '.$port.' (ssh-keyscan exit '.(int)($scan['code'] ?? 1).'): check the address and port, and that SSH is on there (on Unraid: Settings, Management Access, Use SSH)');
	foreach (preg_split('/\R/', (string)($scan['output'] ?? '')) as $line) {
		$fields = preg_split('/\s+/', trim($line));
		if (count($fields) < 3 || $fields[0][0] === '#') continue;
		$key = $fields[1].' '.$fields[2];
		if (zfsmReplicaHostKeyValid($key)) return array('key' => $key, 'fingerprint' => zfsmKeyFingerprint($key));
	}
	return array('error' => 'No ed25519 host key came back from '.$host.' port '.$port);
}

function zfsmReplicaRemoteAdd($name, $host, $port, $key, $fingerprint) {
	return zfsmReplicaListAdd(array('name' => $name, 'host' => zfsmReplicaAddress($host), 'port' => $port, 'key' => $key), $fingerprint, 'remotes');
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

// The address this server sends from to reach $host, as the kernel picks it; null when it can't be read.
function zfsmReplicaSourceAddress($host) {
	$route = runProcess('ip', array('route', 'get', $host));
	return preg_match('/\bsrc (\S+)/', (string)($route['output'] ?? ''), $match) === 1 && filter_var($match[1], FILTER_VALIDATE_IP) !== false ? $match[1] : null;
}

// The one line the other server's root adds to authorized_keys, which Settings there shows as held (zfsmReplicaKeys), or a ZFS host's
// user does: it has no checker to run, so no command=. null without a from= address.
function zfsmReplicaKeyLine($remote, $sender) {
	$from = $sender === null ? null : zfsmReplicaSourceAddress($remote['host']);
	if ($from === null) return null;
	$command = zfsmReplicaIsHost($remote) ? '' : ',command="'.ZFSM_REPLICA_SERVE.' '.$sender['name'].'"';
	return 'restrict,from="'.$from.'"'.$command.' '.$sender['public'];
}

// A RAM copy at 0600 of the private key, in a folder of its own: ssh and ssh-keygen refuse a key on the flash drive's modes.
function zfsmReplicaKeyCopy() {
	$private = @file_get_contents(zfsmReplicaSshDir().'/id_ed25519');
	if (!is_string($private) || $private === '') return null;
	$dir = zfsmJobDir('replica-send').'/ssh-'.bin2hex(random_bytes(6));
	if (!@mkdir($dir, 0700, true)) return null;
	$files = array('dir' => $dir, 'key' => $dir.'/id_ed25519', 'known_hosts' => $dir.'/known_hosts');
	if (@file_put_contents($files['key'], $private) !== false && @chmod($files['key'], 0600)) return $files;
	zfsmReplicaSshCleanup($files);
	return null;
}

// The key copy and a known_hosts holding only this server's pinned key.
function zfsmReplicaSshFiles($remote) {
	$files = zfsmReplicaKeyCopy();
	if ($files === null) return null;
	$host = $remote['port'] === 22 ? $remote['host'] : '['.$remote['host'].']:'.$remote['port'];
	if (@file_put_contents($files['known_hosts'], $host.' '.$remote['key']."\n") !== false) return $files;
	zfsmReplicaSshCleanup($files);
	return null;
}

function zfsmReplicaSshCleanup($files) {
	foreach (array('key', 'known_hosts', 'control') as $file) if (isset($files[$file])) @unlink($files[$file]);
	@rmdir($files['dir']);
}

// Only the pinned host key is trusted and nothing is forwarded; no config file can add a ProxyCommand or another key.
// LogLevel=ERROR keeps a banner or warning out of the answer, which runProcess reads with ssh's errors.
function zfsmReplicaSshArgs($remote, $files, $request) {
	$options = array('IdentitiesOnly=yes', 'IdentityAgent=none', 'BatchMode=yes', 'StrictHostKeyChecking=yes', 'UserKnownHostsFile='.$files['known_hosts'],
		'GlobalKnownHostsFile=/dev/null', 'CheckHostIP=no', 'HostKeyAlgorithms=ssh-ed25519', 'UpdateHostKeys=no', 'ForwardAgent=no', 'ForwardX11=no',
		'ClearAllForwardings=yes', 'PermitLocalCommand=no', 'LogLevel=ERROR', 'ConnectTimeout=10', 'ServerAliveInterval=15', 'ServerAliveCountMax=2');
	// One login for a connection's requests: the first starts it in the background, the rest ride it (zfsmReplicaConnect).
	if (isset($files['control'])) array_push($options, 'ControlMaster=auto', 'ControlPath='.$files['control'], 'ControlPersist=60');
	$args = array('-F', 'none', '-T', '-i', $files['key']);
	foreach ($options as $option) array_push($args, '-o', $option);
	// A server's checker runs as root.
	return array_merge($args, array('-p', (string)$remote['port'], '-l', zfsmReplicaIsHost($remote) ? $remote['user'] : 'root', '--', $remote['host'], $request));
}

// What to do about one of ssh's own failures, with ssh's last line; null for any other answer, such as the checker's refusal.
// The patterns are OpenSSH's own lines; the timeouts are glibc's and musl's wording.
function zfsmReplicaSshAdvice($remote, $result) {
	// ssh ends its own lines in \r\n, which /m's $ doesn't match before.
	$output = str_replace("\r", '', trim((string)($result['output'] ?? '')));
	$name = $remote['name'];
	$where = $remote['host'].' port '.$remote['port'];
	$host = zfsmReplicaIsHost($remote);
	$advice = array(
		'/: Permission denied \(/' => $name.' does not accept this server\'s key: '.($host ? 'add the line shown under '.$name.' here to the SSH authorized keys of '.$remote['user'].' there. '
			: 'copy the line shown under '.$name.' here into its root user\'s SSH authorized keys, and Apply there. ').'If the line is there already, '.$name.' sees this server at another address than the line\'s from=',
		'/^Host key for .+ has changed and you have requested strict checking\.$/m' => $name.'\'s host key is not the one read when it was added. '
			.'If '.$name.' was reinstalled or its SSH keys renewed, remove it here and add it again; otherwise something else answers at '.$remote['host'].', so don\'t trust it',
		'/: Connection refused$/m' => 'Nothing answers SSH at '.$where.': turn SSH on there'.($host ? '' : ' (Settings, Management Access, Use SSH)').', or check the port',
		'/: (?:Connection timed out|Operation timed out|No route to host|Network is unreachable|Host is unreachable)$/m' => $where.' can\'t be reached: check the address, and that the server is on',
	);
	$lines = preg_split('/\R/', $output);
	foreach ($advice as $pattern => $text) {
		if (preg_match($pattern, $output) === 1) return $text.'. ssh said: '.end($lines);
	}
	return null;
}

// Settings' Test: the area on the other server, or why there is none.
function zfsmReplicaHello($remote) {
	$link = zfsmReplicaConnect($remote);
	zfsmReplicaDisconnect($link);
	return isset($link['area']) ? array('area' => $link['area']) : $link;
}

// The trusted servers ($remotes, as zfsmReplicaRemotes reads them) a Server select offers after This server: one no longer trusted is
// kept while saved or chosen ($selected), so the page shows it, and Save says why not.
function zfsmReplicaServerNames($selected, $remotes) {
	$names = array_map('strval', array_keys($remotes ?? array()));
	if ($selected !== '' && !in_array($selected, $names, true)) $names[] = $selected;
	return $names;
}

// Those as options, $selected chosen.
function zfsmReplicaServerOptions($selected) {
	return implode('', array_map(function($name) use ($selected) {
		return '<option value="'.zfsmHtml($name).'"'.($name === $selected ? ' selected' : '').'>'.zfsmHtml($name).'</option>';
	}, zfsmReplicaServerNames($selected, zfsmReplicaRemotes())));
}

// The key, and why no copy can be sent when its private half is damaged (zfsmReplicaKeyMake sets it aside) or can't be read.
function zfsmReplicaKeyHtml() {
	$public = zfsmReplicaPublicKey();
	if ($public === null) return '<input type="button" value="Make This Server\'s Key" onclick="zfsmSendKey()">';
	$html = '<input type="text" readonly style="width:100%" aria-label="This server\'s public key" value="'.zfsmHtml($public).'">';
	$read = zfsmReplicaKeyReadBack();
	if (isset($read['public'])) return $html;
	if (isset($read['error'])) return $html.'<span style="display:block;color:#e22828">'.zfsmHtml($read['error']).'</span>';
	return $html.'<span style="display:block;color:#e22828">Its private half is damaged, so no copy can be sent. Make a new key, then give each server and ZFS host its new line.</span>'
		.'<input type="button" value="Make A New Key" onclick="zfsmSendKey()">';
}

// $list's records (zfsmReplicaRemotes), each with Test, Remove and the line to add there.
function zfsmReplicaRemotesHtml($remotes, $list = 'remotes') {
	if ($remotes === null) return '<span style="color:#e22828">'.zfsmHtml(zfsmReplicaRemotesUnreadable($list)).'</span>';
	if (!$remotes) return 'None yet';
	$sender = zfsmReplicaSender();
	$no_line = 'The address this server sends from to it could not be read.';
	if ($sender === null) $no_line = zfsmReplicaPublicKey() === null ? 'Make this server\'s key to see the line to add there.' : 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE.'; rename it under Settings, Identification to see the line to add there.';
	$html = '';
	foreach ($remotes as $remote) {
		$id = 'zfsm-send-'.bin2hex($remote['name']);
		$name = zfsmHtml(zfsmJson($remote['name']));
		$user = zfsmReplicaIsHost($remote) ? $remote['user'].'@' : '';
		$html .= '<span style="display:block">'.zfsmHtml($remote['name'].' ('.$user.$remote['host'].' port '.$remote['port'].'), host key '.zfsmKeyFingerprint($remote['key']))
			.' <input type="button" value="Test" onclick="zfsmSendTest('.$name.', \''.$id.'\', \''.$list.'\')">'
			.' <input type="button" value="Remove" onclick="zfsmSendRemove('.$name.', \''.$list.'\')">'
			.' <span id="'.$id.'"></span></span>';
		$line = zfsmReplicaKeyLine($remote, $sender);
		if ($line !== null) {
			$label = $user !== '' ? 'The line to add to the SSH authorized keys of '.$remote['user'].' on ' : 'The line to add on ';
			$html .= '<input type="text" readonly style="width:100%" aria-label="'.zfsmHtml($label.$remote['name']).'" value="'.zfsmHtml($line).'">';
		} else {
			$html .= '<span style="display:block">'.$no_line.'</span>';
		}
	}
	return $html;
}
