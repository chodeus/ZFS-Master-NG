<?php
// One request through real Unraid code. Warnings from this plugin's files fail the check; Unraid's own do not.
error_reporting(E_ALL); // PHP 7.4 hides notices by default
$check = $argv[1];
$docroot = '/usr/local/emhttp';
$plugin_dir = $docroot.'/plugins/zfs.master/';
$token = 'compat-test-token';

$GLOBALS['zfsm_problems'] = array();
$GLOBALS['zfsm_page_files'] = array(); // the temp copies run_page renders: their warnings are the plugin's
set_error_handler(function($severity, $message, $file, $line) use ($plugin_dir) {
	if (!(error_reporting() & $severity)) return true;
	if (strpos($file, $plugin_dir) === 0 || in_array($file, $GLOBALS['zfsm_page_files'], true)) $GLOBALS['zfsm_problems'][] = "$message in $file:$line";
	return true;
});
register_shutdown_function(function() {
	$fatal = error_get_last();
	if ($fatal && in_array($fatal['type'], array(E_ERROR, E_PARSE, E_COMPILE_ERROR), true)) {
		fwrite(STDERR, 'fatal: '.$fatal['message'].' in '.$fatal['file'].':'.$fatal['line']."\n");
		exit(1);
	}
	if (empty($GLOBALS['zfsm_check_finished'])) {
		fwrite(STDERR, "check ended before its assertions ran\n");
		exit(1);
	}
});

$var = array('csrf_token' => $token);
$display = array('text' => 0, 'critical' => 90, 'warning' => 70, 'theme' => 'black', 'date' => '%c', 'time' => '%R');
$_SERVER['DOCUMENT_ROOT'] = $docroot;
$_SERVER['SCRIPT_NAME'] = '/plugins/zfs.master/backend/ZFSMAdmin.php';
$_SERVER['HTTP_HOST'] = 'tower';

// $markdown: through Unraid's Markdown, which it runs before the page's PHP (generateContent).
function run_page($path, $strip_header, $markdown = false) {
	global $docroot, $var, $display;
	$source = file_get_contents($path);
	if ($strip_header) $source = substr($source, strpos($source, "\n---\n") + 5);
	if ($markdown) $source = Markdown($source);
	if (!function_exists('_')) { function _($text) { return $text; } }
	$file = tempnam(sys_get_temp_dir(), 'zfsm-page');
	$GLOBALS['zfsm_page_files'][] = $file;
	file_put_contents($file, $source);
	ob_start();
	try {
		include $file;
	} finally {
		unlink($file);
	}
	return ob_get_clean();
}

// Every stylesheet a dialog links must exist in this Unraid, and one of them must carry the theme.
function popup_styles($html, $docroot) {
	preg_match_all('#href="(/webGui/styles/[^"?]+)#', $html, $matches);
	foreach ($matches[1] as $sheet) {
		if (!is_file($docroot.$sheet)) { fwrite(STDERR, "dialog links a stylesheet this Unraid lacks: $sheet\n"); exit(1); }
	}
	if (!preg_grep('#/(default-popup|themes/[a-z]+)\.css$#', $matches[1])) { fwrite(STDERR, "dialog has no theme stylesheet: ".implode(' ', $matches[1])."\n"); exit(1); }
}

switch ($check) {
	case 'body_token':
	case 'no_token':
	case 'wrong_token':
		$GLOBALS['zfsm_check_finished'] = true; // asserts in its own shutdown function: csrf_terminate exits
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array('cmd' => 'inventory');
		if ($check === 'body_token') $_POST['csrf_token'] = $token;
		if ($check === 'wrong_token') $_POST['csrf_token'] = 'not-the-token';
		ob_start();
		register_shutdown_function(function() use ($check) {
			$output = ob_get_clean();
			$answer = json_decode((string)$output, true);
			$served = is_array($answer) && isset($answer['data']['datasets']['tank']['child']['tank/data']);
			if ($check === 'body_token' ? !$served : $served) {
				fwrite(STDERR, $check.' got: '.substr((string)$output, 0, 300)."\n");
				exit(1);
			}
			if ($GLOBALS['zfsm_problems']) {
				fwrite(STDERR, implode("\n", $GLOBALS['zfsm_problems'])."\n");
				exit(1);
			}
		});
		require $docroot.'/webGui/include/local_prepend.php';
		require $docroot.'/plugins/zfs.master/backend/ZFSMAdmin.php';
		break;

	case 'main_page':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		// A saved setting that closes the script tag must stay inside the page's JSON.
		$cfg = '/boot/config/plugins/zfs.master/zfs.master.cfg';
		$original = file_get_contents($cfg);
		file_put_contents($cfg, str_replace('snap_prefix = ""', 'snap_prefix = "</script><i id=zfsm-injected>"', $original));
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMaster.page', true);
		// Unraid 7 strips tags when it reads settings; 6.x hands them over as saved.
		$tags_survive = strpos(parse_plugin_cfg('zfs.master', true)['general']['snap_prefix'] ?? '', '<') !== false;
		file_put_contents($cfg, $original);
		if (strpos($html, 'zfs_master_body') === false) { fwrite(STDERR, "main page did not render\n"); exit(1); }
		if ($tags_survive && strpos($html, 'zfsm-injected') === false) { fwrite(STDERR, "the hostile setting never reached the page\n"); exit(1); }
		if (strpos($html, '<i id=zfsm-injected>') !== false) { fwrite(STDERR, "a saved setting closed the page's script tag\n"); exit(1); }
		break;

	case 'invalid_utf8_setting':
		// A hand-edited setting with a byte that isn't UTF-8: the Main tab's settings script and the Settings field keep the value,
		// with U+FFFD in its place, where they would be empty (and Apply would then save the field empty).
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$cfg = '/boot/config/plugins/zfs.master/zfs.master.cfg';
		$original = file_get_contents($cfg);
		file_put_contents($cfg, str_replace('snap_prefix = ""', "snap_prefix = \"auto-\xff\"", $original));
		try {
			$arrives = strpos(parse_plugin_cfg('zfs.master', true)['general']['snap_prefix'] ?? '', "\xff") !== false;
			$main = run_page($docroot.'/plugins/zfs.master/ZFSMaster.page', true);
			$settings = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			file_put_contents($cfg, $original);
		}
		if (!$arrives) { fwrite(STDERR, "this Unraid's settings reader no longer hands the byte over, so this check tests nothing\n"); exit(1); }
		$config = preg_match('/var zfsm_config = (.*);\n/', $main, $match) === 1 ? json_decode($match[1], true) : null;
		if (!is_array($config)) { fwrite(STDERR, "the Main tab's settings script is not JSON\n"); exit(1); }
		$shown = 'auto-'."\u{FFFD}";
		if (($config['snap_prefix'] ?? null) !== $shown) { fwrite(STDERR, 'the Main tab read the prefix as '.var_export($config['snap_prefix'] ?? null, true)."\n"); exit(1); }
		if (strpos($settings, 'name="snap_prefix" value="'.$shown.'"') === false) { fwrite(STDERR, "the Settings field lost the prefix\n"); exit(1); }
		break;

	case 'replica_keep_unread':
		// Keep Replicas saved as no Keep: all stay, the field shows that (empty) so Apply still goes, and the warning names what was saved.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$saved = loadConfig(parse_plugin_cfg('zfs.master', true))['replica_keep'];
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		if ($saved !== 0 || strpos($html, 'value="" placeholder="all"><input type="hidden" name="replica_keep_rules" value=""> <span id="zfsm-replica-keep-warning" style="color:#e22828">&quot;7d 7d&quot; is not read, so all stay: give a number') === false) {
			fwrite(STDERR, 'Keep Replicas "7d 7d" read as '.json_encode($saved)." or shown without why\n");
			exit(1);
		}
		break;

	case 'replica_keep_old_apply':
		// Unraid's update.php saves Keep Replicas as this version's Apply posts it, then as an older version's does: that field showed
		// periods empty, so its Apply posts them empty; they stay. One that field showed (a number), or cleared here, is as posted.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$cfg = '/boot/config/plugins/zfs.master/zfs.master.cfg';
		$apply = function($posted) use ($docroot) {
			$post = array('#file' => 'zfs.master/zfs.master.cfg', '#section' => 'general', 'refresh_interval' => '30') + $posted;
			exec(escapeshellarg(PHP_BINARY).' -n -r '.escapeshellarg('chdir($argv[1]); $_SERVER["DOCUMENT_ROOT"] = $argv[1]; $_POST = json_decode($argv[2], true); include "update.php";')
				.' '.escapeshellarg($docroot).' '.escapeshellarg(json_encode($post)).' 2>&1', $said, $code);
			return $code;
		};
		$read = function() { return loadConfig(parse_plugin_cfg('zfs.master', true))['replica_keep']; };
		$bad = array();
		foreach (array(
			array('24 7d 4w', '', '24 7d 4w', 'periods, then an older Apply'),
			array('24 7d 4w', '5', 5, 'periods, then a number typed in an older version'),
			array('10', '', 0, 'a number an older version showed, then cleared there'),
			array('', '', 0, 'cleared here, then an older Apply'),
		) as list($here, $older, $expected, $case)) {
			@unlink($cfg);
			$codes = array($apply(array('replica_keep' => $here, 'replica_keep_rules' => $here)), $apply(array('replica_keep' => $older)));
			if ($codes !== array(0, 0) || $read() !== $expected) $bad[] = "$case: read as ".json_encode($read()).' (update.php '.json_encode($codes).') from '.json_encode((string)@file_get_contents($cfg));
		}
		$apply(array('replica_keep' => '24 7d 4w', 'replica_keep_rules' => '24 7d 4w'));
		$apply(array('replica_keep' => ''));
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		if (strpos($html, 'value="24 7d 4w" placeholder="all"><input type="hidden" name="replica_keep_rules" value="24 7d 4w"> <span id="zfsm-replica-keep-warning" style="color:#e22828"></span>') === false) $bad[] = 'the page does not show the periods kept, in both fields, with no warning';
		@unlink($cfg);
		if ($bad) { fwrite(STDERR, implode("\n", $bad)."\n"); exit(1); }
		break;

	case 'snap_name_refused':
		// A prefix ZFS refuses names with, saved all the same: it stays as saved, and the warning beside Snapshots Pattern names a name it gives.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$saved = loadConfig(parse_plugin_cfg('zfs.master', true))['snap_prefix'];
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		if ($saved !== 'a/' || strpos($html, 'name="snap_prefix" value="a/"') === false
			|| strpos($html, 'placeholder="default Y-m-d-His"> <span id="zfsm-snap-name-warning" style="color:#e22828">Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses, such as @a/') === false) {
			fwrite(STDERR, 'Snapshot Prefix "a/" read as '.json_encode($saved)." or shown without why\n");
			exit(1);
		}
		break;

	case 'main_page_stuck_zfs':
		// A zfs that never answers must not hold up the Main tab: the rewrite probe gives up and offers no Rewrite Files.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		putenv('ZFSM_TEST_REWRITE_HANG=1');
		$began = microtime(true);
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMaster.page', true);
		$took = microtime(true) - $began;
		if (strpos($html, 'zfs_master_body') === false || $took > 9) { fwrite(STDERR, sprintf("main page with a stuck zfs took %.1f s\n", $took)); exit(1); }
		if (strpos($html, '"rewrite":false') === false) { fwrite(STDERR, "a stuck zfs still offered Rewrite Files\n"); exit(1); }
		break;

	case 'saved_settings':
		// A settings file as older versions left it: CRLF list, Lua exclusion, the old misspelt key.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$saved = loadConfig(parse_plugin_cfg('zfs.master', true));
		$expected = array('refresh_interval' => 300, 'lazy_load' => 0, 'destructive_mode' => 1, 'snap_max_days_alert' => 7, 'snap_prefix' => 'auto-', 'snap_pattern' => 'Y-m-d', 'snap_utc' => 1, 'skip_unchanged' => 0, 'alert_interval' => 60, 'alert_stale' => 1, 'schedule_notify' => 'problems', 'size_units' => 'binary',
			'replica_keep' => '24 7d 4w', 'dataset_exclusion' => '/docker%-old/.*', 'directory_listing' => array('cache/appdata', 'cache/My Share'));
		foreach ($expected as $key => $value) if ($saved[$key] !== $value) { fwrite(STDERR, "saved $key read as ".json_encode($saved[$key])."\n"); exit(1); }
		if (!zfsmMatchesExclusion('cache/docker-old/abc', $saved['dataset_exclusion']) || zfsmMatchesExclusion('cache/data', $saved['dataset_exclusion'])) { fwrite(STDERR, "saved exclusion no longer matches\n"); exit(1); }
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		if (strpos($html, 'name="replica_keep" maxlength="40" pattern="[ \\t,]*([0-9]+[hdwmyHDWMY]?([ \\t,]+[0-9]+[hdwmyHDWMY]?)*[ \\t,]*)?" value="24 7d 4w" placeholder="all">') === false) { fwrite(STDERR, "Keep Replicas saved as periods is not shown as Keep reads it\n"); exit(1); }
		if (strpos($html, 'placeholder="default Y-m-d-His"> <span id="zfsm-snap-name-warning" style="color:#e22828"></span>') === false) { fwrite(STDERR, "a Snapshots Pattern ZFS takes the names of was warned of\n"); exit(1); }
		break;

	case 'menu_order':
		// Real find_pages: the ZFS guard works and the tab sits below the boot device.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/webGui/include/PageBuilder.php';
		$site = array();
		// Other pages' conditions read live array state this harness doesn't have.
		build_pages($docroot.'/plugins/zfs.master/*.page');
		build_pages($docroot.'/plugins/dynamix/BootDevice.page');
		$names = array_column(array_values(find_pages('Main')), 'name');
		$position = array_search('ZFSMaster', $names, true);
		if (is_file('/usr/sbin/zpool')) {
			$boot = array_search('BootDevice', $names, true);
			if ($position === false) { fwrite(STDERR, "tab missing with ZFS present\n"); exit(1); }
			if ($boot !== false && $position < $boot) { fwrite(STDERR, 'tab above the boot device: '.implode(',', $names)."\n"); exit(1); }
		} elseif ($position !== false) {
			fwrite(STDERR, "tab shown without ZFS\n");
			exit(1);
		}
		$GLOBALS['zfsm_problems'] = array();
		break;

	case 'time_format':
		// Dates must come out exactly as this Unraid's own my_time() writes them, in the user's display format.
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$at = 1793700000;
		if (zfsmTime($at) !== my_time($at)) { fwrite(STDERR, "zfsmTime differs from my_time: ".zfsmTime($at).' vs '.my_time($at)."\n"); exit(1); }
		if (function_exists('my_date')) {
			$display['date'] = 'd-m-Y';
			$display['time'] = 'H:i';
			if (zfsmTime($at) !== date('d-m-Y, H:i', $at)) { fwrite(STDERR, "display format ignored: ".zfsmTime($at)."\n"); exit(1); }
		}
		break;

	case 'settings_roundtrip':
		// What saveConfig writes reads back unchanged through this Unraid's parse_plugin_cfg; anything that wouldn't is refused.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		require_once $docroot.'/plugins/zfs.master/backend/ZFSMOperations.php';
		$cfg = '/boot/config/plugins/zfs.master/zfs.master.cfg';
		$original = file_get_contents($cfg);
		$bad = array();
		foreach (array('plain', 'say "hi"', 'C:\\temp\\', 'x&y', 'cost $5', 'a;b', 'tank/My Share', '(?!x)') as $value) {
			$config = parse_plugin_cfg('zfs.master', true);
			$config['general']['snap_prefix'] = $value;
			$read = saveConfig($config) ? (parse_plugin_cfg('zfs.master', true)['general']['snap_prefix'] ?? null) : 'not saved';
			if ($read !== $value) $bad[] = 'snap_prefix '.json_encode($value).' read back as '.json_encode($read);
		}
		foreach (array('pre${HOME}post', 'x<b', 'a&quot;b', 'x&#92;') as $value) {
			$config = parse_plugin_cfg('zfs.master', true);
			$config['general']['snap_prefix'] = $value;
			$before = file_get_contents($cfg);
			if (saveConfig($config) || file_get_contents($cfg) !== $before) $bad[] = 'saved '.json_encode($value);
		}
		$listing = function() { return loadConfig(parse_plugin_cfg('zfs.master', true))['directory_listing']; };
		file_put_contents($cfg, "[general]\r\ndirectory_listing = \"cache/appdata\r\ncache/R&D\"\r\n");   // a list older versions saved with CRLF
		$ret = addToDirectoryListing('tank/data');
		if ($listing() !== array('cache/appdata', 'cache/R&D', 'tank/data')) $bad[] = 'listing after add: '.json_encode($listing()).' '.json_encode($ret);
		$ret = removeFromDirectoryListing('cache/appdata');
		if ($listing() !== array('cache/R&D', 'tank/data')) $bad[] = 'listing after remove: '.json_encode($listing()).' '.json_encode($ret);
		// An entry with a quote, as the Settings page can save one: the add is refused and the file is left as it was.
		file_put_contents($cfg, $quoted = "[general]\ndirectory_listing = \"cache/appdata\ncache/a\\\"b\"\n");
		$ret = addToDirectoryListing('tank/data');
		if (!is_string($ret['failed']['tank/data'] ?? null) || file_get_contents($cfg) !== $quoted) $bad[] = 'a quoted entry: '.json_encode($ret).' '.json_encode(file_get_contents($cfg));
		// A change waits while another holds the settings lock, then lands: two overlapping changes both stay.
		file_put_contents($cfg, "[general]\ndirectory_listing = \"cache/appdata\"\n");
		foreach (array('add' => array('addToDirectoryListing', 'tank/data', array('cache/appdata', 'tank/data')), 'remove' => array('removeFromDirectoryListing', 'cache/appdata', array('tank/data'))) as $name => list($call, $dataset, $after)) {
			$held = fopen('/var/run/zfs.master.lock', 'c');
			flock($held, LOCK_EX);
			$before = $listing();
			$child = proc_open(array(PHP_BINARY, '-n', '-r', '$docroot = '.var_export($docroot, true).'; $_SERVER["REQUEST_METHOD"] = "GET"; require_once $docroot."/webGui/include/Helpers.php"; require_once $docroot."/plugins/zfs.master/backend/ZFSMOperations.php"; '.$call.'('.var_export($dataset, true).');'), array(), $pipes);
			usleep(400000);
			if ($listing() !== $before) $bad[] = "$name ran while the settings lock was held: ".json_encode($listing());
			flock($held, LOCK_UN);
			fclose($held);
			proc_close($child);
			if ($listing() !== $after) $bad[] = "$name after the lock: ".json_encode($listing());
		}
		file_put_contents($cfg, $original);
		if ($bad) { fwrite(STDERR, implode("\n", $bad)."\n"); exit(1); }
		break;

	case 'settings_page':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		if (strpos($html, 'name="exclusion"') === false) { fwrite(STDERR, "settings page did not render\n"); exit(1); }
		// The version at the top is the installed one, as Unraid's own plugin script reads it.
		$installed = trim((string)shell_exec(escapeshellarg(PHP_BINARY).' -d display_errors=stderr '.escapeshellarg($docroot.'/plugins/dynamix.plugin.manager/scripts/plugin').' version /var/log/plugins/zfs.master.plg 2>/dev/null'));
		if ($installed === '' || strpos($html, '<p class="zfsm-version">Version '.$installed.'</p>') === false) { fwrite(STDERR, "settings page does not show the installed version ($installed)\n"); exit(1); }
		// Unraid runs Markdown() over the page; the fields must still become form rows inside each section.
		require_once is_file($docroot.'/webGui/include/MarkdownExtra.inc.php') ? $docroot.'/webGui/include/MarkdownExtra.inc.php' : $docroot.'/webGui/include/Markdown.php';
		$rendered = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true, true);
		// Each section and each row is cut out first: a pattern run across the whole page runs PCRE's JIT out of stack, and reads as a miss.
		$rows = array();
		for ($at = 0; ($from = strpos($rendered, '<dl>', $at)) !== false && ($to = strpos($rendered, '</dl>', $from)) !== false; $at = $to) $rows[] = substr($rendered, $from, $to - $from);
		$row_has = function($label, $control) use ($rows) {
			foreach ($rows as $row) if (preg_match('#<dt>[^\n]*'.preg_quote($label, '#').'#', $row) === 1 && strpos($row, $control) !== false) return true;
			return false;
		};
		foreach (array('General Settings' => 'Refresh Interval', 'Datasets' => 'Directory Listing', 'Snapshots' => 'Snapshots Pattern', 'Alerts' => 'Pool Health Alerts', 'Schedules' => 'Snapshot Every Dataset', 'Diagnostics' => 'Diagnostics Zip') as $section => $field) {
			$from = preg_match('#<details class="zfsm-section"[^>]*>\s*<summary>[^<]*'.$section.'[^<]*</summary>#', $rendered, $found, PREG_OFFSET_CAPTURE) === 1 ? $found[0][1] : false;
			$to = $from === false ? false : strpos($rendered, '</details>', $from);
			if ($to === false || preg_match('#<dt>[^\n]*'.$field.'#', substr($rendered, $from, $to - $from)) !== 1) { fwrite(STDERR, "settings section $section lost its form rows\n"); exit(1); }
		}
		if (!$row_has('Snapshot Time', '<select name="snap_utc">')) { fwrite(STDERR, "settings page lost the Snapshot Time row\n"); exit(1); }
		// Markdown leaves Keep Replicas' pattern whole.
		if (!$row_has('Keep Replicas', 'name="replica_keep" maxlength="40" pattern="[ \\t,]*([0-9]+[hdwmyHDWMY]?([ \\t,]+[0-9]+[hdwmyHDWMY]?)*[ \\t,]*)?" value="" placeholder="all">')) { fwrite(STDERR, "settings page lost the Keep Replicas row or its pattern\n"); exit(1); }
		foreach (array('Snapshot Every Dataset' => '<select id="zfsm-snapsched-every">', 'Snapshots To Keep' => 'id="zfsm-snapsched-keep"', 'Replicate Every Dataset' => '<select id="zfsm-copysched-every">', 'Copy Under' => 'id="zfsm-copysched-under"', 'Snapshots To Keep In The Source' => 'id="zfsm-copysched-keep"', 'Snapshots To Keep In The Copy' => 'id="zfsm-copysched-copy-keeps"',
			'Copy Every Dataset to a Folder' => '<select id="zfsm-foldersched-every">', 'Server' => '<select id="zfsm-foldersched-server">', 'Folder' => '<input type="text" id="zfsm-foldersched-folder" maxlength="4095" placeholder="/mnt/disk1/backup" value="">',
			'Copy' => '<select id="zfsm-foldersched-copy">',
			'Versions To Keep' => '<input type="text" id="zfsm-foldersched-keep" maxlength="40" placeholder="all" value="">') as $label => $control) {
			if (!$row_has($label, $control)) { fwrite(STDERR, "settings page lost the $label row\n"); exit(1); }
		}
		// Copy Every Dataset to a Folder is a Mirror while it is Off.
		if (preg_match('#<select id="zfsm-foldersched-copy">\s*<option value=\'mirror\' selected>Mirror</option>\s*<option value=\'versions\'>Dated versions</option>\s*</select>#', $rendered) !== 1) {
			fwrite(STDERR, "settings page lost Copy's Mirror and Dated versions, or Mirror is not picked\n"); exit(1);
		}
		// Each Every Dataset row's Days, all seven ticked while it is Off (zfsmScheduleShown), its Day at 1 of 28, and an empty Cron Line.
		foreach (array('zfsm-snapsched', 'zfsm-copysched', 'zfsm-foldersched') as $prefix) {
			if (!$row_has('Cron Line', '<input type="text" id="'.$prefix.'-cron" maxlength="255" placeholder="*/15 * * * *" value="">')) { fwrite(STDERR, "settings page lost the Cron Line of $prefix\n"); exit(1); }
			if (!$row_has('Days', '<span id="'.$prefix.'-days" role="group" aria-label="Days">') || preg_match_all('#<input type="checkbox" class="'.$prefix.'-day" value="[0-6]" checked> (?:Mon|Tue|Wed|Thu|Fri|Sat|Sun)</label>#', $rendered) !== 7) {
				fwrite(STDERR, "settings page lost the Days of $prefix, or a day is not ticked\n"); exit(1);
			}
			$dates = '<select id="'.$prefix.'-date"><option value="1" selected>1</option>'.implode('', array_map(function($day) { return "<option value=\"$day\">$day</option>"; }, range(2, 28))).'</select>';
			if (!$row_has('(Day)', $dates)) { fwrite(STDERR, "settings page lost the Day of $prefix\n"); exit(1); }
		}
		foreach (array('Pool Health Alerts' => 'alert_interval', 'Stale Snapshot Alerts' => 'alert_stale', 'Schedule Notifications' => 'schedule_notify', 'Skip When Nothing Changed' => 'skip_unchanged', 'Size Units' => 'size_units') as $label => $name) {
			if (!$row_has($label, '<select name="'.$name.'">')) { fwrite(STDERR, "settings page lost the $label row\n"); exit(1); }
		}
		// The Diagnostics section is after the form, so its tick box never arms Apply; its button and link are there for the script.
		if (strpos($rendered, '</form>') > strpos($rendered, 'id="zfsm-diag-unraid"') || !$row_has('Diagnostics Zip', 'id="zfsm-diag-start"') || strpos($rendered, 'id="zfsm-diag-link"') === false) { fwrite(STDERR, "settings page lost the Diagnostics controls, or they are inside the form\n"); exit(1); }
		// The Schedules list is a block of its own after the section's rows, so its table takes the section's width.
		$from = preg_match('#<summary>[^<]*Schedules[^<]*</summary>#', $rendered, $found, PREG_OFFSET_CAPTURE) === 1 ? $found[0][1] : 0;
		$section = substr($rendered, $from, (int)strpos($rendered, '</details>', $from) - $from);
		$block = strpos($section, '<div class="zfsm-sched-block"><div id="zfsm-schedules">None yet</div>');
		if (strpos($rendered, '</form>') > strpos($rendered, 'id="zfsm-schedules"') || $block === false || $block < strrpos($section, '</dd>')) { fwrite(STDERR, "settings page lost the Schedules list, or it is inside the form or a row\n"); exit(1); }
		// Unraid runs Markdown before the page's PHP (generateContent), so PHP inside a code span would show as text.
		$source = file_get_contents($docroot.'/plugins/zfs.master/ZFSMasterSettings.page');
		if (strpos(Markdown(substr($source, strpos($source, "\n---\n") + 5)), '&lt;?') !== false) { fwrite(STDERR, "settings page has PHP inside Markdown code, which Unraid shows as text\n"); exit(1); }
		if (!$row_has('This Server\'s Host Key', 'id="zfsm-replica-hostkey"')) { fwrite(STDERR, "settings page lost This Server's Host Key row\n"); exit(1); }
		// As many wiki links show in the help blocks as the help source has: a link Markdown missed is text.
		$links = 0;
		for ($at = 0; ($from = strpos($rendered, '<blockquote', $at)) !== false && ($to = strpos($rendered, '</blockquote>', $from)) !== false; $at = $to) $links += substr_count(substr($rendered, $from, $to - $from), '<a href="https://github.com/chodeus/ZFS-Master-NG/wiki/');
		$wiki = substr_count(implode("\n", preg_grep('/^> /', explode("\n", $source))), 'https://github.com/chodeus/ZFS-Master-NG/wiki/');
		if (!$wiki || $links !== $wiki) { fwrite(STDERR, "settings help has $wiki wiki links but shows $links\n"); exit(1); }
		// Saving runs this through update.php's #command, which needs a real executable under the docroot.
		if (strpos($html, '<input type="hidden" name="#command" value="plugins/zfs.master/scripts/alerts.php"/>') === false || strpos($html, '<input type="hidden" name="#arg[1]" value="schedule"/>') === false) { fwrite(STDERR, "settings page does not schedule alerts on save\n"); exit(1); }
		if (!is_executable($docroot.'/plugins/zfs.master/scripts/alerts.php')) { fwrite(STDERR, "the installed alert script is not executable\n"); exit(1); }
		break;

	case 'settings_copy_keeps':
		// Replicate Every Dataset's Copy Keeps shows as saved, so its Save sends it back.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => 'backup/', 'server' => '', 'every' => 'hourly', 'minute' => 5, 'hour' => 0,
			'days' => range(0, 6), 'keep' => 0, 'copy_keeps' => '30d 12m'))));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		if (strpos($html, '<input type="text" id="zfsm-copysched-copy-keeps" maxlength="40" placeholder="same as source" value="30d 12m">') === false) { fwrite(STDERR, "settings page does not show Copy Keeps as saved\n"); exit(1); }
		break;

	case 'settings_cron':
		// Each Every Dataset's Custom (cron) shows as saved, with its Cron Line, so its Save sends it back; Copy Every Dataset to a Folder's Dated versions too.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		$every = array('server' => '', 'every' => 'cron', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'cron' => '*/15 * * * *') + $every,
			array('id' => '1a1b2c3d', 'dataset' => '', 'dest' => 'backup/', 'cron' => '5 3 1,15 * *') + $every, array('id' => '2a1b2c3d', 'dataset' => '', 'dest' => '/mnt/disk1/backup', 'cron' => '0 4 * * *', 'folder' => 'versions',
			'keep' => '7d 4w') + $every)));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		if (strpos($html, "<option value='versions' selected>Dated versions</option>") === false || strpos($html, '<input type="text" id="zfsm-foldersched-keep" maxlength="40" placeholder="all" value="7d 4w">') === false) {
			fwrite(STDERR, "settings page does not show Copy Every Dataset to a Folder's Dated versions and Versions To Keep as saved\n"); exit(1);
		}
		foreach (array('zfsm-snapsched' => '*/15 * * * *', 'zfsm-copysched' => '5 3 1,15 * *', 'zfsm-foldersched' => '0 4 * * *') as $prefix => $line) {
			$select = preg_match('#<select id="'.$prefix.'-every">.*?</select>#s', $html, $found) === 1 ? $found[0] : '';
			if (strpos($select, "<option value='cron' selected>Custom (cron)</option>") === false || strpos($html, '<input type="text" id="'.$prefix.'-cron" maxlength="255" placeholder="*/15 * * * *" value="'.$line.'">') === false) {
				fwrite(STDERR, "settings page does not show $prefix Custom (cron) as saved\n"); exit(1);
			}
		}
		break;
	case 'settings_monthly':
		// Each Every Dataset's cron line on one day of the month shows as Monthly with its Day and Starts At, so its Save sends it back.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		$every = array('server' => '', 'every' => 'cron', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0, 'cron' => '5 13 28 * *');
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '') + $every, array('id' => '1a1b2c3d', 'dataset' => '', 'dest' => 'backup/') + $every,
			array('id' => '2a1b2c3d', 'dataset' => '', 'dest' => '/mnt/disk1/backup', 'folder' => 'mirror') + $every)));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		foreach (array('zfsm-snapsched', 'zfsm-copysched', 'zfsm-foldersched') as $prefix) {
			$select = function($id) use ($html, $prefix) { return preg_match('#<select id="'.$prefix.$id.'">.*?</select>#s', $html, $found) === 1 ? $found[0] : ''; };
			if (strpos($select('-every'), "<option value='monthly' selected>Monthly</option>") === false || strpos($select('-date'), '<option value="28" selected>28</option>') === false || strpos($html, '<input type="time" class="textarea" id="'.$prefix.'-time" value="13:05">') === false) {
				fwrite(STDERR, "settings page does not show $prefix Monthly as saved\n"); exit(1);
			}
		}
		break;
	case 'settings_start':
		// Each Every Dataset's When the array starts shows as saved, so its Save sends it back.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		$every = array('server' => '', 'every' => 'start', 'minute' => 0, 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '') + $every, array('id' => '1a1b2c3d', 'dataset' => '', 'dest' => 'backup/') + $every,
			array('id' => '2a1b2c3d', 'dataset' => '', 'dest' => '/mnt/disk1/backup', 'folder' => 'mirror') + $every)));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		foreach (array('zfsm-snapsched', 'zfsm-copysched', 'zfsm-foldersched') as $prefix) {
			$select = preg_match('#<select id="'.$prefix.'-every">.*?</select>#s', $html, $found) === 1 ? $found[0] : '';
			if (strpos($select, "<option value='start' selected>When the array starts</option>") === false) { fwrite(STDERR, "settings page does not show $prefix When the array starts as saved\n"); exit(1); }
		}
		break;
	case 'settings_leave_out':
		// Each Every Dataset's Leave Out, and Copy Every Dataset to a Folder's Folder, show as saved, so its Save sends them back.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		$every = array('server' => '', 'every' => 'hourly', 'hour' => 0, 'days' => range(0, 6), 'keep' => 0);
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'minute' => 5, 'leave_out' => array('appdata', 'backup_*')) + $every,
			array('id' => '1a1b2c3d', 'dataset' => '', 'dest' => 'backup/', 'minute' => 10, 'leave_out' => array('media')) + $every,
			array('id' => '2a1b2c3d', 'dataset' => '', 'dest' => '/srv/Cold & "Storage"', 'server' => 'box', 'on' => '/', 'minute' => 15, 'folder' => 'mirror', 'leave_out' => array('web')) + $every)));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		foreach (array('zfsm-snapsched' => 'appdata, backup_*', 'zfsm-copysched' => 'media', 'zfsm-foldersched' => 'web') as $prefix => $value) {
			if (strpos($html, '<input type="text" id="'.$prefix.'-leave-out" placeholder="none" value="'.$value.'">') === false) { fwrite(STDERR, "settings page does not show $prefix Leave Out as saved\n"); exit(1); }
		}
		if (strpos($html, '<input type="text" id="zfsm-foldersched-folder" maxlength="4095" placeholder="/mnt/disk1/backup" value="/srv/Cold &amp; &quot;Storage&quot;">') === false
			|| preg_match('#<select id="zfsm-foldersched-server">\s*<option value=\'\'>This server</option>\s*<option value="box" selected>box</option>\s*</select>#', $html) !== 1) {
			fwrite(STDERR, "settings page does not show the Server and Folder of Copy Every Dataset to a Folder as saved\n"); exit(1);
		}
		break;

	case 'settings_note':
		// Snapshot Every Dataset's note shows as saved, escaped, on the page alone, as Unraid loads it (no ZFSMOperations.php).
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		file_put_contents($schedules, json_encode(array(array('id' => '0a1b2c3d', 'dataset' => '', 'dest' => '', 'server' => '', 'every' => 'hourly', 'minute' => 5, 'hour' => 0,
			'days' => range(0, 6), 'keep' => 0, 'note' => 'Hourly <auto> & "kept"'))));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($schedules);
		}
		if (strpos($html, '<input type="text" id="zfsm-snapsched-note" maxlength="255" placeholder="No note" value="Hourly &lt;auto&gt; &amp; &quot;kept&quot;">') === false) { fwrite(STDERR, "settings page does not show the note as saved\n"); exit(1); }
		break;

	case 'settings_send_lists':
		// A saved server and a saved ZFS host both show, on the page alone, as Unraid loads it (no ZFSMOperations.php).
		$_SERVER['REQUEST_METHOD'] = 'GET';
		require_once $docroot.'/webGui/include/Helpers.php';
		$dir = '/boot/config/plugins/zfs.master/ssh';
		@mkdir($dir, 0700, true);
		$key = 'ssh-ed25519 '.base64_encode("\0\0\0\x0bssh-ed25519\0\0\0\x20".str_repeat("\x01", 32));
		file_put_contents($dir.'/remotes.json', json_encode(array(array('name' => 'nas', 'host' => '10.0.20.11', 'port' => 22, 'key' => $key))));
		file_put_contents($dir.'/hosts.json', json_encode(array(array('name' => 'box', 'host' => '10.0.20.21', 'port' => 22, 'user' => 'backup', 'key' => $key))));
		try {
			$html = run_page($docroot.'/plugins/zfs.master/ZFSMasterSettings.page', true);
		} finally {
			unlink($dir.'/remotes.json');
			unlink($dir.'/hosts.json');
		}
		if (!preg_match('#<div id="zfsm-send-servers"><div class="zfsm-table-scroll"><table [^\n]*<td>nas</td><td>10\.0\.20\.11<div class="zfsm-sched-note">port 22</div>[^\n]*SHA256:#', $html)) { fwrite(STDERR, "settings page does not list the saved server\n"); exit(1); }
		if (!preg_match('#<div id="zfsm-send-servers"><div class="zfsm-table-scroll"><table [^\n]*<td>box</td><td>backup@<wbr>10\.0\.20\.21<div class="zfsm-sched-note">port 22</div>[^\n]*SHA256:#', $html)) { fwrite(STDERR, "settings page does not list the saved ZFS host\n"); exit(1); }
		break;

	case 'create_popup':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMCreateDataset.php';
		$html = ob_get_clean();
		if (strpos($html, 'zfsm_csrf_token') === false) { fwrite(STDERR, "create popup did not render\n"); exit(1); }
		foreach (array('name', 'mount', 'mountpoint', 'quota', 'encryption', 'passphrase', 'sync') as $field) {
			if (!preg_match('#<dl><dt class="zfsm-tip" tabindex="0" data-tip="[^"]+"><span>[^<]+</span></dt><dd>[^\n]*name="'.$field.'"#', $html)) { fwrite(STDERR, "create popup lost the $field row or its tooltip\n"); exit(1); }
		}
		popup_styles($html, $docroot);
		break;

	case 'snapshot_popup':
		// The fixture dataset's .zfs folder, which both icons need; this runs in a disposable container.
		@mkdir('/mnt/tank/data/.zfs/snapshot', 0755, true);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'tank/data@daily') === false) { fwrite(STDERR, "snapshot popup did not list the snapshot\n"); exit(1); }
		if (strpos($html, '1 snapshot · ') === false) { fwrite(STDERR, "snapshot popup header did not count one snapshot\n"); exit(1); }
		// Filter and sort read these attributes: ZFSMSnapshotList.js.
		if (!preg_match('#<tr id="snap-[0-9a-f]{40}" data-snapshot="daily" data-automatic="0" data-note="">.*<td class="zfsm-snap-note" data-text=""><span title=""></span></td><td class="num" data-text="2">[^<]+</td><td class="num" data-text="50">.*<td data-text="1700000400">#', $html)) { fwrite(STDERR, "snapshot row lost its filter or sort values\n"); exit(1); }
		if (strpos($html, '<a title="Add a note" role="button" tabindex="0" onclick="noteSnapshot(&quot;tank\\/data@daily&quot;, &quot;&quot;)"><i class="fa fa-sticky-note-o"></i></a>') === false || strpos($html, 'id="zfsm-notes-unread"') !== false) { fwrite(STDERR, "a snapshot with no note does not offer to add one, with the empty note icon\n"); exit(1); }
		if (strpos($html, 'onclick="releaseSnapshot(') !== false) { fwrite(STDERR, "a snapshot with no hold offers to release one\n"); exit(1); }
		if (strpos($html, '<td class="zfsm-snap-name" title="tank/data@daily" data-text="daily">daily</td>') === false) { fwrite(STDERR, "the opened dataset's own snapshot does not show its name alone, whole in its title\n"); exit(1); }
		if (strpos($html, 'id="zfsm-snap-filter"') === false || strpos($html, 'ZFSMSnapshotList.js') === false) { fwrite(STDERR, "snapshot popup lost its filter box or list script\n"); exit(1); }
		if (strpos($html, 'id="zfsm-automatic"') !== false) { fwrite(STDERR, "snapshot popup offers to filter by automatic snapshots it does not have\n"); exit(1); }
		if (strpos($html, '<a title="Browse files in this snapshot" href="/Main/Browse?dir=%2Fmnt%2Ftank%2Fdata%2F.zfs%2Fsnapshot%2Fdaily" target="_blank" rel="noopener">') === false) { fwrite(STDERR, "snapshot row does not open the snapshot in the file browser\n"); exit(1); }
		if (strpos($html, 'onclick="diffSnapshot(') === false || strpos($html, 'ZFSMSnapshotDiff.js') === false) { fwrite(STDERR, "snapshot row does not offer its changes\n"); exit(1); }
		if (strpos($html, '<a title="Preview: a copy you can look through or try, then discard" role="button" tabindex="0" onclick="previewSnapshot(&quot;tank\\/data@daily&quot;, false)"><i class="fa fa-eye"></i></a>') === false) { fwrite(STDERR, "a filesystem's snapshot does not offer Preview, or offers a child datasets box it has none for\n"); exit(1); }
		if (strpos($html, '<a title="Switch to this snapshot, keeping what the dataset holds now" role="button" tabindex="0" onclick="switchSnapshot(&quot;tank\\/data@daily&quot;)"><i class="fa fa-exchange"></i></a>') === false) { fwrite(STDERR, "a filesystem's snapshot does not offer Switch\n"); exit(1); }
		// An <a> without href never takes keyboard focus, so each click-only icon is a button.
		preg_match_all('#<a [^>]*onclick=[^>]*>#', $html, $icons);
		if (count($icons[0]) !== 8) { fwrite(STDERR, 'the snapshot row has '.count($icons[0])." click-only icons, not the fixture's 8\n"); exit(1); }
		if (count(preg_grep('#role="button" tabindex="0"#', $icons[0])) !== 8) { fwrite(STDERR, "a snapshot row icon cannot take keyboard focus\n"); exit(1); }
		if (strpos($html, 'id="zfsm-children"') !== false) { fwrite(STDERR, "snapshot popup offers child datasets the dataset does not have\n"); exit(1); }
		if (strpos($html, 'Kept as') !== false) { fwrite(STDERR, "snapshot popup has a Kept as column, or says it is off, with no schedule\n"); exit(1); }
		popup_styles($html, $docroot);
		break;

	// The newest snapshot of a Read Only dataset is marked (zfsmCopyBases), no other: the fixture's dataset is Read Only here, its
	// Sanoid snapshot the newest. One that could not be read marks none and says so.
	case 'snapshot_popup_newest':
	case 'snapshot_popup_newest_unread':
		$unread = $check === 'snapshot_popup_newest_unread';
		if ($unread) putenv('ZFSM_TEST_COPY_READ_FAIL=1');
		putenv('ZFSM_TEST_READONLY=on');
		putenv('ZFSM_TEST_SNAPSHOT_AUTO=1');
		putenv('ZFSM_TEST_NEWER=autosnap_2023-11-14_22:15:00_hourly');
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		$auto = 'autosnap_2023-11-14_22:15:00_hourly';
		$said = strpos($html, '<span id="zfsm-newest-unread" class="zfsm-status zfsm-error">Newest marks are off: they could not be read.</span>') !== false;
		if ($unread) {
			if (!$said || strpos($html, 'zfsm-badge" title="The newest') !== false || strpos($html, 'tank/data@'.$auto) === false) { fwrite(STDERR, "newest marks that could not be read are not said to be off, or one is marked\n"); exit(1); }
			break;
		}
		if ($said) { fwrite(STDERR, "newest marks that were read are said to be off\n"); exit(1); }
		if (strpos($html, '<td class="zfsm-snap-name" title="tank/data@'.$auto.'" data-text="'.$auto.'">'.$auto.'<span class="zfsm-badge" title="The newest snapshot of this Read Only dataset. If the dataset is a copy, the next copy into it builds on this snapshot.">newest</span></td>') === false) { fwrite(STDERR, "the newest snapshot of a Read Only dataset is not marked\n"); exit(1); }
		if (strpos($html, '<td class="zfsm-snap-name" title="tank/data@daily" data-text="daily">daily</td>') === false) { fwrite(STDERR, "an older snapshot of a Read Only dataset is marked\n"); exit(1); }
		break;

	// A note as the page prints it in the row, its Note cell and its Note action; one that could not be read turns notes off and says so.
	case 'snapshot_popup_notes':
	case 'snapshot_popup_notes_unread':
		$unread = $check === 'snapshot_popup_notes_unread';
		putenv('ZFSM_TEST_HOLDS=1');
		file_put_contents('/tmp/zfsm-notes', "tank/data@daily\t<b>Canary</b> & \"quoted\" 'note'\non a second line\n");
		putenv($unread ? 'ZFSM_TEST_NOTES_FAIL=1' : 'ZFSM_TEST_NOTES=/tmp/zfsm-notes');
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'tank/data@daily') === false) { fwrite(STDERR, "snapshot popup did not list the snapshot\n"); exit(1); }
		$note = '&lt;b&gt;Canary&lt;/b&gt; &amp; &quot;quoted&quot; &#039;note&#039;'."\n".'on a second line';
		if ($unread) {
			if (strpos($html, '<span id="zfsm-notes-unread" class="zfsm-status zfsm-error">Notes are off: they could not be read.</span>') === false) { fwrite(STDERR, "notes that could not be read are not said to be off\n"); exit(1); }
			if (strpos($html, 'onclick="noteSnapshot(') !== false || strpos($html, ' data-note="">') === false) { fwrite(STDERR, "notes that could not be read still offer a Note action, whose Save would remove the note\n"); exit(1); }
			break;
		}
		if (strpos($html, ' data-note="'.$note.'">') === false || strpos($html, '<td class="zfsm-snap-note" data-text="'.$note.'"><span title="'.$note.'">'.$note.'</span></td>') === false) { fwrite(STDERR, "the note is not in its row and Note cell, as text\n"); exit(1); }
		if (strpos($html, '<a title="Change or remove its note" role="button" tabindex="0" onclick="noteSnapshot(&quot;tank\\/data@daily&quot;, &quot;&lt;b&gt;Canary&lt;\\/b&gt; &amp; \\&quot;quoted\\&quot; &#039;note&#039;\\non a second line&quot;)"><i class="fa fa-sticky-note"></i></a>') === false) { fwrite(STDERR, "the Note action does not open on the note, line break and all, with the full note icon\n"); exit(1); }
		if (strpos($html, '<b>Canary') !== false || strpos($html, 'id="zfsm-notes-unread"') !== false) { fwrite(STDERR, "the note is printed as HTML, or notes are said to be off\n"); exit(1); }
		if (strpos($html, 'placeholder="Filter by name or note"') === false) { fwrite(STDERR, "the filter does not say it finds notes\n"); exit(1); }
		if (strpos($html, 'data-text="daily">daily<span class="zfsm-badge" title="1 hold">held</span></td>') === false || strpos($html, 'onclick="releaseSnapshot(&quot;tank\\/data@daily&quot;)"') === false) { fwrite(STDERR, "a held snapshot is not tagged with its one hold, or offers no Release\n"); exit(1); }
		break;

	// The Kept as column, from the schedule of the dataset whose snapshot is listed (include/ZFSMKeepShown.php); schedules.json that can't
	// be read turns it off and says so.
	case 'snapshot_popup_kept':
	case 'snapshot_popup_kept_unread':
		$unread = $check === 'snapshot_popup_kept_unread';
		$pool = '/tmp/zfsm-kept';
		@mkdir($pool);
		file_put_contents($pool.'/datasets', "tank\tfilesystem\ntank/data\tfilesystem\n");
		file_put_contents($pool.'/marks', "tank/data@daily\t7\t100\n");
		file_put_contents($pool.'/props', "tank/data@daily\tcreation\t1700000400\ntank/data@daily\tzfs.master:schedule\tsnapshots\n");
		putenv('ZFSM_TEST_REPL_DIR='.$pool);
		$schedules = '/boot/config/plugins/zfs.master/schedules.json';
		file_put_contents($schedules, $unread ? '{' : json_encode(array(array('id' => '0a1b2c3d', 'dataset' => 'tank/data', 'dest' => '', 'server' => '', 'every' => 'days', 'minute' => 0, 'hour' => 3, 'days' => range(0, 6), 'keep' => '10 7d'))));
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		ob_start();
		try {
			require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		} finally {
			$html = ob_get_clean();
			unlink($schedules);
		}
		$column = strpos($html, '<th>Kept as</th>') !== false;
		$said = strpos($html, '<span id="zfsm-kept-unread" class="zfsm-status zfsm-error">The Kept as column is off: what keeps each snapshot could not be read.</span>') !== false;
		if (strpos($html, 'data-snapshot="daily"') === false) { fwrite(STDERR, "snapshot popup did not list the snapshot\n"); exit(1); }
		if ($column === $unread || $said !== $unread) { fwrite(STDERR, $unread ? "rules that could not be read are not said to be, or leave the column\n" : "the Kept as column is missing, or said to be off\n"); exit(1); }
		$cell = '<span title=""></span></td><td class="zfsm-snap-kept" title="Snapshots to keep of the snapshot schedule of tank/data: the newest 10 and 7 daily" data-text="newest, daily">newest, daily</td><td class="num" data-text="2">';
		if (!$unread && strpos($html, $cell) === false) { fwrite(STDERR, "the row does not say, after its note, which rules keep the snapshot and whose they are\n"); exit(1); }
		break;

	// A parent dataset offers its children's snapshots; with them, each row browses its own dataset.
	case 'snapshot_popup_parent':
	case 'snapshot_popup_children':
	case 'snapshot_popup_excluded':
		@mkdir('/mnt/tank/.zfs/snapshot', 0755, true);
		@mkdir('/mnt/tank/data/.zfs/snapshot', 0755, true);
		putenv('ZFSM_TEST_MOUNT_ROOT=/mnt');
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank');
		if ($check !== 'snapshot_popup_parent') $_GET['children'] = '1';
		putenv('ZFSM_TEST_HOLDS='.($check === 'snapshot_popup_children' ? '2' : '0'));
		putenv('ZFSM_TEST_CALL_LOG=/tmp/zfsm-calls-'.$check);
		$cfg = '/boot/config/plugins/zfs.master/zfs.master.cfg';
		$saved_cfg = @file_get_contents($cfg);
		if ($check === 'snapshot_popup_excluded') file_put_contents($cfg, "[general]\nexclusion = \"tank/data\"\n");
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if ($saved_cfg === false) @unlink($cfg); else file_put_contents($cfg, $saved_cfg);
		if ($check === 'snapshot_popup_excluded') {
			// Hidden from the main list, so hidden here: tank/vol still makes tank a parent.
			if (strpos($html, 'tank/data@daily') !== false || strpos($html, '1 snapshot in 1 dataset · ') === false) { fwrite(STDERR, "an excluded child dataset's snapshots were listed\n"); exit(1); }
			if (strpos($html, '<input type="checkbox" id="zfsm-children" checked>') === false) { fwrite(STDERR, "snapshot popup lost its Include child datasets box\n"); exit(1); }
			break;
		}
		$children = $check === 'snapshot_popup_children';
		if (strpos($html, 'tank@root') === false || (strpos($html, 'tank/data@daily') !== false) !== $children) { fwrite(STDERR, "snapshot popup listed the wrong datasets' snapshots\n"); exit(1); }
		if (strpos($html, '<input type="checkbox" id="zfsm-children"'.($children ? ' checked' : '').'>') === false) { fwrite(STDERR, "snapshot popup lost its Include child datasets box\n"); exit(1); }
		if (!$children) break;
		if (strpos($html, '2 snapshots in 2 datasets · ') === false) { fwrite(STDERR, "snapshot popup header did not count the datasets\n"); exit(1); }
		if (strpos($html, 'data-snapshot="tank/data@daily"') === false || strpos($html, 'placeholder="Filter by dataset, name or note"') === false) { fwrite(STDERR, "the filter does not match dataset names\n"); exit(1); }
		if (strpos($html, '<td class="zfsm-snap-name" title="tank@root" data-text="tank@root">root</td>') === false
			|| strpos($html, '<td class="zfsm-snap-name" title="tank/data@daily" data-text="tank/data@daily"><span class="zfsm-ds">data@</span>daily<span class="zfsm-badge" title="2 holds">held</span></td>') === false) {
			fwrite(STDERR, "with child datasets, a row does not show its name from the opened dataset, or a held one its holds\n"); exit(1);
		}
		if (strpos($html, 'onclick="releaseSnapshot(&quot;tank\\/data@daily&quot;)"') === false || strpos($html, 'onclick="releaseSnapshot(&quot;tank@root&quot;)"') !== false) { fwrite(STDERR, "Release is not offered on the held snapshot alone\n"); exit(1); }
		foreach (array('%2Fmnt%2Ftank%2F.zfs%2Fsnapshot%2Froot', '%2Fmnt%2Ftank%2Fdata%2F.zfs%2Fsnapshot%2Fdaily') as $dir) {
			if (strpos($html, 'href="/Main/Browse?dir='.$dir.'"') === false) { fwrite(STDERR, "a child dataset's snapshot does not browse its own dataset\n"); exit(1); }
		}
		// One read for every dataset's browse and changes, not two per dataset.
		$calls = (string)@file_get_contents('/tmp/zfsm-calls-'.$check);
		if (substr_count($calls, 'mounted,mountpoint') !== 1 || preg_match('/^get .* (mounted|mountpoint) /m', $calls)) { fwrite(STDERR, "the child list read access per dataset:\n$calls\n"); exit(1); }
		break;

	// Mount details that could not be read: no icons, and a note saying why, alone or with the children.
	case 'snapshot_popup_unread':
	case 'snapshot_popup_children_unread':
		$children = $check === 'snapshot_popup_children_unread';
		@mkdir('/mnt/tank/.zfs/snapshot', 0755, true);
		@mkdir('/mnt/tank/data/.zfs/snapshot', 0755, true);
		putenv('ZFSM_TEST_MOUNT_ROOT=/mnt');
		putenv('ZFSM_TEST_GET_FAIL='.($children ? 'tank' : 'tank/data'));
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = $children ? array('zpool' => 'tank', 'zdataset' => 'tank', 'children' => '1') : array('zpool' => 'tank', 'zdataset' => 'tank/data');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'tank/data@daily') === false) { fwrite(STDERR, "snapshot popup did not list the snapshot\n"); exit(1); }
		if (strpos($html, 'Browse files in this snapshot') !== false || strpos($html, 'onclick="diffSnapshot(') !== false) { fwrite(STDERR, "unread mount details still offered browse or changes\n"); exit(1); }
		if (strpos($html, 'id="zfsm-access-unread"') === false) { fwrite(STDERR, "unread mount details hid the icons without saying why\n"); exit(1); }
		// Whether it is a volume is unread too: Preview and Switch stay, and each refuses a volume.
		if (strpos($html, 'onclick="previewSnapshot(&quot;tank\\/data@daily&quot;, '.($children ? 'true' : 'false').')"') === false) { fwrite(STDERR, "unread mount details hid Preview, or its child datasets box\n"); exit(1); }
		if (strpos($html, 'onclick="switchSnapshot(&quot;tank\\/data@daily&quot;)"') === false) { fwrite(STDERR, "unread mount details hid Switch\n"); exit(1); }
		break;

	// A volume has nothing to browse, diff, preview or switch to, and nothing unread (zfs gives its mounted as -): opened alone or below a parent.
	case 'snapshot_popup_volume':
	case 'snapshot_popup_children_volume':
		$children = $check === 'snapshot_popup_children_volume';
		@mkdir('/mnt/tank/.zfs/snapshot', 0755, true);
		@mkdir('/mnt/tank/data/.zfs/snapshot', 0755, true);
		putenv('ZFSM_TEST_MOUNT_ROOT=/mnt');
		putenv('ZFSM_TEST_VOLUME_SNAPSHOT=1');
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = $children ? array('zpool' => 'tank', 'zdataset' => 'tank', 'children' => '1') : array('zpool' => 'tank', 'zdataset' => 'tank/vol');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'value="tank/vol@daily"') === false) { fwrite(STDERR, "snapshot popup did not list the volume's snapshot\n"); exit(1); }
		if (strpos($html, 'id="zfsm-access-unread"') !== false) { fwrite(STDERR, "a volume's mount details are said to be unread\n"); exit(1); }
		if (strpos($html, 'previewSnapshot(&quot;tank\\/vol@daily&quot;') !== false || strpos($html, 'diffSnapshot(&quot;tank\\/vol@daily&quot;') !== false) { fwrite(STDERR, "a volume's snapshot offers Preview or its changes\n"); exit(1); }
		if (strpos($html, 'switchSnapshot(&quot;tank\\/vol@daily&quot;') !== false) { fwrite(STDERR, "a volume's snapshot offers Switch\n"); exit(1); }
		if (!$children) break;
		// tank has tank/data below it to include; tank/data has none.
		foreach (array('tank@root' => 'true', 'tank\\/data@daily' => 'false') as $name => $below) {
			if (strpos($html, 'onclick="previewSnapshot(&quot;'.$name.'&quot;, '.$below.')"') === false) { fwrite(STDERR, "$name does not offer Preview with its child datasets box $below\n"); exit(1); }
			if (strpos($html, 'onclick="switchSnapshot(&quot;'.$name.'&quot;)"') === false) { fwrite(STDERR, "$name does not offer Switch\n"); exit(1); }
		}
		break;

	// Both icons need the dataset mounted with a .zfs folder; Unraid's file browser also needs /mnt or /boot.
	case 'snapshot_popup_unmounted':
	case 'snapshot_popup_elsewhere':
		@mkdir('/mnt/tank/data/.zfs/snapshot', 0755, true);
		@mkdir('/srv/data/.zfs/snapshot', 0755, true);
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		putenv($check === 'snapshot_popup_unmounted' ? 'ZFSM_TEST_MOUNTED=no' : 'ZFSM_TEST_DATASET_MOUNT=/srv/data');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'tank/data@daily') === false) { fwrite(STDERR, "snapshot popup did not list the snapshot\n"); exit(1); }
		if (strpos($html, 'Browse files in this snapshot') !== false) { fwrite(STDERR, "snapshot row offers a file browser path Unraid cannot open\n"); exit(1); }
		if ((strpos($html, 'onclick="diffSnapshot(') !== false) !== ($check === 'snapshot_popup_elsewhere')) { fwrite(STDERR, "snapshot row offers changes only when the dataset is mounted\n"); exit(1); }
		break;

	case 'snapshot_popup_automatic':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		putenv('ZFSM_TEST_SNAPSHOT_AUTO=1');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'data-snapshot="autosnap_2023-11-14_22:15:00_hourly" data-automatic="1"') === false) { fwrite(STDERR, "a Sanoid snapshot is not marked automatic\n"); exit(1); }
		if (strpos($html, 'id="zfsm-automatic"') === false) { fwrite(STDERR, "snapshot popup does not offer to filter by its Sanoid snapshot\n"); exit(1); }
		break;

	case 'snapshot_popup_stuck_zfs':
	case 'snapshot_popup_stubborn_zfs':
	case 'snapshot_popup_held_zfs':
		// A zfs that never answers must not hold the popup open: its reads share the limit, and running out reads as a failed read.
		// The stubborn one also ignores TERM, so it ends by KILL.
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		$GLOBALS['zfsm_popup_read_seconds'] = 2;
		putenv('ZFSM_TEST_LIST_HANG='.(array('snapshot_popup_stubborn_zfs' => 'stubborn', 'snapshot_popup_held_zfs' => 'held')[$check] ?? '1'));
		$began = microtime(true);
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		$took = microtime(true) - $began;
		if ($took > 10) { fwrite(STDERR, sprintf("snapshot popup with a stuck zfs took %.1f s\n", $took)); exit(1); }
		if (strpos($html, 'Listing the snapshots took too long') === false || strpos($html, 'Snapshots could not be listed') === false) { fwrite(STDERR, "snapshot popup with a stuck zfs did not say why nothing is listed\n"); exit(1); }
		if (strpos($html, 'id="zfsm-children"') !== false) { fwrite(STDERR, "snapshot popup offered children it could not read\n"); exit(1); }
		break;

	case 'snapshot_popup_failed':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank', 'zdataset' => 'tank/data');
		putenv('ZFSM_TEST_DATASET_SNAPSHOTS_FAIL=1');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php';
		$html = ob_get_clean();
		if (strpos($html, 'simulated dataset snapshot failure') === false) { fwrite(STDERR, "snapshot popup did not show the listing error\n"); exit(1); }
		if (strpos($html, 'Snapshots could not be listed') === false || strpos($html, '0 snapshots') !== false) { fwrite(STDERR, "snapshot popup header claims a count after a failed listing\n"); exit(1); }
		if (strpos($html, 'id="zfsm-snap-filter"') !== false) { fwrite(STDERR, "snapshot popup offers a filter with nothing listed\n"); exit(1); }
		break;

	// Unraid's own my_scale still gives the answers zfsmSize and frontend/ZFSMSize.js are checked against.
	case 'unraid_sizes':
		require_once $docroot.'/webGui/include/Helpers.php';
		// Unraid's pages define _() for translations; my_scale calls it for the B.
		if (!function_exists('_')) { function _($text) { return $text; } }
		foreach (json_decode(file_get_contents(__DIR__.'/fixtures/unraid_sizes.json'), true) as $c) {
			$display = array('scale' => $c['scale'], 'number' => $c['number']);
			$unit = '';
			$number = my_scale($c['bytes'], $unit, $c['decimals']);
			$text = $unit === '' ? $number : $number.' '.$unit;
			if ($text !== $c['text']) { fwrite(STDERR, "this Unraid's my_scale gives '$text' for {$c['bytes']} B (decimals ".var_export($c['decimals'], true).", scale {$c['scale']}), not '{$c['text']}'\n"); exit(1); }
		}
		break;

	// Which Unraid imports the pool, from the features zpool get all reports: block_cloning first, then ZFSM_TEST_FEATURES.
	case 'pool_info_popup':
	case 'pool_info_popup_read_only':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank');
		$read_only = $check === 'pool_info_popup_read_only';
		putenv('ZFSM_TEST_FEATURES='.($read_only ? 'zilsaxattr=active fast_dedup=enabled head_errlog=disabled' : 'head_errlog=active zilsaxattr=active fast_dedup=enabled'));
		putenv('ZFSM_TEST_BCLONE=active');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMPoolInfo.php';
		$html = ob_get_clean();
		$older = $read_only ? 'Can import it read-only only (zpool import -o readonly=on)' : 'Can&#039;t import it';
		if (strpos($html, '<dd id="zfsm-read-write">Unraid 7.0 and later</dd>') === false || strpos($html, '<dd id="zfsm-older">'.$older.'</dd>') === false) { fwrite(STDERR, "pool info popup gave the wrong Unraid\n"); exit(1); }
		// Grouped in use, enabled, then off; in each, those older Unraid can't import first.
		preg_match_all('#<tr data-feature="([a-z_]+)"><td class="zfsm-feature">\1</td><td class="zfsm-needs">#', $html, $rows);
		$expected = $read_only ? array('block_cloning', 'zilsaxattr', 'fast_dedup', 'head_errlog') : array('head_errlog', 'block_cloning', 'zilsaxattr', 'fast_dedup');
		if ($rows[1] !== $expected) { fwrite(STDERR, 'pool info popup listed '.implode(' ', $rows[1])."\n"); exit(1); }
		if (strpos($html, '<td class="zfsm-feature">fast_dedup</td><td class="zfsm-needs">Unraid 7.1, older read-only</td><td>Deduplicated writes to a new dedup table</td>') === false) { fwrite(STDERR, "pool info popup lost a feature's Unraid or reason\n"); exit(1); }
		$upgrade = '<dd id="zfsm-after-upgrade">Unraid 7.0 and later. Older Unraid: Can&#039;t import it. Upgrade Pool puts head_errlog in use</dd>';
		$off = '<tbody data-group="off"><tr class="zfsm-group"><th colspan="3">Off: Unraid&#039;s Upgrade Pool would turn these on</th></tr>';
		$at_once = '<td class="zfsm-feature">head_errlog</td><td class="zfsm-needs">Unraid 7.0, older can&#039;t import</td><td>In use as soon as Upgrade Pool runs</td>';
		if ($read_only !== (strpos($html, $upgrade) !== false && strpos($html, $off) !== false && strpos($html, $at_once) !== false)) { fwrite(STDERR, "pool info popup got what Upgrade Pool would do wrong\n"); exit(1); }
		if (!$read_only && strpos($html, 'id="zfsm-after-upgrade"') !== false) { fwrite(STDERR, "pool info popup warns about an Upgrade Pool that changes nothing\n"); exit(1); }
		// Answer first: what would raise it, then every feature folded away.
		preg_match_all('#<tr data-raise="([a-z_]+)">#', $html, $raise);
		if ($raise[1] !== array('fast_dedup') || strpos($html, '<tr data-raise="fast_dedup"><td class="zfsm-needs">Unraid 7.1</td><td>Deduplicated writes to a new dedup table</td></tr>') === false) { fwrite(STDERR, 'pool info popup said '.implode(' ', $raise[1])." would raise the answer\n"); exit(1); }
		if (strpos($html, '<details class="zfsm-all"><summary>All 4 features</summary>') === false) { fwrite(STDERR, "pool info popup lost its folded feature list\n"); exit(1); }
		popup_styles($html, $docroot);
		break;

	// The pool's compatibility setting limits what Upgrade Pool turns on, and a set that can't be read is said so.
	case 'pool_info_popup_compat':
	case 'pool_info_popup_compat_unread':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank');
		$sets = sys_get_temp_dir().'/zfsm-compat-sets';
		@mkdir($sets, 0700, true);
		file_put_contents($sets.'/grub2', "block_cloning zilsaxattr\n");
		$GLOBALS['zfsm_compatibility_dirs'] = array($sets);
		$set = $check === 'pool_info_popup_compat' ? 'grub2' : 'nosuchset';
		putenv('ZFSM_TEST_FEATURES=compatibility='.$set.' zilsaxattr=active head_errlog=disabled');
		putenv('ZFSM_TEST_BCLONE=enabled');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMPoolInfo.php';
		$html = ob_get_clean();
		$said = $check === 'pool_info_popup_compat' ? 'No change: the pool&#039;s compatibility setting (grub2) limits what it turns on' : 'Unknown: the pool&#039;s compatibility set (nosuchset) could not be read';
		if (strpos($html, '<dd id="zfsm-after-upgrade">'.$said.'</dd>') === false) { fwrite(STDERR, "pool info popup misread the pool's compatibility setting\n"); exit(1); }
		if (strpos($html, 'data-group="off"') !== false) { fwrite(STDERR, "pool info popup lists features Upgrade Pool won't turn on\n"); exit(1); }
		break;

	// Upgrade Pool would turn on a feature newer than the plugin's list: no claim about after it, and the feature is listed.
	case 'pool_info_popup_unknown_upgrade':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank');
		putenv('ZFSM_TEST_FEATURES=zilsaxattr=active future_off=disabled');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMPoolInfo.php';
		$html = ob_get_clean();
		if (strpos($html, '<dd id="zfsm-after-upgrade">Unknown: Upgrade Pool would turn on future_off, which this plugin&#039;s list doesn&#039;t know</dd>') === false) { fwrite(STDERR, "pool info popup claimed to know what Upgrade Pool does with an unknown feature\n"); exit(1); }
		if (strpos($html, '<tr data-feature="future_off"><td class="zfsm-feature">future_off</td><td class="zfsm-needs">Not in this plugin&#039;s list</td><td>Unknown</td></tr>') === false) { fwrite(STDERR, "pool info popup left out the unknown feature Upgrade Pool turns on\n"); exit(1); }
		break;

	case 'pool_info_popup_failed':
	case 'pool_info_popup_bad_name':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => $check === 'pool_info_popup_bad_name' ? '-H' : 'tank');
		putenv('ZFSM_TEST_BCLONE=fail');
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMPoolInfo.php';
		$html = ob_get_clean();
		$said = $check === 'pool_info_popup_bad_name' ? 'Not a pool name' : 'The pool&#039;s features could not be read';
		if (strpos($html, '<p class="zfsm-error" id="zfsm-compat-error">'.$said.'</p>') === false) { fwrite(STDERR, "pool info popup did not say why it has no answer\n"); exit(1); }
		if (strpos($html, 'id="zfsm-read-write"') !== false || strpos($html, 'id="zfsm-features"') !== false) { fwrite(STDERR, "pool info popup answered without the features\n"); exit(1); }
		break;

	case 'pool_info_popup_stuck_zpool':
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET = array('zpool' => 'tank');
		$GLOBALS['zfsm_popup_read_seconds'] = 2;
		putenv('ZFSM_TEST_FEATURES=hang');
		$began = microtime(true);
		ob_start();
		require $docroot.'/plugins/zfs.master/frontend/ZFSMPoolInfo.php';
		$html = ob_get_clean();
		$took = microtime(true) - $began;
		if ($took > 10) { fwrite(STDERR, sprintf("pool info popup with a stuck zpool took %.1f s\n", $took)); exit(1); }
		if (strpos($html, 'Reading the pool&#039;s features took too long') === false) { fwrite(STDERR, "pool info popup with a stuck zpool did not say why\n"); exit(1); }
		break;

	default:
		exit(2);
}

$GLOBALS['zfsm_check_finished'] = true;
if ($GLOBALS['zfsm_problems']) {
	fwrite(STDERR, implode("\n", $GLOBALS['zfsm_problems'])."\n");
	exit(1);
}
