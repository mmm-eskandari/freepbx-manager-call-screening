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

$repo->uninstall();
echo "$passed passed, $failed failed\n";
exit($failed ? 1 : 0);
