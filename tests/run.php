<?php
/**
 * Local tests, no FreePBX needed:
 *   php -d extension_dir=<php>/ext -d extension=pdo_sqlite tests/run.php
 */
error_reporting(E_ALL);
$root = dirname(__DIR__);
require "$root/managerscreen/lib/Engine.php";
require "$root/managerscreen/lib/Repository.php";
require "$root/managerscreen/lib/Importer.php";
require "$root/managerscreen/lib/Backup.php";
require "$root/managerscreen/lib/LogCsv.php";
require "$root/managerscreen/lib/Audit.php";

$passed = 0;
$failed = 0;
function check($name, $expected, $actual)
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n";
}

// ---- Import sample rules -----------------------------------------------------
$parsed = ManagerScreenImporter::parse(file_get_contents("$root/tests/fixtures/sample_rules.conf"));
$m = $parsed['managers'];
check('import: no warnings', array(), $parsed['warnings']);
check('import: managers', array(600, 601, 602), array_keys($m));
check('import: 600 allowed', array('601', '602', '610', '611'), $m['600']['allowed_extensions']);
check('import: 601 allowed', array('600', '602', '610', '620'), $m['601']['allowed_extensions']);
check('import: 602 external only', array(0, 1), array($m['602']['screen_internal'], $m['602']['screen_external']));
check('import: assistants', array('500', '500', '500'), array_column($m, 'assistant'));

// ---- Storage -----------------------------------------------------------------
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$repo = new ManagerScreenRepository($db);
$repo->install();
$repo->install(); // upgrades run install() again
foreach ($m as $manager) {
    check("validate {$manager['extension']}", array(),
        ManagerScreenEngine::validateManager($manager, $repo->getManagers()));
    $repo->saveManager($manager);
}
check('storage: round trip', $m['600']['allowed_extensions'], $repo->getManagerByExtension('600')['allowed_extensions']);

// ---- The module must route like the old rules --------------------------------
// Old dialplan: internal callers reach 600/601 only if listed (or the assistant);
// everyone reaches 602 internally; external callers go to 500 for all three.
// The one deliberate difference: a manager calling their own extension is let through.
$groups = $repo->getGroupMembers();
foreach (array('600', '601', '602') as $ext) {
    $record = $repo->getManagerByExtension($ext);
    for ($caller = 495; $caller <= 640; $caller++) {
        $caller = (string) $caller;
        $allowed = $ext === '602' || $caller === '500' || $caller === $ext
            || in_array($caller, $m[$ext]['allowed_extensions'], true);
        $r = ManagerScreenEngine::decide($record, $groups, 'internal', $caller);
        check("internal $caller -> $ext", $allowed ? $ext : '500', $r['destination']);
    }
    $r = ManagerScreenEngine::decide($record, $groups, 'external', '0501234567');
    check("external -> $ext", '500', $r['destination']);
    $r = ManagerScreenEngine::decide($record, $groups, 'external', '500');
    check("external faking assistant -> $ext", 'REDIRECT', $r['action']);
}

// ---- Modes, groups, disabled -------------------------------------------------
$id = (int) $repo->getManagerByExtension('600')['id'];
$groupId = $repo->saveGroup(0, 'Directors', array('630', '631'));
$record = $repo->getManager($id);
$record['allowed_groups'] = array($groupId);
$repo->saveManager($record);
function decideFor($repo, $id, $source, $caller)
{
    $r = ManagerScreenEngine::decide($repo->getManager($id), $repo->getGroupMembers(), $source, $caller);
    return $r['action'] . ' ' . $r['reason'];
}
check('group member', 'ALLOW allowed_group', decideFor($repo, $id, 'internal', '630'));
check('empty caller', 'REDIRECT not_allowed', decideFor($repo, $id, 'internal', ''));
$repo->setMode($id, 'assistant_only');
check('block all: listed caller', 'REDIRECT mode_assistant_only', decideFor($repo, $id, 'internal', '602'));
check('block all: assistant', 'ALLOW is_assistant', decideFor($repo, $id, 'internal', '500'));
check('block all: self', 'ALLOW is_self', decideFor($repo, $id, 'internal', '600'));
check('block all: external', 'REDIRECT mode_assistant_only', decideFor($repo, $id, 'external', '5551234'));
$repo->setMode($id, 'open');
check('open: stranger', 'ALLOW mode_open', decideFor($repo, $id, 'internal', '699'));
check('open: external', 'ALLOW mode_open', decideFor($repo, $id, 'external', '5551234'));
$record = $repo->getManager($id);
$record['mode'] = 'normal';
$record['enabled'] = 0;
$repo->saveManager($record);
check('disabled', 'ALLOW disabled', decideFor($repo, $id, 'internal', '699'));
$repo->deleteGroup($groupId);
check('group delete cleans up', array(), $repo->getManager($id)['allowed_groups']);
check('unknown manager', 'ALLOW', ManagerScreenEngine::decide(null, array(), 'internal', '1')['action']);

// ---- Caller classification ---------------------------------------------------
function who($callerId, $did, $xfer, $context)
{
    return implode(' ', ManagerScreenEngine::classify($callerId, $did, $xfer, $context));
}
check('classify internal', 'internal 630', who('630', '', '', 'from-internal'));
check('classify external', 'external 0501234567', who('0501234567', '97231234567', '', 'from-did-direct'));
check('assistant blind transfers external', 'transfer 500',
    who('0501234567', '97231234567', 'PJSIP/500-0000002a', 'from-internal-xfer'));
check('stale transfer variable is ignored', 'external 0501234567',
    who('0501234567', '97231234567', 'PJSIP/500-0000002a', 'from-did-direct'));
check('trunk transfer is not an extension', 'external 0501234567',
    who('0501234567', 's', 'PJSIP/provider-trunk-00000003', 'from-internal-xfer'));

// ---- Validation --------------------------------------------------------------
$base = $m['600'];
$all = $repo->getManagers();
foreach (array(
    'duplicate manager' => array('extension' => '601', 'assistant' => '500'),
    'assistant is a manager' => array('extension' => '700', 'assistant' => '600'),
    'manager is an assistant' => array('extension' => '500', 'assistant' => '630'),
    'self assistant' => array('extension' => '700', 'assistant' => '700'),
    'not digits' => array('extension' => '700', 'assistant' => '500);System(x'),
) as $name => $change) {
    check("reject: $name", true, count(ManagerScreenEngine::validateManager($change + $base, $all)) > 0);
}

// ---- Call log ----------------------------------------------------------------
$entry = array('created' => date('Y-m-d H:i:s'), 'manager' => '600', 'caller' => '630',
    'caller_name' => str_repeat("\xC3\xA9", 200), 'source' => 'internal', 'action' => 'REDIRECT', 'reason' => 'not_allowed');
$repo->addLog($entry);
$repo->addLog(array('created' => '2020-01-01 10:00:00', 'caller_name' => "bad\xFF") + $entry);
check('log: search', 2, $repo->searchLog(array('manager' => '600', 'caller' => '63'), 50, 0)['total']);
check('log: date filter', 1, $repo->searchLog(array('from' => date('Y-m-d')), 50, 0)['total']);
$repo->pruneLog(180);
$rows = $repo->searchLog(array(), 50, 0);
check('log: prune', 1, $rows['total']);
check('log: long name cut on a character boundary', 300, strlen($rows['rows'][0]['caller_name']));

// ---- Copy rules ----------------------------------------------------------------
$repo->uninstall();
$repo->install();
foreach ($parsed['managers'] as $manager) {
    $repo->saveManager($manager);
}
$byExt = function ($ext) use ($repo) {
    return $repo->getManagerByExtension($ext);
};
$copy = function ($from, array $to, array $parts, $method) use ($repo, $byExt) {
    $ids = array();
    foreach ($to as $ext) {
        $ids[] = $byExt($ext)['id'];
    }
    return ManagerScreenEngine::planCopy($byExt($from), $ids, $parts, $method, $repo->getManagers());
};

$p = $copy('600', array('601'), array('allowed_extensions'), 'replace');
check('copy replace: no errors', array(), $p['errors']);
// 601 is in the source list but is the target itself, so it is left out.
check('copy replace: result', array('602', '610', '611'), $p['plans'][0]['manager']['allowed_extensions']);
check('copy replace: removed', array('600', '620'), $p['plans'][0]['removed']['allowed_extensions']);
check('copy replace: added', array('611'), $p['plans'][0]['added']['allowed_extensions']);
check('copy replace: live', false, $p['plans'][0]['needs_apply']);
check('copy preview changes nothing', array('600', '602', '610', '620'), $byExt('601')['allowed_extensions']);

$p = $copy('600', array('601'), array('allowed_extensions'), 'add');
check('copy add: result', array('600', '602', '610', '611', '620'), $p['plans'][0]['manager']['allowed_extensions']);
check('copy add: removes nothing', array(), $p['plans'][0]['removed']['allowed_extensions']);
$fingerprint = ManagerScreenEngine::planFingerprint($p['plans']);
check('copy: same plan, same fingerprint', $fingerprint,
    ManagerScreenEngine::planFingerprint($copy('600', array('601'), array('allowed_extensions'), 'add')['plans']));
$repo->saveManagers(array($p['plans'][0]['manager']));
check('copy: saved', array('600', '602', '610', '611', '620'), $byExt('601')['allowed_extensions']);
$p = $copy('600', array('601'), array('allowed_extensions'), 'add');
check('copy: second time changes nothing', false, $p['plans'][0]['changed']);
check('copy: fingerprint follows the rules', false, $fingerprint === ManagerScreenEngine::planFingerprint($p['plans']));

$groupId = $repo->saveGroup(0, 'Leads', array('640'));
$record = $byExt('600');
$record['allowed_groups'] = array($groupId);
$record['mode'] = 'open';
$repo->saveManager($record);
$p = $copy('600', array('601', '602'), array('allowed_groups', 'screening', 'mode'), 'add');
check('copy: two targets', 2, count($p['plans']));
check('copy: group added', array($groupId), $p['plans'][0]['added']['allowed_groups']);
check('copy: screening and mode',
    array('screen_internal' => array(0, 1), 'mode' => array('normal', 'open')),
    array_map(function ($v) { return array(is_numeric($v[0]) ? (int) $v[0] : $v[0], is_numeric($v[1]) ? (int) $v[1] : $v[1]); },
        $p['plans'][1]['settings']));
check('copy: unselected list untouched', array(), $p['plans'][0]['added']['allowed_extensions']);

$record = $byExt('600');
$record['assistant'] = '501';
$repo->saveManager($record);
$p = $copy('600', array('601'), array('assistant'), 'add');
check('copy assistant: needs apply', true, $p['plans'][0]['needs_apply']);
check('copy assistant: valid', array(), $p['errors']);
$record['assistant'] = '601'; // not allowed in practice; planCopy must still refuse it
$p = ManagerScreenEngine::planCopy($record, array($byExt('601')['id']), array('assistant'), 'add', $repo->getManagers());
check('copy assistant: invalid refused', true, count($p['errors']) > 0);

foreach (array(
    'no target' => array(array(), array('mode'), 'add'),
    'only itself' => array(array('600'), array('mode'), 'add'),
    'nothing selected' => array(array('601'), array(), 'add'),
    'unknown method' => array(array('601'), array('mode'), 'merge'),
) as $name => $case) {
    check("copy refused: $name", true, count($copy('600', $case[0], $case[1], $case[2])['errors']) > 0);
}

// saveManagers() is all or nothing.
$one = $byExt('601');
$one['mode'] = 'assistant_only';
$two = $byExt('602');
$two['extension'] = '600'; // duplicate, so the database rejects it
try {
    $repo->saveManagers(array($one, $two));
} catch (Exception $e) {
}
check('saveManagers rolls back', 'normal', $byExt('601')['mode']);

// ---- Backup and restore --------------------------------------------------------
$repo->uninstall();
$repo->install();
$groupId = $repo->saveGroup(0, 'Leads', array('640', '641'));
foreach ($parsed['managers'] as $manager) {
    if ($manager['extension'] === '600') {
        $manager['allowed_groups'] = array($groupId);
    }
    $repo->saveManager($manager);
}
$snapshot = function () use ($repo) {
    return ManagerScreenBackup::settings($repo->getManagers(), $repo->getGroups());
};
$original = $snapshot();
$file = ManagerScreenBackup::export($repo->getManagers(), $repo->getGroups(), '16.0.2.0', '2026-01-01T00:00:00+00:00');
$read = ManagerScreenBackup::parse($file);
check('backup: valid', array(), $read['errors']);
check('backup: unchanged settings show no difference', false,
    ManagerScreenBackup::compare($original, $read['data'])['changed']);

// Change things, then restore.
$repo->addLog($entry);
$repo->deleteManager($byExt('601')['id']);
$repo->setMode($byExt('600')['id'], 'open');
$repo->saveGroup(0, 'Extra', array('650'));
$changed = $snapshot();
$diff = ManagerScreenBackup::compare($changed, $read['data']);
check('restore preview: managers', array('added' => array('601'), 'removed' => array(), 'changed' => array('600')),
    $diff['managers']);
check('restore preview: groups', array('added' => array(), 'removed' => array('Extra'), 'changed' => array()),
    $diff['groups']);
check('restore preview: needs apply', true, $diff['needs_apply']);
check('restore: fingerprint follows current settings', false,
    ManagerScreenBackup::fingerprint($changed, $read['data']) === ManagerScreenBackup::fingerprint($original, $read['data']));
$repo->replaceSettings($read['data']);
check('restore: settings are back', $original, $snapshot());
check('restore: group rules work', 'ALLOW allowed_group', decideFor($repo, $byExt('600')['id'], 'internal', '640'));
check('restore: call log kept', 1, $repo->searchLog(array(), 50, 0)['total']);

$modeOnly = $read['data'];
$modeOnly['managers'][0]['mode'] = 'open';
check('restore: mode only is live', false, ManagerScreenBackup::compare($original, $modeOnly)['needs_apply']);

// A bad file is refused as a whole.
$good = json_decode($file, true);
$bad = array(
    'not json' => 'hello',
    'other json' => '{"a":1}',
    'too large' => str_repeat(' ', ManagerScreenBackup::MAX_BYTES + 1),
);
$edits = array(
    'future version' => function (&$f) { $f['format_version'] = 2; },
    'dialplan text as assistant' => function (&$f) { $f['managers'][0]['assistant'] = '500);System(x'; },
    'trailing newline' => function (&$f) { $f['managers'][0]['assistant'] = "500\n"; },
    'number instead of text' => function (&$f) { $f['managers'][0]['extension'] = 600; },
    'text instead of boolean' => function (&$f) { $f['managers'][0]['enabled'] = 'false'; },
    'unknown mode' => function (&$f) { $f['managers'][0]['mode'] = 'x'; },
    'duplicate manager' => function (&$f) { $f['managers'][] = $f['managers'][0]; },
    'protected assistant' => function (&$f) { $f['managers'][0]['assistant'] = '601'; },
    'missing group' => function (&$f) { $f['groups'] = array(); },
    'duplicate group' => function (&$f) { $f['groups'][] = $f['groups'][0]; },
    'bad member' => function (&$f) { $f['groups'][0]['members'][] = array('1'); },
    'missing field' => function (&$f) { unset($f['managers'][0]['mode']); },
);
foreach ($edits as $name => $edit) {
    $copyOfFile = $good;
    $edit($copyOfFile);
    $bad[$name] = json_encode($copyOfFile);
}
foreach ($bad as $name => $text) {
    $r = ManagerScreenBackup::parse($text);
    check("backup refused: $name", true, $r['data'] === null && count($r['errors']) > 0);
}

// ---- Restore points ------------------------------------------------------------
$repo->uninstall();
$repo->install();
foreach ($parsed['managers'] as $manager) {
    $repo->saveManager($manager);
}
$repo->saveGroup(0, 'Short numbers', array('7')); // the forms allow any digits here
$before = $snapshot();
$repo->addSnapshot('Before deleting manager 600',
    ManagerScreenBackup::export($repo->getManagers(), $repo->getGroups(), 'x', 'y'), 10);
$repo->deleteManager($byExt('600')['id']);
$point = $repo->getSnapshots();
$read = ManagerScreenBackup::parse($repo->getSnapshotData($point[0]['id']));
check('restore point: readable', array(), $read['errors']);
$repo->replaceSettings($read['data']);
check('restore point: undoes a delete', $before, $snapshot());
for ($i = 1; $i <= 14; $i++) {
    $repo->addSnapshot("point $i", '{}', 10);
}
$point = $repo->getSnapshots();
check('restore points: only 10 kept', 10, count($point));
check('restore points: newest first', array('point 14', 'point 5'), array($point[0]['reason'], $point[9]['reason']));
check('restore points: unknown id', '', $repo->getSnapshotData(99999));

// ---- Apply Config status -------------------------------------------------------
$saved = array(
    array('extension' => '600', 'assistant' => '500'),
    array('extension' => '601', 'assistant' => '501'),
    array('extension' => '602', 'assistant' => '500'),
    array('extension' => '603', 'assistant' => '500'),
);
$repo->saveApplied(array(
    '600' => array('assistant' => '500', 'spliced' => true),
    '601' => array('assistant' => '500', 'spliced' => true),
    '602' => array('assistant' => '500', 'spliced' => false),
    '604' => array('assistant' => '500', 'spliced' => true),
));
$state = ManagerScreenEngine::applyStatus($saved, $repo->getApplied());
check('apply status', array('601' => 'assistant', '602' => 'missing', '603' => 'new'), $state['status']);
check('apply status: removed', array('604'), $state['removed']);
$repo->saveApplied(array());
check('apply status: cleared', array(), $repo->getApplied());

// ---- CSV export ----------------------------------------------------------------
$row = array('created' => '2026-01-01 10:00:00', 'manager' => '600', 'caller' => '+97250', 'caller_id' => '630',
    'caller_name' => '=HYPERLINK("x"),"quoted" \\', 'source' => 'external', 'mode' => 'normal',
    'action' => 'REDIRECT', 'destination' => '500', 'reason' => 'external_screened', 'uniqueid' => '1.1');
$csv = ManagerScreenLogCsv::build(array($row, $row));
check('csv: byte order mark', "\xEF\xBB\xBF", substr($csv, 0, 3));
$lines = fopen('php://temp', 'r+');
fwrite($lines, substr($csv, 3));
rewind($lines);
$cells = array();
while (($line = fgetcsv($lines, 0, ',', '"', '')) !== false) {
    $cells[] = $line;
}
check('csv: header and rows', 3, count($cells));
check('csv: columns line up', count($cells[0]), count($cells[2]));
check('csv: formula shown as text', "'=HYPERLINK(\"x\"),\"quoted\" \\", $cells[1][4]);
check('csv: leading plus shown as text', "'+97250", $cells[1][2]);
check('csv: readable values', array('External', 'Normal', 'Redirected', 'External callers are screened'),
    array($cells[1][5], $cells[1][6], $cells[1][7], $cells[1][9]));
foreach (array('=1', '+1', '-1', '@a', "\t=1") as $value) {
    check('csv: unsafe start ' . json_encode($value), "'" . $value, ManagerScreenLogCsv::safeCell($value));
}
check('csv: plain value unchanged', '600', ManagerScreenLogCsv::safeCell('600'));

// ---- Activity log ---------------------------------------------------------------
$db->exec('DELETE FROM managerscreen_audit');
$repo->addAudit(array('username' => 'admin', 'ip' => '10.0.0.5', 'event' => 'manager_added', 'subject' => '600', 'details' => 'Added.'));
$repo->addAudit(array('username' => 'bob', 'ip' => '', 'event' => 'group_deleted', 'subject' => '=HYPERLINK("x")', 'details' => "bad\x01 text \u{20AC}"));
$repo->addAudit(array('event' => 'applied', 'details' => str_repeat('x', 5000)));
check('audit: count', 3, $repo->searchAudit(array(), 50, 0)['total']);
check('audit: newest first', 'applied', $repo->searchAudit(array(), 50, 0)['rows'][0]['event']);
check('audit: details capped', 4000, strlen($repo->searchAudit(array('event' => 'applied'), 50, 0)['rows'][0]['details']));
check('audit: control chars removed', "bad text \u{20AC}", $repo->searchAudit(array('user' => 'bob'), 50, 0)['rows'][0]['details']);
check('audit: text filter', 1, $repo->searchAudit(array('text' => 'HYPERLINK'), 50, 0)['total']);
check('audit: date filter', 3, $repo->searchAudit(array('from' => date('Y-m-d'), 'to' => date('Y-m-d')), 50, 0)['total']);
check('audit: users', array('admin', 'bob'), $repo->auditUsers());
$db->exec("UPDATE managerscreen_audit SET created = '2000-01-01 00:00:00' WHERE username = 'bob'");
$repo->pruneAudit(365);
check('audit: old entries pruned', 2, $repo->searchAudit(array(), 50, 0)['total']);
$auditCsv = ManagerScreenAudit::csv($repo->searchAudit(array('user' => 'admin'), 50, 0)['rows']);
check('audit csv: BOM', "\xEF\xBB\xBF", substr($auditCsv, 0, 3));
check('audit csv: readable event', 'Manager added', str_getcsv(explode("\n", trim($auditCsv))[1], ',', '"', '')[3]);
$evil = array(array('created' => 'now', 'username' => '=cmd', 'ip' => '', 'event' => 'x', 'subject' => '@s', 'details' => '+d'));
$cells = str_getcsv(explode("\n", trim(ManagerScreenAudit::csv($evil)))[1], ",", "\"", "");
check('audit csv: formulas shown as text', array("'=cmd", "'@s", "'+d"), array($cells[1], $cells[4], $cells[5]));

$groupsById = array(1 => array('id' => 1, 'name' => 'Sales', 'members' => array()));
$base = array('extension' => '600', 'assistant' => '500', 'mode' => 'normal', 'enabled' => 1, 'screen_internal' => 1,
    'screen_external' => 1, 'allowed_extensions' => array('601', '602'), 'allowed_groups' => array(1));
check('audit: no change', array(), ManagerScreenAudit::managerChanges($base, $base, $groupsById));
$changed = array('assistant' => '501', 'mode' => ManagerScreenEngine::MODE_ASSISTANT_ONLY, 'screen_external' => 0, 'allowed_extensions' => array('602', '603'),
    'allowed_groups' => array()) + $base;
check('audit: changes described', array(
    'assistant 500 to 501', 'mode Normal to Block all (assistant only)', 'external calls not screened',
    'allowed extensions added 603; removed 601', 'allowed groups removed Sales',
), ManagerScreenAudit::managerChanges($base, $changed, $groupsById));
check('audit: describe', true, strpos(ManagerScreenAudit::describeManager($base, $groupsById), 'allowed groups: Sales') !== false);
check('audit: group changes', array('name "A" to "B"', 'members added 3; removed 1'),
    ManagerScreenAudit::groupChanges(array('name' => 'A', 'members' => array('1', '2')), array('name' => 'B', 'members' => array('2', '3'))));

$repo->uninstall();
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
