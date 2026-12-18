# Changelog

## Unreleased

- Take Over: Save takes a schedule first, and changed Syncoid copies are rolled back (#166) (e31e382)
- Schedules: When a script starts it, a Repeat another script starts with its Script Line (#168) (55e4115)
- README: Move from a replication script links its wiki guide (5be8265)
- Replication: ZFS hosts in Settings, tested over SSH (#169) (31d6a21)
- README: schedules and repeats can start when a script starts them (8b320fa)
- Replication: Replicate sends a copy Once to a ZFS host (#170) (f545cd0)
- Replication: repeats to a ZFS host, kept by Keep and Copy Keeps (#171) (0372ec8)
- README: copies to any ZFS server over SSH (ba75e69)
- Replication: Copy Under in Schedules to a ZFS host (#172) (c9c8518)
- Replication: a rename's copies follow it on a ZFS host (#173) (3ae78b7)
- Replication: a rename checks bookmark room for Replicate repeats too (#174) (b88808f)
- Take Over: say where copies go, and the snapshot to roll back to (#175) (cc9688a)
- Take Over: the checks before a move get their own file (#176) (2805264)
- Take Over: its review and moves kept by server (#177) (8bd1dec)
- Take Over: move the script's copies on a ZFS host too (#178) (ad6bca9)
- Replicate: Replace a copy that no longer matches works on a ZFS host too (#179) (1b04660)
- Folder copies: the schedule record and its place among the schedules (#180) (0969914)
- Folder copies: the run, an rsync of each dataset from a snapshot of its own (#181) (bffd42e)
- Folder copies: never copy their own copy, hold during a parity check, follow a rename (#182) (4968373)
- Folder copies: several per dataset, Save and Leave Out for the Schedules dialog (#183) (6f9ab3f)
- Folder copies: the Schedules dialog's Folder Copies section and the Folder Copy dialog (#184) (471fae9)
- Folder copies: headers name what each file holds (67f1b68)
- Folder copies: what a folder is on and the rsync of one dataset in files of their own (ca4f75d)
- Folder copies: two-line comments (b9006f2)
- Folder copies: Copy Every Dataset to a Folder's folder stays out of every copy; a None or Leave Out above keeps an old copy (eadd358)
- Folder copies: Copy Every Dataset to a Folder's runs, its renames and its lines in the Schedules dialog (53204cc)
- Folder copies: zfsmFolderEveryNot beside zfsmFolderNotTaken; the dialog's folder lines take what each follows from one lookup (cb238aa)
- Folder copies: the dialog and a rename take why Copy Every Dataset to a Folder copies none of a dataset from its run's own plan, read only from the pools it could clash in (461bcc4)
- Folder copies: the dialog and a rename say why Copy Every Dataset to a Folder copies none of a dataset whose copy clashes; its runs name only those that follow it (dbe6e2b)
- Folder copies: a Leave Out moved with a new Folder goes where a record of a dataset above decides; Off on its own path (c0c8166)
- Folder copies: a new Folder for Copy Every Dataset to a Folder takes its Leave Outs from Main with it (846af39)
- Folder copies: Copy Every Dataset to a Folder in Settings, its Save counting what its runs copy by their plan (4ccf90f)
- Folder copies: a version that rsync copied only some files of (23, 24) stays .part for the next run, so Versions to keep removes no older copy of a file it lacks (0d04ea2)
- Folder copies: Versions to keep keeps a version whose copy of a left-out dataset is there but can't be read (9fed62c)
- Diagnostics: a Dated versions run line keeps its words, the version's name and rm's reason in clear around each name (8d1e507)
- Folder copies: comments within two lines (3faec32)
- Folder copies: the mirror guard refuses any dated version its dataset lacks (Q3), so Dated versions to Mirror never removes them (f533c05)
- Folder copies: a version holds a left-out dataset's copy only with files of its own there; a dataset below named like a version is no version (56572ab)
- Folder copies: the mirror guard skips places a run makes; Versions to keep never removes the last copy of a dataset a run left out; every failed removal is named (25d73a2)
- Folder copies: decide each top's version or mirror once; a mirror refuses only a folder of dated versions holding nothing of its dataset; a failed removal no longer stops the rest (3b78ab4)
- Folder copies: dated versions, each run a folder of its own sharing unchanged files with the one before; a mirror never removes them (05d67c1)
- Tests: a comment says a Mirror is refused where its runs would refuse any dataset, not only a top (871664e)
- Folder copies: a comment says Save refuses a Mirror at any dataset it copies, not only a top (d36663d)
- Folder copies: a Mirror is refused where its place holds a version a run did not complete (.part), or is there but can't be read (507c4f8)
- Settings: a comment says what the server does with a mirror's Keep (4b09f95)
- Folder copies: a comment within two lines (28613f2)
- Folder copies: a Mirror copies none of a dataset whose own place holds a dated version it lacks, and none below it, at Save and each run, not only at a top (7c322e6)
- Folder copies: Copy (Mirror or Dated versions) and Versions to keep in the Folder Copy dialog and Settings; Save refuses a Mirror into a top holding dated versions, and says what stays beside them (5286360)
- ZFSMScheduleCall: two-line comment on a script's run (7df369d)
- Script Line --wait: exit 1 when the run told a problem, whatever its code (ad5a786)
- Script Line --wait: exit 1 when a check held a copy or the run was skipped (374aa3d)
- Tests: each array-stopped --wait call names its snapshot in a second of its own, and its send or snapshot is checked started (48cf9fd)
- Schedules: --wait says a run an array stop ended ended early, and exits 1, where a Snapshots run said Ended (807b347)
- Tests: --wait's run waits for another run of its dataset, so a call that did not wait for it fails (107634c)
- Schedules: a run --wait waits for has a session of its own, so it outlives a caller that is stopped (5628ed5)
- Schedules: Script Line takes --wait, so a script's call returns once the run has ended, with its result (cd09905)

## 2026.12.11.1 (beta)

- Take Over in Schedules: a dataset left out for its Sanoid or Syncoid snapshots can join your schedules
- Take Over finds the copies Syncoid made on this server and moves them to where scheduled copies go, so they carry on from where Syncoid left off
- Take Over: the Sanoid and Syncoid snapshots already there join Keep, so they go as they age; Syncoid's newest for each copy gets a bookmark, so a copy on another server can still take only the changes
- A snapshot's note goes with it to the copy Replicate makes
- Lock and Unlock act on the dataset that holds the key, and name it; Lock no longer reports success while the key stays loaded
- Destroy no longer says clones made elsewhere are kept
- On a pool with read errors, schedules say not every dataset could be read, instead of copying with no warning

## 2026.12.04.1 (beta)

- A snapshot schedule can have a note: each snapshot it takes carries it
- Schedule Notifications in Settings picks which runs notify: Problems, Every run or Off
- A problem notification can open its wiki guide with a View button
- Pool alerts say what the problem means for your data
- No scheduled run starts while the array is stopped or in Maintenance mode
- During a parity check or rebuild, scheduled copies on array disks wait to send
- Stopping the array ends running schedules, copies and receives, so pools can be released
- A copy cut short by an array stop carries on where it stopped
- A server whose array is not started refuses copies sent to it
- A bookmark that fails without saying why no longer counts as made

## 2026.12.04

- Snapshot notes: add a note when you take a snapshot, or later in Snapshots Admin
- Run Now in Settings runs a repeating schedule once
- Snapshots Admin drops the Holds column (the held tag shows the count) and offers Release only on a held snapshot
- A snapshot taken by hand refuses a name a scheduled run could take
- Refusals about Replicate copies are clearer
- A snapshot schedule can have a note: each snapshot it takes carries it
- Schedule Notifications in Settings picks which runs notify: Problems, Every run or Off
- A problem notification can open its wiki guide with a View button
- Pool alerts say what the problem means for your data
- No scheduled run starts while the array is stopped or in Maintenance mode
- During a parity check or rebuild, scheduled copies on array disks wait to send
- Stopping the array ends running schedules, copies and receives, so pools can be released
- A copy cut short by an array stop carries on where it stopped
- A server whose array is not started refuses copies sent to it
- A bookmark that fails without saying why no longer counts as made

## 2026.12.02.1 (beta)

- Snapshot notes: add a note when you take a snapshot, or later in Snapshots Admin
- Run Now in Settings runs a repeating schedule once
- Snapshots Admin drops the Holds column (the held tag shows the count) and offers Release only on a held snapshot
- A snapshot taken by hand refuses a name a scheduled run could take
- Refusals about Replicate copies are clearer

## 2026.11.26.4 (beta)

- Each Settings help is one short line under its own setting
- The detail is on the new wiki page [Settings](https://github.com/chodeus/ZFS-Master-NG/wiki/Settings)

## 2026.11.26.3 (beta)

**Settings**

- The Schedules list is a table, with columns for What, Dataset, Copy To, When and Keep; schedules set to None show greyed
- Change Keep opens a dialog and stays open while it saves; a refusal shows in it, with what you typed
- Plugin dialogs have larger text
- The list has no Schedules label now: its help shows with the page's Help button
- Keyboard focus comes back to Change Keep, Remove or Save when each one finishes

## 2026.11.26.2 (beta)

**Fixes**

- Snapshot Every Dataset and Replicate Every Dataset leave out each pool's own dataset, such as `cache`; its snapshots and copies made before stay

## 2026.11.26.1 (beta)

**Schedules**

- Schedules can run each time the array starts: pick When the array starts
- A start in Maintenance mode runs none of them

**Fixes**

- A new dataset gets nobody:users 777, as Unraid's Add Share gives a share, so share users can write to it over SMB
- A dataset made before keeps 755: run Tools > New Permissions on its share, or `chmod 777` on its folder
- A Convert that stops part-way leaves the new dataset with the folder's owner and permissions
- A Convert whose new dataset can't get the share owner removes it and puts the folder back, instead of leaving it renamed aside

**After going back to an older version**

- When the array starts schedules wait until you update; Settings counts them as records it can't use

## 2026.11.26

- Snapshot Every Dataset snapshots your datasets hourly, on chosen days, on a cron line, or each time the array starts
- Replicate Every Dataset copies your datasets under one dataset here, or on another ZFS Master NG server
- A dataset can have its own snapshot schedule and copies, or None, under Actions > Schedules
- Every Dataset settings leave out each pool's own dataset, such as `cache`, and the names under Leave Out
- Read-only, legacy-mounted and Sanoid/Syncoid datasets are left out, with a warning and a Guide link
- Snapshots to keep, Copy Keeps and Keep Replicas take periods, such as `24 7d 4w 12m`
- Replicate can send an encrypted dataset decrypted, make a gone copy again, and replace a copy here that no longer matches
- Unencrypted copies to another server travel zstd-compressed when both have it
- Copies keep records larger than 128K whole
- Renaming a dataset moves its schedules and its copies here; destroying one removes its schedules, and its copies stay
- A scheduled run is skipped and logged while the one before still goes
- A new dataset gets nobody:users 777, so share users can write to it over SMB; for one made before, run Tools > New Permissions on its share
- A Convert that stops part-way keeps the folder's owner and permissions; one whose new dataset can't get the share owner puts the folder back
- Settings refuses a Snapshots Pattern or Prefix that gives snapshot names ZFS rejects
- Dataset names that end in a space now work in Replicate and renames
- Schedules and Replicate open wider, with a hint under each field; plugin dialogs have larger text
- Each Settings help is one short line; the detail is on the new wiki page [Settings](https://github.com/chodeus/ZFS-Master-NG/wiki/Settings)
- After going back to v2026.11.16, the new schedules wait; updating again restarts them and brings back Copy Keeps and Keep Replicas' periods

## 2026.11.25.1 (beta)

**Schedules**

- Schedules can run on a cron line, such as `0 3 1 * *`: pick Custom (cron)
- Every Dataset settings can leave datasets out by name, under Leave Out
- Schedules and Replicate warn of read-only, legacy-mounted and Sanoid/Syncoid datasets
- Replicate repeats of those datasets stop with one notification; Save refuses new ones
- A scheduled run is skipped and logged while the one before still goes

**Replicate**

- An encrypted dataset can be sent decrypted: pick Decrypted under Send
- A new decrypted copy on another server needs this version there
- A repeat can make its copy again if it is gone
- A copy here that no longer matches can be renamed aside and sent again
- Replicate shows why it can't send a copy, with a Guide link

**Fixes**

- Save refuses two schedules whose copies would get the same name
- Scheduled runs wait while an update installs, from the update after this one

**After going back to an older version**

- Custom (cron) schedules wait until you update; Settings counts them as records it can't use
- Leave Out is ignored, so Every Dataset settings take every dataset again
- If the copy is gone and Replace are ignored, so those runs stop as before

## 2026.11.20.1 (beta)

**Copies to another server**

- Replicate Every Dataset can copy to another ZFS Master NG server: pick it under Server
- A dataset can have its own copies to a server too, under Actions > Schedules > Replication
- That server needs this version too; a run makes Copy Under there if it is missing
- Renaming a dataset leaves its copies there under the old name, and the next copy is sent in full

**Dialogs**

- Schedules and Replicate open wider, with a short hint under each field and a Guide link to the new Schedules guide

**Fixes**

- Updating again after going back to v2026.11.16 restarts the schedules it stopped, and brings back Copy Keeps and Keep Replicas' periods

**After going back to an older version**

- Every Dataset or per-dataset copies to a server wait until you update; Settings counts them as records it can't use
- On v2026.11.16, snapshot schedules, copies under Copy Under and schedules whose keep uses periods wait too
- On v2026.11.16, a copy with records over 128K fails each run, and the first failure is notified
- On v2026.11.16, Copy Keeps is ignored, so copies lose what their source loses, and Keep Replicas with periods keeps all
- Keep Replicas with periods, cleared there, comes back when you update: clear it again after updating

## 2026.11.19.1 (beta)

**Snapshot schedules**

- New Snapshot Every Dataset setting: snapshots your datasets hourly or on chosen days
- A dataset can have its own schedule, or None, under Actions > Schedules
- Read-only, legacy-mounted and Sanoid/Syncoid datasets are left out; the dialog says why
- Snapshots to keep also takes periods, such as `24 7d 4w 12m`

**Replication**

- New Replicate Every Dataset setting: copies your datasets under one dataset here
- A dataset can have its own scheduled copies, or None, under Actions > Schedules
- A copy in another pool here can keep more or fewer snapshots (Copy Keeps)
- Change Keep, under a Replicate repeat in Settings, changes what it keeps in place
- Keep Replicas also takes periods, by when the sender took each snapshot
- Unencrypted copies to another server travel zstd-compressed when both have it
- Copies keep records larger than 128K whole

**Renames and destroys**

- Renaming a dataset moves its schedules, repeats and copies under Copy Under
- Destroying a dataset removes its schedules and repeats; its copies stay

**Fixes**

- Settings refuses a Snapshots Pattern or Prefix that makes names ZFS rejects
- Snapshot names too long for ZFS are refused up front, with the reason
- When summer time ends, the hour's second run no longer reports a problem
- Dataset names that end in a space now work in Replicate and renames

**After going back to an older version**

- Snapshot schedules and Every Dataset or per-dataset copies wait until you update
- A schedule whose Snapshots to keep uses periods waits too
- A copy with records over 128K takes no new runs until you update
- Copy Keeps is ignored, so copies lose what their source loses

## 2026.11.16.5 (beta)

- The Support link on the Plugins page now opens the Unraid forum thread

## 2026.11.16.4 (beta)

- Dialog and Pool Info text now reads left-aligned, without wide gaps on a phone
- Replicate's Starts at box now matches the theme, clock included
- Snapshots Admin fits a phone: its table scrolls sideways and Delete stays readable

## 2026.11.16.3 (beta)

- Repeat in the Replicate dialog now runs every hour, or at a start time you set on the days you tick (all seven: every day)
- Keep is now labelled Snapshots to keep, and the dialog's help shows only for a repeat, in short lines
- A new schedule is refused when another of the same dataset starts in the same minute; a refusal now says what to fix
- Schedules saved before keep their times, and are saved in the new shape on the next change
- Keep leaves a source snapshot while its copy's twin is held or cloned, and removes both once it is free
- Schedules saved by this version don't run on an older one: after going back, add them again

## 2026.11.16.2 (beta)

- A schedule can now keep only its newest snapshots: set Keep in the Replicate dialog, here and in a copy on this server
- Keep removes up to 50 snapshots a run, after a run that lands; held or cloned snapshots stay
- New Keep Replicas setting: a server that accepts copies keeps only each copy's newest snapshots after a receive
- A run that stops part-way holds what it carries on from, so neither Keep nor a removal by hand takes it first; Release takes the plugin's holds off
- A removal that fails is logged and notified, and the next run or receive tries again
- Schedules reach Unraid's crontab on PHP 8.3 and later
- Diagnostics keep why Keep removed a snapshot, and what stayed

## 2026.11.16.1 (beta)

- Replicate can now run on a schedule: set one up in the Replicate dialog
- A new schedule gets a minute of its own, and Settings marks a schedule whose snapshot names repeat after Snapshots Pattern changes
- A scheduled run waits out a busy dataset, and clash checks cover that dataset's other schedules
- A scheduled run that carries on a stopped one still sends its own snapshot, reports errors and notifies once, at its end
- Diagnostics name receive-slot locks by the area's guid, so they no longer give the receiving dataset's name away
- Diagnostics keep times, dates, error names and the page's theme readable, and a folder's failed line keeps its reason
- The Unraid Diagnostics help now says Unraid's disk list can show mounted datasets by name
- Row badges stay level next to another plugin's icons on the Main tab
- A dataset whose mount point holds a carriage return now shows on the Main tab
- Label hints no longer stay up after a click opens Unraid's help

## 2026.11.16

- Renamed to ZFS Master NG; installs over ZFS Master and keeps your settings
- Supports Unraid 6.9.2 and newer
- Replicate datasets to another pool or ZFS Master NG server, now or on a schedule
- A schedule can keep only its newest snapshots, and so can a receiving server
- Snapshots Admin filters and sorts, and shows a snapshot's files or changes
- Destroy, rollback and snapshot delete show what they will remove first
- Convert clones files where the pool can, and checks the copy before deleting
- Rewrite Files (Unraid 7.3+) rewrites a dataset's files so new settings apply
- Optional alerts for pool health problems and stale snapshots
- Diagnostics in Settings makes a zip for bug reports, with dataset names as tokens
- A stuck ZFS no longer hangs the Main page or Snapshots Admin
- Dialogs and Snapshots Admin follow the Unraid theme
- A failed upgrade leaves the installed version untouched

## 2026.11.15.1 (beta)

- Replicate can now send a copy to another Unraid server running ZFS Master NG: choose it under Server
- Settings makes this server's SSH key and keeps a list of servers it sends to, with each one's host key pinned
- Each server in that list shows the one line to add on the other server, and Test makes the dataset the copies go into there
- Accept Replicas Into's setup is now numbered steps, and Sender Keys shows in red any line not limited to replication
- Diagnostics now cover the sending side: this server's key fingerprint, and the servers it sends to as tokens
- A diagnostics zip no longer reports its own run as a stuck job, and the time zone shows as an offset
- Stale Snapshot Alerts leave out the children of a dataset the exclusion pattern hides, as the Main tab does
- Settings help reads as short lists, and Pool Health Alerts' Off now says that no checks run

## 2026.11.14.1 (beta)

- New Diagnostics section in Settings: Generate makes a zip for bug reports
- Dataset, snapshot and folder names in the zip become tokens; pool names stay
- Unraid's own diagnostics can go in the zip too, as Unraid made them
- The newest three zips are kept in /boot/logs
- If the page won't load, run the diagnostics script in a terminal
- New Debug Log setting logs every command the plugin runs and how it ended
- Settings shows the installed plugin version at the top
- On phones, a section's last setting no longer sits on its border

## 2026.11.11.3 (beta)

- Table text wraps instead of being cut off (Health, long pool names, errors)
- On Unraid 7.4, rows open the file manager from a folder, like Unraid's own pool rows

## 2026.11.11.2 (beta)

- The snapshot count shows on phones and small windows

## 2026.11.11.1 (beta)

- Replicate a dataset to another pool, in the background
- The row shows how far it got; a notification says when it finishes
- Each run sends only the changes since the last one
- Copies stay read-only and unmounted; a volume's copy is no block device
- Accept copies from other servers; sending to them comes in a later beta
- Pool Info shows which Unraid versions can import the pool
- Upgrade Pool turns on only what the pool's compatibility setting allows
- The Main table lines up with Unraid's pool tables; new Size Units setting
- Long names wrap instead of pushing the columns; row icons sit level
- A setting holding a stray non-UTF-8 byte no longer empties the page

## 2026.11.08.1 (beta)

- Rewrite Files (Unraid 7.3+) rewrites a dataset's files so new settings apply
- It runs in the background; a notification says when it finishes
- Keeping birth times is optional, and warns before it changes the pool
- A stuck ZFS can no longer hang the Main page or Snapshots Admin
- Convert reviews first and says why files would be copied, not cloned
- Convert warns when a first clone limits older Unraid to read-only
- Row icons, the fold box and Refresh work from the keyboard
- Keyboard focus stays on the same control when the page refreshes

## 2026.11.07.1 (beta)

- Snapshots Admin can filter and sort, and include child datasets' snapshots
- Browse a snapshot's files, or see what changed since it
- Destroy, delete and rollback reviews flag Sanoid/Syncoid snapshots and the boot pool
- A destroy or rollback review stops if the mount list can't be read
- New snapshot names can use UTC time
- Optional alerts for pool health problems and stale snapshots
- Convert clones files instead of copying where the pool supports block cloning
- Convert progress stays on its row, and huge folders no longer exhaust memory
- Row details show in full on phones and open from the keyboard
- Very long row details fit the window, in columns or slightly smaller
- The expand box is a pixel larger, with a gap before the name
- Snapshot browse and changes say why when ZFS can't answer

## 2026.11.06.1 (beta)

- Dialogs follow the Unraid theme: every pop-up takes the page's colours and Unraid's own buttons, on 6.9.2 to 7.x and all four themes
- Snapshots Admin is laid out like the settings pages, with held and deferred badges, the snapshot count and space used, and a message when a dataset has none
- Delete selected shows how many snapshots are ticked and stays off when none are; every snapshot action reports its result, even when the request fails
- The minus and plus icons fold a dataset; the drive icon shows its details
- Compress Ratio showed 0.01 for every dataset; it now reads as ZFS prints it, such as 1.16x
- A failed Create Dataset shows its error inside the dialog, and a dataset created with a problem still appears on the Main tab
- Pool size, used and free read like dataset sizes (1.1 TiB), and a faulted pool shows a dash instead of 0 B
- Notifications are plain text, so Discord and email no longer show HTML tags
- Errors read as one line in dialogs, notifications and the system log, and keep accented characters whole
- A zfs command that fails without output, such as one stopped by the time limit, shows a warning instead of an empty pool
- The convert prompt explains what happens to the folder

## 2026.11.05.1 (beta)

- Renamed to ZFS Master NG. It installs over ZFS Master, either the original or the 7.3 fork, and keeps your settings
- Supports Unraid 6.9.2 and newer
- A failed download or upgrade now leaves the installed version and its files on the flash drive untouched
- The old background daemon is stopped only after an upgrade succeeds, and it no longer comes back on page load
- Destroy, rollback and bulk snapshot delete show everything they will remove before they run, and stop if anything changed since you looked
- Clones, holds and pool roots are refused with the reason, instead of failing partway
- A "dataset is busy" error names the container or process using the dataset
- Admin actions and their errors go to the Unraid system log
- Settings are grouped into collapsible sections, every setting and create option has a one-line tooltip, and the help text is rewritten
- Dates use the Unraid display format
- The Create Dataset dialog is laid out like the settings page and follows the Unraid theme
- Create Dataset: read only, sync and case sensitivity inherit from the parent unless you set them, new parents get the share owner, an existing name is refused, and encryption needs a passphrase
- Dialogs follow the Unraid theme on 7.1 and later, and SweetAlert2 is updated to 11.26.25
- Works alongside other plugins on the Main tab: it no longer changes their requests, sits below the boot device, and keeps its refresh time and buttons on its title line
- A pool whose snapshots can't be read no longer blanks the others, and its rows say so. A pool that doesn't answer is retried less often, up to every 15 minutes
- Lazy loading is on unless you turned it off
- Collapsing a dataset also collapses its directories, the pool's root row stays visible, and the snapshot icons line up down the column
- On phones, the table scrolls in its own box and the plugin name stays on one line
- Shares and datasets with spaces in their names can be managed and converted
- Converting a directory keeps hardlinks and ACLs, checks the copy before it removes the original, and says where the data is if it can't finish
- Forced delete and convert refuse a directory with a mount inside it
- Saved Lua exclusion patterns keep working, and an invalid pattern is reported
- Destructive Mode is enforced on the server for rollbacks past newer snapshots and for recursive snapshot destroy
- Saving settings on a full flash drive no longer loses them, and adding or removing a directory listing entry keeps the others
- A setting Unraid would read back differently is refused with the reason, instead of being saved changed

## 2026.09.25

- Fix - Load inventory directly over HTTP without depending on Nchan, Unraid API, or the background daemon
- Fix - Preserve progressive snapshot loading, refresh intervals, and manual refresh mode
- Fix - Refresh the inventory after successful actions, including popup actions
- Fix - Remove unnecessary nginx reloads during plugin installation and removal
- Fix - Show status for disabled refresh, failed requests, missing data, and connection errors
- Fix - Tolerate unavailable or corrupt browser cache without stopping live rendering
- Fix - Clear the daemon filesystem stat cache before checking refresh and configuration changes
- Fix - Rebuild the archive from current source, including the popup CSRF fixes

## 2026.09.03

- Fix - Replaced Lua channel-program inventory with machine-readable OpenZFS CLI queries
- Fix - Correct dataset hierarchy, root-dataset snapshots, lazy snapshot totals, and query error reporting
- Fix - Dataset, snapshot, encryption, property, and directory operations use argument-safe process execution
- Fix - Snapshot delete reporting, rename support, and explicit rollback of newer snapshots
- Fix - PHP 8.4 compatibility, daemon resilience, output escaping, and request validation
- Fix - Unraid 7.3.2 packaging, CSRF integration, Nchan startup, and installer handling

## 2024.12.08

- Add - Config for pulling ZnapZend plans
- Fix - Refresh and settings icon
- Fix - Corner case if no information is loaded

## 2024.11.17

- Add - ZnapZend plans information

## 2024.11.11.87

- Fix - Lazy load bug

## 2024.11.11

- Fix - Style for Unraid 7
- Add - Properties extraction for ZFS Volumes
- Fix - for folder listing corner cases

## 2024.05.05

- Fix - Malicious content in SweetAlert2 package. Thanks @Ubsefor
- Add - Initial support for ZFS Vols (Just detection, more is coming)
- Fix - Exclussion patterns keywords

## 2024.03.31

- Fix - Compatibility with 6.13 beta
- Change - Convert to dataset reporting on dataset row
- Add - Unraid notifications for Convert to Dataset
- Fix - for folder listing corner cases
- Fix - for zvols

## 2024.03.03

- Fix - Dataset name validation before convertion
- Fix - rsync command for folders with whitespaces or special characters
- Fix - Errors on empty exclusion patterns
- Add - Compatibility with 6.13 beta

## 2024.02.15

- Fix - Directory Listing not Working

## 2024.02.10

- Add - "-X" option for Connvert Dataset rsync command 
- Fix - Directory Listing detecting datasets as folders

## 2024.02.09

- Add - Convert directory to dataset functionality
- Add - Written property for snapshots
- Add - Directory listing for root datasets
- Fix - Tabbed view support
- Fix - Configuration file associated errors
- Fix - Units nomenclature
- Fix - Pool information parsing errors
- Remove - Unraid Notifications 

## 2023.12.08

- Add - Directory Listing functionality
- Fix - Optimize multiple operations

## 2023.12.04

- Fix - Used and Free % bars/texts are now consistent with unraid theme and config
- Fix - Set time format for the last refresh to short date and time
- Fix - Detect Pools with used % under 0%
- Fix - ZPool regex not caching some pools with dots or Underscore in the name

## 2023.10.07

- Add - Cache last data in Local Storage when using "no refresh"
- Fix - Dataset admin Dialog - Error on select all datasets 
- Fix - Multiple typos
- Fix - Special condition crashing the backend
- Fix - Status refresh on Snapshots admin dialog
- Change - Date format across multiple dialogs
- Change - Local Storage for datasets and pools view options

## 2023.09.27

- Change - "No refresh" option now doesn't load information on page refresh
- Fix - Dynamic Config reload

## 2023.09.25

- Fix - Config load 
- Fix - Exclusion patterns for datasets with spaces
- Fix - Destroy dataset functionality

## 2023.09.25

- Add - Lazy load functionality
- Add - Nchan for updates
- Add - Refresh options (Including On demand)
- Add - Last refresh timestamp
- Add - Dynamic refresh after an operation
- Change - Migration to zfs programs for most operations
- Change - Quota setting on Create Dataset Dialog
- Change - Notifications and messages improvement
- Change - Edit datasets UI as a dropdown menu
- Fix - Dataset passphrase input not masked
- Fix - ZPool regex not caching some pools
- Fix - Dataset passphrase size difference
- Fix - Multiple typos
- Fix - PHP 8 Compatibility

## 2023.07.04

- Fix - Dataset names with spaces not being properly handled

## 2023.04.03

- Add - Snapshots admin UI
- Add - Rename datasets UI
- Add - Edit datasets UI
- Add - unRaid 6.12 compatiblity 
- Add - Lazy load for snapshots admin UI
- Fix - Improve PHP 8 Compatibility

## 2023.03.07

- Fix - PHP 8 Upgrades
- Change - Sanpshots admin UI
- Add - Rename datasets capabilities
- Add - Lazy load for snapshots admin UI

## 2023.02.28

- Fix - PHP 8 Upgrades
- Fix - Export pool command
- Fix - Error on parsing dataset origin property

## 2022.12.04

- Fix - Error on counting childs

## 2022.11.12

- Fix - Error on dialogs and input controls
- Add - Clone capabilities for snapshots
- Add - Promote capabilities for datasets

## 2022.11.05

- Fix - Error on pools with snapshots but without datasets
- Fix - Dialogs not sizing properly
- Add - Snapshot Batch Deletion

## 2022.08.21

- Change - UI into "folder" structure
- Add - Support for ZFS Encryption
- Add - Unlock and Lock actions for encrypted datasets
- Fix - Error on unRaid 6.9.2 associated with session management

## 2022.08.02

- Warning - Please Update your exclusion pattern!
- Add - Browse Button for Datasets
- Add - Support for listing volumes!!
- Add - Lua script backend for loading dataset information
- Change - Exclusion pattern for datasets (Please check http://lua-users.org/wiki/PatternsTutorial)
- Change - UI columns re-organized to the unraid way (sort of)

## 2022.04.13

- Add - Dataset Snapshot Creation Option
- Add - Settings for Snapshot Creation (pattern and prefix)
- Change - "Destroy" and "Snapshots" buttons merged to "Actions"

## 2022.04.10

- Add - Dataset Snapshot management (rollback, hold, release, destroy)
- Fix - Installation script bug

## 2022.04.08

- Add - Set permissions for new Datasets

## 2021.11.09

- Add - List of current Datasets at Dataset Creation
- Add - Option for export a Pool (In construction)
- Fix - Compatibility with unRAID RC versions

## 2021.10.08

- Add - SweetAlert2 for notifications
- Add - Refresh and Settings Buttons
- Add - Mountpoint information for Pools
- Add - Configurable Settings for Refresh Time, Destructive Mode, Dataset Exclusions, Alert Max Days Snapshot Icon 
- Fix - Compatibility with Other Themes (Dark, Grey, etc.)
- Fix - Improper dataset parsing
- Fix - Regex warnings
- Fix - UI freeze error on some system at destroying a Dataset
- Remove - Unassigned Devices Plugin dependency

## 2021.10.04

- Initial Release.
