// Real browser, real Unraid themes and Unraid's own folder picker: a click on Folder opens it right under the field, where it can be seen and clicked, in Folder Copy and on Settings.
// Usage: folder_picker_render_test.cjs <webgui-tree>. Set CHROME to override the browser path.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const sheetFiles = require('./render_sheets.cjs');
const plugin = path.resolve(__dirname, '../zfs.master');
const tree = path.resolve(process.argv[2]);
const dynamix = [path.join(tree, 'emhttp/plugins/dynamix'), path.join(tree, 'plugins/dynamix')].find(fs.existsSync);
assert.ok(dynamix, 'webGUI not found under ' + tree);
const chrome = process.env.CHROME || ['google-chrome', 'chromium', 'chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find(bin => {
  try { execFileSync(bin, ['--version'], {stdio: 'ignore'}); return true; } catch { return false; }
});
assert.ok(chrome, 'Chrome not found');
const styles = path.join(dynamix, 'styles');
const link = files => files.map(file => file.endsWith('.js') ? `<script src="file://${file}"></script>` : `<link rel="stylesheet" href="file://${file}">`).join('\n');
const own = ['styles/zfsm-forms.css', 'assets/sweetalert2.min.css', 'styles/zfsm-dialogs.css', 'assets/sweetalert2.all.min.js', ...['ZFSMDialogs.js', ...require('./dialog_files.cjs')].map(file => 'frontend/' + file)];
const head = theme => link([...sheetFiles(styles, theme, 'main'), path.join(styles, 'jquery.filetree.css'), ...['dynamix.js', 'jquery.filetree.js'].map(file => path.join(dynamix, 'javascript', file)), ...own.map(file => path.join(plugin, file))]);

// Clicks as a person does, and says what each left. $.post answers as Unraid's FileTree.php does; the second has no name, as 6.9's leaves one it cut part-way through a letter.
const unnamed = 'Family Photos/International Trips/ФотографииПутешествий';
const script = place => `$.fx.off = true;
$.post = (url, data) => $.Deferred().resolve('<ul class="jqueryFileTree">' + Array.from({length: 15}, (none, at) => '<li class="directory collapsed"><a href="#" rel="' + data.dir + (at === 1 ? '${unnamed}' : 'disk' + at) + '/">' + (['disk0', '', 'appdata-backup-of-the-old-server1'][at] ?? 'disk' + at) + '</a></li>').join('') + '</ul>');
const press = at => ['mousedown', 'mouseup', 'click'].forEach(type => at.dispatchEvent(new MouseEvent(type, {bubbles: true, cancelable: true, view: window})));
window.addEventListener('load', () => setTimeout(() => {
  if (${place === 'Folder Copy'}) zfsmFormDialog({title: 'Folder Copy', html: zfsmFolderCopyHtml(null, ['box'], ''), showCancelButton: true});
  const root = Swal2.getPopup() || document, field = root.querySelector('#zfsm-folder-dest'), out = {};
  zfsmOfferFolders(field, root.querySelector('#zfsm-folder-server'));
  const tree = root.querySelector('.fileTree'), open = () => $(tree).is(':visible');
  press(field);
  const at = tree.getBoundingClientRect(), under = field.getBoundingClientRect(), first = tree.querySelector('a'), row = first.getBoundingClientRect();
  out.offset = [at.left - under.left, at.top - under.bottom].map(Math.round);
  out.fits = at.right <= innerWidth && at.width >= 200 && at.height >= 100 && at.height <= 200;
  out.hit = document.elementFromPoint(row.left + 3, row.top + 3) === first && document.elementFromPoint(at.left + 20, at.bottom - 5).closest('.fileTree') === tree;
  out.seen = getComputedStyle(tree).backgroundColor !== getComputedStyle(first).color && !/^rgba\\(.*, 0\\)$/.test(getComputedStyle(tree).backgroundColor);
  const unnamed = tree.querySelectorAll('a')[1];
  out.unnamed = [getComputedStyle(unnamed, '::after').content, unnamed.getBoundingClientRect().right <= at.left + tree.clientWidth];
  press(first);
  out.picked = [field.value, open()];
  press(tree.querySelector('ul ul a'));
  out.inside = [field.value, open()];
  press(tree.querySelector('li'));
  out.between = open();
  for (const deep of [3, 4, 5]) press(tree.querySelector('ul '.repeat(deep) + 'a'));
  out.sideways = [tree.scrollWidth > tree.clientWidth, getComputedStyle(tree).overflowX];
  press(root.querySelector('.swal2-title, summary'));
  out.outside = [open(), ${place === 'Folder Copy'} === Swal2.isVisible()];
  press(field);
  out.again = open();
  field.dispatchEvent(new KeyboardEvent('keydown', {key: 'Tab', bubbles: true}));
  out.tab = open();
  const said = document.createElement('pre'); said.id = 'zfsm-result'; said.textContent = JSON.stringify(out); document.body.appendChild(said);
}, 50));`;

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-picker-'));
let checked = 0;
try {
  for (const place of ['Folder Copy', 'Settings']) for (const theme of ['black', 'white', 'azure', 'gray']) for (const width of [500, 1280]) {
    const where = `${place}, ${theme} theme, ${width} px`;
    const file = path.join(work, 'page.html');
    const settings = '<details class="zfsm-section" open><summary>Schedules</summary><dl><dt>Folder:</dt><dd><input type="text" id="zfsm-folder-dest"></dd></dl></details>';
    fs.writeFileSync(file, `<!doctype html><html><head><meta charset="utf-8">${head(theme)}<style>*,*::before,*::after{animation:none!important;transition:none!important}</style></head>
<body><div id="displaybox">${place === 'Settings' ? settings : ''}<div style="height:700px"></div></div><script>${script(place)}</script></body></html>`);
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', `--user-data-dir=${path.join(work, 'profile')}`,
      `--window-size=${width},900`, '--virtual-time-budget=3000', '--dump-dom', `file://${file}`], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 50 * 1024 * 1024});
    const match = dom.match(/<pre id="zfsm-result">([^<]+)<\/pre>/);
    assert.ok(match, `${where}: the page did not render`);
    assert.deepEqual(JSON.parse(match[1]), {offset: [0, 0], fits: true, hit: true, seen: true, unnamed: [`"/mnt/${unnamed}/"`, true], sideways: [true, 'auto'], picked: ['/mnt/disk0/', true], inside: ['/mnt/disk0/disk0/', true], between: true, outside: [false, true], again: true, tab: false},
      `${where}: under the field, on top, readable, one with no name by its path, all in view; a name too deep to fit scrolls into view; a folder clicked fills the field and opens; a click between folders keeps it open, one outside closes only it, as Tab does`);
    checked++;
  }
} finally {
  fs.rmSync(work, {recursive: true, force: true, maxRetries: 5, retryDelay: 200});
}
console.log(`Unraid's folder picker opens under Folder and fills it: ${checked} renders`);
