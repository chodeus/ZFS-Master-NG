// The page's own dialog handlers on this Unraid version's jQuery and the bundled library: each reads back the controls it drew.
// Usage: page_dialog_test.cjs <webgui-tree>
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const {JSDOM, VirtualConsole} = require('jsdom');
const tree = path.resolve(process.argv[2]);
const jquery = [path.join(tree, 'emhttp/plugins/dynamix/javascript/dynamix.js'), path.join(tree, 'plugins/dynamix/javascript/dynamix.js')].find(fs.existsSync);
assert.ok(jquery, 'no dynamix.js (Unraid jQuery) under ' + tree);
const root = path.resolve(process.argv[3] || path.join(__dirname, '../zfs.master'));
const page = fs.readFileSync(path.join(root, 'ZFSMaster.page'), 'utf8');
const base = fs.readFileSync(path.join(root, 'include/ZFSMBase.php'), 'utf8');
const adminUrl = '/plugins/' + base.match(/\$plugin = "([^"]+)"/)[1] + base.match(/\$urlzmadmin = "\/plugins\/"\.\$plugin\."([^"]+)"/)[1];

function handlers(from, to) {
  const start = page.indexOf(from);
  const end = page.indexOf(to, start);
  assert.ok(start > 0 && end > start, from + ' found in ZFSMaster.page');
  const code = page.slice(start, end).replaceAll('<?=$urlzmadmin?>', '/zfsm-admin').replaceAll('<?=$urladmindatasetsnaps?>', '/zfsm-snaps').replaceAll('<?=$urlpoolinfo?>', '/zfsm-pool');
  assert.equal(code.includes('<?'), false, 'unhandled PHP in ' + from);
  return code;
}

// jsdom only prints an error a handler throws; a step checks those since it began, and the end all of them.
const thrown = [];
const virtualConsole = new VirtualConsole().forwardTo(console);
virtualConsole.on('jsdomError', error => { if (error.type === 'unhandled-exception') thrown.push(error.message); });
const dom = new JSDOM('<!doctype html><body></body>', {url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole});
const {window} = dom;
window.matchMedia = () => ({matches: false, addEventListener() {}, removeEventListener() {}});
window.eval(fs.readFileSync(jquery, 'utf8'));
window.eval(fs.readFileSync(path.join(path.dirname(jquery), 'jquery.filetree.js'), 'utf8'));
for (const file of ['assets/sweetalert2.all.min.js', 'frontend/ZFSMDialogs.js']) window.eval(fs.readFileSync(path.join(root, file), 'utf8'));
const pageFiles = ['ZFSMSize.js', 'ZFSMFrontEnd.js', 'ZFSMDiagRecord.js', ...require('./dialog_files.cjs')];
const loaded = [...page.matchAll(/autov\('\/plugins\/zfs\.master\/frontend\/(ZFSM\w+\.js)'\)/g)].map(match => match[1]);
assert.deepEqual(loaded.filter(file => pageFiles.includes(file)), pageFiles, 'ZFSMaster.page loads each file in pageFiles, in this order');
// As classic scripts, which share their consts, as window.eval does not.
for (const file of pageFiles) vm.runInContext(fs.readFileSync(path.join(root, 'frontend', file), 'utf8'), dom.getInternalVMContext());
window.eval(handlers('function getPropertyEditHTML(', 'function adminDatasetSnaps('));
window.eval(handlers('function renameDataset(', 'function addDirectoryListing('));
window.eval(handlers('function moveDirectory(', 'function convertDirectory('));

const posts = [], replies = [], urls = [];
let properties = {};
let convertPreview = {can_proceed: true, clones: true, blocker: '', turns_on: ''};
let rewritePreview = {};
let replicateAnswer = () => ({});
let schedulePreview = {};
let scheduleAnswer = null;
let scheduleConvert = {};
let takeOverPreview = {};
let takeOverAnswer = {};
let folderAnswer = null;
let folderDone = null;
let discardAnswer = null;
let keepAnswer = null;
let promoteAnswer = null;
let switchBackReview = {};
let switchBackAnswer = null;
let permanentReview = {};
let permanentAnswer = null;
let lockReview = {};
let destroyReview = {};
// Answers held back to arrive late, as a slow plan would.
const lateAnswers = [];
let holdReplicate = false;
// Each dialog that offers this server's datasets asks for their names beside what its steps count: namesAsked holds each answer back while names is null, to give or to fail.
const namesAsked = [];
let names = [];
window.$.post = (url, data, done) => {
  if (data.cmd === 'datasetnames') {
    const request = window.$.Deferred();
    if (names === null) namesAsked.push({url, answer: reply => done(JSON.stringify(reply)), fail: () => request.reject()});
    else done(JSON.stringify({names}));
    return request.promise();
  }
  posts.push({...data});
  urls.push([url, data.cmd]);
  if (data.cmd === 'getdatasetproperties') done(JSON.stringify(properties));
  if (data.cmd === 'previewrewrite') done(JSON.stringify(rewritePreview));
  if (data.cmd === 'previewreplicate') { const answer = () => done(JSON.stringify(replicateAnswer(data))); if (holdReplicate) lateAnswers.push(answer); else answer(); }
  if (data.cmd === 'previewconvert') done(JSON.stringify(convertPreview));
  if (data.cmd === 'previewschedules') done(JSON.stringify(schedulePreview));
  if (data.cmd === 'previewscheduleconvert') done(JSON.stringify(scheduleConvert));
  if (data.cmd === 'scheduledataset' && scheduleAnswer !== null) done(scheduleAnswer);
  if (data.cmd === 'previewtakeover') done(JSON.stringify(takeOverPreview));
  if (data.cmd === 'takeover') done(JSON.stringify(takeOverAnswer));
  if (['schedulefolder', 'schedulefolderout', 'scheduleremove'].includes(data.cmd)) { folderDone = done; if (folderAnswer !== null) done(folderAnswer); }
  if (data.cmd === 'discardpreview' && discardAnswer !== null) done(discardAnswer);
  if (data.cmd === 'keeppreview' && keepAnswer !== null) done(keepAnswer);
  if (data.cmd === 'promotedataset' && promoteAnswer !== null) done(promoteAnswer);
  if (data.cmd === 'previewswitchback') done(JSON.stringify(switchBackReview));
  if (data.cmd === 'switchback' && switchBackAnswer !== null) done(switchBackAnswer);
  if (data.cmd === 'previewpermanent') done(JSON.stringify(permanentReview));
  if (data.cmd === 'makepermanent' && permanentAnswer !== null) done(permanentAnswer);
  if (data.cmd === 'previewlock') done(JSON.stringify(lockReview));
  if (data.cmd === 'previewdestroy') done(JSON.stringify(destroyReview));
  const reply = window.$.Deferred();
  replies.push(reply);
  return reply.promise();
};
// What a field offers in its list, null with none.
const offered = id => { const list = window.document.getElementById(window.document.getElementById(id).getAttribute('list')); return list && Array.from(list.options, option => option.value); };
const settle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => window.setTimeout(resolve, 0)); };
const shown = () => window.document.querySelector('.swal2-html-container');
async function open(handler, ...args) {
  window[handler](...args);
  await settle();
  assert.equal(shown().style.display, 'grid', handler + ' lost the page grid layout of its dialog');
  return shown();
}
async function confirm() {
  window.Swal2.clickConfirm();
  await settle();
  return posts.at(-1);
}

(async () => {
  const rename = await open('renameDataset', 'tank/data');
  const name = rename.querySelector('input[type="mytext"]');
  name.value = '';
  posts.length = 0;
  await confirm();
  assert.equal(posts.length, 0, 'an empty name must not be sent');
  assert.match(window.document.querySelector('.swal2-validation-message').textContent, /Enter a value for the dataset name/);
  name.value = 'tank/renamed';
  rename.querySelector('input[type="checkbox"]').checked = true;
  assert.deepEqual(await confirm(), {cmd: 'renamedataset', zdataset: 'tank/data', newname: 'tank/renamed', force: 1});

  // Take Snapshot: the cursor starts in the note, Enter there takes it, and the note and the box go as given; none is an empty note.
  window.eval(handlers('function takeDatasetSnapshot(', 'function getPropertyEditHTML('));
  window.takeDatasetSnapshot('tank/data');
  await settle();
  const snapshotNote = window.document.getElementById('zfsm-snapshot-note');
  assert.equal(window.document.activeElement, snapshotNote, 'the cursor starts in the note');
  snapshotNote.value = 'Before the Nextcloud update';
  window.document.getElementById('zfsm-snapshot-recursive').checked = true;
  posts.length = 0;
  snapshotNote.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Enter', isComposing: true, bubbles: true}));
  snapshotNote.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Enter', keyCode: 229, bubbles: true}));
  await settle();
  assert.deepEqual([posts, window.Swal2.getPopup().classList.contains('swal2-hide')], [[], false], 'an Enter that picks an input method\'s word takes nothing, and the dialog stays open');
  snapshotNote.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
  await settle();
  assert.deepEqual(posts, [{cmd: 'snapshotdataset', zdataset: 'tank/data', recursive: 1, note: 'Before the Nextcloud update'}], 'Enter in the note takes the snapshot with it');
  window.takeDatasetSnapshot('tank/data');
  await settle();
  assert.deepEqual(await confirm(), {cmd: 'snapshotdataset', zdataset: 'tank/data', recursive: 0, note: ''}, 'no note and the box off');

  properties = {compression: 'lz4', mountpoint: '/mnt/tank/data', quota: 2473901162496};
  let select = (await open('editDatasetProperty', 'tank/data', 'compression')).querySelector('select');
  assert.equal(select.value, 'lz4', 'the current value is preselected');
  select.value = 'zstd';
  assert.deepEqual(await confirm(), {cmd: 'editdatasetproperty', zdataset: 'tank/data', property: 'compression', value: 'zstd'});

  // Confirming the value the dialog opened with must change nothing: not a rounded quota, not an inherited value.
  for (const [property, shownValue] of [['compression', 'lz4'], ['quota', '2.3TiB']]) {
    const control = (await open('editDatasetProperty', 'tank/data', property)).querySelector('#zfsm-swal-input');
    assert.equal(control.value, shownValue);
    posts.length = 0;
    await confirm();
    assert.deepEqual(posts, [], 'an unchanged ' + property + ' was sent');
  }

  properties = {compression: 'zstd-3'};
  select = (await open('editDatasetProperty', 'tank/data', 'compression')).querySelector('select');
  assert.equal(select.value, 'zstd-3', 'a value missing from the list opened on another value');
  posts.length = 0;
  await confirm();
  assert.deepEqual(posts, [], 'an unchanged zstd-3 was sent');

  (await open('editDatasetProperty', 'tank/data', 'mountpoint')).querySelector('input').value = '/mnt/tank/moved';
  assert.deepEqual(await confirm(), {cmd: 'editdatasetproperty', zdataset: 'tank/data', property: 'mountpoint', value: '/mnt/tank/moved'});

  // Can Mount, of a dataset brought back from a copy: opens on Noauto; each choice says when it is mounted.
  properties = {canmount: 'noauto'};
  select = (await open('editDatasetProperty', 'tank/data', 'canmount')).querySelector('select');
  assert.deepEqual([select.value, Array.from(select.options, option => option.value + ': ' + option.textContent)],
    ['noauto', ['on: On: mount it now and at every start', 'noauto: Noauto: mount it only when asked', 'off: Off: unmount it, and never mount it']]);
  select.value = 'on';
  assert.deepEqual(await confirm(), {cmd: 'editdatasetproperty', zdataset: 'tank/data', property: 'canmount', value: 'on'});
  // On again, though it reads On already: its mount may have failed, or waited for a key.
  properties = {canmount: 'on'};
  assert.equal((await open('editDatasetProperty', 'tank/data', 'canmount')).querySelector('select').value, 'on');
  assert.deepEqual(await confirm(), {cmd: 'editdatasetproperty', zdataset: 'tank/data', property: 'canmount', value: 'on'}, 'On is sent again');
  properties = {canmount: 'off'};
  await open('editDatasetProperty', 'tank/data', 'canmount');
  posts.length = 0;
  await confirm();
  assert.deepEqual(posts, [], 'an unchanged Off was sent');

  (await open('moveDirectory', '/mnt/tank/data/dir')).querySelector('input').value = '/mnt/tank/data/moved';
  assert.deepEqual(await confirm(), {cmd: 'movedirectory', directory: '/mnt/tank/data/dir', newname: '/mnt/tank/data/moved'});

  // Copy progress through the page's own script: its feed handler, inventory controller and rows.
  const main = [...page.matchAll(/<script\b[^>]*>([\s\S]*?)<\/script>/g)].map(match => match[1]).find(script => script.includes('var zfsm_csrf_token'));
  const requests = [];
  const feed = {};
  window.$.ajax = options => {
    const request = {options, done(callback) { this.resolve = callback; return this; }, fail() { return this; }};
    requests.push(request);
    return request;
  };
  window.NchanSubscriber = function() { this.on = (event, callback) => { feed[event] = callback; }; this.start = () => {}; };
  window.document.body.insertAdjacentHTML('beforeend', '<table id="zfs_master"><tbody id="zfs_master_body"></tbody></table>');
  window.eval(fs.readFileSync(path.join(root, 'frontend/ZFSMInventory.js'), 'utf8'));
  window.eval(fs.readFileSync(path.join(root, 'frontend/ZFSMKeys.js'), 'utf8'));
  window.eval(main.replace(/<\?(?:php|=)[\s\S]*?\?>/g, php =>
    php.includes('$zfsm_cfg') ? JSON.stringify({version: '7.3.2', refresh_interval: 0, destructive_mode: 0, snap_max_days_alert: 30, directory_listing: []})
      : php.includes('$display') ? JSON.stringify({text: 0, warning: 80, critical: 90})
      : php.includes('$urlzmadmin') ? '/zfsm-admin'
      : php.includes('$csrf_token') ? '"page-token"' : ''));
  await settle();
  assert.equal(typeof feed.message, 'function', 'the page must subscribe to the copy feed');
  const send = op => feed.message(JSON.stringify({op, data: {dataset: 'tank/new'}}));
  const dataset = name => ({name, type: 'filesystem', used: 1, available: 1, mountpoint: '/mnt/' + name, snapshots: [], directories: [], child: {}});
  let znapzend = false, pools = [];
  const inventory = () => {
    const tank = dataset('tank');
    if (znapzend) tank['org.znapzend:enabled'] = 'on';
    tank.child['tank/new'] = dataset('tank/new');
    const data = {pools: {tank: {Pool: 'tank', Health: 'ONLINE', Snapshots: 0}}, devices: {tank: ''}, datasets: {tank}, errors: {}};
    for (const name of pools) Object.assign(data.pools, {[name]: {Pool: name, Health: 'ONLINE', Snapshots: 0}}), data.devices[name] = '', data.datasets[name] = dataset(name);
    return {op: 'getAll', data};
  };
  const answer = () => { assert.ok(requests.at(-1).resolve, 'no inventory request to answer'); requests.at(-1).resolve(inventory()); };
  const redraw = () => { window.requestRefresh(); answer(); };
  // Progress goes in its own slot, after the browse link that leads the row.
  const progress = () => {
    const lead = window.document.getElementById(window.datasetRowId('tank/new')).children[0];
    assert.ok(lead.querySelector('a.zfsm-browse'), 'progress must not replace the row\'s browse link');
    return lead.querySelector('.zfsm-row-progress').textContent;
  };
  send('start_directory_copy');
  assert.equal(requests.length, 1, 'a copy must refresh the page so the new dataset gets its row');
  send('clone_directory');
  answer();
  assert.equal(progress(), 'Cloning files…', 'a row drawn after the message must say the files are being cloned');
  redraw();
  assert.equal(progress(), 'Cloning files…', 'a redraw must keep the progress');
  send('stop_directory_copy');
  assert.equal(progress(), '', 'the row must clear when the copy stops');
  redraw();
  assert.equal(progress(), '', 'a redraw after the copy must not bring the progress back');
  assert.equal(requests.length, 3, 'each redraw is one inventory read');

  // A lost stop message must not leave progress behind: a dropped feed and the finished Convert request each clear it.
  send('clone_directory');
  assert.equal(progress(), 'Cloning files…');
  assert.ok(feed.disconnect, 'the page must listen for a dropped feed');
  feed.disconnect();
  assert.equal(progress(), '', 'a dropped feed must clear the progress');
  redraw();
  assert.equal(progress(), '', 'a redraw after a dropped feed must not bring the progress back');
  send('clone_directory');
  window.convertDirectory('/mnt/tank/new', 'tank');
  await settle();
  window.Swal2.clickConfirm();
  await settle();
  assert.equal(posts.at(-1).cmd, 'convertdirectory');
  assert.equal(progress(), 'Cloning files…', 'progress must stay while the Convert request runs');
  const before = requests.length;
  replies.at(-1).reject();
  assert.equal(progress(), '', 'a Convert request that ended, even in failure, must clear the progress');
  assert.equal(requests.length, before + 1, 'and read the rows again, as they had the dataset that a failed convert removes');
  answer();

  // Convert reviews first: a pool's first clone names the first Unraid that still writes to it; a refused review starts nothing.
  const convertShown = async preview => {
    convertPreview = preview;
    window.convertDirectory('/mnt/tank/new', 'tank');
    await settle();
    return window.document.querySelector('.swal2-html-container');
  };
  let convertDialog = await convertShown({can_proceed: true, clones: true, blocker: '', turns_on: '7.3'});
  assert.deepEqual(posts.at(-1), {cmd: 'previewconvert', directory: '/mnt/tank/new', pool: 'tank'}, 'Convert asks for its review first');
  assert.match(convertDialog.querySelector('#zfsm-convert-turns-on')?.textContent ?? '', /hasn't cloned files before, so this can turn on[\s\S]*Unraid before 7\.3 can import this pool read-only only/, 'a first clone says what it can turn on');
  assert.match(convertDialog.textContent, /Until then the folder stays as it is, so no data is lost\. Then the dataset takes its place, and the folder is deleted\. Let nothing use this folder until it is done, over the network too\./, 'and that nothing may use the folder meanwhile');
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'convertdirectory', directory: '/mnt/tank/new', pool: 'tank', clone: 1, stop: ''}, 'the convert carries the review\'s answer');
  replies.at(-1).reject();
  answer();
  convertDialog = await convertShown({can_proceed: true, clones: true, blocker: '', turns_on: ''});
  assert.deepEqual([convertDialog.querySelector('#zfsm-convert-turns-on'), convertDialog.querySelector('#zfsm-stops'), /The files are cloned/.test(convertDialog.textContent)], [null, null, true], 'a pool that has cloned before gets no note, nor a folder no container uses');
  window.Swal2.close();
  for (const [blocker, reason] of [['encrypted', /because the dataset will be encrypted/], ['switched off', /because block cloning is switched off on this server/], ['no feature', /because this pool has no block cloning/]]) {
    convertDialog = await convertShown({can_proceed: true, clones: false, blocker, turns_on: ''});
    assert.match(convertDialog.textContent, reason, 'a copy says why: ' + blocker);
    window.Swal2.clickConfirm();
    await settle();
    assert.equal(posts.at(-1).clone, 0, 'a convert reviewed as a copy says so: ' + blocker);
    replies.at(-1).reject();
    answer();
  }
  // Containers that use the folder are named, and stopped only once that is ticked.
  const [db, web] = ['a', 'b'].map(letter => letter.repeat(64));
  convertDialog = await convertShown({can_proceed: true, clones: true, blocker: '', turns_on: '', stop: {[db]: 'db', [web]: 'web (on the network of db)'}});
  const tick = () => window.document.querySelector('.swal2-checkbox');
  assert.deepEqual([convertDialog.querySelector('#zfsm-stops').textContent, tick().textContent.trim(), tick().style.display === 'none', tick().querySelector('input').checked],
    ['The folder is in use, so these containers have to stop: db, web (on the network of db)', 'Stop them for the convert, then start them again', false, false], 'the containers it would stop are named, with a tick');
  // As a user does it: a click on the tick, which a greyed out button waits for.
  const greyed = async () => {
    posts.length = 0;
    window.Swal2.clickConfirm();
    await settle();
    return [posts.length, window.Swal2.getConfirmButton().disabled];
  };
  assert.deepEqual(await greyed(), [0, true], 'without the tick nothing starts');
  tick().querySelector('input').click();
  tick().querySelector('input').click();
  assert.deepEqual(await greyed(), [0, true], 'nor once it is taken off again');
  tick().querySelector('input').click();
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'convertdirectory', directory: '/mnt/tank/new', pool: 'tank', clone: 1, stop: db + ',' + web}, 'with it, the convert names those the review did');
  feed.message(JSON.stringify({op: 'convert_containers', data: {dataset: 'tank/new', text: 'Stopping containers…'}}));
  assert.equal(progress(), 'Stopping containers…', 'the row says what it waits for');
  replies.at(-1).reject();
  answer();
  convertDialog = await convertShown({can_proceed: true, clones: true, blocker: '', turns_on: '', stop: {[db]: 'db'}});
  assert.deepEqual([convertDialog.querySelector('#zfsm-stops').textContent, tick().textContent.trim()], ['The folder is in use, so this container has to stop: db', 'Stop it for the convert, then start it again'], 'and one alone');
  window.Swal2.close();
  // VMs too, with what that can cost them, which the tick accepts.
  const [win, deb] = ['0f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0', '1f1e2d3c-4b5a-6978-8796-a5b4c3d2e1f0'];
  const risk = 'A VM is asked to shut down. One that still runs after 90 seconds is forced off, as if its power was cut: it loses what it has not saved, and its disk can be damaged. It starts again after the convert.';
  for (const [stop, vms, heading, accept] of [
    [{}, {[win]: 'Windows <11>'}, 'This VM uses the folder: Windows <11>', 'I accept this risk. Stop it for the convert, then start it again'],
    [{}, {[win]: 'Windows 11', [deb]: 'Debian'}, 'These VMs use the folder: Windows 11, Debian', 'I accept this risk. Stop them for the convert, then start them again'],
    [{[db]: 'db'}, {[win]: 'Windows 11'}, 'This VM uses the folder: Windows 11', 'I accept this risk. Stop them for the convert, then start them again'],
  ]) {
    convertDialog = await convertShown({can_proceed: true, clones: true, blocker: '', turns_on: '', stop, vms, vm_seconds: 90});
    assert.deepEqual([convertDialog.querySelector('#zfsm-stops-vms').textContent.trim(), !!convertDialog.querySelector('#zfsm-stops'), tick().textContent.trim(), tick().querySelector('input').checked],
      [heading + risk, 'db' === stop[db], accept, false], 'the VMs it would shut down, and the risk: ' + heading);
    assert.deepEqual(await greyed(), [0, true], 'nothing starts before it is accepted');
    tick().querySelector('input').click();
    window.Swal2.clickConfirm();
    await settle();
    assert.equal(posts.at(-1).stop, [...Object.keys(stop), ...Object.keys(vms)].join(','), 'the convert names the containers and the VMs');
    replies.at(-1).reject();
    answer();
  }
  convertDialog = await convertShown({can_proceed: false, error: 'Whether the files can be cloned could not be read'});
  assert.match(convertDialog.textContent, /could not be read/, 'a refused review says why');
  posts.length = 0;
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts, [], 'and starts nothing');
  convertPreview = {can_proceed: true, clones: true, blocker: '', turns_on: ''};

  // A row's details show from the end of the page, out of the table that cuts them off on phones, and go when the pointer leaves.
  assert.match(page, /#zfs_master a\.info:hover>span\{display:none\}/, 'the row\'s own details must stay hidden while the copy shows');
  const details = () => window.document.getElementById(window.datasetRowId('tank/new')).querySelector('a.info');
  const tip = () => window.document.getElementById('zfsm-tip');
  window.$(details()).trigger('mouseenter');
  assert.ok(tip(), 'hovering a row must show its details');
  assert.equal(tip().parentNode, window.document.body, 'the details must show from the end of the page, outside the table');
  assert.equal(tip().textContent, details().querySelector('span').textContent, 'the copy shows the row\'s own details');
  const shownTip = tip().firstElementChild;
  assert.deepEqual([shownTip.style.position, shownTip.style.display, shownTip.style.visibility, shownTip.style.pointerEvents], ['fixed', 'block', 'visible', 'none']);
  window.$(details()).trigger('mouseleave');
  assert.equal(tip(), null, 'the details go when the pointer leaves');
  // From the keyboard too: the icon takes focus, its details show on focus and go on blur, and the icon names them.
  assert.equal(details().getAttribute('tabindex'), '0', 'the details icon must take keyboard focus');
  window.$(details()).trigger('focusin');
  assert.ok(tip(), 'focusing a row\'s icon must show its details');
  assert.equal(tip().firstElementChild.getAttribute('role'), 'tooltip');
  assert.equal(details().getAttribute('aria-describedby'), tip().firstElementChild.id, 'the icon must point a screen reader at its details');
  assert.deepEqual([tip().firstElementChild.style.whiteSpace, tip().firstElementChild.style.maxWidth], ['normal', (window.innerWidth - 8)+'px'], 'long lines wrap inside the window');
  window.$(details()).trigger('focusout');
  assert.equal(tip(), null, 'moving focus away hides the details');
  assert.equal(details().getAttribute('aria-describedby'), null, 'and the icon no longer points at them');
  // Hover and focus each keep the details up; they go once neither is left, and Escape dismisses them where they are.
  details().focus();
  assert.ok(tip(), 'a focused icon shows its details');
  window.$(details()).trigger('mouseenter');
  window.$(details()).trigger('mouseleave');
  assert.ok(tip(), 'the pointer leaving a focused icon keeps its details');
  window.$(details()).trigger('mouseenter');
  details().blur();
  assert.ok(tip(), 'focus leaving a hovered icon keeps its details');
  window.$(details()).trigger('mouseleave');
  assert.equal(tip(), null, 'once neither hover nor focus is left, they go');
  details().focus();
  window.document.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
  assert.deepEqual([tip(), window.document.activeElement === details()], [null, true], 'Escape dismisses them without moving focus');
  details().blur();
  // Two icons: leaving one only touches its own details, which pass to the icon still hovered or focused.
  const other = () => window.document.getElementById(window.datasetRowId('tank')).querySelector('a.info');
  const owner = () => [details(), other()].find(icon => icon.getAttribute('aria-describedby') === 'zfsm-tip-text') ?? null;
  details().focus();
  window.$(other()).trigger('mouseenter');
  details().blur();
  assert.deepEqual([Boolean(tip()), owner() === other()], [true, true], 'focus leaving one icon keeps the details of the icon hovered');
  window.$(other()).trigger('mouseleave');
  assert.equal(tip(), null, 'and they go when that pointer leaves too');
  details().focus();
  window.$(other()).trigger('mouseenter');
  window.$(other()).trigger('mouseleave');
  assert.deepEqual([Boolean(tip()), owner() === details()], [true, true], 'the pointer leaving one icon brings back the focused icon\'s details');
  window.$(other()).trigger('mouseenter');
  details().focus();
  window.document.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
  window.$(other()).trigger('mouseleave');
  assert.equal(tip(), null, 'details dismissed with Escape stay dismissed when the pointer leaves another icon');
  details().blur();
  assert.equal(tip(), null);
  // Details taller than the window go into columns, each count measured; the heights below are Chrome's for 40 pool devices (tests/tip_render_test.cjs checks the real layout).
  const fit = (heights, room) => { const applied = []; const result = {...window.zfsmTipFit(columns => { applied.push(columns); return heights[columns - 1]; }, room)}; return [result, applied.at(-1)]; };
  assert.deepEqual(fit([616], 649), [{columns: 1, scale: 1}, 1], 'it fits: one column');
  assert.deepEqual(fit([900, 500, 300, 200], 400), [{columns: 3, scale: 1}, 3], 'the fewest columns that fit');
  assert.deepEqual(fit([616, 316, 421, 316, 376, 421, 451, 466], 239), [{columns: 2, scale: 239 / 316}, 2], 'none fits: the shortest, left applied and scaled to fit');
  assert.deepEqual(fit([616, 616, 616, 766, 736, 616, 706, 766], 549), [{columns: 1, scale: 549 / 616}, 1], 'columns that do not make it shorter are not used');
  window.$(details()).trigger('mouseenter');
  redraw();
  assert.equal(tip(), null, 'a redraw replaces the row, so its details go too');
  window.$(details()).trigger('mouseenter');
  window.document.dispatchEvent(new window.Event('scroll'));
  assert.equal(tip(), null, 'scrolling moves the row away, so its details go');
  window.$(details()).trigger('mouseenter');
  window.dispatchEvent(new window.Event('resize'));
  assert.equal(tip(), null, 'a resized or turned window would leave them the old size and place, so they go');
  // Below and right of the row, but inside the window: above the row when there is no room below.
  const view = {width: 400, height: 800};
  assert.deepEqual({...window.zfsmTipPlace({left: 100, top: 100}, {width: 200, height: 300}, view)}, {left: 116, top: 116}, 'room below: under the row');
  assert.deepEqual({...window.zfsmTipPlace({left: 100, top: 600}, {width: 200, height: 300}, view)}, {left: 116, top: 296}, 'no room below: above the row');
  assert.deepEqual({...window.zfsmTipPlace({left: 300, top: 100}, {width: 200, height: 300}, view)}, {left: 196, top: 116}, 'no room on the right: moved left');
  assert.deepEqual({...window.zfsmTipPlace({left: 10, top: 300}, {width: 200, height: 790}, view)}, {left: 26, top: 4}, 'taller than the window: from its top');
  // The expand and collapse box is a pixel larger, with a gap before the name.
  assert.match(page, /#zfs_master\.zfs_table \.fa-plus-square,#zfs_master\.zfs_table \.fa-minus-square\{font-size:calc\(1em \+ 1px\)\}/);
  assert.match(page, /#zfs_master\.zfs_table \.zfsm-row-badge\{vertical-align:middle;margin-right:4px\}/, 'the box and every badge keep a gap before what follows');
  // Snapshots Admin is offered when the dataset or a child has snapshots; with only the child's, it opens listing them.
  window.eval(handlers('function addDatasetContext(', 'function removeContext('));
  window.eval(handlers('function adminDatasetSnaps(', 'function unlockDataset('));
  window.zfsm_config = {directory_listing: []};
  window._ = text => text;
  let menu = [];
  const unraidMenu = window.context;
  window.context = {attach: (id, options) => { menu = options; }};
  const opened = [];
  window.openBox = url => opened.push(url);
  const snapshotsAdmin = (own, children) => {
    window.addDatasetContext('tank', 'tank', own, 'menu', 0, 'none', '', 'filesystem', children);
    return menu.find(option => option.text === 'Snapshots Admin');
  };
  assert.equal(snapshotsAdmin(0, 0), undefined, 'no snapshots anywhere: no Snapshots Admin');
  assert.ok(snapshotsAdmin(0, 3), 'snapshots only under it: Snapshots Admin must be offered');
  snapshotsAdmin(0, 3).action({preventDefault() {}});
  snapshotsAdmin(2, 3).action({preventDefault() {}});
  assert.deepEqual(opened, ['/zfsm-snaps?zpool=tank&zdataset=tank&children=1', '/zfsm-snaps?zpool=tank&zdataset=tank'], 'only snapshots under it: the list opens with the child datasets');
  // A row's Actions, as Main draws it: a preview (marked and a clone) offers Discard Preview and Keep as Dataset outside Destructive Mode, and no Promote.
  const rowMenu = extra => {
    const body = window.document.createElement('tbody');
    body.innerHTML = window.generateDatasetRow('tank', {name: 'tank/data-preview-a', type: 'filesystem', creation: 1, used: 1, available: 1, referenced: 1, mountpoint: '/mnt/zfsm-preview/tank/data-preview-a', keystatus: 'none', child: {}, snapshots: [], directories: [], ...extra}, 'zdataset-tank', true, 0, 30, {text: 1});
    window.eval(body.querySelector('button').getAttribute('onclick'));
    return Array.from(menu, option => option.text).filter(text => ['Discard Preview', 'Keep as Dataset', 'Promote Dataset', 'Switch Back', 'Destroy'].includes(text));
  };
  assert.deepEqual(rowMenu({origin: 'tank/data@a', 'zfs.master:preview': '1766000000'}), ['Discard Preview', 'Keep as Dataset'], 'a preview offers Discard Preview and Keep as Dataset, not Promote');
  assert.deepEqual(rowMenu({origin: 'tank/data@a'}), ['Promote Dataset'], 'a plain clone keeps Promote, as does one made by hand in a preview: the inventory drops its inherited mark');
  assert.deepEqual(rowMenu({'zfs.master:preview': '1766000000'}), [], 'the mark without an origin: neither');
  // Through Main's own row tree: a child preview made with it offers Discard Preview but leaves Keep as Dataset to the top one, as does
  // anything deeper; one made by hand below (its inherited mark dropped by the inventory) offers neither.
  const ds = (name, extra) => ({name, type: 'filesystem', creation: 1, used: 1, available: 1, referenced: 1, mountpoint: '/mnt/zfsm-preview/' + name, keystatus: 'none', child: {}, snapshots: [], directories: [], ...extra});
  const marked = origin => ({'zfs.master:preview': '1766000000', origin});
  const tree = window.document.createElement('tbody');
  tree.innerHTML = window.generateDatasetArrayRows('tank', ds('tank/data-preview-a', {...marked('tank/data@a'), child: {kid: ds('tank/data-preview-a/kid', {...marked('tank/data/kid@a'),
    child: {mine: ds('tank/data-preview-a/kid/mine', {child: {deep: ds('tank/data-preview-a/kid/mine/deep', marked('tank/data/kid/mine@a'))}})}})}}), 'zdataset-tank', true, 0, 30, {text: 1});
  const menus = Array.from(tree.querySelectorAll('button[onclick^="addDatasetContext"]'), button => {
    window.eval(button.getAttribute('onclick'));
    return Array.from(menu, option => option.text).filter(text => ['Discard Preview', 'Keep as Dataset', 'Promote Dataset'].includes(text));
  });
  assert.deepEqual(menus, [['Discard Preview', 'Keep as Dataset'], ['Discard Preview'], [], ['Discard Preview']], 'Keep as Dataset only on the top preview of a tree');
  // A switch's aside (a clone, marked away) offers Switch Back outside Destructive Mode, Make Permanent only in it, and no Promote; inside it
  // and the dataset switched (marked to), none; a clone made later below the switched dataset keeps Promote, which zfsmSwitchPromoteWhy allows.
  const aside = (name, origin, extra) => ds(name, {'zfs.master:switch': 'away', origin, ...extra});
  const asideMenus = destructive => {
    tree.innerHTML = window.generateDatasetArrayRows('tank', aside('tank/data-switched-2026-12-23', 'tank/data@a', {child: {kid: aside('tank/data-switched-2026-12-23/kid', 'tank/data/kid@a',
      {child: {deep: aside('tank/data-switched-2026-12-23/kid/deep', 'tank/data/kid/deep@a')}})}}), 'zdataset-tank', true, destructive, 30, {text: 1})
      + window.generateDatasetArrayRows('tank', ds('tank/data', {'zfs.master:switch': 'to', child: {made: ds('tank/data/made', {'zfs.master:switch': 'to', origin: 'tank/other@a'})}}),
        'zdataset-tank', true, destructive, 30, {text: 1});
    return Array.from(tree.querySelectorAll('button[onclick^="addDatasetContext"]'), button => {
      window.eval(button.getAttribute('onclick'));
      return Array.from(menu, option => option.text).filter(text => ['Promote Dataset', 'Switch Back', 'Make Permanent'].includes(text));
    });
  };
  assert.deepEqual(asideMenus(0), [['Switch Back'], [], [], [], ['Promote Dataset']], 'Switch Back only on the aside itself, Promote on none of the switch, kept on a clone made below it later');
  assert.deepEqual(asideMenus(1), [['Switch Back', 'Make Permanent'], [], [], [], ['Promote Dataset']], 'in Destructive Mode, Make Permanent beside Switch Back on the aside itself only');
  window.eval(handlers('function discardPreview(', 'function renameDataset('));
  const formatAt = page.indexOf('function formatAnswer(');
  window.eval(page.slice(formatAt, page.indexOf('\n  }\n', formatAt) + 4));
  // Its confirm says what goes and that changes in it are lost; Cancel sends nothing, Discard sends the dataset and shows the answer.
  const discards = () => posts.filter(post => post.cmd === 'discardpreview');
  const said = () => window.document.querySelector('.swal2-html-container').textContent;
  window.discardPreview('tank/data-preview-a');
  await settle();
  assert.deepEqual([window.document.querySelector('.swal2-title').textContent, said()], ['Discard Previewtank/data-preview-a', 'This removes the preview, the previews of its child datasets made with it, and their snapshots. Anything changed in the preview is lost.'], 'the confirm names the preview and what is lost');
  window.Swal2.clickCancel();
  await settle();
  assert.equal(discards().length, 0, 'Cancel discards nothing');
  discardAnswer = JSON.stringify({succeeded: {'tank/data-preview-a': 'Success'}, failed: []});
  window.discardPreview('tank/data-preview-a');
  await settle();
  await confirm();
  assert.deepEqual([discards(), window.document.querySelector('.swal2-title').textContent, said()], [[{cmd: 'discardpreview', zdataset: 'tank/data-preview-a'}], 'Discard Result', '\u2003\u2003tank/data-preview-a: Success'], 'Discard sends the dataset and shows the answer');
  window.Swal2.close();
  await settle();
  // Keep's confirm says what it makes and which snapshot stays; Promote's says what moves (zfs-promote(8)). Cancel sends nothing; the
  // button sends the dataset and shows the answer.
  const title = () => window.document.querySelector('.swal2-title').textContent;
  const sent = cmd => posts.filter(post => post.cmd === cmd);
  const asks = [
    ['keepPreview', 'tank/data-preview-a', 'keeppreview', 'Keep as Datasettank/data-preview-a', 'This makes the preview and everything below it regular datasets, mounted where they are now. '
      + 'Schedules and Replicate no longer leave them out, and their first copy may send all of their data. Snapshots to keep can\'t remove tank/data@a while this dataset is there.', 'Keep Result'],
    ['promoteDataset', 'tank/clone', 'promotedataset', 'Promote Datasettank/clone', 'This moves tank/data@a, and every snapshot of tank/data older than it, to tank/clone, and makes tank/data a clone of it.', 'Promote Result'],
  ];
  for (const [handler, zdataset, cmd, heading, words, resultTitle] of asks) {
    window[handler](zdataset, 'tank/data@a');
    await settle();
    assert.deepEqual([title(), said()], [heading, words], handler + '\'s confirm');
    window.Swal2.clickCancel();
    await settle();
    assert.equal(sent(cmd).length, 0, 'Cancel sends nothing for ' + handler);
    keepAnswer = promoteAnswer = JSON.stringify({succeeded: {[zdataset]: 'Done'}, failed: []});
    window[handler](zdataset, 'tank/data@a');
    await settle();
    await confirm();
    assert.deepEqual([sent(cmd), title(), said()], [[{cmd, zdataset}], resultTitle, '\u2003\u2003' + zdataset + ': Done'], handler + ' sends the dataset and shows the answer');
    window.Swal2.close();
    await settle();
  }
  // Switch Back: the review says what it gets back and what is kept, lists the rest, asks for the passphrase only when zfs would,
  // and sends the review's token; a refused review has no button.
  const backs = () => sent('switchback');
  const popup = () => window.document.querySelector('.swal2-popup');
  const icon = () => ['info', 'warning', 'error'].find(name => popup().classList.contains('swal2-icon-' + name));
  const asideName = 'tank/data-switched-2026-12-23';
  switchBackReview = {error: asideName + '/kid is inside ' + asideName + ', set aside by a switch to an older snapshot: Switch back on ' + asideName};
  window.switchBack(asideName + '/kid');
  await settle();
  assert.deepEqual([title(), said(), icon(), window.document.querySelector('.swal2-confirm').style.display], ['Switch Back' + asideName + '/kid', switchBackReview.error, 'error', 'none'], 'a refused review says why, with no button');
  window.Swal2.clickCancel();
  await settle();
  switchBackReview = {error: '', dataset: 'tank/data', snapshot: 'tank/data@a', aside: asideName, preview: 'tank/data-preview-a', switched: ['tank/data', 'tank/data/kid'],
    across: ['tank/data/other'], key: '', sharing: [], token: 'reviewed'};
  window.switchBack(asideName);
  await settle();
  assert.deepEqual([title(), said(), icon(), popup().querySelector('.swal2-input').style.display],
    ['Switch Backtank/data', 'tank/data gets back what it held before the switch to tank/data@a. What it holds now is kept as the snapshot preview tank/data-preview-a. '
      + 'Keep as Dataset or Discard Preview on the Main tab.These switch back too:tank/data/kidThese move back unchanged:tank/data/other', 'warning', 'none'], 'the review, with no passphrase box');
  window.Swal2.clickCancel();
  await settle();
  assert.equal(backs().length, 0, 'Cancel switches nothing back');
  switchBackAnswer = JSON.stringify({succeeded: {[asideName]: 'Switched tank/data back. What it held until now is in tank/data-preview-a.'}, failed: []});
  window.switchBack(asideName);
  await settle();
  await confirm();
  assert.deepEqual([backs(), title(), said(), icon()], [[{cmd: 'switchback', zdataset: asideName, token: 'reviewed', passphrase: '', stop: ''}], 'Switch Back Result',
    'Switched tank/data back. What it held until now is in tank/data-preview-a.', 'info'], 'Switch Back sends the review\'s token and shows the answer');
  window.Swal2.close();
  await settle();
  // An encryption root zfs asks the key of: the passphrase is asked and sent; a key it could not unload is said in amber.
  switchBackReview = {...switchBackReview, switched: ['tank/data'], across: [], key: 'prompt', sharing: ['tank/other']};
  switchBackAnswer = JSON.stringify({succeeded: {[asideName]: 'Switched tank/data back.'}, failed: [],
    said: {[asideName]: 'The key of tank/data could not be unloaded, so tank/data-preview-a still opens after Lock, until a reboot: dataset is busy.'}});
  window.switchBack(asideName);
  await settle();
  const passphrase = popup().querySelector('input.swal2-input');
  assert.deepEqual([said(), passphrase.type, passphrase.placeholder, passphrase.maxLength], ['tank/data gets back what it held before the switch to tank/data@a. What it holds now is kept as the snapshot preview '
    + 'tank/data-preview-a. Keep as Dataset or Discard Preview on the Main tab.These use its key. They are unmounted and mounted again:tank/other', 'password', 'Passphrase of tank/data', 512], 'the passphrase box');
  await confirm();
  assert.deepEqual([backs().length, window.document.querySelector('.swal2-validation-message').textContent], [1, 'Enter its passphrase'], 'no passphrase, nothing sent');
  passphrase.value = ' a long passphrase ';
  await confirm();
  assert.deepEqual([backs().at(-1).passphrase, title(), icon(), window.document.getElementById('zfsm-switch-said').textContent],
    [' a long passphrase ', 'Switch Back Result', 'warning', ' The key of tank/data could not be unloaded, so tank/data-preview-a still opens after Lock, until a reboot: dataset is busy.'], 'the key left loaded, in amber');
  window.Swal2.close();
  await settle();
  // A failure shows zfs's words as an error; an answer that can't be read, or a request that failed, says it is not known.
  const outcome = async answer => {
    switchBackAnswer = answer;
    switchBackReview = {...switchBackReview, key: 'location'};
    window.switchBack(asideName);
    await settle();
    await confirm();
    if (answer === null) replies.at(-1).reject();
    await settle();
    const seen = [title(), said(), icon()];
    window.Swal2.close();
    await settle();
    return seen;
  };
  assert.deepEqual(await outcome(JSON.stringify({succeeded: [], failed: {[asideName]: 'Nothing was switched back: tank/data is busy'}})),
    ['Switch Back Result', '\u2003\u2003' + asideName + ': Nothing was switched back: tank/data is busy', 'error'], 'a failure, as an error');
  assert.deepEqual(await outcome('<br>Fatal error'), ['Switch Back Result', 'The answer could not be read. Whether it switched back is not known: reload the page to see.', 'error'], 'an unreadable answer');
  assert.deepEqual(await outcome(null), ['Switch Back Result', 'The request failed. Whether it switched back is not known: reload the page to see.', 'error'], 'a failed request');
  assert.equal(backs().at(-1).passphrase, '', 'a key zfs loads from its location sends no passphrase');
  // Make Permanent: the review says what stays and what goes, then the copies a run may roll back and those rolled back by hand, with the
  // guide; a refused review has no button; the button sends the review's token; what failed beside it is said in amber.
  const permanents = () => sent('makepermanent');
  const guide = () => window.document.querySelector('.swal2-html-container a');
  permanentReview = {error: asideName + '/kid is inside ' + asideName + ', set aside by a switch to an older snapshot: Make Permanent on ' + asideName};
  window.makePermanent(asideName + '/kid');
  await settle();
  assert.deepEqual([title(), said(), icon(), window.document.querySelector('.swal2-confirm').style.display], ['Make Permanent' + asideName + '/kid', permanentReview.error, 'error', 'none'],
    'a refused review says why, with no button');
  window.Swal2.clickCancel();
  await settle();
  const stays = 'tank/data stays as it is, switched to tank/data@a. What it held before the switch, kept in ' + asideName + ', is destroyed.';
  const goes = asideName + asideName + '/kid' + asideName + '@b';
  permanentReview = {error: '', dataset: 'tank/data', snapshot: 'tank/data@a', aside: asideName, datasets: [asideName, asideName + '/kid'], snapshots: [asideName + '@b'],
    reclaim: 3145728, copies: ['backup/data', 'pool/x on server box'], by_hand: ['pool/y on server nas'], token: 'reviewed'};
  window.makePermanent(asideName);
  await settle();
  assert.deepEqual([title(), said(), icon(), window.document.querySelector('.swal2-confirm').textContent], ['Make Permanenttank/data', stays + 'This permanently destroys 3 item(s) and frees about 3 MiB:' + goes
    + 'These ZFS copies got snapshots taken after tank/data@a. The next run of each may roll it back first, destroying those there:backup/datapool/x on server box'
    + 'These are on a server with ZFS Master NG, which rolls back nothing it is sent. Their runs stop until you roll each back there. Guidepool/y on server nas', 'warning', 'Make Permanent'], 'the review');
  assert.equal(guide().href, 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#roll-a-copy-back-on-its-server', 'the guide to rolling back by hand');
  window.Swal2.clickCancel();
  await settle();
  assert.equal(permanents().length, 0, 'Cancel makes nothing permanent');
  permanentReview = {...permanentReview, reclaim: null, copies: [], by_hand: []};
  window.makePermanent(asideName);
  await settle();
  assert.deepEqual([said(), guide()], [stays + 'This permanently destroys 3 item(s):' + goes, null], 'no copies, and what it frees unread: neither said');
  const made = 'Made the switch to tank/data@a permanent: ' + asideName + ' is destroyed, and with it what tank/data held before the switch.';
  permanentAnswer = JSON.stringify({succeeded: {[asideName]: made}, failed: []});
  await confirm();
  assert.deepEqual([permanents(), title(), said(), icon()], [[{cmd: 'makepermanent', zdataset: asideName, token: 'reviewed', stop: ''}], 'Make Permanent Result', made, 'info'],
    'Make Permanent sends the review\'s token and shows the answer');
  window.Swal2.close();
  await settle();
  // What uses either stops behind a tick, and is sent; the row says that it stops, so no dialog waits.
  for (const [open, run, answer, uses, what] of [
    [() => { switchBackReview = {...switchBackReview, key: '', stop: {aa: 'db'}, vms: {}}; switchBackAnswer = null; window.switchBack(asideName); }, backs, text => { switchBackAnswer = text; }, 'dataset or its old data', 'the switch back'],
    [() => { permanentReview = {...permanentReview, stop: {aa: 'db'}, vms: {}}; permanentAnswer = null; window.makePermanent(asideName); }, permanents, text => { permanentAnswer = text; }, 'old data', 'Make Permanent'],
  ]) {
    const before = run().length, box = () => popup().querySelector('.swal2-checkbox');
    open();
    await settle();
    assert.deepEqual([window.document.getElementById('zfsm-stops').textContent, box().textContent.trim(), window.Swal2.getConfirmButton().disabled],
      ['The ' + uses + ' is in use, so this container has to stop: db', 'Stop it for ' + what + ', then start it again if its files are still there', true], what + ': what stops');
    await confirm();
    assert.equal(run().length, before, 'nothing is sent before it is ticked');
    box().querySelector('input').click();
    await confirm();
    assert.deepEqual([run().length, run().at(-1).stop, window.Swal2.isVisible()], [before + 1, 'aa', false], 'and ticked, what it stops is sent');
    answer(JSON.stringify({succeeded: {[asideName]: made}, failed: []}));
  }
  switchBackReview = {...switchBackReview, stop: []};
  permanentReview = {...permanentReview, stop: []};
  const permanentOutcome = async answer => {
    permanentAnswer = answer;
    window.makePermanent(asideName);
    await settle();
    await confirm();
    if (answer === null) replies.at(-1).reject();
    await settle();
    const amber = window.document.getElementById('zfsm-switch-said');
    const seen = [title(), said(), icon(), amber ? amber.textContent : null];
    window.Swal2.close();
    await settle();
    return seen;
  };
  const left = 'Schedules of ' + asideName + ': not removed (they could not be saved): Remove them in Settings';
  assert.deepEqual(await permanentOutcome(JSON.stringify({succeeded: {[asideName]: made}, failed: {['Schedules of ' + asideName]: 'not removed (they could not be saved): Remove them in Settings'}})),
    ['Make Permanent Result', made + ' ' + left, 'warning', ' ' + left], 'schedules it could not remove, in amber beside what it did');
  assert.deepEqual(await permanentOutcome(JSON.stringify({succeeded: [], failed: {[asideName]: 'Nothing was made permanent: tank/data is busy'}})),
    ['Make Permanent Result', '\u2003\u2003' + asideName + ': Nothing was made permanent: tank/data is busy', 'error', null], 'a failure, as an error');
  assert.deepEqual(await permanentOutcome('<br>Fatal error'), ['Make Permanent Result', 'The answer could not be read. Whether it was made permanent is not known: reload the page to see.', 'error', null], 'an unreadable answer');
  assert.deepEqual(await permanentOutcome('1'), ['Make Permanent Result', 'The answer could not be read. Whether it was made permanent is not known: reload the page to see.', 'error', null], 'an answer that is no object');
  assert.deepEqual(await permanentOutcome(null), ['Make Permanent Result', 'The request failed. Whether it was made permanent is not known: reload the page to see.', 'error', null], 'a failed request');
  // Unlock takes any passphrase ZFS does (512 bytes at most), as Create Dataset sets one.
  window.eval(handlers('function unlockDataset(', 'function lockDataset('));
  window.unlockDataset('tank/enc');
  await settle();
  assert.equal(popup().querySelector('input.swal2-input').maxLength, 512, 'Unlock cuts no passphrase ZFS takes');
  popup().querySelector('input.swal2-input').value = '  spaced at both ends  ';
  await confirm();
  assert.equal(sent('unlockdataset').at(-1).passphrase, '  spaced at both ends  ', 'Unlock sends the passphrase as typed, as Create Dataset set it');
  window.Swal2.close();
  await settle();

  // Lock runs at once when nothing stops for it, also when the review could not be made; else what stops is behind a tick, with that it stays off.
  window.eval(handlers('function lockDataset(', 'function discardPreview('));
  const locks = () => sent('lockdataset');
  for (lockReview of [{stop: [], vms: [], vm_seconds: 60}, {failed: {request: 'The time limit was reached'}}]) {
    const before = locks().length;
    window.lockDataset('tank/enc');
    await settle();
    assert.deepEqual([locks().length, locks().at(-1), window.Swal2.isVisible()], [before + 1, {cmd: 'lockdataset', zdataset: 'tank/enc', stop: ''}, false], 'nothing to stop: locked at once');
  }
  const stopsTick = () => popup().querySelector('.swal2-checkbox');
  lockReview = {stop: {aa: 'db', bb: 'web (on the network of db)'}, vms: {cc: '<b>Debian</b>'}, vm_seconds: 60};
  window.lockDataset('tank/<b>enc');
  await settle();
  assert.deepEqual([title(), window.document.getElementById('zfsm-stops').textContent, stopsTick().textContent.trim(), window.Swal2.getConfirmButton().disabled],
    ['Lock tank/<b>enc', 'The dataset is in use, so these containers have to stop: db, web (on the network of db)', 'I accept this risk. Stop them for the lock, and leave them off. I start them again after Unlock', true], 'what Lock stops');
  assert.match(window.document.getElementById('zfsm-stops-vms').textContent, /^ This VM uses the dataset: <b>Debian<\/b>.* and its disk can be damaged\. It stays off until you start it after Unlock\.$/, 'and which VM, with the risk');
  assert.equal(locks().length, 2, 'nothing is sent yet');
  stopsTick().querySelector('input').click();
  await confirm();
  assert.deepEqual(locks().at(-1), {cmd: 'lockdataset', zdataset: 'tank/<b>enc', stop: 'aa,bb,cc'}, 'and ticked, what it stops is sent');

  // Destroy's review: what stops is behind a tick; nothing in the way, no tick, and an empty stop.
  window.eval(handlers('function reviewDatasetDestroy(', 'function moveDirectory('));
  const destroys = () => sent('destroydataset');
  destroyReview = {can_proceed: true, objects: ['tank/data'], clones: [], held: [], users: '', stop: {aa: 'db'}, vms: {}, vm_seconds: 60, token: 'reviewed'};
  window.reviewDatasetDestroy('tank/data', 1);
  await settle();
  assert.deepEqual([window.document.getElementById('zfsm-stops').textContent, stopsTick().textContent.trim(), window.Swal2.getConfirmButton().disabled],
    ['The dataset is in use, so this container has to stop: db', 'Stop it for the destroy, then start it again if its files are still there', true], 'what a destroy stops');
  stopsTick().querySelector('input').click();
  await confirm();
  assert.deepEqual(destroys(), [{cmd: 'destroydataset', zdataset: 'tank/data', force: 1, token: 'reviewed', stop: 'aa'}], 'and ticked, what it stops is sent');
  destroyReview = {...destroyReview, users: 'process app (pid 9) is using /mnt/tank/data', stop: [], vms: []};
  window.reviewDatasetDestroy('tank/data', 0);
  await settle();
  assert.deepEqual([window.document.getElementById('zfsm-stops'), window.Swal2.getConfirmButton().disabled, /In use now: process app \(pid 9\) is using \/mnt\/tank\/data\. ZFS can refuse/.test(said())], [null, false, true], 'a program in the way: named, and nothing to tick');
  await confirm();
  assert.equal(destroys().at(-1).stop, '', 'nothing stops');
  window.Swal2.close();
  await settle();

  // Pool Info opens the pool it was asked for, its name encoded in the address.
  window.eval(handlers('function poolInfo(', 'function addDirectoryContext('));
  const boxes = [];
  window.openBox = (url, title) => boxes.push([url, title]);
  window.poolInfo('tank:2');
  assert.deepEqual(boxes, [['/zfsm-pool?zpool=tank%3A2', 'tank:2 - Pool Info']], 'Pool Info opens with the pool in its address and title');

  // A rewrite reports on the same row: started, how many files are done, stopped.
  send('rewrite_start');
  assert.equal(progress(), 'Rewriting files…', 'the row says the files are being rewritten');
  feed.message(JSON.stringify({op: 'rewrite_progress', data: {dataset: 'tank/new', files: 42}}));
  assert.equal(progress(), 'Rewriting files… 42 done', 'the row counts the files done');
  redraw();
  assert.equal(progress(), 'Rewriting files… 42 done', 'a redraw keeps the count');
  // Counted first, it shows how far it is and how long is left.
  feed.message(JSON.stringify({op: 'rewrite_count', data: {dataset: 'tank/new', files: 90210}}));
  assert.equal(progress(), 'Counting files… 90210', 'the count, as it goes');
  const far = left => {
    feed.message(JSON.stringify({op: 'rewrite_progress', data: {dataset: 'tank/new', files: 42, bytes: 120 * 2 ** 30, total: 280 * 2 ** 30, percent: 42, left}}));
    return progress().replace('Rewriting… 120 GiB of 280 GiB (42%)', '');
  };
  assert.deepEqual([null, 0, 29, 30, 750, 3570, 3600, 93600].map(far),
    ['', ', less than a minute left', ', less than a minute left', ', about 1 min left', ', about 13 min left', ', about 1 h 0 min left', ', about 1 h 0 min left', ', about 26 h 0 min left'],
    'how much of it is done, and the time left once that is known');
  feed.message(JSON.stringify({op: 'rewrite_progress', data: {dataset: 'tank/new', files: 42, settling: true}}));
  assert.equal(progress(), 'Rewriting files… 42 done, waiting for the pool to write them', 'and at its end what it waits for');
  send('rewrite_stop');
  assert.equal(progress(), '', 'the row clears when the rewrite stops');
  // A rewrite whose stop message was lost goes quiet: 12 seconds without word clear its row.
  const timers = [];
  const realTimeout = window.setTimeout;
  window.setTimeout = (callback, ms) => { timers.push({callback, ms}); return timers.length; };
  send('rewrite_start');
  window.setTimeout = realTimeout;
  assert.deepEqual(timers.map(timer => timer.ms), [12000], 'each rewrite message gives the row 12 seconds');
  timers[0].callback();
  assert.equal(progress(), '', 'a rewrite silent for 12 seconds no longer shows as running');

  // A replication reports on the same row, in bytes.
  send('replicate_start');
  assert.equal(progress(), 'Replicating…', 'the row says it is replicating');
  feed.message(JSON.stringify({op: 'replicate_progress', data: {dataset: 'tank/new', bytes: 1536, total: 4096}}));
  assert.equal(progress(), 'Replicating… 1.5 KiB of 4 KiB', 'the row shows how much of it is sent');
  window.zfsm_config.size_units = 'decimal';
  feed.message(JSON.stringify({op: 'replicate_progress', data: {dataset: 'tank/new', bytes: 1536, total: 4096}}));
  assert.equal(progress(), 'Replicating… 1.54 KB of 4.10 KB', 'in Unraid\'s units when Settings picks them');
  delete window.zfsm_config.size_units;
  send('replicate_stop');
  assert.equal(progress(), '', 'the row clears when it stops');
  // A rewrite and a replication of one dataset share its row; one stopping leaves the other's progress.
  send('rewrite_start');
  send('replicate_start');
  assert.equal(progress(), 'Rewriting files… · Replicating…', 'both show while both run');
  send('rewrite_stop');
  assert.equal(progress(), 'Replicating…', 'the rewrite stopping leaves the replication on the row');
  send('replicate_stop');

  // Replicate: the plan follows the choices, and Replicate waits for the plan of what is on screen.
  const options = {snapshots: ['b', 'a'], last_destination: {server: '', dest: 'backup/data'}, servers: []};
  const warning = {fact: 'tank/new is Read Only', impact: 'Scheduled snapshots and copies skip it', guide: 'read-only'};
  replicateAnswer = data => data.destination === '' ? {...options, can_proceed: false, error: '', ...(data.opening === '1' ? {warning} : {})}
    : data.destination === 'backup/data' ? {...options, can_proceed: true, mode: 'incremental', since: data.snapshot || 'b', size: 2048, raw: false}
    : {...options, can_proceed: false, error: "The copy goes inside nowhere, which doesn't exist"};
  window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
  menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
  await settle();
  const dest = () => window.document.getElementById('zfsm-replicate-dest');
  const snap = () => window.document.getElementById('zfsm-replicate-snapshot');
  const planText = () => window.document.getElementById('zfsm-replicate-plan').textContent;
  const held = () => window.Swal2.getConfirmButton().disabled;
  assert.deepEqual([snap().value, dest().value], ['b', 'backup/data'], 'the newest snapshot and the last destination are picked');
  assert.deepEqual([snap().labels.length && snap().labels[0].textContent.startsWith('Snapshot:'), dest().labels.length && dest().labels[0].textContent.startsWith('Copy goes to:'), window.document.getElementById('zfsm-replicate-plan').getAttribute('aria-live')], [true, true, 'polite'], 'each control is named by its label, and a new plan is announced');
  assert.deepEqual(posts.slice(-2), [{cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: '', destination: '', opening: '1'}, {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: 'b', destination: 'backup/data', server: ''}], 'it asks for the choices, opening, then the plan for them');
  assert.match(planText(), /changes since b, about 2 KiB/, 'the plan says what it sends');
  assert.equal(held(), false, 'a plan that can go enables Replicate');
  dest().value = 'nowhere/copy';
  dest().dispatchEvent(new window.Event('input'));
  assert.equal(held(), true, 'typing holds Replicate until the new plan comes');
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  assert.deepEqual([/which doesn't exist/.test(planText()), held()], [true, true], 'a refused plan says why and keeps Replicate off');
  const warned = window.document.getElementById('zfsm-replicate-warning');
  assert.deepEqual([warned?.querySelector('b')?.textContent, warned?.textContent, warned?.parentElement.firstElementChild === warned, warned?.querySelector('a')?.href],
    [' tank/new is Read Only', ' tank/new is Read OnlyScheduled snapshots and copies skip it. Guide', true, 'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#read-only'],
    'the warning from opening stays first while the plan changes');
  // An older plan that answers after a newer one is dropped.
  holdReplicate = true;
  snap().value = 'a';
  snap().dispatchEvent(new window.Event('change'));
  holdReplicate = false;
  dest().value = 'backup/data';
  dest().dispatchEvent(new window.Event('input'));
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  lateAnswers.splice(0).forEach(answer => answer());
  await settle();
  assert.deepEqual([/changes since a/.test(planText()), held()], [true, false], 'a late answer for an older choice does not replace the plan on screen');
  // A plan asked for before the destination changed answers while the new one is still being typed.
  holdReplicate = true;
  snap().value = 'b';
  snap().dispatchEvent(new window.Event('change'));
  holdReplicate = false;
  dest().value = 'nowhere/copy';
  dest().dispatchEvent(new window.Event('input'));
  lateAnswers.splice(0).forEach(answer => answer());
  await settle();
  assert.deepEqual([/changes since a/.test(planText()), held()], [true, true], 'it does not enable Replicate for a destination it was not planned for');
  dest().value = 'backup/data';
  dest().dispatchEvent(new window.Event('input'));
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  assert.deepEqual([/changes since b/.test(planText()), held()], [true, false], 'the plan for the destination on screen enables it');
  // ZFS keeps a space a name ends in, so the destination goes as typed.
  dest().value = 'backup/data ';
  dest().dispatchEvent(new window.Event('input'));
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  assert.deepEqual([posts.at(-1).destination, held()], ['backup/data ', true], 'a destination that ends in a space is planned as typed');
  dest().value = 'backup/data';
  dest().dispatchEvent(new window.Event('input'));
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  snap().value = '';
  snap().dispatchEvent(new window.Event('change'));
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: ''}, 'Take one now is planned too');
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: '', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: ''}, 'Replicate starts with what is on screen');
  window.Swal2.close();
  // Repeat: on days of the week shows the days and a start time, takes its own snapshot each run, and starts with its schedule.
  {
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    const every = () => window.document.getElementById('zfsm-replicate-every');
    const repeat = async value => { every().value = value; every().dispatchEvent(new window.Event('change')); await settle(); };
    const shown = id => window.document.getElementById(id).style.display !== 'none';
    const rows = () => [shown('zfsm-replicate-days-row'), shown('zfsm-replicate-time-row'), shown('zfsm-replicate-keep-row'), shown('zfsm-replicate-repeat-help'), snap().value, snap().disabled];
    const remake = () => window.document.getElementById('zfsm-replicate-remake');
    const keep = () => window.document.getElementById('zfsm-replicate-keep');
    const copyKeeps = () => window.document.getElementById('zfsm-replicate-copy-keeps');
    const time = () => window.document.getElementById('zfsm-replicate-time');
    const days = () => Array.from(window.document.querySelectorAll('.zfsm-replicate-day'));
    assert.equal(window.Swal2.getPopup().style.width, '44em', 'Replicate opens as a form, wider than a message');
    assert.deepEqual([every().value, rows(), every().labels[0].textContent.startsWith('Repeat:')], ['', [false, false, false, false, 'b', false], true], 'Once, with no days, time, Keep or its help, and the newest snapshot picked');
    await repeat('days');
    assert.deepEqual([rows(), posts.at(-1), held()], [[true, true, true, true, '', true], {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: ''}, false], 'On days of the week: its days, time, Keep and help show, and Snapshot is Take one now, planned');
    assert.equal(shown('zfsm-replicate-cron-row'), false, 'and no Cron line');
    assert.deepEqual([days().map(box => box.labels[0].textContent.trim()), days().every(box => box.checked), time().labels[0].textContent.startsWith('Starts at (this server\'s time):'), time().value],
      [['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'], true, true, '00:00'], 'its days Monday first, all ticked, and a start time');
    const planned = posts.length;
    await repeat('hourly');
    assert.deepEqual([rows(), posts.length, keep().labels[0].textContent.startsWith('Snapshots to keep in the source:'), keep().placeholder], [[false, false, true, true, '', true], planned, true, 'all'], 'Every hour: Keep, empty for all, with no days or time, and no new plan, as Snapshot did not change');
    assert.deepEqual([shown('zfsm-replicate-copy-keeps-row'), copyKeeps().labels[0].textContent.startsWith('Snapshots to keep in the copy:'), copyKeeps().placeholder], [true, true, 'same as source'], 'and Copy Keeps, empty for the same as its source');
    assert.deepEqual([shown('zfsm-replicate-remake-row'), remake().checked], [true, false], 'and If the copy is gone, unticked');
    assert.equal(shown('zfsm-replicate-cron-row'), false, 'and no Cron line');
    const cronLine = () => window.document.getElementById('zfsm-replicate-cron');
    await repeat('cron');
    assert.deepEqual([rows(), shown('zfsm-replicate-cron-row'), shown('zfsm-replicate-copy-keeps-row'), shown('zfsm-replicate-remake-row'), cronLine().labels[0].textContent.startsWith('Cron line:'), cronLine().placeholder, cronLine().value],
      [[false, false, true, true, '', true], true, true, true, true, '*/15 * * * *', ''], 'Custom (cron): an empty Cron line, Keep, Copy Keeps and If the copy is gone, with no days or time');
    await repeat('monthly');
    assert.deepEqual([rows(), shown('zfsm-replicate-date-row'), shown('zfsm-replicate-cron-row'), window.document.getElementById('zfsm-replicate-date').labels[0].firstChild.textContent],
      [[false, true, true, true, '', true], true, false, 'Day:'], 'Monthly: Day and a start time, with Keep and no days or Cron line');
    await repeat('start');
    assert.equal(shown('zfsm-replicate-date-row'), false, 'no other choice has a Day');
    assert.deepEqual([rows(), shown('zfsm-replicate-cron-row'), shown('zfsm-replicate-copy-keeps-row'), shown('zfsm-replicate-remake-row')], [[false, false, true, true, '', true], false, true, true],
      'When the array starts: Keep, Copy Keeps and If the copy is gone, with no days, time or Cron line');
    remake().checked = true;
    await repeat('');
    assert.deepEqual([rows(), shown('zfsm-replicate-copy-keeps-row'), shown('zfsm-replicate-remake-row'), shown('zfsm-replicate-cron-row')], [[false, false, false, false, '', false], false, false, false], 'back to Once: the rows and help go, and Snapshot can be picked again');
    snap().value = 'b';
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: 'b', destination: 'backup/data', server: '', every: '', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: ''},
      'Once sends no If the copy is gone, though it stayed ticked');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('days');
    days().forEach(box => { box.checked = ['1', '3', '5'].includes(box.value); });
    time().value = '13:30';
    keep().value = ' 30 ';
    copyKeeps().value = ' 30d 12M ';
    remake().checked = true;
    window.document.getElementById('zfsm-replicate-replace').checked = true;
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: 'days', time: '13:30', days: '1,3,5', keep: '30', copy_keeps: '30d 12M', remake: '1', replace: '1'},
      'Replicate starts it with its days, time, Keep, Copy Keeps, If the copy is gone and Replace');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('cron');
    cronLine().value = ' 0 3  1 * * ';
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: 'cron', time: ' 0 3  1 * * ', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: ''},
      'Custom (cron) sends its Cron line as typed, as the time');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('monthly');
    window.document.getElementById('zfsm-replicate-date').value = '15';
    time().value = '03:05';
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([posts.at(-1).cmd, posts.at(-1).every, posts.at(-1).time], ['replicatedataset', 'cron', '5 3 15 * *'], 'Monthly sends the cron line of its day and time');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('start');
    keep().value = ' 5 ';
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: 'start', time: '00:00', days: '1,2,3,4,5,6,0', keep: '5', copy_keeps: ''},
      'When the array starts sends its choice and Keep');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('called');
    assert.deepEqual([rows(), shown('zfsm-replicate-cron-row'), shown('zfsm-replicate-copy-keeps-row'), shown('zfsm-replicate-remake-row')], [[false, false, true, true, '', true], false, true, true],
      'When a script starts it: Keep, Copy Keeps and If the copy is gone, with no days, time or Cron line');
    keep().value = '7';
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: 'called', time: '00:00', days: '1,2,3,4,5,6,0', keep: '7', copy_keeps: ''},
      'When a script starts it sends its choice and Keep');
    window.Swal2.close();
    // Sends: any repeat shows it; its choice is planned, and a repeat of the newest takes no snapshot, so has none to keep in the source.
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    const sends = () => window.document.getElementById('zfsm-replicate-sends');
    const give = async value => { sends().value = value; sends().dispatchEvent(new window.Event('change')); await settle(); };
    const empty = () => [copyKeeps().placeholder, ['same', 'every'].filter(which => shown('zfsm-replicate-copy-keeps-' + which)).join()];
    const now = () => Array.from(window.document.querySelectorAll('.zfsm-replicate-now')).filter(line => line.style.display !== 'none').map(line => line.textContent);
    const picking = () => snap().closest('p').style.display !== 'none';
    const starts = ['It runs in the background: the row shows how far it got, and a notification says when it finishes.', 'A repeat runs now, then as Repeat says.'];
    assert.equal(shown('zfsm-replicate-sends-row'), false, 'Once has no Sends');
    await repeat('hourly');
    assert.deepEqual([shown('zfsm-replicate-sends-row'), sends().labels[0].firstChild.textContent, sends().value, empty()], [true, 'Sends:', '', ['same as source', 'same']], 'a repeat shows it, on a new snapshot, whose copy keeps the same as its source');
    const sent = {cmd: 'previewreplicate', zdataset: 'tank/new', destination: 'backup/data', server: ''};
    let asked = posts.length;
    await give('all');
    assert.deepEqual([posts.length - asked, posts.at(-1), snap().value, shown('zfsm-replicate-keep-row'), empty()], [1, {...sent, snapshot: '', sends: 'all'}, '', true, ['all', 'every']],
      'all since the last copy: planned once, with Take one now, Keep, and a copy that keeps all while its Keep is empty');
    asked = posts.length;
    await repeat('start');
    assert.equal(posts.length, asked, 'another time for it plans nothing again');
    const answered = replicateAnswer;
    replicateAnswer = data => data.sends === 'newest' ? {...options, can_proceed: false, held: true, error: 'backup/data already holds tank/new@b'} : answered(data);
    await give('newest');
    assert.deepEqual([posts.at(-1), picking(), shown('zfsm-replicate-keep-row'), shown('zfsm-replicate-copy-keeps-row'), planText(), held()],
      [{...sent, snapshot: '', sends: 'newest'}, false, false, true, 'backup/data already holds tank/new@b, so nothing is sent now.', false],
      'the newest: no Snapshot to pick, no Keep in the source, and a copy that has it can start all the same');
    assert.deepEqual(now(), [], 'with nothing to send now, no line says a run starts');
    await give('all');
    assert.deepEqual([now(), picking()], [starts, true], 'one that starts says so again, and shows Snapshot');
    await give('newest');
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/data', server: '', every: 'start', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: '', sends: 'newest'}, 'Replicate sends it');
    window.Swal2.close();
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
    menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
    await settle();
    await repeat('hourly');
    await give('newest');
    await repeat('');
    assert.deepEqual([posts.at(-1), snap().disabled, picking(), held()], [{...sent, snapshot: ''}, false, true, false], 'back to Once: planned without it, and Snapshot can be picked again');
    window.Swal2.clickConfirm();
    await settle();
    assert.equal('sends' in posts.at(-1), false, 'and sent without it, though it stayed picked');
    window.Swal2.close();
    replicateAnswer = answered;
  }
  // Schedules: starts at the dataset's own, shows the rows that fit its choice, and Save sends what is on screen and says the answer.
  {
    names = ['tank', 'tank/data', 'backup', 'backup/My copies', 'usb'];
    schedulePreview = {every: 'days', time: '05:00', days: [1], keep: '1', note: 'Hourly <auto>', before: '', after: 'docker start "<app>"', inherited: 'the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes',
      copies: {every: 'hourly', time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '3', copy_keeps: '30d', under: 'usb', server: '', servers: ['nas', 'box'], hosts: ['box'],
        inherited: 'Replicate Every Dataset, under backup every hour at :30; it keeps all its snapshots', skipped: ''}, folders: {own: [], above: []}, others: []};
    const schedules = async () => {
      window.addDatasetContext('tank', 'tank/data', 0, 'menu', 0, 'none', '', 'filesystem');
      menu.find(option => option.text === 'Schedules').action({preventDefault() {}});
      await settle();
    };
    await schedules();
    const every = () => window.document.getElementById('zfsm-schedules-every');
    const pick = async value => { every().value = value; every().dispatchEvent(new window.Event('change')); await settle(); };
    const visible = id => window.document.getElementById(id).style.display !== 'none';
    const rows = () => ['days', 'time', 'keep', 'note'].map(row => visible('zfsm-schedules-'+row+'-row')).concat(visible('zfsm-schedules-default'), visible('zfsm-schedules-none'));
    const days = () => Array.from(window.document.querySelectorAll('.zfsm-schedules-day'));
    const field = id => window.document.getElementById('zfsm-schedules-'+id);
    assert.deepEqual(posts.at(-1), {cmd: 'previewschedules', zdataset: 'tank/data'}, 'it asks what the dataset has');
    assert.equal(window.Swal2.getPopup().style.width, '44em', 'Schedules opens as a form, wider than a message');
    assert.deepEqual([Array.from(every().options, option => option.textContent), every().value, every().labels[0].textContent.startsWith('Snapshots:'), rows()],
      [['Default (follow the schedule above)', 'None', 'Every hour', 'On days of the week', 'Monthly', 'Custom (cron)', 'When the array starts', 'When a script starts it'], 'days', true, [true, true, true, true, false, false]], 'its own schedule is picked, with its rows');
    assert.deepEqual([days().filter(box => box.checked).map(box => box.value), field('time').value, field('keep').value], [['1'], '05:00', '1'], 'and its days, time and Keep');
    assert.deepEqual([field('note').value, field('note').labels[0].textContent, field('note-hint').textContent, field('note-hint').querySelector('a').href],
      ['Hourly <auto>', 'Note:', 'Each snapshot this schedule takes gets this note, shown in Snapshots Admin. Guide', 'https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#snapshot-notes'],
      'and its note as text, with its hint and Guide');
    const commands = () => [visible('zfsm-schedules-commands-row'), field('commands-row').open];
    assert.deepEqual([commands(), field('before').value, field('after').value, field('commands-row').querySelector('summary').textContent, Array.from(field('commands-row').querySelectorAll('label'), label => label.textContent)],
      [[true, true], '', 'docker start "<app>"', 'Commands before and after the snapshots above', ['Before:', 'After:']], 'and its command as text, unfolded as it has one');
    assert.deepEqual([field('commands-hint').textContent, field('commands-hint').querySelector('a').href], ['Each runs as root, 5 minutes at most. Guide',
      'https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#snapshots'], 'with their hint and Guide');
    assert.equal(field('skipped'), null, 'one a run can take says nothing of it');
    await pick('default');
    assert.equal(commands()[0], true, 'Default keeps the commands shown, as Replication repeats');
    assert.deepEqual([rows(), field('default').textContent], [[false, false, false, false, true, false], 'Default follows the snapshot schedule of tank, every Tuesday at 06:00; it keeps all it takes.'], 'Default says what it follows');
    await pick('none');
    assert.deepEqual([rows(), field('none').textContent], [[false, false, false, false, false, true], 'None: no scheduled snapshots of this dataset, or of those below that follow it. A repeat set in Replicate still runs.'], 'None has no rows, and says what it stops');
    field('commands-row').open = false;
    await pick('hourly');
    assert.deepEqual([rows(), visible('zfsm-schedules-cron-row')], [[false, false, true, true, false, false], false], 'Every hour has Keep and Note');
    assert.deepEqual(commands(), [true, false], 'and the commands, which stay as they were folded');
    await pick('cron');
    assert.deepEqual([rows(), visible('zfsm-schedules-cron-row'), field('cron').value], [[false, false, true, true, false, false], true, ''], 'Custom (cron) has an empty Cron line, Keep and Note');
    await pick('start');
    assert.deepEqual([rows(), visible('zfsm-schedules-cron-row')], [[false, false, true, true, false, false], false], 'When the array starts has Keep and Note, and no Cron line');
    await pick('days');
    assert.equal(visible('zfsm-schedules-cron-row'), false, 'On days of the week has no Cron line');
    days().forEach(box => { box.checked = ['1', '3'].includes(box.value); });
    field('time').value = '13:30';
    field('keep').value = ' 2 ';
    // Replication: its own copies, with Server and Copy Under for a repeat and what Default follows.
    const copy = id => window.document.getElementById('zfsm-copies-'+id);
    const copyRows = () => ['days', 'time', 'keep', 'server', 'under'].map(row => visible('zfsm-copies-'+row+'-row')).concat(visible('zfsm-copies-default'), visible('zfsm-copies-none'));
    const pickCopies = async value => { copy('every').value = value; copy('every').dispatchEvent(new window.Event('change')); await settle(); };
    assert.deepEqual([Array.from(copy('every').options, option => option.textContent), copy('every').value, copy('every').labels[0].textContent.startsWith('Replication:'), copyRows(), copy('under').value, copy('keep').value],
      [['Default (follow the schedule above)', 'None', 'Every hour', 'On days of the week', 'Monthly', 'Custom (cron)', 'When the array starts', 'When a script starts it'], 'hourly', true, [false, false, true, true, true, false, false], 'usb', '3'], 'its own copies are picked, with Server, Copy Under and Keep');
    const hints = () => [visible('zfsm-copies-under-here'), visible('zfsm-copies-under-there')];
    const server = async value => { copy('server').value = value; copy('server').dispatchEvent(new window.Event('change')); await settle(); };
    assert.deepEqual([Array.from(copy('server').options, option => option.textContent), copy('server').value, copy('server').labels[0].textContent, hints()],
      [['This server', 'nas', 'box'], '', 'Server:This servernasbox', [true, false]], 'Server offers This server, each trusted one and each ZFS host, This server picked, with its Copy Under hint');
    await server('nas');
    assert.deepEqual([visible('zfsm-copies-copy-keeps-row'), hints(), copy('under-there').textContent],
      [false, [false, true], 'Inside the dataset that server keeps for this server\'s copies; a run makes it if missing. Guide'],
      'a server hides Copy Keeps, which its Keep Replicas decides, and shows its own hint');
    await server('box');
    assert.deepEqual([visible('zfsm-copies-copy-keeps-row'), hints(), copy('under-here').textContent],
      [true, [true, false], 'A dataset already there, by its full name (here, in another pool): tank/data goes to backup/tank/data. Guide'],
      'a ZFS host shows Copy Keeps, as this server does, and the hint of a dataset by its full name');
    const offers = () => { copy('server').focus(); copy('under').focus(); return offered('zfsm-copies-under'); };
    assert.equal(offers(), null, 'and its datasets can\'t be listed here');
    await server('');
    assert.deepEqual([visible('zfsm-copies-copy-keeps-row'), hints()], [true, [true, false]], 'This server again shows them');
    assert.deepEqual(offers(), ['backup', 'backup/My copies', 'usb'], 'and Copy Under offers its datasets, but none in the source\'s own pool');
    assert.deepEqual([visible('zfsm-copies-copy-keeps-row'), copy('copy-keeps').value, field('copy-keeps')], [true, '30d', null], 'and their Copy Keeps; Snapshots has none');
    assert.deepEqual([rows(), copy('skipped')], [[true, true, true, true, false, false], null], 'Snapshots\' rows stay as they were, and one it copies says nothing of it');
    await pickCopies('default');
    assert.deepEqual([copyRows(), copy('default').textContent], [[false, false, false, false, false, true, false], 'Default follows Replicate Every Dataset, under backup every hour at :30; it keeps all its snapshots.'], 'Default says what it follows');
    // Sends, for copies only: the newest takes no snapshot, so has none to keep in the source, nor a command to run about one.
    await pickCopies('hourly');
    const pickSends = async value => { copy('sends').value = value; copy('sends').dispatchEvent(new window.Event('change')); await settle(); };
    assert.deepEqual([visible('zfsm-copies-sends-row'), copy('sends').value, copy('copy-keeps').placeholder, field('sends')], [true, '', 'same as source', null], 'copies have Sends, on a new snapshot');
    await pick('none');
    await pickSends('newest');
    assert.deepEqual([copyRows(), visible('zfsm-copies-copy-keeps-row'), copy('copy-keeps').placeholder, commands()[0]], [[false, false, false, true, true, false, false], true, 'all', false], 'the newest: no Keep in the source and no commands');
    await pickSends('all');
    assert.deepEqual([copyRows()[2], commands()[0]], [true, true], 'all since the last copy has both');
    await pickSends('newest');
    await pick('days');
    assert.equal(commands()[0], true, 'and Snapshots\' repeat has its commands with either');
    await pickCopies('none');
    assert.equal(visible('zfsm-copies-sends-row'), false, 'no copies, no Sends');
    await pickSends('');
    assert.deepEqual([copyRows(), copy('none').textContent], [[false, false, false, false, false, false, true], 'None: no scheduled copies of this dataset, or of those below that follow it. A repeat set in Replicate still runs.'], 'None has no rows, and says what it stops');
    assert.equal(commands()[0], true, 'the commands stay with Snapshots\' repeat');
    await pick('default');
    assert.equal(commands()[0], false, 'and go when neither repeats');
    await pick('days');
    await pickCopies('days');
    window.document.querySelectorAll('.zfsm-copies-day').forEach(box => { box.checked = box.value === '6'; });
    copy('time').value = '02:15';
    copy('keep').value = ' 7d ';
    copy('copy-keeps').value = ' all ';
    copy('under').value = 'backup/Cold Storage ';
    field('note').value = ' Before the update ';
    field('before').value = 'docker stop app';
    scheduleAnswer = JSON.stringify({said: 'Saved: <b>tank/data</b>', schedules_html: '<span>x</span>'});
    await confirm();
    assert.deepEqual(posts.at(-1), {cmd: 'scheduledataset', zdataset: 'tank/data', every: 'days', time: '13:30', days: '1,3', keep: '2', note: ' Before the update ', before: 'docker stop app', after: 'docker start "<app>"', copy_every: 'days', copy_time: '02:15', copy_days: '6', copy_keep: '7d', copy_keeps: 'all', under: 'backup/Cold Storage ',
      server: '', datasets: '', copy_datasets: ''}, 'Save sends both parts as on screen, Copy Under and Note as typed: a name may end in a space');
    const text = () => window.Swal2.getHtmlContainer().textContent;
    const result = () => [window.Swal2.getTitle().textContent, window.Swal2.getIcon().classList.contains('swal2-error'), text()];
    assert.deepEqual(result(), ['Schedules Result', false, 'Saved: <b>tank/data</b>'], 'and shows what was saved, as text');
    // Datasets: each part its own, for a repeat; what its choice leaves out is said, and Save sends it.
    schedulePreview = Object.assign({}, schedulePreview, {datasets: 'below', below: 'the snapshot schedule of <b>tank</b>', copies: Object.assign({}, schedulePreview.copies, {datasets: '', below: 'Replicate Every Dataset, which is off: no scheduled copies'})});
    await schedules();
    const scope = part => [visible('zfsm-'+part+'-datasets-row'), window.document.getElementById('zfsm-'+part+'-datasets').value, visible('zfsm-'+part+'-datasets-below'), visible('zfsm-'+part+'-datasets-self')];
    const pickScope = async (part, value) => { const select = window.document.getElementById('zfsm-'+part+'-datasets'); select.value = value; select.dispatchEvent(new window.Event('change')); await settle(); };
    assert.deepEqual([Array.from(field('datasets').options, option => option.textContent), field('datasets').labels[0].textContent.startsWith('Datasets:'), scope('schedules'), scope('copies')],
      [['This dataset and those below', 'This dataset only', 'Only those below'], true, [true, 'below', true, false], [true, '', false, false]], 'each part opens with its own choice');
    assert.deepEqual([field('datasets-below').textContent, field('datasets-files').textContent, field('datasets-files').querySelector('a').href],
      ['Datasets below without their own schedule follow the snapshot schedule of <b>tank</b>.', 'A snapshot of this dataset does not include the files of the datasets below it: each needs its own. Guide',
        'https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#default-and-none'], 'what those below follow as text, and the hint');
    await pickScope('copies', 'self');
    await pickScope('schedules', 'self');
    assert.deepEqual([scope('schedules'), scope('copies'), field('datasets-self').textContent, copy('datasets-self').textContent],
      [[true, 'self', false, true], [true, 'self', false, true], 'This dataset gets no scheduled snapshots. A repeat set in Replicate still runs.', 'This dataset gets no scheduled copies. A repeat set in Replicate still runs.'], 'Only those below says what this dataset goes without');
    await pickScope('copies', 'below');
    assert.deepEqual([scope('copies'), copy('datasets-below').textContent], [[true, 'below', true, false], 'Datasets below without their own schedule follow Replicate Every Dataset, which is off: no scheduled copies.'], 'and the copies\' own');
    scheduleAnswer = JSON.stringify({error: 'Nothing was saved: x'});
    await confirm();
    assert.deepEqual([posts.at(-1).datasets, posts.at(-1).copy_datasets], ['self', 'below'], 'Save sends both');
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([scope('schedules'), scope('copies')], [[true, 'self', false, true], [true, 'below', true, false]], 'a Save refused opens with them again');
    await pick('none');
    await pickCopies('default');
    assert.deepEqual([visible('zfsm-schedules-datasets-row'), visible('zfsm-copies-datasets-row')], [false, false], 'None and Default have no such choice');
    scheduleAnswer = JSON.stringify({said: 'Saved', schedules_html: '<span>x</span>'});
    await confirm();
    assert.deepEqual([posts.at(-1).datasets, posts.at(-1).copy_datasets], ['', ''], 'and send none');
    // A part that what Default follows filled in names that schedule, once a repeat is picked.
    const scoped = schedulePreview;
    schedulePreview = Object.assign({}, scoped, {every: 'default', filled: true, copies: Object.assign({}, scoped.copies, {every: 'none', date: 4, filled: true, below: 'the copies of tank'})});
    await schedules();
    const filled = () => ['schedules', 'copies'].map(part => visible('zfsm-'+part+'-datasets-row') && window.document.getElementById('zfsm-'+part+'-filled').textContent);
    assert.deepEqual(filled(), [false, false], 'Default and None have nothing filled in to show');
    await pick('days');
    assert.deepEqual(filled(), ['Snapshots to keep, and when it runs if that fits the choice above, are filled in from the snapshot schedule of <b>tank</b>.', false], 'Snapshots says which fields and whose, as text');
    await pickCopies('hourly');
    assert.equal(filled()[1], 'Sends, what to keep, where the copies go, and when it runs if that fits the choice above, are filled in from the copies of tank.', 'so does Replication');
    assert.equal(field('from'), null, 'no other dataset with its own schedule: no Copy from');
    const week = [0, 1, 2, 3, 4, 5, 6];
    const ownPart = (every, time, more) => Object.assign({every, time, days: week, date: 1, keep: '', datasets: ''}, more);
    const bare = {copy_keeps: '', sends: '', under: '', server: ''};
    schedulePreview = Object.assign({}, schedulePreview, {others: [
      {dataset: 'tank/a<b>', schedules: ownPart('days', '04:50', {days: [1, 3], keep: '7d 4w', datasets: 'below'}), copies: ownPart('cron', '20 */6 * * *', {keep: '9', copy_keeps: '60d', sends: 'all', under: 'backup/My copies', server: 'box', datasets: 'self'}), copies_not: ''},
      {dataset: 'tank/c', schedules: ownPart('monthly', '02:20', {date: 9}), copies: null, copies_not: ''},
      {dataset: 'tank/d', schedules: ownPart('none', '00:00'), copies: ownPart('hourly', '00:00', {...bare, under: 'usb'}), copies_not: ''},
      {dataset: 'tank/e', schedules: ownPart('hourly', '00:00'), copies: null, copies_not: 'No server or host here is named gone'}]});
    await schedules();
    const pickFrom = async value => { field('from').value = value; field('from').dispatchEvent(new window.Event('change')); await settle(); };
    const never = ' Its note, commands, Convert New Folders and folder copies are not copied.';
    const filledIn = () => field('from-said').textContent;
    const followed = () => ['schedules', 'copies'].map(part => visible('zfsm-'+part+'-filled'));
    assert.deepEqual([field('from').labels[0].textContent.startsWith('Copy from:'), Array.from(field('from').options, option => [option.textContent, option.disabled]), field('from').value, filledIn(), field('from').getAttribute('aria-describedby')],
      [true, [['Pick a dataset with its own schedule', true], ['tank/a<b>', false], ['tank/c', false], ['tank/d', false], ['tank/e', false]], '', '', 'zfsm-schedules-from-said'], 'each by name, as text, none picked');
    field('note').value = 'Mine';
    copy('keep').value = '5';
    posts.length = 0;
    await pickFrom('tank/a<b>');
    assert.equal(filledIn(), 'Snapshots and Replication are filled in from tank/a<b>.' + never, 'both parts, as text');
    assert.deepEqual([posts, rows(), days().filter(box => box.checked).map(box => box.value), copyRows(), visible('zfsm-copies-cron-row'), visible('zfsm-copies-copy-keeps-row'), hints(), scope('schedules'), scope('copies')],
      [[], [true, true, true, true, false, false], ['1', '3'], [false, false, true, true, true, false, false], true, true, [true, false], [true, 'below', true, false], [true, 'self', false, true]], 'each field\'s row shows, and nothing is sent');
    assert.deepEqual(followed(), [false, false], 'no part\'s fields are from what Default follows now');
    scheduleAnswer = JSON.stringify({error: 'Nothing was saved: x'});
    await confirm();
    const sentFrom = {cmd: 'scheduledataset', zdataset: 'tank/data', every: 'days', time: '04:50', days: '1,3', keep: '7d 4w', datasets: 'below', note: 'Mine', before: '', after: 'docker start "<app>"',
      copy_every: 'cron', copy_time: '20 */6 * * *', copy_days: '1,2,3,4,5,6,0', copy_keep: '9', copy_keeps: '60d', sends: 'all', under: 'backup/My copies', server: 'box', copy_datasets: 'self'};
    assert.deepEqual(posts.at(-1), sentFrom, 'Save sends what that dataset has, with this one\'s own note and commands');
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([field('from').value, filledIn(), followed()], ['tank/a<b>', 'Snapshots and Replication are filled in from tank/a<b>.' + never, [false, false]], 'a Save refused opens with the pick and its line');
    await confirm();
    assert.deepEqual(posts.at(-1), sentFrom, 'and its fields');
    window.Swal2.clickConfirm();
    await settle();
    field('note').value = 'Mine too';
    await pickFrom('tank/c');
    assert.deepEqual([filledIn(), every().value, field('date').value, field('time').value, field('keep').value, field('datasets').value, days().filter(box => box.checked).length],
      ['Snapshots is filled in from tank/c. Replication stays as it is here: tank/c has it on Default.' + never, 'monthly', '9', '02:20', '', '', 7], 'another pick: every field of its part');
    const part = () => ['every', 'cron', 'time', 'date', 'keep', 'copy-keeps', 'sends', 'datasets', 'under', 'server'].map(id => copy(id).value);
    assert.deepEqual([part(), Array.from(window.document.querySelectorAll('.zfsm-copies-day:checked')).length], [['none', '', '00:00', '4', '5', '30d', '', '', 'usb', ''], 7], 'Replication is as it was before the first pick, with the Keep typed then, also after the refused Save');
    assert.equal(field('note').value, 'Mine too', 'and what Copy from never fills in stays as typed since');
    await pickCopies('hourly');
    assert.deepEqual(followed(), [false, true], 'its fields are from what Default follows again');
    copy('keep').value = '12';
    await pickFrom('tank/e');
    assert.deepEqual([copy('every').value, copy('keep').value], ['hourly', '12'], 'a part no pick filled in stays as typed');
    await pickFrom('tank/d');
    assert.deepEqual([filledIn(), rows(), copy('every').value, copy('cron').value, copy('copy-keeps').value, copy('sends').value, copy('under').value, copy('server').value, hints()],
      ['Snapshots and Replication are filled in from tank/d.' + never, [false, false, false, false, false, true], 'hourly', '', '', '', 'usb', '', [true, false]], 'None is filled in too, and empty fields empty what was there');
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).copy_every, posts.at(-1).under, posts.at(-1).server], ['none', 'hourly', 'usb', ''], 'and saved');
    window.Swal2.close();
    await schedules();
    await pickFrom('tank/e');
    assert.equal(filledIn(), 'Snapshots is filled in from tank/e. Replication stays as it is here: No server or host here is named gone.' + never, 'copies to a server that is gone: why they stay');
    await pickCopies('hourly');
    assert.deepEqual(followed(), [false, true], 'Replication\'s fields are still from what Default follows');
    window.Swal2.close();
    await schedules();
    await pickFrom('tank/d');
    await pick('days');
    assert.deepEqual([followed(), field('time').value, field('keep').value], [[false, false], '00:00', ''], 'None fills in every field too');
    window.Swal2.close();
    const onGone = schedulePreview;
    for (const servers of [schedulePreview.copies.servers, []]) {
      schedulePreview = Object.assign({}, onGone, {copies: Object.assign({}, onGone.copies, {every: 'hourly', servers, server: 'old'})});
      await schedules();
      await pickFrom('tank/d');
      await confirm();
      window.Swal2.clickConfirm();
      await settle();
      assert.equal(copy('server').value, '', 'the pick copies here');
      await pickFrom('tank/a<b>');
      await pickFrom('tank/c');
      assert.deepEqual([copy('server').value, copy('every').value, copy('keep').value], ['old', 'hourly', '3'], 'after two picks that fill it in, what it had before the first: a saved server gone from Settings too, not This server');
      window.Swal2.close();
    }
    schedulePreview = onGone;
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {servers: [], hosts: []}), others: schedulePreview.others.slice(2, 3)});
    await schedules();
    await pickFrom('tank/d');
    assert.deepEqual([copy('server'), copy('every').value, copy('under').value], [null, 'hourly', 'usb'], 'with no server to pick there is no Server to fill in');
    window.Swal2.close();
    schedulePreview = Object.assign({}, scoped, {filled: false, copies: Object.assign({}, scoped.copies, {filled: false})});
    await schedules();
    assert.deepEqual([visible('zfsm-schedules-datasets-row'), field('filled'), copy('filled')], [true, null, null], 'a schedule of its own was filled in from nothing');
    schedulePreview = Object.assign({}, schedulePreview, {datasets: '', copies: Object.assign({}, schedulePreview.copies, {sends: 'all'})});
    await schedules();
    assert.equal(copy('sends').value, 'all', 'a saved Sends opens picked');
    await confirm();
    assert.equal(posts.at(-1).sends, 'all', 'and Save sends it');
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {sends: ''})});
    await schedules();
    await server('nas');
    await confirm();
    assert.deepEqual([posts.at(-1).copy_every, posts.at(-1).under, posts.at(-1).server, posts.at(-1).copy_keeps], ['hourly', 'usb', 'nas', ''], 'to a server, Save sends it, and no Copy Keeps');
    await schedules();
    await server('box');
    await confirm();
    assert.deepEqual([posts.at(-1).server, posts.at(-1).copy_keeps], ['box', '30d'], 'to a ZFS host, Save sends its Copy Keeps');
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {server: 'box'})});
    await schedules();
    assert.deepEqual([copy('server').value, visible('zfsm-copies-copy-keeps-row'), hints()], ['box', true, [true, false]], 'one saved on a ZFS host opens with its Copy Keeps and hint');
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {server: ''})});
    await schedules();
    await pick('cron');
    field('cron').value = '*/15 * * * *';
    await pickCopies('cron');
    assert.deepEqual([copyRows(), visible('zfsm-copies-cron-row'), visible('zfsm-copies-copy-keeps-row')], [[false, false, true, true, true, false, false], true, true], 'Custom (cron) copies: Server, Copy Under, Keep, Copy Keeps and a Cron line');
    copy('cron').value = '0 3 1 * *';
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).time, posts.at(-1).copy_every, posts.at(-1).copy_time], ['cron', '*/15 * * * *', 'cron', '0 3 1 * *'], 'Save sends each part\'s Cron line as its time');
    schedulePreview = Object.assign({}, schedulePreview, {every: 'cron', time: '*/15 * * * *', copies: Object.assign({}, schedulePreview.copies, {every: 'cron', time: '0 3 1,15 * *'})});
    await schedules();
    assert.deepEqual([every().value, visible('zfsm-schedules-cron-row'), field('cron').value, copy('every').value, visible('zfsm-copies-cron-row'), copy('cron').value],
      ['cron', true, '*/15 * * * *', 'cron', true, '0 3 1,15 * *'], 'a saved Custom (cron) opens with its Cron line in each part');
    schedulePreview = Object.assign({}, schedulePreview, {every: 'monthly', time: '03:05', date: 15, copies: Object.assign({}, schedulePreview.copies, {every: 'monthly', time: '23:00', date: 28})});
    await schedules();
    assert.deepEqual([every().value, rows(), visible('zfsm-schedules-date-row'), field('date').value, field('time').value, copy('every').value, copyRows(), visible('zfsm-copies-date-row'), copy('date').value, copy('time').value],
      ['monthly', [false, true, true, true, false, false], true, '15', '03:05', 'monthly', [false, true, true, true, true, false, false], true, '28', '23:00'], 'a saved Monthly opens with its Day and start time in each part');
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).time, posts.at(-1).copy_every, posts.at(-1).copy_time], ['cron', '5 3 15 * *', 'cron', '0 23 28 * *'], 'Save sends each part\'s as its cron line');
    await schedules();
    await pick('start');
    await pickCopies('start');
    assert.deepEqual([rows(), copyRows(), visible('zfsm-schedules-cron-row'), visible('zfsm-copies-cron-row'), visible('zfsm-copies-copy-keeps-row')],
      [[false, false, true, true, false, false], [false, false, true, true, true, false, false], false, false, true], 'When the array starts in each part: Keep, Note for snapshots, and for copies Server, Copy Under and Copy Keeps; no Cron line');
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).copy_every], ['start', 'start'], 'Save sends When the array starts for each part');
    schedulePreview = Object.assign({}, schedulePreview, {every: 'start', time: '00:00', copies: Object.assign({}, schedulePreview.copies, {every: 'start', time: '00:00'})});
    await schedules();
    assert.deepEqual([every().value, rows(), copy('every').value, copyRows()], ['start', [false, false, true, true, false, false], 'start', [false, false, true, true, true, false, false]], 'a saved When the array starts opens picked, with its rows');
    await pick('called');
    await pickCopies('called');
    assert.deepEqual([rows(), copyRows()], [[false, false, true, true, false, false], [false, false, true, true, true, false, false]], 'When a script starts it in each part: the rows of When the array starts');
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).copy_every], ['called', 'called'], 'Save sends When a script starts it for each part');
    await schedules();
    await pick('days');
    await pickCopies('days');
    assert.deepEqual([field('time').value, copy('time').value], ['00:00', '00:00'], 'and On days of the week then starts at 00:00, not the line');
    window.Swal2.close();
    schedulePreview = Object.assign({}, schedulePreview, {every: 'days', time: '05:00', copies: Object.assign({}, schedulePreview.copies, {every: 'hourly', time: '00:00'})});
    const saved = async answer => {
      scheduleAnswer = answer;
      await schedules();
      await confirm();
      return result();
    };
    assert.deepEqual(await saved(JSON.stringify({said: '', error: 'Nothing was saved: tank/data is gone'})), ['Schedules Result', true, 'Nothing was saved: tank/data is gone'], 'a refusal says why');
    // Closed, it opens Schedules again with what was typed, shown or not; one that may have saved, or replaced by another dialog, does not.
    schedulePreview = Object.assign({}, schedulePreview, {keep: '3'});
    await schedules();
    field('keep').value = '7x';
    field('note').value = 'Typed';
    field('time').value = '06:00';
    scheduleAnswer = JSON.stringify({said: '', error: 'Nothing was saved: under Snapshots to keep'});
    await confirm();
    posts.length = 0;
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([posts, field('keep').value, field('note').value, field('time').value], [[{cmd: 'previewschedules', zdataset: 'tank/data'}], '7x', 'Typed', '06:00'], 'a refusal closed: Schedules again, as typed');
    // Its server gone from Settings since: still the one picked, so the next Save names it too, not this server.
    const listed = schedulePreview;
    window.document.getElementById('zfsm-copies-server').value = 'box';
    await confirm();
    schedulePreview = Object.assign({}, listed, {copies: Object.assign({}, listed.copies, {servers: ['nas']})});
    window.Swal2.clickConfirm();
    await settle();
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts[0].cmd, posts[0].server], ['scheduledataset', 'box'], 'a server gone since a refused Save');
    schedulePreview = listed;
    window.Swal2.clickConfirm();
    await settle();
    await confirm();
    posts.length = 0;
    window.Swal2.fire({title: 'Another'});
    await settle();
    assert.deepEqual([window.Swal2.getTitle().textContent, posts], ['Another', []], 'a refusal whose place another dialog took leaves that one open');
    window.Swal2.close();
    for (const answer of ['<br>', JSON.stringify({said: 'Saved', error: 'The schedules were saved, but', schedules_html: '<span>x</span>'})]) {
      await saved(answer);
      posts.length = 0;
      window.Swal2.clickConfirm();
      await settle();
      assert.deepEqual([window.Swal2.isVisible(), posts], [false, []], 'one that may have saved, or did, stays closed: ' + answer);
    }
    assert.deepEqual(await saved('<br>'), ['Schedules Result', true, 'The answer could not be read. Reload the page and open Schedules to see what was saved.'], 'an answer that is no JSON says so');
    assert.deepEqual(await saved(JSON.stringify({succeeded: [], failed: {request: 'Could not save: no entropy'}})), ['Schedules Result', true, 'Could not save: no entropy. Reload the page and open Schedules to see what was saved.'],
      'a failure the backend names says it');
    // Convert New Folders: a new tick is reviewed before Save, one saved before is not.
    window.Swal2.close();
    scheduleAnswer = JSON.stringify({said: 'Saved'});
    schedulePreview = Object.assign({}, schedulePreview, {convert: false, convert_vms: false, convert_out: ''});
    scheduleConvert = {folders: ['films', '<b>tv</b>'], stop: ['plex'], left: {old: 'In use: this server'}, clones: true, blocker: '', turns_on: '7.1'};
    await schedules();
    const convertRow = visible('zfsm-schedules-convert-row');
    await pick('default');
    await pickCopies('default');
    assert.deepEqual([convertRow, visible('zfsm-schedules-convert-row')], [true, false], 'Convert New Folders shows with a repeat only');
    await pickCopies('days');
    assert.equal(visible('zfsm-schedules-convert-row'), true, 'of either part');
    assert.equal(visible('zfsm-schedules-convert-more'), false, 'Leave Out Folders waits for the tick');
    field('convert').click();
    assert.equal(visible('zfsm-schedules-convert-more'), true, 'and shows with it');
    field('convert-out').value = 'tv_*';
    field('note').value = 'Typed';
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts, window.Swal2.getTitle().textContent, window.Swal2.getConfirmButton().textContent], [[{cmd: 'previewscheduleconvert', zdataset: 'tank/data', convert_out: 'tv_*', convert_vms: ''}], 'Convert New Folderstank/data', 'Save'], 'Save with a new tick asks what it does, and saves nothing yet');
    assert.match(text(), /The next run converts these folders in tank\/data to datasets, before its snapshots or copies:.*films.*<b>tv<\/b>.*It stops these containers meanwhile, and starts them again after:.*plex.*It leaves these alone:.*old: In use: this server.*Each later run does the same with every new folder\..*Unraid before 7\.1 can import this pool read-only only/s, 'its review');
    posts.length = 0;
    window.Swal2.clickCancel();
    await settle();
    assert.deepEqual([posts, field('convert').checked, field('convert-out').value, visible('zfsm-schedules-convert-more'), field('note').value], [[{cmd: 'previewschedules', zdataset: 'tank/data'}], true, 'tv_*', true, 'Typed'], 'Back: Schedules as typed, nothing saved');
    await confirm();
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([posts.at(-1).cmd, posts.at(-1).convert, posts.at(-1).convert_out, posts.at(-1).turns_on, posts.at(-1).reviewed, posts.at(-1).note, text()], ['scheduledataset', '1', 'tv_*', '7.1', '1', 'Typed', 'Saved'], 'agreed to: Save, with the Unraid the review named');
    scheduleConvert = {folders: [], stop: [], left: {}, clones: false, blocker: 'x', turns_on: ''};
    await schedules();
    field('convert').checked = true;
    await confirm();
    assert.match(text(), /^No folder in tank\/data can be converted now\.Each later run does the same with every new folder\. The files are copied, not cloned, so the pool needs free space for a second copy of each folder\.$/, 'the review with nothing to convert yet');
    window.Swal2.close();
    await settle();
    scheduleConvert = {succeeded: [], failed: {'tank/data': 'Destructive Mode is off'}};
    await schedules();
    field('convert').checked = true;
    posts.length = 0;
    await confirm();
    assert.deepEqual([text(), window.Swal2.getConfirmButton().style.display, posts.map(post => post.cmd)], ['Destructive Mode is off. Nothing was saved.', 'none', ['previewscheduleconvert']], 'a review that can\'t be: why, and nothing to save');
    window.Swal2.close();
    await settle();
    schedulePreview = Object.assign({}, schedulePreview, {convert: true, convert_out: 'a, "<b>'});
    await schedules();
    assert.deepEqual([field('convert').checked, field('convert-out').value], [true, 'a, "<b>'], 'a saved tick opens ticked, with its folders');
    posts.length = 0;
    await confirm();
    assert.deepEqual(posts.map(post => [post.cmd, post.convert, post.convert_out, 'reviewed' in post]), [['scheduledataset', '1', 'a, "<b>', false]], 'and is saved again with no review');
    for (const [out, asks] of [['"<b>,a , c', false], ['a', true]]) {
      await schedules();
      field('convert-out').value = out;
      posts.length = 0;
      scheduleConvert = {folders: ['b'], stop: [], left: {}, clones: true, blocker: '', turns_on: ''};
      await confirm();
      assert.deepEqual([posts[0].cmd, posts[0].convert_out], [asks ? 'previewscheduleconvert' : 'scheduledataset', out], 'a name taken out is reviewed, one added is not: '+out);
      window.Swal2.close();
      await settle();
    }
    // Shut Down VMs beside a tick saved before: reviewed too, and Save waits for its risk to be accepted.
    const risky = ' This is also so for VMs added later.';
    for (const [vms, heading] of [[['Windows <11>', 'Debian'], 'It shuts down these VMs meanwhile: Windows <11>, Debian'], [[], 'It shuts down the VMs that use one of its folders; there is none to shut down now']]) {
      scheduleConvert = {folders: ['b'], stop: [], vms, vm_seconds: 90, left: {}, clones: true, blocker: '', turns_on: '7.1'};
      await schedules();
      assert.deepEqual([field('convert-vms').checked, field('convert-vms').closest('label').textContent], [false, 'Shut Down VMs'], 'off by default');
      field('convert-vms').click();
      posts.length = 0;
      await confirm();
      assert.deepEqual([posts, tick().textContent.trim()], [[{cmd: 'previewscheduleconvert', zdataset: 'tank/data', convert_out: 'a, "<b>', convert_vms: '1'}], 'I accept this risk. Shut down the VMs that use a folder each time'], 'turning it on asks');
      assert.equal(window.document.getElementById('zfsm-stops-vms').textContent.trim(), heading + risk + risky, 'the VMs, and the risk');
      assert.deepEqual(await greyed(), [0, true], 'Save waits for the tick');
      tick().querySelector('input').click();
      window.Swal2.clickConfirm();
      await settle();
      assert.deepEqual([posts.at(-1).cmd, posts.at(-1).convert_vms, posts.at(-1).reviewed, posts.at(-1).turns_on, text()], ['scheduledataset', '1', '1', '7.1', 'Saved'], 'accepted: Save says it was reviewed');
    }
    schedulePreview = Object.assign({}, schedulePreview, {convert_vms: true});
    for (const [on, sent] of [[true, '1'], [false, '']]) {
      await schedules();
      if (!on) field('convert-vms').click();
      posts.length = 0;
      await confirm();
      assert.deepEqual(posts.map(post => [post.cmd, post.convert_vms, 'reviewed' in post]), [['scheduledataset', sent, false]], 'saved before, or turned off: no review: ' + on);
    }
    // Another tab left out a name meanwhile: Save is refused, and the next one, from Schedules opened again, is reviewed.
    schedulePreview = Object.assign({}, schedulePreview, {convert_out: ''});
    await schedules();
    schedulePreview = Object.assign({}, schedulePreview, {convert_out: 'downloads'});
    scheduleAnswer = JSON.stringify({said: '', error: 'Nothing was saved: Convert New Folders was changed'});
    posts.length = 0;
    await confirm();
    window.Swal2.clickConfirm();
    await settle();
    await confirm();
    assert.deepEqual(posts.map(post => post.cmd), ['scheduledataset', 'previewschedules', 'previewscheduleconvert'], 'a refused Save comes to its review');
    window.Swal2.close();
    await settle();
    scheduleAnswer = JSON.stringify({said: 'Saved'});
    await schedules();
    field('convert').checked = false;
    posts.length = 0;
    await confirm();
    assert.deepEqual(posts.map(post => [post.cmd, 'convert' in post, 'convert_out' in post, 'convert_vms' in post]), [['scheduledataset', false, false, false]], 'unticked: Save sends no tick');
    window.Swal2.close();
    schedulePreview = Object.assign({}, schedulePreview, {convert: false, convert_vms: false, convert_out: ''});
    scheduleAnswer = null;
    await schedules();
    await confirm();
    replies.at(-1).reject();
    await settle();
    assert.deepEqual(result(), ['Schedules Result', true, 'The request failed. Reload the page and open Schedules to see what was saved.'], 'a request that fails says so');
    schedulePreview = {every: 'default', time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '', inherited: 'Snapshot Every Dataset, every hour at :30; it keeps all it takes',
      warning: {fact: 'tank/<i>data</i> has Sanoid or Syncoid snapshots', impact: 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', guide: 'sanoid-or-syncoid-snapshots'}, skipped: '',
      copies: {every: 'default', time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '', under: 'backup', server: 'gone', servers: ['gone'], servers_error: 'remotes.json could not be read',
        inherited: 'Replicate Every Dataset, under backup every hour at :30; it keeps all its snapshots',
        skipped: 'tank/<i>data</i> is in pool backup, where its copy would go'}, folders: {own: [], above: []}, others: []};
    await schedules();
    const line = field('skipped');
    assert.deepEqual([line?.querySelector('b')?.textContent, line?.textContent, line?.querySelectorAll('i:not(.fa)').length, line?.parentElement.firstElementChild === line,
      line?.querySelector('a')?.href], [' tank/<i>data</i> has Sanoid or Syncoid snapshots', ' tank/<i>data</i> has Sanoid or Syncoid snapshotsScheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot. Guide', 0, true,
      'https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#sanoid-or-syncoid-snapshots'], 'one no run takes is warned of first, as text, with its section of the Warnings page');
    const unsent = window.document.getElementById('zfsm-copies-skipped');
    assert.deepEqual([unsent?.textContent, unsent?.querySelectorAll('i').length, unsent?.previousElementSibling.id], ['Replication as saved: tank/<i>data</i> is in pool backup, where its copy would go.', 0, 'zfsm-copies-default'],
      'and one Replication leaves out says why under it, as text');
    copy('every').value = 'hourly';
    copy('every').dispatchEvent(new window.Event('change'));
    await settle();
    assert.deepEqual([copy('server').value, copy('server-row').textContent, visible('zfsm-copies-copy-keeps-row'), hints()], ['gone', 'Server:This servergoneremotes.json could not be read', false, [false, true]],
      'a repeat starts at the server Default follows, kept though the servers can\'t be read, and says so');
    // No server to pick: no Server row, Copy Keeps stays, and Save sends This server.
    window.Swal2.close();
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {server: '', servers: [], servers_error: ''})});
    const from = thrown.length;
    await schedules();
    assert.deepEqual([visible('zfsm-copies-default'), thrown.slice(from)], [true, []], 'no server to pick: the dialog opens with Default shown');
    await pickCopies('hourly');
    assert.deepEqual([copy('server'), copy('server-row'), visible('zfsm-copies-copy-keeps-row'), hints(), thrown.slice(from)], [null, null, true, [true, false], []], 'no server to pick: no Server row, and Copy Keeps stays');
    scheduleAnswer = JSON.stringify({said: 'Saved'});
    await confirm();
    assert.deepEqual([posts.at(-1).cmd, posts.at(-1).server], ['scheduledataset', ''], 'and Save sends This server');
    window.Swal2.close();
    schedulePreview = {failed: {request: 'Invalid dataset name'}};
    await schedules();
    assert.deepEqual([window.Swal2.getIcon().classList.contains('swal2-error'), text(), posts.at(-1).cmd], [true, 'Invalid dataset name', 'previewschedules'], 'a dataset it can\'t read says why, with nothing to save');
    window.Swal2.close();
    // Take Over: shown under a warning it lifts; its review says what runs then no longer skip, a refusal offers no Take Over, and one that worked reopens Schedules.
    const warned = take => Object.assign({}, schedulePreview, {failed: undefined, every: 'default', time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '', note: '', before: '', after: '', inherited: 'Snapshot Every Dataset, which is off: no scheduled snapshots',
      warning: {fact: 'tank/data has Sanoid or Syncoid snapshots', impact: 'Scheduled snapshots and folder copies skip it, and so does Replication unless its Sends is The newest snapshot', guide: 'sanoid-or-syncoid-snapshots'}, skipped: '', take_over: take,
      copies: {every: 'default', time: '00:00', days: [0, 1, 2, 3, 4, 5, 6], keep: '', copy_keeps: '', under: '', server: '', servers: [], inherited: 'Replicate Every Dataset, which is off: no scheduled copies', skipped: ''},
      folders: {own: [], above: []}, others: []});
    const takeOverButton = () => window.document.getElementById('zfsm-schedules-take-over');
    schedulePreview = warned(false);
    await schedules();
    assert.equal(takeOverButton(), null, 'no Take Over where it would not lift the warning');
    window.Swal2.close();
    schedulePreview = warned(true);
    await schedules();
    const plan = '9f86d081884c7d659a2feaa0c55ad015a3bf4f1b2b0b822cd15d6c15b0f00a08';
    takeOverPreview = {can_proceed: true, below: 'tank/data/kid', datasets: ['tank/data', 'tank/data/kid'], read_only: 'tank/data/copy (a copy of tank/src)', copies: ['tank/data/copy'],
      keep: 'Their 3 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: the copies of tank/data and below (tank/data, tank/data/kid).', allow: [], plan: plan};
    field('note').value = 'Typed before Take Over';
    assert.equal(field('commands-row').open, false, 'one with no commands has them folded away');
    field('before').value = 'docker stop app';
    takeOverButton().click();
    await settle();
    assert.deepEqual([posts.at(-1), window.Swal2.getTitle().textContent, text(), window.Swal2.getConfirmButton().textContent, window.Swal2.getConfirmButton().style.display !== 'none'],
      [{cmd: 'previewtakeover', zdataset: 'tank/data'}, 'Take over tank/data?', 'Scheduled snapshots and copies no longer skip tank/data, or these below it with Sanoid or Syncoid snapshots: tank/data/kid.'
        + 'These below it are copies Syncoid made of other datasets here, so they are set Read Only and the schedules leave them out: tank/data/copy (a copy of tank/src).'
        + 'Their 3 Sanoid and Syncoid snapshots join the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes them as they age past its rules: the copies of tank/data and below (tank/data, tank/data/kid). Stop whatever takes them first: one taken after this has the schedules skip it again.'
        + 'Copies on ZFS Master NG servers, and on hosts this dataset\'s scheduled copies don\'t go to, stay where they are. A scheduled copy sends only the changes onto a copy that still matches, and may send everything where there is none.', 'Take Over', true], 'Take Over asks first, naming those below it that runs then no longer skip, the copies it sets Read Only, and whose Keep their snapshots join');
    const plain = window.document.createElement('div');
    plain.innerHTML = window.zfsmTakeOverHtml('tank/data', {can_proceed: true, below: '', datasets: ['tank/data'], read_only: '', copies: [], keep: 'Their 1 Sanoid or Syncoid snapshot joins the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes it as it ages past its rules: snapshot schedules (tank/data).', allow: []});
    assert.equal(plain.textContent.includes('These below it'), false, 'with no copies below it, no line for them');
    assert.deepEqual([plain.textContent.includes('move to'), plain.textContent.includes('These changed'), plain.textContent.includes('These stay'), plain.textContent.includes('These move with'), plain.textContent.includes('zfs allow')], [false, false, false, false, false],
      'nor for copies that move, are rolled back, stay or go along, nor a zfs allow line');
    plain.innerHTML = window.zfsmTakeOverHtml('tank/data', {can_proceed: true, below: '', datasets: ['tank/data'], read_only: '', copies: [], keep: 'Their 1 Sanoid or Syncoid snapshot joins the Keep of the copy schedule that takes snapshots of each dataset, else of its snapshot schedule, which removes it as it ages past its rules: snapshot schedules (tank/data).',
      moves: 'backup/tank_data to backup/tank/data', rollbacks: 'backup/tank_data (85.3 KiB)',
      stays: 'usb/tank_data: tank/data\'s copies go into pool backup, and a copy can\'t move to another pool',
      along: 'backup/tank_data/kid: the scheduled copies of tank/data/kid go to backup/elsewhere/tank/data/kid',
      allow: ['On server box, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run this there as root: zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename backup/zfs_backups',
        'On server box2, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run this there as root: zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename tank/zfs_backups']});
    assert.deepEqual(Array.from(plain.querySelectorAll('p'), p => p.textContent).slice(2), [
      'Copies Syncoid made here or on a host move to where this dataset\'s scheduled copies go, unmounted and Read Only as copies made here are, so the scheduled copies can add to them: backup/tank_data to backup/tank/data.',
      'These changed after their newest snapshot: backup/tank_data (85.3 KiB). Take Over rolls each back to that snapshot first, as Syncoid\'s next run would. Those changes are lost.',
      'These stay where they are: usb/tank_data: tank/data\'s copies go into pool backup, and a copy can\'t move to another pool.',
      'These move with the copy above them: backup/tank_data/kid: the scheduled copies of tank/data/kid go to backup/elsewhere/tank/data/kid.',
      'On server box, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run this there as root: zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename backup/zfs_backups',
      'On server box2, backup runs zfs without sudo, so zfs refuses each step of Take Over that backup has no zfs allow for, and that copy stays where it is. If you have not yet, Cancel and run this there as root: zfs allow backup mount,canmount,volmode,readonly,userprop,rollback,rename tank/zfs_backups',
      'Copies on ZFS Master NG servers, and on hosts this dataset\'s scheduled copies don\'t go to, stay where they are. A scheduled copy sends only the changes onto a copy that still matches, and may send everything where there is none.'], 'copies Syncoid made here or on a ZFS host that move, those rolled back first with how much changed, those that stay, those that go along but send in full, with why, and the zfs allow line of each host in a paragraph of its own');
    takeOverAnswer = {said: 'tank/data taken over from Sanoid and Syncoid, with 1 dataset(s) below it', error: ''};
    schedulePreview = Object.assign(warned(false), {warning: null});
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts.map(post => post.cmd), posts[0], takeOverButton(), visible('zfsm-schedules-default'), field('note').value, field('before').value, field('commands-row').open], [['takeover', 'previewschedules'], {cmd: 'takeover', zdataset: 'tank/data', plan: plan}, null, true,
      'Typed before Take Over', 'docker stop app', true], 'Take Over sends it with the plan its review showed, then Schedules opens again, its warning gone and what was typed there kept');
    window.Swal2.close();
    schedulePreview = warned(true);
    await schedules();
    takeOverPreview = {can_proceed: false, error: 'User Scripts runs ZFS Replication (Scheduled Daily), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first'};
    takeOverButton().click();
    await settle();
    assert.deepEqual([window.Swal2.getIcon().classList.contains('swal2-error'), text(), window.Swal2.getConfirmButton().style.display],
      [true, 'User Scripts runs ZFS Replication (Scheduled Daily), which runs Sanoid or Syncoid on tank: set it to Schedule Disabled first.', 'none'], 'a refusal says why, with no Take Over to press');
    posts.length = 0;
    window.Swal2.close();
    await settle();
    assert.deepEqual([posts.map(post => post.cmd), visible('zfsm-schedules-default')], [['previewschedules'], true], 'closing it opens Schedules again');
    window.Swal2.close();
    await schedules();
    takeOverPreview = {can_proceed: true, below: '', datasets: ['tank/data'], allow: []};
    takeOverButton().click();
    await settle();
    assert.equal(text().startsWith('Scheduled snapshots and copies no longer skip tank/data.'), true, 'none below it: no list');
    takeOverAnswer = {said: '', error: "tank/data could not all be taken over: cannot set property for 'tank/data': permission denied"};
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts.map(post => post.cmd), window.Swal2.getIcon().classList.contains('swal2-error'), text(), window.Swal2.getHtmlContainer().querySelector('p').style.color],
      [['takeover'], true, "tank/data could not all be taken over: cannot set property for 'tank/data': permission denied.", 'rgb(226, 40, 40)'], 'one zfs refuses says why, in red');
    window.Swal2.close();
    await settle();
    assert.equal(visible('zfsm-schedules-default'), true, 'and Schedules opens again once it is closed');
    window.Swal2.close();
    await schedules();
    takeOverButton().click();
    await settle();
    takeOverAnswer = {said: 'tank/data taken over from Sanoid and Syncoid', error: "tank/data taken over, but 'backup/tank_data' did not move: cannot rename 'backup/tank_data': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data' may send everything"};
    await confirm();
    assert.deepEqual([window.Swal2.getIcon().classList.contains('swal2-warning'), text(), window.Swal2.getHtmlContainer().querySelector('p').style.color],
      [true, "tank/data taken over, but 'backup/tank_data' did not move: cannot rename 'backup/tank_data': dataset is busy. It is unmounted and Read Only where it was. The first scheduled copy of 'tank/data' may send everything.", ''],
      'taken over, but a copy did not move: a warning that says which and why, not in red');
    window.Swal2.close();
    await settle();
    assert.equal(visible('zfsm-schedules-default'), true, 'and Schedules opens again once it is closed');
    window.Swal2.close();
    // Take Over with a copy that would stay for want of Replication: setting that first is the first button and sends nothing; Take Over Without It still takes over.
    takeOverPreview = {can_proceed: true, again: false, below: '', datasets: ['tank/data'], read_only: '', copies: [], keep: '', unset: 'backup/tank_data (a copy of tank/data)', allow: [], plan: plan};
    schedulePreview = warned(true);
    await schedules();
    takeOverButton().click();
    await settle();
    const unset = () => window.document.getElementById('zfsm-take-over-unset');
    const shown = button => button.style.display !== 'none' ? button.textContent : null;
    assert.deepEqual([unset().textContent.includes('These backups Syncoid made would stay behind: backup/tank_data (a copy of tank/data)'), shown(window.Swal2.getConfirmButton()), shown(window.Swal2.getDenyButton()), shown(window.Swal2.getCancelButton())],
      [true, 'Set Replication First', 'Take Over Without It', 'Cancel'], 'a copy that would stay behind is named first, with Replication as the first button');
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts.map(post => post.cmd), visible('zfsm-copies-default')], [['previewschedules'], true], 'Set Replication First opens Schedules again and takes nothing over');
    takeOverButton().click();
    await settle();
    takeOverAnswer = {said: 'tank/data taken over from Sanoid and Syncoid', error: ''};
    posts.length = 0;
    window.Swal2.clickDeny();
    await settle();
    assert.deepEqual(posts.map(post => post.cmd), ['takeover', 'previewschedules'], 'Take Over Without It takes it over, then Schedules opens again');
    window.Swal2.close();
    // One taken over before: no warning, Take Over Again under Replication, and what it did is shown before Schedules opens again.
    schedulePreview = Object.assign(warned(false), {warning: null, take_over_again: true});
    await schedules();
    assert.deepEqual([takeOverButton().textContent, takeOverButton().closest('[role=group]').getAttribute('aria-label'), window.document.getElementById(takeOverButton().getAttribute('aria-describedby')).textContent.startsWith('Use it after you set or change Replication. ')],
      ['Take Over Again', 'Replication', true], 'one taken over before offers it again under Replication, saying what for');
    const keepsIn = window.document.getElementById('zfsm-copies-keep').closest('label').firstChild.textContent.replace(/:$/, '');
    assert.ok(window.document.getElementById('zfsm-schedules-again-hint').textContent.includes('has '+keepsIn+' count the old'), 'by the label of the field that counts them: '+keepsIn);
    takeOverPreview = {can_proceed: true, again: true, below: '', datasets: ['tank/data'], read_only: '', copies: [], keep: 'Their 15 Sanoid and Syncoid snapshots join the Keep.', unset: '', moves: '', allow: [], plan: plan};
    takeOverButton().click();
    await settle();
    assert.deepEqual([text().startsWith('tank/data was taken over before.Their 15 Sanoid and Syncoid snapshots join the Keep. Stop whatever takes them first'), text().includes('move to where'), shown(window.Swal2.getConfirmButton())],
      [true, false, 'Take Over'], 'with no copy to move its review says that their snapshots join the Keep, and can be confirmed');
    window.Swal2.close();
    await settle();
    await schedules();
    takeOverPreview = {can_proceed: true, again: true, below: '', datasets: ['tank/data'], read_only: '', copies: [], keep: '', unset: '', moves: 'backup/tank_data to backup/tank/data', allow: [], plan: plan};
    takeOverButton().click();
    await settle();
    assert.deepEqual([text().startsWith('tank/data was taken over before.Copies Syncoid made here or on a host move to'), text().includes('no longer skip'), text().includes('Stop whatever takes them'), unset(), shown(window.Swal2.getConfirmButton()), shown(window.Swal2.getDenyButton()), shown(window.Swal2.getCancelButton())],
      [true, false, false, null, 'Take Over', null, 'Cancel'], 'its review says only what is new: the copy that moves');
    takeOverAnswer = {said: "tank/data taken over from Sanoid and Syncoid; moved 'backup/tank_data' to 'backup/tank/data'", error: ''};
    posts.length = 0;
    await confirm();
    assert.deepEqual([posts.map(post => post.cmd), window.Swal2.getIcon().classList.contains('swal2-success'), text(), window.Swal2.getHtmlContainer().querySelector('p').style.color],
      [['takeover'], true, "tank/data taken over from Sanoid and Syncoid; moved 'backup/tank_data' to 'backup/tank/data'.", ''], 'and what it moved is said, not in red');
    window.Swal2.close();
    await settle();
    assert.equal(visible('zfsm-schedules-default'), true, 'then Schedules opens again');
    window.Swal2.close();
    // Folder Copies: none says so; its own with Edit, red past it while its runs copy nothing; one from above with Leave Out, one left out with Put Back,
    // one left out in Settings with no button.
    const group = () => window.document.querySelector('[role=group][aria-label="Folder Copies"]');
    const lines = () => Array.from(group().querySelectorAll('p'), p => [p.textContent, p.querySelector('span span')?.style.color ?? '']);
    schedulePreview = Object.assign(warned(false), {warning: null});
    await schedules();
    assert.deepEqual(lines().slice(1), [['No folder copies.', ''], ['Add Folder Copy', '']], 'none: it says so, with Add');
    window.Swal2.close();
    const own = {every: 'cron', time: '0 3 * * *', days: [0, 1, 2, 3, 4, 5, 6], keep: '3', id: 'a1b2c3d4', folder: '/mnt/usb/<b>', server: '', copy: 'versions',
      text: 'Its own: dated versions in /mnt/usb/<b>/tank_data on 0 3 * * *; it keeps the newest 3 of its versions',
      skipped: 'the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/usb/<b>'};
    schedulePreview = Object.assign(warned(false), {warning: null, folders: {servers: [], own: [own], above: [
      {folder: '/mnt/disk1/backup', server: '', left_out: '', settings: false, text: 'Copied into /mnt/disk1/backup/tank/data every day at 03:00, by the folder copy of tank', skipped: ''},
      {folder: '/mnt/disk2/backup', left_out: 'e5f6a7b8', settings: false, text: 'Left out of the folder copy of tank into /mnt/disk2/backup', skipped: ''},
      {folder: '/mnt/disk3/every', left_out: '', settings: true, text: 'Copy Every Dataset to a Folder, which leaves this dataset out (Leave Out: data): not copied into /mnt/disk3/every', skipped: ''}]}});
    await schedules();
    assert.deepEqual(lines(), [['Folder Copies:Each copies this dataset and those below into a folder, as a mirror or dated versions. Guide', ''],
      ['Its own: dated versions in /mnt/usb/<b>/tank_data on 0 3 * * *; it keeps the newest 3 of its versions. No run copies while the folder is not there: is the disk or pool it is on mounted? Folder: /mnt/usb/<b> Edit', 'rgb(226, 40, 40)'],
      ['Copied into /mnt/disk1/backup/tank/data every day at 03:00, by the folder copy of tank Leave Out', ''], ['Left out of the folder copy of tank into /mnt/disk2/backup Put Back', ''],
      ['Copy Every Dataset to a Folder, which leaves this dataset out (Leave Out: data): not copied into /mnt/disk3/every', ''], ['Add Folder Copy', '']],
      'each as text, the reason its runs copy nothing in red');
    const named = Array.from(group().querySelectorAll('button[aria-describedby]'), button => button.textContent + ': ' + window.document.getElementById(button.getAttribute('aria-describedby')).textContent.slice(0, 20));
    assert.deepEqual([named, group().querySelectorAll('button').length], [['Edit: Its own: dated versi', 'Leave Out: Copied into /mnt/dis', 'Put Back: Left out of the fold'], 4],
      'each button is named by its line; the one left out in Settings has none');
    // Add: typed in Schedules first, shown or not, stays through it.
    await pick('hourly');
    field('keep').value = '5';
    window.document.querySelectorAll('.zfsm-copies-day').forEach(box => { box.checked = box.value === '2'; });
    posts.length = 0;
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    const dest = () => window.document.getElementById('zfsm-folder-dest');
    const folderEvery = () => window.document.getElementById('zfsm-folder-every');
    const pickFolder = async value => { folderEvery().value = value; folderEvery().dispatchEvent(new window.Event('change')); await settle(); };
    const deny = () => window.Swal2.getDenyButton();
    const refusal = () => window.Swal2.getValidationMessage().style.display !== 'none' ? window.Swal2.getValidationMessage().textContent : null;
    const folderServer = () => window.document.getElementById('zfsm-folder-server');
    const folderHint = () => Array.from(window.document.getElementById(dest().getAttribute('aria-describedby')).children).filter(hint => hint.style.display !== 'none').map(hint => hint.textContent).join('|');
    assert.deepEqual([window.Swal2.getTitle().textContent, dest().value, dest().placeholder, dest().labels[0].textContent, folderHint(), folderServer(),
      Array.from(folderEvery().options, option => option.textContent), folderEvery().value, visible('zfsm-folder-days-row'), window.document.getElementById('zfsm-folder-time').value,
      window.document.querySelectorAll('.zfsm-folder-day:checked').length, visible('zfsm-folder-keep-row'), deny().style.display !== 'none', posts],
      ['Folder Copytank/data', '', '/mnt/disk1/backup', 'Folder:', 'A folder already there under /mnt, on a disk or pool: tank/data goes into <folder>/tank_data. Guide', null,
        ['Every hour', 'On days of the week', 'Monthly', 'Custom (cron)', 'When the array starts', 'When a script starts it'], 'days', true, '00:00', 7, false, false, []],
      'Add Folder Copy: an empty Folder with its hint, no Server with none to pick, every day at 00:00, no Versions to keep and no Remove; nothing sent yet');
    const kind = () => window.document.getElementById('zfsm-folder-copy');
    const keep = () => window.document.getElementById('zfsm-folder-keep');
    const pickCopy = async value => { kind().value = value; kind().dispatchEvent(new window.Event('change')); await settle(); };
    assert.deepEqual([Array.from(kind().options, option => option.textContent), kind().value, kind().labels[0].firstChild.textContent, window.document.getElementById(kind().getAttribute('aria-describedby')).textContent],
      [['Mirror', 'Dated versions'], 'mirror', 'Copy:', 'Mirror: matches the dataset, but dated versions and anything mounted stay where it has none. Dated versions: each run adds a folder named by server date and time, '
        + 'sharing unchanged files with the last. Guide'], 'Copy: a Mirror at first, with its hint');
    await pickCopy('versions');
    assert.deepEqual([visible('zfsm-folder-keep-row'), keep().value, keep().placeholder, keep().labels[0].textContent, window.document.getElementById(keep().getAttribute('aria-describedby')).textContent],
      [true, '', 'all', 'Versions to keep:', 'As Snapshots to keep, counted by the date in each version\'s name. Empty keeps all. The newest always stays. Guide'], 'Dated versions shows Versions to keep');
    keep().value = ' 7d ';
    await pickCopy('mirror');
    await pickFolder('cron');
    assert.deepEqual([visible('zfsm-folder-cron-row'), visible('zfsm-folder-days-row'), visible('zfsm-folder-keep-row')], [true, false, false],
      'Custom (cron) shows its Cron line, no Days; a Mirror, no Versions to keep');
    dest().value = '/mnt/disk1/Cold Storage ';
    window.document.getElementById('zfsm-folder-cron').value = '0 4 * * *';
    folderAnswer = JSON.stringify({said: 'Saved: a mirror of each of 1 dataset(s) (tank/data and below) in /mnt/disk1/Cold Storage /tank_data on <b>', schedules_html: '<span>x</span>'});
    await confirm();
    assert.deepEqual([posts.at(-1), result()], [{cmd: 'schedulefolder', zdataset: 'tank/data', id: '', server: '', folder: '/mnt/disk1/Cold Storage ', copy: 'mirror', every: 'cron', time: '0 4 * * *',
      days: '1,2,3,4,5,6,0', keep: ''},
      ['Folder Copy Result', false, 'Saved: a mirror of each of 1 dataset(s) (tank/data and below) in /mnt/disk1/Cold Storage /tank_data on <b>']],
      'Save sends a new one, Folder as typed, a Mirror with no Versions to keep, and shows what was saved, as text');
    posts.length = 0;
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([posts, every().value, field('keep').value, Array.from(window.document.querySelectorAll('.zfsm-copies-day:checked'), box => box.value), visible('zfsm-schedules-keep-row')],
      [[{cmd: 'previewschedules', zdataset: 'tank/data'}], 'hourly', '5', ['2'], true], 'then Schedules opens again from a fresh read, with what was typed there, shown or not');
    // Edit: its own Folder and Repeat, Save sends its id; a refusal says why in it, with what was typed, and its Cancel goes to Schedules.
    group().querySelector('.zfsm-folder-edit').click();
    await settle();
    assert.deepEqual([dest().value, kind().value, folderEvery().value, window.document.getElementById('zfsm-folder-cron').value, visible('zfsm-folder-cron-row'), keep().value,
      visible('zfsm-folder-keep-row'), deny().textContent, deny().style.display !== 'none'],
      ['/mnt/usb/<b>', 'versions', 'cron', '0 3 * * *', true, '3', true, 'Remove', true], 'Edit opens with its Folder, Copy, Repeat and Versions to keep, and Remove');
    dest().value = 'backup';
    folderAnswer = JSON.stringify({error: 'Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup'});
    await confirm();
    assert.deepEqual([posts.at(-1).id, posts.at(-1).folder, posts.at(-1).copy, posts.at(-1).keep, refusal()], ['a1b2c3d4', 'backup', 'versions', '3',
      'Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup'], 'Save sends its id and Versions to keep; a refusal says why');
    assert.deepEqual([window.Swal2.getTitle().textContent, dest().value, folderEvery().value, visible('zfsm-folder-cron-row'), deny().style.display !== 'none', window.Swal2.isLoading()], ['Folder Copytank/data', 'backup', 'cron', true, true, false],
      'in Edit, still open as typed');
    window.Swal2.clickCancel();
    await settle();
    assert.deepEqual([posts.at(-1).cmd, field('keep').value], ['previewschedules', '5'], 'its Cancel, then Schedules again, as typed');
    // Remove, Leave Out and Put Back act at once, then Schedules opens again; a refusal or a failed request says why first.
    const acted = async (button, act) => { posts.length = 0; group().querySelector(button).click(); await settle(); if (act) { await act(); await settle(); } return posts; };
    folderAnswer = JSON.stringify({schedules_html: '<span>x</span>'});
    assert.deepEqual(await acted('.zfsm-folder-edit', () => window.Swal2.clickDeny()), [{cmd: 'scheduleremove', id: 'a1b2c3d4'}, {cmd: 'previewschedules', zdataset: 'tank/data'}], 'Remove');
    assert.deepEqual(await acted('.zfsm-folder-out'), [{cmd: 'schedulefolderout', zdataset: 'tank/data', folder: '/mnt/disk1/backup', server: ''}, {cmd: 'previewschedules', zdataset: 'tank/data'}], 'Leave Out, from that folder');
    assert.deepEqual([await acted('.zfsm-folder-back'), field('keep').value], [[{cmd: 'scheduleremove', id: 'e5f6a7b8'}, {cmd: 'previewschedules', zdataset: 'tank/data'}], '5'], 'Put Back, its None removed; each keeping what was typed');
    // A note on what the copies from above can't copy now is shown first, then Schedules.
    for (const [button, id, act] of [['.zfsm-folder-edit', 'a1b2c3d4', () => window.Swal2.clickDeny()], ['.zfsm-folder-back', 'e5f6a7b8']]) {
      folderAnswer = JSON.stringify({said: 'Copy Every Dataset to a Folder can\'t copy tank/<b>', schedules_html: '<span>x</span>'});
      assert.deepEqual([await acted(button, act), result()], [[{cmd: 'scheduleremove', id: id}], ['Folder Copy Result', false, 'Copy Every Dataset to a Folder can\'t copy tank/<b>']], button+': a note');
      window.Swal2.clickConfirm();
      await settle();
      assert.deepEqual([posts.at(-1), field('keep').value], [{cmd: 'previewschedules', zdataset: 'tank/data'}, '5'], button+': then Schedules, with what was typed');
    }
    folderAnswer = JSON.stringify({error: 'No such schedule; it may have been removed already'});
    assert.deepEqual([await acted('.zfsm-folder-back'), result()], [[{cmd: 'scheduleremove', id: 'e5f6a7b8'}], ['Folder Copy Result', true, 'No such schedule; it may have been removed already']], 'a refusal says why');
    window.Swal2.clickConfirm();
    await settle();
    assert.equal(posts.at(-1).cmd, 'previewschedules', 'then Schedules again');
    folderAnswer = null;
    await acted('.zfsm-folder-out', () => { replies.at(-1).reject(); });
    assert.deepEqual(result(), ['Folder Copy Result', true, 'The request failed.'], 'a request that fails says so');
    window.Swal2.clickConfirm();
    await settle();
    posts.length = 0;
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    window.Swal2.clickCancel();
    await settle();
    assert.deepEqual([posts, field('keep').value], [[{cmd: 'previewschedules', zdataset: 'tank/data'}], '5'], 'Cancel goes back to Schedules, as typed');
    window.Swal2.close();
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {servers: ['nas']})});
    await schedules();
    field('keep').value = '6';
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    schedulePreview = Object.assign({}, schedulePreview, {copies: Object.assign({}, schedulePreview.copies, {servers: []})});
    const before = thrown.length;
    window.Swal2.clickCancel();
    await settle();
    assert.deepEqual([copy('server'), field('keep').value, thrown.slice(before)], [null, '6', []], 'a field the fresh read no longer has, Server with none left to pick, is passed over; the rest are kept');
    window.Swal2.close();
    // Hosts to pick: a Server row above Folder, whose hint is the picked one's; a copy there opens with it, one no longer listed too, and Leave Out names it.
    const there = 'A folder already on that host, by its full path. Give each server that copies there its own. Guide';
    const withHosts = more => { schedulePreview = Object.assign({}, schedulePreview, {folders: {servers: ['box'], own: [Object.assign({}, own, {server: 'gone', folder: '/srv/b'})],
      above: [{folder: '/srv/a', server: 'box', left_out: '', settings: false, text: 'Copied', skipped: ''}], ...more}}); };
    withHosts({});
    await schedules();
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    assert.deepEqual([Array.from(folderServer().options, option => option.value), folderServer().value, folderServer().labels[0].firstChild.textContent, folderHint().startsWith('A folder already there under /mnt')],
      [['', 'box'], '', 'Server:', true], 'Server offers This server, picked, and the hosts');
    folderServer().value = 'box';
    folderServer().dispatchEvent(new window.Event('change'));
    assert.equal(folderHint(), there, 'a host picked: its hint');
    const picker = () => { posts.length = 0; dest().click(); return posts.map(post => [post.dir, post.filter.join(), post.match]); };
    assert.deepEqual(picker(), [], 'and no folder picker, which lists this server');
    folderServer().value = '';
    assert.deepEqual(picker(), [['/mnt/', 'HIDE_FILES_FILTER', '^\\/mnt\\/(?!(user0?|rootshare)(\\/|$))']], 'This server: a click opens Unraid\'s, of folders under /mnt but the user shares');
    folderServer().value = 'box';
    dest().value = '/srv/b';
    folderAnswer = JSON.stringify({error: 'Nothing was saved: the folder is not there'});
    await confirm();
    assert.deepEqual([posts.at(-1).server, posts.at(-1).folder, refusal(), folderServer().value, dest().value, folderHint()], ['box', '/srv/b', 'Nothing was saved: the folder is not there', 'box', '/srv/b', there],
      'Save sends it; refused, it stays as it was with why');
    // Its host slow to answer: the dialog waits, busy, and neither Escape nor a click beside it closes it.
    folderAnswer = null;
    posts.length = 0;
    await confirm();
    window.Swal2.getPopup().dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    window.Swal2.getContainer().click();
    await settle();
    // jsdom ends no animation: a popup on its way out has swal2-hide.
    assert.deepEqual([posts.map(post => post.cmd), window.Swal2.getTitle().textContent, window.Swal2.getPopup().classList.contains('swal2-hide'), window.Swal2.isLoading(), window.Swal2.getCancelButton().disabled, refusal()],
      [['schedulefolder'], 'Folder Copytank/data', false, true, true, null], 'waiting for the host');
    folderDone(JSON.stringify({said: 'Saved: on box', schedules_html: '<span>x</span>'}));
    await settle();
    assert.deepEqual(result(), ['Folder Copy Result', false, 'Saved: on box'], 'its answer');
    posts.length = 0;
    window.Swal2.fire({title: 'Another'});
    await settle();
    assert.deepEqual([window.Swal2.getTitle().textContent, posts], ['Another', []], 'another dialog in the place of the answer stays');
    window.Swal2.close();
    await schedules();
    // No answer to read: it may have been saved, so it says so and goes to Schedules, read again.
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    await confirm();
    replies.at(-1).reject();
    await settle();
    assert.deepEqual(result(), ['Folder Copy Result', true, 'The request failed.'], 'a Save with no answer');
    window.Swal2.clickConfirm();
    await settle();
    assert.equal(posts.at(-1).cmd, 'previewschedules', 'then Schedules again');
    folderAnswer = JSON.stringify({schedules_html: '<span>x</span>'});
    assert.deepEqual((await acted('.zfsm-folder-out'))[0], {cmd: 'schedulefolderout', zdataset: 'tank/data', folder: '/srv/a', server: 'box'}, 'Leave Out, from that folder there');
    group().querySelector('.zfsm-folder-edit').click();
    await settle();
    assert.deepEqual([Array.from(folderServer().options, option => option.value), folderServer().value, folderHint()], [['', 'box', 'gone'], 'gone', there], 'one on a host no longer listed keeps it');
    window.Swal2.clickCancel();
    await settle();
    withHosts({servers: [], own: [], servers_error: 'hosts.json could not <be> read'});
    window.Swal2.close();
    await schedules();
    window.document.getElementById('zfsm-folder-add').click();
    await settle();
    assert.deepEqual([folderServer(), window.document.getElementById('zfsm-folder-server-error').textContent], [null, 'hosts.json could not <be> read'], 'hosts that can\'t be read: why, in Server\'s place');
    window.Swal2.clickCancel();
    await settle();
    window.Swal2.close();
    // Default and None start as what Default follows: a cron line in its own box, not as a time; saved as they are, they stay Default and None.
    schedulePreview = {...schedulePreview, every: 'default', time: '30 4 * * 1', keep: '7d 4w', copies: {...schedulePreview.copies, every: 'none', server: '', time: '06:10', days: [2, 4], keep: '9', copy_keeps: '30d', sends: 'all'}};
    names = null;
    await schedules();
    assert.deepEqual([every().value, field('cron').value, field('time').value, field('keep').value], ['default', '30 4 * * 1', '00:00', '7d 4w'], 'the cron line followed, and its Keep');
    assert.deepEqual([copy('every').value, copy('time').value, Array.from(window.document.querySelectorAll('.zfsm-copies-day:checked'), box => box.value), copy('keep').value, copy('copy-keeps').value, copy('sends').value],
      ['none', '06:10', ['2', '4'], '9', '30d', 'all'], 'the copies\' too');
    // Its datasets' names late, then not read: the field takes a name typed in meanwhile, and stays without a list.
    copy('under').value = 'backup/typed';
    assert.deepEqual([namesAsked.length, namesAsked[0].url, offered('zfsm-copies-under')], [1, adminUrl, null], 'no list before the names are in');
    namesAsked[0].answer({names: ['backup', 'tank']});
    assert.deepEqual([offered('zfsm-copies-under'), copy('under').value], [['backup'], 'backup/typed'], 'then one, and what was typed stays');
    scheduleAnswer = JSON.stringify({said: 'Saved'});
    await confirm();
    assert.deepEqual([posts.at(-1).every, posts.at(-1).copy_every], ['default', 'none'], 'saved as it opened');
    window.Swal2.close();
    await schedules();
    namesAsked[1].answer({names: null});
    namesAsked[1].fail();
    assert.deepEqual([offered('zfsm-copies-under'), window.Swal2.getTitle().textContent], [null, 'Schedulestank/data'], 'none read: no list, and nothing said');
    window.Swal2.close();
    names = [];
    const asked = ['previewschedules', 'scheduledataset', 'previewtakeover', 'takeover', 'schedulefolder', 'schedulefolderout', 'scheduleremove'];
    assert.deepEqual(asked.map(cmd => [cmd, [...new Set(urls.filter(post => post[1] === cmd).map(post => post[0]))]]), asked.map(cmd => [cmd, [adminUrl]]),
      'Schedules, Take Over and Folder Copy each sent, to $urlzmadmin of include/ZFSMBase.php');
  }
  // With a trusted server: picking it fills in the dataset's name for its area, plans it there and starts it there; a name typed in stays.
  names = ['tank', 'tank/new', 'tank/new/kid', 'backup', 'usb/My copies'];
  const remoteOptions = {snapshots: ['b'], last_destination: {server: '', dest: 'backup/data'}, servers: ['nas', 'box'], hosts: ['box']};
  replicateAnswer = data => data.server !== 'nas' ? {...remoteOptions, can_proceed: true, mode: 'incremental', since: 'b', size: 1, raw: false}
    : {...remoteOptions, server: 'nas', area: 'backup/replicas/tower', ...(data.destination === 'new' ? {can_proceed: true, mode: 'full', size: 1, raw: false} : {can_proceed: false, error: ''})};
  window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
  menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
  await settle();
  const server = () => window.document.getElementById('zfsm-replicate-server');
  const pick = async name => { server().value = name; server().dispatchEvent(new window.Event('change')); await settle(); };
  const type = text => { dest().value = text; dest().dispatchEvent(new window.Event('input')); };
  assert.deepEqual([server().value, server().labels[0].textContent.startsWith('Server:'), dest().value, dest().placeholder], ['', true, 'backup/data', 'pool/dataset'], 'This server is picked, with its last copy');
  dest().focus();
  assert.deepEqual(offered('zfsm-replicate-dest'), ['backup/new', 'usb/My copies/new'], 'Copy goes to offers the dataset\'s name in each of this server\'s, but not itself or one in it');
  assert.deepEqual(window.zfsmReplicateOffered(['tank', 'tank/data', 'usb'], 'tank/data/data'), ['usb/data'], 'nor one above it');
  await pick('nas');
  server().focus();
  dest().focus();
  assert.equal(offered('zfsm-replicate-dest'), null, 'none for a server');
  assert.deepEqual([dest().value, dest().placeholder, posts.at(-1)], ['new', 'name', {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: 'b', destination: 'new', server: 'nas'}], 'nas: the dataset\'s name, planned there');
  assert.deepEqual([/On nas, copies go inside backup\/replicas\/tower\./.test(planText()), held()], [true, false], 'its area shows, and the plan enables Replicate');
  await pick('box');
  assert.deepEqual([dest().value, dest().placeholder, posts.at(-1)], ['', 'pool/dataset', {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: 'b', destination: '', server: 'box'}], 'the ZFS host box: a full name to type, as it holds no copy yet');
  type('mine');
  await pick('');
  assert.deepEqual([dest().value, dest().placeholder, posts.at(-1)], ['mine', 'pool/dataset', {cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: 'b', destination: 'mine', server: ''}], 'a name typed in stays when the server changes');
  const asked = posts.length;
  await new Promise(resolve => window.setTimeout(resolve, 450));
  await settle();
  assert.equal(posts.length, asked, 'and is planned once, not again when the typing pause ends');
  type('new');
  await pick('nas');
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: 'b', destination: 'new', server: 'nas', every: '', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: ''}, 'Replicate starts it there');
  window.Swal2.close();
  // A repeat: Copy Keeps shows for the ZFS host box, whose copy this server keeps, and is sent; nas hides it, as its Keep Replicas decides.
  window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
  menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
  await settle();
  const every = window.document.getElementById('zfsm-replicate-every');
  every.value = 'hourly';
  every.dispatchEvent(new window.Event('change'));
  await settle();
  const copyKeeps = () => window.document.getElementById('zfsm-replicate-copy-keeps-row').style.display !== 'none';
  await pick('nas');
  assert.equal(copyKeeps(), false, 'a repeat to nas has no Copy Keeps');
  type('backup/new');
  await pick('box');
  assert.equal(copyKeeps(), true, 'one to box has');
  window.document.getElementById('zfsm-replicate-copy-keeps').value = ' 30d ';
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: '', destination: 'backup/new', server: 'box', every: 'hourly', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: '30d'},
    'and Replicate sends it');
  window.Swal2.close();
  // Send, for an encrypted dataset only: its pick is planned and posted, and a change plans again.
  const remoteAnswer = replicateAnswer;
  replicateAnswer = data => ({...options, encrypted: true, ...(data.destination === '' ? {can_proceed: false, error: ''} : {can_proceed: true, mode: 'full', size: 1, raw: data.decrypt !== '1', how: 'choice'})});
  window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
  menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
  await settle();
  const sendPick = () => window.document.getElementById('zfsm-replicate-send');
  const planned = decrypt => ({cmd: 'previewreplicate', zdataset: 'tank/new', snapshot: 'b', destination: 'backup/data', server: '', decrypt});
  assert.deepEqual([sendPick().value, sendPick().labels[0].textContent.startsWith('Send:'), posts.at(-1), /Sent raw/.test(planText())], ['', true, planned(''), true], 'Raw is picked, planned and said');
  sendPick().value = '1';
  sendPick().dispatchEvent(new window.Event('change'));
  await settle();
  assert.deepEqual([posts.at(-1), /Sent raw/.test(planText()), held()], [planned('1'), false, false], 'Decrypted plans again');
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'replicatedataset', zdataset: 'tank/new', snapshot: 'b', destination: 'backup/data', server: '', decrypt: '1', every: '', time: '00:00', days: '1,2,3,4,5,6,0', keep: '', copy_keeps: ''}, 'Replicate starts it decrypted');
  window.Swal2.close();
  replicateAnswer = remoteAnswer;
  // Copy Keeps: for a repeat to This server only, following the server picked; one to a server sends none.
  window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', 'volume');
  menu.find(option => option.text === 'Replicate').action({preventDefault() {}});
  await settle();
  {
    const every = window.document.getElementById('zfsm-replicate-every');
    every.value = 'hourly';
    every.dispatchEvent(new window.Event('change'));
    await settle();
    const copyRow = () => window.document.getElementById('zfsm-replicate-copy-keeps-row').style.display !== 'none';
    const here = copyRow();
    window.document.getElementById('zfsm-replicate-copy-keeps').value = '5';
    await pick('nas');
    const there = copyRow();
    await pick('');
    const back = copyRow();
    const replaceRow = () => window.document.getElementById('zfsm-replicate-replace-row').style.display !== 'none';
    const replace = window.document.getElementById('zfsm-replicate-replace');
    const replaceHere = replaceRow();
    replace.checked = true;
    replace.dispatchEvent(new window.Event('change'));
    await settle();
    const replanned = posts.at(-1);
    await pick('box');
    const replaceHost = replaceRow();
    const hostPlanned = posts.at(-1);
    await pick('nas');
    const replaceThere = replaceRow();
    const remakeRow = window.document.getElementById('zfsm-replicate-remake-row').style.display !== 'none';
    window.document.getElementById('zfsm-replicate-remake').checked = true;
    window.Swal2.clickConfirm();
    await settle();
    assert.deepEqual([here, there, back, posts.at(-1).cmd, posts.at(-1).server, posts.at(-1).every, posts.at(-1).copy_keeps], [true, false, true, 'replicatedataset', 'nas', 'hourly', ''],
      'Copy Keeps shows for a repeat to This server, not to nas, and is sent only while it shows');
    assert.deepEqual([remakeRow, posts.at(-1).remake], [true, '1'], 'If the copy is gone shows for a repeat to nas too, and is sent');
    assert.deepEqual([replaceHere, replanned.cmd, replanned.server, replanned.replace, replaceHost, hostPlanned.cmd, hostPlanned.server, hostPlanned.replace, replaceThere, 'replace' in posts.at(-1)],
      [true, 'previewreplicate', '', '1', true, 'previewreplicate', 'box', '1', false, false],
      'Replace shows for This server and the ZFS host box, and ticking it plans with it; for nas it is hidden, and not sent though still ticked');
    window.Swal2.close();
  }

  // Edit Dataset offers Can Mount for a filesystem; a volume has none, and Unraid mounts a pool's own.
  const editItems = (type, dataset = 'tank/new') => {
    window.addDatasetContext('tank', dataset, 0, 'menu', 1, 'none', '', type);
    return menu.find(option => option.text === 'Edit Dataset').subMenu;
  };
  assert.equal(editItems('volume').find(option => option.text === 'Can Mount'), undefined);
  assert.deepEqual(['Can Mount', 'Mountpoint'].map(text => editItems('filesystem', 'tank').some(option => option.text === text)), [false, true], "a pool's own dataset");
  properties = {canmount: 'off'};
  editItems('filesystem').find(option => option.text === 'Can Mount').action({preventDefault() {}});
  await settle();
  assert.equal(window.document.querySelector('.swal2-html-container select[name="canmount"]').value, 'off', 'the menu opens its dialog');
  window.Swal2.close();

  // Rewrite Files: offered on a filesystem where zfs rewrite exists, reviewed, then started.
  const rewriteItem = (type, available) => {
    window.zfsm_config.rewrite = available;
    window.addDatasetContext('tank', 'tank/new', 0, 'menu', 0, 'none', '', type);
    return menu.find(option => option.text === 'Rewrite Files');
  };
  assert.equal(rewriteItem('volume', true), undefined, 'a volume has no files to rewrite');
  assert.equal(rewriteItem('filesystem', false), undefined, 'no zfs rewrite before OpenZFS 2.4');
  const shown = id => { const node = window.document.getElementById(id); return node ? node.style.display !== 'none' : null; };
  const box = () => window.document.getElementById('zfsm-rewrite-physical');
  // The pool's feature is enabled: the box starts off, with the full-send warning; ticking it warns that it is for good.
  rewritePreview = {can_proceed: true, physical_feature: 'enabled', snapshot_space: 1073741824};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'previewrewrite', zdataset: 'tank/new'}, 'the dialog asks for its review first');
  const review = window.document.querySelector('.swal2-html-container').textContent;
  assert.match(review, /record size is not applied\. Any datasets below it are left out\.Snapshots and clones/, 'the review says a record size change is not applied, and that datasets below are left out');
  assert.match(review, /snapshots hold 1 GiB now/, 'the review shows the snapshot space');
  assert.deepEqual([box().checked, shown('zfsm-rewrite-resend'), shown('zfsm-rewrite-activate')], [false, true, false], 'with the feature only enabled, -P starts off and the full-send warning shows');
  box().checked = true;
  box().dispatchEvent(new window.Event('change'));
  assert.deepEqual([shown('zfsm-rewrite-resend'), shown('zfsm-rewrite-activate')], [false, true], 'ticked, it warns that the feature turns on for good');
  assert.match(window.document.getElementById('zfsm-rewrite-activate').textContent, /Unraid before 7\.3 \(OpenZFS before 2\.4\) could then import this pool read-only only/);
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'rewritedataset', zdataset: 'tank/new', physical: 1}, 'confirming starts the rewrite with -P as ticked');
  // Already active: nothing more to lose, so the box starts on.
  rewritePreview = {can_proceed: true, physical_feature: 'active', snapshot_space: 0};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  assert.deepEqual([box().checked, shown('zfsm-rewrite-resend'), shown('zfsm-rewrite-activate')], [true, false, null], 'with the feature already active, -P starts on');
  box().checked = false;
  box().dispatchEvent(new window.Event('change'));
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'rewritedataset', zdataset: 'tank/new', physical: 0}, 'unticked, no -P');
  // The last rewrite, with every file it could not do, however many, and the count of those past what was kept.
  const missed = Array.from({length: 120}, (_, number) => ['/mnt/tank/new/<b>'+number+'</b>', 'Text file busy']);
  rewritePreview = {can_proceed: true, physical_feature: '', snapshot_space: 0,
    last: {at: 1, at_text: '29 Dec 2026 10:20', ended: 'finished', files: 1229, failed: 125, list: missed, why: '', free: [1319413953331, 1539316278886]}};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  const lastRun = () => window.document.querySelector('.swal2-html-container p').textContent;
  const lastItems = () => [...window.document.querySelectorAll('.swal2-html-container li')].map(item => item.textContent);
  assert.equal(lastRun(), 'Last rewrite, 29 Dec 2026 10:20: 1229 files rewritten, 125 files or folders not. Free space: 1.2 TiB before, 1.4 TiB after.', 'the dialog says how the last rewrite went');
  assert.deepEqual([lastItems().length, lastItems()[0], lastItems()[119], lastItems()[120]], [121, '/mnt/tank/new/<b>0</b>: Text file busy', '/mnt/tank/new/<b>119</b>: Text file busy', '…and 5 more'], 'and lists each file, as text');
  window.Swal2.close();
  for (const [ended, why, said] of [['stopped', '', 'stopped after 1 file rewritten.'], ['failed', 'cannot open <b>x</b>', 'failed after 1 file rewritten: cannot open <b>x</b>.']]) {
    rewritePreview.last = {at: 1, at_text: '29 Dec 2026 10:20', ended, files: 1, failed: 0, list: [], why, free: null};
    rewriteItem('filesystem', true).action({preventDefault() {}});
    await settle();
    assert.deepEqual([lastRun(), lastItems()], ['Last rewrite, 29 Dec 2026 10:20: '+said, []], 'one that '+ended);
    window.Swal2.close();
  }
  // No feature: no box, and the full-send warning; a snapshot space that could not be read says so.
  rewritePreview = {can_proceed: true, physical_feature: '', snapshot_space: null};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  assert.deepEqual([box(), shown('zfsm-rewrite-resend')], [null, true], 'without the feature there is no -P to choose');
  assert.match(window.document.querySelector('.swal2-html-container').textContent, /hold an amount that could not be read now/, 'an unread snapshot space is not shown as 0 B');
  window.Swal2.close();
  rewritePreview = {can_proceed: false, error: 'The dataset is <b>Read Only</b>', last: {at: 1, at_text: '29 Dec 2026 10:20', ended: 'finished', files: 5, failed: 1, list: [['/mnt/tank/new/a', 'Text file busy']], why: '', free: null}};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  assert.deepEqual([[...window.document.querySelectorAll('.swal2-html-container p')].map(line => line.textContent), lastItems()],
    [['The dataset is <b>Read Only</b>', 'Last rewrite, 29 Dec 2026 10:20: 5 files rewritten, 1 file or folder not.'], ['/mnt/tank/new/a: Text file busy']], 'a refusal shows the last rewrite too, where its notification sends the user');
  window.Swal2.close();
  rewritePreview = {can_proceed: false, error: 'A rewrite of this dataset is already running'};
  rewriteItem('filesystem', true).action({preventDefault() {}});
  await settle();
  assert.match(window.document.querySelector('.swal2-html-container').textContent, /already running/, 'a refused review says why');
  posts.length = 0;
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts, [], 'a refused review starts nothing');
  window.Swal2.close();

  // Icons that act as buttons take Enter and Space; the fold icon says whether its dataset is folded.
  window.document.body.insertAdjacentHTML('afterbegin', page.match(/<div id="zfs-master-title"[\s\S]*?\n<\/div>/)[0]);
  // jsdom here runs no onclick attributes (runScripts outside-only); a browser runs the clicked one.
  window.document.addEventListener('click', event => { const run = event.target.getAttribute('onclick'); if (run) window.eval(run); });
  const keyEvent = (element, type, name) => element.dispatchEvent(new window.KeyboardEvent(type, {key: name, bubbles: true, cancelable: true}));
  // A key press is a keydown then a keyup; says whether the keydown went through.
  const key = (element, name) => { const passed = keyEvent(element, 'keydown', name); keyEvent(element, 'keyup', name); return passed; };
  const fold = () => window.document.querySelector('i[name="tank"]');
  assert.equal(key(fold(), 'a'), true, 'other keys pass through');
  assert.equal(fold().getAttribute('aria-expanded'), 'true', 'and fold nothing');
  assert.equal(key(fold(), 'Enter'), false, 'Enter is taken by the icon');
  assert.deepEqual([fold().getAttribute('aria-expanded'), fold().classList.contains('fa-plus-square'), fold().classList.contains('fa-minus-square'), fold().classList.contains('zfsm-row-badge')], ['false', true, false, true], 'Enter folds the dataset, and the box keeps its badge class');
  redraw();
  assert.equal(fold().getAttribute('aria-expanded'), 'false', 'a redraw keeps it folded, and says so');
  assert.deepEqual([keyEvent(fold(), 'keydown', ' '), fold().getAttribute('aria-expanded')], [false, 'false'], 'Space down is taken, so the page does not scroll, and presses nothing yet');
  keyEvent(fold(), 'keyup', ' ');
  assert.deepEqual([fold().getAttribute('aria-expanded'), fold().classList.contains('fa-minus-square')], ['true', true], 'Space unfolds it as the key comes up');
  // A redraw replaces the rows, so keyboard focus goes back to the same control; focus elsewhere stays put.
  fold().focus();
  redraw();
  assert.equal(window.document.activeElement, fold(), 'focus on a fold icon survives a redraw');
  const actions = () => window.document.getElementById(window.datasetRowId('tank/new')).querySelector('button');
  actions().focus();
  redraw();
  assert.equal(window.document.activeElement, actions(), 'and on an Actions button');
  const createButton = () => window.document.querySelector('#zfs_master button[onclick^="createDataset"]');
  createButton().focus();
  redraw();
  assert.equal(window.document.activeElement, createButton(), 'and on a pool row\'s button');
  // A pool row's id is never another pool's cell id, whatever the names: here a cell comes first that would end like the row.
  pools = ['pool-row-tank', 'tank-attribute-pool'];
  redraw();
  const lastCreate = () => window.document.querySelector('#zfs_master button[onclick="createDataset(decodeURIComponent(\'tank-attribute-pool\'));"]');
  lastCreate().focus();
  redraw();
  assert.equal(window.document.activeElement, lastCreate(), 'a pool row keeps focus when its name would end another pool\'s cell id');
  pools = [];
  redraw();
  // The same control, not the same place: an icon new before it doesn't take the focus, and a control that's gone takes it nowhere.
  fold().focus();
  znapzend = true;
  redraw();
  assert.equal(window.document.activeElement, fold(), 'a znapzend icon added before the fold icon leaves focus on the fold icon');
  window.document.getElementById(window.datasetRowId('tank')).querySelector('a[aria-label="znapzend plan of tank"]').focus();
  znapzend = false;
  redraw();
  assert.equal(window.document.activeElement.closest('#zfs_master'), null, 'focus on an icon that is gone after a redraw goes nowhere in the table');
  details().focus();
  redraw();
  assert.deepEqual([window.document.activeElement === details(), Boolean(tip())], [true, true], 'and on a details icon, whose details come back with it');
  window.document.dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
  redraw();
  assert.deepEqual([window.document.activeElement === details(), tip()], [true, null], 'details dismissed with Escape stay dismissed across a redraw');
  details().blur();
  const refresh = () => window.document.getElementById('zfsm-refresh').parentNode;
  assert.deepEqual([refresh().getAttribute('role'), refresh().tabIndex], ['button', 0], 'Refresh takes keyboard focus as a button');
  refresh().focus();
  redraw();
  assert.equal(window.document.activeElement, refresh(), 'focus outside the table stays where it is');
  let reads = requests.length;
  key(refresh(), 'Enter');
  assert.equal(requests.length, reads + 1, 'Enter on Refresh reads the inventory again');
  answer();
  // Unraid's non-tabbed view moves the bar into its title line, and the buttons must still take the keys there.
  const bar = window.document.getElementById('zfs-master-title');
  bar.insertAdjacentHTML('beforebegin', '<div class="title"><span class="left">Main</span></div>');
  assert.equal(window.zfsmMoveStatusIntoTitle(bar), true, 'the bar moved into the title line');
  reads = requests.length;
  key(refresh(), ' ');
  assert.equal(requests.length, reads + 1, 'Space on Refresh reads the inventory again from the title line');
  answer();
  const outside = window.document.createElement('span');
  outside.setAttribute('role', 'button');
  let outsidePressed = 0;
  outside.onclick = () => { outsidePressed++; };
  window.document.body.append(outside);
  assert.deepEqual([key(outside, 'Enter'), outsidePressed], [true, 0], 'a button outside the plugin is not ours to press');

  // A folder's own menu has Rewrite Files too, with Destructive Mode off, for that folder alone.
  window.eval(handlers('function addDirectoryContext(', 'function addDatasetContext('));
  window.context = {attach: (selector, options) => { menu = options; }};
  const films = '/mnt/tank/new/Films & "more"';
  const folderItem = available => {
    window.zfsm_config.rewrite = available;
    window.addDirectoryContext(films, 'tank', 'menu', 0);
    return menu.find(option => option.text === 'Rewrite Files');
  };
  assert.equal(folderItem(false), undefined, 'nor on a folder before OpenZFS 2.4');
  rewritePreview = {can_proceed: true, dataset: 'tank/new', folder: true, physical_feature: '', snapshot_space: 0};
  folderItem(true).action({preventDefault() {}});
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'previewrewrite', directory: films}, 'its review is of the folder');
  assert.equal(window.document.querySelector('.swal2-title').textContent, 'Rewrite Files'+films, 'which the dialog names, as text');
  const folderReview = window.document.querySelector('.swal2-html-container').textContent;
  for (const said of ['every file in this folder again', 'Datasets inside the folder are left out.', 'carries all of this folder\'s data again.']) assert.ok(folderReview.includes(said), said);
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual(posts.at(-1), {cmd: 'rewritedataset', directory: films, physical: 0}, 'and it starts on the folder');
  window.Swal2.close();
  // Its progress is on the folder's own row, which a redraw keeps.
  window.document.body.insertAdjacentHTML('beforeend', '<table id="folder-rows"><tbody></tbody></table>');
  const folderRows = window.document.querySelector('#folder-rows tbody');
  const drawFolder = () => { folderRows.innerHTML = window.generateDatasetDirectoryRows('tank', {name: 'tank/new', directories: [films]}, '', true, 0); };
  drawFolder();
  feed.message(JSON.stringify({op: 'rewrite_progress', data: {dataset: films, files: 7}}));
  assert.equal(folderRows.querySelector('.zfsm-row-progress').textContent, 'Rewriting files… 7 done', 'the folder\'s row has its progress');
  drawFolder();
  window.zfsmRestoreCopyProgress();
  assert.equal(folderRows.querySelector('.zfsm-row-progress').textContent, 'Rewriting files… 7 done', 'after a redraw too');
  feed.message(JSON.stringify({op: 'rewrite_stop', data: {dataset: films}}));
  assert.equal(folderRows.querySelector('.zfsm-row-progress').textContent, '', 'until it ends');

  // Unraid's own menu puts a header in as HTML, and a folder is named by whatever made it: a name is shown as text.
  window.context = unraidMenu;
  const named = '/mnt/cache/<h1>a & "b" <img src=x onerror=menuRan()>';
  for (const [id, open] of [['menu-folder', () => window.addDirectoryContext(named, 'cache', 'menu-folder', 1)],
    ['menu-dataset', () => window.addDatasetContext('cache', named, 0, 'menu-dataset', 1, 'none', '', 'filesystem', 0)]]) {
    window.document.body.insertAdjacentHTML('beforeend', '<button id="' + id + '"></button>');
    open();
    const header = window.document.querySelector('#dropdown-' + id + ' > .nav-header');
    assert.deepEqual([header.textContent, header.children.length], [named, 0], id + ' shows the name as text');
  }

  assert.deepEqual(thrown, [], 'no handler threw');
  console.log('page dialog tests passed on jQuery ' + window.$.fn.jquery);
  window.close();
})().catch(error => { console.error(error); process.exit(1); });
