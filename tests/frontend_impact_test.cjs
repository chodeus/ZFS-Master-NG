const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
// The review runs first on ZFSMSize.js and ZFSMImpact.js alone, as the Snapshots Admin popup loads them; the forms join before their tests.
const context = vm.createContext({});
vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../zfs.master/frontend/ZFSMSize.js'), 'utf8'), context);
vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../zfs.master/frontend/ZFSMImpact.js'), 'utf8'), context);
const html = (preview, heading) => context.zfsmImpactHtml(preview, heading);

assert.doesNotMatch(html({objects: ['tank/<img src=x onerror=alert(1)>'], clones: [], held: []}, 'h'), /<img/, 'names are escaped');
assert.doesNotMatch(html({error: '<script>'}, 'h'), /<script>/, 'errors are escaped');
assert.doesNotMatch(html({objects: [], clones: ['<b>'], held: ['<i>']}, '<u>'), /<b>|<i>|<u>/, 'every list and the heading are escaped');
assert.match(html({error: 'nope', objects: ['tank/data']}, 'h'), /nope/);
assert.doesNotMatch(html({error: 'nope', objects: ['tank/data']}, 'h'), /tank\/data/, 'an error shows no list');
assert.match(html({newer: ['tank/a@b'], clones: []}, 'h'), /tank\/a@b/, 'rollback lists newer items');
assert.match(html({objects: ['a'], clones: ['c'], held: []}, 'h'), /clones depend/);
assert.match(html({objects: ['a'], clones: [], held: ['b']}, 'h'), /have a hold/);
assert.match(html({objects: ['a'], clones: [], held: [], users: 'container db has it mounted; process <b> (pid 9) is using /mnt/a'}, 'h'),
  /In use now: container db has it mounted; process &lt;b&gt; \(pid 9\) is using \/mnt\/a\. ZFS can refuse to destroy it while it is in use, so stop what uses it first\.<\/p>/, 'who uses it, escaped');
assert.doesNotMatch(html({objects: ['a'], clones: [], held: [], users: ''}, 'h'), /In use/, 'nobody, no line');

assert.match(html({objects: ['flash/boot@a'], clones: [], held: [], boot_pool: '<b>flash'}, 'h'), /^<p[^>]*>This is on &lt;b&gt;flash, the pool Unraid boots from\./, 'the boot pool leads the review, escaped');
assert.doesNotMatch(html({objects: ['tank/a'], clones: [], held: [], boot_pool: ''}, 'h'), /boots from/, 'another pool gets no boot warning');
assert.match(html({objects: ['a', 'b'], clones: [], held: [], automatic: 2}, 'h'), /2 of these were made by Sanoid or Syncoid\. Replication may need them\./);
assert.match(html({newer: ['a'], clones: [], automatic: 1}, 'h'), /1 of these was made by Sanoid or Syncoid/, 'rollback too, in the singular');
assert.doesNotMatch(html({objects: ['a'], clones: [], held: [], automatic: 0}, 'h'), /Sanoid/, 'none counted, no line');
assert.doesNotMatch(html({error: 'nope', boot_pool: 'flash', automatic: 3}, 'h'), /boots from|Sanoid/, 'an error shows only itself');
// The newest snapshot of a Read Only dataset (zfsmCopyBases): what a copy loses without it, the name escaped.
assert.match(html({objects: ['backup/a@x', 'backup/<b>@y'], clones: [], held: [], copy_bases: ['backup/<b>@y']}, 'h'),
  /<\/ul><p style="color:#e22828;margin:\.5em 0">backup\/&lt;b&gt;@y is the newest snapshot of a Read Only dataset\. If the dataset is a copy, the next copy into it builds on this snapshot and usually fails without it\.<\/p>$/);
assert.match(html({objects: ['backup/a@y', 'backup/<b>@y'], clones: [], held: [], copy_bases: ['backup/a@y', 'backup/<b>@y']}, 'h'),
  /These are the newest snapshots of Read Only datasets\. If a dataset is a copy, the next copy into it builds on its newest snapshot and usually fails without it\.<\/p><ul[^>]*><li[^>]*>backup\/a@y<\/li><li[^>]*>backup\/&lt;b&gt;@y<\/li><\/ul>$/, 'several: each is listed, escaped');
assert.doesNotMatch(html({objects: ['backup/a@x'], clones: [], held: [], copy_bases: []}, 'h'), /newest/, 'none, no line');

const many = html({objects: Array.from({length: 60}, (_, n) => `tank@${n}`), clones: [], held: []}, 'h');
assert.equal((many.match(/<li/g) || []).length, 51, 'a long list is capped');
assert.match(many, /and 10 more/);

// Review sizes follow the Size Units setting: ZFS's by default, Unraid's when picked.
assert.match(context.zfsmImpactSummary({objects: ['a'], reclaim: 2048}, 'destroys'), /destroys 1 item\(s\) and frees about 2 KiB:/);
context.zfsm_config = {size_units: 'decimal'};
context.zfsm_display = {number: '.,', scale: -1};
assert.match(context.zfsmImpactSummary({objects: ['a'], reclaim: 2048}, 'destroys'), /frees about 2\.05 KB:/, 'in Unraid\'s units when Settings picks them');
delete context.zfsm_config;
assert.doesNotMatch(context.zfsmImpactSummary({objects: ['a'], reclaim: null}, 'destroys'), /frees/, 'an unknown size is left out, not shown as 0');
assert.match(context.zfsmImpactSummary({objects: ['a'], reclaim: 0}, 'destroys'), /frees about 0 B/, 'a real zero is shown');
assert.equal(context.zfsmImpactSummary({objects: [], reclaim: 0}, 'destroys'), '');

const review = (setup) => {
	let shown = null;
	context.$ = {post(url, data, done) {
		const request = {fail(handler) { if (setup.network) handler(); return request; }};
		if (!setup.network) done(setup.answer);
		return request;
	}};
	context.zfsmFetchReview('/admin', {}, preview => { shown = preview; }, ...('after' in setup ? [setup.after] : []));
	return shown;
};
assert.equal(review({answer: {objects: ['a'], can_proceed: true}}).can_proceed, true, 'an object answer');
assert.equal(review({answer: '{"objects":["a"],"can_proceed":true}'}).can_proceed, true, 'a JSON string answer');
assert.match(review({answer: '{"succeeded":[],"failed":{"request":"timed out"}}'}).error, /timed out/, 'a backend failure shows its reason');
assert.match(review({answer: 'not json'}).error, /could not be read/);
assert.match(review({answer: 'null'}).error, /could not be read/);
assert.match(review({network: true}).error, /The request failed/);
assert.deepEqual([{network: true}, {answer: 'null'}, {answer: '{"error":"no"}'}].map(setup => review(setup).unread), [true, true, undefined], 'marked as no answer, unlike a refusal');
assert.match(html(review({network: true}), 'h'), /Nothing was changed/, 'and the dialog shows it');
assert.equal(review({network: true, after: ''}).error, 'The request failed.', 'a read-only caller drops "Nothing was changed"');
assert.equal(review({answer: '{"failed":{"request":"zfs timed out"}}', after: ''}).error, 'zfs timed out');
assert.equal(review({answer: '{"failed":{"request":"zfs timed out"}}'}).error, 'zfs timed out. Nothing was changed.', 'a reason ends before what follows it');

const page = fs.readFileSync(path.resolve(__dirname, '../zfs.master/ZFSMaster.page'), 'utf8');
const popup = fs.readFileSync(path.resolve(__dirname, '../zfs.master/frontend/ZFSMAdminDatasetSnaps.php'), 'utf8');
for (const file of [page, popup]) assert.match(file, /frontend\/ZFSMImpact\.js/, 'both pages load the review');
assert.ok(popup.includes('$("#delete-snaps").click(deleteSnapshots);'), 'Delete selected runs deleteSnapshots');
const bulk = popup.slice(popup.indexOf('function deleteSnapshots('), popup.indexOf('$("#delete-snaps").click(deleteSnapshots);'));
const confirmed = bulk.indexOf('if (!result.isConfirmed) return;');
assert.ok(bulk.indexOf('zfsmFetchReview(') >= 0 && confirmed > bulk.indexOf('zfsmFetchReview('), 'bulk delete fetches the review, then waits for the confirm');
assert.ok([...bulk.matchAll(/destroysnapshot/g)].every(found => found.index > confirmed), 'bulk delete destroys nothing before the confirm');
assert.match(bulk, /cmd: 'destroysnapshot', 'snapshot': target,[^\n]*'token': preview\.token/, 'bulk delete sends the reviewed list with its token, not one request per snapshot');
const diff = popup.slice(popup.indexOf('function diffSnapshot('), popup.indexOf('function renameSnapshot('));
assert.match(diff, /zfsmFetchReview\('[^']*', \{cmd: 'diffsnapshot'[\s\S]*\n\t\}, ''\);\n/, 'the changes dialog is read-only, so its failures do not say "Nothing was changed"');

for (const file of require('./dialog_files.cjs')) vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../zfs.master/frontend', file), 'utf8'), context);
context.zfsm_config = {size_units: 'decimal'};
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: 2048, raw: false}), /about 2\.05 KB\./, 'a replication\'s size follows Settings too');
delete context.zfsm_config;

// The Replicate dialog (include/ZFSMReplicaPlan.php's preview): names and plans are escaped; no destination yet shows no plan.
const replicate = context.zfsmReplicateHtml({snapshots: ['new<b>', 'old'], last_destination: {server: '', dest: 'backup/"data'}, servers: []}, 'tank/data');
assert.doesNotMatch(replicate, /new<b>/, 'a snapshot name cannot inject markup');
assert.match(replicate, /<option value="new&lt;b&gt;">[\s\S]*<option value="old">[\s\S]*<option value="">Take one now<\/option>/, 'newest snapshot first, Take one now last');
assert.match(replicate, /^<div style="text-align:left"><p style="margin:\.5em 0">Only this dataset is copied, not any below it\. To copy those too, use Replication in Schedules\.<\/p><p/, 'it opens with what it does not copy, and what does');
assert.match(replicate, /id="zfsm-replicate-dest"[^>]*placeholder="pool\/dataset"[^>]*value="backup\/&quot;data"/, 'the last destination is filled in');
assert.doesNotMatch(replicate, /zfsm-replicate-server/, 'with no trusted servers there is no Server select');
assert.doesNotMatch(replicate, /zfsm-replicate-send"/, 'nor Send for a dataset that is not encrypted');
const encrypted = context.zfsmReplicateHtml({snapshots: [], servers: [], encrypted: true}, 'tank/data');
assert.match(encrypted, /<label[^>]*>Send:<select id="zfsm-replicate-send" aria-describedby="zfsm-replicate-send-hint"[^>]*><option value="">Raw: the copy stays encrypted with this dataset's key<\/option><option value="1">Decrypted: the copy is plain, or takes the key of the dataset it goes into<\/option><\/select><\/label><span id="zfsm-replicate-send-hint"[^>]*>Decrypted needs this dataset's key loaded\. <a [^>]*#encrypted-datasets"[^>]*>Guide<\/a><\/span>/,
  'an encrypted one has Send, Raw first, with its hint');
// Trusted servers: the last copy's server is picked, and its name inside that server's area filled in.
const remote = context.zfsmReplicateHtml({snapshots: [], servers: ['nas', 'x<y'], last_destination: {server: 'nas', dest: 'backup/replicas/tower/da"ta'}}, 'tank/data');
assert.match(remote, /<select id="zfsm-replicate-server"[^>]*><option value="">This server<\/option><option value="nas" selected>nas<\/option><option value="x&lt;y">x&lt;y<\/option><\/select>/,
  'This server, then each trusted server, escaped; the last copy\'s is picked');
assert.match(remote, /id="zfsm-replicate-dest"[^>]*placeholder="name"[^>]*value="da&quot;ta"/, 'its name inside the area is filled in');
assert.match(remote, /<p id="zfsm-replicate-replace-row" style="margin:\.5em 0;display:none">/, 'with Replace hidden, as a trusted server\'s copy is never replaced');
const gone = context.zfsmReplicateHtml({snapshots: [], servers: ['nas'], last_destination: {server: 'old', dest: 'backup/replicas/tower/data'}}, 'tank/data');
assert.match(gone, /<option value="">This server<\/option><option value="nas">nas<\/option>/, 'a last copy on a server no longer trusted picks This server');
assert.match(gone, /id="zfsm-replicate-dest"[^>]*placeholder="pool\/dataset"[^>]*value=""/, 'with nothing filled in');
assert.match(context.zfsmReplicateHtml({snapshots: [], servers: [], servers_error: 'remotes.json <bad>'}, 'tank/data'), /color:#e22828[^>]*>remotes\.json &lt;bad&gt;</, 'servers that can\'t be read say so, escaped');
assert.match(context.zfsmReplicateHtml({snapshots: [], servers: ['nas'], servers_error: 'unread'}, 'tank/data'), /<select id="zfsm-replicate-server" aria-describedby="zfsm-replicate-server-error"[\s\S]*<p id="zfsm-replicate-server-error"[^>]*>unread<\/p>/,
  'Replicate: the Server select names the line saying why its list is short');
assert.doesNotMatch(remote, /aria-describedby="zfsm-replicate-server-error"/, 'and names none when the servers were read');
assert.deepEqual([null, {server: '', dest: 'backup/data'}, {server: 'nas', dest: 'a/b/c'}, {server: 'nas', dest: 'a/b/c'}].map((last, at) => context.zfsmReplicateName(last, ['nas', 'nas', '', 'nas'][at], 'tank/media/photos')),
  ['photos', 'photos', '', 'c'], 'each server\'s name: the dataset\'s last part on a server it has no copy on, the last copy\'s where it has one');
// A ZFS host (hosts): its copy is a full dataset name there, as one here is.
const host = context.zfsmReplicateHtml({snapshots: [], servers: ['nas', 'box'], hosts: ['box'], last_destination: {server: 'box', dest: 'backup/host "copy'}}, 'tank/data');
assert.match(host, /<option value="">This server<\/option><option value="nas">nas<\/option><option value="box" selected>box<\/option>/, 'servers, then hosts; the last copy\'s host is picked');
assert.match(host, /id="zfsm-replicate-dest"[^>]*placeholder="pool\/dataset"[^>]*value="backup\/host &quot;copy"/, 'and its copy\'s whole name filled in');
assert.match(host, /<p id="zfsm-replicate-replace-row" style="margin:\.5em 0">/, 'with Replace shown, as a copy on a ZFS host is replaced as one here is');
assert.deepEqual([[null, 'box'], [{server: 'box', dest: 'a/b/c'}, 'box'], [{server: 'box', dest: 'a/b/c'}, 'nas']].map(([last, server]) => context.zfsmReplicateName(last, server, 'tank/media/photos', ['box'])),
  ['', 'a/b/c', 'photos'], 'a host has no name to offer until it holds a copy, then that copy\'s whole name');
assert.deepEqual(['', 'box', 'nas'].map(server => context.zfsmReplicatePlaceholder(server, ['box'])), ['pool/dataset', 'pool/dataset', 'name'], 'a full name here and on a host, one name on a server');
assert.equal(context.zfsmReplicatePlanHtml({can_proceed: false, error: '', server: 'n<s', area: 'a/b'}), '<p style="margin:.5em 0">On n&lt;s, copies go inside a/b.</p>', 'a trusted server picked: its area shows before a name is given');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: 1, raw: false, server: 'nas', area: 'a/b'}), /^<p[^>]*>On nas, copies go inside a\/b\.<\/p><p[^>]*>The first replication/, 'and above the plan');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'incremental', since: 'v', size: 1, raw: false, type: 'volume', server: 'nas', area: 'a/b'}), /has no \/dev\/zvol device, so/, 'a volume\'s copy there never had a device to remove');
assert.equal(context.zfsmReplicatePlanHtml({can_proceed: false, error: ''}), '', 'no destination yet: no plan');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'incremental', since: 'a', size: 1, raw: false, rollback: {to: 'a<1', guid: '9', gone: 'b, c&d'}}),
  /^<p[^>]*>First it rolls the copy back to a&lt;1, destroying b, c&amp;d there, which this dataset does not have\.<\/p><p[^>]*>Sends only the changes since a, /,
  'Make Permanent\'s rollback: said first in the plan, escaped');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: false, error: 'The copy goes <inside>'}), /color:#e22828[\s\S]*The copy goes &lt;inside&gt;/, 'a refusal shows, escaped');
assert.equal(context.zfsmReplicatePlanHtml({can_proceed: false, error: 'b/<x> already holds d', server: 'nas', area: 'a/b',
  refusal: {fact: 'b/<x> already holds d, which is newer than b', impact: 'Replicate can\'t send an older snapshot to it', guide: 'the-copy-holds-a-newer-snapshot'}}),
  '<div id="zfsm-replicate-refusal" style="border-left:4px solid #f0a30a;padding:.2em .6em;margin:.5em 0"><b><i class="fa fa-exclamation-triangle" style="color:#f0a30a" aria-hidden="true"></i> b/&lt;x&gt; already holds d, which is newer than b</b>'
  + '<br>Replicate can&#039;t send an older snapshot to it. <a href="https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#the-copy-holds-a-newer-snapshot" target="_blank" rel="noopener noreferrer">Guide</a></div>',
  'one the wiki explains is amber, escaped, with Guide to its section of the Warnings page, and no red line');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: 2048, raw: false}), /The first replication sends everything, about 2 KiB\./);
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: null, holder: true}), /It replaces the empty dataset there, made to hold the copies below it, which stay\./, 'a copy onto a holder says it replaces it');
assert.doesNotMatch(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: null, holder: false}), /replaces the empty dataset/, 'only onto a holder');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'incremental', since: 'a<b', size: null, raw: true, how: 'copy'}), /changes since a&lt;b\.<\/p>[\s\S]*Sent raw/, 'a size not yet known is left out; an encrypted dataset\'s copy goes raw');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'clone', base: 'tank/a<1@k', origin: 'backup/a&1@k', size: 2048, type: 'volume'}),
  /^<p[^>]*>Sends only the changes since tank\/a&lt;1@k, which this dataset was made from, about 2 KiB\. The copy is a clone of backup\/a&amp;1@k, which can't be removed while this copy is there\.<\/p>[\s\S]*has no \/dev\/zvol device, so nothing/, 'a clone\'s first copy names both, and has no device to remove');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'clone', base: 'tank/a@k', origin: 'backup/a@k', size: null, server: 'n<s'}), /The copy is a clone of backup\/a@k on n&lt;s, which can't be removed/, 'on another server it says where that snapshot is');
// How an encrypted dataset goes, and why: as picked (only Raw needs saying), as its copy was made, as the stopped run went, or as picked
// on a server that can't say how its copy was made. An unencrypted one says nothing.
const sent = how => (context.zfsmReplicatePlanHtml(Object.assign({can_proceed: true, mode: 'incremental', since: 'a', size: null, server: 'n<s'}, how)).match(/<p[^>]*>((?:Sent|n&lt;s runs)[^<]*)<\/p>/) || [])[1] || '';
assert.deepEqual([{how: 'choice', raw: true}, {how: 'choice', raw: false}, {how: 'copy', raw: true}, {how: 'copy', raw: false}, {how: 'token', raw: true}, {how: 'token', raw: false}, {how: 'old', raw: true}, {how: '', raw: false}].map(sent),
  ['Sent raw: the copy stays locked with this dataset\'s key.', '', 'Sent raw, as this copy was made; to change that, replicate to a new name.', 'Sent decrypted, as this copy was made; to change that, replicate to a new name.',
    'Sent raw, as the run that stopped was.', 'Sent decrypted, as the run that stopped was.', 'n&lt;s runs an older ZFS Master NG, so this copy goes as Send says: keep Raw for a copy this plugin made, or update the plugin there.', ''], 'each says how it goes');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: null, raw: false, replace: 'backup/d<x_replaced_20261124_1200'}),
  /^<p[^>]*>The copy there no longer matches this dataset\. It is renamed to backup\/d&lt;x_replaced_20261124_1200 \(named for the time the run starts\), and everything is sent again\.<\/p>/,
  'a copy that is replaced says so, and its new name, escaped');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: null, raw: false, replace: 'b/d_replaced_20261124_1200', newer: 'b/d already holds t/d@<b>, which is newer than t/d@a'}),
  /^<p[^>]*>b\/d already holds t\/d@&lt;b&gt;, which is newer than t\/d@a\. It is renamed to /, 'one only ahead of the snapshot says that instead, escaped');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'resume', size: 0, raw: false}), /Carries on from where the last run to this copy stopped, about 0 B\./);
// Sends: the snapshots since the last copy go first, the plan's size is only the first one's; those left out for their name; and a copy that has the newest.
const sending = plan => Array.from(context.zfsmReplicatePlanHtml({can_proceed: true, size: 2048, raw: false, ...plan}).matchAll(/<p[^>]*>([^<]*)<\/p>/g), line => line[1]).slice(0, -1);
assert.deepEqual([{mode: 'incremental', since: 'a', base: 't/d@a', snapshot: 'b', own: 'n'}, {mode: 'full', snapshot: 'b', own: null, twins: ['x<y', 'z']}, {mode: 'incremental', since: 'a', base: 't/d@a', snapshot: null, own: null, twins: []}, {mode: 'resume', snapshot: 'b', own: 'n'}].map(sending),
  [['Sends only the changes since a.', 'Every snapshot since then that the copy is to keep goes before the new one, oldest to newest.'],
    ['The first replication sends everything.', 'Every snapshot that the copy is to keep goes before the new one, oldest to newest.', 'Left out, as the copy has another snapshot of that name: x&lt;y, z.'],
    ['Sends only the changes since a, about 2 KiB.'], ['Carries on from where the last run to this copy stopped, about 2 KiB.']], 'what goes besides the new snapshot, and a size only when it is of all that goes');
assert.equal(context.zfsmReplicatePlanHtml({can_proceed: false, held: true, error: 'b/<d> already holds n'}), '<p style="margin:.5em 0">b/&lt;d&gt; already holds n, so nothing is sent now.</p>', 'a copy that has the newest is no refusal');
assert.deepEqual(['', 'all', 'newest'].map(sends => context.zfsmKeepRowsHtml('p', '', '', true, sends).match(/<option value="([a-z]*)" selected>([^<]*)</).slice(1)),
  [['', 'A new snapshot'], ['all', 'A new snapshot, and all since the last copy'], ['newest', 'The newest snapshot, taking none']], 'Sends has the saved choice picked');
assert.doesNotMatch(context.zfsmKeepRowsHtml('p', '', '', false), /Sends/, 'and is only for copies');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: 1, raw: false, type: 'filesystem'}), /The copy is unmounted and read-only/, 'a filesystem\'s copy is unmounted');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'full', size: 1, raw: false, type: 'volume'}), /The copy is read-only and has no \/dev\/zvol device, so/, 'a volume\'s first copy has no device');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'incremental', since: 'v', size: 1, raw: false, type: 'volume'}), /has no \/dev\/zvol device \(one it has now is removed\), so/, 'an incremental says a device the copy has now goes');
assert.match(context.zfsmReplicatePlanHtml({can_proceed: true, mode: 'resume', size: 1, raw: false, type: 'volume'}), /has no \/dev\/zvol device \(one it has now is removed\), so/, 'so does a resumed run');

// The Schedules and Replicate forms: a hint in each row it explains, linked to that section of the wiki's guide, in place of help paragraphs.
const schedules = context.zfsmScheduleDialogHtml({every: 'default', time: '', days: [], keep: '', note: 'n"<b>\'', before: 'b"<b>\'', after: '', inherited: 'x', datasets: '', below: 'x<b>', skipped: '',
  copies: {every: 'default', time: '', days: [], keep: '', under: '', server: '', servers: ['a"<b>'], servers_error: '<i>unread</i>', inherited: 'y', datasets: '', below: 'y', skipped: ''}, folders: {own: [], above: []}, others: [{dataset: 'a"<b>\''}]});
const folderCopy = context.zfsmFolderCopyHtml({every: 'days', time: '03:00', days: [1], keep: '"<b>', id: 'a1b2c3d4', folder: '/mnt/"<b>\'', server: 'b"<b>', copy: 'versions', text: '', skipped: ''}, ['box'], '<i>unread</i>');
const words = html => html.replace(/<select[\s\S]*?<\/select>/g, '').replace(/<[^>]+>/g, ' ').split(/\s+/).filter(Boolean).length;
// Folder Copy: Server, Folder with a hint for here and one for a host, Copy, Repeat and Versions to keep, each with its one-line hint.
assert.ok(words(schedules) < 465 && words(encrypted) < 220 && words(folderCopy) < 150, `the forms read in a glance, hidden lines too: ${words(schedules)}, ${words(encrypted)} and ${words(folderCopy)} words`);
// A copy of the wiki headings these link to, as GitHub names them: change the wiki's Schedules page and this together.
const sections = ['replication', 'snapshots-to-keep', 'copy-keeps', 'custom-times', 'datasets-left-out', 'replicate-repeats', 'copies-on-another-server', 'encrypted-datasets', 'snapshot-notes', 'snapshots', 'folder-copies', 'folder-copies-to-a-host', 'dated-versions', 'convert-new-folders', 'default-and-none'];
const guides = (schedules + encrypted + folderCopy).match(/<a [^>]*>Guide<\/a>/g);
for (const guide of guides) {
  const [, section] = guide.match(/^<a href="https:\/\/github\.com\/chodeus\/ZFS-Master-NG\/wiki\/Schedules#([a-z-]+)" target="_blank" rel="noopener noreferrer">Guide<\/a>$/) || [];
  assert.ok(sections.includes(section), `${guide}: opens a section of the guide in a new tab, which can't reach back to this page`);
}
assert.equal(guides.length, 23, 'Datasets, Snapshots to keep three times, Cron line four times, Copy Keeps twice, Copy Under for this server and another, Note, Convert New Folders, the commands, Folder Copies, Folder for this server and a host, Copy, '
  + 'Versions to keep and the footer; Replicate\'s repeat line and Send');
assert.ok(schedules.includes('<span id="zfsm-schedules-datasets-below" style="display:none">Datasets below without their own schedule follow x&lt;b&gt;.</span>'), 'what those below Datasets\' choice follow, as text');
assert.ok(schedules.includes('<option value="a&quot;&lt;b&gt;&#039;">a&quot;&lt;b&gt;&#039;</option></select></label><span id="zfsm-schedules-from-said" role="status"'), 'Copy from\'s datasets as text, above the line that says what one filled in');
assert.ok(schedules.includes(' placeholder="No note" value="n&quot;&lt;b&gt;&#039;"'), 'a note is text in its field');
assert.ok(schedules.includes(' placeholder="such as docker stop nextcloud" value="b&quot;&lt;b&gt;&#039;"'), 'so is a command');
assert.ok(folderCopy.includes(' placeholder="/mnt/disk1/backup" value="/mnt/&quot;&lt;b&gt;&#039;"') && folderCopy.includes(' placeholder="all" value="&quot;&lt;b&gt;"'), 'and a Folder and Versions to keep in theirs');
assert.match(folderCopy, /Server:<select id="zfsm-folder-server" aria-describedby="zfsm-folder-server-error"[^>]*><option value="">This server<\/option><option value="box">box<\/option><option value="b&quot;&lt;b&gt;" selected>b&quot;&lt;b&gt;<\/option><\/select><\/label><span id="zfsm-folder-server-error"[^>]*>&lt;i&gt;unread&lt;\/i&gt;<\/span>/,
  'its Server, the saved one kept though no longer listed, and why the hosts can\'t be read, as text it names');
// A warning opens each dialog: amber, its fact and what that does as text, and Guide to its section of the wiki's Warnings page.
const warning = {fact: 'tank/<i>x</i> is Read Only', impact: 'Scheduled snapshots and copies skip it', guide: 'read-only'};
const box = id => '<div id="' + id + '" style="border-left:4px solid #f0a30a;padding:.2em .6em;margin:.5em 0"><b><i class="fa fa-exclamation-triangle" style="color:#f0a30a" aria-hidden="true"></i> tank/&lt;i&gt;x&lt;/i&gt; is Read Only</b>'
  + '<br>Scheduled snapshots and copies skip it. <a href="https://github.com/chodeus/ZFS-Master-NG/wiki/Warnings#read-only" target="_blank" rel="noopener noreferrer">Guide</a></div>';
assert.ok(context.zfsmScheduleDialogHtml({every: 'default', time: '', days: [], keep: '', inherited: 'x', skipped: '', warning,
  copies: {every: 'default', time: '', days: [], keep: '', under: '', server: '', servers: [], inherited: 'y', skipped: ''}, folders: {own: [], above: []}, others: []}).startsWith('<div style="text-align:left">' + box('zfsm-schedules-skipped')), 'the Schedules dialog');
assert.ok(context.zfsmReplicateHtml({snapshots: [], servers: [], warning}, 'tank/x').startsWith('<div style="text-align:left">' + box('zfsm-replicate-warning')
  + '<p style="margin:.5em 0">Only this dataset is copied, not any below it.</p><p'), 'and the Replicate dialog, which then does not point to Schedules, as it skips this dataset');
assert.ok(context.zfsmScheduleDialogHtml({every: 'default', time: '', days: [], keep: '', inherited: 'x', warning: null, skipped: 'tank/<i>x</i> is gone',
  copies: {every: 'default', time: '', days: [], keep: '', under: '', server: '', servers: [], inherited: 'y', skipped: ''}, folders: {own: [], above: []}, others: []})
  .startsWith('<div style="text-align:left"><p id="zfsm-schedules-skipped" style="margin:.5em 0"><b>tank/&lt;i&gt;x&lt;/i&gt; is gone.</b></p>'), 'and why not, as text, of one gone or unread');
const hinted = (html, prefix, row, label, text, section) => assert.match(html, new RegExp('<p id="' + prefix + '-' + row + '-row"[^>]*><label[^>]*>' + label + ':<input [^>]*aria-describedby="' + prefix + '-' + row
  + '-hint"></label><span id="' + prefix + '-' + row + '-hint"[^>]*>' + text.replace(/[.()*]/g, '\\$&') + ' <a [^>]*#' + section + '"[^>]*>Guide</a></span></p>'), `${prefix}: ${label}'s hint shows and hides with its row, and its box names it`);
const rules = '<code>10</code> keeps the newest 10; <code>7d 4w 12m</code> the newest of each of the last 7 days, 4 weeks and 12 months that have one. One snapshot can count for several. Empty keeps all.';
hinted(schedules, 'zfsm-schedules', 'keep', 'Snapshots to keep', rules, 'snapshots-to-keep');
for (const [html, prefix] of [[schedules, 'zfsm-copies'], [replicate, 'zfsm-replicate']]) hinted(html, prefix, 'keep', 'Snapshots to keep in the source', rules + ' Only those taken for copies, or taken over, count.', 'snapshots-to-keep');
for (const [html, prefix] of [[schedules, 'zfsm-schedules'], [schedules, 'zfsm-copies'], [replicate, 'zfsm-replicate']]) hinted(html, prefix, 'cron', 'Cron line', 'Minute, hour, day of the month, month and day of the week, as in User Scripts\' Custom schedule: <code>*/15 * * * *</code> runs every 15 minutes.', 'custom-times');
for (const [html, prefix] of [[schedules, 'zfsm-copies'], [replicate, 'zfsm-replicate']]) hinted(html, prefix, 'copy-keeps', 'Snapshots to keep in the copy',
  `<span id="${prefix}-copy-keeps-same">Empty: loses what the rules above remove.</span><span id="${prefix}-copy-keeps-every">Empty: keeps all.</span> <code>all</code> keeps every snapshot; <code>30d 12m</code> counts every one.`, 'copy-keeps');
assert.match(schedules, new RegExp('<p id="zfsm-copies-under-row"[^>]*><label[^>]*>Copy Under:<input [^>]*aria-describedby="zfsm-copies-under-hint"></label><span id="zfsm-copies-under-hint">'
  + '<span id="zfsm-copies-under-here"[^>]*>A dataset already there, by its full name \\(here, in another pool\\): tank/data goes to backup/tank/data\\. <a [^>]*#replication"[^>]*>Guide</a></span>'
  + '<span id="zfsm-copies-under-there"[^>]*>Inside the dataset that server keeps for this server\'s copies; a run makes it if missing\\. <a [^>]*#copies-on-another-server"[^>]*>Guide</a></span></span></p><div id="zfsm-copies-days-row"'),
  'Copy Under: a hint for a dataset by its full name (here, a ZFS host) and one for a server\'s area, in its row above Days, and its box names the one shown');
assert.match(schedules, /<select id="zfsm-copies-every"[^>]*>(?:<option[^>]*>[^<]*<\/option>)*<\/select><\/label><\/p><div id="zfsm-copies-datasets-row" style="[^"]*display:none">[\s\S]*?<\/div><p id="zfsm-copies-server-row" style="[^"]*display:none"><label[^>]*>Server:<select id="zfsm-copies-server" aria-describedby="zfsm-copies-server-error"[^>]*><option value="">This server<\/option><option value="a&quot;&lt;b&gt;">a&quot;&lt;b&gt;<\/option><\/select><\/label><span id="zfsm-copies-server-error"[^>]*>&lt;i&gt;unread&lt;\/i&gt;<\/span><\/p><p id="zfsm-copies-under-row"/,
  'Server, below Replication\'s choice and Datasets, and above Copy Under: This server and each server, escaped, and why they can\'t be read, as text it names');
assert.doesNotMatch(context.zfsmScheduleDialogHtml({every: 'default', time: '', days: [], keep: '', inherited: 'x', skipped: '',
  copies: {every: 'default', time: '', days: [], keep: '', under: '', server: '', servers: ['nas'], inherited: 'y', skipped: ''}, folders: {own: [], above: []}, others: []}), /zfsm-copies-server-error/,
  'servers read: the Server select names no error line');
assert.match(schedules, /^<div style="text-align:left"><p[^>]*><label[^>]*>Copy from:<select id="zfsm-schedules-from"[\s\S]*?<\/span><\/p><div role="group" aria-label="Snapshots"[^>]*><p[^>]*><label[^>]*><b>Snapshots:<\/b><select id="zfsm-schedules-every"[\s\S]*<\/div><div role="group" aria-label="Replication"[^>]*><p[^>]*><label[^>]*><b>Replication:<\/b><select id="zfsm-copies-every"/,
  'Copy from is first; Snapshots and Replication each have their own labelled part');
assert.match(replicate, /<p id="zfsm-replicate-repeat-help" style="[^"]*display:none"><span class="zfsm-replicate-now">A repeat runs now, then as Repeat says\.<\/span> Settings lists each repeat\. A ZFS Master NG server's Keep Replicas decides what its copy keeps\. <a [^>]*#replicate-repeats"[^>]*>Guide<\/a><\/p><\/div>$/,
  'Replicate says what a repeat does in one line, hidden until one is picked');
assert.match(replicate, /id="zfsm-replicate-copy-keeps-row"[\s\S]*<\/p><p id="zfsm-replicate-remake-row" style="[^"]*display:none"><label class="swal2-checkbox"><input type="checkbox" id="zfsm-replicate-remake"><span class="swal2-label">If the copy is gone, make it again \(may send everything\)<\/span><\/label><\/p><p id="zfsm-replicate-replace-row" style="margin:\.5em 0"><label class="swal2-checkbox"><input type="checkbox" id="zfsm-replicate-replace"><span class="swal2-label">Replace a copy that no longer matches \(it is renamed, not destroyed\)<\/span><\/label><\/p><div id="zfsm-replicate-plan"/,
  'If the copy is gone, after Copy Keeps, unticked and hidden until a repeat is picked; then Replace, unticked and shown for This server; each named by its label');

console.log('destroy and rollback dialog tests passed');
