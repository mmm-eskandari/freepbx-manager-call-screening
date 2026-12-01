<p>
    <a class="btn btn-primary" href="<?php echo ms_h(ms_url('edit')); ?>">+ Add Manager</a>
</p>

<?php if ($apply['removed']) { ?>
    <div class="alert alert-info">
        Removed since the last Apply Config: <?php echo ms_h(implode(', ', $apply['removed'])); ?>.
        Screening has stopped. Click Apply Config to finish.
    </div>
<?php } ?>

<?php if (!$managers) { ?>
    <p>No protected managers yet. Add one, or import old rules on the <a href="<?php echo ms_h(ms_url('import')); ?>">Backup &amp; Import</a> tab.</p>
<?php } else { ?>
    <table class="table table-striped">
        <thead>
            <tr>
                <th>Manager</th>
                <th>Assistant</th>
                <th>Allowed callers</th>
                <th>Internal</th>
                <th>External</th>
                <th>Mode</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($managers as $m) {
            $allowed = $m['allowed_extensions'];
            foreach ($m['allowed_groups'] as $groupId) {
                if (isset($groups[$groupId])) {
                    $allowed = array_merge($allowed, $groups[$groupId]['members']);
                }
            }
        ?>
            <tr>
                <td>
                    <?php echo ms_h(ms_label($m['extension'], $users)); ?>
                    <?php if (!$m['enabled']) { ?><span class="label label-default">Disabled</span><?php } ?>
                    <?php $pending = isset($apply['status'][$m['extension']]) ? $apply['status'][$m['extension']] : ''; ?>
                    <?php if ($pending === ManagerScreenEngine::PENDING_NEW) { ?>
                        <div><span class="label label-warning">Waiting for Apply Config</span> Calls are not screened yet.</div>
                    <?php } elseif ($pending === ManagerScreenEngine::PENDING_ASSISTANT) { ?>
                        <div><span class="label label-info">Apply Config needed</span> Only the fail-safe still uses the old assistant.</div>
                    <?php } elseif ($pending === ManagerScreenEngine::NOT_IN_DIALPLAN) { ?>
                        <div><span class="label label-danger">Not screened</span> The last Apply Config did not find this extension in the dialplan.</div>
                    <?php } ?>
                    <?php if (!isset($users[$m['extension']])) { ?><span class="label label-danger">Extension not found</span><?php } ?>
                </td>
                <td>
                    <?php echo ms_h(ms_label($m['assistant'], $users)); ?>
                    <?php if (!isset($users[$m['assistant']])) { ?><span class="label label-danger">Extension not found</span><?php } ?>
                </td>
                <td><?php echo $m['screen_internal'] ? count(array_unique($allowed)) : 'Everyone'; ?></td>
                <td><?php echo $m['screen_internal'] ? 'Screened' : 'Not screened'; ?></td>
                <td><?php echo $m['screen_external'] ? 'Screened' : 'Not screened'; ?></td>
                <td>
                    <form method="post" action="<?php echo ms_h(ms_url('managers')); ?>" class="ms-inline">
                        <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
                        <input type="hidden" name="ms_action" value="set_mode">
                        <input type="hidden" name="id" value="<?php echo (int) $m['id']; ?>">
                        <select name="mode" class="form-control" onchange="this.form.submit()">
                            <?php foreach (ManagerScreenEngine::modes() as $key => $label) { ?>
                                <option value="<?php echo ms_h($key); ?>"<?php echo $m['mode'] === $key ? ' selected' : ''; ?>><?php echo ms_h($label); ?></option>
                            <?php } ?>
                        </select>
                    </form>
                </td>
                <td>
                    <a class="btn btn-default btn-sm" href="<?php echo ms_h(ms_url('edit', array('id' => $m['id']))); ?>">Edit</a>
                    <?php if (count($managers) > 1) { ?>
                        <a class="btn btn-default btn-sm" href="<?php echo ms_h(ms_url('copy', array('id' => $m['id']))); ?>">Copy rules</a>
                    <?php } ?>
                    <a class="btn btn-default btn-sm" href="<?php echo ms_h(ms_url('edit', array('duplicate' => $m['id']))); ?>">Duplicate</a>
                    <form method="post" action="<?php echo ms_h(ms_url('managers')); ?>" class="ms-inline"
                          onsubmit="return confirm('Remove screening for this manager?');">
                        <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
                        <input type="hidden" name="ms_action" value="delete_manager">
                        <input type="hidden" name="id" value="<?php echo (int) $m['id']; ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                    </form>
                </td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
    <p class="help-block">Mode changes take effect immediately. The assistant can always call the manager.</p>
<?php } ?>
