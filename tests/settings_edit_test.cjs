// The Settings page's own scripts, as classic scripts in page order on this Unraid version's jQuery, and Edit in its schedule list.
// Usage: settings_edit_test.cjs <webgui-tree>
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM, VirtualConsole} = require('jsdom');
const {execFileSync} = require('node:child_process');
const tree = path.resolve(process.argv[2]);
const jquery = [path.join(tree, 'emhttp/plugins/dynamix/javascript/dynamix.js'), path.join(tree, 'plugins/dynamix/javascript/dynamix.js')].find(fs.existsSync);
assert.ok(jquery, 'no dynamix.js (Unraid jQuery) under ' + tree);
const root = path.join(__dirname, '../zfs.master');
const source = fs.readFileSync(path.join(root, 'ZFSMasterSettings.page'), 'utf8').split('\n---\n').slice(1).join('\n---\n');

// The page, with the file names given to autov and {} for its other PHP; and its scripts in page order, one with a src read from its file.
const page = new JSDOM('<!doctype html><body>' + source.replace(/<\?php autov\('([^']+)'\); \?>/g, '$1').replace(/<\?[\s\S]*?\?>/g, '{}')).window.document;
const scripts = [...page.scripts].map(script => {
  script.remove();
  const src = script.getAttribute('src') || '';
  return src ? fs.readFileSync(src.startsWith('/webGui/') ? path.join(path.dirname(jquery), path.basename(src)) : path.join(root, src.replace('/plugins/zfs.master/', '')), 'utf8') : script.textContent;
});
assert.ok(scripts.length > 5, 'the page loads its scripts');

const thrown = [];
const virtualConsole = new VirtualConsole().forwardTo(console, {jsdomErrors: 'none'});
virtualConsole.on('jsdomError', error => thrown.push(String(error.cause?.message ?? error.message)));
const {window} = new JSDOM('<!doctype html><body>' + page.body.innerHTML + '</body>', {url: 'http://localhost/', runScripts: 'dangerously', pretendToBeVisual: true, virtualConsole});
const {document} = window;
window.matchMedia = () => ({matches: false, addEventListener() {}, removeEventListener() {}});
window.scrollTo = () => {};
const scrolled = [];
window.HTMLElement.prototype.scrollIntoView = function() { scrolled.push(this.id); };
const run = code => { document.body.appendChild(document.createElement('script')).textContent = code; };
run(fs.readFileSync(jquery, 'utf8'));
const posts = [];
// As jQuery: a post that asks for JSON gets its answer read, any other the text.
window.$.post = (url, data, done, type) => {
  const request = window.$.Deferred();
  // The names Copy Under offers, which Schedules asks for as it opens: never answered here.
  if (data.cmd === 'datasetnames') return request.promise();
  posts.push({url, data: {...data}, answer: reply => done(type === 'json' ? reply : JSON.stringify(reply)), fail: () => request.reject()});
  return request.promise();
};
scripts.forEach(run);
assert.deepEqual(thrown, [], 'no script of the page fails to load, such as on a name another one declares');

const $ = window.$;
const rows = jobs => execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; $jobs = array_column(json_decode($argv[2], true), null, "id");'
  + ' echo "<table>"; foreach ($jobs as $job) echo zfsmScheduleRowHtml($job, $jobs, array("snap_pattern" => "Ymd-His", "snap_prefix" => "", "snap_utc" => "1"), time()); echo "</table>";',
  path.join(root, 'backend/ZFSMOperations.php'), JSON.stringify(jobs)], {encoding: 'utf8'});
const job = fields => ({server: '', every: 'hourly', minute: 5, hour: 0, days: [0, 1, 2, 3, 4, 5, 6], keep: 0, ...fields});
const every = [job({id: '0a000001', dataset: '', dest: ''}), job({id: '0a000002', dataset: '', dest: 'backup/'}), job({id: '0a000003', dataset: '', dest: '/mnt/disk1/backup', folder: 'mirror'})];
const snapshots = job({id: '0b000001', dataset: 'tank/data', dest: ''});
const copies = job({id: '0b000002', dataset: 'tank/data', dest: 'backup/'});
const none = job({id: '0b000003', dataset: 'tank/app', dest: '/mnt/disk1/backup', folder: 'mirror', every: 'none'});
const repeat = job({id: '0b000004', dataset: 'tank/data', dest: 'backup/one'});
const list = rows([...every, snapshots, copies, none, repeat]);
const show = html => { document.getElementById('zfsm-schedules').innerHTML = html; posts.length = 0; };
const edits = () => [...document.querySelectorAll('#zfsm-schedules button[value=Edit]')];
const edit = id => edits().find(button => button.dataset.id === id);
const status = () => [document.getElementById('zfsm-schedules-status').textContent, document.getElementById('zfsm-schedules-status').style.color];
const off = () => ['zfsm-snapsched-save', 'zfsm-copysched-save', 'zfsm-foldersched-save'].map(id => document.getElementById(id))
  .concat([...document.querySelectorAll('#zfsm-schedules button')]).map(button => button.disabled);
const asked = () => posts.map(post => post.data.cmd);
const focused = () => [document.activeElement.value, document.activeElement.dataset.id];
// jsdom runs no animation: end a closing dialog's, as a browser does, or it never closes.
const settle = async () => {
  for (let i = 0; i < 5; i++) {
    await new Promise(resolve => window.setTimeout(resolve, 0));
    document.querySelector('.swal2-popup.swal2-hide')?.dispatchEvent(new window.Event('animationend'));
  }
};
const title = () => document.querySelector('.swal2-container') ? window.Swal2.getTitle().textContent : null;
const answer = async reply => { posts.at(-1).answer(reply); await settle(); };
const part = {time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '', cron: ''};
const preview = {every: 'hourly', ...part, note: '', before: '', after: '', inherited: 'Snapshot Every Dataset, which is off', warning: {fact: 'tank/data has Sanoid or Syncoid snapshots', impact: 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', guide: 'sanoid-or-syncoid-snapshots'}, skipped: '', take_over: true,
  copies: {every: 'default', ...part, copy_keeps: '', under: '', server: '', servers: [], hosts: [], servers_error: '', inherited: 'Replicate Every Dataset, which is off', skipped: ''},
  folders: {own: [], above: []}, others: []};
const press = async button => { button.focus(); button.click(); await settle(); };
const open = async (id = '0b000001') => {
  show(list);
  await press(edit(id));
  await answer(preview);
};

(async () => {
  // Every Dataset's: its fields above, by the ids the page has.
  show(list);
  assert.deepEqual(edits().map(button => button.dataset.id), [undefined, undefined, undefined, '0b000001', '0b000002', '0b000003', '0b000004'], 'each row has Edit');
  for (const [index, id] of ['zfsm-snapsched-every', 'zfsm-copysched-every', 'zfsm-foldersched-every'].entries()) {
    await press(edits()[index]);
    assert.deepEqual([document.activeElement.id, scrolled.at(-1), posts.length, title()], [id, id, 0, null], 'Every Dataset\'s Edit scrolls to its Repeat and puts focus there, with nothing asked');
  }

  // A dataset's own: its Schedules dialog, with the list's buttons off until the list is read again.
  await press(edit('0b000002'));
  assert.deepEqual([posts[0].url, posts[0].data, new Set(off())], ['/plugins/zfs.master/backend/ZFSMAdmin.php', {cmd: 'previewschedules', zdataset: 'tank/data'}, new Set([true])],
    'Edit asks what its dataset has, with the Saves and the list\'s buttons off');
  await answer(preview);
  assert.equal(title(), 'Schedulestank/data', 'its Schedules dialog opens');
  document.getElementById('zfsm-schedules-status').textContent = 'An older answer';
  window.Swal2.clickCancel();
  await settle();
  assert.deepEqual([title(), asked()], [null, ['previewschedules', 'schedulelist']], 'Cancel closes it and reads the list again');
  await answer({schedules_html: rows([copies, snapshots, none])});
  assert.deepEqual([focused(), status(), edits().length, new Set(off())], [['Edit', '0b000002'], ['', ''], 3, new Set([false])],
    'the list it answers shows, its buttons and the Saves on, the line under it cleared, and focus on the same schedule\'s Edit, wherever its row now is');
  for (const [how, close] of [['Esc', () => window.Swal2.getPopup().dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}))], ['a click outside', () => document.querySelector('.swal2-container').click()]]) {
    await open();
    close();
    await settle();
    assert.deepEqual([title(), asked()], [null, ['previewschedules', 'schedulelist']], how + ' too');
  }

  // Save: the list only once its result closes, focus on the row now in its place when its own is gone.
  await open();
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual([asked(), posts.at(-1).data.zdataset, posts.at(-1).data.every], [['previewschedules', 'scheduledataset'], 'tank/data', 'hourly'], 'Save sends its fields');
  await answer({said: 'Saved: tank/data follows none', schedules_html: 'not this one'});
  assert.deepEqual([title(), asked().length], ['Schedules Result', 2], 'its result shows, the list not read yet');
  window.Swal2.clickConfirm();
  await settle();
  assert.equal(asked().at(-1), 'schedulelist', 'closing the result reads it');
  await answer({schedules_html: rows([...every, copies, none])});
  assert.deepEqual(focused(), ['Edit', '0b000002'], 'a schedule gone leaves focus on the Edit of the row now in its place');
  await open();
  window.Swal2.clickCancel();
  await settle();
  await answer({schedules_html: rows([repeat])});
  assert.deepEqual(focused(), ['Edit', '0b000004'], 'a repeat set in Replicate\'s too');
  show(rows([...every, snapshots]));
  await press([...document.querySelectorAll('#zfsm-schedules button[value=Remove]')].at(-1));
  assert.deepEqual([title(), window.Swal2.getHtmlContainer().textContent, asked()], ['Remove Scheduletank/data and below', 'The snapshot schedule of tank/data, every hour at :05. Only the schedule is removed, not the snapshots or copies it made. With it removed, the datasets it covers follow Snapshot Every Dataset, every hour at :05; it keeps all it takes.', []], 'Remove asks first, saying what goes');
  window.Swal2.clickCancel();
  await settle();
  assert.deepEqual([title(), asked(), focused()], [null, [], ['Remove', '0b000001']], 'Cancel sends nothing and leaves focus on Remove');
  await press(document.activeElement);
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual([title(), asked(), posts[0].data.id], [null, ['scheduleremove'], '0b000001'], 'Remove sends its id');
  document.activeElement.blur();
  await answer({schedules_html: rows(every)});
  assert.deepEqual(focused(), ['Run Now', '0a000003'], 'after a Remove, on the first button of a row with no Remove');

  // A repeat set in Replicate: its own dialog, which asks nothing first; saved, the list its answer holds shows, focus on its Edit.
  show(list);
  await press(edit('0b000004'));
  assert.deepEqual([title(), posts.length, document.getElementById('zfsm-change-every').value], ['Edit Scheduletank/data', 0, 'hourly'], 'a repeat\'s Edit opens with its Repeat');
  document.getElementById('zfsm-change-every').value = 'start';
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual([posts[0].data.cmd, posts[0].data.id, posts[0].data.every, new Set(off())], ['schedulerepeat', '0b000004', 'start', new Set([true])], 'Save sends it, with the list\'s buttons off');
  await answer({schedules_html: rows([{...repeat, every: 'start'}, snapshots])});
  assert.deepEqual([title(), asked().length, focused(), status(), new Set(off())], [null, 1, ['Edit', '0b000004'], ['', ''], new Set([false])], 'saved, it closes, with focus on its Edit');

  // Monthly opens from its cron line, and Save sends the same line; one on a day not every month has stays Custom (cron).
  const change = id => document.getElementById('zfsm-change-' + id);
  const changeRows = () => ['days', 'date', 'time', 'cron'].filter(id => change(id + '-row').style.display !== 'none');
  for (const [cron, when, opens] of [['0 3 1 * *', 'on day 1 of each month at 03:00', ['monthly', '1', '03:00', ['date', 'time']]], ['59 23 28 * *', 'on day 28 of each month at 23:59', ['monthly', '28', '23:59', ['date', 'time']]],
    ['5 0 15 * *', 'on day 15 of each month at 00:05', ['monthly', '15', '00:05', ['date', 'time']]], ['0 3 29 * *', 'on the cron line 0 3 29 * *', ['cron', '1', '00:00', ['cron']]]]) {
    show(rows([{...repeat, every: 'cron', cron}]));
    await press(edit('0b000004'));
    assert.deepEqual([change('every').value, change('date').value, change('time').value, changeRows()], opens, cron + ' opens with its fields');
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([posts[0].data.when, posts[0].data.every, posts[0].data.time], [when, 'cron', cron], cron + ' is sent as it was saved');
    await answer({schedules_html: list});
  }

  // Its own dialogs take its place and open it again: the list is read once, when Schedules closes.
  await open();
  document.getElementById('zfsm-folder-add').click();
  await settle();
  assert.deepEqual([title(), asked()], ['Folder Copytank/data', ['previewschedules']], 'Folder Copy in its place reads no list');
  window.Swal2.clickCancel();
  await settle();
  await answer(preview);
  assert.deepEqual([title(), asked()], ['Schedulestank/data', ['previewschedules', 'previewschedules']], 'its Cancel opens Schedules again');
  document.getElementById('zfsm-schedules-take-over').click();
  await answer({can_proceed: true, plan: 'p', keep: '', allow: []});
  assert.equal(title(), 'Take over tank/data?');
  window.Swal2.clickConfirm();
  await settle();
  await answer({said: 'tank/data taken over', error: ''});
  await answer(preview);
  assert.deepEqual([title(), asked()], ['Schedulestank/data', ['previewschedules', 'previewschedules', 'previewtakeover', 'takeover', 'previewschedules']], 'as does Take Over, once done');
  window.Swal2.clickCancel();
  await settle();
  assert.equal(asked().filter(cmd => cmd === 'schedulelist').length, 1, 'then Cancel reads the list, once');

  // Nothing to open: why, then the list; one that can't be read says so and keeps what it shows.
  for (const [how, refuse, why] of [['a refusal', () => answer({failed: {request: 'Invalid dataset name'}}), 'Invalid dataset name'],
    ['a request that fails', async () => { posts.at(-1).fail(); await settle(); }, 'The request failed.']]) {
    show(list);
    await press(edit('0b000001'));
    await refuse();
    assert.equal(window.Swal2.getHtmlContainer().textContent, why, how + ' says why');
    window.Swal2.clickConfirm();
    await settle();
    assert.equal(asked().at(-1), 'schedulelist', how + ': closing it reads the list, and turns its buttons on');
  }
  posts.at(-1).fail();
  await settle();
  assert.deepEqual([status(), edits().length, new Set(off()), focused()], [['This list may be out of date. No answer from this server: reload the page', 'rgb(226, 40, 40)'], 7, new Set([false]), ['Edit', '0b000001']],
    'a list that can\'t be read says so in red and stays, with its buttons on and focus on the Edit pressed');

  // An answer that beats the closing dialog's animation still gets focus to the row, and it stays once the dialog is gone; focus moved elsewhere stays there.
  await open();
  window.Swal2.clickCancel();
  await new Promise(resolve => window.setTimeout(resolve, 0));
  assert.ok(document.activeElement.closest('.swal2-hide'), 'the closing dialog still holds focus');
  posts.at(-1).answer({schedules_html: rows([snapshots])});
  assert.deepEqual(focused(), ['Edit', '0b000001'], 'focus goes to the row from a dialog still closing');
  await settle();
  await new Promise(resolve => window.setTimeout(resolve, 150));
  assert.deepEqual([title(), focused()], [null, ['Edit', '0b000001']], 'and stays there once it is gone');
  await open();
  window.Swal2.clickCancel();
  await settle();
  document.getElementById('zfsm-copysched-keep').focus();
  await answer({schedules_html: rows([snapshots])});
  assert.equal(document.activeElement.id, 'zfsm-copysched-keep', 'focus moved while the list is read stays');
  assert.deepEqual(thrown, [], 'nothing threw');
  console.log('settings edit tests passed on jQuery ' + $.fn.jquery);
  process.exit(0);
})().catch(error => { console.error(error); process.exit(1); });
