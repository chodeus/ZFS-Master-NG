// The Settings page's replication script (Snapshot and Replicate Every Dataset, Copy Every Dataset to a Folder, Replicate To, and the Accept Replicas Into, Keep Replicas and Snapshots Pattern checks) on this Unraid version's jQuery: what it does with each answer ZFSMAdmin.php can give;
// and what Keep Replicas' field lets Apply send.
// Usage: settings_send_test.cjs <webgui-tree>
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const vm = require('node:vm');
const {JSDOM} = require('jsdom');
const {execFileSync} = require('node:child_process');
const tree = path.resolve(process.argv[2]);
const jquery = [path.join(tree, 'emhttp/plugins/dynamix/javascript/dynamix.js'), path.join(tree, 'plugins/dynamix/javascript/dynamix.js')].find(fs.existsSync);
assert.ok(jquery, 'no dynamix.js (Unraid jQuery) under ' + tree);
const page = fs.readFileSync(path.join(__dirname, '../zfs.master/ZFSMasterSettings.page'), 'utf8');
const from = page.indexOf('// Replicate To Other Servers:');
const to = page.indexOf('</script>', from);
assert.ok(from > 0 && to > from, 'the Replicate To script is in ZFSMasterSettings.page');
const code = page.slice(from, to);
assert.equal(code.includes('<?'), false, 'no PHP in the Replicate To script');

const dom = new JSDOM('<!doctype html><body><span id="zfsm-send-key"></span><span id="zfsm-send-key-status"></span>'
  + '<div id="zfsm-send-servers"></div><div id="zfsm-send-servers-status"></div>'
  + '<select id="zfsm-send-list"><option value="remotes">ZFS Master NG server</option><option value="hosts">Host (SSH)</option></select>'
  + '<input id="zfsm-send-name"><input id="zfsm-send-host"><input id="zfsm-send-port" value="22"><label id="user-field" hidden><input id="zfsm-send-user" value="root"></label><div id="zfsm-send-found"></div>'
  + '<input name="replica_accept"><span id="zfsm-replica-accept-warning"></span><form><input name="replica_keep"><input type="hidden" name="replica_keep_rules" value="24 7d 4w"><span id="zfsm-replica-keep-warning"></span></form>'
  + '<input name="snap_prefix" value="auto-"><input name="snap_pattern"><span id="zfsm-snap-name-warning"></span><select name="snap_utc"><option value="0">Local</option><option value="1" selected>UTC</option></select>'
  + '<dl><dt>Snapshot Every Dataset:</dt><dd><select id="zfsm-snapsched-every"><option value="off" selected>Off</option><option value="hourly">Every hour</option><option value="days">On days</option><option value="monthly">Monthly</option><option value="cron">Custom (cron)</option><option value="start">When the array starts</option></select></dd>'
  + '<dt>Days:</dt><dd><span id="zfsm-snapsched-days"><input type="checkbox" class="zfsm-snapsched-day" value="1" checked><input type="checkbox" class="zfsm-snapsched-day" value="2">'
  + '<input type="checkbox" class="zfsm-snapsched-day" value="0" checked></span></dd><dt>Day:</dt><dd><select id="zfsm-snapsched-date"><option value="1" selected>1</option><option value="28">28</option></select></dd><dt>Starts At:</dt><dd><input id="zfsm-snapsched-time" value="04:00"></dd><dt>Cron Line:</dt><dd><input id="zfsm-snapsched-cron" value=""></dd>'
  + '<dt>Snapshots To Keep:</dt><dd><input id="zfsm-snapsched-keep" value="3"></dd><dt>Leave Out:</dt><dd><input id="zfsm-snapsched-leave-out" value=""></dd><dt>Note:</dt><dd><input id="zfsm-snapsched-note" value=""></dd>'
  + '<dt>&nbsp;</dt><dd><input type="button" id="zfsm-snapsched-save"> <span id="zfsm-snapsched-status"></span></dd>'
  + '<dt>Replicate Every Dataset:</dt><dd><select id="zfsm-copysched-every"><option value="off">Off</option><option value="hourly" selected>Every hour</option><option value="days">On days</option><option value="monthly">Monthly</option><option value="cron">Custom (cron)</option><option value="start">When the array starts</option></select></dd>'
  + '<dt>Server:</dt><dd><select id="zfsm-copysched-server"><option value="" selected>This server</option><option value="nas">nas</option></select></dd>'
  + '<dt>Copy Under:</dt><dd><input id="zfsm-copysched-under" value="backup"></dd>'
  + '<dt>Days:</dt><dd><span id="zfsm-copysched-days"><input type="checkbox" class="zfsm-copysched-day" value="3" checked><input type="checkbox" class="zfsm-copysched-day" value="5"></span></dd>'
  + '<dt>Day:</dt><dd><select id="zfsm-copysched-date"><option value="1" selected>1</option><option value="28">28</option></select></dd><dt>Starts At:</dt><dd><input id="zfsm-copysched-time" value="02:30"></dd><dt>Cron Line:</dt><dd><input id="zfsm-copysched-cron" value=""></dd><dt>Sends:</dt><dd><select id="zfsm-copysched-sends"><option value="" selected>A new snapshot</option><option value="all">All</option><option value="newest">The newest</option></select></dd><dt>Snapshots To Keep In The Source:</dt><dd><input id="zfsm-copysched-keep" value="7d"></dd>'
  + '<dt>Snapshots To Keep In The Copy:</dt><dd><input id="zfsm-copysched-copy-keeps" value=" 30D "></dd><dt>Leave Out:</dt><dd><input id="zfsm-copysched-leave-out" value=" appdata, backup_* "></dd>'
  + '<dt>&nbsp;</dt><dd><input type="button" id="zfsm-copysched-save"> <span id="zfsm-copysched-status"></span></dd>'
  + '<dt>Copy Every Dataset to a Folder:</dt><dd><select id="zfsm-foldersched-every"><option value="off" selected>Off</option><option value="hourly">Every hour</option><option value="days">On days</option><option value="monthly">Monthly</option><option value="cron">Custom (cron)</option></select></dd>'
  + '<dt>Server:</dt><dd><select id="zfsm-foldersched-server"><option value="" selected>This server</option><option value="box" data-host>box</option></select></dd>'
  + '<dt>Folder:</dt><dd><input id="zfsm-foldersched-folder" value="/mnt/disk1/Cold Storage "></dd>'
  + '<dt>Copy:</dt><dd><select id="zfsm-foldersched-copy"><option value="mirror" selected>Mirror</option><option value="versions">Dated versions</option></select></dd>'
  + '<dt>Days:</dt><dd><span id="zfsm-foldersched-days"><input type="checkbox" class="zfsm-foldersched-day" value="2" checked><input type="checkbox" class="zfsm-foldersched-day" value="4" checked>'
  + '<input type="checkbox" class="zfsm-foldersched-day" value="6"></span></dd><dt>Day:</dt><dd><select id="zfsm-foldersched-date"><option value="1" selected>1</option><option value="28">28</option></select></dd><dt>Starts At:</dt><dd><input id="zfsm-foldersched-time" value="05:15"></dd><dt>Cron Line:</dt><dd><input id="zfsm-foldersched-cron" value=""></dd>'
  + '<dt>Versions To Keep:</dt><dd><input id="zfsm-foldersched-keep" value=" 7d "></dd><dt>Leave Out:</dt><dd><input id="zfsm-foldersched-leave-out" value=" appdata "></dd>'
  + '<dt>&nbsp;</dt><dd><input type="button" id="zfsm-foldersched-save"> <span id="zfsm-foldersched-status"></span></dd></dl>'
  + '<span id="zfsm-schedules"><span>tank/data to backup/data</span></span><span id="zfsm-schedules-status"></span></body>',
  {url: 'http://localhost/', runScripts: 'outside-only', pretendToBeVisual: true});
const {window} = dom;
window.eval(fs.readFileSync(jquery, 'utf8'));
window.eval(fs.readFileSync(path.join(path.dirname(jquery), 'jquery.filetree.js'), 'utf8'));
const posts = [];
window.$.post = (url, data, done) => {
  posts.push({url, data, done});
  return {fail() { return this; }};
};
// The page's own address of ZFSMAdmin.php, which its script takes from ZFSMScheduleOpen.js, and what its fields are made of: as classic scripts share
// them, which window.eval does not.
const context = dom.getInternalVMContext();
for (const file of ['ZFSMDialogs.js', 'ZFSMImpact.js', 'ZFSMForm.js', 'ZFSMScheduleOpen.js']) vm.runInContext(fs.readFileSync(path.join(__dirname, '../zfs.master/frontend', file), 'utf8'), context);
vm.runInContext(code, context);
const $ = window.$;
const text = id => window.document.getElementById(id).textContent;

// Make is off while it runs, and back on after a failure.
$('#zfsm-send-key').html('<input type="button" value="Make">');
window.zfsmSendKey();
assert.equal($('#zfsm-send-key input').prop('disabled'), true, 'Make is off while it runs');
posts.pop().done({error: 'Could not make the key folder'});
const keySaid = () => [text('zfsm-send-key-status'), $('#zfsm-send-key-status').hasClass('zfsm-send-bad')];
assert.deepEqual([$('#zfsm-send-key input').prop('disabled'), ...keySaid()], [false, 'Could not make the key folder', true], 'and back on after a failure, saying why');
window.zfsmSendKey();
posts.pop().done({key_html: '', servers_html: 'No servers or hosts yet'});
assert.deepEqual([text('zfsm-send-key'), ...keySaid(), text('zfsm-send-servers')], ['', 'This server has its key.', false, 'No servers or hosts yet'], 'a key made says so, as its button goes');

// The list as zfsmReplicaServersHtml makes it, for a server and a host; ip answers as Unraid's does.
const bin = fs.mkdtempSync(path.join(os.tmpdir(), 'zfsm-send-bin-'));
process.on('exit', () => fs.rmSync(bin, {recursive: true, force: true}));
fs.writeFileSync(path.join(bin, 'ip'), '#!/bin/sh\necho "$3 dev br0 src 10.0.20.5 uid 0"\n', {mode: 0o755});
const nas = {name: 'nas', host: '10.0.20.11', port: 2222, key: 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIHwdIausNEPnAJgtomzVsSoe8NyNhe7L/745s7iIuKjF'};
const rows = (...remotes) => '<table>' + remotes.map(remote => execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; $remote = json_decode($argv[2], true);'
  + 'echo zfsmReplicaRowHtml($remote, isset($remote["user"]) ? "hosts" : "remotes", array("public" => "ssh-ed25519 AAAA zfs.master@tower", "name" => "tower"));',
  path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify(remote)], {encoding: 'utf8', env: {...process.env, ZFSM_TEST_BIN_DIR: bin}})).join('') + '</table>';
const boxHost = {...nas, name: 'box', host: '10.0.20.21', user: 'backup'};
const both = rows(nas, boxHost), nasAlone = rows(nas);
$('#zfsm-send-servers').html(both);
const press = (name, value) => $('#zfsm-send-servers button').filter((i, button) => button.dataset.name === name && button.value === value).get(0);
const names = () => [...new Set($('#zfsm-send-servers button[data-name]').get().map(button => button.dataset.name))];
const testCell = name => press(name, 'Test').closest('tr').querySelector('.zfsm-send-test');
const lineOpen = name => [!press(name, 'Key Line').closest('tbody').querySelector('.zfsm-send-line').hidden, press(name, 'Key Line').getAttribute('aria-expanded')];

// Key Line shows its own row's line, and hides it again.
assert.deepEqual([lineOpen('nas'), lineOpen('box')], [[false, 'false'], [false, 'false']], 'each line starts hidden');
assert.equal(press('nas', 'Key Line').getAttribute('onclick'), 'zfsmSendLine(this)');
window.zfsmSendLine(press('nas', 'Key Line'));
assert.deepEqual([lineOpen('nas'), lineOpen('box')], [[true, 'true'], [false, 'false']], 'Key Line shows that server\'s alone');
window.zfsmSendLine(press('nas', 'Key Line'));
assert.deepEqual(lineOpen('nas'), [false, 'false'], 'and hides it again');

// A key made in a damaged one's place: the line each server and host has is the old key's.
window.zfsmSendKey();
posts.pop().done({key_html: '', servers_html: both});
assert.deepEqual([...keySaid(), lineOpen('nas'), lineOpen('box')], ['This server has its key. Each server and host needs its line, shown below.', false, [true, 'true'], [true, 'true']], 'a new key shows each line to add');
$('#zfsm-send-servers').html(both);

// ZFSMAdmin.php's catch-all answers {succeeded: {}, failed: {request: why}}, with no error field.
assert.equal(press('nas', 'Test').getAttribute('onclick'), 'zfsmSendTest(this)');
window.zfsmSendTest(press('nas', 'Test'));
assert.equal(testCell('nas').textContent, 'Asking…');
window.zfsmSendTest(press('nas', 'Test'));
assert.equal(posts.length, 1, 'a second press while it asks sends nothing');
posts.pop().done({succeeded: {}, failed: {request: 'ssh timed out'}});
assert.deepEqual([testCell('nas').textContent, testCell('nas').querySelector('i').className, lineOpen('nas')[0]], [' Test failedssh timed out', 'fa fa-times zfsm-send-bad', false],
  'a backend failure shows as one, not as ready, and opens no line');
window.zfsmSendTest(press('nas', 'Test'));
const tested = posts.pop();
assert.deepEqual({...tested.data}, {cmd: 'replicatest', name: 'nas', list: 'remotes'}, 'Test names the list the server is in');
tested.done({said: 'Ready: copies go into backup/My Replicas/tower'});
assert.deepEqual([testCell('nas').textContent, testCell('nas').querySelector('i').className], [' ReadyCopies go into backup/My Replicas/tower', 'fa fa-check zfsm-send-good']);
window.zfsmSendTest(press('nas', 'Test'));
const refusedTest = posts.pop();
$('#zfsm-send-servers').html(both);
refusedTest.done({error: 'nas does not accept this server\'s key: copy the line', refused: true});
assert.deepEqual([testCell('nas').textContent, lineOpen('nas')[0], lineOpen('box')[0]], [' Test failednas does not accept this server\'s key: copy the line', true, false], 'a refused key opens that server\'s line, in the list as redrawn while Test ran too');

// Add waits for the match box, then sends the address, port and key read, with the fingerprint shown.
$('#zfsm-send-name').val('nas');
$('#zfsm-send-host').val('10.0.20.11');
$('#zfsm-send-port').val('2222');
window.zfsmSendScan();
const scan = posts.pop();
assert.deepEqual([scan.data.cmd, scan.data.host, scan.data.port, $('#user-field').prop('hidden')], ['replicascan', '10.0.20.11', '2222', true], 'a server has no user to give');
scan.done({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});
const add = $('#zfsm-send-found input[type=button]');
assert.equal(add.prop('disabled'), true, 'Add waits for the match box');
$('#zfsm-send-found input[type=checkbox]').prop('checked', true).trigger('change');
add.trigger('click');
assert.deepEqual([add.prop('disabled'), $('#zfsm-send-found input[type=checkbox]').prop('disabled')], [true, true], 'Add and its box are off while it runs');
// Copied out of jsdom's realm: strict deepEqual compares prototypes too.
const refused = posts.pop();
assert.deepEqual({...refused.data}, {cmd: 'replicaadd', name: 'nas', user: 'root', server: '', folder_server: '', list: 'remotes', host: '10.0.20.11', port: '2222', key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});

// A refused Add says why beside the host key read and keeps its Add: a name put right goes without another read.
refused.done({error: 'nas is already a server here; remove it first to change it'});
const box = $('#zfsm-send-found input[type=checkbox]');
assert.deepEqual([add.prop('disabled'), box.prop('disabled'), box.prop('checked')], [false, false, true], 'Add and its ticked box are back on');
assert.equal(text('zfsm-send-found'), '10.0.20.11 answered with this host keySHA256:abcCompare it with This Server\'s Host Key in that server\'s Settings. The keys are the same'
  + 'nas is already a server here; remove it first to change it', 'the reason shows after the host key read');
$('#zfsm-send-name').val('nas2');
add.trigger('click');
assert.equal(text('zfsm-send-found').includes('already a server'), false, 'the reason goes when Add runs again');
const again = posts.pop();
assert.deepEqual({...again.data}, {cmd: 'replicaadd', name: 'nas2', user: 'root', server: '', folder_server: '', list: 'remotes', host: '10.0.20.11', port: '2222', key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'}, 'the same host key goes with the new name');
window.zfsmSendRemove('nas', 'remotes');
posts.pop().done({error: 'Could not save remotes.json'});
again.done({servers_html: rows(nas, {...nas, name: 'nas2'}), server_options: '<option value="nas">nas</option><option value="nas2">nas2</option>', folder_options: '<option value="box" data-host>box</option>'});
assert.deepEqual([text('zfsm-send-found'), $('#zfsm-send-name').val(), $('#zfsm-send-host').val(), names()], ['', '', '', ['nas', 'nas2']], 'an Add that worked lists the server and clears the read and its fields');
assert.equal(text('zfsm-send-servers-status'), '', 'and takes the last refused Remove\'s reason away');
assert.deepEqual([lineOpen('nas')[0], lineOpen('nas2')[0]], [false, true], 'and opens its line, the next step, alone');
const serverChoice = () => [[...$('#zfsm-copysched-server option').map((i, option) => option.value + ':' + option.textContent)], $('#zfsm-copysched-server').val()];
assert.deepEqual(serverChoice(), [[':This server', 'nas:nas', 'nas2:nas2'], ''], 'and Server offers it, This server still chosen');
const folderChoice = () => [[...$('#zfsm-foldersched-server option').map((i, option) => option.value + ':' + option.textContent)], $('#zfsm-foldersched-server').val()];
assert.deepEqual(folderChoice(), [[':This server', 'box:box'], ''], 'folder copies\' Server offers the hosts alone');

// A scan's answer for an address changed since is dropped: nothing to add for the old one.
window.zfsmSendScan();
const stale = posts.pop();
$('#zfsm-send-host').val('10.0.20.12').trigger('input');
stale.done({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});
assert.equal($('#zfsm-send-found input').length, 0, 'no Add for the old address');
window.zfsmSendAdd();
assert.equal(posts.length, 0, 'and nothing to send');

window.zfsmSendScan();
posts.pop().done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.equal(text('zfsm-send-found'), 'Unknown or missing command', 'a failed scan says why, with nothing to add');

// An Add answer that arrives after a newer read leaves that read, its Add and its address alone; the list still updates.
$('#zfsm-send-name').val('nas');
$('#zfsm-send-host').val('10.0.20.11').trigger('input');
window.zfsmSendScan();
posts.pop().done({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});
$('#zfsm-send-found input[type=checkbox]').prop('checked', true).trigger('change');
$('#zfsm-send-found input[type=button]').trigger('click');
const late = posts.pop();
$('#zfsm-send-host').val('10.0.20.12').trigger('input');
window.zfsmSendScan();
posts.pop().done({key: 'ssh-ed25519 BBBB', fingerprint: 'SHA256:def'});
late.done({servers_html: rows(nas), server_options: '<option value="nas">nas</option><option value="nas2">nas2</option>', folder_options: '<option value="box" data-host>box</option>'});
assert.deepEqual([$('#zfsm-send-found input[type=button]').length, $('#zfsm-send-host').val(), names()], [1, '10.0.20.12', ['nas']], 'the newer read keeps its Add and address');

// A Remove sends what Server has chosen, and its answer redraws Server's options with that choice kept.
$('#zfsm-copysched-server').val('nas2');
window.zfsmSendRemove('nas', 'remotes');
const removed = posts.pop();
assert.deepEqual({...removed.data}, {cmd: 'replicaremove', name: 'nas', list: 'remotes', server: 'nas2', folder_server: ''});
removed.done({servers_html: rows({...nas, name: 'nas2'}), server_options: '<option value="nas2" selected>nas2</option>', folder_options: '<option value="box" data-host>box</option>'});
assert.deepEqual([names(), serverChoice()], [['nas2'], [[':This server', 'nas2:nas2'], 'nas2']], 'the removed server goes from Server, and nas2 stays chosen');
window.zfsmSendRemove('nas2', 'remotes');
posts.pop().done({error: 'Could not save /boot/config/plugins/zfs.master/ssh/remotes.json'});
assert.deepEqual([text('zfsm-send-servers-status'), serverChoice()], ['Could not save /boot/config/plugins/zfs.master/ssh/remotes.json', [[':This server', 'nas2:nas2'], 'nas2']], 'a refused Remove leaves Server as it was');
// A ZFS host chosen in Server, then removed: Server keeps it, a host no longer, and Copy Keeps goes, as Save sends none for it.
const keepsShown = () => window.document.getElementById('zfsm-copysched-copy-keeps').closest('dd').style.display;
$('#zfsm-copysched-server').append('<option value="box" data-host>box</option>').val('box').trigger('change');
assert.equal(keepsShown(), '', 'a ZFS host chosen shows Copy Keeps');
$('#zfsm-foldersched-server').val('box');
window.zfsmSendRemove('box', 'hosts');
const unhosted = posts.pop();
assert.deepEqual([unhosted.data.server, unhosted.data.folder_server], ['box', 'box'], 'Remove sends what each Server has chosen');
unhosted.done({servers_html: rows({...nas, name: 'nas2'}), server_options: '<option value="nas2">nas2</option><option value="box" selected>box</option>', folder_options: '<option value="box" selected>box</option>'});
assert.deepEqual([serverChoice()[1], keepsShown(), folderChoice()], ['box', 'none', [[':This server', 'box:box'], 'box']], 'its Remove keeps box chosen in each and hides Copy Keeps');
$('#zfsm-foldersched-server').val('');
$('#zfsm-copysched-server').html('<option value="" selected>This server</option><option value="nas">nas</option>');

// A host: its user shows, a kind changed after a read needs the host key read again, and Add, Test and Remove name the hosts list.
$('#zfsm-send-name').val('box');
$('#zfsm-send-host').val('10.0.20.21').trigger('input');
window.zfsmSendScan();
posts.pop().done({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});
$('#zfsm-send-list').val('hosts').trigger('change');
assert.deepEqual([$('#zfsm-send-found').children().length, $('#user-field').prop('hidden')], [0, false], 'choosing Host (SSH) drops the server\'s read and shows the user');
$('#zfsm-send-user').val('backup');
window.zfsmSendScan();
const hostScan = posts.pop();
assert.equal(hostScan.data.list, 'hosts');
hostScan.done({key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'});
assert.equal(text('zfsm-send-found'), '10.0.20.21 answered with this host keySHA256:abcOn that host, run ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub and compare. The keys are the same', 'the host\'s key is compared with its own');
$('#zfsm-send-found input[type=checkbox]').prop('checked', true).trigger('change');
$('#zfsm-send-found input[type=button]').trigger('click');
const hostAdd = posts.pop();
assert.deepEqual({...hostAdd.data}, {cmd: 'replicaadd', name: 'box', user: 'backup', server: '', folder_server: '', list: 'hosts', host: '10.0.20.21', port: '2222', key: 'ssh-ed25519 AAAA', fingerprint: 'SHA256:abc'}, 'Add sends the host\'s user');
hostAdd.done({servers_html: both, server_options: '<option value="nas">nas</option>', folder_options: '<option value="box" data-host>box</option>'});
assert.deepEqual([names(), text('zfsm-send-found'), lineOpen('box')[0]], [['nas', 'box'], '', true], 'the list redraws, the host\'s line open');
assert.deepEqual(folderChoice(), [[':This server', 'box:box'], ''], 'and folder copies\' Server offers the host added');
window.zfsmSendTest(press('box', 'Test'));
const hostTest = posts.pop();
assert.deepEqual({...hostTest.data}, {cmd: 'replicatest', name: 'box', list: 'hosts'});
hostTest.done({said: 'Ready: OpenZFS 2.2.6, as backup through sudo'});
assert.equal(testCell('box').textContent, ' ReadyOpenZFS 2.2.6, as backup through sudo', 'a host\'s Test says how zfs runs there');
window.zfsmSendRemove('box', 'hosts');
const hostRemove = posts.pop();
assert.equal(hostRemove.data.list, 'hosts');
hostRemove.done({error: 'Could not save /boot/config/plugins/zfs.master/ssh/hosts.json'});
assert.deepEqual([text('zfsm-send-servers-status'), names()], ['Could not save /boot/config/plugins/zfs.master/ssh/hosts.json', ['nas', 'box']], 'a refused Remove says why under the list');
$('#zfsm-send-list').val('remotes').trigger('change');
$('#zfsm-copysched-server').html('<option value="" selected>This server</option><option value="nas">nas</option>');

// Accept Replicas Into: empty asks nothing; each answer shows what is wrong with the dataset typed.
assert.equal(posts.length, 0, 'an empty setting is not checked on load');
const accept = value => {
  $('input[name="replica_accept"]').val(value).trigger('change');
  return posts.pop();
};
const check = accept('backup/replicas');
assert.deepEqual([check.data.cmd, check.data.dataset], ['validateaccept', 'backup/replicas']);
check.done({valid: true, missing: true});
assert.equal(text('zfsm-replica-accept-warning'), 'This dataset does not exist, so nothing is accepted: create it first (Main, Create Dataset).');
accept('backup/replicas').done({valid: true, missing: false});
assert.equal(text('zfsm-replica-accept-warning'), '', 'a dataset that exists has no warning');
accept('backup/replicas').done({valid: true, missing: null});
assert.equal(text('zfsm-replica-accept-warning'), 'Whether this dataset exists could not be read.');
accept('backup').done({valid: false, missing: null});
assert.equal(text('zfsm-replica-accept-warning'), 'Not a dataset inside a pool, so nothing is accepted.');
accept('backup/replicas').done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.equal(text('zfsm-replica-accept-warning'), 'This dataset could not be checked: Unknown or missing command', 'a failed check says so');
$('input[name="replica_accept"]').val('').trigger('change');
assert.deepEqual([posts.length, text('zfsm-replica-accept-warning')], [0, ''], 'emptied, it asks nothing and warns of nothing');
// An answer for a value changed since is dropped.
const older = accept('backup/old');
accept('backup/replicas').done({valid: true, missing: false});
older.done({valid: true, missing: true});
assert.equal(text('zfsm-replica-accept-warning'), '', 'the older answer does not replace the newer one');

// Keep Replicas, asked as it is typed (input, not change, which waits for the field to lose the focus, often to Apply itself): Apply waits while it asks;
// what the server can't read is said, and refuses Apply until the field changes; a failed check lets Apply go; empty asks nothing.
const keepIn = $('input[name="replica_keep"]')[0];
const keepAsk = value => {
  $(keepIn).val(value).trigger('input');
  return posts.pop();
};
const unread = '"7d 7d" is not read, so all stay: give a number up to 9999';
const keepCheck = keepAsk('7d 7d');
assert.deepEqual([keepCheck.data.cmd, keepCheck.data.keep], ['validatekeep', '7d 7d']);
assert.equal(keepIn.validationMessage, 'Checking what this keeps', 'Apply waits while it asks');
keepCheck.done({warning: unread});
assert.deepEqual([text('zfsm-replica-keep-warning'), keepIn.validationMessage], [unread, unread], 'what the server can\'t read is said, and refuses Apply');
keepAsk('7d').done({warning: ''});
assert.deepEqual([text('zfsm-replica-keep-warning'), keepIn.validity.valid], ['', true], 'what it reads clears both');
keepAsk('7d 7d').done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.deepEqual([text('zfsm-replica-keep-warning'), keepIn.validity.valid], ['This could not be checked: Unknown or missing command', true], 'a failed check says so, and Apply still goes');
const keepOlder = keepAsk('7d 7d');
keepAsk('7d').done({warning: ''});
keepOlder.done({warning: unread});
assert.deepEqual([text('zfsm-replica-keep-warning'), keepIn.validity.valid], ['', true], 'the older answer does not replace the newer one');
keepAsk('3x').done({warning: unread});
$(keepIn).val(' ').trigger('input');
assert.deepEqual([posts.length, text('zfsm-replica-keep-warning'), keepIn.validity.valid], [0, '', true], 'emptied, it asks nothing and refuses nothing');

// Apply sends Keep Replicas twice, as it stands then: an older version's Apply posts only replica_keep, so replica_keep_rules stays as sent here.
const keepRules = $('input[name="replica_keep_rules"]')[0];
const apply = value => {
  $(keepIn).val(value);
  keepIn.form.dispatchEvent(new window.Event('submit', {cancelable: true}));
  return keepRules.value;
};
assert.deepEqual([apply('7d 4w'), apply('10'), apply('')], ['7d 4w', '10', ''], 'each Apply sends the field as typed in both, emptied too');
assert.equal(posts.length, 0, 'Apply asks nothing more');

// Snapshots Pattern, Prefix and Time, asked as each changes: a name ZFS refuses is said, and refuses Apply on Pattern and Prefix; an answer that takes one, or a check that fails, lets Apply go.
const patternIn = $('input[name="snap_pattern"]')[0];
const prefixIn = $('input[name="snap_prefix"]')[0];
const nameAsk = (field, value) => {
  $(field).val(value).trigger(field.tagName === 'SELECT' ? 'change' : 'input');
  return posts.pop();
};
const nameShown = () => [text('zfsm-snap-name-warning'), patternIn.validationMessage, prefixIn.validationMessage];
const untaken = 'Snapshots Pattern and Prefix in Settings give new snapshots a name ZFS refuses, such as @auto-2026/11';
const nameCheck = nameAsk(patternIn, 'Y/m');
assert.deepEqual({...nameCheck.data}, {cmd: 'validatesnapname', pattern: 'Y/m', prefix: 'auto-', utc: '1'});
const checking = 'Checking the names these give';
assert.deepEqual(nameShown(), ['', checking, checking], 'Apply waits on both fields while it asks');
nameCheck.done({warning: untaken});
assert.deepEqual(nameShown(), [untaken, untaken, untaken], 'a name ZFS refuses is said, and refuses Apply on both fields');
nameAsk(prefixIn, 'auto').done({warning: ''});
assert.deepEqual(nameShown(), ['', '', ''], 'one it takes clears them');
const utcCheck = nameAsk($('select[name="snap_utc"]')[0], '0');
assert.ok(utcCheck, 'Snapshot Time asks too');
assert.deepEqual({...utcCheck.data}, {cmd: 'validatesnapname', pattern: 'Y/m', prefix: 'auto', utc: '0'});
nameAsk(patternIn, 'Y/m').done({warning: untaken});
nameAsk(patternIn, 'Y/m/').done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.deepEqual(nameShown(), ['This could not be checked: Unknown or missing command', '', ''], 'a failed check after a refusal says so, and Apply goes again');
const nameOlder = nameAsk(patternIn, 'Y/m');
nameAsk(prefixIn, 'x').done({warning: ''});
nameOlder.done({warning: untaken});
assert.deepEqual(nameShown(), ['', '', ''], 'an answer asked before another field changed does not replace the newer one');

// Keep Replicas, its tag as the page writes it: the browser refuses Apply on what is no number or periods, at once; the server check above
// catches the rest. Every value the server reads gets through (php on PATH runs zfsmKeepParse).
const form = window.document.createElement('form');
form.innerHTML = page.replace(/<\?=.*?\?>/g, '').match(/<input [^>]*name="replica_keep"[^>]*>/)[0];
const keep = form.querySelector('input');
const keeps = ['', '0', '12', '9999', '24 7d 4w 12m', '1H,2y', ' 3 ', ',7d', '7d,,4w', '1O', '-5', '2.5', '3 days', '7x', 'd', '7d\u00a04w', '\u00a0'];
const browser = keeps.map(value => { keep.value = value; return form.checkValidity(); });
assert.deepEqual(browser, [true, true, true, true, true, true, true, true, true, false, false, false, false, false, false, false, false], 'Keep Replicas takes numbers and periods');
const server = JSON.parse(execFileSync('php', ['-n', '-r', 'require $argv[1]; echo json_encode(array_map(function($v) { return zfsmKeepParse($v) !== null; }, json_decode($argv[2])));',
  path.join(__dirname, '../zfs.master/include/ZFSMKeepRules.php'), JSON.stringify(keeps)], {encoding: 'utf8'}));
assert.deepEqual(keeps.filter((value, i) => server[i] && !browser[i]), [], 'the browser lets through every value the server reads');

// Schedules: Remove asks for the schedule by its id; a refusal says why and keeps the list, and the list it answers replaces it.
window.zfsmScheduleRemove('0a1b2c3d');
const remove = posts.pop();
assert.deepEqual([remove.data.cmd, remove.data.id, Object.keys(remove.data).length], ['scheduleremove', '0a1b2c3d', 2]);
remove.done({error: 'No such schedule; it may have been removed already'});
assert.deepEqual([text('zfsm-schedules-status'), text('zfsm-schedules')], ['No such schedule; it may have been removed already', 'tank/data to backup/data'], 'a refusal says why and keeps the list');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.deepEqual([text('zfsm-schedules-status'), text('zfsm-schedules')], ['Unknown or missing command', 'tank/data to backup/data'], 'as does a backend failure');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({schedules_html: 'None yet'});
assert.deepEqual([text('zfsm-schedules-status'), text('zfsm-schedules')], ['', 'None yet'], 'a removal shows the list it answers, and clears the last refusal');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({said: 'Copy Every Dataset to a Folder can\'t copy tank/a and below', schedules_html: 'tank/b to backup/b'});
assert.deepEqual([text('zfsm-schedules-status'), window.document.getElementById('zfsm-schedules-status').style.color, text('zfsm-schedules')],
  ['Copy Every Dataset to a Folder can\'t copy tank/a and below', '', 'tank/b to backup/b'], 'one with a note shows it, not as an error, and the list');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({error: 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (x)', schedules_html: 'tank/a to backup/a'});
assert.deepEqual([text('zfsm-schedules-status'), text('zfsm-schedules')], ['The schedules were saved, but Unraid\'s crontab could not be rebuilt (x)', 'tank/a to backup/a'], 'one saved whose crontab was not rebuilt says so, and shows the list it saved');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({said: 'A note', error: 'No crontab', schedules_html: 'None yet'});
assert.deepEqual([text('zfsm-schedules-status'), window.document.getElementById('zfsm-schedules-status').style.color], ['A note. No crontab', 'rgb(226, 40, 40)'], 'its note too, as an error');

// Focus a browser takes from the Remove it turns off comes back after a refusal; after a removal it goes to the Remove of the row now in
// its place, else of the last row; focus outside the list, or moved while it waits, stays. Rows as the list's: Edit, then Remove.
const removeRows = names => '<table>' + names.map(name => '<tbody><tr><td><button type="button" value="Edit" data-row="' + name + ' keep"></button>'
  + '<button type="button" value="Remove" data-row="' + name + '"></button></td></tr></tbody>').join('') + '</table>';
const focusedRow = () => window.document.activeElement.dataset.row;
const removeButton = which => $('#zfsm-schedules button[value=Remove]').get(which);
// As Chrome does to a focused button it turns off; jsdom 30 does not, which would let the check after it pass with no code at all.
const dropFocus = button => {
  button.blur();
  assert.equal(window.document.activeElement, window.document.body, 'a button turned off while it waits has lost focus');
};
$('#zfsm-schedules').html(removeRows(['a', 'b', 'c']));
removeButton(1).focus();
window.zfsmScheduleRemove('0a1b2c3d');
dropFocus(removeButton(1));
posts.pop().done({error: 'No such schedule'});
assert.equal(focusedRow(), 'b', 'a refusal leaves focus on the Remove pressed');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({schedules_html: removeRows(['a', 'c'])});
assert.equal(focusedRow(), 'c', 'a removal moves it to the Remove of the row now in its place');
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({schedules_html: removeRows(['a'])});
assert.equal(focusedRow(), 'a', 'and the last row\'s removal to the row before it');
$('#zfsm-schedules').html(removeRows(['a', 'b']));
removeButton(0).focus();
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({schedules_html: '<table><tbody><tr><td><button type="button" value="Run Now" data-row="every run"></button><button type="button" value="Edit" data-row="every edit"></button></td></tr></tbody></table>'});
assert.equal(focusedRow(), 'every run', 'to the first button of a row with no Remove, as Every Dataset\'s');
$('#zfsm-schedules').html(removeRows(['a']));
removeButton(0).focus();
window.zfsmScheduleRemove('0a1b2c3d');
posts.pop().done({schedules_html: 'None yet'});
assert.equal(window.document.activeElement, window.document.body, 'with no row left, nothing takes it');
const elsewhere = window.document.getElementById('zfsm-copysched-keep');
elsewhere.focus();
window.zfsmScheduleRemove('0a1b2c3d');
elsewhere.blur();
posts.pop().done({schedules_html: removeRows(['a'])});
assert.equal(window.document.activeElement, window.document.body, 'focus outside the list is not brought back');
removeButton(0).focus();
window.zfsmScheduleRemove('0a1b2c3d');
elsewhere.focus();
posts.pop().done({schedules_html: removeRows(['b'])});
assert.equal(window.document.activeElement, elsewhere, 'and focus moved while it waits stays where it went');
removeButton(0).focus();
window.zfsmScheduleRemove('0a1b2c3d');
elsewhere.focus();
posts.pop().done({error: 'No such schedule'});
assert.equal(window.document.activeElement, elsewhere, 'after a refusal too');

// Snapshot Every Dataset: Off shows only its own row, Every hour adds Keep, Leave Out and Note, On days Days and Starts At too, Custom (cron) Cron Line
// in place of those two; each row with its name.
const shown = () => ['zfsm-snapsched-days', 'zfsm-snapsched-time', 'zfsm-snapsched-keep', 'zfsm-snapsched-leave-out', 'zfsm-snapsched-note', 'zfsm-snapsched-cron'].map(id => {
  const dd = window.document.getElementById(id).closest('dd');
  return [dd.style.display, dd.previousElementSibling.style.display].join('/');
});
assert.deepEqual(shown(), ['none/none', 'none/none', 'none/none', 'none/none', 'none/none', 'none/none'], 'Off on load shows none of its other rows');
$('#zfsm-snapsched-every').val('days').trigger('change');
assert.deepEqual(shown(), ['/', '/', '/', '/', '/', 'none/none'], 'On days shows all but Cron Line');
$('#zfsm-snapsched-every').val('hourly').trigger('change');
assert.deepEqual(shown(), ['none/none', 'none/none', '/', '/', '/', 'none/none'], 'Every hour shows Keep, Leave Out and Note only');
$('#zfsm-snapsched-every').val('cron').trigger('change');
assert.deepEqual(shown(), ['none/none', 'none/none', '/', '/', '/', '/'], 'Custom (cron) shows Cron Line, Keep, Leave Out and Note');
$('#zfsm-snapsched-cron').val('*/15 * * * *');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
const cron = posts.pop();
assert.deepEqual({...cron.data}, {cmd: 'schedulesnapshots', every: 'cron', time: '*/15 * * * *', days: '1,0', keep: '3', leave_out: '', note: ''}, 'its Save sends the Cron Line as the time');
cron.done({said: 'Saved', schedules_html: '<span>Snapshot Every Dataset</span>'});
$('#zfsm-snapsched-every').val('start').trigger('change');
assert.deepEqual(shown(), ['none/none', 'none/none', '/', '/', '/', 'none/none'], 'When the array starts shows Keep, Leave Out and Note only');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
const start = posts.pop();
assert.deepEqual({...start.data}, {cmd: 'schedulesnapshots', every: 'start', time: '04:00', days: '1,0', keep: '3', leave_out: '', note: ''}, 'its Save sends When the array starts');
start.done({said: 'Saved', schedules_html: '<span>Snapshot Every Dataset</span>'});
// Monthly, in each of the three: Day and Starts At, sent as the cron line of that day and time; with no time, as one Save refuses for it.
for (const [prefix, cmd] of [['zfsm-snapsched', 'schedulesnapshots'], ['zfsm-copysched', 'schedulecopies'], ['zfsm-foldersched', 'schedulefolders']]) {
  const field = id => window.document.getElementById(prefix + id);
  const [was, at] = [field('-every').value, field('-time').value];
  const row = () => ['-days', '-date', '-time', '-cron'].filter(id => field(id).closest('dd').style.display !== 'none');
  $(field('-every')).val('days').trigger('change');
  assert.deepEqual(row(), ['-days', '-time'], prefix + ': On days has no Day');
  $(field('-every')).val('monthly').trigger('change');
  assert.deepEqual([row(), field('-date').closest('dd').previousElementSibling.style.display], [['-date', '-time'], ''], prefix + ': Monthly shows Day and Starts At');
  field('-date').value = '28';
  field('-time').value = '04:05';
  window.zfsmEverySave(prefix, cmd);
  assert.deepEqual([posts.at(-1).data.cmd, posts.at(-1).data.every, posts.at(-1).data.time], [cmd, 'cron', '5 4 28 * *'], prefix + ': its Save sends the line');
  posts.pop().done({said: 'Saved'});
  field('-time').value = '';
  window.zfsmEverySave(prefix, cmd);
  assert.deepEqual([posts.at(-1).data.every, posts.at(-1).data.time, posts.at(-1).data.days], ['days', '', '0'], prefix + ': with no time, one that is refused for it');
  posts.pop().done({said: 'Saved'});
  field('-time').value = at;
  $(field('-every')).val(was).trigger('change');
}
const color = () => window.document.getElementById('zfsm-snapsched-status').style.color;
// Save sends what the rows say, the ticked days in their order; it is off while it saves, and the answer's list replaces Settings'.
$('#zfsm-snapsched-every').val('days').trigger('change');
$('#zfsm-snapsched-note').val(' Hourly auto ');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
const snapshots = posts.pop();
assert.deepEqual({...snapshots.data}, {cmd: 'schedulesnapshots', every: 'days', time: '04:00', days: '1,0', keep: '3', leave_out: '', note: ' Hourly auto '},
  'the note is sent as typed, and an empty Leave Out is sent, so Save clears it');
assert.deepEqual([$('#zfsm-snapsched-save').prop('disabled'), text('zfsm-snapsched-status')], [true, 'Saving…'], 'Save is off while it saves');
snapshots.done({said: 'Saved: a snapshot of each of 5 dataset(s)', schedules_html: '<span>Snapshot Every Dataset</span>'});
assert.deepEqual([$('#zfsm-snapsched-save').prop('disabled'), text('zfsm-snapsched-status'), color(), text('zfsm-schedules')],
  [false, 'Saved: a snapshot of each of 5 dataset(s)', '', 'Snapshot Every Dataset'], 'saved: says what, and the list shows it');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
posts.pop().done({error: 'Nothing was saved: tick at least one day'});
assert.deepEqual([$('#zfsm-snapsched-save').prop('disabled'), text('zfsm-snapsched-status'), color(), text('zfsm-schedules')],
  [false, 'Nothing was saved: tick at least one day', 'rgb(226, 40, 40)', 'Snapshot Every Dataset'], 'a refusal says why in red and keeps the list');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
posts.pop().done({said: 'Saved: x', error: 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (y)', schedules_html: 'z'});
assert.deepEqual([text('zfsm-snapsched-status'), color(), text('zfsm-schedules')],
  ['Saved: x. The schedules were saved, but Unraid\'s crontab could not be rebuilt (y)', 'rgb(226, 40, 40)', 'z'], 'saved with a crontab that was not rebuilt: both, in red');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
posts.pop().done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
assert.deepEqual([$('#zfsm-snapsched-save').prop('disabled'), text('zfsm-snapsched-status'), text('zfsm-schedules')], [false, 'Unknown or missing command', 'z'], 'as does a backend failure');

// Replicate Every Dataset: its own rows by its prefix, Copy Under with Keep; on load as saved (Every hour), and Save sends Copy Under too.
const copyShown = () => ['zfsm-copysched-server', 'zfsm-copysched-under', 'zfsm-copysched-days', 'zfsm-copysched-time', 'zfsm-copysched-keep', 'zfsm-copysched-copy-keeps', 'zfsm-copysched-leave-out', 'zfsm-copysched-cron'].map(id => window.document.getElementById(id).closest('dd').style.display);
assert.deepEqual(copyShown(), ['', '', 'none', 'none', '', '', '', 'none'], 'Every hour on load shows Server, Copy Under, Keep, Copy Keeps and Leave Out only');
$('#zfsm-copysched-every').val('off').trigger('change');
assert.deepEqual(copyShown(), ['none', 'none', 'none', 'none', 'none', 'none', 'none', 'none'], 'Off shows none of its other rows');
assert.deepEqual(shown(), ['/', '/', '/', '/', '/', 'none/none'], 'and leaves Snapshot Every Dataset\'s rows as they were');
$('#zfsm-copysched-every').val('days').trigger('change');
$('#zfsm-schedules').html('<span>tank/a to backup/a<button type="button" id="zfsm-row-remove"></button></span>');
$('#zfsm-copysched-save').get(0).focus();
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
dropFocus($('#zfsm-copysched-save').get(0));
const copies = posts.pop();
assert.deepEqual([$('#zfsm-row-remove').prop('disabled'), $('#zfsm-snapsched-save').prop('disabled')], [true, true], 'the list\'s buttons and the other Save are off while it saves: its answer redraws the list');
assert.deepEqual({...copies.data}, {cmd: 'schedulecopies', every: 'days', time: '02:30', days: '3', keep: '7d', under: 'backup', server: '', copy_keeps: ' 30D ', leave_out: ' appdata, backup_* ', sends: ''});
assert.deepEqual([$('#zfsm-copysched-save').prop('disabled'), text('zfsm-copysched-status'), text('zfsm-snapsched-status')], [true, 'Saving…', 'Unknown or missing command'], 'its Save and answer are its own');
copies.done({said: 'Saved: a copy of each of 4 dataset(s) under backup', schedules_html: 'w'});
assert.equal(window.document.activeElement.id, 'zfsm-copysched-save', 'its answer gives focus back to its Save, which a browser takes from a button it turns off');
assert.deepEqual([$('#zfsm-copysched-save').prop('disabled'), $('#zfsm-snapsched-save').prop('disabled'), text('zfsm-copysched-status'), text('zfsm-schedules')], [false, false, 'Saved: a copy of each of 4 dataset(s) under backup', 'w']);
// Sends: the newest takes no snapshot, so has none to keep in the source; an empty Copy Keeps then keeps all; Off hides it.
const sendsRows = value => {
  $('#zfsm-copysched-sends').val(value).trigger('change');
  return [...['sends', 'keep', 'copy-keeps'].map(row => window.document.getElementById('zfsm-copysched-' + row).closest('dd').style.display), $('#zfsm-copysched-copy-keeps').attr('placeholder')];
};
assert.deepEqual(['all', 'newest', ''].map(sendsRows), [['', '', '', 'all'], ['', 'none', '', 'all'], ['', '', '', 'same as source']], 'each Sends shows the keeps it has, and what an empty one in the copy means');
$('#zfsm-copysched-sends').val('newest');
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
assert.equal(posts.pop().data.sends, 'newest', 'and Save sends it');
$('#zfsm-copysched-every').val('off').trigger('change');
assert.equal(window.document.getElementById('zfsm-copysched-sends').closest('dd').style.display, 'none', 'Off has no Sends');
$('#zfsm-copysched-sends').val('');
$('#zfsm-copysched-every').val('days').trigger('change');
// Copy Under offers this server's datasets, asked for the first time the field is used; none for another server.
const offered = () => { $('#zfsm-copysched-server').trigger('focus'); $('#zfsm-copysched-under').trigger('focus'); const list = window.document.getElementById($('#zfsm-copysched-under').attr('list')); return list && [...list.options].map(option => option.value); };
const quiet = posts.length;
assert.deepEqual([offered(), offered(), posts.slice(quiet).map(post => [post.url, post.data.cmd])], [null, null, [['/plugins/zfs.master/backend/ZFSMAdmin.php', 'datasetnames']]], 'asked for once');
posts.pop().done(JSON.stringify({names: ['tank', 'backup/My copies']}));
assert.deepEqual(offered(), ['tank', 'backup/My copies'], 'and offered');
$('#zfsm-copysched-server').val('nas');
assert.equal(offered(), null, 'not for a server');
$('#zfsm-copysched-server').val('');
assert.deepEqual(offered(), ['tank', 'backup/My copies'], 'This server again offers them');
// Folder opens Unraid's picker, not for a host.
const picked = [];
const post = window.$.post;
window.$.post = (url, data) => { picked.push(data.dir); return window.$.Deferred().promise(); };
$('#zfsm-foldersched-server').val('box');
$('#zfsm-foldersched-folder')[0].click();
assert.deepEqual(picked, [], 'no picker for a host');
$('#zfsm-foldersched-server').val('');
$('#zfsm-foldersched-folder')[0].click();
assert.deepEqual(picked, ['/mnt/'], 'for this server, its folders under /mnt');
window.$.post = post;
// Another server: Copy Keeps is hidden, and none is sent, as its Keep Replicas decides; This server shows it again.
$('#zfsm-copysched-server').val('nas').trigger('change');
assert.deepEqual(copyShown(), ['', '', '', '', '', 'none', '', 'none'], 'a server hides Copy Keeps, not Leave Out');
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
assert.deepEqual({...posts.pop().data}, {cmd: 'schedulecopies', every: 'days', time: '02:30', days: '3', keep: '7d', under: 'backup', server: 'nas', copy_keeps: '', leave_out: ' appdata, backup_* ', sends: ''},
  'Save sends the server, Leave Out and no Copy Keeps');
// A ZFS host, its option marked as zfsmReplicaServerOptions marks it: Copy Keeps shows and is sent, as this server keeps that copy.
$('#zfsm-copysched-server').append('<option value="box" data-host>box</option>').val('box').trigger('change');
assert.deepEqual(copyShown()[5], '', 'a ZFS host shows Copy Keeps');
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
const toHost = {...posts.pop().data};
assert.deepEqual([toHost.server, toHost.copy_keeps], ['box', ' 30D '], 'and its Save sends it');
$('#zfsm-copysched-server').val('').trigger('change');
assert.deepEqual(copyShown()[5], '', 'This server shows it again');
$('#zfsm-copysched-every').val('cron').trigger('change');
$('#zfsm-copysched-cron').val('5 3 1 * *');
assert.deepEqual(copyShown(), ['', '', 'none', 'none', '', '', '', ''], 'Custom (cron) shows Cron Line in place of Days and Starts At');
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
assert.deepEqual({...posts.pop().data}, {cmd: 'schedulecopies', every: 'cron', time: '5 3 1 * *', days: '3', keep: '7d', under: 'backup', server: '', copy_keeps: ' 30D ', leave_out: ' appdata, backup_* ', sends: ''},
  'and its Save sends the Cron Line as the time');
$('#zfsm-copysched-every').val('start').trigger('change');
assert.deepEqual(copyShown(), ['', '', 'none', 'none', '', '', '', 'none'], 'When the array starts shows Server, Copy Under, Keep, Copy Keeps and Leave Out only');
window.zfsmEverySave('zfsm-copysched', 'schedulecopies');
const onStart = posts.pop();
assert.equal(onStart.data.every, 'start', 'and its Save sends it');
// Its answer turns the Saves back on, which the tests of a repeat's Edit below expect.
onStart.done({said: 'Saved'});

// Copy Every Dataset to a Folder: Server, Folder, Copy and Leave Out with any repeat, Versions To Keep for Dated versions; Save sends the Folder as typed,
// Copy and Versions To Keep, its answer its own.
const folderShown = () => ['zfsm-foldersched-server', 'zfsm-foldersched-folder', 'zfsm-foldersched-copy', 'zfsm-foldersched-days', 'zfsm-foldersched-time', 'zfsm-foldersched-cron', 'zfsm-foldersched-keep',
  'zfsm-foldersched-leave-out'].map(id => window.document.getElementById(id).closest('dd').style.display);
assert.deepEqual(folderShown(), ['none', 'none', 'none', 'none', 'none', 'none', 'none', 'none'], 'Off on load shows none of its other rows');
$('#zfsm-foldersched-every').val('hourly').trigger('change');
assert.deepEqual(folderShown(), ['', '', '', 'none', 'none', 'none', 'none', ''], 'Every hour shows Server, Folder, Copy and Leave Out; a Mirror, no Versions To Keep');
$('#zfsm-foldersched-copy').val('versions').trigger('change');
assert.deepEqual(folderShown(), ['', '', '', 'none', 'none', 'none', '', ''], 'Dated versions shows Versions To Keep');
$('#zfsm-foldersched-every').val('days').trigger('change');
assert.deepEqual(folderShown(), ['', '', '', '', '', 'none', '', ''], 'On days shows Days and Starts At too');
window.zfsmEverySave('zfsm-foldersched', 'schedulefolders');
const folders = posts.pop();
assert.deepEqual({...folders.data}, {cmd: 'schedulefolders', every: 'days', time: '05:15', days: '2,4', copy: 'versions', keep: ' 7d ', folder: '/mnt/disk1/Cold Storage ', server: '', leave_out: ' appdata '},
  'its Save sends Folder, Copy, Versions To Keep and Leave Out');
assert.deepEqual([$('#zfsm-foldersched-save').prop('disabled'), $('#zfsm-snapsched-save').prop('disabled'), $('#zfsm-copysched-save').prop('disabled'), text('zfsm-foldersched-status'), text('zfsm-copysched-status')],
  [true, true, true, 'Saving…', 'Saved'], 'every Save is off while it saves, and its answer goes under its own');
folders.done({said: 'Saved: a mirror of each of 3 dataset(s) in /mnt/disk1/Cold Storage  every Tuesday and Thursday at 05:15', schedules_html: 'v'});
assert.deepEqual([$('#zfsm-foldersched-save').prop('disabled'), $('#zfsm-copysched-save').prop('disabled'), text('zfsm-foldersched-status'), text('zfsm-schedules')],
  [false, false, 'Saved: a mirror of each of 3 dataset(s) in /mnt/disk1/Cold Storage  every Tuesday and Thursday at 05:15', 'v'], 'saved: says what, and the list shows it');
window.zfsmEverySave('zfsm-snapsched', 'schedulesnapshots');
assert.equal($('#zfsm-foldersched-save').prop('disabled'), true, 'another Save turns it off too');
posts.pop().done({said: 'Saved'});
$('#zfsm-foldersched-copy').val('mirror').trigger('change');
$('#zfsm-foldersched-every').val('cron').trigger('change');
$('#zfsm-foldersched-cron').val('0 4 * * *');
assert.deepEqual(folderShown(), ['', '', '', 'none', 'none', '', 'none', ''], 'Custom (cron) shows Cron Line in place of Days and Starts At; a Mirror again, no Versions To Keep');
window.zfsmEverySave('zfsm-foldersched', 'schedulefolders');
assert.deepEqual([posts.at(-1).data.time, posts.at(-1).data.copy], ['0 4 * * *', 'mirror'], 'and its Save sends the Cron Line as the time, and Mirror');
posts.pop().done({error: 'Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup'});
assert.deepEqual([text('zfsm-foldersched-status'), window.document.getElementById('zfsm-foldersched-status').style.color], ['Nothing was saved: under Folder, name a folder under /mnt, such as /mnt/disk1/backup', 'rgb(226, 40, 40)'],
  'a refusal says why in red');
$('#zfsm-foldersched-server').val('box').trigger('change');
window.zfsmEverySave('zfsm-foldersched', 'schedulefolders');
assert.deepEqual([posts.at(-1).data.server, folderShown()], ['box', ['', '', '', 'none', 'none', '', 'none', '']], 'a host picked shows the same rows, and its Save sends it');
posts.pop().done({said: 'Saved'});
$('#zfsm-foldersched-every').val('off').trigger('change');
assert.deepEqual(folderShown(), ['none', 'none', 'none', 'none', 'none', 'none', 'none', 'none'], 'Off hides them again');
window.zfsmEverySave('zfsm-foldersched', 'schedulefolders');
assert.equal(posts.at(-1).data.every, 'off', 'and its Save sends Off');
posts.pop().done({said: 'Copy Every Dataset to a Folder is off; the copies it made stay'});


// A repeat's Edit from the buttons Settings' list makes (zfsmScheduleRepeatButton): what it opens with and sends, a refusal in it as text, a save,
// the crontab line under the list, focus after it closes, Esc, a click outside and Cancel before and while it saves, a copy on a server, and Cancel.
const dialogFiles = ['assets/sweetalert2.all.min.js', 'frontend/ZFSMDialogs.js', 'frontend/ZFSMImpact.js', 'frontend/ZFSMForm.js'];
const pageLoads = [...page.matchAll(/autov\('\/plugins\/zfs\.master\/((?:assets|frontend)\/[\w.]+\.js)'\)/g)].map(match => match[1]);
assert.deepEqual(pageLoads.filter(file => dialogFiles.includes(file)), dialogFiles, 'ZFSMasterSettings.page loads the dialog files, in this order');
// jsdom has no scrollTo, which a closing dialog calls to put the page back.
window.scrollTo = () => {};
for (const file of dialogFiles) window.eval(fs.readFileSync(path.join(__dirname, '../zfs.master', file), 'utf8'));
const keepButtons = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; $job = json_decode($argv[2], true);'
  + ' echo zfsmScheduleRepeatButton($job, "backup/data", "every hour at :05"), zfsmScheduleRepeatButton(array("id" => "0b0b0b0b", "server" => "nas", "dest" => "data", "keep" => 3, "every" => "cron", "cron" => "15 4 * * 1") + $job, "data on server nas", "on the cron line 15 4 * * 1");',
  path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3d', dataset: 'tank/data', dest: 'backup/data', server: '', every: 'hourly', minute: 5, hour: 0,
    days: [0, 1, 2, 3, 4, 5, 6], keep: '7d', copy_keeps: '30d 12m'})], {encoding: 'utf8'});
const sendsButton = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; echo zfsmScheduleRepeatButton(json_decode($argv[2], true), "backup/data", "every hour at :05");',
  path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3d', dataset: 'tank/data', dest: 'backup/data', server: '', every: 'hourly', minute: 5, hour: 0,
    days: [0, 1, 2, 3, 4, 5, 6], keep: 0, sends: 'all'})], {encoding: 'utf8'});
(async () => {
  // jsdom 31 reads the library's CSS but runs no animation: end a closing dialog's, as a browser does, or it never closes.
  const settle = async () => {
    for (let i = 0; i < 5; i++) {
      await new Promise(resolve => window.setTimeout(resolve, 0));
      window.document.querySelector('.swal2-popup.swal2-hide')?.dispatchEvent(new window.Event('animationend'));
    }
  };
  const popup = () => window.Swal2.getPopup();
  const field = id => popup()?.querySelector('#zfsm-change-' + id);
  // jsdom lays nothing out, so Swal2.isVisible() is always false: a dialog is open while its container is in the page.
  const shown = () => window.document.querySelector('.swal2-container') !== null;
  const refusal = () => shown() && window.Swal2.getValidationMessage().style.display !== 'none' ? window.Swal2.getValidationMessage().textContent : null;
  const open = async which => {
    $('#zfsm-schedules').html('<table><tbody><tr><td>' + keepButtons + '</td></tr></tbody></table>');
    // outside-only runs no onclick attribute: call what it names.
    const button = $('#zfsm-schedules button').get(which);
    assert.equal(button.getAttribute('onclick'), 'zfsmScheduleRepeatDialog(this)');
    // Focused, as a keyboard user's Enter on it leaves it.
    button.focus();
    window.zfsmScheduleRepeatDialog(button);
    await settle();
  };
  const save = async () => { window.Swal2.clickConfirm(); await settle(); return posts.pop(); };
  $('#zfsm-schedules-status').text('');
  await open(0);
  assert.deepEqual([popup().querySelector('.swal2-title').innerHTML, popup().querySelector('.swal2-html-container p').textContent, field('keep')?.value, field('copy-keeps')?.value],
    ['<strong>Edit Schedule<br>tank/data</strong>', 'Copied to backup/data, every hour at :05.', '7d', '30d 12m'], 'it opens with what the row saved');
  field('keep').value = ' 7D ';
  field('copy-keeps').value = 'all';
  const change = await save();
  assert.deepEqual({...change.data}, {cmd: 'schedulerepeat', id: '0a1b2c3d', when: 'every hour at :05', every: 'hourly', time: '00:00', days: '1,2,3,4,5,6,0', keep: '7D', copy_keeps: 'all'}, 'Save sends both, and its time as it was');
  change.done({error: 'Nothing was saved: under Snapshots to keep in the copy, <b>x</b>'});
  await settle();
  assert.deepEqual([refusal(), field('keep')?.value, $('#zfsm-schedules button').length, text('zfsm-schedules-status')], ['Nothing was saved: under Snapshots to keep in the copy, <b>x</b>', ' 7D ', 2, ''],
    'a refusal shows in the dialog as text, with what was typed, and the list stays');
  (await save()).done({succeeded: {}, failed: {request: 'Unknown or missing command'}});
  await settle();
  assert.equal(refusal(), 'Unknown or missing command', 'as does a backend failure');
  (await save()).done({schedules_html: 'saved'});
  await settle();
  assert.deepEqual([shown(), text('zfsm-schedules'), text('zfsm-schedules-status'), window.document.getElementById('zfsm-schedules-status').style.color], [false, 'saved', '', ''],
    'one saved closes it, shows the list it answers and clears the line under it');
  await open(0);
  (await save()).done({error: 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (x)', schedules_html: 'tank/a to backup/a'});
  await settle();
  assert.deepEqual([shown(), text('zfsm-schedules'), text('zfsm-schedules-status'), window.document.getElementById('zfsm-schedules-status').style.color],
    [false, 'tank/a to backup/a', 'The schedules were saved, but Unraid\'s crontab could not be rebuilt (x)', 'rgb(226, 40, 40)'],
    'one saved whose crontab was not rebuilt closes it, shows the list it saved and says so under it, in red');
  await open(0);
  const [here, onServer] = keepButtons.match(/<button.*?<\/small>/g);
  (await save()).done({schedules_html: '<table><tbody><tr><td>' + onServer + here + '</td></tr></tbody></table>'});
  await settle();
  assert.deepEqual([shown(), window.document.activeElement.dataset.id, $('#zfsm-schedules button').index(window.document.activeElement)], [false, '0a1b2c3d', 1],
    'one saved puts focus on its row\'s Edit in the list it answers, wherever the row now is');
  const escape = () => popup().dispatchEvent(new window.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
  const outside = () => window.document.querySelector('.swal2-container').click();
  for (const [how, close] of [['Esc', escape], ['a click outside', outside], ['Cancel', () => window.Swal2.clickCancel()]]) {
    await open(0);
    close();
    await settle();
    assert.equal(shown(), false, how + ' closes it before Save');
    await open(0);
    assert.equal($('#zfsm-copysched-save').prop('disabled'), false, 'the Every Dataset Saves are on before it saves');
    const saving = await save();
    close();
    await settle();
    assert.deepEqual([shown(), $('#zfsm-schedules button').prop('disabled'), $('#zfsm-copysched-save').prop('disabled')], [true, true, true],
      how + ' while it saves leaves it open, with the list\'s buttons and the Every Dataset Saves off');
    saving.done({schedules_html: 'kept'});
    await settle();
    assert.deepEqual([shown(), text('zfsm-schedules'), text('zfsm-schedules-status'), $('#zfsm-copysched-save').prop('disabled')], [false, 'kept', '', false],
      'and its answer then closes it, shows the list and clears the line under it');
  }
  await open(1);
  assert.deepEqual([popup().querySelector('.swal2-html-container p').textContent, field('keep').value, field('keep').labels[0].firstChild.textContent, field('copy-keeps-row').style.display],
    ['Copied to data on server nas, on the cron line 15 4 * * 1.', '3', 'Snapshots to keep in the source:', 'none'], 'one on a server has its Keep, named as a refusal names it, and no row for the copy');
  const remote = await save();
  assert.deepEqual({...remote.data}, {cmd: 'schedulerepeat', id: '0b0b0b0b', when: 'on the cron line 15 4 * * 1', every: 'cron', time: '15 4 * * 1', days: '1,2,3,4,5,6,0', keep: '3', copy_keeps: ''}, 'and sends it empty');
  remote.done({schedules_html: 'saved'});
  await settle();
  // Repeat shows the rows that fit it, as the row saved them, and Save sends the new time.
  const rows = () => ['days-row', 'time-row', 'cron-row', 'sends-row', 'keep-row', 'copy-keeps-row'].filter(id => field(id) && field(id).style.display !== 'none');
  const pick = every => { field('every').value = every; field('every').dispatchEvent(new window.Event('change', {bubbles: true})); };
  await open(1);
  assert.deepEqual([field('every').value, field('cron').value, rows()], ['cron', '15 4 * * 1', ['cron-row', 'sends-row', 'keep-row']], 'a cron line opens in its field');
  window.Swal2.clickCancel();
  await settle();
  await open(0);
  assert.deepEqual([field('every').value, rows()], ['hourly', ['sends-row', 'keep-row', 'copy-keeps-row']], 'every hour has no time to set');
  assert.deepEqual([...field('every').options].map(option => option.value), ['hourly', 'days', 'monthly', 'cron', 'start', 'called'], 'Repeat has each choice that runs, and no Once or None');
  pick('days');
  assert.deepEqual(rows(), ['days-row', 'time-row', 'sends-row', 'keep-row', 'copy-keeps-row'], 'On days of the week shows Days and Starts at');
  for (const box of popup().querySelectorAll('.zfsm-change-day')) box.checked = ['1', '3'].includes(box.value);
  field('time').value = '03:15';
  const later = await save();
  assert.deepEqual({...later.data}, {cmd: 'schedulerepeat', id: '0a1b2c3d', when: 'every hour at :05', every: 'days', time: '03:15', days: '1,3', keep: '7d', copy_keeps: '30d 12m'}, 'Save sends its new time with the rest as it was');
  later.done({error: 'Nothing was saved: tick at least one day'});
  await settle();
  assert.deepEqual([refusal(), field('every').value, field('time').value, rows()], ['Nothing was saved: tick at least one day', 'days', '03:15', ['days-row', 'time-row', 'sends-row', 'keep-row', 'copy-keeps-row']],
    'a refusal keeps the time picked');
  const give = value => { field('sends').value = value; field('sends').dispatchEvent(new window.Event('change', {bubbles: true})); };
  give('newest');
  assert.deepEqual([rows(), field('copy-keeps').placeholder], [['days-row', 'time-row', 'sends-row', 'copy-keeps-row'], 'all'], 'Sends of the newest: none to keep in the source, and an empty copy keeps all');
  assert.equal((await save()).data.sends, 'newest', 'and Save sends it');
  window.Swal2.clickCancel();
  await settle();
  $('#zfsm-schedules').html(sendsButton);
  window.zfsmScheduleRepeatDialog($('#zfsm-schedules button').get(0));
  await settle();
  assert.deepEqual([field('sends').value, rows()], ['all', ['sends-row', 'keep-row', 'copy-keeps-row']], 'a saved Sends opens picked');
  window.Swal2.clickCancel();
  await settle();
  await open(0);
  const sent = posts.length;
  window.Swal2.clickCancel();
  await settle();
  assert.deepEqual([shown(), posts.length, $('#zfsm-schedules button').length, window.document.activeElement === $('#zfsm-schedules button').get(0)], [false, sent, 2, true],
    'Cancel sends nothing, keeps the list and puts focus back on the Edit it opened from');

  // Run Now from the buttons Settings' list makes (zfsmScheduleRunButton): it asks first, saying what it runs; Cancel sends nothing; Run Now
  // sends the id with the list's buttons off until the answer, which shows under the list, why not in red. Focus stays on the button.
  const runButtons = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; $job = json_decode($argv[2], true);'
    + ' echo zfsmScheduleRunButton($job, "tank/<b>data", "backup/data", "every hour at :05 <i>"), zfsmScheduleRepeatButton($job, "backup/data", "every hour at :05");',
    path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3d', dataset: 'tank/data', dest: 'backup/data', server: '', every: 'hourly', minute: 5, hour: 0,
      days: [0, 1, 2, 3, 4, 5, 6], keep: '7d', copy_keeps: ''})], {encoding: 'utf8'});
  const runRow = '<table><tbody><tr><td>' + runButtons + '</td></tr></tbody></table>';
  const status = () => [text('zfsm-schedules-status'), window.document.getElementById('zfsm-schedules-status').style.color];
  const runNow = async () => {
    $('#zfsm-schedules').html(runRow);
    const button = $('#zfsm-schedules button[value="Run Now"]').get(0);
    assert.equal(button.getAttribute('onclick'), 'zfsmScheduleRunDialog(this)');
    button.focus();
    window.zfsmScheduleRunDialog(button);
    await settle();
    return button;
  };
  let runButton = await runNow();
  assert.deepEqual([popup().querySelector('.swal2-title').innerHTML, popup().querySelector('.swal2-html-container p').textContent, window.Swal2.getConfirmButton().textContent],
    ['<strong>Run Now<br>tank/&lt;b&gt;data</strong>', 'The copy to backup/data, every hour at :05 <i>. It runs once now, as it does when it runs, Keep included.', 'Run Now'], 'it asks first, saying what it runs');
  const before = posts.length;
  window.Swal2.clickCancel();
  await settle();
  assert.deepEqual([shown(), posts.length, window.document.activeElement === runButton], [false, before, true], 'Cancel sends nothing and leaves focus on Run Now');
  runButton = await runNow();
  window.Swal2.clickConfirm();
  await settle();
  const started = posts.pop();
  assert.deepEqual([{...started.data}, shown(), $('#zfsm-schedules button').prop('disabled'), $('#zfsm-copysched-save').prop('disabled')],
    [{cmd: 'schedulerun', id: '0a1b2c3d'}, false, true, true], 'Run Now sends its id and closes, with the list\'s buttons and the Every Dataset Saves off until the answer');
  dropFocus(runButton);
  started.done({said: 'Started: a notification says when it is done.'});
  assert.deepEqual([status(), $('#zfsm-schedules button').prop('disabled'), window.document.activeElement === runButton],
    [['Started: a notification says when it is done.', ''], false, true], 'what it started shows under the list, not in red, and focus comes back to Run Now');
  await runNow();
  window.Swal2.clickConfirm();
  await settle();
  posts.pop().done({error: 'Not started: a run of this schedule is still going'});
  assert.deepEqual(status(), ['Not started: a run of this schedule is still going', 'rgb(226, 40, 40)'], 'why not shows in red');
  window.zfsmScheduleRemove('0a1b2c3d');
  posts.pop().done({schedules_html: runRow});
  assert.deepEqual(status(), ['', ''], 'a removal clears it');
  // A server's Remove asks first too: Cancel sends nothing, Remove names the server and its list.
  $('#zfsm-send-servers').html(both);
  assert.equal(press('box', 'Remove').getAttribute('onclick'), 'zfsmSendRemoveDialog(this)');
  window.zfsmSendRemoveDialog(press('box', 'Remove'));
  await settle();
  assert.deepEqual([popup().querySelector('.swal2-title').textContent, posts.length], ['Remove Hostbox', 0], 'Remove asks, and sends nothing yet');
  window.Swal2.clickCancel();
  await settle();
  assert.deepEqual([posts.length, window.document.activeElement === press('box', 'Remove')], [0, true], 'Cancel sends nothing and gives focus back');
  window.zfsmSendRemoveDialog(press('box', 'Remove'));
  await settle();
  window.Swal2.clickConfirm();
  await settle();
  const asked = posts.pop();
  assert.deepEqual([asked.data.cmd, asked.data.name, asked.data.list], ['replicaremove', 'box', 'hosts']);
  asked.done({servers_html: nasAlone, server_options: '', folder_options: ''});
  assert.equal(window.document.activeElement === press('nas', 'Remove'), true, 'focus goes to the row now in its place, else the last');
  window.zfsmSendRemoveDialog(press('nas', 'Remove'));
  await settle();
  assert.equal(popup().querySelector('.swal2-title').textContent, 'Remove Servernas');
  window.Swal2.clickCancel();
  await settle();
  window.zfsmScheduleRemove('0a1b2c3d');
  posts.pop().done({error: 'No such schedule'});
  assert.deepEqual(status(), ['No such schedule', 'rgb(226, 40, 40)'], 'and a refusal of Remove is red too');
  // Remove (zfsmScheduleRemoveButton) shows names as text.
  const removeIcon = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; $job = json_decode($argv[2], true); echo zfsmScheduleRemoveButton($job, array($job["id"] => $job, "0a000000" => array("id" => "0a000000", "dataset" => "", "folder" => "mirror", "every" => "hourly") + $job), "No <i>folder copies", "tank/<b>data", "/mnt/disk1/backup", "");',
    path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3d', dataset: 'tank<i>', dest: '/mnt/disk1/backup', folder: 'none', server: '', every: 'none', minute: 0, hour: 0,
      days: [0, 1, 2, 3, 4, 5, 6], keep: 0})], {encoding: 'utf8'});
  $('#zfsm-schedules').html('<table><tbody><tr><td>' + removeIcon + '</td></tr></tbody></table>');
  window.zfsmScheduleRemoveDialog($('#zfsm-schedules button[value=Remove]').get(0));
  await settle();
  assert.deepEqual([popup().querySelector('.swal2-title').innerHTML, popup().querySelector('.swal2-html-container p').textContent, window.Swal2.getConfirmButton().textContent],
    ['<strong>Remove Schedule<br>tank/&lt;b&gt;data</strong>', 'No <i>folder copies into /mnt/disk1/backup. With it removed, the datasets it covers below tank<i> follow Copy Every Dataset to a Folder, every hour at :00.', 'Remove'], 'Remove asks first, saying what it removes');
  window.Swal2.clickCancel();
  await settle();
  // A mirror has no Keep: its dialog doesn't say Keep runs, and names the folder it copies into.
  const mirrorButton = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; echo zfsmScheduleRunButton(json_decode($argv[2], true), "tank/data and below", "/mnt/user/backup", "every day at 00:00");',
    path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3e', dataset: 'tank/data', dest: '/mnt/user/backup', folder: 'mirror', server: '', every: 'daily',
      minute: 0, hour: 0, days: [0, 1, 2, 3, 4, 5, 6], keep: 0})], {encoding: 'utf8'});
  $('#zfsm-schedules').html('<table><tbody><tr><td>' + mirrorButton + '</td></tr></tbody></table>');
  window.zfsmScheduleRunDialog($('#zfsm-schedules button[value="Run Now"]').get(0));
  await settle();
  assert.equal(popup().querySelector('.swal2-html-container p').textContent,
    'The folder copies of tank/data and below into /mnt/user/backup, every day at 00:00. It runs once now, as it does when it runs.', 'a mirror\'s Run Now says no Keep');
  window.Swal2.clickCancel();
  await settle();
  // Script Line (zfsmScheduleLineButton): the line, selected to copy, in a dialog that sends nothing; Done gives focus back to the button.
  const lineButton = execFileSync('php', ['-n', '-r', 'function publish($c, $m) {} require $argv[1]; echo zfsmScheduleLineButton(json_decode($argv[2], true), "tank/<b>data", "backup/data", "when a script starts it");',
    path.join(__dirname, '../zfs.master/backend/ZFSMOperations.php'), JSON.stringify({id: '0a1b2c3d', dataset: 'tank/data', dest: 'backup/data', server: '', every: 'called', minute: 0, hour: 0,
      days: [0, 1, 2, 3, 4, 5, 6], keep: 0})], {encoding: 'utf8'});
  $('#zfsm-schedules').html('<table><tbody><tr><td>' + lineButton + '</td></tr></tbody></table>');
  const scriptLine = $('#zfsm-schedules button[value="Script Line"]').get(0);
  assert.equal(scriptLine.getAttribute('onclick'), 'zfsmScheduleLineDialog(this)');
  const sentBefore = posts.length;
  scriptLine.focus();
  window.zfsmScheduleLineDialog(scriptLine);
  await settle();
  const line = popup().querySelector('#zfsm-schedule-line');
  const lineText = '/usr/local/emhttp/plugins/zfs.master/scripts/schedule.php call 0a1b2c3d';
  assert.deepEqual([popup().querySelector('.swal2-title').innerHTML, popup().querySelector('.swal2-html-container p').textContent, line.value, line.readOnly,
    window.document.activeElement === line, [line.selectionStart, line.selectionEnd], window.Swal2.getConfirmButton().textContent, window.Swal2.getCancelButton().style.display,
    popup().querySelector('#zfsm-schedule-line-hint').textContent, popup().querySelector('#zfsm-schedule-line-hint a').href],
    ['<strong>Script Line<br>tank/&lt;b&gt;data</strong>', 'The copy to backup/data, when a script starts it. Put this line in a script, such as Appdata Backup\'s post-run script, to start this schedule:',
      lineText, true, true, [0, lineText.length], 'Done', 'none', 'Add --wait at the end to return once the run has ended, such as to stop containers around it. Guide',
      'https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#when-a-script-starts-it'], 'it shows the line, read only, focused and selected to copy, and how to wait for the run');
  window.Swal2.clickConfirm();
  await settle();
  assert.deepEqual([shown(), posts.length, window.document.activeElement === scriptLine], [false, sentBefore, true], 'Done sends nothing and gives focus back to Script Line');
  // Run Now has its row's id too: after a save focus still goes to the row's Edit.
  await open(0);
  const focused = [], note = event => focused.push(event.target.value);
  window.document.addEventListener('focusin', note);
  (await save()).done({schedules_html: runRow});
  await settle();
  window.document.removeEventListener('focusin', note);
  assert.deepEqual([focused, window.document.activeElement.value], [['Edit'], 'Edit'], 'one saved puts focus on its row\'s Edit, never on the Run Now before it');
  console.log('settings send tests passed on jQuery ' + window.$.fn.jquery);
})().catch(error => { console.error(error); process.exit(1); });
