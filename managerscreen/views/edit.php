<h2><?php echo $form['id'] ? 'Edit Manager' : 'Add Manager'; ?></h2>
<?php if (!empty($duplicate_of)) { ?>
    <div class="alert alert-info">Settings copied from <?php echo ms_h($duplicate_of); ?>. Choose the new manager extension, check the settings, then click Save.</div>
<?php } ?>
<form method="post" action="<?php echo ms_h(ms_url('edit')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <input type="hidden" name="ms_action" value="save_manager">
    <input type="hidden" name="id" value="<?php echo (int) $form['id']; ?>">

    <?php foreach (array('extension' => 'Manager extension', 'assistant' => 'Assistant extension') as $field => $title) {
        $options = $users;
        if ($form[$field] !== '' && !isset($options[$form[$field]])) {
            $options[$form[$field]] = '(extension not found)';
        }
    ?>
        <div class="form-group">
            <label for="ms-<?php echo ms_h($field); ?>"><?php echo ms_h($title); ?></label>
            <select class="form-control" id="ms-<?php echo ms_h($field); ?>" name="<?php echo ms_h($field); ?>" required>
                <option value="">Choose...</option>
                <?php foreach ($options as $number => $name) { ?>
                    <option value="<?php echo ms_h($number); ?>"<?php echo (string) $form[$field] === (string) $number ? ' selected' : ''; ?>><?php echo ms_h($number . ' - ' . $name); ?></option>
                <?php } ?>
            </select>
        </div>
    <?php } ?>

    <div class="form-group">
        <label for="ms-mode">Mode</label>
        <select class="form-control" id="ms-mode" name="mode">
            <?php foreach (ManagerScreenEngine::modes() as $key => $label) { ?>
                <option value="<?php echo ms_h($key); ?>"<?php echo $form['mode'] === $key ? ' selected' : ''; ?>><?php echo ms_h($label); ?></option>
            <?php } ?>
        </select>
    </div>

    <?php foreach (array(
        'enabled' => 'Screening enabled',
        'screen_internal' => 'Screen internal callers (only allowed callers get through)',
        'screen_external' => 'Screen external callers (send them to the assistant)',
    ) as $field => $title) { ?>
        <div class="checkbox">
            <label>
                <input type="checkbox" name="<?php echo ms_h($field); ?>" value="1"<?php echo $form[$field] ? ' checked' : ''; ?>>
                <?php echo ms_h($title); ?>
            </label>
        </div>
    <?php } ?>

    <h3>Allowed groups</h3>
    <?php if (!$groups) { ?>
        <p class="help-block">No groups yet. Create them on the Allowed Groups tab.</p>
    <?php } ?>
    <?php foreach ($groups as $group) { ?>
        <div class="checkbox">
            <label>
                <input type="checkbox" name="allowed_groups[]" value="<?php echo (int) $group['id']; ?>"<?php echo in_array($group['id'], array_map('intval', $form['allowed_groups']), true) ? ' checked' : ''; ?>>
                <?php echo ms_h($group['name'] . ' (' . count($group['members']) . ' members)'); ?>
            </label>
        </div>
    <?php } ?>

    <h3>Allowed extensions</h3>
    <?php echo ms_picker('allowed_extensions', $users, $form['allowed_extensions']); ?>
    <p class="help-block">There is no need to select the assistant.</p>

    <button type="submit" class="btn btn-primary">Save</button>
    <a class="btn btn-default" href="<?php echo ms_h(ms_url('managers')); ?>">Cancel</a>
</form>
