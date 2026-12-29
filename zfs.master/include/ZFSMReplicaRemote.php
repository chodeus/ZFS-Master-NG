<?php
// Sending copies: this server's own key, the servers and hosts it trusts (ZFSMReplicaLists.php, host keys pinned when added), and
// ssh to a server's checker (scripts/replica-serve.php, ZFSMReplicaServe.php) or to a host's shell (ZFSMReplicaHost.php).
require_once __DIR__.'/ZFSMJobs.php';
require_once __DIR__.'/ZFSMReplicaLists.php';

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

// Make's answer when a key is already in place (or its public half is put back); null when there is none, or a damaged one is now aside.
// Runs under the settings lock (zfsmReplicaKeyMake).
function zfsmReplicaKeyInPlace($dir, $name) {
	if (!is_file($dir.'/id_ed25519')) return null;
	$read = zfsmReplicaKeyReadBack();
	if (isset($read['error'])) return $read;
	if (isset($read['public'])) return zfsmReplicaPublicKey() !== null ? array('error' => 'This server already has its key') : zfsmReplicaPublicRestore($read['public'], $name);
	// Damaged: every line that names it is useless already. Kept aside, never deleted.
	if (!@rename($dir.'/id_ed25519', $dir.'/id_ed25519.damaged-'.date('Ymd-His').'-'.bin2hex(random_bytes(3)))) return array('error' => 'The damaged key could not be moved aside in '.$dir);
	return null;
}

// Made once, and replaced only when its private half is damaged: a new key leaves every server's line naming the old one. The private
// half stays on this server.
function zfsmReplicaKeyMake() {
	$name = zfsmReplicaThisName();
	if ($name === null) return array('error' => 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE);
	$lock = zfsmReplicaSettingsLock();
	if (is_string($lock)) return array('error' => $lock);
	try {
		$dir = zfsmReplicaSshDir();
		$held = zfsmReplicaKeyInPlace($dir, $name);
		if ($held !== null) return $held;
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

// The address this server sends from to reach $host, as the kernel picks it; null when it can't be read.
function zfsmReplicaSourceAddress($host) {
	$route = runProcess('ip', array('route', 'get', $host));
	return preg_match('/\bsrc (\S+)/', (string)($route['output'] ?? ''), $match) === 1 && filter_var($match[1], FILTER_VALIDATE_IP) !== false ? $match[1] : null;
}

// The one line the other server's root adds to authorized_keys, which Settings there shows as held (zfsmReplicaKeys), or a host's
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

// After a server's name, what zfsmReplicaSshAdvice says when ssh there refuses this server's key.
define('ZFSM_REPLICA_KEY_REFUSED', ' does not accept this server\'s key: ');

// What to do about one of ssh's own failures, with ssh's last line; null for any other answer, such as the checker's refusal.
// The patterns are OpenSSH's own lines; the timeouts are glibc's and musl's wording.
function zfsmReplicaSshAdvice($remote, $result) {
	// ssh ends its own lines in \r\n, which /m's $ doesn't match before.
	$output = str_replace("\r", '', trim((string)($result['output'] ?? '')));
	$name = $remote['name'];
	$where = $remote['host'].' port '.$remote['port'];
	$host = zfsmReplicaIsHost($remote);
	$advice = array(
		'/: Permission denied \(/' => $name.ZFSM_REPLICA_KEY_REFUSED.($host ? 'add its Key Line, in Settings here, to the SSH authorized keys of '.$remote['user'].' there. '
			: 'copy its Key Line, in Settings here, into its root user\'s SSH authorized keys, and Apply there. ').'If the line is there already, '.$name.' sees this server at another address than the line\'s from=',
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

// What a Server select offers after This server: 'servers', the trusted servers then the hosts, or of one of $kinds alone (zfsmReplicaServerNames,
// $selected kept), 'hosts', theirs, and 'servers_error' when a list can't be read.
function zfsmReplicaServerLists($selected, $kinds = array('remotes', 'hosts')) {
	$found = array_map('zfsmReplicaRemotes', array_combine($kinds, $kinds));
	$unread = array_map('zfsmReplicaRemotesUnreadable', array_keys($found, null, true));
	return array('servers' => zfsmReplicaServerNames($selected, ($found['remotes'] ?? array()) + ($found['hosts'] ?? array())), 'hosts' => zfsmReplicaServerNames('', $found['hosts'] ?? null))
		+ ($unread !== array() ? array('servers_error' => implode(' ', $unread)) : array());
}

// Those (zfsmReplicaServerLists) as options, each host's marked data-host, $selected chosen.
function zfsmReplicaServerOptions($selected, $kinds = array('remotes', 'hosts')) {
	$lists = zfsmReplicaServerLists($selected, $kinds);
	return implode('', array_map(function($name) use ($selected, $lists) {
		return '<option value="'.zfsmHtml($name).'"'.(in_array($name, $lists['hosts'], true) ? ' data-host' : '').($name === $selected ? ' selected' : '').'>'.zfsmHtml($name).'</option>';
	}, $lists['servers']));
}

// Make This Server's Key while there is none, or why the key can't be used: a damaged private half (zfsmReplicaKeyMake sets it aside) or one that can't
// be read; '' for a key that works, as each row below shows it in the line to add there.
function zfsmReplicaKeyHtml() {
	if (zfsmReplicaPublicKey() === null) return 'This server needs its own key to send copies. <input type="button" value="Make This Server\'s Key" onclick="zfsmSendKey()">';
	$read = zfsmReplicaKeyReadBack();
	if (isset($read['public'])) return '';
	if (isset($read['error'])) return '<span class="zfsm-send-bad">'.zfsmHtml($read['error']).'</span>';
	return '<span class="zfsm-send-bad">This server\'s private key is damaged, so no copy can be sent. Make a new key, then give each server and host its new line.</span>'
		.' <input type="button" value="Make A New Key" onclick="zfsmSendKey()">';
}

// Settings' list of the servers and hosts copies can go to, and each of the two lists that can't be read.
function zfsmReplicaServersHtml() {
	$rows = $unread = '';
	$sender = zfsmReplicaSender();
	foreach (array_keys(ZFSM_REPLICA_LISTS) as $list) {
		$remotes = zfsmReplicaRemotes($list);
		if ($remotes === null) $unread .= '<div class="zfsm-send-bad">'.zfsmHtml(zfsmReplicaRemotesUnreadable($list)).'</div>';
		foreach ($remotes ?? array() as $remote) $rows .= zfsmReplicaRowHtml($remote, $list, $sender);
	}
	if ($rows === '') return $unread !== '' ? $unread : 'No servers or hosts yet';
	return '<div class="zfsm-table-scroll"><table class="zfsm-sched-table zfsm-send-table"><thead><tr><th>Kind</th><th>Name</th><th>Address</th><th>Test</th><th></th></tr></thead>'.$rows.'</table></div>'.$unread;
}

// $remote's tbody: its row, and one below with the line to add there ($sender: zfsmReplicaSender's), which Key Line opens; open from the start when
// there is no line, to say why.
function zfsmReplicaRowHtml($remote, $list, $sender) {
	$host = zfsmReplicaIsHost($remote);
	$line = zfsmReplicaKeyLine($remote, $sender);
	$data = array('name' => $remote['name'], 'list' => $list);
	$buttons = zfsmScheduleIconButton('Key Line', 'key', $data, 'zfsmSendLine', ' aria-expanded="'.($line === null ? 'true' : 'false').'"')
		.zfsmScheduleIconButton('Test', 'plug', $data, 'zfsmSendTest').zfsmScheduleIconButton('Remove', 'trash', $data, 'zfsmSendRemoveDialog');
	$where = $host ? 'Add this line to the SSH authorized keys of '.$remote['user'].' on '.$remote['name'] : 'Paste this line on '.$remote['name'].' under Users, root, SSH authorized keys';
	return '<tbody><tr><td><span class="zfsm-sched-what">'.($host ? 'Host (SSH)' : 'ZFS Master NG').'</span></td><td>'.zfsmHtml($remote['name']).'</td>'
		.'<td>'.($host ? zfsmHtml($remote['user']).'@<wbr>' : '').zfsmHtml($remote['host']).'<div class="zfsm-sched-note">port '.$remote['port'].'</div></td>'
		.'<td class="zfsm-send-test" aria-live="polite"></td><td class="zfsm-sched-buttons"><div>'.$buttons.'</div></td></tr>'
		.'<tr class="zfsm-send-line"'.($line === null ? '' : ' hidden').'><td colspan="5"><div class="zfsm-send-panel">'
		.($line === null ? zfsmReplicaNoLine($sender) : '<div class="zfsm-send-label">'.zfsmHtml($where).'</div><div class="zfsm-send-bar"><input type="text" readonly aria-label="'.zfsmHtml($where).'" value="'.zfsmHtml($line).'">'
			.'<button type="button" onclick="zfsmCopyField(this, this.previousElementSibling)">Copy</button></div>')
		.'<div class="zfsm-send-label">Host key: <span class="zfsm-send-print">'.zfsmHtml(zfsmKeyFingerprint($remote['key'])).'</span></div></div></td></tr></tbody>';
}

// Why a row has no line to add there, as zfsmReplicaKeyLine finds none.
function zfsmReplicaNoLine($sender) {
	if ($sender !== null) return 'The address this server sends from to it could not be read.';
	return zfsmReplicaPublicKey() === null ? 'Make this server\'s key to see the line to add there.'
		: 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE.'; rename it under Settings, Identification to see the line to add there.';
}
