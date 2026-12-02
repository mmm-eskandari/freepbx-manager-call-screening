<form method="get" action="config.php" class="ms-filters">
    <input type="hidden" name="display" value="managerscreen">
    <input type="hidden" name="view" value="audit">
    <select class="form-control" name="event">
        <option value="">All events</option>
        <?php foreach (ManagerScreenAudit::events() as $key => $label) { ?>
            <option value="<?php echo ms_h($key); ?>"<?php echo $filters['event'] === $key ? ' selected' : ''; ?>><?php echo ms_h($label); ?></option>
        <?php } ?>
    </select>
    <select class="form-control" name="user">
        <option value="">All users</option>
        <?php foreach ($audit_users as $name) { ?>
            <option value="<?php echo ms_h($name); ?>"<?php echo $filters['user'] === $name ? ' selected' : ''; ?>><?php echo ms_h($name); ?></option>
        <?php } ?>
    </select>
    <input type="text" class="form-control" name="text" placeholder="Search subject or details" value="<?php echo ms_h($filters['text']); ?>">
    From <input type="date" class="form-control" name="from" value="<?php echo ms_h($filters['from']); ?>">
    To <input type="date" class="form-control" name="to" value="<?php echo ms_h($filters['to']); ?>">
    <button type="submit" class="btn btn-default">Filter</button>
</form>

<form method="post" action="<?php echo ms_h(ms_url('audit')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <?php foreach ($filters as $key => $value) { ?>
        <input type="hidden" name="<?php echo ms_h($key); ?>" value="<?php echo ms_h($value); ?>">
    <?php } ?>
    <button type="submit" class="btn btn-default" name="ms_action" value="export_audit"<?php echo $total ? '' : ' disabled'; ?>>Export to CSV</button>
    <span class="help-block ms-inline">Exports the entries matching the filter above (click Filter first), up to <?php echo number_format(ManagerScreenAudit::MAX_ROWS); ?>.</span>
</form>

<p><?php echo (int) $total; ?> entries. Entries older than <?php echo (int) $audit_days; ?> days are deleted.</p>
<table class="table table-striped table-condensed">
    <thead>
        <tr><th>Time</th><th>User</th><th>Event</th><th>Subject</th><th>Details</th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $row) { ?>
        <tr>
            <td><?php echo ms_h($row['created']); ?></td>
            <td><?php echo ms_h($row['username']); ?><?php echo $row['ip'] !== '' ? ' <small class="text-muted">' . ms_h($row['ip']) . '</small>' : ''; ?></td>
            <td><?php echo ms_h(ManagerScreenAudit::eventLabel($row['event'])); ?></td>
            <td><?php echo ms_h($row['subject']); ?></td>
            <td><?php echo ms_h($row['details']); ?></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
<p class="help-block">Shows changes made on this page, plus Apply Config. It does not show calls; see the Call Log tab.
    Changes made directly in the database or by restoring a FreePBX backup are not recorded.</p>

<?php if ($page_count > 1) { ?>
    <p>
        <?php if ($page_number > 1) { ?>
            <a class="btn btn-default" href="<?php echo ms_h(ms_url('audit', $filters + array('p' => $page_number - 1))); ?>">Newer</a>
        <?php } ?>
        Page <?php echo (int) $page_number; ?> of <?php echo (int) $page_count; ?>
        <?php if ($page_number < $page_count) { ?>
            <a class="btn btn-default" href="<?php echo ms_h(ms_url('audit', $filters + array('p' => $page_number + 1))); ?>">Older</a>
        <?php } ?>
    </p>
<?php } ?>
