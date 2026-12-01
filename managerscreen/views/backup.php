<h2>Back up settings</h2>
<p>
    Download all managers and allowed groups as a file. The call log is not included.
    The file lists your extensions and call rules, so store it privately.
</p>
<p>Now: <?php echo count($managers); ?> managers, <?php echo count($groups); ?> groups.</p>
<form method="post" action="<?php echo ms_h(ms_url('backup')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <button type="submit" class="btn btn-primary" name="ms_action" value="export">Download backup</button>
</form>

<hr>
<h2>Restore settings</h2>
<p>
    Restoring <strong>replaces all</strong> managers and groups with the contents of the file.
    Anything not in the file is removed. Download a backup of the current settings first.
</p>
<form method="post" enctype="multipart/form-data" action="<?php echo ms_h(ms_url('backup')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <div class="form-group">
        <label for="ms-backup-file">Backup file (.json)</label>
        <input type="file" id="ms-backup-file" name="backup_file" accept=".json,application/json" required>
    </div>
    <button type="submit" class="btn btn-default" name="ms_action" value="restore_preview">Preview restore</button>
</form>

<?php if ($restore && $restore['errors']) { ?>
    <div class="alert alert-danger" style="margin-top: 15px;">
        <strong>This file cannot be restored.</strong>
        <ul>
            <?php foreach ($restore['errors'] as $error) { ?><li><?php echo ms_h($error); ?></li><?php } ?>
        </ul>
    </div>
<?php } elseif ($restore) {
    $diff = $restore['diff'];
    $file = $restore['data'];

    // Numbers in the file that are not extensions on this server.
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
    <h3>Preview</h3>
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
        <p>The file matches the current settings. There is nothing to restore.</p>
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
            <p class="text-warning">Manager or assistant numbers change, so Apply Config will be needed.</p>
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
