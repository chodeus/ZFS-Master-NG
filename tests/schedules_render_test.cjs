// Settings' Schedules list as zfsmSchedulesHtml makes it, and a repeat's Edit, Run Now and Script Line dialogs it opens, and its icons' hints, in every Unraid theme at phone and desktop width.
// Usage: schedules_render_test.cjs <webgui-tree>; php on PATH, CHROME to override the browser.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const sheets = require('./render_sheets.cjs');
const plugin = path.resolve(__dirname, '../zfs.master');
const tree = path.resolve(process.argv[2]);
const dynamix = [path.join(tree, 'emhttp/plugins/dynamix'), path.join(tree, 'plugins/dynamix')].find(fs.existsSync);
assert.ok(dynamix, 'webGUI not found under ' + tree);
const chrome = process.env.CHROME || ['google-chrome', 'chromium', 'chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find(bin => {
  try { execFileSync(bin, ['--version'], {stdio: 'ignore'}); return true; } catch { return false; }
});
assert.ok(chrome, 'Chrome not found');
const page = fs.readFileSync(path.join(plugin, 'ZFSMasterSettings.page'), 'utf8');
const from = page.indexOf('// Replicate To Other Servers:');
const script = page.slice(from, page.indexOf('</script>', from));
assert.ok(from > 0 && !script.includes('<?'), 'the Settings script is in ZFSMasterSettings.page, with no PHP');

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-schedules-'));
let checked = 0;
try {
  // Snapshot, Replicate and Copy Every Dataset, a dataset's copy with notes and a warning, a cron line, a None and a folder's None, with long names.
  const root = path.join(work, 'root');
  const jobs = path.join(work, 'jobs');
  fs.mkdirSync(path.join(root, 'boot/config/plugins/zfs.master'), {recursive: true});
  fs.mkdirSync(path.join(jobs, 'schedule'), {recursive: true});
  const every = {minute: 0, hour: 0, days: [0, 1, 2, 3, 4, 5, 6]};
  fs.writeFileSync(path.join(root, 'boot/config/plugins/zfs.master/schedules.json'), JSON.stringify([
    {...every, id: '1a2b3c4d', dataset: '', dest: '', server: '', every: 'hourly', minute: 27, keep: 2, leave_out: ['appdata', 'domains', 'isos', 'system', 'backup_*', 'media-library', 'downloads-incoming']},
    {...every, id: '2b3c4d5e', dataset: '', dest: 'replicas/', server: 'nas', every: 'days', minute: 30, hour: 3, days: [1, 3, 5], keep: '24 7d 4w 12m'},
    {...every, id: '3c4d5e6f', dataset: 'cache/appdata/a-long-dataset-name', dest: 'backup/replicas/cache/appdata/a-long-dataset-name', server: '', every: 'called', keep: '7d',
      copy_keeps: '30d 12m', remake: true, replace: true},
    {...every, id: '4d5e6f70', dataset: 'cache/domains', dest: '', server: '', every: 'cron', cron: '30 */6 * * 1-5', keep: 4},
    {...every, id: '5e6f7081', dataset: 'cache/isos', dest: '', server: '', every: 'none', keep: 0},
    {...every, id: '6f708192', dataset: 'cache/system', dest: '/mnt/disk1/backups/a-long-folder-name', server: '', every: 'none', keep: 0, folder: 'none'},
    {...every, id: '708192a3', dataset: '', dest: '/mnt/disk1/backups/a-long-folder-name', server: '', every: 'days', hour: 3, keep: 0, folder: 'mirror', leave_out: ['appdata', 'backup_*']}]));
  fs.writeFileSync(path.join(jobs, 'schedule/3c4d5e6f.json'), JSON.stringify({failures: 3, told: true}));
  fs.writeFileSync(path.join(jobs, 'schedule/3c4d5e6f.last.json'), JSON.stringify({at: 1700000000, result: 'problem'}));
  const table = execFileSync('php', ['-n', '-d', 'display_errors=stderr', '-r', 'function publish($c, $m) {} require $argv[1]; $GLOBALS["zfsm_root"] = $argv[2]; echo zfsmSchedulesHtml(array());',
    path.join(plugin, 'backend/ZFSMOperations.php'), root], {encoding: 'utf8', env: {...process.env, ZFSM_TEST_JOB_DIR: jobs}});
  assert.equal((table.match(/<tbody/g) || []).length, 7, 'a tbody for each schedule');
  assert.match(table, /<span class="zfsm-sched-what">Folder copies<\/span><\/td><td>Every dataset<div class="zfsm-sched-note">Leaves out appdata, backup_\*<\/div><\/td><td>\/<wbr>mnt\/<wbr>disk1\/<wbr>backups\/<wbr>a-long-folder-name<\/td><td>every day at 03:00<\/td><td><div>Not since the server started<\/div><\/td><td><div>Mirror<\/div><\/td>/,
    'Copy Every Dataset to a Folder: every dataset, its Leave Out, its folder, when, a mirror');
  assert.match(table, /<span class="zfsm-sched-what">No folder copies<\/span><\/td><td>cache\/<wbr>system and below<\/td><td>\/<wbr>mnt\/<wbr>disk1\/<wbr>backups\/<wbr>a-long-folder-name<\/td><td><\/td><td><\/td><td><\/td>/,
    'a folder\'s None: the folder it is left out of, no time, no Keep');
  assert.match(table, /<tr><td colspan="7"[^>]*>3 run\(s\) in a row with a problem/, 'and the copy\'s warning on a line across');
  // A year before this one, so it says its year.
  const last = execFileSync('php', ['-n', '-r', 'echo date("D j M Y H:i", 1700000000);'], {encoding: 'utf8'});
  assert.ok(table.includes('<td>on the cron line 30 */6 * * 1-5</td><td><div>Not since the server started</div></td>'), 'Last Run of a schedule with no run since the server started');
  assert.ok(table.includes('<td>when a script starts it</td><td><div>'+last+'</div><div class="zfsm-sched-note">had a problem</div></td>'), 'and of one whose last run had a problem, when it started: '+last);
  assert.match(table, /No snapshots<\/span><\/td><td>cache\/<wbr>isos and below<\/td><td><\/td><td><\/td><td><\/td><td><\/td><td class/, 'and none for a None');
  assert.deepEqual(table.match(/(?<=data-tip="Run Now" data-id=")\w+/g), ['1a2b3c4d', '708192a3', '2b3c4d5e', '3c4d5e6f', '4d5e6f70'], 'Run Now on each schedule that repeats, a cron line\'s too, and not on the None');
  assert.deepEqual(table.match(/(?<=schedule\.php call )\w+(?=" onclick="zfsmScheduleLineDialog)/g), ['3c4d5e6f'], 'Script Line only on the one a script starts');

  for (const theme of ['black', 'white', 'azure', 'gray']) for (const width of [500, 1280]) {
    const styles = path.join(dynamix, 'styles');
    const found = sheets(styles, theme, 'main');
    assert.ok(found.some(file => file.includes(theme)), `no ${theme} theme in this webGUI`);
    const file = path.join(work, `schedules-${theme}-${width}.html`);
    // The section as Unraid's Markdown leaves it: the rows' list, then the list's block (tests/unraid_compat_check.php checks that).
    fs.writeFileSync(file, `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
${found.map(sheet => `<link rel="stylesheet" href="file://${sheet}">`).join('\n')}
<link rel="stylesheet" href="file://${plugin}/styles/zfsm-forms.css">
<link rel="stylesheet" href="file://${plugin}/assets/sweetalert2.min.css">
<link rel="stylesheet" href="file://${plugin}/styles/zfsm-dialogs.css">
<style>*,*::before,*::after{animation:none!important;transition:none!important}</style>
<script src="file://${path.join(dynamix, 'javascript/dynamix.js')}"></script>
${['assets/sweetalert2.all.min.js', 'frontend/ZFSMDialogs.js', 'frontend/ZFSMImpact.js', 'frontend/ZFSMForm.js'].map(name => `<script src="file://${plugin}/${name}"></script>`).join('\n')}
</head><body><details class="zfsm-section" open><summary>Schedules</summary>
<dl><dt>Replicate Every Dataset:</dt><dd><select><option>Off</option></select></dd></dl>
<div class="zfsm-sched-block"><div id="zfsm-schedules">${table}</div><div id="zfsm-schedules-status" aria-live="polite"></div></div>
</details>
<script>${script}</script>
<script>
window.addEventListener('load', () => {
  const rows = [...document.querySelectorAll('.zfsm-sched-table tbody > tr:first-child')];
  const scroll = document.querySelector('.zfsm-table-scroll');
  const lines = element => Math.round(element.getBoundingClientRect().height / parseFloat(getComputedStyle(element).lineHeight));
  // The dataset's copy, with Edit, Script Line and a warning.
  const copy = document.querySelector('button[data-id="3c4d5e6f"]').closest('tr');
  const buttons = [...copy.querySelectorAll('button')];
  const list = {page: document.documentElement.scrollWidth - document.documentElement.clientWidth, scroll: scroll.scrollWidth - scroll.clientWidth,
    keep: lines(rows[0].cells[5].firstElementChild), buttons: rows.map(row => {
      const cell = row.cells[6], places = [...cell.querySelectorAll('button')].map(button => button.getBoundingClientRect()), of = (side, place) => [...new Set(places.map(p => Math.round(p[side])))].sort((a, b) => a - b).indexOf(Math.round(place[side]));
      return places.map(place => 'ab'[of('left', place)] + (of('top', place) + 1)).join(' ');
    }), column: Math.round(copy.cells[6].getBoundingClientRect().width),
    dash: getComputedStyle(rows[0].cells[2], '::before').content, warning: Math.round(document.querySelector('td[colspan="7"]').getBoundingClientRect().width - copy.getBoundingClientRect().width)};
  // Where each icon's hint shows, and how far it leaves what scrolls the table, which cuts it off there.
  list.hints = [...document.querySelectorAll('.zfsm-sched-buttons button')].map(button => {
    button.scrollIntoView({inline: 'end'});
    button.focus({focusVisible: true});
    const at = button.getBoundingClientRect(), hint = getComputedStyle(button, '::after'), glyph = getComputedStyle(button.firstElementChild, '::before').content;
    // Used values: the browser gives a pseudo-element's box no other way.
    const px = names => names.reduce((sum, name) => sum + parseFloat(hint[name]), 0), border = hint.boxSizing === 'border-box';
    const width = px(border ? ['width'] : ['width', 'paddingLeft', 'paddingRight']), height = px(border ? ['height'] : ['height', 'paddingTop', 'paddingBottom', 'borderBottomWidth']);
    const block = getComputedStyle(button).position === 'static' ? button.parentElement : button, from = block.getBoundingClientRect(), view = scroll.getBoundingClientRect();
    const left = from.left + block.clientLeft + px(['left', 'marginLeft']), top = from.top + block.clientTop + px(['top', 'marginTop']) + new DOMMatrix(hint.transform).f;
    const covers = [...button.parentElement.children].filter(other => { const icon = other.getBoundingClientRect(); return left + width > icon.left && left < icon.right && top + height > icon.top && top < icon.bottom; });
    return {name: button.value, text: hint.content, glyph: glyph.length === 3, size: [Math.round(at.width), Math.round(at.height)], lines: Math.round((height - 14) / parseFloat(hint.lineHeight)),
      cut: Math.round(Math.max(0, view.top - top) + Math.max(0, view.left - left) + Math.max(0, left + width - view.right) + Math.max(0, top + height - view.bottom)), covers: covers.map(icon => icon.value)};
  });
  document.activeElement.blur();
  scroll.scrollLeft = 0;
  buttons.find(button => button.value === 'Edit').click();
  setTimeout(() => {
    const size = selector => Math.round(1000 * parseFloat(getComputedStyle(document.querySelector(selector)).fontSize) / parseFloat(getComputedStyle(document.documentElement).fontSize)) / 1000;
    const popup = Swal2.getPopup().getBoundingClientRect();
    const dialog = {title: Swal2.getTitle().textContent, popup: size('.swal2-popup'), text: size('.swal2-html-container p'), hint: size('#zfsm-change-keep-hint'), input: size('#zfsm-change-copy-keeps'), button: size('.swal2-confirm'),
      inside: popup.left >= 0 && popup.right <= document.documentElement.clientWidth, wide: Swal2.getHtmlContainer().scrollWidth - Swal2.getHtmlContainer().clientWidth};
    Swal2.close();
    buttons[0].click();
    setTimeout(() => {
      const box = Swal2.getPopup().getBoundingClientRect();
      const run = {title: Swal2.getTitle().textContent, button: Swal2.getConfirmButton().textContent, inside: box.left >= 0 && box.right <= document.documentElement.clientWidth,
        wide: Swal2.getHtmlContainer().scrollWidth - Swal2.getHtmlContainer().clientWidth};
      Swal2.close();
      buttons.find(button => button.value === 'Script Line').click();
      setTimeout(() => {
        const box = Swal2.getPopup().getBoundingClientRect();
        const field = document.getElementById('zfsm-schedule-line').getBoundingClientRect();
        const line = {title: Swal2.getTitle().textContent, inside: box.left >= 0 && box.right <= document.documentElement.clientWidth,
          wide: Swal2.getHtmlContainer().scrollWidth - Swal2.getHtmlContainer().clientWidth, field: field.right <= Swal2.getHtmlContainer().getBoundingClientRect().right};
        const out = document.createElement('pre'); out.id = 'zfsm-result'; out.textContent = JSON.stringify({list, dialog, run, line});
        document.documentElement.appendChild(out);
      }, 50);
    }, 50);
  }, 50);
});
</script></body></html>`);
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', `--user-data-dir=${path.join(work, 'profile')}`,
      `--window-size=${width},800`, '--virtual-time-budget=3000', '--dump-dom', `file://${file}`], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 50 * 1024 * 1024});
    const match = dom.match(/<pre id="zfsm-result">([^<]+)<\/pre>/);
    const at = `${theme} at ${width}`;
    assert.ok(match, `${at}: the list or its dialog did not render`);
    const {list, dialog, run, line} = JSON.parse(match[1].replace(/&quot;/g, '"').replace(/&amp;/g, '&'));
    assert.ok(list.page <= 0, `${at}: the list widens the page by ${list.page}px`);
    // A phone scrolls the table on its own (.zfsm-table-scroll); a desktop has room for it all.
    if (width === 1280) assert.equal(list.keep, 1, `${at}: the newest 2 takes ${list.keep} lines`);
    if (width === 1280) assert.ok(list.scroll <= 0, `${at}: the table is ${list.scroll}px wider than the section`);
    // a is the left column, b the right, 1 the upper line: Remove is always on the right.
    assert.deepEqual(list.buttons, ['a1 b1', 'a1 b1', 'a1 b1', 'a1 b1 a2 b2', 'a1 b1 b2', 'a1 b1', 'a1 b1'], `${at}: the icons are not two to a line`);
    assert.ok(list.column <= 95, `${at}: the icons' column is ${list.column}px wide`);
    assert.deepEqual(list.hints.filter(hint => hint.text !== JSON.stringify(hint.name) || !hint.glyph || hint.lines !== 1 || hint.cut > 0 || hint.covers.length > 0 || String(hint.size) !== '30,28'), [],
      `${at}: an icon with no glyph, not 30 by 28px, or whose hint is not its name on one line, in view and clear of the row's icons`);
    assert.equal(list.hints.length, 17, `${at}: the icons of all 7 rows`);
    assert.equal(list.dash, '"–"', `${at}: an empty cell shows ${list.dash}, not a dash`);
    assert.ok(Math.abs(list.warning) <= 1, `${at}: the warning is ${list.warning}px off its row's width`);
    // The library sizes its text 1.125 times the popup's, a hint is .9 of that: 15.2px and 13.7px on Unraid's 10px root.
    assert.deepEqual([dialog.title, dialog.popup, dialog.text, dialog.hint, dialog.input, dialog.button], ['Edit Schedulecache/appdata/a-long-dataset-name', 1.35, 1.519, 1.367, 1.5, 1.25],
      `${at}: Edit's dialog, or its text sizes (in rem): ${JSON.stringify(dialog)}`);
    assert.ok(dialog.inside && dialog.wide <= 0, `${at}: the dialog is outside the page, or its fields ${dialog.wide}px wider than it`);
    assert.deepEqual([run.title, run.button, run.inside, run.wide <= 0], ['Run Nowcache/appdata/a-long-dataset-name', 'Run Now', true, true], `${at}: Run Now's dialog: ${JSON.stringify(run)}`);
    assert.deepEqual([line.title, line.inside, line.wide <= 0, line.field], ['Script Linecache/appdata/a-long-dataset-name', true, true, true], `${at}: Script Line's dialog: ${JSON.stringify(line)}`);
    checked++;
  }
} finally {
  fs.rmSync(work, {recursive: true, force: true});
}
console.log(`the Schedules list, its icons' hints, Edit, Run Now and Script Line fit ${checked} renders in 4 themes, phone and desktop`);
