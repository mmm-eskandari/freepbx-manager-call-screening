<p>
    Paste your current rules from extensions_custom.conf. Preview them first; nothing is saved until you click Import.
    Managers that already exist are skipped.
</p>
<form method="post" action="<?php echo ms_h(ms_url('import')); ?>">
    <input type="hidden" name="ms_token" value="<?php echo ms_h($token); ?>">
    <textarea class="form-control" name="config" rows="14" style="font-family: monospace;" required><?php echo ms_h($config); ?></textarea>
    <p style="margin-top: 10px;">
        <button type="submit" class="btn btn-default" name="ms_action" value="import_preview">Preview</button>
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
