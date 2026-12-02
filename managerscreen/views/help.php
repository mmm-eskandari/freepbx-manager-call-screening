<h2>How to use Manager Call Screening</h2>
<p>This page screens calls to managers. Allowed callers ring the manager. Everyone else is sent to the manager's assistant.</p>

<h3>1. Quick start</h3>
<ol>
    <li>On the <a href="<?php echo ms_h(ms_url('managers')); ?>">Managers</a> tab, click <strong>+ Add Manager</strong>.</li>
    <li>Choose the manager extension and the assistant extension.</li>
    <li>Tick the extensions or groups that may call the manager directly.</li>
    <li>Click <strong>Save</strong>, then <strong>Apply Config</strong> (the red button at the top of FreePBX).</li>
    <li>Call the manager from an allowed and a not allowed extension, then check the <a href="<?php echo ms_h(ms_url('log')); ?>">Call Log</a>.</li>
</ol>

<h3>2. Settings</h3>
<table class="table table-bordered">
    <tbody>
        <tr><th>Screening enabled</th><td>Turns screening on or off for this manager.</td></tr>
        <tr><th>Screen internal callers</th><td>Only the allowed callers, the assistant and the manager get through. When off, every internal caller gets through.</td></tr>
        <tr><th>Screen external callers</th><td>Outside calls that reach the manager's extension go to the assistant, including calls from any IVR or direct number.</td></tr>
        <tr><th>Normal mode</th><td>The two screening settings and the allowed lists apply.</td></tr>
        <tr><th>Block all mode</th><td>Only the assistant and the manager get through, even if a screening setting is off.</td></tr>
        <tr><th>Open mode</th><td>Everyone gets through.</td></tr>
    </tbody>
</table>

<h3>3. How a call is decided</h3>
<p>The first matching rule wins.</p>
<ol>
    <li>Screening disabled: the manager rings.</li>
    <li>Open mode: the manager rings.</li>
    <li><strong>External call:</strong> it goes to the assistant in Block all mode or when external screening is on. Otherwise the manager rings. The outside caller ID is never trusted.</li>
    <li><strong>Internal call</strong> from the assistant or the manager: the manager rings.</li>
    <li>Internal call in Block all mode: it goes to the assistant.</li>
    <li>Internal screening off: the manager rings.</li>
    <li>Caller is an allowed extension or in an allowed group: the manager rings.</li>
    <li>Otherwise, the call goes to the assistant.</li>
</ol>
<p><strong>Blind transfer:</strong> the rules apply to the extension doing the transfer, not to the original caller. So the assistant can transfer any caller to the manager.</p>
<p>When a call goes to the assistant, the assistant's own voicemail and no-answer settings apply.</p>
<p>Use the <a href="<?php echo ms_h(ms_url('tester')); ?>">Rule Tester</a> to check a decision without placing a call.</p>

<h3>4. Groups, copying and duplicating</h3>
<ul>
    <li><strong>Allowed Groups:</strong> use a group for callers that several managers share. Changing the group updates all of them.</li>
    <li><strong>Copy rules:</strong> the button next to Add Manager. Choose the manager to copy from, then the targets. It copies one manager's rules to other managers, once. <em>Add to existing</em> keeps their allowed callers. <em>Replace</em> removes callers that the source does not have. Check the preview before you apply.</li>
    <li><strong>Duplicate:</strong> creates a new manager that starts with another manager's settings.</li>
    <li><strong>Import:</strong> on the Backup &amp; Import tab, adds managers from supported hand-written rules in extensions_custom.conf.</li>
</ul>

<h3>5. When do changes take effect?</h3>
<table class="table table-bordered">
    <tbody>
        <tr><th>Mode, allowed callers, groups, screening settings, enable or disable</th><td>Immediately</td></tr>
        <tr><th>New manager, or a different manager extension</th><td>After <strong>Apply Config</strong></td></tr>
        <tr><th>Different assistant</th><td>Immediately for normal calls. Click <strong>Apply Config</strong> to update the fail-safe rule.</td></tr>
        <tr><th>Deleting a manager</th><td>Screening stops immediately. Click <strong>Apply Config</strong> to finish.</td></tr>
    </tbody>
</table>

<p>The Managers tab marks managers that are waiting for Apply Config.</p>

<h3>6. Backup, restore and import</h3>
<ul>
    <li>On the <a href="<?php echo ms_h(ms_url('backup')); ?>">Backup &amp; Import</a> tab, <strong>Download backup</strong> saves all managers and groups to a file.</li>
    <li>Restore <strong>replaces all</strong> managers and groups with the file's contents. Check the preview first.</li>
    <li>The call log is not in the file, and restoring does not change it.</li>
    <li><strong>Restore points</strong> are saved automatically before a restore, delete, copy or import. The newest 10 are kept. To undo, preview one and restore it. This also undoes any later changes.</li>
    <li>Restore points are stored on this server and deleted on uninstall, so they do not replace a downloaded backup.</li>
    <li>FreePBX Backup &amp; Restore does not include these settings, so download a backup after important changes and before upgrading or uninstalling.</li>
    <li>The file lists your extensions and call rules. Store it privately.</li>
</ul>

<h3>7. What is not screened</h3>
<ul>
    <li>Ring groups and queues that include the manager</li>
    <li>Call pickup, intercom and paging</li>
    <li>Direct-to-voicemail and "Force Follow Me" destinations</li>
    <li>Any call that rings the manager's devices without going through the manager's extension</li>
</ul>

<h3>8. Troubleshooting</h3>
<table class="table table-bordered">
    <thead><tr><th>Problem</th><th>What to check</th></tr></thead>
    <tbody>
        <tr><td>A new manager is not screened</td><td>Click Apply Config. Make sure screening is enabled.</td></tr>
        <tr><td>Changes on this page have no effect</td><td>Look for the red "Old rules found" warning. Old rules in extensions_custom.conf take priority.</td></tr>
        <tr><td>Every call goes to the assistant and nothing is logged</td><td>The screening script is probably failing. In this case calls go to the assistant, except calls from the assistant, even for disabled or Open managers. Run <code>asterisk -rvvv</code> and look for "managerscreen" messages.</td></tr>
        <tr><td>A call rang the manager but is not in the log</td><td>It may have used a route that is not screened. See section 7.</td></tr>
        <tr><td>The log says Allowed, but the manager did not answer</td><td>The log shows where the call was sent, not whether it was answered. Use CDR Reports.</td></tr>
    </tbody>
</table>
<p>Call log entries are deleted after <?php echo (int) $log_days; ?> days. <strong>Export to CSV</strong> on the Call Log tab saves the filtered entries for Excel. A value that could run as a formula starts with an apostrophe.</p>
<p>The <a href="<?php echo ms_h(ms_url('audit')); ?>">Activity Log</a> tab records who added, changed or deleted managers and groups, mode changes, copies, imports, restores, downloads and Apply Config, with the user name and IP address. Entries are deleted after <?php echo (int) $audit_days; ?> days. It can be exported to CSV too. Calls are in the Call Log.</p>

<h3>9. About</h3>
<p>
    Manager Call Screening, version <?php echo ms_h($version); ?><br>
    By Mohammad Eskandari &middot;
    <a href="https://github.com/mmm-eskandari" target="_blank" rel="noopener noreferrer">github.com/mmm-eskandari</a>
</p>
