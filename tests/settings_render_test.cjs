// Real browser: a Settings section's last control keeps a gap above the section's bottom border, the replication keys wrap inside theirs, and Starts At looks like a text box, on a phone and a desktop, in every theme.
// Usage: settings_render_test.cjs <webgui-tree>. Set CHROME to override the browser path. The section is what Unraid's Markdown makes of the page.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const plugin = path.resolve(__dirname, '../zfs.master');
const tree = path.resolve(process.argv[2]);
const dynamix = [path.join(tree, 'emhttp/plugins/dynamix'), path.join(tree, 'plugins/dynamix')].find(fs.existsSync);
assert.ok(dynamix, 'webGUI not found under ' + tree);
const chrome = process.env.CHROME || ['google-chrome', 'chromium', 'chromium-browser', '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome'].find(bin => {
  try { execFileSync(bin, ['--version'], {stdio: 'ignore'}); return true; } catch { return false; }
});
assert.ok(chrome, 'Chrome not found');
const styles = path.join(dynamix, 'styles');
const base = ['default-fonts.css', 'font-awesome.css', 'default-color-palette.css', 'default-base.css'].map(name => path.join(styles, name)).filter(fs.existsSync);
const themes = ['black', 'white', 'azure', 'gray'].map(theme => [`themes/${theme}.css`, `default-${theme}.css`].map(name => path.join(styles, name)).find(fs.existsSync)).filter(Boolean);
assert.ok(themes.length > 0, 'no Unraid theme found under ' + styles);
// Unraid's Markdown output for two rows of the General Settings section (MarkdownExtra on the page's definition lists),
// and for the Diagnostics section, which is after the form and ends in a button.
const page = fs.readFileSync(path.join(plugin, 'ZFSMasterSettings.page'), 'utf8');
const value = (id, text) => {
  const line = page.match(new RegExp(`^: (<span id="${id}">)<\\?=.*\\?>(</span>)$`, 'm'));
  assert.ok(line, `${id} is not in the page`);
  return line[1] + text + line[2];
};
// Each Starts At with the Cron Line below it, as the page has them.
const times = ['snap', 'copy', 'folder'].map(kind => [`zfsm-${kind}sched-time`, `zfsm-${kind}sched-cron`].map(id => {
  const line = page.match(new RegExp(`^: (<input type="[a-z]+"[^<]* id="${id}".* value=")<\\?=.*\\?>(">)$`, 'm'));
  assert.ok(line, `${id} is not in the page`);
  return line[1] + (id.endsWith('time') ? '03:00' : '0 3 * * *') + line[2];
}));
const section = `<form><details class="zfsm-section" open><summary>General Settings</summary>
<dl>
<dt>Refresh Interval:</dt>
<dd><select name="refresh_interval"><option>30 seconds</option></select></dd>
<dt>Destructive Mode:</dt>
<dd><select name="destructive_mode"><option>No</option></select></dd>
</dl>
</details></form>
<details class="zfsm-section" open><summary>Diagnostics</summary>
<dl>
<dt>Unraid Diagnostics:</dt>
<dd><input type="checkbox" checked></dd>
<dt>Diagnostics Zip:</dt>
<dd><input type="button" value="Generate"> <span>Collecting. This can take a few minutes.</span></dd>
</dl>
</details>
<details class="zfsm-section" id="keys" open><summary>Replication</summary>
<dl>
<dt>This Server's Host Key:</dt>
<dd>${value('zfsm-replica-hostkey', 'SHA256:4tWkPm8qLzV1c9eXyR0bGh7sJd2uNf5oTa3iKw6ZxQE')}</dd>
<dt>Sender Keys:</dt>
<dd>${value('zfsm-replica-keys', `<span style="display:block">${'h'.repeat(64)} (zfs.master@${'h'.repeat(64)}): limited to replication</span>`)}</dd>
</dl>
</details>
<details class="zfsm-section" id="times" open><summary>Schedules</summary>
<dl>
${times.map(([time, cron]) => `<dt>Starts At:</dt>\n<dd>${time}</dd>\n<dt>Cron Line:</dt>\n<dd>${cron}</dd>`).join('\n')}
</dl>
</details>`;

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-settings-'));
let checked = 0;
try {
  // 500 is the narrowest window headless Chrome keeps, inside Unraid's phone layout.
  for (const theme of themes) for (const width of [500, 1280]) {
    const file = path.join(work, `settings-${width}.html`);
    fs.writeFileSync(file, `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
${[...base, theme].map(sheet => `<link rel="stylesheet" href="file://${sheet}">`).join('\n')}
${['zfsm-forms.css', 'zfsm-dialogs.css'].map(sheet => `<link rel="stylesheet" href="file://${path.join(plugin, 'styles', sheet)}">`).join('\n')}
<style>*{transition:none!important}</style></head><body>${section}
<script>
window.addEventListener('load', () => {
  const keys = document.getElementById('keys');
  if (innerWidth < 768) keys.style.width = '360px';
  // The text's own boxes: a block's stays inside while its text runs out of it.
  const measured = () => [...keys.querySelectorAll('dd')].map(dd => {
    const text = document.createRange(); text.selectNodeContents(dd);
    return Math.round(Math.max(...[...text.getClientRects()].map(rect => rect.right)) - keys.getBoundingClientRect().right);
  });
  const past = measured();
  document.getElementById('zfsm-replica-keys').style.cssText = 'white-space:nowrap;overflow-wrap:normal';
  const unwrapped = measured()[1];
  const gaps = [...document.querySelectorAll('.zfsm-section:not(#keys, #times)')].map(box => {
    const last = [...box.querySelectorAll('select, input[type=button]')].pop();
    return box.getBoundingClientRect().bottom - parseFloat(getComputedStyle(box).borderBottomWidth) - last.getBoundingClientRect().bottom;
  });
  const look = box => {
    const s = getComputedStyle(box), at = box.getBoundingClientRect();
    return {background: s.backgroundColor, color: s.color, font: s.fontFamily, size: s.fontSize, border: [s.borderTop, s.borderRight, s.borderBottom, s.borderLeft, s.borderRadius],
      left: Math.round(at.left), width: Math.round(at.width), height: Math.round(at.height), focused: (box.focus(), getComputedStyle(box).backgroundColor)};
  };
  const boxes = [...document.querySelectorAll('#times input')].map(look);
  const themed = getComputedStyle(document.body).getPropertyValue('--focus-input-bg-color').trim() !== '';
  const out = document.createElement('pre'); out.id = 'zfsm-result'; out.textContent = JSON.stringify({gaps, past, unwrapped, boxes, themed});
  document.documentElement.appendChild(out);
});
</script></body></html>`);
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', `--user-data-dir=${path.join(work, 'profile')}`,
      `--window-size=${width},800`, '--virtual-time-budget=3000', '--dump-dom', `file://${file}`], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 50 * 1024 * 1024});
    const match = dom.match(/<pre id="zfsm-result">([^<]+)<\/pre>/);
    assert.ok(match, `${path.basename(theme)} at ${width}: the section did not render`);
    const {gaps, past, unwrapped, boxes, themed} = JSON.parse(match[1].replace(/&quot;/g, '"'));
    assert.equal(gaps.length, 2, `${path.basename(theme)} at ${width}: both sections rendered`);
    for (const gap of gaps) assert.ok(gap >= 8, `${path.basename(theme)} at ${width}: the last control sits ${gap.toFixed(1)}px above the section's bottom border, under 8`);
    assert.ok(past.length === 2 && past.every(edge => edge <= 0), `${path.basename(theme)} at ${width}: the host key and a sender's name end ${past} px past the section's edge`);
    if (width < 768) assert.ok(unwrapped > 0, `${path.basename(theme)} at ${width}: a sender's name that doesn't wrap reads as inside the section`);
    assert.equal(boxes.length, 6, `${path.basename(theme)} at ${width}: three Starts At and their Cron Lines rendered`);
    for (let i = 0; i < 6; i += 2) {
      const {focused, ...time} = boxes[i], {focused: textFocused, ...text} = boxes[i + 1];
      assert.deepEqual(time, text, `${path.basename(theme)} at ${width}: Starts At ${i / 2 + 1} must look like the text box below it`);
      // Where the theme names no focus colour the text box takes its own sheet's, or none: Starts At still shows a focus.
      if (themed) assert.equal(focused, textFocused, `${path.basename(theme)} at ${width}: Starts At ${i / 2 + 1} must have the text box's focus colour`);
      else assert.notEqual(focused, time.background, `${path.basename(theme)} at ${width}: a focused Starts At ${i / 2 + 1} must look focused`);
    }
    checked++;
  }
} finally {
  fs.rmSync(work, {recursive: true, force: true});
}
console.log(`settings sections keep a gap under their last control, the replication keys wrap, and Starts At looks like a text box: ${checked} renders in ${themes.length} themes, phone and desktop`);
