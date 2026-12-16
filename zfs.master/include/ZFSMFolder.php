<?php
// Folder copies: a dataset and those below it copied as files by rsync, from a snapshot each run takes and removes, laid out as the
// script's rsync mode does (andrebrait L413-532): <folder>/<pool>_<dataset>, each dataset below at its path inside that.

function zfsmScheduleFolders($job) {
	return isset($job['folder']);
}

// A dataset's own mirror into a folder under /mnt that repeats; no Keep, Copy Keeps or copy's choices.
function zfsmScheduleFolderValid($job) {
	return ($job['folder'] ?? null) === 'mirror' && zfsmValidDatasetName($job['dataset'] ?? null) && ($job['server'] ?? null) === ''
		&& zfsmScheduleRepeats($job['every'] ?? null) && zfsmFolderPathValid($job['dest'] ?? null) && ($job['keep'] ?? 0) === 0 && !isset($job['copy_keeps']);
}

// A folder's full path under /mnt: no // . .. or control bytes, no / at the end. Elsewhere Unraid keeps RAM and the flash drive.
function zfsmFolderPathValid($path) {
	return is_string($path) && strlen($path) < 4096 && preg_match('#^/mnt(?:/[^/\x00-\x1f\x7f]+)+$#D', $path) === 1 && preg_match('#/\.\.?(?:/|$)#', $path) !== 1;
}

// The folder $zdataset's copy goes into, as the script names it (L532): cache/appdata is cache_appdata.
function zfsmFolderName($zdataset) {
	return preg_replace('#/#', '_', $zdataset, 1);
}

// Where $job copies its dataset: the folder it makes inside the one it names.
function zfsmFolderTop($job) {
	return $job['dest'].'/'.zfsmFolderName($job['dataset']);
}
