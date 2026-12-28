// Settings' Replicate To Other Servers with a server and a host, as the page and zfsmReplicaServersHtml make it, with its script, in every Unraid theme at phone and desktop width.
// Usage: servers_render_test.cjs <webgui-tree>; php and ssh-keygen on PATH, CHROME to override the browser.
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
const cut = (text, start, end) => { const from = text.indexOf(start); assert.ok(from >= 0, 'not in the page: ' + start); return text.slice(from, text.indexOf(end, from)); };
const script = cut(page, '// Replicate To Other Servers:', '</script>');

const work = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-servers-'));
let checked = 0;
try {
  // A server, a host, and one with the longest name, address, user and port allowed; a real key; ip answers as Unraid's does.
  const ssh = path.join(work, 'ssh'), bin = path.join(work, 'bin');
  fs.mkdirSync(bin);
  fs.mkdirSync(path.join(work, 'jobs'));
  fs.writeFileSync(path.join(bin, 'ip'), '#!/bin/sh\necho "$3 dev br0 src 192.168.100.105 uid 0"\n', {mode: 0o755});
  fs.writeFileSync(path.join(work, 'ident.cfg'), 'NAME="tower-of-backups"\n');
  const key = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHwdIausNEPnAJgtomzVsSoe8NyNhe7L/745s7iIuKjF';
  const [keyHtml, serversHtml] = JSON.parse(execFileSync('php', ['-n', '-d', 'display_errors=stderr', '-r', `function publish($c, $m) {} require $argv[1]; $GLOBALS['zfsm_ssh_dir'] = $argv[2]; $GLOBALS['zfsm_ident_file'] = $argv[5];
    $made = zfsmReplicaKeyMake(); if (isset($made['error'])) { fwrite(STDERR, $made['error']); exit(1); }
    foreach (array('remotes', 'hosts') as $i => $list) file_put_contents($argv[2].'/'.$list.'.json', $argv[3 + $i]);
    echo json_encode(array(zfsmReplicaKeyHtml(), zfsmReplicaServersHtml()));`, path.join(plugin, 'backend/ZFSMOperations.php'), ssh,
  JSON.stringify([{name: 'tower', host: '10.0.20.11', port: 22, key}]), JSON.stringify([{name: 'box', host: '192.168.100.121', port: 22, user: 'backup', key}, {name: 'h'.repeat(64), host: '2001:db8:1111:2222:3333:4444:5555:6666', port: 65535, user: 'u'.repeat(32), key}]), path.join(work, 'ident.cfg')],
  {encoding: 'utf8', env: {...process.env, ZFSM_TEST_BIN_DIR: bin, ZFSM_TEST_JOB_DIR: path.join(work, 'jobs')}}));
  const block = cut(page, '<div class="zfsm-send-block">', '\n').replace('<?=zfsmReplicaKeyHtml()?>', keyHtml).replace('<?=zfsmReplicaServersHtml()?>', serversHtml);
  const add = cut(page, '<dl class="zfsm-send-add">', '\n').replace(/_\((.*?)\)_/g, '$1');
  assert.ok(!(block + add).includes('<?'), 'no PHP is left in the section');

  for (const theme of ['black', 'white', 'azure', 'gray']) for (const width of [500, 1280]) {
    const found = sheets(path.join(dynamix, 'styles'), theme, 'main');
    assert.ok(found.some(file => file.includes(theme)), `no ${theme} theme in this webGUI`);
    const file = path.join(work, `servers-${theme}-${width}.html`);
    fs.writeFileSync(file, `<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
${found.map(sheet => `<link rel="stylesheet" href="file://${sheet}">`).join('\n')}
<link rel="stylesheet" href="file://${plugin}/styles/zfsm-forms.css">
<link rel="stylesheet" href="file://${plugin}/assets/sweetalert2.min.css">
<link rel="stylesheet" href="file://${plugin}/styles/zfsm-dialogs.css">
<style>*,*::before,*::after{animation:none!important;transition:none!important}</style>
<script src="file://${path.join(dynamix, 'javascript/dynamix.js')}"></script>
${['assets/sweetalert2.all.min.js', 'frontend/ZFSMDialogs.js', 'frontend/ZFSMImpact.js', 'frontend/ZFSMForm.js'].map(name => `<script src="file://${plugin}/${name}"></script>`).join('\n')}
</head><body><details class="zfsm-section" open><summary>Replicate To Other Servers</summary>
${block}
${add}
</details>
<script>${script}</script>
<script>
window.addEventListener('load', () => {
  const answers = {replicatest: post => post.list === 'hosts' ? {said: 'Ready: copies to datasets (OpenZFS 2.4.4) and to folders (rsync 3.5.0), as backup-operator through sudo'}
    : {error: 'tower does not accept this server\\'s key: copy its Key Line, in Settings here, into its root user\\'s SSH authorized keys, and Apply there', refused: true},
    replicakey: () => ({key_html: '', servers_html: document.getElementById('zfsm-send-servers').innerHTML}),
    replicascan: () => ({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:4tWkPm8qLzV1c9eXyR0bGh7sJd2uNf5oTa3iKw6ZxQE'})};
  window.zfsmSendPost = (post, then) => then(answers[post.cmd](post));
  const box = element => element.getBoundingClientRect(), shown = element => element.getClientRects().length > 0;
  const inside = (element, outer) => box(element).left >= box(outer).left - 1 && box(element).right <= box(outer).right + 1;
  const wide = () => document.documentElement.scrollWidth - document.documentElement.clientWidth;
  const section = document.querySelector('.zfsm-section'), scroll = document.querySelector('.zfsm-table-scroll'), button = (row, value) => row.querySelector('button[value="' + value + '"]');
  const rows = [...document.querySelectorAll('.zfsm-send-table tbody')];
  const out = {start: {blank: Math.round(box(document.getElementById('zfsm-send-key').parentElement).height), wide: wide(), scroll: scroll.scrollWidth - scroll.clientWidth, shownLines: rows.map(row => shown(row.querySelector('.zfsm-send-line'))), user: shown(document.getElementById('zfsm-send-user'))}};
  // How many lines an ordinary name and address take, the user's name on its own at most, and the space right of the kind.
  const lines = (node, from) => { const text = document.createRange(); text.setStart(node, from); text.setEnd(node, node.length); return new Set([...text.getClientRects()].map(part => Math.round(part.top))).size; };
  const whole = row => { const [, name, address] = row.querySelectorAll('td'), last = [...address.childNodes].filter(node => node.nodeType === 3).pop(); return [lines(name.firstChild, 0), lines(last, 0)]; };
  const kindGap = row => Math.round(box(row).right - box(row.querySelector('.zfsm-sched-what')).right);
  // Without the longest one, which widens their columns.
  const wholes = () => { rows[2].style.display = 'none'; const each = rows.slice(0, 2).map(whole); rows[2].style.display = ''; return each; };
  out.whole = wholes();
  out.kind = rows.map(kindGap);
  out.icons = rows.map(row => {
    const icons = [...row.querySelectorAll('.zfsm-sched-buttons button')];
    return {names: icons.map(icon => icon.value), tops: new Set(icons.map(icon => Math.round(box(icon).top))).size, inside: icons.every(icon => inside(icon, scroll)),
      glyphs: icons.every(icon => getComputedStyle(icon.firstElementChild, '::before').content.length === 3)};
  });
  // The name each icon shows with keyboard focus: in its own cell and in view, at one of the icon's sides, above it; on a phone's card, below it.
  out.focus = rows.flatMap(row => [...row.querySelectorAll('.zfsm-sched-buttons button')]).map(icon => {
    icon.focus({focusVisible: true});
    const names = [...document.querySelectorAll('.zfsm-sched-buttons small')].filter(shown), name = names[0];
    if (names.length !== 1) return names.length + ' names';
    const at = box(name), of = box(icon), view = box(scroll), cell = box(icon.closest('td'));
    if (at.left < cell.left || at.right > cell.right || at.top < view.top || at.bottom > view.bottom) return name.textContent + ' out of view';
    return (matchMedia('(max-width:768px)').matches ? at.top >= of.bottom : at.bottom <= of.top) && [at.left - of.left, at.right - of.right].some(off => Math.abs(off) < 1) ? name.textContent : name.textContent + ' not at its icon';
  });
  document.activeElement.blur();
  rows.forEach(row => button(row, 'Test').click());
  out.test = rows.slice(0, 2).map(row => { const cell = row.querySelector('.zfsm-send-test'); return {text: cell.textContent, icon: getComputedStyle(cell.querySelector('i')).color, inside: inside(cell.lastElementChild, scroll), line: shown(row.querySelector('.zfsm-send-line'))}; });
  out.wholeTested = wholes();
  button(rows[1], 'Key Line').click();
  button(rows[2], 'Key Line').click();
  out.line = rows.map(row => {
    const panel = row.querySelector('.zfsm-send-panel'), field = panel.querySelector('input'), copy = panel.querySelector('button');
    return {inside: [field, copy, panel.querySelector('.zfsm-send-print')].every(part => shown(part) && inside(part, panel)), field: Math.round(box(field).width), below: box(copy).top >= box(field).bottom};
  });
  $('#zfsm-send-list').val('hosts').trigger('change');
  $('#zfsm-send-host').val('192.168.100.122');
  zfsmSendScan();
  const fields = [...document.querySelectorAll('.zfsm-send-fields label')], card = document.querySelector('.zfsm-send-add');
  out.add = {fields: fields.map(field => shown(field) && inside(field, card)), bottoms: new Set(fields.map(field => Math.round(box(field.lastElementChild).bottom))).size, tops: new Set(fields.map(field => { const name = document.createRange(); name.selectNode(field.firstChild); return Math.round(box(name).top); })).size, found: document.getElementById('zfsm-send-found').textContent,
    inside: [...document.querySelectorAll('#zfsm-send-found *')].every(part => inside(part, card)), add: document.querySelector('#zfsm-send-found input[type=button]').disabled};
  out.end = {wide: wide(), scroll: scroll.scrollWidth - scroll.clientWidth, card: [Math.round(box(card).left - box(section).left), Math.round(box(section).right - box(card).right)]};
  zfsmSendKey();
  const made = document.createRange(); made.selectNodeContents(document.getElementById('zfsm-send-key-status'));
  out.key = {said: made.toString(), gap: Math.round(box(document.querySelector('.zfsm-send-table')).top - box(made).bottom)};
  const pre = document.createElement('pre'); pre.id = 'zfsm-result'; pre.hidden = true; pre.textContent = JSON.stringify(out);
  document.documentElement.appendChild(pre);
});
</script></body></html>`);
    const dom = execFileSync(chrome, ['--headless=new', '--disable-gpu', '--no-sandbox', '--allow-file-access-from-files', `--user-data-dir=${path.join(work, 'profile')}`,
      `--window-size=${width},900`, '--virtual-time-budget=3000', '--dump-dom', `file://${file}`], {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], maxBuffer: 50 * 1024 * 1024});
    const match = dom.match(/<pre id="zfsm-result"[^>]*>([^<]+)<\/pre>/);
    const at = `${theme} at ${width}`;
    assert.ok(match, `${at}: the section did not render, or its script failed`);
    const seen = JSON.parse(match[1].replace(/&quot;/g, '"').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'));
    assert.equal(seen.start.blank, 0, `${at}: a server that has its key shows ${seen.start.blank}px of blank line above the table`);
    assert.deepEqual([seen.start.wide <= 0, seen.start.scroll <= 0, seen.start.shownLines, seen.start.user], [true, true, [false, false, false], false], `${at}: all of it is in view, each line and a server's User hidden`);
    assert.deepEqual([seen.whole, seen.wholeTested], Array(2).fill(Array(2).fill([1, 1])), `${at}: an ordinary name and address stay whole, beside Test's answers too`);
    if (width === 500) assert.ok(seen.kind.every(gap => gap <= 20), `${at}: each kind is at its card's right edge: ${seen.kind}`);
    assert.deepEqual(seen.icons, Array(3).fill({names: ['Key Line', 'Test', 'Remove'], tops: 1, inside: true, glyphs: true}), `${at}: three icons on one line, in view`);
    assert.deepEqual(seen.focus, Array(3).fill(['Key Line', 'Test', 'Remove']).flat(), `${at}: keyboard focus names each icon`);
    assert.deepEqual(seen.test, [
      {text: ' Test failedtower does not accept this server\'s key: copy its Key Line, in Settings here, into its root user\'s SSH authorized keys, and Apply there', icon: 'rgb(226, 40, 40)', inside: true, line: true},
      {text: ' ReadyCopies to datasets (OpenZFS 2.4.4) and to folders (rsync 3.5.0), as backup-operator through sudo', icon: 'rgb(79, 138, 16)', inside: true, line: false}], `${at}: Test says red or green, and a refused key opens its line`);
    assert.deepEqual(seen.line.map(line => [line.inside, line.field > 250, line.below]), Array(3).fill([true, true, width === 500]), `${at}: the line, Copy and the host key are in the panel; on a phone Copy is below the line: ${JSON.stringify(seen.line)}`);
    assert.deepEqual([seen.add.fields, seen.add.inside, seen.add.add], [Array(5).fill(true), true, true], `${at}: each field, a host's User too, and the host key read are in the card, and Add waits for the match`);
    assert.match(seen.add.found, /^192\.168\.100\.122 answered with this host keySHA256:4tWkPm8qLzV1c9eXyR0bGh7sJd2uNf5oTa3iKw6ZxQEOn that host, run ssh-keygen -lf \/etc\/ssh\/ssh_host_ed25519_key\.pub and compare\./, at);
    if (width === 1280) assert.deepEqual([seen.add.bottoms, seen.add.tops], [1, 1], `${at}: the fields and their names line up`);
    assert.deepEqual([seen.end.wide <= 0, seen.end.scroll <= 0, seen.end.card[0] === seen.end.card[1]], [true, true, true], `${at}: with all of it open it is still in view: ${JSON.stringify(seen.end)}`);
    assert.equal(seen.key.said, 'This server has its key. Each server and host needs its line, shown below.', at);
    assert.ok(seen.key.gap >= 8 && seen.key.gap <= 24, `${at}: ${seen.key.gap}px between what Make This Server's Key said and the table`);
    checked++;
  }
  assert.equal(checked, 8);
  console.log(`servers list render tests passed: ${checked} pages`);
} finally {
  fs.rmSync(work, {recursive: true, force: true});
}
