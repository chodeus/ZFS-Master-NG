<?php
// The diagnostics files: one collector each (scripts/diagnostics.php runs them), so a hung pool or a broken collector never loses
// the rest. A time limit covers the commands a collector runs; a file read that stalls, as on a failing flash drive, has none.
require_once __DIR__.'/ZFSMDiagPlugin.php';
require_once __DIR__.'/ZFSMDiagZfs.php';
require_once __DIR__.'/ZFSMDiagNames.php';
require_once __DIR__.'/ZFSMDiagWords.php';
require_once __DIR__.'/ZFSMDiagBundle.php';
require_once __DIR__.'/ZFSMDiagJob.php';

// [file, time limit in seconds, collector, the paths it covers]. A path under /boot, /var, /etc or /tmp named anywhere in the plugin
// must be here or in zfsmDiagNotCollected (tests/diagnostics_test.php), so a feature that keeps new state adds its line.
function zfsmDiagCollectors() {
	return array(
		array('plugin/settings-saved.cfg.txt', 10, 'zfsmDiagSettingsSaved', array('/boot/config/plugins/', '/boot/config/plugins/zfs.master/zfs.master.cfg')),
		array('plugin/settings-effective.txt', 90, 'zfsmDiagSettingsEffective', array()),
		array('plugin/install.txt', 30, 'zfsmDiagInstall', array('/var/log/plugins/zfs.master.plg', '/boot/config/plugins/zfs.master.plg', '/var/log/packages/zfs.master-*', '/boot/config/plugins/zfs.master', '/tmp/zfsm_reload')),
		array('plugin/schedule.txt', 10, 'zfsmDiagSchedule', array('/boot/config/plugins/zfs.master/alerts.cron', '/etc/cron.d/root')),
		array('plugin/alerts-state.json.txt', 10, 'zfsmDiagAlertsState', array('/var/run/zfs.master.alerts.json')),
		array('plugin/jobs.txt', 20, 'zfsmDiagJobs', array('/var/run/zfs.master.lock', '/var/run/zfs.master.')),
		array('plugin/replication-receive.txt', 30, 'zfsmDiagReplicaReceive', array('/boot/config/ssh/root/authorized_keys', '/etc/ssh/ssh_host_ed25519_key.pub')),
		array('plugin/replication-send.txt', 10, 'zfsmDiagReplicaSend', array('/boot/config/plugins/zfs.master/ssh', '/boot/config/ident.cfg')),
		array('plugin/replication-schedules.txt', 10, 'zfsmDiagReplicaSchedules', array('/boot/config/plugins/zfs.master/schedules.json', '/boot/config/plugins/zfs.master/schedules.cron')),
		array('plugin/inventory.json.txt', 60, 'zfsmDiagInventory', array()),
		array('plugin/log.txt', 30, 'zfsmDiagLog', array('/var/log/zfs.master.log', '/var/log/syslog', '/var/log/zfs.master.debug.log')),
		array('plugin/php-errors.txt', 30, 'zfsmDiagPhpErrors', array('/var/log/phplog', '/var/log/nginx/error.log')),
		array('plugin/browser.json.txt', 5, 'zfsmDiagBrowser', array()),
		array('unraid/context.txt', 20, 'zfsmDiagUnraid', array('/etc/unraid-version', '/var/local/emhttp', '/var/local/emhttp/var.ini', '/var/local/emhttp/disks.ini', '/tmp/publishPaused', '/var/log/plugins/*.plg')),
		array('zfs/versions.txt', 20, 'zfsmDiagZfsVersions', array()),
		array('zfs/zpool-list.txt', 30, 'zfsmDiagZpoolList', array()),
		array('zfs/zpool-status.txt', 60, 'zfsmDiagZpoolStatus', array()),
		array('zfs/zpool-get-all.txt', 60, 'zfsmDiagZpoolGetAll', array()),
		array('zfs/datasets.txt', 90, 'zfsmDiagDatasets', array()),
		array('zfs/bookmarks.txt', 90, 'zfsmDiagBookmarks', array()),
		array('zfs/user-properties.txt', 90, 'zfsmDiagUserProperties', array()),
		array('zfs/mounts.txt', 10, 'zfsmDiagMounts', array('/boot')),
		array('zfs/processes.txt', 20, 'zfsmDiagZfsProcesses', array()),
		// The slowest read, so last of the pool reads: a pool it times out on costs no other file.
		array('zfs/snapshots-summary.txt', 150, 'zfsmDiagSnapshots', array()),
		array('unraid/diagnostics.txt', 310, 'zfsmDiagUnraidZip', array('/boot/logs')),
		array('zfs/timings.txt', 5, 'zfsmDiagTimings', array()),
	);
}

// State the files leave out, and why; README.txt prints it.
function zfsmDiagNotCollected() {
	return array(
		'/tmp/zfs.master-diag.' => 'the work folder of a diagnostics run itself',
		'/var/run/zfs.master.install.lock' => 'an update\'s lock (include/ZFSMInstallLock.php), held only while upgradepkg runs: a run waits for it before it starts, or says in the plugin\'s log that it could not',
		'/etc/zfs/compatibility.d' => 'OpenZFS\'s own feature lists, the same on every server with that OpenZFS (zfs/versions.txt)',
		'/boot/config/plugins/user.scripts' => 'User Scripts\' scripts and schedules, which Take Over reads for one that runs Sanoid or Syncoid: a script may hold a password',
		'/tmp/user.scripts/schedule.json' => 'User Scripts\' running copy of its schedules, as above',
		'/boot/config/shares/' => 'Unraid\'s share settings, in Unraid\'s own diagnostics: a folder copy reads its share\'s to know whether it may write an array disk (include/ZFSMFolderPlace.php)',
		'/boot/config/docker.cfg' => 'Unraid\'s Docker settings, in Unraid\'s own diagnostics: Convert, Rollback and Switch read the seconds a container gets to stop (include/ZFSMContainers.php)',
		'/boot/config/domain.cfg' => 'Unraid\'s VM settings, in Unraid\'s own diagnostics: Convert, Rollback and Switch read the seconds a VM gets to shut down (include/ZFSMVms.php)',
		'/var/lib/docker/unraid-autostart' => 'Unraid\'s list of the containers it starts, by name: Convert, Rollback and Switch start those they stopped in its order',
		'/etc/wireguard' => 'WireGuard\'s tunnels, with their private keys: Convert, Rollback and Switch only look whether there is one',
	);
}

// What every collector gets: the settings as saved and as the plugin uses them, the installed plugin's folder, whether
// Unraid's own diagnostics are wanted with the files, and whether the Settings page started the run.
function zfsmDiagContext($config, $unraid = true, $job = false) {
	$saved = is_array($config) && is_array($config['general'] ?? null) ? $config['general'] : array();
	return array('saved' => $saved, 'cfg' => loadConfig($config), 'dir' => dirname(__DIR__), 'unraid' => $unraid, 'job' => $job);
}

// What the collectors note as they go: summary.txt's facts and findings, each read's time, and the pools a read timed out on.
function zfsmDiagStart() {
	$facts = array_fill_keys(array('plugin', 'Unraid', 'PHP', 'OpenZFS', 'pools', 'datasets', 'snapshots', 'settings changed from default'), 'not read');
	$GLOBALS['zfsm_diag'] = array('facts' => $facts, 'findings' => array(), 'timings' => array(), 'pools' => null, 'hung' => array(), 'timed_out' => false, 'unread' => false, 'unraid_zip' => null);
	zfsmDiagNamesStart();
}

function zfsmDiagFact($name, $value) {
	$GLOBALS['zfsm_diag']['facts'][$name] = $value;
}

function zfsmDiagFinding($text) {
	$GLOBALS['zfsm_diag']['findings'][] = $text;
}

// Marks the file being collected as one with a read that failed, and gives back the text that says so in it:
// its result is then "read failed", not ok, and the summary names it.
function zfsmDiagUnread($text = '') {
	$GLOBALS['zfsm_diag']['unread'] = true;
	return $text;
}

// A time limit as it is used: tests shrink them all by one factor, so each keeps its place among the others.
function zfsmDiagSeconds($seconds) {
	return $seconds * ($GLOBALS['zfsm_diag_scale'] ?? 1);
}

// Writes every file into $dir: false when one could not be written, null when the folder went under the run at any point. A collector
// that throws, runs out of time or could not read is noted in collectors.txt and the summary.
function zfsmDiagRun($dir, $ctx, $collectors = null) {
	zfsmDiagStart();
	if (!is_dir($dir) && !@mkdir($dir, 0700, true)) return false;
	// The folder zfsmDiagWorkDir locked, else one opened now and kept to the run's end: while it is, no other can take its inode.
	$began_in = zfsmDiagWorkHold($dir) ?? @fopen($dir, 'r');
	if ($began_in === false) return false;
	$report = "file\tresult\tseconds\n";
	$unfinished = array('timed out' => array(), 'read failed' => array(), 'failed' => array());
	$written = true;
	foreach ($collectors ?? zfsmDiagCollectors() as $collector) {
		list($file, $seconds, $collect) = $collector;
		$seconds = zfsmDiagSeconds($seconds);
		$GLOBALS['zfsm_diag']['timed_out'] = false;
		$GLOBALS['zfsm_diag']['unread'] = false;
		$began = microtime(true);
		try {
			$text = zfsmWithDeadline($seconds, function() use ($collect, $ctx) { return $collect($ctx); });
			$result = $GLOBALS['zfsm_diag']['timed_out'] ? 'timed out' : ($GLOBALS['zfsm_diag']['unread'] ? 'read failed' : 'ok');
		} catch (Throwable $error) {
			$result = $error instanceof ZFSMTimeout ? 'timed out' : 'failed';
			$text = $result.': '.$error->getMessage();
		}
		if ($result !== 'ok') $unfinished[$result][] = $file;
		// The run's lock is on the folder it began in: once that is gone, or another of its name is there, the run ends.
		if (!zfsmDiagSameFolder($dir, $began_in)) return null;
		$written = zfsmDiagWrite($dir, $file, $text) && $written;
		$report .= $file."\t".$result."\t".number_format(microtime(true) - $began, 1, '.', '')."\n";
	}
	if ($unfinished['timed out']) zfsmDiagFinding('a read timed out, so these files are incomplete: '.implode(', ', $unfinished['timed out']));
	if ($unfinished['read failed']) zfsmDiagFinding('a read failed, so these files are incomplete: '.implode(', ', $unfinished['read failed']));
	if ($unfinished['failed']) zfsmDiagFinding('a collector failed, so these files hold only its error: '.implode(', ', $unfinished['failed']));
	if (!zfsmDiagSameFolder($dir, $began_in)) return null;
	$written = zfsmDiagWrite($dir, 'collectors.txt', $report) && $written;
	$written = zfsmDiagWrite($dir, 'summary.txt', zfsmDiagSummary()) && $written;
	$written = zfsmDiagWrite($dir, 'README.txt', zfsmDiagReadme()) && $written;
	return zfsmDiagSameFolder($dir, $began_in) ? $written : null;
}

// One screen: the versions and counts the collectors noted, then what they found wrong.
function zfsmDiagSummary() {
	$text = 'ZFS Master NG diagnostics, '.date('Y-m-d H:i:s P')."\n\n";
	foreach ($GLOBALS['zfsm_diag']['facts'] as $name => $value) $text .= $name.': '.$value."\n";
	$findings = $GLOBALS['zfsm_diag']['findings'];
	$text .= "\nFINDINGS (".count($findings).")\n";
	foreach ($findings as $finding) $text .= '- '.zfsmOneLine($finding)."\n";
	return $text;
}

function zfsmDiagReadme() {
	$text = "ZFS Master NG diagnostics\n\n"
		."summary.txt     versions, counts and the FINDINGS: what looks wrong with the plugin, its settings, the pools or this run's own reads\n"
		."collectors.txt  each file: ok, read failed, timed out or failed, and the seconds it took\n"
		."plugin/         settings, install, alert schedule, jobs, replication, the plugin's log and what the browser reported\n"
		."zfs/            pools, datasets, snapshot counts, bookmarks, mounts and running commands\n"
		."unraid/         the Unraid version, array state, the display settings the plugin uses and installed plugins; and Unraid's own diagnostics zip, when asked for\n"
		."names.txt       each token in these files, and the shape of the name it stands for\n\n"
		."In these files a dataset's, snapshot's, bookmark's or folder's name is a token (name-...), the same token wherever that name is.\n"
		."So are this server's and a sender's name, a key's comment, a pattern or a value its owner wrote and the words of a user property's\nname that the plugin does not use; a user at a host (host-...);\n"
		."and an address (ip-...). A key is only its fingerprint. A pool's name stays.\n"
		."A folder's path in a line of text ends where an error that quotes it closes the quote before a colon, or before the words the plugin's\n"
		."log puts after a folder, such as failed: and succeeded; else it takes the rest of that line with it, as a folder's name can hold any character.\n"
		."In a file's rows it ends at the next tab. A name that holds a tab or a line break can be cut there, and what follows it can stay.\n"
		."In the logs, the command lines and the findings, any other word that the plugin itself does not use is a token too, numbers aside, and dates and times in Unraid's formats and the browser report's stamps (2026-01-02T10:00:00Z).\n"
		."A pool that is not imported and that Unraid does not list is not known to these files: where a line that is not the plugin's own\n"
		."names one of its datasets, the name stays.\n"
		."Unraid's own zip is Unraid's file, as Unraid made it: this plugin changes nothing in it, and its system log can name datasets.\n"
		."Its disk list (system/df.txt) can show mounted datasets by name.\n\n"
		."Left out, and why:\n";
	foreach (zfsmDiagNotCollected() as $path => $why) $text .= $path.': '.$why."\n";
	return $text;
}

// Whether the folder at $dir is still the one $open was opened on. lstat: the path itself, never what a link at it points to.
function zfsmDiagSameFolder($dir, $open) {
	clearstatcache(true, $dir);
	$now = @lstat($dir);
	$then = fstat($open);
	return $now !== false && $now['dev'] === $then['dev'] && $now['ino'] === $then['ino'];
}

// Writes $file under a run's folder. It makes the file's own folder there, never the run's: one that went is not made again.
function zfsmDiagWrite($dir, $file, $text) {
	$folder = dirname($dir.'/'.$file);
	if ($folder !== $dir && !is_dir($folder) && !@mkdir($folder, 0700)) return false;
	$text = rtrim((string)$text, "\n")."\n";
	return @file_put_contents($dir.'/'.$file, $text) === strlen($text);
}

// A new folder only root can read, for the files while they hold real names; null when it can't be made. Its run holds a lock on it
// to its end. A killed run's folder has a free lock a minute after it was made: a new run first tries to remove those (zfsmDiagRemove).
function zfsmDiagWorkDir() {
	$prefix = zfsmStatePath('/tmp/zfs.master-diag.');
	foreach (glob($prefix.'*') ?: array() as $old) {
		// Kept in a variable: the lock must last through the removal.
		$mine = time() - (int)@filemtime($old) > 60 ? zfsmDiagHold($old, LOCK_NB) : false;
		if ($mine !== false) zfsmDiagRemove($old);
	}
	$dir = $prefix.bin2hex(random_bytes(8));
	$hold = @mkdir($dir, 0700) ? zfsmDiagHold($dir) : false;
	if ($hold === false) return null;
	zfsmDiagWorkHold($dir, $hold);
	return $dir;
}

// The lock zfsmDiagWorkDir holds on each folder it made, kept to the run's end.
function zfsmDiagWorkHold($dir, $hold = null) {
	static $holds = array();
	if ($hold !== null) $holds[$dir] = $hold;
	return $holds[$dir] ?? null;
}

// Whether $dir is still the folder zfsmDiagWorkDir made and locks: every step after the collectors asks before it reads or removes.
function zfsmDiagStillOurs($dir) {
	$hold = zfsmDiagWorkHold($dir);
	return $hold !== null && zfsmDiagSameFolder($dir, $hold);
}

// The lock on a work folder, for the run that made it or the one removing it; false when another holds it ($wait is LOCK_NB),
// and when the path is not, or is no longer, that folder and root's own: a link or another user's folder can be swapped under a removal.
function zfsmDiagHold($dir, $wait = 0) {
	// 'e': a command the run starts must not carry the lock on past the run's end.
	$hold = is_dir($dir) ? @fopen($dir, 're') : false;
	if ($hold === false || !flock($hold, LOCK_EX | $wait)) return false;
	return zfsmDiagSameFolder($dir, $hold) && fstat($hold)['uid'] === 0 ? $hold : false;
}

// Removes a work folder and says whether it did: only one zfsmDiagWorkDir made, never through a link, and never one that is
// or holds a mount point (zfsmNestedMountProblem): what is mounted there is not the run's to remove.
function zfsmDiagRemove($dir) {
	$name = substr((string)$dir, -16);
	if ($dir !== zfsmStatePath('/tmp/zfs.master-diag.').$name || !ctype_xdigit($name) || is_link($dir) || realpath($dir) !== $dir || zfsmNestedMountProblem($dir) !== '') return false;
	$entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($entries as $entry) {
		if ($entry->isDir() && !$entry->isLink()) @rmdir($entry->getPathname());
		else @unlink($entry->getPathname());
	}
	@rmdir($dir);
	return !is_dir($dir);
}

// A file's text; one that isn't there or can't be read says so instead of reading as empty.
function zfsmDiagFile($file) {
	if (!file_exists($file)) return '(not there)';
	$text = zfsmReadWhole('file_get_contents', $file);
	return $text === false ? zfsmDiagUnread('(unreadable)') : $text;
}

function zfsmDiagSection($title, $text) {
	return '== '.$title."\n".rtrim((string)$text, "\n")."\n\n";
}

// [the last $keep lines of $files that hold $needle, the files that are there but can't be read to their end], a line at a time:
// a syslog can fill /var/log's 128 MB.
function zfsmDiagMatchingLines($files, $needle, $keep) {
	$lines = array();
	$unread = array();
	foreach ($files as $file) {
		$handle = @fopen($file, 'r');
		if ($handle === false) {
			if (file_exists($file)) $unread[] = zfsmDiagUnread($file);
			continue;
		}
		error_clear_last();
		while (($line = @fgets($handle)) !== false) {
			if (strpos($line, $needle) === false) continue;
			$lines[] = rtrim($line, "\r\n");
			if (count($lines) >= 2 * $keep) $lines = array_slice($lines, -$keep);
		}
		// A read that failed ends the loop as the end of the file does: only the error tells them apart.
		if (error_get_last() !== null) $unread[] = zfsmDiagUnread($file);
		fclose($handle);
	}
	return array(array_slice($lines, -$keep), $unread);
}

// The last $keep lines of $files that name the plugin; a log that is not there or can't be read says so instead of reading as quiet.
function zfsmDiagPluginLines($files, $keep) {
	if (!array_filter($files, 'file_exists')) return '(not there)';
	list($lines, $unread) = zfsmDiagMatchingLines($files, 'zfs.master', $keep);
	foreach ($unread as $file) $lines[] = '(unreadable: '.$file.')';
	return $lines ? implode("\n", $lines) : '(no lines)';
}

// A read for a file: runProcess's answer, its time kept for zfs/timings.txt. A read past its limit comes back with code null,
// and one that failed marks its file.
function zfsmDiagRead($command, $args, $seconds = 30) {
	$began = microtime(true);
	$result = zfsmReadWithin(zfsmDiagSeconds($seconds), $command, $args);
	if ($result['code'] === null) $GLOBALS['zfsm_diag']['timed_out'] = true;
	elseif ($result['code'] !== 0) zfsmDiagUnread();
	$GLOBALS['zfsm_diag']['timings'][] = number_format(microtime(true) - $began, 2, '.', '')."\t".($result['code'] === null ? 'timed out' : 'exit '.$result['code'])."\t".$command.' '.implode(' ', $args);
	return $result;
}

// A read's output under its title; a failed or timed-out read says so instead of looking empty.
function zfsmDiagShow($title, $result) {
	$failed = $result['code'] === null ? 'TIMED OUT: ' : 'FAILED (exit '.$result['code'].'): ';
	return zfsmDiagSection($title, ($result['code'] === 0 ? '' : $failed).$result['output']);
}

// Whether a lock file is held, read from the kernel's lock table: taking a lock to find out could cost its owner a turn.
// Null when the table can't be read.
function zfsmDiagLockHeld($lock) {
	$stat = @stat($lock);
	$table = zfsmReadWhole('file_get_contents', '/proc/locks');
	if ($stat === false || !is_string($table)) return null;
	$device = sprintf('%02x:%02x', (($stat['dev'] >> 8) & 0xfff) | (($stat['dev'] >> 32) & ~0xfff), ($stat['dev'] & 0xff) | (($stat['dev'] >> 12) & ~0xff));
	return preg_match('/^\d+: FLOCK\s+\S+\s+\S+\s+-?\d+\s+'.$device.':'.$stat['ino'].'\s/m', $table) === 1;
}

// One of the plugin's scripts as php runs it ($script names one, '' is any): never another command whose arguments name one.
function zfsmDiagScriptPattern($script = '') {
	return '^(\S*/)?php\S*(\s+-\S+)*\s+\S*plugins/zfs\.master/scripts/'.preg_quote($script, '#');
}

// The processes whose command line matches, as [pid, seconds running, command line], this one left out; null when ps can't be read.
function zfsmDiagProcesses($pattern) {
	$result = zfsmDiagRead('ps', array('-eo', 'pid=,etimes=,args='));
	if ($result['code'] !== 0) return null;
	$found = array();
	foreach (zfsmLines($result['output']) as $line) {
		if (preg_match('/^\s*(\d+)\s+(\d+)\s+(.*)$/', $line, $match) !== 1 || (int)$match[1] === getmypid() || preg_match($pattern, $match[3]) !== 1) continue;
		$found[] = array((int)$match[1], (int)$match[2], $match[3]);
	}
	return $found;
}
