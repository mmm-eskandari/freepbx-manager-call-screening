<p>See what the saved rules would do. No call is placed.</p>
<form method="get" action="config.php">
    <input type="hidden" name="display" value="managerscreen">
    <input type="hidden" name="view" value="tester">
    <div class="form-group">
        <label for="ms-source">Call type</label>
        <select class="form-control" id="ms-source" name="source">
            <?php foreach (ManagerScreenEngine::sources() as $key => $label) { ?>
                <option value="<?php echo ms_h($key); ?>"<?php echo $input['source'] === $key ? ' selected' : ''; ?>><?php echo ms_h($label); ?></option>
            <?php } ?>
        </select>
    </div>
    <div class="form-group">
        <label for="ms-caller">Caller number</label>
        <input type="text" class="form-control" id="ms-caller" name="caller" required
               value="<?php echo ms_h($input['caller']); ?>">
        <p class="help-block">For a blind transfer, enter the extension that does the transfer.</p>
    </div>
    <div class="form-group">
        <label for="ms-manager">Manager</label>
        <select class="form-control" id="ms-manager" name="manager" required>
            <option value="">Choose...</option>
            <?php foreach ($managers as $m) { ?>
                <option value="<?php echo ms_h($m['extension']); ?>"<?php echo $input['manager'] === (string) $m['extension'] ? ' selected' : ''; ?>><?php echo ms_h(ms_label($m['extension'], $users)); ?></option>
            <?php } ?>
        </select>
    </div>
    <button type="submit" class="btn btn-primary">Test</button>
</form>

<?php if ($result) {
    $allowed = $result['action'] === ManagerScreenEngine::ALLOW;
?>
    <div class="alert alert-<?php echo $allowed ? 'success' : 'warning'; ?>" style="margin-top: 15px;">
        <h4><?php echo ms_h(($allowed ? 'Allowed: rings ' : 'Redirected to ') . ms_label($result['destination'], $users)); ?></h4>
        <p>Reason: <?php echo ms_h(ManagerScreenEngine::reasonText($result['reason'])); ?></p>
    </div>
    <p class="help-block">
        This tests the rules only. It cannot detect pending Apply Config changes, old rules elsewhere,
        or routes that skip the manager's extension, such as ring groups.
    </p>
<?php } ?>
