<?php
if (!function_exists('ms_h')) {
    function ms_h($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    function ms_url($view, array $params = array())
    {
        return 'config.php?' . http_build_query(array('display' => 'managerscreen', 'view' => $view) + $params);
    }

    function ms_label($extension, array $users)
    {
        return isset($users[$extension]) ? $extension . ' - ' . $users[$extension] : (string) $extension;
    }

    /** Searchable checkbox list of extensions. */
    function ms_picker($field, array $users, array $selected)
    {
        // Keep selected numbers that are no longer extensions, so saving does not drop them silently.
        foreach ($selected as $number) {
            if (!isset($users[$number])) {
                $users[$number] = '(extension not found)';
            }
        }
        ksort($users, SORT_STRING);
        $html = '<input type="search" class="form-control ms-filter" data-list="ms-list-' . ms_h($field)
            . '" placeholder="Search by number or name">';
        $html .= '<div class="ms-list" id="ms-list-' . ms_h($field) . '">';
        foreach ($users as $number => $name) {
            $checked = in_array((string) $number, array_map('strval', $selected), true) ? ' checked' : '';
            $html .= '<label><input type="checkbox" name="' . ms_h($field) . '[]" value="' . ms_h($number) . '"'
                . $checked . '> ' . ms_h($number . ' - ' . $name) . '</label>';
        }
        return $html . '</div>';
    }
}

$tabs = array(
    'managers' => 'Managers',
    'groups' => 'Allowed Groups',
    'tester' => 'Rule Tester',
    'log' => 'Call Log',
    'audit' => 'Activity Log',
    'backup' => 'Backup &amp; Import',
    'help' => 'Help',
);
$parents = array('edit' => 'managers', 'copy' => 'managers', 'group_edit' => 'groups');
$activeTab = isset($parents[$view]) ? $parents[$view] : $view;
?>
<style>
.ms-list { max-height: 260px; overflow-y: auto; border: 1px solid #ccc; padding: 8px 12px; margin-top: 6px; columns: 240px; }
.ms-list label { display: block; font-weight: normal; break-inside: avoid; }
.ms-inline { display: inline-block; margin: 0; }
.ms-filters .form-control { width: auto; display: inline-block; margin: 0 6px 6px 0; }
</style>
<div class="container-fluid">
    <h1>Manager Call Screening</h1>

    <?php if ($flash) { ?>
        <div class="alert alert-<?php echo ms_h($flash['type']); ?>"><?php echo ms_h($flash['message']); ?></div>
    <?php } ?>

    <?php if ($conflicts) { ?>
        <div class="alert alert-danger">
            <strong>Old rules found in extensions_custom.conf.</strong>
            They take priority over this page. Remove or comment them out, then click Apply Config.
            <ul>
                <?php foreach ($conflicts as $extension => $contexts) { ?>
                    <li><?php echo ms_h($extension . ' in [' . implode('], [', $contexts) . ']'); ?></li>
                <?php } ?>
            </ul>
        </div>
    <?php } ?>

    <ul class="nav nav-tabs">
        <?php foreach ($tabs as $key => $label) { ?>
            <li class="<?php echo $key === $activeTab ? 'active' : ''; ?>">
                <a href="<?php echo ms_h(ms_url($key)); ?>"><?php echo $label; /* fixed text above */ ?></a>
            </li>
        <?php } ?>
    </ul>

    <div class="display full-border" style="padding: 15px;">
        <?php include __DIR__ . '/' . $view . '.php'; ?>
    </div>
</div>
<script>
document.querySelectorAll('.ms-filter').forEach(function (input) {
    input.addEventListener('input', function () {
        var term = input.value.toLowerCase();
        document.querySelectorAll('#' + input.getAttribute('data-list') + ' label').forEach(function (label) {
            label.style.display = label.textContent.toLowerCase().indexOf(term) === -1 ? 'none' : '';
        });
    });
    // Enter in the search box must not submit the form.
    input.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') { event.preventDefault(); }
    });
});
</script>
