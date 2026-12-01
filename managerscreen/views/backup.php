<div class="panel panel-default">
    <div class="panel-heading"><strong>1. Download backup</strong></div>
    <div class="panel-body">
        <p>
            Saves all managers and allowed groups to a file (now <?php echo count($managers); ?> managers,
            <?php echo count($groups); ?> groups). The call log is not included.
            The file lists your extensions and call rules, so store it privately.
        </p>
        <form method="post" action="<?php echo ms_h(ms_url('backup')); ?>">
            <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
            <button type="submit" class="btn btn-primary" name="ms_action" value="export">Download backup</button>
        </form>
    </div>
</div>

<div class="panel panel-default">
    <div class="panel-heading"><strong>2. Restore backup</strong></div>
    <div class="panel-body">
        <p class="text-danger">
            Restoring <strong>replaces all</strong> managers and groups. Anything not in the backup is removed.
        </p>
        <form method="post" enctype="multipart/form-data" action="<?php echo ms_h(ms_url('backup')); ?>">
            <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
            <div class="form-group">
                <label for="ms-backup-file">Backup file (.json)</label>
                <input type="file" id="ms-backup-file" name="backup_file" accept=".json,application/json" required>
            </div>
            <button type="submit" class="btn btn-default" name="ms_action" value="restore_preview">Preview restore</button>
        </form>

        <h4>Automatic restore points</h4>
        <p>
            The current settings are saved automatically before a restore, delete, copy or import.
            The newest <?php echo (int) $keep; ?> are kept. Other edits do not create a restore point.
            They are stored on this server and deleted if the module is uninstalled.
        </p>
        <?php if (!$snapshots) { ?>
            <p class="help-block">No restore points yet.</p>
        <?php } else { ?>
            <table class="table table-condensed">
                <thead><tr><th>Saved</th><th>Settings as they were</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($snapshots as $snapshot) { ?>
                    <tr>
                        <td><?php echo ms_h($snapshot['created']); ?></td>
                        <td><?php echo ms_h($snapshot['reason']); ?></td>
                        <td>
                            <form method="post" action="<?php echo ms_h(ms_url('backup')); ?>" class="ms-inline">
                                <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
                                <input type="hidden" name="snapshot" value="<?php echo (int) $snapshot['id']; ?>">
                                <button type="submit" class="btn btn-default btn-sm" name="ms_action" value="restore_preview">Preview restore</button>
                            </form>
                        </td>
                    </tr>
                <?php } ?>
                </tbody>
            </table>
        <?php } ?>

        <?php if ($restore && $restore['errors']) { ?>
            <div class="alert alert-danger" style="margin-top: 15px;">
                <strong>This backup cannot be restored.</strong>
                <ul>
                    <?php foreach ($restore['errors'] as $error) { ?><li><?php echo ms_h($error); ?></li><?php } ?>
                </ul>
            </div>
        <?php } elseif ($restore) {
            $diff = $restore['diff'];
            $file = $restore['data'];

            // Numbers in the backup that are not extensions on this server.
            $unknown = array();
            foreach ($file['managers'] as $m) {
                foreach (array_merge(array($m['extension'], $m['assistant']), $m['allowed_extensions']) as $number) {
                    if (!isset($users[$number])) {
                        $unknown[$number] = true;
                    }
                }
            }
            foreach ($file['groups'] as $group) {
                foreach ($group['members'] as $number) {
                    if (!isset($users[$number])) {
                        $unknown[$number] = true;
                    }
                }
            }
        ?>
            <h4 id="ms-preview">Restore preview</h4>
            <p>
                Backup made: <?php echo ms_h($file['created']); ?>, module version <?php echo ms_h($file['module_version']); ?>.
                It has <?php echo count($file['managers']); ?> managers and <?php echo count($file['groups']); ?> groups.
            </p>

            <?php if ($unknown) { ?>
                <div class="alert alert-warning">
                    These numbers are not extensions on this server: <?php echo ms_h(implode(', ', array_keys($unknown))); ?>
                </div>
            <?php } ?>

            <?php if (!$diff['changed']) { ?>
                <p>The backup matches the current settings. There is nothing to restore.</p>
            <?php } else { ?>
                <table class="table table-bordered">
                    <thead><tr><th></th><th>Added</th><th>Changed</th><th>Removed</th></tr></thead>
                    <tbody>
                    <?php foreach (array('managers' => 'Managers', 'groups' => 'Groups') as $key => $title) { ?>
                        <tr>
                            <th><?php echo ms_h($title); ?></th>
                            <?php foreach (array('added', 'changed', 'removed') as $kind) { ?>
                                <td><?php echo ms_h($diff[$key][$kind] ? implode(', ', $diff[$key][$kind]) : '-'); ?></td>
                            <?php } ?>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                <?php if ($diff['needs_apply']) { ?>
                    <p class="text-warning">Manager or assistant numbers change, so click Apply Config afterwards.</p>
                <?php } ?>
                <form method="post" action="<?php echo ms_h(ms_url('backup')); ?>"
                      onsubmit="return confirm('Replace all current managers and groups with this backup?');">
                    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
                    <input type="hidden" name="backup" value="<?php echo ms_h(base64_encode($restore['text'])); ?>">
                    <input type="hidden" name="fingerprint" value="<?php echo ms_h($restore['fingerprint']); ?>">
                    <button type="submit" class="btn btn-danger" name="ms_action" value="restore_apply">Restore this backup</button>
                </form>
            <?php } ?>
        <?php } ?>
    </div>
</div>

<details class="panel panel-default"<?php echo $import_open ? ' open' : ''; ?>>
    <summary class="panel-heading" style="cursor: pointer; display: list-item;">
        <strong>3. Import old rules (extensions_custom.conf)</strong>
    </summary>
    <div class="panel-body">
        <p>
            Adds new managers only; managers that already exist are skipped. Mainly for the first setup.
            Paste your rules and preview them first. Nothing is saved until you click Import.
        </p>
        <form method="post" action="<?php echo ms_h(ms_url('backup')); ?>">
            <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
            <textarea class="form-control" name="config" rows="14" style="font-family: monospace;" required><?php echo ms_h($config); ?></textarea>
            <p style="margin-top: 10px;">
                <button type="submit" class="btn btn-default" name="ms_action" value="import_preview">Preview import</button>
                <?php if ($preview && $preview['managers']) { ?>
                    <button type="submit" class="btn btn-primary" name="ms_action" value="import_apply">Import</button>
                <?php } ?>
            </p>
        </form>

        <?php if ($preview) { ?>
            <?php if ($preview['warnings']) { ?>
                <div class="alert alert-warning">
                    <ul>
                        <?php foreach ($preview['warnings'] as $warning) { ?><li><?php echo ms_h($warning); ?></li><?php } ?>
                    </ul>
                </div>
            <?php } ?>
            <?php if (!$preview['managers']) { ?>
                <p>No screening rules were found.</p>
            <?php } else { ?>
                <table class="table table-striped">
                    <thead><tr><th>Manager</th><th>Assistant</th><th>Internal</th><th>External</th><th>Allowed callers (besides the assistant)</th></tr></thead>
                    <tbody>
                    <?php foreach ($preview['managers'] as $m) { ?>
                        <tr>
                            <td><?php echo ms_h(ms_label($m['extension'], $users)); ?></td>
                            <td><?php echo ms_h(ms_label($m['assistant'], $users)); ?></td>
                            <td><?php echo $m['screen_internal'] ? 'Screened' : 'Not screened'; ?></td>
                            <td><?php echo $m['screen_external'] ? 'Screened' : 'Not screened'; ?></td>
                            <td><?php echo ms_h($m['allowed_extensions'] ? implode(', ', $m['allowed_extensions']) : '-'); ?></td>
                        </tr>
                    <?php } ?>
                    </tbody>
                </table>
                <div class="alert alert-info">
                    "External: Screened" covers every external call that reaches the extension, including all IVRs and
                    direct inbound routes, not only the IVRs named in your old rules.
                </div>
            <?php } ?>
        <?php } ?>
    </div>
</details>
