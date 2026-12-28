<?php
// Sending to other servers (include/ZFSMReplicaRemote.php), with the real ssh-keygen and ssh -G; the fake ssh runs the checker's
// real request handling (fixtures/fake_ssh_serve.php), so hello goes through it.

error_reporting(E_ALL);
set_error_handler(function($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) return false;
	throw new ErrorException($message, 0, $severity, $file, $line);
});

require __DIR__.'/fixtures/fake_bin_guard.php';
require_once __DIR__.'/../zfs.master/backend/ZFSMOperations.php';

function same($expected, $actual, $message) {
	if ($expected === $actual) return;
	fwrite(STDERR, "FAILED: $message\nExpected: ".var_export($expected, true)."\nActual: ".var_export($actual, true)."\n");
	exit(1);
}

// The real OpenSSH client tools (tests/ci_php.sh installs them); without them this test would check nothing.
exec('command -v ssh-keygen; command -v ssh', $found);
same(2, count($found), 'ssh-keygen and ssh are installed');

$work = sys_get_temp_dir().'/zfsm-send-'.getmypid().'-'.bin2hex(random_bytes(4));
mkdir($work.'/bin', 0700, true);
register_shutdown_function(function() use ($work) { exec('rm -rf '.escapeshellarg($work)); });
foreach (array('zfs', 'zpool') as $fake) copy(getenv('ZFSM_TEST_BIN_DIR').'/'.$fake, $work.'/bin/'.$fake) && chmod($work.'/bin/'.$fake, 0755);
$script = function($name, $body) use ($work) {
	file_put_contents($work.'/bin/'.$name, "#!/bin/sh\n".$body);
	chmod($work.'/bin/'.$name, 0755);
};
// ssh-keyscan and ip answer from the test; ssh (fixtures/fake_ssh) checks what it was given, then runs the checker as sshd's forced command would.
$script('ssh-keyscan', "printf '%s\\n' \"ssh-keyscan \$*\" >> \"\$ZFSM_TEST_SSH_LOG\"\necho \"# \$*: SSH-2.0-OpenSSH_10.0\" >&2\n[ -n \"\${ZFSM_TEST_SCAN:-}\" ] && printf '%s\\n' \"\$ZFSM_TEST_SCAN\"\nexit \"\${ZFSM_TEST_SCAN_EXIT:-0}\"\n");
$script('ip', "printf '%s\\n' \"ip \$*\" >> \"\$ZFSM_TEST_SSH_LOG\"\n[ -n \"\${ZFSM_TEST_NO_ROUTE:-}\" ] && exit 2\nprintf '%s dev br0 src 10.0.20.5 uid 0 \\n    cache \\n' \"\$3\"\n");
copy(__DIR__.'/fixtures/fake_ssh', $work.'/bin/ssh') && chmod($work.'/bin/ssh', 0755);
putenv('ZFSM_TEST_BIN_DIR='.$work.'/bin');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');
putenv('ZFSM_TEST_SSH_LOG='.$work.'/ssh.log');
putenv('ZFSM_TEST_PHP='.PHP_BINARY);
putenv('ZFSM_TEST_SERVE='.__DIR__.'/fixtures/fake_ssh_serve.php');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$GLOBALS['zfsm_ident_file'] = $work.'/ident.cfg';
putenv('ZFSM_TEST_FLASH_KEY='.$work.'/flash/ssh/id_ed25519');
$log = function() use ($work) {
	$lines = is_file($work.'/ssh.log') ? file($work.'/ssh.log', FILE_IGNORE_NEW_LINES) : array();
	@unlink($work.'/ssh.log');
	return $lines;
};

// The name the other server knows this one by is Unraid's server name, within its sender-name rules.
file_put_contents($work.'/ident.cfg', "NAME=\"bad name\"\n");
same(null, zfsmReplicaThisName(), 'a server name with a space can\'t name a sender');
same(array('error' => 'This server\'s name must be 1 to 64 letters, digits, _ . : or -, starting with a letter or digit'), zfsmReplicaKeyMake(), 'so no key is made for it');
same(false, is_dir($work.'/flash/ssh'), 'and nothing is written');
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
same('tower', zfsmReplicaThisName(), 'Unraid\'s server name');

// The key: made once by the real ssh-keygen, its public half fingerprinted as ssh-keygen -l does, never replaced.
same(null, zfsmReplicaPublicKey(), 'no key yet');
same(true, strpos(zfsmReplicaKeyHtml(), 'onclick="zfsmSendKey()"') !== false, 'so Settings offers to make it');
$made = zfsmReplicaKeyMake();
$public = trim(file_get_contents($work.'/flash/ssh/id_ed25519.pub'));
same(array('key' => $public), $made, 'the key is made');
same(1, preg_match('/^ssh-ed25519 \S+ zfs\.master@tower$/D', $public), 'an ed25519 key named for this server: '.$public);
exec('ssh-keygen -l -E sha256 -f '.escapeshellarg($work.'/flash/ssh/id_ed25519.pub'), $listed);
same(explode(' ', $listed[0])[1] ?? '', zfsmKeyFingerprint($public), 'its fingerprint is the one ssh-keygen -l prints');
same(array('id_ed25519', 'id_ed25519.pub'), array_values(array_diff(scandir($work.'/flash/ssh'), array('.', '..'))), 'nothing else is left beside it');
$private = file_get_contents($work.'/flash/ssh/id_ed25519');
same(array('error' => 'This server already has its key'), zfsmReplicaKeyMake(), 'a second make is refused');
same($private, file_get_contents($work.'/flash/ssh/id_ed25519'), 'and the key stays the same');
same('', zfsmReplicaKeyHtml(), 'Settings asks nothing of a key that works');
// A lost or emptied public half is read back from the private key by the real ssh-keygen -y, never replaced by a new key.
foreach (array('lost' => null, 'emptied' => '') as $how => $content) {
	if ($content === null) unlink($work.'/flash/ssh/id_ed25519.pub');
	else file_put_contents($work.'/flash/ssh/id_ed25519.pub', $content);
	same(array(null, true), array(zfsmReplicaPublicKey(), strpos(zfsmReplicaKeyHtml(), 'onclick="zfsmSendKey()"') !== false), 'a '.$how.' public half offers Make again');
	same(array('key' => $public), zfsmReplicaKeyMake(), 'which reads the same key back');
	same($private, file_get_contents($work.'/flash/ssh/id_ed25519'), 'and leaves the private half as it was');
}

// A damaged or emptied private half is set aside, never deleted, and a new key made: every line naming the old one is useless already.
$aside = function() use ($work) { return glob($work.'/flash/ssh/id_ed25519.damaged-*'); };
foreach (array('damaged' => "-----BEGIN OPENSSH PRIVATE KEY-----\nbroken\n-----END OPENSSH PRIVATE KEY-----\n", 'emptied' => '') as $how => $content) {
	file_put_contents($work.'/flash/ssh/id_ed25519', $content);
	$html = zfsmReplicaKeyHtml();
	same(array(true, true), array(strpos($html, 'private key is damaged, so no copy can be sent. Make a new key, then give each server and host its new line.') !== false, strpos($html, '<input type="button" value="Make A New Key" onclick="zfsmSendKey()">') !== false),
		'Settings says a '.$how.' private half sends nothing, and offers a new key');
	$remade = zfsmReplicaKeyMake();
	$new = trim(file_get_contents($work.'/flash/ssh/id_ed25519.pub'));
	same(array(array('key' => $new), true, array($content)), array($remade, $new !== $public, array_map('file_get_contents', $aside())), 'a new key is made, and the '.$how.' one kept aside');
	same(array('public' => implode(' ', array_slice(explode(' ', $new), 0, 2))), zfsmReplicaKeyReadBack(), 'the new private half reads back to its public half');
	same('', zfsmReplicaKeyHtml(), 'and Settings asks no more');
	array_map('unlink', $aside());
	$public = $new;
}
$private = file_get_contents($work.'/flash/ssh/id_ed25519');
// A key that could not be read is not a damaged one: it stays, and both say why.
$script('ssh-keygen', "echo 'ssh-keygen: out of memory' >&2\nexit 1\n");
same('<span class="zfsm-send-bad">ssh-keygen: out of memory</span>', zfsmReplicaKeyHtml(), 'Settings says why the key could not be read');
same(array(array('error' => 'ssh-keygen: out of memory'), $private, array()), array(zfsmReplicaKeyMake(), file_get_contents($work.'/flash/ssh/id_ed25519'), $aside()), 'and Make leaves the key where it is');
unlink($work.'/bin/ssh-keygen');

// A failed ssh-keygen leaves no key and says why.
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash2/ssh';
$script('ssh-keygen', "echo 'ssh-keygen: out of entropy' >&2\nexit 1\n");
same(array('error' => 'ssh-keygen: out of entropy'), zfsmReplicaKeyMake(), 'a failed make says why');
same(array(), array_values(array_diff(scandir($work.'/flash2/ssh'), array('.', '..'))), 'and leaves nothing');
unlink($work.'/bin/ssh-keygen');
// A make that placed only the public half has no key, so it can be made again.
copy($work.'/flash/ssh/id_ed25519.pub', $work.'/flash2/ssh/id_ed25519.pub');
same(array(null, true), array(zfsmReplicaPublicKey(), strpos(zfsmReplicaKeyHtml(), 'onclick="zfsmSendKey()"') !== false), 'a public half alone is no key');
$remade = zfsmReplicaKeyMake();
same(array(true, true), array(is_file($work.'/flash2/ssh/id_ed25519'), ($remade['key'] ?? '') === trim(file_get_contents($work.'/flash2/ssh/id_ed25519.pub'))), 'and is made again, in full');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';

// Addresses and ports: an IP address only, so nothing that ssh could read as an option and no DNS name.
same(array(true, true), array_map('zfsmReplicaHostValid', array('10.0.20.11', 'fd7a:115c:a1e0::1')), 'IP addresses are taken, as the key line\'s from= must be one');
same(array(false, false, false, false, false, false), array_map('zfsmReplicaHostValid', array('nas', 'tower.tail1234.ts.net', '', '-oProxyCommand=x', '[::1]', 'root@10.0.20.11')), 'nothing else, DNS names included');
same(array(true, false, false, false), array_map('zfsmReplicaPortValid', array(22, 0, 65536, '22')), 'a port is a number from 1 to 65535');

// The host key a server offers, read with ssh-keyscan; its comment lines and other key types are skipped.
exec('ssh-keygen -q -t ed25519 -N "" -C host -f '.escapeshellarg($work.'/host'));
$host_key = implode(' ', array_slice(explode(' ', trim(file_get_contents($work.'/host.pub'))), 0, 2));
exec('ssh-keygen -l -E sha256 -f '.escapeshellarg($work.'/host.pub'), $host_listed);
$host_print = explode(' ', $host_listed[0])[1] ?? '';
putenv('ZFSM_TEST_SCAN=10.0.20.11 ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQ'."\n".'10.0.20.11 '.$host_key);
same(array('key' => $host_key, 'fingerprint' => $host_print), zfsmReplicaScan('10.0.20.11', 2222), 'the ed25519 host key, with the fingerprint ssh-keygen -l gives');
same(array('ssh-keyscan -T 10 -t ed25519 -p 2222 10.0.20.11'), $log(), 'read once, with a time limit');
putenv('ZFSM_TEST_SCAN=10.0.20.11 ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABAQ');
same(array('error' => 'No ed25519 host key came back from 10.0.20.11 port 22'), zfsmReplicaScan('10.0.20.11', 22), 'no ed25519 key, no answer');
$log();
putenv('ZFSM_TEST_SCAN=10.0.20.11 '.$host_key);
putenv('ZFSM_TEST_SCAN_EXIT=1');
same(array('error' => 'No host key came back from 10.0.20.11 port 22 (ssh-keyscan exit 1): check the address and port, and that SSH is on there (on Unraid: Settings, Management Access, Use SSH)'),
	zfsmReplicaScan('10.0.20.11', 22), 'a scan that failed offers no key, even one it printed, and says what to check');
putenv('ZFSM_TEST_SCAN_EXIT');
$log();
same(array('error' => 'Give the server\'s IP address and its SSH port'), zfsmReplicaScan('-oProxyCommand=x', 22), 'an address that isn\'t one is refused');
same(array(), $log(), 'without running ssh-keyscan');
putenv('ZFSM_TEST_SCAN');

// Adding pins the host key the page showed; the name stays until it is removed.
same('The host key is not the one shown; read it again', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 2222, $host_key, 'SHA256:other'), 'a key other than the one compared is refused');
same('Give the server\'s IP address, SSH port and the host key read from it', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 2222, 'ssh-ed25519 AAAA', $host_print), 'so is a key that isn\'t one');
same('Give the server\'s IP address, SSH port and the host key read from it', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 2222, $host_key."\n* ".$host_key, $host_print), 'and one carrying a second known_hosts line after it');
same('Name it with 1 to 64 letters, digits, _ . : or -, starting with a letter or digit', zfsmReplicaRemoteAdd('my nas', '10.0.20.11', 2222, $host_key, $host_print), 'and a name with a space');
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 2222, $host_key, $host_print), 'a server is added');
same('nas is already a server here; remove it first to change it', zfsmReplicaRemoteAdd('nas', '10.0.20.12', 22, $host_key, $host_print), 'its name isn\'t taken over');
same(array('nas' => array('name' => 'nas', 'host' => '10.0.20.11', 'port' => 2222, 'key' => $host_key)), zfsmReplicaRemotes(), 'it is kept with its pinned key');
$saved = json_decode(file_get_contents($work.'/flash/ssh/remotes.json'), true);
$saved[] = array('name' => 'broken', 'host' => '10.0.20.13', 'port' => '22', 'key' => $host_key);
$saved[] = array('name' => 'smuggled', 'host' => '10.0.20.14', 'port' => 22, 'key' => $host_key."\n@cert-authority * ".$host_key);
file_put_contents($work.'/flash/ssh/remotes.json', json_encode($saved));
same(array('nas'), array_keys(zfsmReplicaRemotes()), 'an entry the file holds in another shape is left out');
$kept = file_get_contents($work.'/flash/ssh/remotes.json');
file_put_contents($work.'/flash/ssh/remotes.json', '{"name": "nas", "host"');
$unreadable = $work.'/flash/ssh/remotes.json could not be read as a list of servers; fix or remove it first';
same($unreadable, zfsmReplicaRemoteAdd('other', '10.0.20.12', 22, $host_key, $host_print), 'a file that can\'t be read is never written over');
same('{"name": "nas", "host"', file_get_contents($work.'/flash/ssh/remotes.json'), 'it stays as it was');
same(array(null, $unreadable), array(zfsmReplicaRemotes(), zfsmReplicaRemote('nas')), 'a failed read is not an empty list, and Test says why');
foreach (array('{}', json_encode(json_decode($kept, true)[0])) as $not_a_list) {
	file_put_contents($work.'/flash/ssh/remotes.json', $not_a_list);
	same(array(null, $unreadable, $not_a_list), array(zfsmReplicaRemotes(), zfsmReplicaRemoteAdd('other', '10.0.20.12', 22, $host_key, $host_print), file_get_contents($work.'/flash/ssh/remotes.json')), 'a file that is not a list is not an empty list either, and is left as it was: '.substr($not_a_list, 0, 20));
}
file_put_contents($work.'/flash/ssh/remotes.json', '{"name": "nas", "host"');
same('<div class="zfsm-send-bad">'.zfsmHtml($unreadable).'</div>', zfsmReplicaServersHtml(), 'so does Settings, where "No servers" would hide the pinned ones');
file_put_contents($work.'/flash/ssh/remotes.json', $kept);
$nas = zfsmReplicaRemotes()['nas'];
same(array($nas, 'No server here is named other'), array(zfsmReplicaRemote('nas'), zfsmReplicaRemote('other')), 'one server by its name, or that none has it');

// The line the other server adds: from= the address this server sends from, the exact checker and this server's name.
$line = zfsmReplicaKeyLine($nas, zfsmReplicaSender());
same('restrict,from="10.0.20.5",command="/usr/local/emhttp/plugins/zfs.master/scripts/replica-serve.php tower" '.$public, $line, 'one line to add there');
same(array('ip route get 10.0.20.11'), $log(), 'from the kernel\'s route to it');
file_put_contents($work.'/authorized_keys', "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHwdIausNEPnAJgtomzVsSoe8NyNhe7L/745s7iIuKjF someone\n".$line."\n");
same(array(array('sender' => 'tower', 'comment' => 'zfs.master@tower', 'restrict' => true, 'from' => true)), zfsmReplicaKeys($work.'/authorized_keys'), 'the other server\'s Settings read it as held, for tower');
same(true, strpos(zfsmReplicaKeysHtml(zfsmReplicaKeys($work.'/authorized_keys')), 'tower (zfs.master@tower): limited to replication') !== false, 'and say so');
foreach (array('ZFS Master NG</span></td><td>nas</td><td>10.0.20.11<div class="zfsm-sched-note">port 2222</div></td>', '<tr class="zfsm-send-line" hidden>', 'aria-expanded="false"', '<span class="zfsm-send-print">'.$host_print.'</span>',
	'aria-label="Paste this line on nas under Users, root, SSH authorized keys" value="'.zfsmHtml($line).'"') as $part) same(1, substr_count(zfsmReplicaServersHtml(), $part), 'Settings lists the server, its line hidden: '.$part);
putenv('ZFSM_TEST_NO_ROUTE=1');
same(null, zfsmReplicaKeyLine($nas, zfsmReplicaSender()), 'no route to it, no line: a from= that can\'t match is never offered');
same(array(1, 1, 0), array(substr_count(zfsmReplicaServersHtml(), '<div class="zfsm-send-panel">The address this server sends from to it could not be read.'), substr_count(zfsmReplicaServersHtml(), 'aria-expanded="true"'),
	substr_count(zfsmReplicaServersHtml(), '<tr class="zfsm-send-line" hidden>')), 'Settings says why, in view');
putenv('ZFSM_TEST_NO_ROUTE');
same(null, zfsmReplicaKeyLine($nas, null), 'nor before this server has its key');
// No sender, no line: Settings asks for the key only when that is what is missing.
file_put_contents($work.'/ident.cfg', "NAME=\"bad name\"\n");
same(true, strpos(zfsmReplicaServersHtml(), 'This server\'s name must be 1 to 64 letters, digits, _ . : or -, starting with a letter or digit; rename it under Settings, Identification to see the line to add there.') !== false, 'a key under a server name no sender can have asks for the name');
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
rename($work.'/flash/ssh/id_ed25519', $work.'/flash/ssh/id_ed25519.away');
same(true, strpos(zfsmReplicaServersHtml(), 'Make this server\'s key to see the line to add there.') !== false, 'no key asks for the key');
rename($work.'/flash/ssh/id_ed25519.away', $work.'/flash/ssh/id_ed25519');
$log();

// ssh's options, checked by the real ssh -G: only the pinned host key, this key alone, no config file, nothing forwarded.
$files = zfsmReplicaSshFiles($nas);
$args = zfsmReplicaSshArgs($nas, $files, 'zfsm-replica 1 hello');
same(array('--', '10.0.20.11', 'zfsm-replica 1 hello'), array_slice($args, -3), 'the address can\'t be read as an option, and the request comes last');
exec('ssh -G '.implode(' ', array_map('escapeshellarg', array_slice($args, 0, -2))).' 10.0.20.11 2>&1', $resolved, $resolved_code);
$want = array('user root', 'hostname 10.0.20.11', 'port 2222', 'batchmode yes', 'stricthostkeychecking true', 'identitiesonly yes', 'identityagent none',
	'userknownhostsfile '.$files['known_hosts'], 'globalknownhostsfile /dev/null', 'hostkeyalgorithms ssh-ed25519', 'forwardagent no', 'forwardx11 no',
	'clearallforwardings yes', 'permitlocalcommand no', 'loglevel ERROR', 'connecttimeout 10', 'serveraliveinterval 15', 'serveralivecountmax 2', 'identityfile '.$files['key']);
same(array(0, array()), array($resolved_code, array_values(array_diff($want, $resolved))), 'ssh takes every option and holds them: '.implode(' | ', $resolved));
same(array('identityfile '.$files['key']), array_values(preg_grep('/^identityfile /', $resolved)), 'and offers this key alone, none of root\'s own');
same(array("[10.0.20.11]:2222 ".$host_key), file($files['known_hosts'], FILE_IGNORE_NEW_LINES), 'known_hosts holds only the pinned key, at its port');
same('600', substr(sprintf('%o', fileperms($files['key'])), -3), 'the RAM copy of the key is 0600');
zfsmReplicaSshCleanup($files);
same(false, is_dir($files['dir']), 'and goes when the call ends');

// ssh looks an address up in its short form: the real ssh -G gives the name and port, the real ssh-keygen -F looks them up as ssh does.
$pinned = function($remote) {
	$files = zfsmReplicaSshFiles($remote);
	exec('ssh -G '.implode(' ', array_map('escapeshellarg', array_slice(zfsmReplicaSshArgs($remote, $files, 'zfsm-replica 1 hello'), 0, -1))).' 2>&1', $resolved);
	$host = substr((string)current(preg_grep('/^hostname /', $resolved)), 9);
	$port = substr((string)current(preg_grep('/^port /', $resolved)), 5);
	exec('ssh-keygen -F '.escapeshellarg($port === '22' ? $host : '['.$host.']:'.$port).' -f '.escapeshellarg($files['known_hosts']).' 2>&1', $found, $code);
	zfsmReplicaSshCleanup($files);
	return array($host, $code);
};
$before = file_get_contents($work.'/flash/ssh/remotes.json');
same('', zfsmReplicaRemoteAdd('v6', 'FD12:3456:789A:0000:0000:0000:0000:0011', 2222, $host_key, $host_print), 'a server given by a long-form address is added');
$saved = json_decode(file_get_contents($work.'/flash/ssh/remotes.json'), true);
same('fd12:3456:789a::11', array_column($saved, 'host', 'name')['v6'] ?? null, 'and saved under the short form');
$saved[] = array('name' => 'old6', 'host' => 'fd12:3456:789a:0:0:0:0:12', 'port' => 22, 'key' => $host_key);
file_put_contents($work.'/flash/ssh/remotes.json', json_encode($saved));
$remotes = zfsmReplicaRemotes();
same(array('fd12:3456:789a::11', 'fd12:3456:789a::12'), array($remotes['v6']['host'] ?? null, $remotes['old6']['host'] ?? null), 'one saved in the long form is read back in the short form');
same(array(array('fd12:3456:789a::11', 0), array('fd12:3456:789a::12', 0)), array($pinned($remotes['v6']), $pinned($remotes['old6'])), 'the address ssh looks up finds the pinned key, at a port and at 22');
file_put_contents($work.'/flash/ssh/remotes.json', $before);
$log();

// hello through ssh into the checker: the area there, or why not, in its own words.
mkdir($work.'/pool');
file_put_contents($work.'/pool/datasets', "backup\tfilesystem\nbackup/replicas\tfilesystem\n");
putenv('ZFSM_TEST_REPL_DIR='.$work.'/pool');
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
putenv('ZFSM_TEST_SENDER=tower');
same(array('area' => 'backup/replicas/tower'), zfsmReplicaHello($nas), 'hello answers with this server\'s area there');
$seen = $log();
file_put_contents($work.'/pool/datasets', "backup/My Replicas\tfilesystem\n", FILE_APPEND);
putenv('ZFSM_TEST_ACCEPT=backup/My Replicas');
same(array('area' => 'backup/My Replicas/tower'), zfsmReplicaHello($nas), 'an area whose name holds a space');
// This server renamed since the key line there was made: that line still names the old one, so it is not ready.
file_put_contents($work.'/ident.cfg', "NAME=\"newtower\"\n");
same(array('error' => 'The key line on nas is for tower, but this server is newtower: nas needs this server\'s own line in its place. Copies already in tower\'s area stay there, and this server\'s area starts with full copies'),
	zfsmReplicaHello($nas), 'an area for another name than this server\'s is no hello, and the message says what the new line means for the copies');
// With no valid name of its own there is no line to give: the other server is not asked at all.
file_put_contents($work.'/ident.cfg', "NAME=\"bad name\"\n");
$log();
same(array(array('error' => 'This server\'s name must be '.ZFSM_REPLICA_NAME_RULE.'; rename it under Settings, Identification, then give nas its new line'), array()), array(zfsmReplicaHello($nas), $log()),
	'with no valid name of its own it says how to give it one, and nothing reaches the other server');
file_put_contents($work.'/ident.cfg', "NAME=\"tower\"\n");
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
$log();
same(array('key-mode 600', 'key-same', 'known [10.0.20.11]:2222 '.$host_key, 'login'), array_slice($seen, 1, 4), 'ssh got a 0600 copy of the key and only the pinned host key');
same(1, preg_match('~^ssh -F none -o ControlPath=\S+/replica-send/ssh-[0-9a-f]{12}/cm -O exit -- 10\.0\.20\.11$~D', $seen[5] ?? ''), 'and the connection it logged in with is ended: '.($seen[5] ?? ''));
same(array('connection ends'), array_slice($seen, 6), 'once');
same(array(), glob(zfsmJobDir('replica-send').'/ssh-*'), 'and the copies are gone after');
putenv('ZFSM_TEST_ACCEPT=');
same(array('error' => 'This server does not accept replicas from this key'), zfsmReplicaHello($nas), 'a server that accepts nothing says so');
// ssh's own failures as OpenSSH 9.7 prints them: what to do, then ssh's last line.
$ssh_fails = array(
	'root@10.0.20.11: Permission denied (publickey,password,keyboard-interactive).' =>
		'nas does not accept this server\'s key: copy its Key Line, in Settings here, into its root user\'s SSH authorized keys, and Apply there. If the line is there already, nas sees this server at another address than the line\'s from=. ssh said: root@10.0.20.11: Permission denied (publickey,password,keyboard-interactive).',
	"@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@\n@    WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED!     @\n@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@@\n"
		."IT IS POSSIBLE THAT SOMEONE IS DOING SOMETHING NASTY!\nSomeone could be eavesdropping on you right now (man-in-the-middle attack)!\nIt is also possible that a host key has just been changed.\n"
		."The fingerprint for the ED25519 key sent by the remote host is\nSHA256:OskrQvlTBbkDIDNmxf93Igs9kBX0KPvKLr21B1r6dWY.\nPlease contact your system administrator.\n"
		."Add correct host key in /var/run/zfs.master.replica-send/ssh-x/known_hosts to get rid of this message.\nOffending ED25519 key in /var/run/zfs.master.replica-send/ssh-x/known_hosts:1\n"
		."Host key for [10.0.20.11]:2222 has changed and you have requested strict checking.\nHost key verification failed." =>
		'nas\'s host key is not the one read when it was added. If nas was reinstalled or its SSH keys renewed, remove it here and add it again; otherwise something else answers at 10.0.20.11, so don\'t trust it. ssh said: Host key verification failed.',
	'ssh: connect to host 10.0.20.11 port 2222: Connection refused' =>
		'Nothing answers SSH at 10.0.20.11 port 2222: turn SSH on there (Settings, Management Access, Use SSH), or check the port. ssh said: ssh: connect to host 10.0.20.11 port 2222: Connection refused',
	'ssh: connect to host 10.0.20.11 port 2222: Connection timed out' =>
		'10.0.20.11 port 2222 can\'t be reached: check the address, and that the server is on. ssh said: ssh: connect to host 10.0.20.11 port 2222: Connection timed out',
	'ssh: connect to host 10.0.20.11 port 2222: No route to host' =>
		'10.0.20.11 port 2222 can\'t be reached: check the address, and that the server is on. ssh said: ssh: connect to host 10.0.20.11 port 2222: No route to host',
	// One with no advice comes through in ssh's own words.
	'Connection closed by 10.0.20.11 port 2222' => 'Connection closed by 10.0.20.11 port 2222',
);
foreach ($ssh_fails as $said => $shown) {
	putenv('ZFSM_TEST_SSH_FAIL='.$said);
	same(array('error' => $shown), zfsmReplicaHello($nas), 'ssh\'s own failure, with what to do: '.strtok($said, "\n"));
	// Each one as a while after the last: until then Test says when it is tried again (replicate_test.php).
	touch(zfsmReplicaDownFile('nas'), time() - ZFSM_REPLICA_RETRY);
}
putenv('ZFSM_TEST_SSH_FAIL');
// A server that answers with far more than a hello: the answer is cut where it is read, not held whole.
putenv('ZFSM_TEST_SSH_FLOOD=30000000');
$held = memory_get_peak_usage();
$flooded = zfsmReplicaHello($nas);
putenv('ZFSM_TEST_SSH_FLOOD');
same(array(true, true), array(isset($flooded['error']), memory_get_peak_usage() - $held < 5000000), 'an answer of 30 MB is no hello, and is not read into memory: '.(memory_get_peak_usage() - $held).' bytes more');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash3/ssh';
same(array('error' => 'This server has no key yet, or its RAM copy could not be made'), zfsmReplicaHello($nas), 'no key, no ssh');
$GLOBALS['zfsm_ssh_dir'] = $work.'/flash/ssh';
$log();

// A settings lock that can't be opened says so, rather than that another save is running.
file_put_contents($work.'/not-a-folder', '');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/not-a-folder');
same('Could not open the settings lock in '.$work.'/not-a-folder/replica-send', zfsmReplicaRemoteRemove('nas'), 'an unusable lock folder is named');
putenv('ZFSM_TEST_JOB_DIR='.$work.'/state');

// Removing forgets the server and its pinned key, with any second record the file holds under its name.
$names = function() use ($work) { return array_column(json_decode(file_get_contents($work.'/flash/ssh/remotes.json'), true), 'name'); };
$saved = json_decode(file_get_contents($work.'/flash/ssh/remotes.json'), true);
$saved[] = array('name' => 'nas', 'host' => '10.0.20.99', 'port' => 22, 'key' => $host_key);
file_put_contents($work.'/flash/ssh/remotes.json', json_encode($saved));
same('', zfsmReplicaRemoteAdd('spare', '10.0.20.12', 22, $host_key, $host_print), 'another server is added');
same(array(array('nas', 'spare', 'broken', 'smuggled', 'nas'), '10.0.20.11'), array($names(), zfsmReplicaRemote('nas')['host']), 'a second record under a listed name is written back, and the first stays the one in use');
same('No server here is named other', zfsmReplicaRemoteRemove('other'), 'only a listed server can be removed');
$no_name = 'A server\'s name is '.ZFSM_REPLICA_NAME_RULE;
same(array($no_name, $no_name, $no_name), array(zfsmReplicaRemote("nas\n<b>"), zfsmReplicaRemoteRemove('../nas'), zfsmReplicaRemote(array('nas'))), 'a name no server can have is neither looked up nor said back');
same('', zfsmReplicaRemoteRemove('nas'), 'a server is removed');
same(array('spare'), array_keys(zfsmReplicaRemotes()), 'and is gone: its second record does not bring it back');
same(array('spare', 'broken', 'smuggled'), $names(), 'the entries in other shapes are written back as they were');
same('', zfsmReplicaRemoteRemove('spare'), 'the last server is removed');
same('No servers or hosts yet', zfsmReplicaServersHtml(), 'Settings says when there are none');

// Hosts: their own list, hosts.json, whose records add the user ssh logs in as. A name is a server's or a host's, never both.
same('', zfsmReplicaRemoteAdd('nas', '10.0.20.11', 2222, $host_key, $host_print), 'a server is added again');
same(array(true, true, true), array_map('zfsmReplicaHostUserValid', array('root', 'truenas_admin', 'backup-1.x')), 'a user name as POSIX allows one');
same(array(false, false, false, false, false, false), array_map('zfsmReplicaHostUserValid', array('', '-oProxyCommand=x', 'my user', 'a$b', str_repeat('u', 33), array('root'))), 'and nothing else');
same('Give the host\'s IP address, SSH port, the user to log in as, and the host key read from it', zfsmReplicaHostAdd('box', '10.0.20.21', 22, '-oProxyCommand=x', $host_key, $host_print), 'a user ssh would read as an option is refused');
same('nas is already a server here; remove it first to change it', zfsmReplicaHostAdd('nas', '10.0.20.21', 22, 'backup', $host_key, $host_print), 'a host can\'t take a server\'s name');
same('', zfsmReplicaHostAdd('box', '10.0.20.21', 22, 'backup', $host_key, $host_print), 'a host is added');
same('box is already a host here; remove it first to change it', zfsmReplicaRemoteAdd('box', '10.0.20.12', 22, $host_key, $host_print), 'nor a server a host\'s');
same(array('box' => array('name' => 'box', 'host' => '10.0.20.21', 'port' => 22, 'user' => 'backup', 'key' => $host_key)), zfsmReplicaRemotes('hosts'), 'it is kept with its user and pinned key');
same(array('nas'), array_keys(zfsmReplicaRemotes()), 'apart from the servers');
$hosts_file = $work.'/flash/ssh/hosts.json';
$hosts_kept = file_get_contents($hosts_file);
$records = json_decode($hosts_kept, true);
$records[] = array('name' => 'nouser', 'host' => '10.0.20.22', 'port' => 22, 'key' => $host_key);
file_put_contents($hosts_file, json_encode($records));
same(array('box'), array_keys(zfsmReplicaRemotes('hosts')), 'a record with no user is no host');
file_put_contents($hosts_file, '[');
$hosts_unreadable = $work.'/flash/ssh/hosts.json could not be read as a list of hosts; fix or remove it first';
same(array($hosts_unreadable, $hosts_unreadable, '['), array(zfsmReplicaRemoteAdd('spare', '10.0.20.12', 22, $host_key, $host_print), zfsmReplicaRemote('box', 'hosts'), file_get_contents($hosts_file)),
	'while the hosts can\'t be read no server is added, as its name may be one, and the file stays as it was');
file_put_contents($hosts_file, $hosts_kept);
$box = zfsmReplicaRemotes('hosts')['box'];
same(array($box, 'No host here is named nas'), array(zfsmReplicaRemote('box', 'hosts'), zfsmReplicaRemote('nas', 'hosts')), 'one host by its name, or that none has it');

// The line a host's user adds: restrict and from=, and no command=, as nothing there could run one.
same('restrict,from="10.0.20.5" '.$public, zfsmReplicaKeyLine($box, zfsmReplicaSender()), 'a host\'s line limits where it comes from');
$hosts_html = zfsmReplicaServersHtml();
foreach (array('Host (SSH)</span></td><td>box</td><td>backup@<wbr>10.0.20.21<div class="zfsm-sched-note">port 22</div></td>', 'aria-label="Test" data-name="box" data-list="hosts" onclick="zfsmSendTest(this)"',
	'aria-label="Add this line to the SSH authorized keys of backup on box" value="'.zfsmHtml('restrict,from="10.0.20.5" '.$public).'"') as $part) {
	same(true, strpos($hosts_html, $part) !== false, 'Settings lists the host: '.$part);
}
$log();
// ssh logs in as the host's user (the real ssh -G).
$files = zfsmReplicaSshFiles($box);
exec('ssh -G '.implode(' ', array_map('escapeshellarg', array_slice(zfsmReplicaSshArgs($box, $files, 'true'), 0, -2))).' 10.0.20.21 2>&1', $box_resolved);
zfsmReplicaSshCleanup($files);
same(array('user backup'), array_values(preg_grep('/^user /', $box_resolved)), 'ssh logs in as the host\'s user');

// Test: the probe runs in a real sh on the host's own id, uname, sudo, zfs and rsync, and says what copies it takes and as whom.
mkdir($work.'/hostbin');
$host_tool = function($name, $body) use ($work) {
	file_put_contents($work.'/hostbin/'.$name, "#!/bin/sh\n".$body);
	chmod($work.'/hostbin/'.$name, 0755);
};
$host_tool('id', "echo \"\${ZFSM_TEST_HOST_UID:-1000}\"\n");
$host_tool('uname', "echo \"\${ZFSM_TEST_HOST_SYSTEM:-Linux}\"\n");
// ZFSM_TEST_HOST_SUDO: 1 runs all, 'zfs' only zfs; 'locked' wants a password after a warning; 'warns' and 'badfile' run all after words of its own:
// as on a host whose name /etc/hosts lacks, and as sudo 1.9.13 says a bad file in /etc/sudoers.d.
$host_tool('sudo', "[ \"\$1\" = -n ] || exit 2\nshift\n[ -n \"\${ZFSM_TEST_HOST_SUDO:-}\" ] || { echo 'sudo: a password is required' >&2; exit 1; }\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = zfs ] && [ \"\$1\" != zfs ] && { echo 'sudo: a password is required' >&2; exit 1; }\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = locked ] && { printf '%s\\n' 'sudo: unable to resolve host box: Name or service not known' 'sudo: a password is required' >&2; exit 1; }\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = warns ] && echo 'sudo: unable to resolve host box: Name or service not known' >&2\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = badfile ] && printf '%s\\n' '/etc/sudoers.d/zbad:1:9: syntax error' 'this is not a rule' '        ^~~' >&2\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = refuse ] && { echo \"Sorry, user backup is not allowed to execute '/usr/bin/\$*' as root on box.\" >&2; exit 1; }\n"
	."[ \"\$ZFSM_TEST_HOST_SUDO\" = quiet ] && exit 1\nexec \"\$@\"\n");
// ZFSM_TEST_HOST_KMOD: 'none', no kernel module loaded, as Debian 12's zfs says it; 'mute', a failure with no word.
$host_tool('zfs', "[ \"\$*\" = version ] || exit 2\n[ \"\${ZFSM_TEST_HOST_KMOD:-}\" = mute ] && exit 1\n"
	."[ \"\${ZFSM_TEST_HOST_KMOD:-}\" = none ] && { echo 'The ZFS modules are not loaded.' >&2; echo \"Try running '/sbin/modprobe zfs' as root to load them.\" >&2; exit 1; }\n"
	."[ -n \"\${ZFSM_TEST_HOST_ZFS:-}\" ] || { echo 'sh: 1: zfs: not found' >&2; exit 127; }\nprintf '%s\\n' \"\$ZFSM_TEST_HOST_ZFS\"\n");
// Its first lines as rsync 3.2.7 says them, then more than an answer may hold.
$host_tool('rsync', "[ \"\$*\" = --version ] || exit 2\n[ -n \"\${ZFSM_TEST_HOST_RSYNC:-}\" ] || { echo 'sh: 1: rsync: not found' >&2; exit 127; }\nprintf '%s\\n' \"\$ZFSM_TEST_HOST_RSYNC\"\n"
	."echo 'Copyright (C) 1996-2022 by Andrew Tridgell, Wayne Davison, and others.'\necho 'Web site: https://rsync.samba.org/'\nseq -f 'Capability %g of a long list' 400\n");
putenv('ZFSM_TEST_HOST_BIN='.$work.'/hostbin');
$has = function() {
	putenv("ZFSM_TEST_HOST_ZFS=zfs-2.2.6-1\nzfs-kmod-2.2.6-1");
	putenv('ZFSM_TEST_HOST_RSYNC=rsync  version 3.2.7  protocol version 31');
};
$has();
$both = 'Ready: copies to datasets (OpenZFS 2.2.6) and to folders (rsync 3.2.7), as backup';
$allow = function($sudo, $version = '2.2.6') {
	return 'copies to datasets (OpenZFS '.$version.'), as backup without sudo (sudo -n zfs version said: '.$sudo.'): give backup zfs allow create,mount,receive,readonly,canmount,volmode,userprop,destroy,rename,rollback on each dataset copies go into there';
};
$plain = function($sudo) { return 'copies to folders (rsync 3.2.7), as backup without sudo (sudo -n sh said: '.$sudo.'): the files there will belong to backup'; };
$password = 'sudo: a password is required';
$no_zfs = 'box has no zfs that backup can run (sh: 1: zfs: not found); copies to datasets need OpenZFS 2.0 or later';
$no_rsync = 'box has no rsync that backup can run (sh: 1: rsync: not found); copies to folders need rsync 3.1 or later';
$probes = array(
	'root' => array(array('ZFSM_TEST_HOST_UID=0'), array('said' => $both)),
	'sudo' => array(array('ZFSM_TEST_HOST_SUDO=1'), array('said' => $both.' through sudo')),
	'sudo that warns of itself' => array(array('ZFSM_TEST_HOST_SUDO=warns'), array('said' => $both.' through sudo')),
	'no sudo without a password' => array(array(), array('said' => 'Ready: '.$allow($password).'. Also '.$plain($password))),
	'sudo for zfs alone' => array(array('ZFSM_TEST_HOST_SUDO=zfs'), array('said' => 'Ready: copies to datasets (OpenZFS 2.2.6), as backup through sudo. Also '.$plain($password))),
	'sudo that refuses both' => array(array('ZFSM_TEST_HOST_SUDO=refuse'), array('said' => 'Ready: '.$allow('Sorry, user backup is not allowed to execute \'/usr/bin/zfs version\' as root on box.')
		.'. Also '.$plain('Sorry, user backup is not allowed to execute \'/usr/bin/sh -c rsync --version\' as root on box.'))),
	'sudo that fails saying nothing' => array(array('ZFSM_TEST_HOST_SUDO=quiet'), array('said' => 'Ready: '.$allow('nothing').'. Also '.$plain('nothing'))),
	'a kernel module older than zfs' => array(array("ZFSM_TEST_HOST_ZFS=zfs-2.3.1-1\nzfs-kmod-2.1.14-1"), array('said' => 'Ready: '.$allow($password, '2.1.14').'. Also '.$plain($password))),
	'no zfs, as on a Synology' => array(array('ZFSM_TEST_HOST_ZFS', 'ZFSM_TEST_HOST_UID=0'), array('said' => 'Ready: copies to folders (rsync 3.2.7), as backup. But '.$no_zfs)),
	'no rsync' => array(array('ZFSM_TEST_HOST_RSYNC', 'ZFSM_TEST_HOST_UID=0'), array('said' => 'Ready: copies to datasets (OpenZFS 2.2.6), as backup. But '.$no_rsync)),
	'neither' => array(array('ZFSM_TEST_HOST_ZFS', 'ZFSM_TEST_HOST_RSYNC'), array('error' => $no_zfs.'. And '.$no_rsync)),
	'OpenZFS before 2.0 and rsync before 3.1' => array(array("ZFSM_TEST_HOST_ZFS=zfs-0.8.6-1\nzfs-kmod-0.8.6-1", 'ZFSM_TEST_HOST_RSYNC=rsync  version 3.0.9  protocol version 30'),
		array('error' => 'box has OpenZFS 0.8.6; copies to datasets need 2.0 or later. And box has rsync 3.0.9; copies to folders need 3.1 or later')),
	'the oldest that will do' => array(array('ZFSM_TEST_HOST_UID=0', "ZFSM_TEST_HOST_ZFS=zfs-2.0.0-1\nzfs-kmod-2.0.0-1", 'ZFSM_TEST_HOST_RSYNC=rsync  version 3.1.0  protocol version 31'),
		array('said' => 'Ready: copies to datasets (OpenZFS 2.0.0) and to folders (rsync 3.1.0), as backup')),
	'an rsync 3.2.4 built from git, which says a v' => array(array('ZFSM_TEST_HOST_UID=0', 'ZFSM_TEST_HOST_RSYNC=rsync  version v3.2.4-12-g5f33238f  protocol version 31'),
		array('said' => 'Ready: copies to datasets (OpenZFS 2.2.6) and to folders (rsync 3.2.4), as backup')),
	'sudo that says a bad file of its settings in three lines, on each run' => array(array('ZFSM_TEST_HOST_SUDO=badfile', "ZFSM_TEST_HOST_ZFS=zfs-2.3.1-1\nzfs-kmod-2.1.14-1"),
		array('said' => 'Ready: copies to datasets (OpenZFS 2.1.14) and to folders (rsync 3.2.7), as backup through sudo')),
	'sudo that warns of itself, then wants a password' => array(array('ZFSM_TEST_HOST_SUDO=locked'), array('said' => 'Ready: '.$allow($password).'. Also '.$plain($password))),
	'zfs without its kernel module loaded' => array(array('ZFSM_TEST_HOST_UID=0', 'ZFSM_TEST_HOST_KMOD=none'),
		array('said' => 'Ready: copies to folders (rsync 3.2.7), as backup. But zfs version failed as backup on box (Try running \'/sbin/modprobe zfs\' as root to load them.); copies to datasets need OpenZFS 2.0 or later')),
	'zfs that fails and says nothing' => array(array('ZFSM_TEST_HOST_UID=0', 'ZFSM_TEST_HOST_KMOD=mute'),
		array('said' => 'Ready: copies to folders (rsync 3.2.7), as backup. But zfs version failed as backup on box (it said nothing); copies to datasets need OpenZFS 2.0 or later')),
	'no version said' => array(array('ZFSM_TEST_HOST_SUDO=1', 'ZFSM_TEST_HOST_ZFS=OpenZFS', 'ZFSM_TEST_HOST_RSYNC=rsync'), array('error' => 'zfs version as backup on box through sudo did not say which OpenZFS it is: OpenZFS'
		.'. And rsync --version as backup on box through sudo did not say which rsync it is: rsync')),
	'FreeBSD, whose zfs will do' => array(array('ZFSM_TEST_HOST_UID=0', 'ZFSM_TEST_HOST_SYSTEM=FreeBSD'), array('said' => 'Ready: copies to datasets (OpenZFS 2.2.6), as backup. But box runs FreeBSD; copies to folders need Linux')),
	'a login shell that is no sh' => array(array('ZFSM_TEST_HOST_SAYS=Illegal variable name.'), array('error' => 'The login shell of backup on box did not run the check as sh would: it must be sh, bash or zsh. It said: Illegal variable name.')),
	'a login shell whose startup files print more than an answer holds' => array(array('ZFSM_TEST_HOST_RC='.implode("\n", array_fill(0, 60, str_repeat('#', 79)))),
		array('error' => 'The answer from box is longer than any it gives: stop its user\'s startup files (such as ~/.bashrc) printing when ssh runs a command')),
	'a login shell that prints a line first' => array(array('ZFSM_TEST_HOST_RC=Welcome to box', 'ZFSM_TEST_HOST_SUDO=1'),
		array('error' => 'The login shell of backup on box printed a line before the check ran, so copies can\'t read its answers: stop its startup files (such as ~/.bashrc) printing when ssh runs a command. It printed: Welcome to box')),
);
foreach ($probes as $case => list($env, $answer)) {
	array_map('putenv', $env);
	same($answer, zfsmReplicaTestSaid($box), 'Test on a host: '.$case);
	foreach ($env as $set) putenv(strtok($set, '='));
	$has();
	same(array(), glob(zfsmJobDir('replica-send').'/ssh-*'), 'its connection and key copy go after: '.$case);
}
// As bash -r, a restricted login, stops: the first line, then no more of the check.
$host_tool('sh', "echo 'zfsm-host 1'\necho 'bash: PATH: readonly variable' >&2\nexit 1\n");
same(array('error' => 'The login shell of backup on box did not run the check as sh would: it must be sh, bash or zsh. It said: bash: PATH: readonly variable'), zfsmReplicaTestSaid($box), 'Test on a host: a login shell that stops after the first line');
unlink($work.'/hostbin/sh');
$seen = $log();
same(1, preg_match('/ -l backup -- 10\.0\.20\.21 echo zfsm-host 1; PATH=/', $seen[0]), 'the probe goes to the host as its user: '.$seen[0]);
putenv('ZFSM_TEST_HOST_DROP=1');
same(array(array('error' => 'The connection to box dropped'), true), array(zfsmReplicaTestSaid($box), is_file(zfsmReplicaDownFile('box'))),
	'a connection that drops after the check\'s first line says so, and box waits before the next try');
putenv('ZFSM_TEST_HOST_DROP');
@unlink(zfsmReplicaDownFile('box'));
rename($work.'/hostbin/sudo', $work.'/sudo-off');
// A fake answers as sh does with none there: without one, this machine's own sudo would run its zfs.
$host_tool('sudo', "echo 'sh: 1: sudo: not found' >&2\nexit 127\n");
same(array('said' => 'Ready: '.$allow('sh: 1: sudo: not found').'. Also '.$plain('sh: 1: sudo: not found')), zfsmReplicaTestSaid($box), 'Test on a host: no sudo there, in the shell\'s own words');
rename($work.'/sudo-off', $work.'/hostbin/sudo');
putenv('ZFSM_TEST_SSH_FAIL=backup@10.0.20.21: Permission denied (publickey).');
same(array('error' => 'box does not accept this server\'s key: add its Key Line, in Settings here, to the SSH authorized keys of backup there. If the line is there already, box sees this server at another address than the line\'s from=. ssh said: backup@10.0.20.21: Permission denied (publickey).', 'refused' => true),
	zfsmReplicaTestSaid($box), 'a host that refuses the key says where its line goes');
touch(zfsmReplicaDownFile('box'), time() - ZFSM_REPLICA_RETRY);
putenv('ZFSM_TEST_SSH_FAIL=ssh: connect to host 10.0.20.21 port 22: Connection refused');
same(array('error' => 'Nothing answers SSH at 10.0.20.21 port 22: turn SSH on there, or check the port. ssh said: ssh: connect to host 10.0.20.21 port 22: Connection refused'),
	zfsmReplicaTestSaid($box), 'and one with no SSH names no Unraid setting');
putenv('ZFSM_TEST_SSH_FAIL');
putenv('ZFSM_TEST_HOST_BIN');
@unlink(zfsmReplicaDownFile('box'));
// A server's Test says where its copies go.
putenv('ZFSM_TEST_ACCEPT=backup/replicas');
same(array('said' => 'Ready: copies go into backup/replicas/tower'), zfsmReplicaTestSaid($nas), 'a server\'s Test says its area');
putenv('ZFSM_TEST_ACCEPT=');
$log();

same(array('No host here is named nas', ''), array(zfsmReplicaRemoteRemove('nas', 'hosts'), zfsmReplicaRemoteRemove('box', 'hosts')), 'a host is removed from its own list only');
same(array(1, 1, array('nas')), array(substr_count(zfsmReplicaServersHtml(), '<tbody>'), substr_count(zfsmReplicaServersHtml(), '<td>nas</td>'), array_keys(zfsmReplicaRemotes())), 'and the servers stay');

echo "replica remote tests passed\n";
