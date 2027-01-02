# <img src="zfs.master/images/zfs.master.png" width="32" height="32" alt=""> ZFS Master NG

See and manage your ZFS pools, datasets and snapshots from Unraid's **Main** tab.

[![CI](https://img.shields.io/github/actions/workflow/status/chodeus/ZFS-Master-NG/ci.yml?branch=beta&label=CI)](https://github.com/chodeus/ZFS-Master-NG/actions/workflows/ci.yml)
[![Unraid 6.9.2+](https://img.shields.io/badge/Unraid-6.9.2%2B-orange)](#requirements)
[![License: GPL-2.0-or-later](https://img.shields.io/badge/License-GPL--2.0--or--later-blue)](LICENSE)

![ZFS Master NG on Unraid's Main tab: pools and their datasets with mount points, snapshot counts, and size, used and free bars](.github/images/main-tab.png)

## Features

- **Pools** — health, size, used and free space, snapshot counts
- **Pool Info** — which Unraid versions can import a pool read-write, and what an upgrade would change
- **Datasets** — create, rename, promote, destroy, and edit properties
- **Snapshots** — take, roll back, rename, clone, hold, release and delete; an icon warns when the newest gets old
- **Snapshots Admin** — filter, sort, browse a snapshot's files, see what changed since it, or preview it: a writable copy outside your shares to look through or point a container at, discarded when you are done ([guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Get-files-back#preview-a-snapshot)); or switch the dataset to it, with what it holds now kept outside your shares to switch back to ([guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Get-files-back#switch-to-a-snapshot))
- **Snapshot notes** — write why you took a snapshot, or give the snapshots a schedule takes a note; see, filter and change notes in Snapshots Admin; a note goes with its snapshot to the copies Replicate makes, on another server once it runs this version or later
- **Snapshot schedules** — snapshot every dataset hourly, on chosen days, monthly, on a cron line, when the array starts or when a script starts it, and keep the newest, plus the newest of each of the last days, weeks, months or years you choose; a dataset can have its own (not a read-only, legacy-mounted or Sanoid/Syncoid one), or none
- **Replication** — copy datasets to another pool, a ZFS Master NG server or any ZFS server over SSH (TrueNAS, Proxmox, Linux), once or on a schedule, or every dataset into one dataset, here or on another server, on a schedule (Replicate Every Dataset); for a server in another place, see the [guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Offsite-copies)
- **Already using a Sanoid/Syncoid User Script?** It keeps working: scheduled snapshots and copies leave its datasets alone, except copies set to send the newest snapshot, which take none of their own. When you're ready, **Take Over** in the dataset's Schedules moves them over, and each copy that still matches carries on without sending everything again. Where each script setting lives here: the [guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Move-from-a-replication-script).
- **Folder copies** — keep a dataset's files as plain files in a folder on any disk, such as an array or USB disk, or on another server over SSH, as a mirror or as dated versions; for one dataset, or for every pool's top datasets ([guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#folder-copies))
- **Skip When Nothing Changed** — a setting that leaves a pool out of scheduled snapshots and copies, for up to 7 days, while the datasets they cover there don't change
- **Run Now** — run a schedule straight away from Settings
- **Array checks** — schedules wait while the array is stopped or starting (a When the array starts schedule runs as it starts), and scheduled copies that use one of this server's array disks wait during its parity check or rebuild, and a stop ends the runs still going, Rewrite Files and Convert to Dataset too, so the array can stop; a copy carries on at its next run
- **Reviews** — destroy, rollback and bulk delete show what they'll remove first
- **Encryption** — create encrypted datasets, lock and unlock them
- **Directories** — list, move or delete folders, or convert one to a dataset (cloned instead of copied where it can)
- **Rewrite Files** — apply new compression or checksum settings to existing data, in a whole dataset or in one folder (Unraid 7.3+)
- **Alerts** — optional notifications for pool problems and datasets whose newest snapshot is too old, and a choice of which schedule runs notify you
- **ZnapZend** — optionally show each dataset's backup plans
- **Light** — no background daemon; reads ZFS only while the Main tab is open, or for alerts and schedules you turn on
- **Your view** — collapse datasets, or hide some with an exclusion pattern

## Actions

Each dataset row has an **Actions** menu. These items do more than their name says:

- **Replicate** — copies the dataset to another pool, or to another ZFS Master NG server or a host over SSH added in Settings: once, or as a repeat (hourly, on chosen days, monthly, on a cron line, when the array starts or when a script starts it) that keeps the snapshots you choose. **Sends** says what each run of a repeat gives the copy: a new snapshot, that one and all since the last copy, or the newest already there. An encrypted dataset is sent raw, or decrypted if you choose. See [Replicate repeats](https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules#replicate-repeats).
- **Schedules** — gives the dataset its own snapshot schedule and its own copies, in place of Snapshot Every Dataset and Replicate Every Dataset in Settings. **Datasets** picks what its own takes: the dataset and those below it, the dataset only, or only those below. Default follows the nearest dataset above whose own takes those below it; None stops that part only. **Copy from** fills in each part that another dataset has its own of, to change before Save. Its own schedule and its own copies can run a command before and after their snapshots, such as stopping and starting a container. **Convert New Folders** there turns the folders directly in the dataset into datasets at the start of each run, new ones too, stopping and starting the containers that use them. With **Shut Down VMs** under it, it shuts down the VMs that use them too; Save shows the risk, which is that of Convert to Dataset below, and asks you to accept it. The [Schedules guide](https://github.com/chodeus/ZFS-Master-NG/wiki/Schedules) takes you through both, step by step.
- **Rewrite Files** (Unraid 7.3+) — writes the dataset's files again, so a changed compression, checksum, dedup or copies setting applies to data already there. Snapshots keep the old blocks, so the pool can use more space until they are deleted. It is in a folder's Actions menu too, for that folder's files alone. The row shows how much is done and about how long is left. At the end it says how much space was free before and after, and lists the files and folders it could not rewrite.
- **Snapshots Admin** — lists the dataset's snapshots, and its children's if you like, to filter and sort. From there you can browse a snapshot's files, see what changed since it, preview it, switch to it, roll back, clone, hold, rename, or delete several at once, of several datasets too. Rollback says what uses the dataset: containers and VMs it offers to stop and start again after, as Convert to Dataset below does; for anything else it shows the risk and asks you to accept it. Switch takes the dataset back to the snapshot and keeps what it holds now outside your shares, until Switch Back or Make Permanent. All three offer to stop containers and VMs too, and are refused while anything else uses the dataset. A container whose folder is gone afterwards stays stopped, and is named. Its Kept as column says which rules of Snapshots to keep or Keep Replicas keep a snapshot; for a copy without rules of its own, look at its source. It marks the newest snapshot of a Read Only dataset, which the next copy into it builds on if it is a copy, and asks before deleting it.
- **Discard Preview** (snapshot previews only) — removes the preview, the previews of its child datasets made with it, and their snapshots. Anything changed in it is lost.
- **Keep as Dataset** (snapshot previews only) — makes the preview and everything below it regular datasets, mounted where they are. Schedules and Replicate then take them. The snapshot it was made from stays while it is there.
- **Switch Back** (datasets set aside by a switch only) — gives the dataset back what it held before the switch. What it holds now is kept as a snapshot preview.
- **Make Permanent** (datasets set aside by a switch only) — keeps the switch: destroys the set-aside dataset, and with it what the dataset held before the switch. A ZFS copy that got a snapshot taken after the one switched to may be rolled back at its next run; on a ZFS Master NG server, roll it back there.
- **Promote Dataset** (clones only, not a preview or a switch's aside) — moves the snapshot the clone was made from, and every older snapshot of the original dataset, to the clone, and makes the original a clone of it. The original can then be destroyed and the clone stays.
- **Lock / Unlock Dataset** (encrypted datasets) — Lock unmounts the dataset, those below it, clones made from them elsewhere and those below the clones. It unloads the dataset's key and the keys of those below it that have their own, so no dataset using one of those keys can be read; one below a clone that has a key of its own keeps that key loaded. Unlock asks for the passphrase, loads that one key and mounts again those Lock unmounts that ZFS mounts at boot, and the dataset itself when it has a mountpoint even if canmount=noauto, but not one below a dataset still locked; one below with its own key is unlocked on its own. A dataset that uses the key of one above it is locked and unlocked with that one. Lock offers to stop the containers and VMs that use any of them; they stay off until you start them after Unlock.
- **Destroy** — asks first, then shows what it destroys. It offers to stop the containers and VMs that use the dataset, and starts them again after; one whose folder or disk was in it stays off, and is named.
- **Add Directory Listing** — shows the dataset's folders as rows under it on the Main tab. Each folder gets its own Actions: move or rename, delete, or convert to a dataset.
- **Convert to Dataset** (folder Actions) — turns a folder directly inside a dataset into a child dataset with the same name. Files are cloned where the pool can, otherwise copied. The folder stays in place until every file in the copy is checked, so a convert that fails or is cut short before that leaves it as it was. If the server goes down as the two swap, the folder is at `<name>_zfsm_tmp_<date>`, with every file. A folder that is in use is refused, naming what uses it. When only containers and VMs use it, Convert offers to stop them and start them again after, also when the convert fails, and names any that stay stopped; not when one is paused or was started with `--rm`, nor when a VM has the folder as a VirtioFS share: shut that VM down first. A VM still running after the time set in Settings > VM Manager is forced off, as if its power was cut; Convert says so first, and asks you to accept it.

## Requirements

Unraid 6.9.2 or later. ZFS is built in from 6.12; older versions need a ZFS plugin.

## Install

Go to **Plugins → Install Plugin** and paste:

```text
https://raw.githubusercontent.com/chodeus/ZFS-Master-NG/main/zfs.master.plg
```

For the beta, which gets fixes and features first, paste `https://raw.githubusercontent.com/chodeus/ZFS-Master-NG/beta/zfs.master.plg` instead.

> [!WARNING]
> **Moving from ZFS Master** (the original or the 7.3 fork)? Leave it installed and paste the link above: NG replaces it and keeps your settings.
>
> **Do not uninstall the old plugin first.** Its uninstall deletes the settings folder, `/boot/config/plugins/zfs.master`, so NG starts with default settings. Your pools, datasets and snapshots are not affected either way.

Renaming, editing and destroying datasets, Make Permanent, and converting and deleting folders, need **Destructive Mode** in the plugin settings, as do turning on Convert New Folders or its Shut Down VMs, and rollbacks and deletes that take other snapshots with them. After Make Permanent, a copy's scheduled runs (Run Now and Copy Under too) roll it back without it; Replicate by hand needs it. Snapshots to keep and Keep Replicas remove old snapshots by their own rules without it, and Discard Preview removes only the previews it made, with their snapshots.

## Diagnostics

Settings, ZFS Master NG, Diagnostics, **Generate** makes one zip for a bug report: the plugin's settings, install and log, the pools and datasets as it reads them, and what it finds wrong. Dataset, snapshot and folder names, addresses and keys are replaced by tokens; pool names stay. Unraid's own diagnostics zip goes in as Unraid made it unless you untick the box. The zip is kept in `/boot/logs`. If the page does not load, run `/usr/local/emhttp/plugins/zfs.master/scripts/diagnostics.php` in a terminal.

## Credits

- [IkerSaint](https://github.com/IkerSaint/ZFS-Master-Unraid) — original creator of ZFS Master
- [dlang123](https://github.com/dlang123/ZFS-Master-Unraid) — Unraid 7.3 port and backend rewrite

## License

GPL, version 2 or later, the same as the original ZFS Master. See [LICENSE](LICENSE).

## Development

- `bash pkg_build.sh --version 0000.00.00 --out /tmp/zfsm` builds a package. It also rewrites the manifest's version and md5, so restore that file afterwards.
- [tests/README.md](tests/README.md) explains the test suites. They use fake `zfs` and `zpool` binaries and real Unraid webGUI code.
