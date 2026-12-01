<p>A group can be allowed for several managers. Editing the group updates all of them.</p>
<p><a class="btn btn-primary" href="<?php echo ms_h(ms_url('group_edit')); ?>">+ Add Group</a></p>

<?php if ($groups) { ?>
    <table class="table table-striped">
        <thead><tr><th>Name</th><th>Members</th><th>Used by managers</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($groups as $group) {
            $usedBy = array();
            foreach ($managers as $m) {
                if (in_array($group['id'], $m['allowed_groups'], true)) {
                    $usedBy[] = $m['extension'];
                }
            }
        ?>
            <tr>
                <td><?php echo ms_h($group['name']); ?></td>
                <td><?php echo ms_h(implode(', ', $group['members'])); ?></td>
                <td><?php echo ms_h($usedBy ? implode(', ', $usedBy) : '-'); ?></td>
                <td>
                    <a class="btn btn-default btn-sm" href="<?php echo ms_h(ms_url('group_edit', array('id' => $group['id']))); ?>">Edit</a>
                    <form method="post" action="<?php echo ms_h(ms_url('groups')); ?>" class="ms-inline"
                          onsubmit="return confirm('Delete this group? Its members lose any access the group gave them.');">
                        <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
                        <input type="hidden" name="ms_action" value="delete_group">
                        <input type="hidden" name="id" value="<?php echo (int) $group['id']; ?>">
                        <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                    </form>
                </td>
            </tr>
        <?php } ?>
        </tbody>
    </table>
<?php } ?>
