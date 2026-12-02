<?php
if ($choose_source) { ?>
    <h2>Copy rules</h2>
    <?php if (count($managers) < 2) { ?>
        <p>You need at least two managers to copy rules. <a href="<?php echo ms_h(ms_url('managers')); ?>">Back to Managers</a></p>
    <?php } else { ?>
        <p>Choose the manager whose rules you want to copy. You choose the targets and see a preview in the next step.</p>
        <form method="get" action="config.php" class="form-inline">
            <input type="hidden" name="display" value="managerscreen">
            <input type="hidden" name="view" value="copy">
            <label for="ms-copy-source">Copy from</label>
            <select class="form-control" id="ms-copy-source" name="id">
                <?php foreach ($managers as $m) { ?>
                    <option value="<?php echo (int) $m['id']; ?>"><?php echo ms_h(ms_label($m['extension'], $users)); ?></option>
                <?php } ?>
            </select>
            <button type="submit" class="btn btn-primary">Next</button>
            <a class="btn btn-default" href="<?php echo ms_h(ms_url('managers')); ?>">Cancel</a>
        </form>
    <?php } ?>
<?php return; }
if (!$source) { ?>
    <p>That manager no longer exists. <a href="<?php echo ms_h(ms_url('managers')); ?>">Back to Managers</a></p>
<?php return; }

$targetIds = array_map('intval', $input['targets']);
$yesNo = function ($value) {
    return $value ? 'Screened' : 'Not screened';
};
?>
<h2>Copy rules from <?php echo ms_h(ms_label($source['extension'], $users)); ?></h2>
<p><a href="<?php echo ms_h(ms_url('copy')); ?>">Choose a different manager to copy from</a></p>
<p>This copies once. Later changes are not kept in sync; use Allowed Groups for callers that should stay the same.</p>

<form method="post" action="<?php echo ms_h(ms_url('copy', array('id' => $source['id']))); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <input type="hidden" name="id" value="<?php echo (int) $source['id']; ?>">

    <h3>Copy to</h3>
    <?php foreach ($managers as $m) {
        if ((int) $m['id'] === (int) $source['id']) {
            continue;
        }
    ?>
        <div class="checkbox">
            <label>
                <input type="checkbox" name="targets[]" value="<?php echo (int) $m['id']; ?>"<?php echo in_array((int) $m['id'], $targetIds, true) ? ' checked' : ''; ?>>
                <?php echo ms_h(ms_label($m['extension'], $users)); ?>
            </label>
        </div>
    <?php } ?>

    <h3>What to copy</h3>
    <?php foreach (ManagerScreenEngine::copyParts() as $key => $label) { ?>
        <div class="checkbox">
            <label>
                <input type="checkbox" name="parts[]" value="<?php echo ms_h($key); ?>"<?php echo in_array($key, $input['parts'], true) ? ' checked' : ''; ?>>
                <?php echo ms_h($label); ?>
            </label>
        </div>
    <?php } ?>

    <h3>How to copy the allowed lists</h3>
    <div class="radio">
        <label><input type="radio" name="method" value="add"<?php echo $input['method'] !== 'replace' ? ' checked' : ''; ?>>
            Add to existing: keep current callers and add the missing ones</label>
    </div>
    <div class="radio">
        <label><input type="radio" name="method" value="replace"<?php echo $input['method'] === 'replace' ? ' checked' : ''; ?>>
            Replace: callers that the source does not have are removed</label>
    </div>
    <p class="help-block">Screening, assistant and mode are always overwritten when selected.</p>

    <p>
        <button type="submit" class="btn btn-default" name="ms_action" value="copy_preview">Preview</button>
        <a class="btn btn-default" href="<?php echo ms_h(ms_url('managers')); ?>">Cancel</a>
    </p>

    <?php if ($copy && $copy['errors']) { ?>
        <div class="alert alert-danger">
            <ul>
                <?php foreach ($copy['errors'] as $error) { ?><li><?php echo ms_h($error); ?></li><?php } ?>
            </ul>
        </div>
    <?php } elseif ($copy) {
        $hasChanges = false;
    ?>
        <h3>Preview</h3>
        <?php foreach ($copy['plans'] as $plan) {
            $m = $plan['manager'];
            $lines = array();
            foreach (array('added' => 'Gains', 'removed' => 'Loses') as $kind => $verb) {
                if ($plan[$kind]['allowed_extensions']) {
                    $labels = array();
                    foreach ($plan[$kind]['allowed_extensions'] as $number) {
                        $labels[] = ms_label($number, $users);
                    }
                    $lines[] = "$verb allowed extensions: " . implode(', ', $labels);
                }
                if ($plan[$kind]['allowed_groups']) {
                    $names = array();
                    foreach ($plan[$kind]['allowed_groups'] as $groupId) {
                        $names[] = isset($groups[$groupId]) ? $groups[$groupId]['name'] : "group $groupId";
                    }
                    $lines[] = "$verb allowed groups: " . implode(', ', $names);
                }
            }
            $modes = ManagerScreenEngine::modes();
            foreach ($plan['settings'] as $field => $values) {
                if ($field === 'assistant') {
                    $lines[] = 'Assistant: ' . ms_label($values[0], $users) . ' to ' . ms_label($values[1], $users)
                        . ' (Apply Config updates the fail-safe rule)';
                } elseif ($field === 'mode') {
                    $lines[] = 'Mode: ' . $modes[$values[0]] . ' to ' . $modes[$values[1]];
                } else {
                    $title = $field === 'screen_internal' ? 'Internal callers' : 'External callers';
                    $lines[] = "$title: " . $yesNo($values[0]) . ' to ' . $yesNo($values[1]);
                }
            }
            $hasChanges = $hasChanges || $plan['changed'];
        ?>
            <div class="panel panel-default">
                <div class="panel-heading"><strong><?php echo ms_h(ms_label($m['extension'], $users)); ?></strong></div>
                <div class="panel-body">
                    <?php if (!$lines) { ?>
                        No changes.
                    <?php } else { ?>
                        <ul>
                            <?php foreach ($lines as $line) { ?><li><?php echo ms_h($line); ?></li><?php } ?>
                        </ul>
                        <?php if (!$m['screen_internal'] && ($plan['added']['allowed_extensions'] || $plan['added']['allowed_groups'] || $plan['removed']['allowed_extensions'] || $plan['removed']['allowed_groups'])) { ?>
                            <p class="text-warning">Internal screening is off for this manager, so the allowed lists have no effect.</p>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        <?php } ?>

        <?php if ($hasChanges) { ?>
            <input type="hidden" name="fingerprint" value="<?php echo ms_h(ManagerScreenEngine::planFingerprint($copy['plans'])); ?>">
            <button type="submit" class="btn btn-primary" name="ms_action" value="copy_apply">Apply these changes</button>
        <?php } else { ?>
            <p>There is nothing to change.</p>
        <?php } ?>
    <?php } ?>
</form>
