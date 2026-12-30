<?php

define('__ROOT__', dirname(dirname(__FILE__)));

require_once __ROOT__."/include/ZFSMBase.php";
require_once __ROOT__."/include/ZFSMError.php";
require_once __ROOT__."/include/ZFSMHelpers.php";
require_once __ROOT__."/include/ZFSMImpact.php";
require_once __ROOT__."/include/ZFSMSnapshotFiles.php";
require_once __ROOT__."/include/ZFSMSnapshotNotes.php";
require_once __ROOT__."/include/ZFSMAlerts.php";
require_once __ROOT__."/include/ZFSMJobs.php";
require_once __ROOT__."/include/ZFSMRewrite.php";
require_once __ROOT__."/include/ZFSMKeys.php";
require_once __ROOT__."/include/ZFSMReplicaPlan.php";
require_once __ROOT__."/include/ZFSMReplicaClone.php";
require_once __ROOT__."/include/ZFSMReplicate.php";
require_once __ROOT__."/include/ZFSMKeep.php";
require_once __ROOT__."/include/ZFSMReplicaServe.php";
require_once __ROOT__."/include/ZFSMReplicaRemote.php";
require_once __ROOT__."/include/ZFSMReplicaLists.php";
require_once __ROOT__."/include/ZFSMReplicaHost.php";
require_once __ROOT__."/include/ZFSMReplicaTarget.php";
require_once __ROOT__."/include/ZFSMSchedule.php";
require_once __ROOT__."/include/ZFSMFeatures.php";
require_once __ROOT__."/include/ZFSMInstallLock.php";
$unraid_helpers = '/usr/local/emhttp/webGui/include/Helpers.php';
$unraid_publish = '/usr/local/emhttp/webGui/include/publish.php';
if (is_file($unraid_helpers)) require_once $unraid_helpers;
if (is_file($unraid_publish)) require_once $unraid_publish;

function buildArrayRet() {
	return array('succeeded' => array(), 'failed' => array());
}

function zfsmFailure($subject, $message) {
	$ret = buildArrayRet();
	$ret['failed'][$subject] = $message;
	return $ret;
}

function zfsmValidSnapshotName($name) {
	if (!is_string($name) || substr_count($name, '@') !== 1) return false;
	list($dataset, $snapshot) = explode('@', $name, 2);
	return zfsmValidDatasetName($dataset) && zfsmValidSnapshotPart($snapshot, $dataset);
}

function zfsmValidBookmarkName($name) {
	return is_string($name) && substr_count($name, '#') === 1 && zfsmValidSnapshotName(str_replace('#', '@', $name));
}

function zfsmDatasetExists($name, $types = 'filesystem,volume') {
	if (!zfsmValidDatasetName($name)) return false;
	$result = runProcess('zfs', array('list', '-H', '-o', 'name', '-t', $types, $name));
	return ($result['code'] ?? 1) === 0 && ($result['output'] ?? '') === $name;
}

// True when ZFS says it does not exist, false when it does, null when the read failed.
function zfsmDatasetMissing($name) {
	if (!zfsmValidDatasetName($name)) return null;
	$result = runProcess('zfs', array('list', '-H', '-o', 'name', $name));
	if (($result['code'] ?? 1) === 0) return false;
	return zfsmDatasetMissingSaid($result['output'] ?? '') ? true : null;
}

// True when ZFS says it does not exist in a pool imported now; one in a pool not imported, or not read, may be there.
function zfsmDatasetGone($name) {
	return zfsmDatasetMissing($name) === true && zfsmDatasetMissing(strtok($name, '/')) === false;
}

// After zfs rename failed: whether it moved $from to $to all the same, as 2.0 and 2.1 fail one they can't mount or share there; null when
// that can't be told. $missing reads a name as zfsmDatasetMissing does: here, or where a copy lives.
function zfsmRenameLanded($from, $to, $missing = 'zfsmDatasetMissing') {
	$gone = $missing($from);
	if ($gone !== true) return $gone === false ? false : null;
	// zfs says the same of one in a pool not imported now.
	return $missing(strtok($from, '/')) === false && $missing($to) === false ? true : null;
}

// Whether a failed zfs command's output says its dataset does not exist. Only the closing diagnostic counts: a name may itself contain the words.
function zfsmDatasetMissingSaid($output) {
	return preg_match('/: dataset does not exist\s*\z/', (string)$output) === 1;
}

function zfsmSnapshotExists($name) {
	if (!zfsmValidSnapshotName($name)) return false;
	$result = runProcess('zfs', array('list', '-H', '-o', 'name', '-t', 'snapshot', $name));
	return ($result['code'] ?? 1) === 0 && ($result['output'] ?? '') === $name;
}

function zfsmDatasetColumns() {
	return array('name', 'type', 'used', 'available', 'referenced', 'encryption', 'keystatus', 'mountpoint', 'compression', 'compressratio', 'usedbysnapshots', 'quota', 'recordsize', 'atime', 'xattr', 'primarycache', 'readonly', 'casesensitivity', 'sync', 'creation', 'origin', 'volblocksize', ZFSM_PREVIEW_MARK, ZFSM_SWITCH_MARK);
}

function zfsmSnapshotColumns() {
	return array('name', 'used', 'referenced', 'written', 'defer_destroy', 'userrefs', 'creation');
}

function zfsmNormalizeProperty($property, $value) {
	if ($value === '-') {
		if ($property === 'keystatus' || $property === 'mountpoint') return 'none';
		return null;
	}
	if ($property === 'quota' && $value === 'none') return 0;
	// `zfs list -p` prints 1.16, without the x of the human output.
	if ($property === 'compressratio') return preg_match('/^([0-9]+(?:\.[0-9]+)?)x?$/D', $value, $match) ? (int)round(((float)$match[1]) * 100) : 0;
	$numeric = array('used', 'available', 'referenced', 'usedbysnapshots', 'quota', 'recordsize', 'creation', 'volblocksize', 'written', 'userrefs');
	return in_array($property, $numeric, true) && is_numeric($value) ? (int)$value : $value;
}

function zfsmParseTable($output, $columns) {
	$rows = array();
	foreach (zfsmLines($output) as $line) {
		$parts = explode("\t", $line);
		if (count($parts) !== count($columns)) continue;
		$row = array();
		foreach ($columns as $index => $property) {
			$value = zfsmNormalizeProperty($property, $parts[$index]);
			if ($value !== null) $row[$property] = $value;
		}
		$rows[] = $row;
	}
	return $rows;
}

// A Lua %-escape as regex: a class such as %d, or the character itself; null for %b, %f and %1, which have no equivalent.
function zfsmLuaEscape($next, $in_set) {
	$classes = array('a' => 'alpha', 'c' => 'cntrl', 'd' => 'digit', 'l' => 'lower', 'p' => 'punct', 's' => 'space', 'u' => 'upper', 'w' => 'alnum', 'x' => 'xdigit');
	$class = $classes[strtolower($next)] ?? null;
	if ($class === null) return ctype_alnum($next) ? null : preg_quote($next, "\x01");
	$posix = '[:'.(ctype_upper($next) ? '^' : '').$class.':]';
	return $in_set ? $posix : '['.$posix.']';
}

// One Lua pattern character outside a %-escape as regex, tracking whether it is in a [set] and whether a - after it repeats it.
function zfsmLuaChar($char, &$in_set, &$repeatable) {
	if ($in_set) {
		if ($char === ']') {
			$in_set = false;
			$repeatable = true;
		}
		return $char === '\\' ? '\\\\' : $char;
	}
	if ($char === '[') {
		$in_set = true;
		return $char;
	}
	if ($char === '-') {
		$piece = $repeatable ? '*?' : '\\-'; // Lua's lazy repeat
		$repeatable = false;
		return $piece;
	}
	$repeatable = strpos('()^$*+?', $char) === false;
	return $repeatable && strpos('\\|{}', $char) !== false ? '\\'.$char : $char;
}

// A saved pattern with '%' is Lua, the original format ('%' is not valid in a ZFS name). Anything else is a regex.
function zfsmExclusionToRegex($pattern) {
	if (strpos($pattern, '%') === false) return "\x01".$pattern."\x01i";
	$regex = '';
	$in_set = false;
	$repeatable = false;
	$length = strlen($pattern);
	for ($i = 0; $i < $length; $i++) {
		if ($pattern[$i] !== '%') {
			$regex .= zfsmLuaChar($pattern[$i], $in_set, $repeatable);
			continue;
		}
		if (++$i >= $length) return null;
		$piece = zfsmLuaEscape($pattern[$i], $in_set);
		if ($piece === null) return null;
		$regex .= $piece;
		$repeatable = !$in_set;
	}
	return "\x01".$regex."\x01";
}

function zfsmExclusionIsValid($pattern) {
	if (!is_string($pattern) || trim($pattern) === '') return true;
	$regex = zfsmExclusionToRegex($pattern);
	return $regex !== null && @preg_match($regex, '') !== false;
}

function zfsmMatchesExclusion($name, $pattern) {
	if (!is_string($pattern) || trim($pattern) === '' || !zfsmExclusionIsValid($pattern)) return false;
	return preg_match(zfsmExclusionToRegex($pattern), $name) === 1;
}

function zfsmLoadUserProperties($dataset_root, &$datasets) {
	$result = runProcess('zfs', array('get', '-H', '-p', '-r', '-t', 'filesystem,volume', '-o', 'name,property,value,source', 'all', $dataset_root));
	if (($result['code'] ?? 1) !== 0) return;
	foreach (zfsmLines($result['output'] ?? '') as $line) {
		$parts = explode("\t", $line, 4);
		if (count($parts) < 3 || strpos($parts[1], ':') === false || !isset($datasets[$parts[0]])) continue;
		$datasets[$parts[0]][$parts[1]] = $parts[2];
	}
}

function zfsmBuildDatasetNode($name, $datasets, $children) {
	$node = $datasets[$name];
	$node['child'] = array();
	foreach ($children[$name] ?? array() as $child_name) $node['child'][$child_name] = zfsmBuildDatasetNode($child_name, $datasets, $children);
	ksort($node['child']);
	return $node;
}

function zfsmEmptyDatasetTree($pool, $error = '') {
	$tree = array('name' => $pool, 'type' => 'filesystem', 'mountpoint' => 'none', 'child' => array(), 'directories' => array(), 'snapshots' => array(), 'total_snapshots' => 0);
	if ($error !== '') $tree['_error'] = $error;
	return $tree;
}

// Dates in the user's Unraid display format, through Unraid's own my_time().
function zfsmTime($epoch) {
	global $display;
	if (!is_array($display ?? null) && function_exists('parse_plugin_cfg')) $display = parse_plugin_cfg('dynamix', true)['display'] ?? array();
	$text = function_exists('my_time') && !empty($display['date']) ? my_time((int)$epoch) : '';
	return is_string($text) && $text !== '' ? $text : date('Y-m-d H:i', (int)$epoch);
}

function zfsmAddTimeText(&$dataset) {
	if (isset($dataset['creation'])) $dataset['creation_text'] = zfsmTime($dataset['creation']);
	foreach ($dataset['snapshots'] ?? array() as $index => $snapshot) {
		if (isset($snapshot['creation'])) $dataset['snapshots'][$index]['creation_text'] = zfsmTime($snapshot['creation']);
	}
	foreach ($dataset['child'] ?? array() as $name => $child) {
		zfsmAddTimeText($child);
		$dataset['child'][$name] = $child;
	}
}

// Whether the exclusion pattern hides a dataset: it matches the dataset or one above it.
function zfsmDatasetExcluded($name, $exclusion_pattern) {
	$parts = explode('/', (string)$name);
	for ($depth = 1; $depth <= count($parts); $depth++) {
		if (zfsmMatchesExclusion(implode('/', array_slice($parts, 0, $depth)), $exclusion_pattern)) return true;
	}
	return false;
}

// The datasets of a zfs list, less any the exclusion pattern hides.
function zfsmIncludedDatasets($rows, $exclusion_pattern) {
	$datasets = array();
	foreach ($rows as $row) {
		$name = $row['name'] ?? '';
		if (zfsmDatasetExcluded($name, $exclusion_pattern)) continue;
		$row['child'] = array();
		$row['directories'] = array();
		$row['snapshots'] = array();
		$datasets[$name] = $row;
	}
	return $datasets;
}

// Files each snapshot under its dataset and returns how many there were; a failed list is noted on the pool root.
function zfsmAttachSnapshots($pool, &$datasets) {
	$columns = zfsmSnapshotColumns();
	$result = runProcess('zfs', array('list', '-H', '-p', '-r', '-t', 'snapshot', '-o', implode(',', $columns), $pool));
	if (($result['code'] ?? 1) !== 0) {
		$error = zfsmCommandError($result, 'Unable to list snapshots');
		zfsmLog('ZFS Master NG snapshot inventory failed for '.$pool.': '.$error);
		$datasets[$pool]['_snapshot_error'] = $error;
		return 0;
	}
	$total = 0;
	foreach (zfsmParseTable($result['output'], $columns) as $snapshot) {
		$dataset_name = explode('@', $snapshot['name'] ?? '', 2)[0];
		if (!isset($datasets[$dataset_name])) continue;
		$datasets[$dataset_name]['snapshots'][] = $snapshot;
		$total++;
	}
	return $total;
}

function zfsmDatasetChildren($datasets, $pool) {
	$children = array();
	foreach (array_keys($datasets) as $name) {
		if ($name === $pool || strpos($name, '/') === false) continue;
		$parent = substr($name, 0, strrpos($name, '/'));
		if (isset($datasets[$parent])) $children[$parent][] = $name;
	}
	return $children;
}

function zfsmLoadPoolTree($pool, $include_snapshots, $exclusion_pattern, $extended) {
	if (!zfsmValidPoolName($pool)) return zfsmEmptyDatasetTree($pool, 'Invalid pool name');
	$columns = zfsmDatasetColumns();
	$result = runProcess('zfs', array('list', '-H', '-p', '-r', '-t', 'filesystem,volume', '-o', implode(',', $columns), $pool));
	if (($result['code'] ?? 1) !== 0) {
		$error = zfsmCommandError($result, 'Unable to list datasets');
		zfsmLog('ZFS Master NG dataset inventory failed for '.$pool.': '.$error);
		return zfsmEmptyDatasetTree($pool, $error);
	}

	$datasets = zfsmIncludedDatasets(zfsmParseTable($result['output'], $columns), $exclusion_pattern);
	if (!isset($datasets[$pool])) return zfsmEmptyDatasetTree($pool, 'Pool root dataset was not returned by zfs list');
	if ((int)$extended === 1) zfsmLoadUserProperties($pool, $datasets);
	// After the user properties, which bring an inherited mark back.
	zfsmPreviewOwnMarks($datasets);

	$total_snapshots = $include_snapshots ? zfsmAttachSnapshots($pool, $datasets) : 0;
	$tree = zfsmBuildDatasetNode($pool, $datasets, zfsmDatasetChildren($datasets, $pool));
	$tree['total_snapshots'] = $total_snapshots;
	return sortDatasetArray($tree);
}

// The real path of a dataset's mountpoint to list; null for none, legacy, / and anything that isn't a directory.
function zfsmListableMountpoint($path) {
	if (!is_string($path) || $path === '' || $path === 'none' || $path === 'legacy' || $path[0] !== '/' || !is_dir($path)) return null;
	$real_path = realpath($path);
	return $real_path === false || $real_path === '/' ? null : $real_path;
}

function listDirectories($path, $childs, $zexc_pattern) {
	$real_path = zfsmListableMountpoint($path);
	if ($real_path === null) return array();
	$remove = array($real_path.'/..', $real_path.'/.');
	foreach (is_array($childs) ? $childs : array() as $child) if (isset($child['mountpoint']) && is_string($child['mountpoint'])) $remove[] = rtrim($child['mountpoint'], '/');
	$dirs = glob(rtrim($real_path, '/').'/{,.}*', GLOB_ONLYDIR | GLOB_BRACE);
	if (!is_array($dirs)) return array();
	$dirs = array_values(array_unique(array_diff($dirs, $remove)));
	if ($zexc_pattern !== '') $dirs = array_values(array_filter($dirs, function($dir) use ($zexc_pattern) { return !zfsmMatchesExclusion($dir, $zexc_pattern); }));
	sort($dirs, SORT_NATURAL | SORT_FLAG_CASE);
	return $dirs;
}

// A value the settings reader would not give back as written: Unraid 6.12+ decodes entities and strips tags first,
// PHP expands ${NAME}, a carriage return may not survive, and a quote or leading # in a value with line breaks splits it.
function zfsmConfigValueUnsafe($value) {
	if (strpos($value, '${') !== false || strpbrk($value, "<\r") !== false) return true;
	if (preg_match('/&(#[0-9]+|#x[0-9a-f]+|[a-z][a-z0-9]*);/i', $value)) return true;
	return strpos($value, "\n") !== false && (strpos($value, '"') !== false || preg_match('/^#/m', $value));
}

// Newlines stay: directory_listing holds one dataset per line inside its quotes. Null when a value can't be saved safely.
function zfsmConfigText($array) {
	$content = '';
	foreach ($array as $key => $elem) {
		if (!is_array($elem)) continue;
		$content .= '['.$key."]\n";
		foreach ($elem as $key2 => $elem2) {
			$values = is_array($elem2) ? $elem2 : array($elem2);
			foreach ($values as $value) {
				$value = (string)$value;
				if (zfsmConfigValueUnsafe($value)) return null;
				$value = str_replace(array('\\', '"'), array('\\\\', '\\"'), $value);
				$content .= $key2.(is_array($elem2) ? '[]' : '').' = "'.$value."\"\n";
			}
		}
	}
	return $content;
}

// A short write on a full flash drive must leave the old file in place.
function zfsmWriteFileAtomic($path, $content) {
	$temp = $path.'.tmp'.getmypid();
	$handle = @fopen($temp, 'wb');
	if ($handle === false) return false;
	$written = @fwrite($handle, $content);
	$flushed = @fflush($handle);
	$closed = @fclose($handle);
	if ($written === strlen($content) && $flushed && $closed && @rename($temp, $path)) return true;
	@unlink($temp);
	return false;
}

function saveConfig($array) {
	$text = zfsmConfigText($array);
	return $text !== null && zfsmWriteFileAtomic('/boot/config/plugins/zfs.master/zfs.master.cfg', $text);
}

function zfsmSaveDirectoryListing($config, $zdataset) {
	if (zfsmConfigText($config) === null) return zfsmFailure($zdataset, 'A ZFS Master setting holds text that cannot be saved safely: <, an HTML entity, ${...}, or a quote in the directory listing. Fix it on the Settings page.');
	$saved = saveConfig($config);
	$ret = buildArrayRet();
	$ret[$saved ? 'succeeded' : 'failed'][$zdataset] = $saved ? 0 : ZFSM_ERR_UNABLE_TO_SAVE;
	return $ret;
}

// Read, change and save the settings one request at a time, or an overlapping change is lost. The lock file is
// separate because a save replaces the settings file.
function zfsmWithConfigLock($zdataset, $change) {
	$lock = @fopen('/var/run/zfs.master.lock', 'c');
	if ($lock === false || !flock($lock, LOCK_EX)) {
		if ($lock !== false) fclose($lock);
		return zfsmFailure($zdataset, 'Unable to lock the ZFS Master settings');
	}
	try {
		return $change();
	} finally {
		flock($lock, LOCK_UN);
		fclose($lock);
	}
}

function addToDirectoryListing($zdataset) {
	if (!zfsmDatasetExists($zdataset, 'filesystem')) return zfsmFailure($zdataset, 'Dataset does not exist or is not a filesystem');
	return zfsmWithConfigLock($zdataset, function() use ($zdataset) {
		$config = parse_plugin_cfg('zfs.master', true);
		$current = preg_split('/\r\n|\r|\n/', $config['general']['directory_listing'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: array();
		if (in_array($zdataset, $current, true)) return zfsmFailure($zdataset, ZFSM_ERR_ALREADY_SET_IN_CONFIG);
		$current[] = $zdataset;
		$config['general']['directory_listing'] = implode(PHP_EOL, array_values(array_unique($current)));
		return zfsmSaveDirectoryListing($config, $zdataset);
	});
}

function removeFromDirectoryListing($zdataset) {
	return zfsmWithConfigLock($zdataset, function() use ($zdataset) {
		$config = parse_plugin_cfg('zfs.master', true);
		$current = preg_split('/\r\n|\r|\n/', $config['general']['directory_listing'] ?? '', -1, PREG_SPLIT_NO_EMPTY) ?: array();
		$key = array_search($zdataset, $current, true);
		if ($key === false) return zfsmFailure($zdataset, ZFSM_ERR_NOT_IN_CONFIG);
		unset($current[$key]);
		$config['general']['directory_listing'] = implode(PHP_EOL, $current);
		return zfsmSaveDirectoryListing($config, $zdataset);
	});
}

function getZFSPools($strict = false) {
	$ret_pools = array();
	$result = runProcess('zpool', array('list', '-H', '-o', 'name,size,alloc,free,health'));
	if (($result['code'] ?? 1) !== 0) {
		if (stripos($result['output'] ?? '', 'no pools available') === false) {
			$error = 'ZFS Master NG pool inventory failed: '.zfsmCommandError($result, 'unknown error');
			if ($strict) throw new RuntimeException($error);
			zfsmLog($error);
		}
		return $ret_pools;
	}
	foreach (zfsmLines($result['output'] ?? '') as $line) {
		$parts = explode("\t", $line);
		if (count($parts) < 5 || !zfsmValidPoolName($parts[0])) continue;
		$ret_pools[$parts[0]] = array('Pool' => $parts[0], 'Health' => $parts[4], 'Name' => '', 'Size' => $parts[1], 'MountPoint' => '', 'Refer' => '', 'Used' => $parts[2], 'Free' => $parts[3], 'Snapshots' => 0, 'Origin' => '');
	}
	return $ret_pools;
}

// HTTP inventory must not depend on a running daemon or Unraid's publish flag.
// The optional pool limits the second, progressive snapshot-loading phase.
function zfsmReadInventory($config, $include_snapshots = true, $pool = '') {
	return zfsmWithDeadline(45, function() use ($config, $include_snapshots, $pool) { return zfsmCollectInventory($config, $include_snapshots, $pool); });
}

function zfsmCollectInventory($config, $include_snapshots, $pool) {
	if ($pool !== '' && !zfsmValidPoolName($pool)) throw new InvalidArgumentException('Invalid pool name');
	$pools = getZFSPools(true);
	if ($pool !== '') {
		if (!isset($pools[$pool])) throw new RuntimeException('Pool is no longer imported: '.$pool);
		$pools = array($pool => $pools[$pool]);
	}
	$data = array('pools' => $pools, 'devices' => array(), 'datasets' => array(), 'errors' => array(), 'generated_text' => zfsmTime(time()));
	if (!zfsmExclusionIsValid($config['dataset_exclusion'])) $data['warning'] = 'The dataset exclusion pattern is invalid and was ignored. Check ZFS Master NG settings.';
	foreach ($pools as $name => $info) {
		$data['devices'][$name] = getZFSPoolDevices($name);
		$loader = $include_snapshots ? 'getZFSPoolDatasetsAndSnapshots' : 'getZFSPoolDatasets';
		$tree = $loader($name, $config['dataset_exclusion'], $config['znapzend_data'], $config['directory_listing']);
		zfsmAddTimeText($tree);
		$data['datasets'][$name] = $tree;
		$data['pools'][$name]['MountPoint'] = $tree['mountpoint'] ?? '';
		$data['pools'][$name]['Snapshots'] = $include_snapshots ? ($tree['total_snapshots'] ?? 0) : null;
		foreach (array('_error', '_snapshot_error') as $key) {
			if (!empty($tree[$key])) $data['errors'][$name] = ($data['errors'][$name] ?? '').$tree[$key].' ';
		}
	}
	return array('op' => $include_snapshots ? 'getAll' : 'getDatasets', 'data' => $data);
}

function getZFSPoolDevices($zpool) {
	if (!zfsmValidPoolName($zpool)) return '';
	$result = runProcess('zpool', array('status', '-v', $zpool));
	if (($result['code'] ?? 1) !== 0) return '';
	$devices = array();
	$in_config = false;
	$skipped_pool = false;
	foreach (zfsmLines($result['output'] ?? '') as $line) {
		if (trim($line) === 'config:') { $in_config = true; continue; }
		if (!$in_config) continue;
		if (zfsmStartsWith(trim($line), 'errors:')) break;
		$parts = preg_split('/\s+/', trim($line), -1, PREG_SPLIT_NO_EMPTY);
		if (!$parts || $parts[0] === 'NAME' || count($parts) < 2) continue;
		if (!$skipped_pool && $parts[0] === $zpool) { $skipped_pool = true; continue; }
		$devices[] = $parts[0];
	}
	return implode("\n", $devices);
}

function getZFSPoolDatasets($zpool, $zexc_pattern, $ext, $directory_listing = array()) {
	$result = zfsmLoadPoolTree($zpool, false, $zexc_pattern, $ext);
	$result['directories'] = listDirectories($result['mountpoint'] ?? '', $result['child'] ?? array(), $zexc_pattern);
	if ($directory_listing) $result['child'] = getDatasetDirectories($result['child'] ?? array(), $directory_listing, $zexc_pattern, $ext);
	return $result;
}

function getZFSPoolDatasetsAndSnapshots($zpool, $zexc_pattern, $ext, $directory_listing = array()) {
	$result = zfsmLoadPoolTree($zpool, true, $zexc_pattern, $ext);
	$result['directories'] = listDirectories($result['mountpoint'] ?? '', $result['child'] ?? array(), $zexc_pattern);
	if ($directory_listing) $result['child'] = getDatasetDirectories($result['child'] ?? array(), $directory_listing, $zexc_pattern, $ext);
	return $result;
}

function getDatasetDirectories($dataset_tree, $directory_listing, $zexc_pattern, $ext) {
	foreach ($dataset_tree as &$dataset) {
		if (in_array($dataset['name'] ?? '', $directory_listing, true)) $dataset['directories'] = listDirectories($dataset['mountpoint'] ?? '', $dataset['child'] ?? array(), $zexc_pattern);
		if (!empty($dataset['child'])) $dataset['child'] = getDatasetDirectories($dataset['child'], $directory_listing, $zexc_pattern, $ext);
	}
	return $dataset_tree;
}

function getDatasetProperty($zpool, $zdataset, $zproperty) {
	if (!zfsmValidDatasetName($zdataset) || !preg_match('/^[A-Za-z][A-Za-z0-9_.:-]*$/D', $zproperty)) return null;
	$result = runProcess('zfs', array('get', '-H', '-p', '-o', 'value', $zproperty, $zdataset));
	return ($result['code'] ?? 1) === 0 ? zfsmNormalizeProperty($zproperty, $result['output'] ?? '') : null;
}

function getAllDatasetProperties($zdataset, $ext) {
	if (!zfsmDatasetExists($zdataset)) return array('_error' => 'Dataset does not exist');
	$columns = array_merge(zfsmDatasetColumns(), array('canmount'));
	$result = runProcess('zfs', array('list', '-H', '-p', '-o', implode(',', $columns), $zdataset));
	if (($result['code'] ?? 1) !== 0) return array('_error' => zfsmCommandError($result, 'Unable to read dataset properties'));
	$rows = zfsmParseTable($result['output'], $columns);
	$properties = $rows[0] ?? array();
	if (!$properties) return array('_error' => 'ZFS returned no dataset properties');
	if ((int)$ext === 1) {
		$map = array($zdataset => $properties);
		zfsmLoadUserProperties($zdataset, $map);
		$properties = $map[$zdataset];
	}
	return $properties;
}

// The dataset's snapshots, oldest first; with $children, those of every dataset under it that the exclusion pattern doesn't hide.
function getDatasetSnapshotsResult($zpool, $zdataset, $children = false, $exclusion_pattern = '') {
	if (!zfsmValidPoolName($zpool) || !zfsmValidDatasetName($zdataset) || explode('/', $zdataset, 2)[0] !== $zpool) return array('ok' => false, 'snapshots' => array(), 'error' => 'Invalid pool or dataset name');
	$columns = zfsmSnapshotColumns();
	$depth = $children ? array('-r') : array('-d', '1');
	$result = runProcess('zfs', array_merge(array('list', '-H', '-p'), $depth, array('-t', 'snapshot', '-o', implode(',', $columns), $zdataset)));
	if (($result['code'] ?? 1) !== 0) return array('ok' => false, 'snapshots' => array(), 'error' => zfsmCommandError($result, 'Unable to list snapshots'));
	$snapshots = zfsmParseTable($result['output'], $columns);
	if ($children) $snapshots = array_values(array_filter($snapshots, function($snap) use ($zdataset, $exclusion_pattern) {
		$dataset = explode('@', (string)($snap['name'] ?? ''), 2)[0];
		return $dataset === $zdataset || !zfsmDatasetExcluded($dataset, $exclusion_pattern);
	}));
	usort($snapshots, function($a, $b) { return ($a['creation'] ?? 0) <=> ($b['creation'] ?? 0); });
	return array('ok' => true, 'snapshots' => $snapshots, 'error' => '');
}

// Whether a filesystem or volume the exclusion pattern doesn't hide sits under the dataset. A failed read says no, which only hides the option.
function zfsmHasChildDatasets($zdataset, $exclusion_pattern = '') {
	if (!zfsmValidDatasetName($zdataset)) return false;
	$result = runProcess('zfs', array('list', '-H', '-r', '-d', '1', '-t', 'filesystem,volume', '-o', 'name', $zdataset));
	if (($result['code'] ?? 1) !== 0) return false;
	foreach (preg_split('/\R/', (string)($result['output'] ?? '')) ?: array() as $line) {
		$child = explode("\t", $line, 2)[0];
		if (zfsmStartsWith($child, $zdataset.'/') && !zfsmDatasetExcluded($child, $exclusion_pattern)) return true;
	}
	return false;
}

function zfsmAllowedDatasetProperties() {
	return array('mountpoint', 'canmount', 'compression', 'quota', 'recordsize', 'atime', 'xattr', 'primarycache', 'readonly', 'casesensitivity', 'sync');
}

function zfsmSafePropertyValue($property, $value) {
	if (!is_string($value) || strlen($value) > 1024 || preg_match('/[\x00-\x1F\x7F]/', $value)) return false;
	if ($property === 'mountpoint') return in_array($value, array('none', 'legacy'), true) || ($value !== '' && $value[0] === '/');
	return $value !== '';
}

// `zfs create` arguments for the dataset and its options; a string naming the refused option instead.
function zfsmCreateArgs($zdataset, $zoptions) {
	$allowed = array('mountpoint', 'compression', 'quota', 'recordsize', 'atime', 'xattr', 'primarycache', 'readonly', 'casesensitivity', 'sync', 'encryption', 'keylocation', 'keyformat');
	$args = array('create');
	foreach ($zoptions as $property => $value) {
		if (!in_array($property, $allowed, true) || !zfsmSafePropertyValue($property, (string)$value)) return 'Invalid dataset property: '.$property;
		$args[] = '-o';
		$args[] = $property.'='.$value;
	}
	$args[] = $zdataset;
	return $args;
}

// The datasets on the way to $zdataset that don't exist yet, top first; a string saying which one couldn't be checked instead.
function zfsmDatasetsToCreate($zdataset) {
	$parts = explode('/', $zdataset);
	$missing_names = array();
	for ($depth = 2; $depth <= count($parts); $depth++) {
		$name = implode('/', array_slice($parts, 0, $depth));
		$missing = zfsmDatasetMissing($name);
		if ($missing === null) return 'Could not check whether '.$name.' exists, so nothing was created.';
		if ($missing) $missing_names[] = $name;
	}
	return $missing_names;
}

// Creates each name in turn, $zdataset with its options, and stops at the first failure: [the last zfs result, the names created]
function zfsmCreateInTurn($names, $zdataset, $args, $stdin) {
	$result = array();
	$owned = array();
	foreach ($names as $name) {
		$result = $name === $zdataset ? runProcess('zfs', $args, $stdin) : runProcess('zfs', array('create', $name));
		if (($result['code'] ?? 1) !== 0) break;
		$owned[] = $name;
	}
	return array($result, $owned);
}

// What could not be finished once the dataset existed: the share owner and permissions, then read-only.
function zfsmCreateProblems($zdataset, $unowned, $readonly) {
	$problems = $unowned ? array('the share owner and permissions (nobody:users, 777) could not be set on '.implode(', ', $unowned)) : array();
	if ($readonly) {
		$set = runProcess('zfs', array('set', 'readonly=on', $zdataset));
		if (($set['code'] ?? 1) !== 0) $problems[] = 'it could not be made read-only: '.zfsmCommandError($set, 'zfs set failed');
	}
	return $problems;
}

// $made: whether this call created $zdataset, a 'Created, but' failure included.
function createDataset($zdataset, $zoptions, &$made = false) {
	$made = false;
	if (!zfsmValidDatasetName($zdataset)) return zfsmFailure($zdataset, 'Invalid dataset name');
	$pool = explode('/', $zdataset, 2)[0];
	$passphrase = (string)($zoptions['passphrase'] ?? '');
	unset($zoptions['passphrase']);
	// Read-only is set last, or the share owner below could not be applied.
	$readonly = ($zoptions['readonly'] ?? '') === 'on';
	if ($readonly) unset($zoptions['readonly']);
	$args = zfsmCreateArgs($zdataset, $zoptions);
	if (is_string($args)) return zfsmFailure($zdataset, $args);
	$encrypted = ($zoptions['encryption'] ?? 'off') === 'on';
	if ($encrypted && strlen($passphrase) < 8) return zfsmFailure($zdataset, 'Enter a passphrase of at least 8 characters, or set Encryption to No.');
	$created = zfsmDatasetsToCreate($zdataset);
	if (is_string($created)) return zfsmFailure($zdataset, $created);
	if (end($created) !== $zdataset) return zfsmFailure($zdataset, 'A dataset with this name already exists.');
	// No -p: it succeeds on a dataset someone else just made, and only ours may get the share owner.
	list($result, $owned) = zfsmCreateInTurn($created, $zdataset, $args, $encrypted ? $passphrase."\n".$passphrase."\n" : null);
	$answer = commandAnswer($zdataset, $result);
	$made = ($result['code'] ?? 1) === 0;
	$unowned = zfsmSetShareOwner($pool, $owned);
	if (($result['code'] ?? 1) !== 0) return $answer;
	$problems = zfsmCreateProblems($zdataset, $unowned, $readonly);
	return $problems ? zfsmFailure($zdataset, 'Created, but '.implode('; ', $problems)) : $answer;
}

// Returns the datasets whose mountpoint could not be given nobody:users 777, what Unraid's Add Share gives a share's dataset: with
// 755, share users can't write to it over SMB.
function zfsmSetShareOwner($pool, $names) {
	$failed = array();
	foreach ($names as $name) {
		$mountpoint = getDatasetProperty($pool, $name, 'mountpoint');
		if ($mountpoint === 'none' || $mountpoint === 'legacy') continue;
		if (!is_string($mountpoint) || $mountpoint === '' || $mountpoint[0] !== '/' || !@chown($mountpoint, 'nobody') || !@chgrp($mountpoint, 'users') || !@chmod($mountpoint, 0777)) $failed[] = $name;
	}
	return $failed;
}

function renameDataset($zdataset, $new_name, $force, $cfg) {
	if (!zfsmDatasetExists($zdataset) || !zfsmValidDatasetName($new_name)) return zfsmFailure($new_name, 'Invalid source or destination dataset');
	// Held until its copies follow it, so no run sends it under its new name first.
	$held = zfsmScheduleCopiesHold($zdataset);
	if (is_string($held)) return zfsmFailure($new_name, 'Nothing was renamed: '.$held);
	list($locks, $names) = $held;
	try {
		$why = zfsmScheduleCopiesFit($names, $zdataset, $new_name, $cfg);
		if ($why !== '') return zfsmFailure($new_name, 'Nothing was renamed: '.$why);
		$args = array('rename');
		if ((string)$force === '1') $args[] = '-f';
		$args[] = $zdataset;
		$args[] = $new_name;
		return zfsmScheduleOwnFollow(commandAnswer($new_name, runProcess('zfs', $args)), $zdataset, $new_name, $cfg);
	} finally {
		array_map('zfsmJobUnlock', $locks);
	}
}

function setDatasetProperty($zdataset, $property, $value) {
	if (!zfsmDatasetExists($zdataset) || !in_array($property, zfsmAllowedDatasetProperties(), true) || !zfsmSafePropertyValue($property, (string)$value)) return zfsmFailure($property, 'Invalid dataset, property, or value');
	// emhttpd's own zfs mount <pool> fails while it is off, and the pool then shows as unmountable.
	if ($property === 'canmount' && strpos($zdataset, '/') === false) return zfsmFailure($property, "Unraid mounts a pool's own dataset itself, so its Can Mount stays as it is");
	$result = $value === 'inherit' ? runProcess('zfs', array('inherit', $property, $zdataset)) : runProcess('zfs', array('set', $property.'='.$value, $zdataset));
	if ($property === 'canmount' && $value === 'on' && ($result['code'] ?? 1) === 0) return zfsmExplainBusy(zfsmMountCanMount($zdataset), $zdataset, false);
	$answer = commandAnswer($property, $result);
	foreach ($answer['failed'] as $subject => $why) $answer['failed'][$subject] = zfsmBusyExplained($why, $zdataset);
	return $answer;
}

// Mounts $zdataset once its canmount is on, as zfs set does not (libzfs_dataset.c zfs_prop_set_list), or it would show only after the next start.
function zfsmMountCanMount($zdataset) {
	$done = 'Can Mount is on';
	$rows = zfsmKeyRows($zdataset);
	if (!isset($rows[$zdataset])) return zfsmFailure($zdataset, $done.', but whether it is mounted could not be read'.(is_string($rows) ? ': '.$rows : ''));
	$row = $rows[$zdataset];
	$where = $row['mountpoint'];
	if ($where === 'none' || $where === 'legacy') return array('succeeded' => array($zdataset => $done.'; zfs does not mount it while its mountpoint is '.$where), 'failed' => array());
	$locked = $row['key'] === 'unavailable' ? $row['root'] : zfsmLockedAbove($zdataset, $rows);
	$waits = $locked === null ? array() : array($zdataset => $locked);
	$answer = array('succeeded' => array($zdataset => 0), 'failed' => array());
	if ($row['mounted'] !== 'yes') $answer = zfsmMountPicked($zdataset, $done, $rows, $waits ? array() : array($zdataset => $row), $waits);
	if (($answer['succeeded'][$zdataset] ?? '') !== 0) return $answer;
	// Each receive sets it (zfsmReplicateReceiveArgs).
	$copy = getDatasetProperty(explode('/', $zdataset, 2)[0], $zdataset, 'readonly') === 'on' ? '. It is Read Only: if it is a copy, the next copy into it sets Can Mount to noauto again' : '';
	$answer['succeeded'][$zdataset] = $done.', and it is mounted at '.$where.$copy;
	return $answer;
}

function promoteDataset($zdataset, $zforce = 0) {
	if (!zfsmDatasetExists($zdataset)) return zfsmFailure($zdataset, 'Dataset does not exist');
	$why = zfsmPreviewPromoteWhy($zdataset) ?: zfsmSwitchPromoteWhy($zdataset);
	if ($why !== '') return zfsmFailure($zdataset, 'Nothing was promoted: '.$why);
	return commandAnswer($zdataset, runProcess('zfs', array('promote', $zdataset)));
}

function destroyDataset($zdataset, $force) {
	if (!zfsmDatasetExists($zdataset)) return zfsmFailure($zdataset, 'Dataset does not exist');
	$args = array('destroy');
	if ((string)$force === '1') array_push($args, '-r', '-f');
	$args[] = $zdataset;
	$folder = zfsmPreviewOwnFolder($zdataset);
	$answer = commandAnswer($zdataset, runProcess('zfs', $args));
	if (!$answer['failed']) zfsmPreviewTidy($folder);
	return zfsmScheduleOwnFollow($answer, $zdataset, '');
}

// Each dataset's folder and whether it is mounted, deepest first. A mounted one comes before others with the same folder, as a copy of it can have.
function zfsmFilesystemMounts() {
	$result = runProcess('zfs', array('list', '-H', '-o', 'name,mountpoint,mounted', '-t', 'filesystem'));
	$mounts = array();
	if (($result['code'] ?? 1) !== 0) return $mounts;
	foreach (zfsmLines($result['output'] ?? '') as $line) {
		$parts = explode("\t", $line, 3);
		if (count($parts) !== 3 || $parts[1] === 'none' || $parts[1] === 'legacy' || $parts[1] === '/' || !is_dir($parts[1])) continue;
		$real = realpath($parts[1]);
		if ($real !== false) $mounts[$parts[0]] = array(rtrim($real, '/'), $parts[2] === 'yes');
	}
	uasort($mounts, function($a, $b) { return array(strlen($b[0]), $b[1]) <=> array(strlen($a[0]), $a[1]); });
	return $mounts;
}

// U+FFFD stands in for a byte that isn't UTF-8 in every name the page shows (zfsmJson), so a path holding one may name another folder.
// 'holder' is the dataset its files are in, null when none: 'dataset', or one above where that is not mounted.
function zfsmResolveDirectory($path, $must_exist = true) {
	if (!is_string($path) || $path === '' || $path[0] !== '/' || preg_match('/[\x00-\x1F\x7F]|\xEF\xBF\xBD/', $path)) return null;
	$resolved = $must_exist ? realpath($path) : realpath(dirname($path));
	if ($resolved === false) return null;
	if (!$must_exist) $resolved = rtrim($resolved, '/').'/'.basename($path);
	$found = null;
	foreach (zfsmFilesystemMounts() as $dataset => list($mountpoint, $mounted)) {
		if (!zfsmStartsWith($resolved, $mountpoint.'/')) continue;
		$found = $found ?? array('path' => $resolved, 'dataset' => $dataset, 'mountpoint' => $mountpoint, 'holder' => null);
		if ($mounted) return array('holder' => $dataset) + $found;
	}
	return $found;
}

// What a folder row's action works on, as zfsmResolveDirectory gives it, or a string saying why there is none. A row can be a link
// (listDirectories), and resolving one gives the folder it points to, which can be another dataset's.
function zfsmDirectoryTarget($path) {
	if (is_string($path) && is_link(rtrim($path, '/'))) return 'Only a real folder can be changed here; this one is a link to '.(realpath($path) ?: readlink(rtrim($path, '/')));
	return zfsmResolveDirectory($path, true) ?? 'Directory is outside a mounted ZFS filesystem';
}

function moveDirectory($directory, $new_name) {
	$source = zfsmDirectoryTarget($directory);
	if (is_string($source)) return zfsmFailure($new_name, $source);
	$destination = zfsmResolveDirectory($new_name, false);
	if (!$destination || $source['dataset'] !== $destination['dataset'] || file_exists($destination['path'])) return zfsmFailure($new_name, 'Directory move is outside its dataset or destination exists');
	$rewrite = zfsmRewriteHolds($source);
	if ($rewrite !== '') return zfsmFailure($new_name, $rewrite);
	if (@rename($source['path'], $destination['path'])) {
		$ret = buildArrayRet();
		$ret['succeeded'][$destination['path']] = 0;
		return $ret;
	}
	$error = error_get_last();
	return zfsmFailure($new_name, $error['message'] ?? 'Unable to move directory');
}

// The reason to refuse work on a directory that is a mount point or holds one; '' when there is none.
function zfsmNestedMountProblem($path) {
	$table = @file('/proc/self/mountinfo', FILE_IGNORE_NEW_LINES);
	// An empty table is one that was not read: every process has its root's mount in it.
	if (!$table) return 'Unable to read the mount table';
	foreach ($table as $line) {
		$mount = zfsmUnescapeMount(explode(' ', $line)[4] ?? '');
		if ($mount === rtrim($path, '/')) return 'This directory is itself a mount point, so its contents belong to another filesystem; destroy or unmount that instead.';
		if (zfsmStartsWith($mount, rtrim($path, '/').'/')) return 'Another filesystem is mounted inside this directory at '.$mount.'; unmount or move it first';
	}
	return '';
}

function deleteDirectory($directory, $force) {
	$resolved = zfsmDirectoryTarget($directory);
	if (is_string($resolved)) return zfsmFailure($directory, $resolved);
	$mounted = (string)$force === '1' ? zfsmNestedMountProblem($resolved['path']) : '';
	if ($mounted !== '') return zfsmFailure($directory, $mounted);
	if ((string)$force === '1') return commandAnswer($resolved['path'], runProcess('rm', array('-rf', '--one-file-system', '--', $resolved['path']), null, 0, ZFSM_KEEP_OUTPUT));
	return commandAnswer($resolved['path'], runProcess('rmdir', array('--', $resolved['path'])));
}

// null when rsync cannot run. Unraid builds may lack ACL support, and -A would then abort the copy.
function zfsmRsyncArgs() {
	$version = runProcess('rsync', array('--version'));
	if (($version['code'] ?? 1) !== 0) return null;
	$args = array('-aHX', '--numeric-ids', '--one-file-system', '--filter=P /.zfs');
	if (preg_match('/(?<!no )\bACLs\b/', $version['output'] ?? '') === 1) $args[] = '-A';
	return $args;
}

// Progress is optional: a missing feed must not abort a copy already under way.
function zfsmCopyProgress($op, $data) {
	if (function_exists('publish')) publish('zfs_master', zfsmJson(array('op' => $op, 'data' => $data)));
}

function zfsmCopyWithProgress($rsync_args, $from, $to, $dataset_name) {
	$spec = array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('redirect', 1));
	$pipes = array();
	$command = array_merge(array('rsync'), $rsync_args, array('--stats', '--info=progress2', rtrim($from, '/').'/', rtrim($to, '/').'/'));
	$process = @proc_open($command, $spec, $pipes, null, null, array('bypass_shell' => true));
	if (!is_resource($process)) return -1;
	fclose($pipes[0]);
	stream_set_blocking($pipes[1], false);
	do {
		$output = stream_get_contents($pipes[1]);
		if ($output !== '') zfsmCopyProgress('directory_copy', array('line' => $output, 'dataset' => $dataset_name));
		$status = proc_get_status($process);
		if ($status['running']) usleep(100000);
	} while ($status['running']);
	$remaining = stream_get_contents($pipes[1]);
	if ($remaining !== '') zfsmCopyProgress('directory_copy', array('line' => $remaining, 'dataset' => $dataset_name));
	fclose($pipes[1]);
	$closed_code = proc_close($process);
	return $status['exitcode'] >= 0 ? $status['exitcode'] : $closed_code;
}

// Empty only when rsync finds nothing to change between the two trees: by size and time, or with --checksum in $rsync_args by content. $read: whether it could tell.
function zfsmCopyDifferences($rsync_args, $from, $to, &$read = null) {
	$args = array_merge($rsync_args, array('--dry-run', '--delete', '--itemize-changes', rtrim($from, '/').'/', rtrim($to, '/').'/'));
	// A copy that went badly wrong differs in every file: count them, keep the first.
	$result = runProcess('rsync', $args, null, 0, ZFSM_KEEP_OUTPUT);
	$read = ($result['code'] ?? 1) === 0;
	if (!$read) return 'rsync exit code '.($result['code'] ?? 1);
	$first = preg_split('/\r\n|\r|\n/', trim($result['output'] ?? ''), 2)[0];
	return ($result['lines'] ?? 0) > 0 ? $result['lines'].' differing, first: '.$first : '';
}

// Why $path can't be converted while it is used: what has it open stays on the renamed folder, which a convert deletes. '' when nothing uses it.
// Who uses it comes last, as the log cuts a long line.
function zfsmConvertUsersWhy($path) {
	$users = zfsmFolderUsers($path);
	if ($users === null) return 'What uses this folder could not be read, and what is written to it during a convert can be lost. Try again';
	return $users ? 'This folder is in use, and what is written to it during a convert can be lost. Stop or disconnect what uses it, and start it again once the convert is done. Using it now: '.zfsmKeepFirst($users, '; ', 10) : '';
}

function zfsmConvertLockFile($path) {
	return zfsmJobDir('convert').'/'.md5($path).'.lock';
}

// Why no dataset can be made as $dataset_name for the folder at $path. One mounted beside the folder is what a convert that was killed left.
function zfsmConvertNameWhy($path, $dataset_name) {
	$at = (string)getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint');
	if (!zfsmStartsWith($at, $path.'_zfsm_new_')) return 'Target dataset name is invalid or already exists';
	return 'An earlier convert of this folder was cut short; the folder is as it was. Destroy the dataset it left, then convert the folder again: '.$dataset_name;
}

// [the directory, the dataset it becomes] when it can be converted within $pool; a string saying why not otherwise.
function zfsmConvertTarget($directory, $pool) {
	if (!zfsmValidPoolName($pool)) return 'Invalid pool name';
	$source = zfsmDirectoryTarget($directory);
	if (is_string($source)) return $source;
	if (explode('/', $source['dataset'], 2)[0] !== $pool) return 'Directory is not inside the selected pool';
	if (dirname($source['path']) !== $source['mountpoint']) return 'Only a direct child directory of a dataset mountpoint can be converted';
	$relative = ltrim(substr($source['path'], strlen($source['mountpoint'])), '/');
	$dataset_name = $source['dataset'].($relative !== '' ? '/'.$relative : '');
	if (zfsmJobRunning(zfsmConvertLockFile($source['path']))) return 'This folder is being converted already';
	if (!zfsmValidDatasetName($dataset_name) || zfsmDatasetExists($dataset_name)) return zfsmConvertNameWhy($source['path'], $dataset_name);
	if (getDatasetProperty($pool, $source['dataset'], 'readonly') === 'on') return $source['dataset'].' is Read Only, as each copy is, and only a folder of a writable dataset can be converted';
	$mounted = zfsmNestedMountProblem($source['path']);
	if ($mounted !== '') return $mounted;
	$rewrite = zfsmRewriteHolds($source);
	if ($rewrite !== '') return $rewrite;
	if (file_exists($source['path'].'/.zfs')) return 'A top-level .zfs entry cannot exist in a dataset; rename it first';
	$used = zfsmConvertUsersWhy($source['path']);
	return $used !== '' ? $used : array($source['path'], $dataset_name);
}

// Why the files at $path can't be copied into $dataset_name: they take more than it has free, which a refquota above it does not limit. '' when they can.
function zfsmConvertSpaceWhy($path, $dataset_name) {
	$free = zfsmFreeBytes($dataset_name);
	$used = runProcess('du', array('-sx', '--block-size=1', '--', $path), null, 0, ZFSM_KEEP_OUTPUT);
	if ($free === null || ($used['code'] ?? 1) !== 0 || !preg_match('/^([0-9]+)\t/', $used['output'], $match)) return 'Whether there is room to copy the files could not be read';
	$size = function($bytes) { return zfsmSize($bytes, zfsmSavedConfig()['size_units']); };
	return (int)$match[1] < $free ? '' : 'Not enough free space: the files are copied, not cloned, and take '.$size((int)$match[1]).', while '.$size($free).' is free';
}

function zfsmConvertMountedAt($dataset_name, $path) {
	$get = function($property) use ($dataset_name) { return (string)getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, $property); };
	return $get('mounted') === 'yes' && realpath($get('mountpoint')) === $path;
}

// Removes the dataset a convert made at $new, whose files are copies, with the snapshots a schedule took of it since. Says so before $why.
function zfsmConvertUndo($why, $dataset_name, $new) {
	runProcess('zfs', array('destroy', $dataset_name.'@%'));
	$gone = runProcess('zfs', array('destroy', $dataset_name));
	@rmdir($new);
	$left = ($gone['code'] ?? 1) === 0 ? '' : 'The new dataset could not be removed, so destroy it before you convert this folder again: '.zfsmCommandError($gone, 'zfs destroy failed').'. ';
	return 'Nothing was converted, and the folder is as it was. '.$left.$why;
}

// Runs $try until it returns true, up to 5 times in 4 seconds: a program that lists each folder every few seconds, as Cache Dirs does, is soon gone.
function zfsmConvertOutwait($try) {
	for ($left = 4; !$try() && $left-- > 0;) {
		sleep(1);
		if (zfsmArrayStopping()) return;
	}
}

// A convert's words for $what differs in the folder since it was copied, or for why that can't be read.
function zfsmConvertChanged($what, $read) {
	return $read ? 'The folder changed while it was copied ('.$what.')' : 'Whether the folder changed while it was copied could not be read: '.$what;
}

// Why what is in $folder is not as it was at $since, by change time: a program can set a file's modification time back, never this. '' when it is.
function zfsmConvertTouched($folder, $since) {
	$found = runProcess('find', array($folder, '-xdev', '-mindepth', '1', '-newerct', sprintf('@%.3F', $since), '-print', '-quit'));
	if (($found['code'] ?? 1) !== 0) return zfsmConvertChanged(zfsmCommandError($found, 'find failed'), false);
	$first = zfsmLines($found['output'])[0] ?? '';
	return $first === '' ? '' : zfsmConvertChanged(substr($first, strlen($folder) + 1), true);
}

// Why the dataset mounted at $new can't take the place of the folder, which is $temp now: it changed since $checked, when the copy's check began, as
// its size, time or change time shows. Nothing writes to the folder by its name any more. '' when it can.
function zfsmConvertLastLook($temp, $new, $rsync_args, $checked) {
	$changed = zfsmCopyDifferences($rsync_args, $temp, $new, $read);
	$why = $changed === '' ? zfsmConvertTouched($temp, $checked) : zfsmConvertChanged($changed, $read);
	return zfsmArrayStopping() ? ZFSM_CONVERT_STOPPED : $why;
}

// Mounts the dataset that is at $new at $path, where its parent's mountpoint puts it; '' when that worked.
function zfsmConvertPlace($path, $new, $dataset_name) {
	zfsmConvertOutwait(function() use ($path, $dataset_name, &$taken, &$result) {
		// The dataset would be mounted over it, and hide what is in it.
		clearstatcache();
		$taken = file_exists($path);
		if (!$taken) $result = runProcess('zfs', array('inherit', 'mountpoint', $dataset_name));
		return $taken || ($result['code'] ?? 1) === 0;
	});
	if ($taken) return 'Another folder was made in its place meanwhile';
	// It exits 0 too when it could not mount the dataset again.
	if (($result['code'] ?? 1) !== 0 || !zfsmConvertMountedAt($dataset_name, $path)) return 'The new dataset could not take the place of the folder: '.zfsmCommandError($result, 'zfs did not mount it there');
	@rmdir($new);
	return '';
}

// Puts the dataset mounted at $new, filled and checked from $checked on, in the place of the folder at $path, which is $temp then; '' when that worked.
// If not, the folder is put back, or the answer says where it is.
function zfsmConvertSwap($path, $temp, $new, $dataset_name, $rsync_args, $checked) {
	$moved = moveDirectory($path, $temp);
	if (!$moved['succeeded']) return zfsmConvertUndo(reset($moved['failed']), $dataset_name, $new);
	$why = zfsmConvertLastLook($temp, $new, $rsync_args, $checked);
	if ($why === '') $why = zfsmConvertPlace($path, $new, $dataset_name);
	if ($why === '') return '';
	// Back at $new, whatever it did, so that it can't be mounted over the folder.
	if (getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint') !== $new) runProcess('zfs', array('set', 'mountpoint='.$new, $dataset_name));
	@rmdir($path);
	if (!empty(moveDirectory($temp, $path)['succeeded'])) return zfsmConvertUndo($why, $dataset_name, $new);
	return $why.'. The folder could not be put back. Destroy the new dataset, then give the folder that has the files its name back: '.$temp;
}

// Why files can't be cloned into $dataset: '' when they can, null when that can't be read. OpenZFS 2.2+ with cloning
// switched on and the pool's feature enabled; never encrypted, as each encrypted dataset has its own key and ZFS won't clone between keys.
function zfsmCloneBlocker($dataset) {
	$pool = explode('/', $dataset, 2)[0];
	$switch = @file_get_contents($GLOBALS['zfsm_bclone_param'] ?? '/sys/module/zfs/parameters/zfs_bclone_enabled');
	if ($switch === false) return 'no feature';
	if (trim($switch) !== '1') return 'switched off';
	$feature = zfsmPoolFeature($pool, 'block_cloning');
	if ($feature === null) return null;
	if (!in_array($feature, array('enabled', 'active'), true)) return 'no feature';
	$encryption = getDatasetProperty($pool, $dataset, 'encryption');
	if ($encryption === null) return null;
	return $encryption === 'off' ? '' : 'encrypted';
}

function zfsmBlockCloning($dataset) {
	return zfsmCloneBlocker($dataset) === '';
}

// What the Convert dialog says first: whether the files will be cloned, and the first Unraid that still imports the pool read-write after.
function zfsmConvertPreview($directory, $pool) {
	$target = zfsmConvertTarget($directory, $pool);
	if (!is_array($target)) return array('can_proceed' => false, 'error' => $target);
	$unread = array('can_proceed' => false, 'error' => 'Whether the files can be cloned could not be read');
	// The dataset doesn't exist yet; it takes its parent's encryption, which decides whether its files can be cloned.
	$blocker = zfsmCloneBlocker(substr($target[1], 0, strrpos($target[1], '/')));
	if ($blocker === null) return $unread;
	$turns_on = $blocker === '' ? zfsmCloneTurnsOn($pool) : '';
	if ($turns_on === null) return $unread;
	return array('can_proceed' => true, 'clones' => $blocker === '', 'blocker' => $blocker, 'turns_on' => $turns_on);
}

// Clones the files into the dataset, sharing their blocks; rsync then copies whatever this missed, so a failure here only costs space.
function zfsmCloneTree($from, $to, $dataset_name) {
	zfsmCopyProgress('clone_directory', array('dataset' => $dataset_name));
	$result = runProcess('cp', array('-a', '--reflink=auto', '--one-file-system', '--', rtrim($from, '/').'/.', rtrim($to, '/').'/'), null, 0, ZFSM_KEEP_OUTPUT);
	if (($result['code'] ?? 1) !== 0 && !zfsmArrayStopping()) zfsmLog('Convert: cloning '.$from.' failed, so rsync copies it: '.zfsmCommandError($result, 'cp failed'), LOG_WARNING);
}

define('ZFSM_CONVERT_STOPPED', 'The array is stopping, so the convert stopped');

// Copies the folder at $path into the dataset mounted at $new and checks the copy; '' when every file is there. $clone is the review's answer:
// it never clones where its review said copied. $checked: when the check began. An array stop ends the command that runs (zfsmJobHolders), and no other starts.
function zfsmConvertCopy($path, $new, $dataset_name, $clone, $rsync_args, &$checked) {
	zfsmCopyProgress('start_directory_copy', array('dataset' => $dataset_name));
	$clone = $clone && zfsmBlockCloning($dataset_name);
	$room = $clone || zfsmArrayStopping() ? '' : zfsmConvertSpaceWhy($path, $dataset_name);
	if ($room !== '' && !zfsmArrayStopping()) return $room;
	if ($clone && !zfsmArrayStopping()) zfsmCloneTree($path, $new, $dataset_name);
	$exit_code = zfsmArrayStopping() ? -1 : zfsmCopyWithProgress($rsync_args, $path, $new, $dataset_name);
	zfsmCopyProgress('stop_directory_copy', array('dataset' => $dataset_name));
	if (zfsmArrayStopping()) return ZFSM_CONVERT_STOPPED;
	if ($exit_code !== 0) return 'rsync failed with exit code '.$exit_code;
	// A file's change time comes from a clock up to 10 ms behind this one.
	$checked = microtime(true) - 0.02;
	$differences = zfsmCopyDifferences(array_merge($rsync_args, array('--checksum')), $path, $new);
	return $differences === '' ? '' : 'The copy did not verify ('.$differences.')';
}

// Gives $to the owner, group and mode of $from. A failure is left to the copy: rsync -a sets them again, and its check compares them.
function zfsmKeepFolderAccess($from, $to) {
	$stat = @stat($from);
	if (!is_array($stat)) return;
	@chown($to, $stat['uid']);
	@chgrp($to, $stat['gid']);
	@chmod($to, $stat['mode'] & 07777);
}

// Makes the dataset mounted at $new the folder's copy, its check begun at $checked; '' when it can take its place.
function zfsmConvertFill($path, $new, $dataset_name, $clone, $rsync_args, &$checked) {
	if (!zfsmConvertMountedAt($dataset_name, $new)) return 'The new dataset was not mounted';
	zfsmKeepFolderAccess($path, $new);
	$why = zfsmConvertCopy($path, $new, $dataset_name, $clone, $rsync_args, $checked);
	if ($why === '') {
		zfsmConvertOutwait(function() use ($path, &$why) {
			$why = zfsmConvertUsersWhy($path);
			return $why === '';
		});
	}
	// Said for a command that the stop ended too.
	return zfsmArrayStopping() ? ZFSM_CONVERT_STOPPED : $why;
}

// Turns the folder at $path into $dataset_name, which is filled and checked beside it; the folder stays as it is until the dataset takes its place.
// '' when that worked.
function zfsmConvertFolder($path, $dataset_name, $clone) {
	$rsync_args = zfsmRsyncArgs();
	if (zfsmArrayStopping()) return ZFSM_CONVERT_STOPPED;
	if ($rsync_args === null) return 'Unable to run rsync';
	$date = date('YmdHis');
	$new = $path.'_zfsm_new_'.$date;
	$created = createDataset($dataset_name, array('mountpoint' => $new), $made);
	$why = implode('; ', $created['failed']);
	// zfs also fails when it made the dataset but could not mount it; only the one made here has that mountpoint.
	if ($why !== '' && !$made && getDatasetProperty(explode('/', $dataset_name, 2)[0], $dataset_name, 'mountpoint') !== $new) return $why;
	if ($why === '') $why = zfsmConvertFill($path, $new, $dataset_name, $clone, $rsync_args, $checked);
	if ($why !== '') return zfsmConvertUndo($why, $dataset_name, $new);
	$temp = $path.'_zfsm_tmp_'.$date;
	$why = zfsmConvertSwap($path, $temp, $new, $dataset_name, $rsync_args, $checked);
	if ($why !== '') return $why;
	return !zfsmArrayStopping() && deleteDirectory($temp, 1)['succeeded'] ? '' : 'The folder is a dataset now, with every file. The old folder could not be removed, or only in part: '.$temp;
}

function convertDirectory($directory, $pool, $clone = true) {
	$target = zfsmConvertTarget($directory, $pool);
	if (is_string($target)) return zfsmFailure($directory, $target);
	if (zfsmArrayStopping()) return zfsmFailure($directory, 'The array is stopping');
	list($path, $dataset_name) = $target;
	// The convert's commands hold it too, so an array stop finds them (zfsmJobHolders).
	$lock = zfsmJobLock(zfsmConvertLockFile($path));
	if (!$lock) return zfsmFailure($directory, $lock === false ? 'This folder is being converted already' : 'Its lock file could not be opened, so nothing was changed');
	try {
		$why = zfsmConvertFolder($path, $dataset_name, $clone);
	} finally {
		zfsmJobUnlock($lock);
	}
	if ($why !== '') return zfsmFailure($directory, $why);
	$ret = buildArrayRet();
	$ret['succeeded'][$directory] = 0;
	return $ret;
}

// A new snapshot's name: the prefix, then the date in local time or, when set, UTC.
// $props: properties the snapshot is made with (zfs snapshot -o).
function createDatasetSnapshot($zdataset, $snapshot_name, $recursive, $props = array()) {
	if (!zfsmDatasetExists($zdataset)) return zfsmFailure($zdataset, 'No dataset by that name could be read');
	$untaken = zfsmNewSnapshotNameWhy($snapshot_name, false, $zdataset);
	if ($untaken !== '') return zfsmFailure($zdataset, $untaken);
	$args = array('snapshot');
	if ((string)$recursive === '1') $args[] = '-r';
	foreach ($props as $property => $value) array_push($args, '-o', $property.'='.$value);
	$full_name = $zdataset.'@'.$snapshot_name;
	$args[] = $full_name;
	return commandAnswer($full_name, runProcess('zfs', $args));
}

function rollbackDatasetSnapshot($snapshot, $destroy_newer = 0) {
	if (!zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Snapshot does not exist');
	zfsmFolderMarksDrop(explode('@', $snapshot, 2)[0]);
	$args = array('rollback');
	if ((string)$destroy_newer === '1') $args[] = '-r';
	$args[] = $snapshot;
	return commandAnswer($snapshot, runProcess('zfs', $args));
}

function renameDatasetSnapshot($zpool, $snapshot, $new_name) {
	if (!zfsmValidPoolName($zpool) || !zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Invalid snapshot rename request');
	$destination = explode('@', $snapshot, 2)[0].'@'.$new_name;
	if (!zfsmValidSnapshotName($destination)) return zfsmFailure($snapshot, 'Invalid snapshot rename request');
	return commandAnswer($destination, runProcess('zfs', array('rename', $snapshot, $destination)));
}

function holdDatasetSnapshot($snapshot) {
	if (!zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Snapshot does not exist');
	return commandAnswer($snapshot, runProcess('zfs', array('hold', ZFSM_HOLD, $snapshot)));
}

// The plugin's own holds come off: Hold's and a replication's for its copy (zfsmKeepHold), even one still sending. Another tool's stay.
function releaseDatasetSnapshot($snapshot) {
	if (!zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Snapshot does not exist');
	$holds = zfsmKeepHolds(array($snapshot));
	if (is_string($holds)) return zfsmFailure($snapshot, $holds);
	$ours = array_column(array_filter($holds, function($hold) { return $hold[1] === ZFSM_HOLD || strpos($hold[1], ZFSM_KEEP_HOLD) === 0; }), 1);
	if (!$ours) return zfsmFailure($snapshot, $holds ? 'Its holds are another tool\'s ('.implode(', ', array_column($holds, 1)).'), so they stay' : 'It has no hold');
	foreach ($ours as $tag) {
		$released = runProcess('zfs', array('release', $tag, $snapshot));
		if (($released['code'] ?? 1) !== 0) break;
	}
	return commandAnswer($snapshot, $released);
}

function cloneDatasetSnapshot($snapshot, $clone) {
	if (!zfsmSnapshotExists($snapshot) || !zfsmValidDatasetName($clone)) return zfsmFailure($snapshot, 'Invalid snapshot or clone dataset name');
	return commandAnswer($clone, runProcess('zfs', array('clone', $snapshot, $clone)));
}

// One snapshot, or several of one dataset as ds@a,b, which ZFS destroys all or nothing.
function deleteDatasetSnapshot($snapshot, $recursive = 0) {
	$list = strpos((string)$snapshot, ',') !== false;
	if ($list ? strpos($snapshot, '@') === false || !zfsmValidDestroyTarget($snapshot) : !zfsmSnapshotExists($snapshot)) return zfsmFailure($snapshot, 'Snapshot does not exist');
	$args = array('destroy');
	if ((string)$recursive === '1') $args[] = '-r';
	$args[] = $snapshot;
	return commandAnswer($snapshot, runProcess('zfs', $args));
}

?>
