// Real browser, real Unraid themes: a dialog takes the page's colours, its buttons look like the page's own, and its parts are set out as zfsm-dialogs.css says.
// Usage: sweetalert_render_test.cjs <webgui-tree>. Set CHROME to override the browser path.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const sheets = require('./render_sheets.cjs');
const assets = path.resolve(__dirname, '../zfs.master/assets');
const plugin = path.resolve(__dirname, '../zfs.master');
const tree = path.resolve(process.argv[2]);
const styles = [path.join(tree, 'emhttp/plugins/dynamix/styles'), path.join(tree, 'plugins/dynamix/styles')].find(fs.existsSync);
assert.ok(styles, 'webGUI styles not found');
const chrome = process.env.CHROME || ['google-chrome', 'chromium', 'chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find(bin => {
  try { execFileSync(bin, ['--version'], {stdio: 'ignore'}); return true; } catch { return false; }
});
assert.ok(chrome, 'Chrome not found');

// A select with the library's class keeps Unraid 6's 300px cap.
assert.doesNotMatch(fs.readFileSync(path.join(plugin, 'ZFSMaster.page'), 'utf8'), /<select[^>]*class="[^"]*swal2-input/, 'the property selects take the class zfsm-dialogs.css sizes');

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-render-'));
let checked = 0;
try {
  for (const [context, theme] of ['black', 'white', 'azure', 'gray'].map(theme => ['main', theme]).concat([['popup', 'black']])) {
    const found = sheets(styles, theme, context);
    assert.ok(context === 'popup' || found.some(file => file.includes(theme)), `no ${theme} theme in this webGUI`);
    const page = path.join(work, `${context}-${theme}.html`);
    fs.writeFileSync(page, `<!doctype html><html><head><meta charset="utf-8">
${found.map(file => `<link rel="stylesheet" href="file://${file}">`).join('\n')}
<script src="file://${assets}/sweetalert2.all.min.js"></script>
<link rel="stylesheet" href="file://${assets}/sweetalert2.min.css">
<script src="file://${plugin}/frontend/ZFSMDialogs.js"></script>
<script src="file://${plugin}/frontend/ZFSMImpact.js"></script>
<link rel="stylesheet" href="file://${plugin}/styles/zfsm-dialogs.css">
<style>*,*::before,*::after{animation:none!important;transition:none!important}</style></head><body><button type="button" id="plain">Plain</button><script>
window.addEventListener('load', () => {
  Swal2.fire({title: 'Destroy', icon: 'warning', input: 'checkbox', inputPlaceholder: 'Also', showCancelButton: true, confirmButtonText: 'Destroy'});
  Swal2.showValidationMessage('No');
  setTimeout(() => {
    const read = element => { const s = getComputedStyle(element); return {background: s.backgroundColor, image: s.backgroundImage, color: s.color, border: s.borderTopStyle, transform: s.textTransform}; };
    const page = [document.body, document.documentElement].map(read).find(s => !/^(transparent|rgba\(0, 0, 0, 0\))$/.test(s.background));
    const box = selector => { const r = document.querySelector(selector).getBoundingClientRect(); return {left: r.left, right: r.right, top: r.top, bottom: r.bottom}; };
    const frame = getComputedStyle(document.querySelector('.swal2-popup'));
    const set = {icon: box('.swal2-icon'), title: box('.swal2-title'), box: box('.swal2-checkbox input'), text: box('.swal2-checkbox .swal2-label'), cancel: box('.swal2-cancel'), popup: box('.swal2-popup'),
      border: frame.borderTopWidth + ' ' + frame.borderTopStyle, radius: parseFloat(frame.borderTopLeftRadius)};
    Swal2.fire({title: 'atime', html: '<select class="zfsm-input"><option>Off</option></select>'});
    // As zfsmGridBody (ZFSMaster.page) leaves it once open.
    Swal2.getHtmlContainer().style.display = 'grid';
    set.plain = {title: box('.swal2-title'), popup: box('.swal2-popup'), select: box('.swal2-html-container select')};
    Swal2.fire({title: 'New name', html: '<input class="swal2-input" type="text" style="display:flex">'});
    set.own = {body: box('.swal2-html-container'), input: box('.swal2-html-container input')};
    Swal2.fire({title: 'Rename', html: zfsmCheckbox('also', 'Also'), input: 'text', footer: 'Wait'});
    set.library = {title: box('.swal2-title'), box: box('.swal2-html-container .swal2-checkbox input'), text: box('.swal2-html-container .swal2-label'), popup: box('.swal2-popup'), input: box('.swal2-popup > .swal2-input'),
      footer: getComputedStyle(document.querySelector('.swal2-footer')).textAlign};
    Swal2.fire({title: 'Destroy', icon: 'warning', input: 'checkbox', inputPlaceholder: 'Also', showCancelButton: true, confirmButtonText: 'Destroy'});
    Swal2.showValidationMessage('No');
    const out = document.createElement('pre'); out.id = 'zfsm-result';
    out.textContent = JSON.stringify({page, set, invalid: read(document.querySelector('.swal2-validation-message')), popup: read(document.querySelector('.swal2-popup')), title: read(document.querySelector('.swal2-title')), checkbox: read(document.querySelector('.swal2-checkbox')),
      confirm: read(document.querySelector('.swal2-confirm')), cancel: read(document.querySelector('.swal2-cancel')), plain: read(document.getElementById('plain'))});
    document.documentElement.appendChild(out);
  }, 50);
});
</script></body></html>`);
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', `--user-data-dir=${path.join(work, 'profile')}`,
      '--virtual-time-budget=3000', '--dump-dom', `file://${page}`], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 50 * 1024 * 1024});
    const match = dom.match(/<pre id="zfsm-result">([^<]+)<\/pre>/);
    assert.ok(match, `${context} ${theme}: the dialog did not render`);
    const {page: shown, set, invalid, popup, title, checkbox, confirm, cancel, plain} = JSON.parse(match[1].replace(/&quot;/g, '"'));
    assert.ok(shown, `${context} ${theme}: the page has no background colour`);
    assert.equal(popup.background, shown.background, `${context} ${theme}: the dialog must take the page's background: ${match[1]}`);
    assert.equal(title.color, shown.color, `${context} ${theme}: the dialog text must take the page's colour: ${match[1]}`);
    assert.equal(checkbox.background, shown.background, `${context} ${theme}: the checkbox label must take the page's background: ${match[1]}`);
    assert.equal(invalid.color, shown.color, `${context} ${theme}: the validation line must take the page's text colour: ${match[1]}`);
    assert.match(invalid.background, /^rgba\(226, 40, 40, 0\.\d+\)$/, `${context} ${theme}: and tint the page's background, not cover it: ${match[1]}`);
    assert.equal(set.border, '1px solid', `${context} ${theme}: the dialog has a border: ${match[1]}`);
    assert.ok(set.radius >= 10, `${context} ${theme}: and round corners: ${match[1]}`);
    assert.ok(set.title.left > set.icon.right && set.title.top < set.icon.bottom && set.icon.top < set.title.bottom, `${context} ${theme}: the icon sits beside the title: ${match[1]}`);
    const near = (gap) => gap >= 0 && gap < 40;
    assert.ok(near(set.plain.title.left - set.plain.popup.left), `${context} ${theme}: without an icon the title starts at the edge: ${match[1]}`);
    assert.ok(near(set.plain.select.left - set.plain.popup.left) && near(set.plain.popup.right - set.plain.select.right), `${context} ${theme}: a select fills the dialog: ${match[1]}`);
    assert.ok(set.text.left - set.box.right >= 10, `${context} ${theme}: the checkbox stands clear of its text: ${match[1]}`);
    assert.ok(set.library.text.left - set.library.box.right >= 10, `${context} ${theme}: and one of the plugin's own (zfsmCheckbox): ${match[1]}`);
    assert.ok(Math.abs(set.library.input.left - set.library.title.left) < 1 && near(set.library.popup.right - set.library.input.right), `${context} ${theme}: the library's text box lines up with the title and fills the dialog: ${match[1]}`);
    assert.equal(set.library.footer, 'left', `${context} ${theme}: the footer reads from the left: ${match[1]}`);
    const room = [set.own.input.left - set.own.body.left, set.own.body.right - set.own.input.right, set.own.body.bottom - set.own.input.bottom];
    assert.ok(Math.min(...room) >= 3, `${context} ${theme}: the body leaves room for the 3px focus ring of a text box: ${room}`);
    assert.ok(near(set.popup.right - set.cancel.right), `${context} ${theme}: the buttons end at the right edge: ${match[1]}`);
    for (const [name, button] of [['Destroy', confirm], ['Cancel', cancel]]) {
      const look = ({background, image, border, transform}) => ({background, image, border, transform});
      assert.deepEqual(look(button), look(plain), `${context} ${theme}: ${name} must look like the page's own button: ${match[1]}`);
    }
    assert.notEqual(confirm.background, 'rgb(112, 102, 224)', `${context} ${theme}: Destroy still has the library's purple`);
    checked++;
  }
} finally {
  fs.rmSync(work, {recursive: true, force: true});
}
console.log(`dialogs follow ${checked} Unraid themes and dialog pages`);
