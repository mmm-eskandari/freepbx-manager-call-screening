#!/usr/bin/env php
<?php
/**
 * AGI script, called by [sub-managerscreen] when a call reaches a protected manager.
 *
 *   AGI(managerscreen.php,<manager extension>,<entry context>)
 *
 * Sets MANAGERSCREEN_ACTION (ALLOW or REDIRECT) and MANAGERSCREEN_TARGET.
 * If anything fails, they stay empty and the dialplan sends the call to the assistant.
 */
ini_set('display_errors', '0');

// Read the AGI environment first. Asterisk ends it with an empty line.
$agi = array();
while (($line = fgets(STDIN)) !== false && trim($line) !== '') {
    $pair = explode(':', $line, 2);
    if (count($pair) === 2) {
        $agi[trim($pair[0])] = trim($pair[1]);
    }
}

function ms_command($command)
{
    fwrite(STDOUT, $command . "\n");
    fflush(STDOUT);
    // FreePBX's FastAGI proxy ends the environment with two empty lines, so skip anything that is
    // not an AGI status line (it starts with a 3-digit code). Otherwise every reply is one behind.
    while (($line = fgets(STDIN)) !== false) {
        if (preg_match('/^\d{3}[ -]/', $line)) {
            return $line;
        }
    }
    return '';
}

function ms_get($name)
{
    $reply = ms_command('GET VARIABLE "' . $name . '"');
    return preg_match('/^200 result=1 \((.*)\)\s*$/', $reply, $m) ? $m[1] : '';
}

function ms_set($name, $value)
{
    $value = str_replace(array('\\', '"', "\r", "\n"), array('\\\\', '\\"', '', ''), $value);
    ms_command('SET VARIABLE ' . $name . ' "' . $value . '"');
}

function ms_log_error($message)
{
    $message = str_replace(array('"', "\r", "\n"), array("'", ' ', ' '), $message);
    ms_command('VERBOSE "managerscreen: ' . $message . '" 1');
}

try {
    $manager = isset($agi['agi_arg_1']) ? $agi['agi_arg_1'] : '';
    $entryContext = isset($agi['agi_arg_2']) ? $agi['agi_arg_2'] : '';

    // Anything printed while FreePBX loads would break the AGI protocol.
    ob_start();
    $restrict_mods = true;
    $bootstrap_settings = array('freepbx_auth' => false);
    if (!include '/etc/freepbx.conf') {
        throw new RuntimeException('Could not load /etc/freepbx.conf');
    }
    ini_set('display_errors', '0');
    $lib = \FreePBX::Config()->get('AMPWEBROOT') . '/admin/modules/managerscreen/lib';
    require_once $lib . '/Engine.php';
    require_once $lib . '/Repository.php';
    $repository = new ManagerScreenRepository(\FreePBX::Database());
    ob_end_clean();

    $callerId = ms_get('CALLERID(num)');
    $who = ManagerScreenEngine::classify($callerId, ms_get('FROM_DID'), ms_get('BLINDTRANSFER'), $entryContext);
    $record = $repository->getManagerByExtension($manager);
    $decision = ManagerScreenEngine::decide($record, $repository->getGroupMembers(), $who['source'], $who['caller']);

    // Route the call first. A logging problem must not change the result.
    ms_set('MANAGERSCREEN_TARGET', $decision['destination']);
    ms_set('MANAGERSCREEN_ACTION', $decision['action']);

    if ($record && !empty($record['enabled'])) {
        try {
            $repository->addLog(array(
                'created' => date('Y-m-d H:i:s'),
                'uniqueid' => isset($agi['agi_uniqueid']) ? $agi['agi_uniqueid'] : '',
                'manager' => $manager,
                'caller' => $who['caller'],
                'caller_id' => $callerId,
                'caller_name' => ms_get('CALLERID(name)'),
                'source' => $who['source'],
                'mode' => $record['mode'],
                'action' => $decision['action'],
                'destination' => $decision['destination'],
                'reason' => $decision['reason'],
            ));
        } catch (Exception $e) {
            ms_log_error('could not write the call log: ' . $e->getMessage());
        }
    }
} catch (Throwable $e) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    ms_log_error($e->getMessage());
}
exit(0);
