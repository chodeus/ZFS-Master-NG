<?php
// Settings' schedule HTML (ZFSMasterSettings.page): a row's Days boxes and Day, and the list of schedules.

// Settings' Days boxes of the row whose ids start $prefix, $days ticked.
function zfsmScheduleDaysHtml($prefix, $days) {
	$html = '';
	foreach (array(1, 2, 3, 4, 5, 6, 0) as $day) {
		$html .= '<label style="display:inline-block;margin-right:.8em;white-space:nowrap"><input type="checkbox" class="'.$prefix.'-day" value="'.$day.'"'.(in_array($day, $days, true) ? ' checked' : '').'> '.substr(ZFSM_SCHEDULE_DAYS[$day], 0, 3).'</label>';
	}
	return '<span id="'.$prefix.'-days" role="group" aria-label="Days">'.$html.'</span>';
}

// Settings' Day for Monthly, of the row whose ids start $prefix: the days every month has, $date picked.
function zfsmScheduleDateHtml($prefix, $date) {
	$html = '';
	foreach (range(1, 28) as $day) $html .= '<option value="'.$day.'"'.($day === $date ? ' selected' : '').'>'.$day.'</option>';
	return '<select id="'.$prefix.'-date">'.$html.'</select>';
}

// Settings' list; $cfg for Snapshots Pattern, which can change after a schedule was saved.
function zfsmSchedulesHtml($cfg) {
	$read = zfsmScheduleRead();
	if ($read === null) return '<span style="color:#e22828">'.zfsmHtml(zfsmScheduleUnreadable()).'</span>';
	$html = $read['valid'] ? '' : 'None yet';
	$jobs = array_values($read['valid']);
	// Snapshot and Replicate Every Dataset first (dataset ''), then by dataset, its snapshots before its copies.
	usort($jobs, function($a, $b) {
		return strcmp($a['dataset'], $b['dataset']) ?: (zfsmScheduleSnapshotsOnly($b) <=> zfsmScheduleSnapshotsOnly($a)) ?: strcmp($a['server'], $b['server'])
			?: strcmp($a['dest'], $b['dest']) ?: strcmp($a['id'], $b['id']);
	});
	$rows = '';
	$now = time();
	foreach ($jobs as $job) $rows .= zfsmScheduleRowHtml($job, $read['valid'], $cfg, $now);
	if ($rows !== '') $html = '<div class="zfsm-table-scroll"><table class="zfsm-sched-table"><thead><tr><th>What</th><th>Dataset</th><th>Copy To</th><th>When</th><th>Last Run</th><th>Keep</th><th></th></tr></thead>'
		.$rows.'</table></div>';
	if ($read['other']) $html .= '<span style="display:block;color:#e22828">'.count($read['other']).' record(s) in '.zfsmHtml(zfsmScheduleFile()).' are not schedules the plugin can use</span>';
	return $html;
}

// What Settings' row of $job shows under What, Dataset, Copy To and When, and its Keep as lines.
function zfsmScheduleCells($job) {
	if (zfsmScheduleFolders($job)) return $job['every'] === 'none' ? array('No folder copies', $job['dataset'].' and below', $job['dest'].zfsmReplicaTargetOn($job), '', array())
		: array('Folder copies', $job['dataset'] === '' ? 'Every dataset' : $job['dataset'].' and below', zfsmFolderTopSaid($job), zfsmScheduleWhen($job),
			$job['folder'] === 'versions' ? array('Dated versions', 'keeps '.(zfsmKeepWords($job['keep']) ?: 'all')) : array('Mirror'));
	$snapshots = zfsmScheduleSnapshotsOnly($job);
	$covers = zfsmScheduleCovers($job);
	$dataset = $job['dataset'] === '' ? 'Every dataset' : ($covers ? (zfsmScheduleOutPart($job) === 'self' ? 'Below '.$job['dataset'] : zfsmScheduleWhose($job)) : $job['dataset']);
	if ($job['every'] === 'none') return array($snapshots ? 'No snapshots' : 'No copies', $dataset, '', '', array());
	$to = $snapshots ? '' : ($covers ? 'under '.zfsmScheduleCopiesUnderText($job) : zfsmReplicaTargetWhere(array('server' => $job['server']), $job['dest']));
	$what = $snapshots ? 'Snapshots' : ($covers ? 'Copies' : 'Copy');
	return array($what.(array('all' => ', all snapshots', 'newest' => ', the newest snapshot')[$job['sends'] ?? ''] ?? ''), $dataset, $to, zfsmScheduleWhen($job), zfsmScheduleKeepLines($job));
}

// The Keep of $job, snapshots or copies, as lines: its own, but none for Sends' 'newest', which takes none; then its copy's.
function zfsmScheduleKeepLines($job) {
	$keep = ($job['sends'] ?? '') === 'newest' ? array() : array(zfsmKeepWords($job['keep']) ?: 'all');
	$copy_keeps = zfsmCopyKeepsWords(zfsmScheduleSendsKeeps($job));
	return $copy_keeps === '' ? $keep : array_merge($keep, array('In the copy: '.$copy_keeps));
}

// Last Run's lines for $job: since when its run goes, else when its last since the server started began (zfsmScheduleLast) and how it
// ended; none for a None.
function zfsmScheduleLastLines($job, $now) {
	if (!zfsmScheduleRepeats($job['every'])) return array();
	$lock = zfsmScheduleLockFile($job['id']);
	$started = @filemtime($lock);
	if ($started !== false && zfsmJobRunning($lock)) return array('Running since '.zfsmScheduleDateText($started, $now));
	$last = zfsmScheduleLast($job['id']);
	return $last === null ? array('Not since the server started') : array(zfsmScheduleDateText($last['at'], $now), zfsmScheduleLastSaid($job, $last));
}

function zfsmHtmlData($data) {
	$attributes = '';
	foreach ($data as $name => $value) $attributes .= ' data-'.$name.'="'.zfsmHtml($value).'"';
	return $attributes;
}

// A button of Settings' rows: Font Awesome's fa-$icon, and $name, which styles/zfsm-forms.css shows next to it on hover and focus;
// $onclick, a function in ZFSMasterSettings.page, gets the button. $attributes: more of the button's own, as HTML.
function zfsmScheduleIconButton($name, $icon, $data, $onclick, $attributes = '') {
	return '<span class="zfsm-sched-icon"><button type="button" value="'.$name.'" aria-label="'.$name.'"'.$attributes.zfsmHtmlData($data).' onclick="'.$onclick.'(this)"><i class="fa fa-'.$icon.'" aria-hidden="true"></i></button><small aria-hidden="true">'.$name.'</small></span>';
}

// Names where copies go ($to: the row's Copy To): two copies of one dataset must not read the same.
function zfsmScheduleRunWhat($job, $to, $when) {
	$where = zfsmScheduleFolders($job) ? ' into '.$to : (zfsmScheduleCopiesUnder($job) ? ' '.$to : '');
	return ucfirst(zfsmScheduleWhat($job)).$where.', '.$when.(zfsmScheduleCommandsOf($job) ? ', with its commands' : '');
}

// Run Now in the row of a repeat in Settings' list, with what its dialog shows: the row's $dataset, zfsmScheduleRunWhat's, and 'with-keep'
// unless it has no Keep: a mirror, or Sends' 'newest' without rules for its copy.
function zfsmScheduleRunButton($job, $dataset, $to, $when) {
	$data = array('id' => $job['id'], 'dataset' => $dataset, 'what' => zfsmScheduleRunWhat($job, $to, $when));
	if (zfsmScheduleFolders($job) ? $job['folder'] === 'versions' : ($job['sends'] ?? '') !== 'newest' || zfsmKeepRules($job['copy_keeps'] ?? 0)) $data['with-keep'] = '1';
	return zfsmScheduleIconButton('Run Now', 'play', $data, 'zfsmScheduleRunDialog');
}

// Script Line in the row of a schedule a script starts: what its dialog shows (zfsmScheduleRunWhat's) and the line, in scripts/schedule.php call.
function zfsmScheduleLineButton($job, $dataset, $to, $when) {
	return zfsmScheduleIconButton('Script Line', 'terminal', array('dataset' => $dataset, 'what' => zfsmScheduleRunWhat($job, $to, $when), 'line' => ZFSM_SCHEDULE_SCRIPT.' call '.$job['id']), 'zfsmScheduleLineDialog');
}

// Edit in the row of a schedule that covers (zfsmScheduleCovers): a dataset's own opens its Schedules dialog, Every Dataset's goes to its
// fields above, by their rows' id prefix.
function zfsmScheduleEditButton($job) {
	$fields = zfsmScheduleFolders($job) ? 'zfsm-foldersched' : (zfsmScheduleCopiesUnder($job) ? 'zfsm-copysched' : 'zfsm-snapsched');
	$data = $job['dataset'] === '' ? array('fields' => $fields) : array('id' => $job['id'], 'dataset' => $job['dataset']);
	return zfsmScheduleIconButton('Edit', 'pencil', $data, 'zfsmScheduleEdit');
}

// The repeat the datasets of $job, one of $jobs that covers (zfsmScheduleCovers), follow once it is removed; null when none.
function zfsmScheduleRemoveNext($job, $jobs) {
	if (!zfsmScheduleCovers($job)) return null;
	$next = zfsmScheduleFollowed($job['dataset'], array_diff_key($jobs, array($job['id'] => 0)), zfsmScheduleKindOf($job));
	if ($next === null || !zfsmScheduleRepeats($next['every']) || zfsmScheduleOutWhole($next, $job['dataset'])) return null;
	return zfsmScheduleOutPart($job) === 'below' && zfsmScheduleRootOut($next, $job['dataset']) ? null : $next;
}

// Which datasets follow $next (zfsmScheduleRemoveNext's) once $job is removed, with 'follow'; one that left out its own dataset hands that on too.
function zfsmScheduleRemoveWho($job, $next) {
	$zdataset = $job['dataset'];
	if (zfsmScheduleRootOut($next, $zdataset)) return 'the datasets it covers below '.$zdataset.' follow';
	return array('below' => $zdataset.' follows', 'self' => $zdataset.' and the datasets it covers follow')[zfsmScheduleOutPart($job)] ?? 'the datasets it covers follow';
}

// What Remove's dialog says of $job, one of $jobs: what stays, and what the datasets it covers then follow, whose Keep counts what $job made too.
function zfsmScheduleRemoveThen($job, $jobs) {
	$none = $job['every'] === 'none';
	$stays = $none ? '' : 'Only the schedule is removed, not the snapshots or copies it made.';
	$next = zfsmScheduleRemoveNext($job, $jobs);
	if ($next === null) return $stays ?: 'No other schedule takes the datasets it covers, so nothing changes.';
	$keeps = zfsmScheduleFolders($next) ? zfsmFolderKindWords($next)[1] : '; it '.zfsmScheduleKeepText($next);
	$then = 'With it removed, '.zfsmScheduleRemoveWho($job, $next).' '.zfsmScheduleWhat($next).', '.zfsmScheduleWhen($next).$keeps.zfsmScheduleLeaveOutBelow($next, $job['dataset']).'.';
	// A mirror made no versions for Versions to keep to remove.
	$removes = zfsmKeepWords($next['keep']).zfsmKeepWords($next['copy_keeps'] ?? 0) !== '' && ($job['folder'] ?? '') !== 'mirror';
	if (!$removes) return ltrim($stays.' '.$then);
	return $none ? $then.' Its runs can remove older ones.' : 'Only the schedule is removed now. '.$then.' Its runs can remove older ones this schedule made.';
}

// Remove in the row of a dataset's schedule, with what its dialog shows: the row's $dataset, zfsmScheduleRunWhat's or a None's own $what, and
// zfsmScheduleRemoveThen's.
function zfsmScheduleRemoveButton($job, $jobs, $what, $dataset, $to, $when) {
	$what = $job['every'] === 'none' ? $what.($to === '' ? '' : ' into '.$to) : zfsmScheduleRunWhat($job, $to, $when);
	return zfsmScheduleIconButton('Remove', 'trash', array('id' => $job['id'], 'dataset' => $dataset, 'what' => $what, 'then' => zfsmScheduleRemoveThen($job, $jobs)), 'zfsmScheduleRemoveDialog');
}

// The lines under Dataset in $job's row: what it leaves out, and what it does beside its snapshots; '' for one it has not.
function zfsmScheduleDatasetLines($job) {
	return array(zfsmScheduleOutNames($job) ? 'Leaves out '.zfsmLeaveOutField($job) : '', zfsmScheduleCommandsOf($job) ? 'Runs commands around its snapshots' : '',
		isset($job['convert']) ? 'Converts new folders'.(isset($job['convert_vms']) ? ', shutting down VMs' : '') : '', empty($job['convert_out']) ? '' : 'Leaves out folders '.zfsmLeaveOutField($job, 'convert_out'));
}

// Settings' rows of $job, one of $jobs, in a tbody of its own: its cells, with what else it does as notes under Dataset and Copy To and
// how its last run ended under Last Run, and its buttons; then a line across for each warning.
function zfsmScheduleRowHtml($job, $jobs, $cfg, $now) {
	list($what, $dataset, $to, $when, $keep) = zfsmScheduleCells($job);
	// The default changes and turns off in its fields above; a dataset's goes here too, as Main has no row to open one whose dataset is gone.
	$buttons = implode('', array(zfsmScheduleRepeats($job['every']) ? zfsmScheduleRunButton($job, $dataset, $to, $when) : '',
		$job['every'] === 'called' ? zfsmScheduleLineButton($job, $dataset, $to, $when) : '', zfsmScheduleCovers($job) ? zfsmScheduleEditButton($job) : zfsmScheduleRepeatButton($job, $to, $when),
		$job['dataset'] !== '' ? zfsmScheduleRemoveButton($job, $jobs, $what, $dataset, $to, $when) : ''));
	$lines = function($lines, $class = '') {
		return implode('', array_map(function($line) use ($class) { return '<div'.$class.'>'.zfsmHtml($line).'</div>'; }, array_filter($lines, 'strlen')));
	};
	$note = ' class="zfsm-sched-note"';
	$last = zfsmScheduleLastLines($job, $now);
	// A name may break after each / rather than widen its column past Keep's.
	$name = function($name) { return str_replace('/', '/<wbr>', zfsmHtml($name)); };
	$cells = '<td><span class="zfsm-sched-what">'.zfsmHtml($what).'</span></td><td>'.$name($dataset).$lines(zfsmScheduleDatasetLines($job), $note).'</td>'
		.'<td>'.$name($to).$lines(array(($job['remake'] ?? false) ? 'Makes its copy again if it is gone' : '', ($job['replace'] ?? false) ? 'Replaces its copy if it no longer matches' : ''), $note).'</td>'
		.'<td>'.zfsmHtml($when).'</td><td>'.$lines(array_slice($last, 0, 1)).$lines(array_slice($last, 1), $note).'</td><td>'.$lines($keep).'</td><td class="zfsm-sched-buttons"><div>'.$buttons.'</div></td>';
	$warnings = array();
	$clash = zfsmScheduleClash($job, $jobs, $cfg, $now, false);
	// Each clash starts with the plugin's own words ("the copy to", "this schedule"), never a dataset's name.
	if ($clash !== '') $warnings[] = ucfirst($clash).', so that run fails: add the time to Snapshots Pattern';
	$failures = zfsmScheduleProblems($job);
	if ($failures > 0) $warnings[] = $failures.' run(s) in a row with a problem: /var/log/zfs.master.log says why';
	$warnings = implode('', array_map(function($warning) { return '<tr><td colspan="7" style="color:#e22828">'.zfsmHtml($warning).'</td></tr>'; }, $warnings));
	return '<tbody'.($job['every'] === 'none' ? ' class="zfsm-sched-off"' : '').'><tr>'.$cells.'</tr>'.$warnings.'</tbody>';
}
