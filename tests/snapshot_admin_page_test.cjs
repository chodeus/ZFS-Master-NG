// Snapshots Admin list on this Unraid version's jQuery and tablesorter: selection, filter and sort, with no rows too.
// Usage: snapshot_admin_page_test.cjs <webgui-tree>. Header, filter bar and footer come from the page; rows mirror what it prints.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');
const tree = path.resolve(process.argv[2]);
const jquery = [path.join(tree, 'emhttp/plugins/dynamix/javascript/dynamix.js'), path.join(tree, 'plugins/dynamix/javascript/dynamix.js')].find(fs.existsSync);
assert.ok(jquery, 'no dynamix.js (Unraid jQuery) under ' + tree);
const frontend = path.resolve(__dirname, '../zfs.master/frontend');
const page = fs.readFileSync(path.join(frontend, 'ZFSMAdminDatasetSnaps.php'), 'utf8');
const list = fs.readFileSync(path.join(frontend, 'ZFSMSnapshotList.js'), 'utf8');

const footer = page.match(/<div class="zfsm-footer">[\s\S]*?<\/div>/);
const thead = page.match(/<thead>[\s\S]*?<\/thead>/);
const keptHead = /<\?php if \(\$snapshot_kept\): \?>(<th>Kept as<\/th>)<\?php endif; \?>/;
const tools = page.match(/<div class="zfsm-snap-tools">[\s\S]*?<\/div>/);
assert.ok(footer && thead && tools, 'header, filter bar and footer found in the page');
assert.match(thead[0], keptHead, 'the header has Kept as only when a rule counts a listed snapshot');
const bar = tools[0].replace(/<\?php[\s\S]*?\?>/g, '');

// [name, used bytes, created epoch, used as shown, dataset, note, kept as], in the order zfs listed them. With children the page lists whole
// names; with kept it has the Kept as column.
function load(snapshots, {children = false, kept = false} = {}) {
  const rows = snapshots.map(([name, used, created, usedText = '', dataset = 'tank/data', note = '', keeps = '']) => [children ? dataset+'@'+name : name, name, used, created, usedText, dataset, note, keeps]).map(([listed, name, used, created, usedText, dataset, note, keeps]) => `<tr data-snapshot="${listed}" data-automatic="${/^(autosnap_|syncoid_)/.test(name) ? 1 : 0}" data-note="${note}">`
    + `<td><input class="snapl-check" type="checkbox" value="${dataset}@${name}"></td><td data-text="${listed}">${listed}</td><td class="zfsm-snap-note" data-text="${note}"><span title="${note}">${note}</span></td>`
    + (kept ? `<td title="" data-text="${keeps}">${keeps}</td>` : '')
    + `<td class="num" data-text="${used}">${usedText}</td><td class="num" data-text="0"></td><td class="num" data-text="0"></td>`
    + `<td data-text="${created}"></td><td></td></tr>`).join('');
  const {window} = new JSDOM(`<!doctype html><body>${snapshots.length ? bar : ''}<table class="zfsm-snap-table">${thead[0].replace(keptHead, kept ? '$1' : '')}<tbody id="zpools">${rows}</tbody></table>${footer[0]}</body>`, {runScripts: 'outside-only'});
  window.eval(fs.readFileSync(jquery, 'utf8'));
  window.eval(list + '\nzfsmInitSnapshotList();');
  const $ = window.$;
  const box = name => window.document.querySelector(`.snapl-check[value="${name.includes('@') ? name : 'tank/data@'+name}"]`);
  return {
    window,
    tick: name => { box(name).checked = true; $(box(name)).trigger('change'); },
    untick: name => { box(name).checked = false; $(box(name)).trigger('change'); },
    ticked: () => Array.from($('.snapl-check:checked').map(function() { return this.value.split('@')[1]; }).get()),
    shown: () => Array.from($('#zpools tr').not('.zfsm-hidden').map(function() { return this.getAttribute('data-snapshot'); }).get()),
    filter: text => $('#zfsm-snap-filter').val(text).trigger('input'),
    automatic: which => $('#zfsm-automatic').val(which).trigger('change'),
    // A header sort lands on tablesorter's own timer.
    sortBy: column => { $('.zfsm-snap-table thead th').eq(column).trigger('sort'); return new Promise(done => setTimeout(done, 150)); },
    selectAll: () => window.document.getElementById('checkAll').click(),
    state: () => ({delete: $('#delete-snaps').text(), deleteOff: $('#delete-snaps').prop('disabled'), all: $('#checkAll').prop('checked'), allOff: $('#checkAll').prop('disabled'), status: $('#zfs_status').text(), count: $('#zfsm-snap-shown').text()}),
  };
}

(async () => {
const empty = load([]);
assert.deepEqual(empty.state(), {delete: 'Delete selected', deleteOff: true, all: false, allOff: true, status: '', count: ''}, 'no snapshots: nothing to delete or select');

const three = load([['a', 900, 1, '900 B'], ['b', 10, 2, '10 B'], ['c', 2048, 3, '2.00 KiB']]);
assert.deepEqual(three.state(), {delete: 'Delete selected', deleteOff: true, all: false, allOff: false, status: 'Tick snapshots to delete them together.', count: ''}, 'nothing ticked yet');
three.tick('a');
three.tick('c');
assert.deepEqual(three.state(), {delete: 'Delete selected (2)', deleteOff: false, all: false, allOff: false, status: '2 selected', count: ''}, 'two of three ticked');
three.selectAll();
assert.equal(three.state().delete, 'Delete selected (3)', 'Select all ticks every row');
assert.equal(three.state().all, true);
three.selectAll();
assert.deepEqual(three.ticked(), [], 'and clears them again');

// Sorting goes by the raw bytes: as text, 2.00 KiB would sort before 10 B.
assert.deepEqual(three.shown(), ['a', 'b', 'c'], 'starts oldest first, as listed');
await three.sortBy(3);
assert.deepEqual(three.shown(), ['b', 'a', 'c'], 'Used sorts by size');
await three.sortBy(3);
assert.deepEqual(three.shown(), ['c', 'a', 'b'], 'and again the other way');
const unsortable = three.window.$('.zfsm-snap-table thead th').map(function(index) { return this.classList.contains('sorter-false') ? index : null; }).get();
assert.deepEqual(Array.from(unsortable), [0, 7], 'only the tick box and Actions columns do not sort');
await three.sortBy(6);
const once = three.shown();
await three.sortBy(6);
assert.deepEqual([once.join(), three.shown().join()].sort(), ['a,b,c', 'c,b,a'], 'Created sorts by time, both ways');

const mixed = load([['daily', 5, 1], ['autosnap_2026-11-06_00:00:01_hourly', 6, 2], ['syncoid_tower_2026-11-06:00:00:02-GMT08:00', 7, 3], ['Weekly', 8, 4]]);
mixed.tick('daily');
mixed.filter('AUTO');
assert.deepEqual(mixed.shown(), ['autosnap_2026-11-06_00:00:01_hourly'], 'the filter matches names in any case');
assert.equal(mixed.state().count, '1 of 4 shown', 'how many the filter shows');
mixed.filter('weekly');
assert.deepEqual(mixed.shown(), ['Weekly'], 'a lowercase filter finds a capitalised name');
mixed.filter('AUTO');
assert.deepEqual(mixed.ticked(), [], 'a ticked row the filter hides is unticked, so Delete never acts on it');
mixed.filter('');
mixed.selectAll();
mixed.filter('ly');
assert.deepEqual(mixed.shown(), ['daily', 'autosnap_2026-11-06_00:00:01_hourly', 'Weekly'], 'filtering again');
assert.deepEqual(mixed.ticked(), ['daily', 'autosnap_2026-11-06_00:00:01_hourly', 'Weekly'], 'keeps the shown rows ticked');
assert.equal(mixed.state().all, true, 'Select all stays ticked: every shown row is');
mixed.selectAll();
mixed.selectAll();
assert.equal(mixed.state().delete, 'Delete selected (3)', 'Select all ticks only the shown rows');
mixed.filter('');
assert.equal(mixed.state().all, false, 'a row shown again unticked clears Select all');
mixed.filter('nothing matches');
assert.deepEqual(mixed.state(), {delete: 'Delete selected', deleteOff: true, all: false, allOff: true, status: '', count: '0 of 4 shown'}, 'nothing shown: nothing to delete or select');
mixed.filter('');
mixed.selectAll();
mixed.automatic('1');
assert.deepEqual([mixed.shown(), mixed.ticked()], [['autosnap_2026-11-06_00:00:01_hourly', 'syncoid_tower_2026-11-06:00:00:02-GMT08:00'], ['autosnap_2026-11-06_00:00:01_hourly', 'syncoid_tower_2026-11-06:00:00:02-GMT08:00']], 'Only Sanoid and Syncoid: theirs alone, and no other stays ticked');
mixed.selectAll();
mixed.automatic('0');
assert.deepEqual(mixed.shown(), ['daily', 'Weekly'], 'Without Sanoid and Syncoid');
await mixed.sortBy(3);
await mixed.sortBy(3);
mixed.automatic('');
assert.deepEqual(mixed.shown(), ['Weekly', 'syncoid_tower_2026-11-06:00:00:02-GMT08:00', 'autosnap_2026-11-06_00:00:01_hourly', 'daily'], 'and back, in the sorted order');

// Notes: the filter finds one in any case, also with a / typed, which matches a name's case exactly, and across a line break, which the
// table shows as a space; the Note column sorts by them.
const noted = load([['a', 1, 1, '', 'tank/data', 'weekly check'], ['b', 2, 2, '', 'tank/data', 'nightly, before tank/Media\nmoved'], ['c', 3, 3, '', 'tank/data', 'before the Nextcloud update']]);
noted.filter('NEXTCLOUD');
assert.deepEqual(noted.shown(), ['c'], 'a note is found in any case');
noted.filter('tank/media');
assert.deepEqual(noted.shown(), ['b'], 'and with a / typed too');
noted.filter('Media moved');
assert.deepEqual(noted.shown(), ['b'], 'and across a line break, as the space the table shows');
noted.filter('Before');
assert.deepEqual(noted.shown(), ['b', 'c'], 'each note that has it');
noted.filter('');
await noted.sortBy(2);
const byNote = noted.shown();
await noted.sortBy(2);
assert.deepEqual([byNote.join(), noted.shown().join()].sort(), ['a,b,c', 'c,b,a'], 'Note sorts by the note, both ways');

// With the Kept as column, after Note: it sorts by what it says, and Created still starts the list and Actions still doesn't sort.
const keeps = load([['a', 900, 3, '', 'tank/data', '', 'newest'], ['b', 10, 1, '', 'tank/data', '', 'weekly'], ['c', 2048, 2, '', 'tank/data', '', 'daily']], {kept: true});
assert.deepEqual(keeps.shown(), ['b', 'c', 'a'], 'with Kept as too it starts oldest first');
const still = keeps.window.$('.zfsm-snap-table thead th').map(function(index) { return this.classList.contains('sorter-false') ? index : null; }).get();
assert.deepEqual(Array.from(still), [0, 8], 'and only the tick box and Actions columns do not sort');
await keeps.sortBy(3);
const byRule = keeps.shown();
await keeps.sortBy(3);
assert.deepEqual([byRule.join(), keeps.shown().join()].sort(), ['b,a,c', 'c,a,b'], 'Kept as sorts by its text, both ways');

// With child datasets: Delete takes snapshots of several, and the filter matches the dataset too.
const family = [['daily', 5, 1, '', 'tank/a'], ['daily', 6, 2, '', 'tank/b'], ['weekly', 7, 3, '', 'tank/b']];
const kids = load(family, {children: true});
kids.tick('tank/b@daily');
kids.tick('tank/b@weekly');
assert.deepEqual(kids.state(), {delete: 'Delete selected (2)', deleteOff: false, all: false, allOff: false, status: '2 selected', count: ''}, 'two of one dataset ticked');
assert.deepEqual(Array.from(kids.window.zfsmTickedSnapshots()), ['tank/b@daily,weekly']);
kids.tick('tank/a@daily');
assert.deepEqual(kids.state(), {delete: 'Delete selected (3)', deleteOff: false, all: true, allOff: false, status: '3 selected in 2 datasets', count: ''}, 'two datasets ticked: the status counts them');
assert.deepEqual(Array.from(kids.window.zfsmTickedSnapshots()), ['tank/a@daily', 'tank/b@daily,weekly'], 'each dataset\'s under its own name');
kids.filter('tank/b@');
assert.deepEqual(kids.shown(), ['tank/b@daily', 'tank/b@weekly'], 'the filter matches the dataset name');
assert.equal(kids.state().status, '2 selected', 'the other dataset filtered out, its snapshot is no longer ticked');
// ZFS names differ by case, so a path in the filter matches case exactly; a plain word still matches any case.
const cased = load([['daily', 1, 1, '', 'tank/Media'], ['daily', 2, 2, '', 'tank/media']], {children: true});
cased.filter('tank/media@');
assert.deepEqual(cased.shown(), ['tank/media@daily'], 'a dataset path picks out only that dataset');
cased.filter('DAILY');
assert.deepEqual(cased.shown(), ['tank/Media@daily', 'tank/media@daily'], 'a word still matches any case');
const reloads = [];
kids.window.zfsmShowChildren = children => reloads.push(children);
kids.window.$('#zfsm-children').prop('checked', false).trigger('change');
assert.deepEqual(reloads, [false], 'the Include child datasets box reloads the list');
const admin = 'http://tower/plugins/zfs.master/frontend/ZFSMAdminDatasetSnaps.php?zpool=tank&zdataset=tank';
assert.equal(kids.window.zfsmChildrenUrl(admin, true), admin+'&children=1');
assert.equal(kids.window.zfsmChildrenUrl(admin+'&children=1', false), admin);

// The page's own Delete handler: one review for all, each dataset's names on its own line, so none lands on another dataset.
const pageFunction = from => {
  const at = page.indexOf(from);
  assert.ok(at > 0, from+' found in the page');
  return page.slice(at, page.indexOf('\n  }\n', at)+4).replaceAll('<?=$urlzmadmin?>', '/zfsm-admin');
};
const deleting = load(family, {children: true});
const reviews = [];
deleting.window.zfsmFetchReview = (url, data) => reviews.push(data.target);
deleting.window.zfsm_csrf_token = 'token';
deleting.window.eval(pageFunction('function deleteSnapshots('));
deleting.tick('tank/a@daily');
deleting.tick('tank/b@daily');
deleting.window.deleteSnapshots();
assert.deepEqual(reviews.splice(0), ['tank/a@daily\ntank/b@daily'], 'two datasets\' snapshots go in one request, each under its own dataset');
deleting.untick('tank/a@daily');
deleting.tick('tank/b@weekly');
deleting.window.deleteSnapshots();
assert.deepEqual(reviews, ['tank/b@daily,weekly'], 'one dataset\'s snapshots go in one request under its name');

// Every action's result goes through showResult: a good answer, an unreadable one, and a failed request each show a dialog.
const helpers = ['function parseJSONResponse(', 'function escapeHtml(', 'function showResult(', 'function formatAnswer('].map(from => {
  const at = page.indexOf(from);
  assert.ok(at > 0, from+' found in the page');
  return page.slice(at, page.indexOf('\n  }\n', at)+4);
}).join('\n');
// A running action keeps the Include child datasets box off, so the list can't reload under it.
const acting = load(family, {children: true});
acting.window.Swal2 = {fire: () => new Promise(() => {})};
acting.window.eval(['function parseJSONResponse(', 'function showResult(', 'function formatAnswer('].map(pageFunction).join('\n'));
assert.equal(acting.window.$('#zfsm-children').prop('disabled'), false);
acting.window.showResult('Hold Result', acting.window.$.Deferred().promise());
assert.equal(acting.window.$('#zfsm-children').prop('disabled'), true, 'a running action must keep the box off');

const results = load([]);
const shown = [];
results.window.Swal2 = {fire: options => { shown.push([options.icon, options.html ?? options.text]); return new Promise(() => {}); }};
results.window.eval(helpers);
const answer = (outcome, data) => { const request = results.window.$.Deferred(); results.window.showResult('Delete Result', request.promise()); outcome === 'done' ? request.resolve(data) : request.reject(); };
answer('done', JSON.stringify({succeeded: {'tank/data@a': 'Success'}, failed: {}}));
answer('done', '<html>Login</html>');
answer('fail');
assert.deepEqual(shown, [
  ['info', '&emsp;&emsp;tank/data@a: Success<br>'],
  ['error', 'The answer could not be read. The page will reload to show what changed.'],
  ['error', 'The request failed. The page will reload to show what changed.'],
], 'every outcome shows a dialog');

// The Note dialog on the bundled SweetAlert2: it opens on the snapshot's note, line breaks and all, where Enter is a line break, not Save;
// Save sends what the field holds, emptied too, and Cancel nothing.
const noting = load([['a', 1, 1, '', 'tank/data', 'Before the update']]);
noting.window.matchMedia = () => ({matches: false, addEventListener() {}, removeEventListener() {}});
noting.window.eval(fs.readFileSync(path.resolve(__dirname, '../zfs.master/assets/sweetalert2.all.min.js'), 'utf8'));
const sent = [];
noting.window.$.post = (url, data) => { sent.push({url, ...data}); return noting.window.$.Deferred().promise(); };
noting.window.zfsm_csrf_token = 'token';
noting.window.eval(helpers + '\n' + pageFunction('function noteSnapshot('));
const settle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => noting.window.setTimeout(resolve, 0)); };
const field = () => noting.window.Swal2.getInput();
const saved = [];
for (const [shown, typed] of [['Before the update\nKeep it a week', 'Last working state\n\nuntil the fix'], ['Last working state\n\nuntil the fix', '']]) {
  noting.window.noteSnapshot('tank/data@a', shown);
  await settle();
  assert.deepEqual([noting.window.document.querySelector('.swal2-title').textContent, field().value], ['Note for tank/data@a', shown], 'the dialog opens on the note it has');
  field().dispatchEvent(new noting.window.KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
  await settle();
  assert.deepEqual([sent.length, noting.window.Swal2.getPopup().classList.contains('swal2-hide')], [saved.length, false], 'Enter in the note saves nothing');
  field().value = typed;
  noting.window.Swal2.clickConfirm();
  await settle();
  saved.push(typed);
}
assert.deepEqual(sent, saved.map(note => ({url: '/zfsm-admin', cmd: 'snapshotnote', snapshot: 'tank/data@a', note, csrf_token: 'token'})), 'Save sends the note, and an emptied one as empty');
noting.window.noteSnapshot('tank/data@a', '');
await settle();
noting.window.Swal2.clickCancel();
await settle();
assert.equal(sent.length, 2, 'Cancel sends nothing');

// Preview on the bundled SweetAlert2: the box shows only for a dataset with some below, starts unticked, and sends children '1' only ticked.
const previewing = load([['a', 1, 1]]);
previewing.window.matchMedia = noting.window.matchMedia;
previewing.window.scrollTo = () => {};
previewing.window.eval(fs.readFileSync(path.resolve(__dirname, '../zfs.master/assets/sweetalert2.all.min.js'), 'utf8'));
const asked = [];
previewing.window.$.post = (url, data) => { asked.push({url, ...data}); return previewing.window.$.Deferred().promise(); };
previewing.window.zfsm_csrf_token = 'token';
previewing.window.eval(helpers + '\n' + ['function previewSnapshot(', 'function previewAnswer('].map(pageFunction).join('\n'));
const previewSettle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => previewing.window.setTimeout(resolve, 0)); };
for (const [below, tick] of [[true, false], [true, true], [false, false]]) {
  previewing.window.previewSnapshot('tank/data@a', below);
  await previewSettle();
  const box = previewing.window.document.querySelector('.swal2-checkbox input');
  const shown = previewing.window.getComputedStyle(previewing.window.document.querySelector('.swal2-checkbox')).display !== 'none';
  const body = previewing.window.document.querySelector('.swal2-html-container').textContent;
  assert.deepEqual([previewing.window.document.querySelector('.swal2-title').textContent, body, shown, shown && box.checked], ['Preview tank/data@a', 'A writable copy you can look through or try, outside your shares. Schedules and Replicate repeats leave it alone.', below, false], 'the dialog names the snapshot and what a preview is; the box shows unticked, only with datasets below');
  if (tick) box.checked = true;
  previewing.window.Swal2.clickConfirm();
  await previewSettle();
}
previewing.window.previewSnapshot('tank/data@a', true);
await previewSettle();
previewing.window.Swal2.clickCancel();
await previewSettle();
assert.deepEqual(asked, ['', '1', ''].map(children => ({url: '/zfsm-admin', cmd: 'previewsnapshot', snapshot: 'tank/data@a', children, csrf_token: 'token'})), 'Preview sends the box as ticked; Cancel sends nothing');

// Delete on the bundled SweetAlert2: the newest snapshot of a Read Only dataset (the review's copy_bases) goes only once its box is ticked.
const pruning = load([['a', 1, 1], ['b', 1, 2]]);
pruning.window.matchMedia = noting.window.matchMedia;
pruning.window.scrollTo = () => {};
pruning.window.eval(fs.readFileSync(path.resolve(__dirname, '../zfs.master/assets/sweetalert2.all.min.js'), 'utf8'));
pruning.window.eval(fs.readFileSync(path.join(frontend, 'ZFSMImpact.js'), 'utf8'));
const pruned = [];
pruning.window.$.post = (url, data) => { pruned.push(data.snapshot); return pruning.window.$.Deferred().promise(); };
pruning.window.zfsm_csrf_token = 'token';
let reviewed = null;
pruning.window.zfsmFetchReview = (url, data, show) => show(reviewed);
pruning.window.eval(helpers + '\n' + pageFunction('function deleteSnapshots('));
const pruneSettle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => pruning.window.setTimeout(resolve, 0)); };
const pruneDialog = () => {
  const row = pruning.window.document.querySelector('.swal2-checkbox');
  const message = pruning.window.Swal2.getValidationMessage();
  return {box: pruning.window.getComputedStyle(row).display !== 'none' && row.textContent.trim(), ticked: row.querySelector('input').checked,
    refused: message && pruning.window.getComputedStyle(message).display !== 'none' ? message.textContent : '', confirm: pruning.window.Swal2.getConfirmButton().style.display !== 'none'};
};
const pruneReview = (name, more) => ({objects: ['tank/data@'+name], clones: [], held: [], reclaim: null, error: '', can_proceed: true, copy_bases: [], token: 't', ...more});
pruning.tick('a');
reviewed = pruneReview('a');
pruning.window.deleteSnapshots();
await pruneSettle();
assert.deepEqual(pruneDialog(), {box: false, ticked: false, refused: '', confirm: true}, 'another snapshot: no box');
pruning.window.Swal2.clickConfirm();
await pruneSettle();
assert.deepEqual(pruned, ['tank/data@a'], 'and Delete sends it');
pruning.untick('a');
pruning.tick('b');
reviewed = pruneReview('b', {copy_bases: ['tank/data@b']});
pruning.window.deleteSnapshots();
await pruneSettle();
assert.match(pruning.window.document.querySelector('.swal2-html-container').textContent, /tank\/data@b is the newest snapshot of a Read Only dataset\./, 'the newest of a Read Only dataset says what a copy loses');
assert.deepEqual(pruneDialog(), {box: 'Delete it anyway', ticked: false, refused: '', confirm: true}, 'with its box, unticked');
pruning.window.Swal2.clickConfirm();
await pruneSettle();
assert.deepEqual([pruneDialog().refused, pruned.length], ['Tick the box to delete it', 1], 'Delete without the tick says so, and sends nothing');
pruning.window.document.querySelector('.swal2-checkbox input').checked = true;
pruning.window.Swal2.clickConfirm();
await pruneSettle();
assert.deepEqual(pruned, ['tank/data@a', 'tank/data@b'], 'ticked, Delete sends it');
reviewed = pruneReview('b', {objects: ['tank/data@b', 'tank/kid@b'], copy_bases: ['tank/data@b', 'tank/kid@b']});
pruning.window.deleteSnapshots();
await pruneSettle();
pruning.window.Swal2.clickConfirm();
await pruneSettle();
assert.deepEqual([pruneDialog().box, pruneDialog().refused, pruned.length], ['Delete them anyway', 'Tick the box to delete them', 2], 'the newest of two datasets: one box for both');
reviewed = pruneReview('b', {copy_bases: ['tank/data@b'], held: ['tank/data@b'], can_proceed: false});
pruning.window.deleteSnapshots();
await pruneSettle();
assert.deepEqual(pruneDialog(), {box: false, ticked: false, refused: '', confirm: false}, 'one a hold blocks has no Delete, so no box');
pruning.window.Swal2.clickCancel();
await pruneSettle();

// Rollback on the bundled SweetAlert2: what uses the dataset is said, and has to be accepted first; what stops for it is sent by ID.
const rolling = load([['a', 1, 1]]);
rolling.window.matchMedia = noting.window.matchMedia;
rolling.window.scrollTo = () => {};
rolling.window.eval(fs.readFileSync(path.resolve(__dirname, '../zfs.master/assets/sweetalert2.all.min.js'), 'utf8'));
rolling.window.eval(fs.readFileSync(path.join(frontend, 'ZFSMImpact.js'), 'utf8'));
const rolled = [];
let answered;
rolling.window.$.post = (url, data) => { rolled.push({...data}); answered = rolling.window.$.Deferred(); return answered.promise(); };
rolling.window.zfsm_csrf_token = 'token';
let rollReview = null;
rolling.window.zfsmFetchReview = (url, data, show) => { assert.deepEqual([data.cmd, data.snapshot], ['previewrollback', 'tank/data@a']); show(rollReview); };
rolling.window.eval(helpers + '\n' + pageFunction('function rollbackSnapshot(').replace("<?=$destructive_mode ? 'true' : 'false'?>", 'false'));
const rollSettle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => rolling.window.setTimeout(resolve, 0)); };
const rollDialog = () => {
  const find = selector => rolling.window.document.querySelector(selector), row = find('.swal2-checkbox');
  return {stops: find('#zfsm-stops')?.textContent, vms: find('#zfsm-stops-vms')?.textContent.trim(), used: find('#zfsm-rollback-used')?.textContent.trim(),
    box: rolling.window.getComputedStyle(row).display !== 'none' && row.textContent.trim(), ticked: row.querySelector('input').checked, off: rolling.window.Swal2.getConfirmButton().disabled};
};
const rollText = () => rolling.window.Swal2.getHtmlContainer().textContent;
const rollSays = 'This discards every change made after the snapshot and cannot be undone. Only this dataset goes back: any below it keep their files.';
const rollSent = {cmd: 'rollbacksnapshot', snapshot: 'tank/data@a', destroy_newer: 0, token: 't', csrf_token: 'token'};
const vmRisk = 'A VM is asked to shut down. One that still runs after 60 seconds is forced off, as if its power was cut: it loses what it has not saved, and its disk can be damaged. It starts again after the rollback, if its files are still there.';
const openRisk = 'A rollback puts back older content while a program uses it, and the program does not notice. What it writes after that can be lost or mixed with the older content. That damages a database, or the disk in a volume. Stop what uses the dataset first.';
const idle = {stops: undefined, vms: undefined, used: undefined, box: false, ticked: false, off: false};
for (const [use, dialog, sends, waits] of [
  [{}, {}, {}, false],
  [{used: 'container db has it mounted', stop: {aa: '<b>db', bb: 'web (on the network of <b>db)'}}, {stops: 'The dataset is in use, so these containers have to stop: <b>db, web (on the network of <b>db)', box: 'Stop them for the rollback, then start again those whose files are still there'}, {stop: 'aa,bb'}, true],
  [{used: 'VM <b>Deb', vms: {cc: '<b>Deb'}}, {vms: 'This VM uses the dataset: <b>Deb'+vmRisk, box: 'I accept this risk. Stop it for the rollback, then start it again if its files are still there'}, {stop: 'cc'}, true],
  [{used: 'process <b>rsync (pid 7) is using /mnt/tank/data'}, {used: 'In use now: process <b>rsync (pid 7) is using /mnt/tank/data'+openRisk, box: 'I accept this risk. Roll back while it is in use'}, {in_use: 1}, false],
  [{used: '(stopped looking after 10 seconds, there may be more)'}, {used: 'Could not check all that may use it: (stopped looking after 10 seconds, there may be more)'+openRisk, box: 'I accept this risk. Roll back while it is in use'}, {in_use: 1}, false],
]) {
  rollReview = {newer: [], clones: [], held: [], error: '', can_proceed: true, token: 't', used: '', stop: [], vms: [], vm_seconds: 60, ...use};
  rolling.window.rollbackSnapshot('tank/data@a');
  await rollSettle();
  assert.deepEqual(rollDialog(), {...idle, ...dialog, off: 'box' in dialog}, 'the dialog, whose button waits for its tick');
  assert.ok(rollText().startsWith(rollSays), 'what goes back and what does not');
  const sentBefore = rolled.length;
  if ('box' in dialog) {
    rolling.window.Swal2.clickConfirm();
    await rollSettle();
    assert.equal(rolled.length, sentBefore, 'nothing is sent before it is ticked');
    rolling.window.document.querySelector('.swal2-checkbox input').click();
    assert.equal(rollDialog().off, false, 'ticked, it can go');
  }
  rolling.window.Swal2.clickConfirm();
  await rollSettle();
  assert.deepEqual(rolled.slice(sentBefore), [{...rollSent, ...sends}], 'what Rollback sends');
  assert.equal(rolling.window.Swal2.getTitle()?.textContent === 'Rolling back', waits, 'one that stops something first says that it can take a while');
  answered.resolve(JSON.stringify({succeeded: {'tank/data@a': 'Success'}, failed: [], said: {'Containers running again': 'db'}}));
  await rollSettle();
  assert.deepEqual([rolling.window.Swal2.getTitle().textContent, /Containers running again: db/.test(rolling.window.Swal2.getHtmlContainer().textContent), rolling.window.Swal2.isLoading()], ['Rollback Result', true, false], 'its result');
}
rollReview = {newer: ['tank/data@b'], clones: [], held: [], error: '', can_proceed: true, token: 't', used: 'container db has it mounted', stop: {aa: 'db'}, vms: [], vm_seconds: 60};
rolling.window.rollbackSnapshot('tank/data@a');
await rollSettle();
assert.deepEqual([rollDialog().stops, rollDialog().box, rolling.window.Swal2.getConfirmButton().style.display], [undefined, false, 'none'], 'one that newer snapshots block, without Destructive Mode, offers to stop nothing');
assert.ok(rollText().startsWith(rollSays + ' These newer items block it.'), 'and says what blocks it');

// Its result as the route answers it: the sentence, the path to copy and browse, what was left out; a refusal as any other answer.
results.window.eval(pageFunction('function previewAnswer('));
const previewed = (data, at = shown.length) => {
  const request = results.window.$.Deferred();
  results.window.showResult('Preview Result', request.promise(), results.window.previewAnswer);
  request.resolve(data);
  const view = results.window.document.createElement('div');
  view.innerHTML = shown[at][1];
  return view;
};
const ready = 'Preview ready at /mnt/zfsm-preview/tank/<b>da"ta-preview-a. Discard it from Main when you are done.';
const one = previewed(JSON.stringify({succeeded: {'tank/<b>da"ta-preview-a': ready}, failed: [], path: '/mnt/zfsm-preview/tank/<b>da"ta-preview-a', left: []}));
assert.deepEqual([one.querySelector('b'), one.textContent.split('Copy')[0], one.querySelector('#zfsm-preview-path').value, one.querySelector('a').getAttribute('href')],
  [null, ready+' ', '/mnt/zfsm-preview/tank/<b>da"ta-preview-a', '/Main/Browse?dir=%2Fmnt%2Fzfsm-preview%2Ftank%2F%3Cb%3Eda%22ta-preview-a'], 'the sentence and path as text, the path whole in the field and the Browse link');
assert.ok(!one.textContent.includes('Left out'), 'nothing left out, nothing said');
const leftOut = previewed(JSON.stringify({succeeded: {'tank/data-preview-a': 'Preview ready at /mnt/zfsm-preview/tank/data-preview-a. Discard it from Main when you are done.'}, failed: [], path: '/mnt/zfsm-preview/tank/data-preview-a', left: {'tank/data/vm': 'a volume', 'tank/data/<i>x': 'no snapshot a'}}));
assert.deepEqual(leftOut.textContent.split('Browse')[1].split('Left out: ').slice(1), ['tank/data/vm (a volume)', 'tank/data/<i>x (no snapshot a)'], 'each child dataset left out, with why, as text');
const refused = previewed(JSON.stringify({succeeded: [], failed: {'tank/data@a': 'tank/data is locked. Unlock it first'}}));
assert.deepEqual([refused.querySelector('input'), refused.textContent], [null, '  tank/data@a: tank/data is locked. Unlock it first'], 'a refusal shows as any answer does, with no path');

// Switch on the bundled SweetAlert2: the review lists what goes back and what moves across with why, asks the passphrase only when zfs
// would, and sends the review's token; a refused one has no button. The result shows a key left loaded in amber, with a warning icon.
const switchPage = review => {
  const {window} = load([['a', 1, 1]]);
  window.matchMedia = noting.window.matchMedia;
  window.scrollTo = () => {};
  window.eval(fs.readFileSync(path.resolve(__dirname, '../zfs.master/assets/sweetalert2.all.min.js'), 'utf8'));
  window.eval(fs.readFileSync(path.join(frontend, 'ZFSMImpact.js'), 'utf8'));
  window.zfsm_csrf_token = 'token';
  const posted = [];
  const runs = [];
  window.$.post = (url, data, done) => {
    posted.push({url, ...data});
    const request = window.$.Deferred();
    if (data.cmd === 'previewswitch') done(JSON.stringify(review));
    else runs.push(request);
    return request.promise();
  };
  window.eval(helpers + '\n' + pageFunction('function switchSnapshot('));
  const settle = async () => { for (let i = 0; i < 5; i++) await new Promise(resolve => window.setTimeout(resolve, 0)); };
  const popup = () => window.document.querySelector('.swal2-popup');
  const input = () => popup().querySelector('input.swal2-input');
  const dialog = () => ({title: window.document.querySelector('.swal2-title').textContent, body: window.document.querySelector('.swal2-html-container').textContent,
    icon: ['info', 'warning', 'error'].find(name => popup().classList.contains('swal2-icon-' + name)),
    button: window.Swal2.getConfirmButton().style.display !== 'none' && window.Swal2.getConfirmButton().textContent,
    passphrase: input().style.display !== 'none' && [input().type, input().placeholder]});
  return {window, posted, runs, settle, dialog, input};
};
const refusedSwitch = switchPage({error: 'tank/data is set aside by a switch to an older snapshot'});
refusedSwitch.window.switchSnapshot('tank/data@a');
await refusedSwitch.settle();
assert.deepEqual(refusedSwitch.dialog(), {title: 'Switch to tank/data@a', body: 'tank/data is set aside by a switch to an older snapshot', icon: 'error', button: false, passphrase: false}, 'a refused review says why, with no button');
refusedSwitch.window.Swal2.clickCancel();
await refusedSwitch.settle();
assert.deepEqual(refusedSwitch.posted, [{url: '/zfsm-admin', cmd: 'previewswitch', snapshot: 'tank/data@a', csrf_token: 'token'}], 'the review is asked for the snapshot; Cancel sends nothing more');
const switchReview = {error: '', dataset: 'tank/data', aside: 'tank/data-switched-2026-12-24', switched: ['tank/data', 'tank/data/kid'], across: {'tank/data/vm': 'a volume'},
  key: '', sharing: [], token: 'reviewed'};
const switchRun = async (review, answer, passphrase) => {
  const switching = switchPage(review);
  switching.window.switchSnapshot('tank/data@a');
  await switching.settle();
  const reviewed = switching.dialog();
  if (passphrase !== undefined) {
    switching.window.Swal2.clickConfirm();
    await switching.settle();
    assert.deepEqual([switching.posted.length, switching.window.Swal2.getValidationMessage().textContent], [1, 'Enter its passphrase'], 'no passphrase, nothing sent');
    switching.input().value = passphrase;
  }
  switching.window.Swal2.clickConfirm();
  await switching.settle();
  switching.runs[0].resolve(JSON.stringify(answer));
  await switching.settle();
  const said = switching.window.document.getElementById('zfsm-switch-said');
  return {reviewed, sent: switching.posted.slice(1), result: switching.dialog(), said: said && said.textContent};
};
const switched = await switchRun(switchReview, {succeeded: {'tank/data@a': 'Switched to tank/data@a. What tank/data held until now is in tank/data-switched-2026-12-24.'}, failed: []});
assert.deepEqual(switched.reviewed, {title: 'Switch to tank/data@a', body: 'tank/data goes back to this snapshot. What it holds now is kept in tank/data-switched-2026-12-24, outside your shares. '
  + 'Switch Back on the Main tab returns it; Make Permanent there destroys it.These go back to the snapshot too:tank/data/kidThese move across unchanged:tank/data/vm (a volume)'
  + 'Scheduled ZFS copies of each dataset switched wait until you switch back or make it permanent.', icon: 'warning', button: 'Switch', passphrase: false}, 'the review, with no passphrase box');
assert.deepEqual(switched.sent, [{url: '/zfsm-admin', cmd: 'switchsnapshot', snapshot: 'tank/data@a', token: 'reviewed', passphrase: '', stop: '', csrf_token: 'token'}], 'Switch sends the review\'s token');
assert.deepEqual([switched.result.title, switched.result.body, switched.result.icon, switched.said], ['Switch Result', 'Switched to tank/data@a. What tank/data held until now is in tank/data-switched-2026-12-24.', 'info', null], 'and shows the answer');
const keyed = await switchRun({...switchReview, switched: ['tank/data'], across: [], key: 'prompt', sharing: ['tank/other']}, {succeeded: {'tank/data@a': 'Switched to tank/data@a.'}, failed: [],
  said: {'tank/data@a': 'The key of tank/data could not be unloaded, so tank/data-switched-2026-12-24 still opens after Lock, until a reboot: dataset is busy.'}}, ' spaced at both ends ');
assert.deepEqual([keyed.reviewed.body, keyed.reviewed.passphrase], ['tank/data goes back to this snapshot. What it holds now is kept in tank/data-switched-2026-12-24, outside your shares. '
  + 'Switch Back on the Main tab returns it; Make Permanent there destroys it.These use its key. They are unmounted and mounted again:tank/otherScheduled ZFS copies of each dataset switched wait until you switch back or make it permanent.',
  ['password', 'Passphrase of tank/data']], 'an encryption root zfs asks the key of: its passphrase box');
assert.deepEqual([keyed.sent.map(post => post.passphrase), keyed.result.icon, keyed.said], [[' spaced at both ends '], 'warning',
  ' The key of tank/data could not be unloaded, so tank/data-switched-2026-12-24 still opens after Lock, until a reboot: dataset is busy.'], 'the passphrase as typed; the key left loaded, in amber');
const renamed = await switchRun(switchReview, {succeeded: {'tank/data@db running again': 'Switched.'}, failed: [], said: {'tank/data@db running again': 'The key'}});
assert.deepEqual([renamed.result.icon, renamed.said], ['warning', ' The key'], 'a snapshot whose name ends as what runs again is said');
// What uses it stops behind a tick, in the text where the passphrase has the dialog's own box; the button waits for it, Enter in that box too.
const stopping = {...switchReview, switched: ['tank/data'], across: [], stop: {aa: '<b>db'}, vms: {cc: '<b>Deb'}, vm_seconds: 60};
const stopTick = 'I accept this risk. Stop them for the switch, then start again those whose files are still there';
const switchRisk = 'This VM uses the dataset: <b>DebA VM is asked to shut down. One that still runs after 60 seconds is forced off, as if its power was cut: it loses what it has not saved, and its disk can be damaged. It starts again after the switch, if its files are still there.';
for (const [key, own] of [['', '.swal2-checkbox input'], ['prompt', '#zfsm-switch-stops']]) {
  const switching = switchPage({...stopping, key}), find = selector => switching.window.document.querySelector(selector), button = switching.window.Swal2.getConfirmButton;
  const said = () => [find('#zfsm-stops').textContent, find('#zfsm-stops-vms').textContent.trim(), find(own).closest('label').textContent.trim(), find(own).checked, button().disabled];
  switching.window.switchSnapshot('tank/data@a');
  await switching.settle();
  assert.deepEqual([said(), Boolean(switching.dialog().passphrase)], [['The dataset is in use, so this container has to stop: <b>db', switchRisk, stopTick, false, true], key !== ''], 'what stops, its tick and the passphrase box '+key);
  if (key) switching.input().value = 'secret';
  if (key) switching.input().dispatchEvent(new switching.window.KeyboardEvent('keydown', {key: 'Enter', bubbles: true}));
  switching.window.Swal2.clickConfirm();
  await switching.settle();
  assert.equal(switching.posted.length, 1, 'nothing is sent before it is ticked');
  find(own).click();
  assert.equal(button().disabled, false, 'ticked, it can go');
  switching.window.Swal2.clickConfirm();
  await switching.settle();
  assert.deepEqual(switching.posted.slice(1).map(post => [post.stop, post.passphrase]), [['aa,cc', key && 'secret']], 'what Switch sends');
  assert.deepEqual([switching.dialog().title, switching.window.Swal2.isLoading()], ['Switching', true], 'and that it can take a while');
  switching.runs[0].resolve(JSON.stringify({succeeded: {'tank/data@a': 'Switched.'}, failed: {'container <b>db': 'It was stopped'}, said: {'VMs running again': '<b>Deb', 'VMs forced off': '<b>Deb', 'tank/data@a': 'The key'}}));
  await switching.settle();
  assert.deepEqual([switching.dialog().title, switching.dialog().icon, find('.swal2-html-container').firstChild.textContent, find('.swal2-html-container').childNodes[2].textContent, [...switching.window.document.querySelectorAll('#zfsm-switch-said')].map(said => said.textContent.trim()), switching.window.Swal2.isLoading()],
    ['Switch Result', 'warning', 'Switched.', 'VMs running again: <b>Deb', ['container <b>db: It was stopped', 'VMs forced off: <b>Deb', 'The key'], false], 'its result: what runs again, then in amber what does not and what else to know');
}
const failedSwitch = await switchRun(switchReview, {succeeded: [], failed: {'tank/data@a': 'Nothing was switched: tank/data is busy'}});
assert.deepEqual([failedSwitch.result.body, failedSwitch.result.icon], ['  tank/data@a: Nothing was switched: tank/data is busy', 'error'], 'a failure, as an error');

// Copy: the clipboard API where the page is secure, the older copy command where it is plain HTTP or the API fails; the field stays selected.
const copying = load([]);
copying.window.eval(fs.readFileSync(path.join(frontend, 'ZFSMDialogs.js'), 'utf8'));
const copyCase = async ({secure, api, older, then}) => {
  const {window} = copying;
  window.document.body.insertAdjacentHTML('beforeend', '<div id="copy-case"><input id="zfsm-preview-path" readonly value="/mnt/zfsm-preview/tank/data-preview-a"> <button type="button">Copy</button></div>');
  const writes = [];
  Object.defineProperty(window, 'isSecureContext', {value: secure, configurable: true});
  Object.defineProperty(window.navigator, 'clipboard', {value: api && {writeText: text => { writes.push(text); return api === 'ok' ? Promise.resolve() : Promise.reject(new Error('denied')); }}, configurable: true});
  window.document.execCommand = command => { if (older === 'throws') throw new Error(command); writes.push(command); return older; };
  const button = window.document.querySelector('#copy-case button');
  const field = window.document.getElementById('zfsm-preview-path');
  const timers = [];
  window.setTimeout = (run, wait) => timers.push({run, wait});
  window.clearTimeout = timer => { if (timer) timers[timer - 1] = null; };
  const click = async () => { window.zfsmCopyField(button, field); await new Promise(resolve => setTimeout(resolve, 0)); };
  await click();
  const said = [button.textContent, writes, field.selectionStart === 0 && field.selectionEnd === field.value.length];
  if (then) { window.document.execCommand = () => then === 'copied'; await click(); }
  const waits = timers.filter(Boolean);
  waits.forEach(timer => timer.run());
  said.push([waits.map(timer => timer.wait), button.textContent]);
  window.document.getElementById('copy-case').remove();
  return said;
};
const copied = '/mnt/zfsm-preview/tank/data-preview-a';
assert.deepEqual(await copyCase({secure: true, api: 'ok', older: true}), ['Copied', [copied], true, [[3000], 'Copy']], 'a secure page copies through the clipboard API, and the button is Copy again 3 seconds later');
assert.deepEqual(await copyCase({secure: true, api: 'denied', older: true}), ['Copied', [copied, 'copy'], true, [[3000], 'Copy']], 'a refused API falls back to the copy command');
assert.deepEqual(await copyCase({secure: false, api: 'ok', older: true}), ['Copied', ['copy'], true, [[3000], 'Copy']], 'plain HTTP uses the copy command');
assert.deepEqual(await copyCase({secure: false, api: null, older: false}), ['Select it and copy', ['copy'], true, [[], 'Select it and copy']], 'a copy command that did nothing says so, the path selected');
assert.deepEqual(await copyCase({secure: false, api: null, older: 'throws'}), ['Select it and copy', [], true, [[], 'Select it and copy']], 'and so does one that throws');
assert.deepEqual((await copyCase({secure: false, api: null, older: true, then: 'failed'})).pop(), [[], 'Select it and copy'], 'a second click that copies nothing keeps its own words past the first one\'s 3 seconds');
assert.deepEqual((await copyCase({secure: false, api: null, older: true, then: 'copied'})).pop(), [[3000], 'Copy'], 'a second copy starts its own 3 seconds');

// The row's icons act as buttons: Enter and Space press them, other keys pass through.
const keys = load([['a', 1, 1]]);
keys.window.eval(fs.readFileSync(path.join(frontend, 'ZFSMKeys.js'), 'utf8'));
const wiring = "  zfsmButtonKeys('.zfsm-snap-table [role=\"button\"]');";
assert.ok(page.includes(wiring), 'the popup gives its icons the button keys');
keys.window.eval(wiring);
const presses = [0, 0];
const icons = presses.map((_, i) => {
  const icon = keys.window.document.createElement('a');
  Object.assign(icon, {onclick: () => presses[i]++, tabIndex: 0});
  icon.setAttribute('role', 'button');
  keys.window.document.querySelector('#zpools td').append(icon);
  return icon;
});
const send = (type, name, icon = icons[0], repeat = false) => icon.dispatchEvent(new keys.window.KeyboardEvent(type, {key: name, repeat, bubbles: true, cancelable: true}));
assert.deepEqual([send('keydown', 'Enter'), presses[0], send('keyup', 'Enter'), presses[0]], [false, 1, false, 1], 'Enter presses the icon as the key goes down');
assert.deepEqual([send('keydown', ' '), presses[0], send('keyup', ' '), presses[0]], [false, 1, false, 2], 'Space presses it as the key comes up');
assert.deepEqual([send('keydown', 'Tab'), send('keyup', 'Tab'), presses[0]], [true, true, 2], 'Tab moves on');
// A held Enter presses once; Space presses only the control it went down on, so Space held across a Tab presses nothing.
send('keydown', 'Enter');
send('keydown', 'Enter', icons[0], true);
assert.equal(presses[0], 3, 'a held Enter presses once');
icons[0].focus();
send('keydown', ' ');
icons[1].focus();
send('keyup', ' ', icons[1]);
icons[0].focus();
send('keyup', ' ');
assert.deepEqual(presses, [3, 0], 'Space released after focus moved presses neither control');
send('keydown', ' ');
send('keyup', ' ', icons[1]);
assert.deepEqual(presses, [3, 0], 'nor does a Space that comes up on another control');
icons[0].focus();
send('keydown', ' ');
icons[1].focus();
send('keydown', ' ', icons[1], true);
send('keyup', ' ', icons[1]);
assert.deepEqual(presses, [3, 0], 'a held Space repeating on the control focus moved to presses nothing');
const scrolls = send('keydown', ' ', icons[1], true);
assert.equal(scrolls, false, 'a repeated Space is still taken, so the page does not scroll');

console.log('snapshot admin list, filter, sort and result tests passed');
})().catch(error => { console.error(error); process.exit(1); });
