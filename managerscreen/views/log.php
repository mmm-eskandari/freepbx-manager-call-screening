<form method="get" action="config.php" class="ms-filters">
    <input type="hidden" name="display" value="managerscreen">
    <input type="hidden" name="view" value="log">
    <select class="form-control" name="manager">
        <option value="">All managers</option>
        <?php foreach ($managers as $m) { ?>
            <option value="<?php echo ms_h($m['extension']); ?>"<?php echo $filters['manager'] === (string) $m['extension'] ? ' selected' : ''; ?>><?php echo ms_h($m['extension']); ?></option>
        <?php } ?>
    </select>
    <input type="text" class="form-control" name="caller" placeholder="Caller number or name" value="<?php echo ms_h($filters['caller']); ?>">
    <select class="form-control" name="action">
        <option value="">All results</option>
        <option value="ALLOW"<?php echo $filters['action'] === 'ALLOW' ? ' selected' : ''; ?>>Allowed</option>
        <option value="REDIRECT"<?php echo $filters['action'] === 'REDIRECT' ? ' selected' : ''; ?>>Redirected</option>
    </select>
    From <input type="date" class="form-control" name="from" value="<?php echo ms_h($filters['from']); ?>">
    To <input type="date" class="form-control" name="to" value="<?php echo ms_h($filters['to']); ?>">
    <button type="submit" class="btn btn-default">Filter</button>
</form>

<form method="post" action="<?php echo ms_h(ms_url('log')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <?php foreach ($filters as $key => $value) { ?>
        <input type="hidden" name="<?php echo ms_h($key); ?>" value="<?php echo ms_h($value); ?>">
    <?php } ?>
    <button type="submit" class="btn btn-default" name="ms_action" value="export_log"<?php echo $total ? '' : ' disabled'; ?>>Export to CSV</button>
    <span class="help-block ms-inline">Exports the entries matching the filter above (click Filter first), up to <?php echo number_format(ManagerScreenLogCsv::MAX_ROWS); ?>.</span>
</form>

<p><?php echo (int) $total; ?> entries. Entries older than <?php echo (int) $log_days; ?> days are deleted.</p>
<table class="table table-striped table-condensed">
    <thead>
        <tr><th>Time</th><th>Manager</th><th>Caller</th><th>Type</th><th>Mode</th><th>Result</th><th>Sent to</th><th>Reason</th></tr>
    </thead>
    <tbody>
    <?php
    $sources = ManagerScreenEngine::sources();
    $modes = ManagerScreenEngine::modes();
    foreach ($rows as $row) {
        $caller = $row['caller'];
        if ($row['source'] === ManagerScreenEngine::SOURCE_TRANSFER) {
            $caller .= ' (transferred ' . $row['caller_id'] . ' ' . $row['caller_name'] . ')';
        } else {
            $caller .= ' ' . $row['caller_name'];
        }
    ?>
        <tr>
            <td><?php echo ms_h($row['created']); ?></td>
            <td><?php echo ms_h($row['manager']); ?></td>
            <td><?php echo ms_h($caller); ?></td>
            <td><?php echo ms_h(isset($sources[$row['source']]) ? $sources[$row['source']] : $row['source']); ?></td>
            <td><?php echo ms_h(isset($modes[$row['mode']]) ? $modes[$row['mode']] : $row['mode']); ?></td>
            <td><?php echo $row['action'] === 'ALLOW' ? 'Allowed' : 'Redirected'; ?></td>
            <td><?php echo ms_h($row['destination']); ?></td>
            <td><?php echo ms_h(ManagerScreenEngine::reasonText($row['reason'])); ?></td>
        </tr>
    <?php } ?>
    </tbody>
</table>
<p class="help-block">The log records where each call was sent, not whether it was answered. Use CDR Reports for that.</p>

<?php if ($page_count > 1) { ?>
    <p>
        <?php if ($page_number > 1) { ?>
            <a class="btn btn-default" href="<?php echo ms_h(ms_url('log', $filters + array('p' => $page_number - 1))); ?>">Newer</a>
        <?php } ?>
        Page <?php echo (int) $page_number; ?> of <?php echo (int) $page_count; ?>
        <?php if ($page_number < $page_count) { ?>
            <a class="btn btn-default" href="<?php echo ms_h(ms_url('log', $filters + array('p' => $page_number + 1))); ?>">Older</a>
        <?php } ?>
    </p>
<?php } ?>
