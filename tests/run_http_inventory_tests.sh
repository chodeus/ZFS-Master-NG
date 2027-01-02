#!/bin/sh
# Run in an isolated mount namespace as root; nothing is installed into Unraid.
# Usage: unshare --mount --propagation private sh tests/run_http_inventory_tests.sh /path/to/php
set -eu
if [ "$(readlink /proc/self/ns/mnt)" = "$(readlink /proc/1/ns/mnt)" ]; then
    echo 'Refusing to run outside a private mount namespace' >&2
    exit 1
fi
zfsm_php=$1
zfsm_repo=$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)
mount -t tmpfs tmpfs /tmp
# impact_test.php writes under /mnt/user, which on an Unraid host holds the user shares.
mkdir -p /mnt/user
mount -t tmpfs tmpfs /mnt/user
# preview_test.php, discard_preview_test.php, switch_test.php, switch_key_test.php, switch_back_test.php, switch_back_key_test.php, switch_permanent_test.php and dataset_stops_test.php make folders under /mnt/zfsm-preview, where on an Unraid host snapshot previews mount.
mkdir -p /mnt/zfsm-preview
mount -t tmpfs tmpfs /mnt/zfsm-preview
# Every zfsmLog call, and each script a test starts, appends to /var/log/zfs.master.log: never the host's.
mount -t tmpfs tmpfs /var/log
# install_lock_test.php removes the install lock in /var/run and puts a folder in its place: never the host's.
mount -t tmpfs tmpfs /var/run
# The diagnostics tests write zips into /boot/logs and remove them: never the host's.
mkdir -p /boot/logs
mount -t tmpfs tmpfs /boot/logs
# diagnostics_bundle_test.php writes the plugin's saved settings and removes them: never the host's.
mkdir -p /boot/config
mount -t tmpfs tmpfs /boot/config
mkdir -p /tmp/zfsm-http-test/webGui/include /tmp/zfsm-http-test/plugins /tmp/zfsm-bin
ln -s "$zfsm_repo/zfs.master" /tmp/zfsm-http-test/plugins/zfs.master
ln -s "$zfsm_repo/tests/fixtures/unraid/Helpers.php" /tmp/zfsm-http-test/webGui/include/Helpers.php
ln -s "$zfsm_repo/tests/fixtures/unraid/publish_forbidden.php" /tmp/zfsm-http-test/webGui/include/publish.php
cp "$zfsm_repo/tests/fixtures/bin/zfs" "$zfsm_repo/tests/fixtures/bin/zpool" /tmp/zfsm-bin/
chmod +x /tmp/zfsm-bin/zfs /tmp/zfsm-bin/zpool
export ZFSM_TEST_DOCROOT=/tmp/zfsm-http-test ZFSM_TEST_BIN_DIR=/tmp/zfsm-bin
touch /tmp/publishPaused
for mode in full lazy pool invalid missing gone pool_failure snapshot_failure refresh_paused preview preview_inherited preview_inherited_plain preview_unread switch switch_inherited switch_inherited_plain; do
    "$zfsm_php" -n "$zfsm_repo/tests/inventory_route_test.php" "$mode"
done
"$zfsm_php" -n "$zfsm_repo/tests/inventory_timeout_test.php"
ZFSM_TEST_LOG=/tmp/zfsm-backend-commands.log "$zfsm_php" -n ${ZFSM_TEST_POSIX:+-d "extension=$ZFSM_TEST_POSIX"} "$zfsm_repo/tests/backend_logic_test.php"
for gate in rollback_newer destroy_recursive destroy_dataset rename_dataset edit_property make_permanent convert preview_schedule_convert edit_with_mode rename_snapshot note_snapshot rollback_plain destroy_plain destroy_several destroy_several_dataset destroy_unreviewed snapshot_route_dataset newer_with_mode invalid_exclusion lua_exclusion encrypt_no_passphrase encrypt_other_value encrypt_inherit_passphrase preview_destroy preview_rollback diff_snapshot preview_convert accept_inside_pool accept_pool_top accept_padded accept_missing accept_unread keep_read keep_unread snapname_refused snapname_read snapname_blank names names_excluded names_unread; do
    "$zfsm_php" -n "$zfsm_repo/tests/admin_gate_test.php" "$gate"
done
"$zfsm_php" -n "$zfsm_repo/tests/impact_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/containers_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/vms_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/rollback_use_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/encoding_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/snapshot_files_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/snapshot_notes_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/alerts_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/size_format_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/plugin_log_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/install_lock_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/diagnostics_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/diagnostics_bundle_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/diagnostics_page_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/rewrite_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/dataset_key_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/replicate_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/replicate_clone_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/replica_clone_server_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/replicate_host_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_times_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_downgrade_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_snapshot_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_commands_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_convert_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_unchanged_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_sends_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_copies_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_leave_out_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_scope_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_run_now_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_call_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_copies_server_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_dialog_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_folder_dialog_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/take_over_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/preview_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/discard_preview_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/switch_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/switch_back_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/switch_key_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/switch_back_key_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/switch_permanent_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/dataset_stops_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/take_over_host_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/take_over_again_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/array_checks_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/schedule_notify_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/notify_guide_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/keep_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/keep_shown_test.php"
# replica-serve.php fixes PATH, so the zfs it runs is the first on that PATH: this fake, only while its test runs.
mount -t tmpfs tmpfs /usr/local/sbin
cp "$zfsm_repo/tests/fixtures/fixed_path/zfs" /usr/local/sbin/zfs
chmod +x /usr/local/sbin/zfs
"$zfsm_php" -n "$zfsm_repo/tests/replica_serve_test.php"
umount /usr/local/sbin
"$zfsm_php" -n "$zfsm_repo/tests/replica_remote_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/pool_features_test.php"
sh "$zfsm_repo/tests/directory_real_fs_test.sh" "$zfsm_php" "$zfsm_repo"
"$zfsm_php" -n "$zfsm_repo/tests/folder_copy_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/folder_every_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/folder_versions_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/folder_unchanged_test.php"
"$zfsm_php" -n "$zfsm_repo/tests/folder_host_test.php"
# Every route admin_route_test.php has, so none is left out of a list kept by hand.
routes=$("$zfsm_php" -n "$zfsm_repo/tests/admin_route_test.php" --list)
[ -n "$routes" ] || { echo 'FAILED: admin_route_test.php --list names no route' >&2; exit 1; }
for route in $routes; do
    "$zfsm_php" -n ${ZFSM_TEST_POSIX:+-d "extension=$ZFSM_TEST_POSIX"} "$zfsm_repo/tests/admin_route_test.php" "$route"
done
