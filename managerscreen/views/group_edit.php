<h2><?php echo $form['id'] ? 'Edit Group' : 'Add Group'; ?></h2>
<form method="post" action="<?php echo ms_h(ms_url('group_edit')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <input type="hidden" name="ms_action" value="save_group">
    <input type="hidden" name="id" value="<?php echo (int) $form['id']; ?>">
    <div class="form-group">
        <label for="ms-name">Group name</label>
        <input type="text" class="form-control" id="ms-name" name="name" maxlength="100" required
               value="<?php echo ms_h($form['name']); ?>">
    </div>
    <h3>Members</h3>
    <?php echo ms_picker('members', $users, $form['members']); ?>
    <p>
        <button type="submit" class="btn btn-primary">Save</button>
        <a class="btn btn-default" href="<?php echo ms_h(ms_url('groups')); ?>">Cancel</a>
    </p>
</form>
