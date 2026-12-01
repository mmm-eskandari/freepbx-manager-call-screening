<?php
/**
 * Call screening decisions.
 *
 * Pure logic with no FreePBX or database dependency. The AGI script (live calls)
 * and the rule tester both use it, so they always give the same answer.
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenEngine
{
    const ALLOW = 'ALLOW';
    const REDIRECT = 'REDIRECT';

    const MODE_NORMAL = 'normal';
    const MODE_ASSISTANT_ONLY = 'assistant_only';
    const MODE_OPEN = 'open';

    const SOURCE_INTERNAL = 'internal';
    const SOURCE_EXTERNAL = 'external';
    const SOURCE_TRANSFER = 'transfer';

    public static function modes()
    {
        return array(
            self::MODE_NORMAL => 'Normal',
            self::MODE_ASSISTANT_ONLY => 'Block all (assistant only)',
            self::MODE_OPEN => 'Open (everyone)',
        );
    }

    public static function sources()
    {
        return array(
            self::SOURCE_INTERNAL => 'Internal',
            self::SOURCE_EXTERNAL => 'External',
            self::SOURCE_TRANSFER => 'Blind transfer',
        );
    }

    public static function reasons()
    {
        return array(
            'not_managed' => 'Extension is not a protected manager',
            'disabled' => 'Screening is disabled for this manager',
            'mode_open' => 'Mode is Open',
            'is_assistant' => 'Caller is the assistant',
            'is_self' => 'Manager is calling their own extension',
            'mode_assistant_only' => 'Mode is Block all',
            'external_screened' => 'External callers are screened',
            'external_not_screened' => 'External screening is off',
            'internal_not_screened' => 'Internal screening is off',
            'allowed_extension' => 'Caller is on the allowed list',
            'allowed_group' => 'Caller is in an allowed group',
            'not_allowed' => 'Caller is not on the allowed list',
        );
    }

    public static function reasonText($code)
    {
        $reasons = self::reasons();
        return isset($reasons[$code]) ? $reasons[$code] : $code;
    }

    /**
     * Work out who is really calling.
     *
     * @param string $callerId     CALLERID(num)
     * @param string $fromDid      FROM_DID, set by FreePBX on calls that entered through an inbound route
     * @param string $blindXfer    BLINDTRANSFER, the channel name of whoever did a blind transfer
     * @param string $entryContext Dialplan context when the call reached the manager's extension
     * @return array source, caller (the number the rules are applied to)
     */
    public static function classify($callerId, $fromDid, $blindXfer, $entryContext)
    {
        // BLINDTRANSFER stays on the channel after the transfer, for example when the
        // caller is sent to an IVR. Only trust it while the transfer itself is dialing.
        if ($entryContext === 'from-internal-xfer'
            && preg_match('#^(?:PJSIP|SIP|IAX2)/(\d+)-#', (string) $blindXfer, $m)) {
            return array('source' => self::SOURCE_TRANSFER, 'caller' => $m[1]);
        }
        if ((string) $fromDid !== '') {
            return array('source' => self::SOURCE_EXTERNAL, 'caller' => (string) $callerId);
        }
        return array('source' => self::SOURCE_INTERNAL, 'caller' => (string) $callerId);
    }

    /**
     * @param array|null $manager Manager record as returned by the repository
     * @param array      $groups  group id => list of member extensions
     * @param string     $source  One of the SOURCE_* values
     * @param string     $caller  Caller number
     * @return array action, destination, reason
     */
    public static function decide($manager, array $groups, $source, $caller)
    {
        if (!$manager) {
            return self::result(self::ALLOW, '', 'not_managed');
        }
        $ext = (string) $manager['extension'];
        $assistant = (string) $manager['assistant'];
        $caller = (string) $caller;

        $allow = function ($reason) use ($ext) {
            return self::result(self::ALLOW, $ext, $reason);
        };
        $redirect = function ($reason) use ($assistant) {
            return self::result(self::REDIRECT, $assistant, $reason);
        };

        if (empty($manager['enabled'])) {
            return $allow('disabled');
        }
        $mode = $manager['mode'];
        if ($mode === self::MODE_OPEN) {
            return $allow('mode_open');
        }

        // External caller ID can be faked, so it is never matched against
        // the assistant, the manager or the allowed list.
        if ($source === self::SOURCE_EXTERNAL) {
            if ($mode === self::MODE_ASSISTANT_ONLY) {
                return $redirect('mode_assistant_only');
            }
            return empty($manager['screen_external'])
                ? $allow('external_not_screened')
                : $redirect('external_screened');
        }

        if ($caller !== '' && $caller === $assistant) {
            return $allow('is_assistant');
        }
        if ($caller !== '' && $caller === $ext) {
            return $allow('is_self');
        }
        if ($mode === self::MODE_ASSISTANT_ONLY) {
            return $redirect('mode_assistant_only');
        }
        if (empty($manager['screen_internal'])) {
            return $allow('internal_not_screened');
        }
        if (in_array($caller, array_map('strval', $manager['allowed_extensions']), true)) {
            return $allow('allowed_extension');
        }
        foreach ($manager['allowed_groups'] as $groupId) {
            if (isset($groups[$groupId]) && in_array($caller, array_map('strval', $groups[$groupId]), true)) {
                return $allow('allowed_group');
            }
        }
        return $redirect('not_allowed');
    }

    /**
     * @param array $data        Manager being saved (id is empty for a new one)
     * @param array $allManagers Existing manager records
     * @return string[] Error messages, empty when valid
     */
    public static function validateManager(array $data, array $allManagers)
    {
        $errors = array();
        $ext = (string) $data['extension'];
        $assistant = (string) $data['assistant'];
        $id = isset($data['id']) ? (int) $data['id'] : 0;

        if (!preg_match('/^\d{2,10}\z/', $ext)) {
            $errors[] = 'Choose a manager extension.';
        }
        if (!preg_match('/^\d{2,10}\z/', $assistant)) {
            $errors[] = 'Choose an assistant extension.';
        }
        if ($ext !== '' && $ext === $assistant) {
            $errors[] = 'The assistant cannot be the manager.';
        }
        if (!array_key_exists($data['mode'], self::modes())) {
            $errors[] = 'Unknown mode.';
        }
        foreach ($allManagers as $other) {
            if ((int) $other['id'] === $id) {
                continue;
            }
            if ((string) $other['extension'] === $ext) {
                $errors[] = "Extension $ext is already a protected manager.";
            }
            // A protected assistant would screen redirected calls again and could loop.
            if ((string) $other['extension'] === $assistant) {
                $errors[] = "Extension $assistant is a protected manager, so it cannot be an assistant.";
            }
            if ((string) $other['assistant'] === $ext) {
                $errors[] = "Extension $ext is the assistant of {$other['extension']}, so it cannot be a protected manager.";
            }
        }
        return array_values(array_unique($errors));
    }

    const COPY_ADD = 'add';
    const COPY_REPLACE = 'replace';

    public static function copyParts()
    {
        return array(
            'allowed_extensions' => 'Allowed extensions',
            'allowed_groups' => 'Allowed groups',
            'screening' => 'Internal and external screening',
            'assistant' => 'Assistant',
            'mode' => 'Mode',
        );
    }

    /**
     * Work out the result of copying rules between managers. Changes nothing.
     *
     * @param array    $source      Manager to copy from
     * @param int[]    $targetIds   Managers to copy to
     * @param string[] $parts       Keys of copyParts()
     * @param string   $method      COPY_ADD or COPY_REPLACE; only affects the two allowed lists
     * @param array    $allManagers All existing manager records
     * @return array errors, plans. A plan has: manager (the new record), added, removed,
     *               settings (field => array(old, new)), changed, needs_apply
     */
    public static function planCopy(array $source, array $targetIds, array $parts, $method, array $allManagers)
    {
        $errors = array();
        $parts = array_values(array_intersect(array_keys(self::copyParts()), $parts));
        if (!$parts) {
            $errors[] = 'Choose what to copy.';
        }
        if ($method !== self::COPY_ADD && $method !== self::COPY_REPLACE) {
            $errors[] = 'Choose a copy method.';
        }
        $targets = array();
        foreach ($allManagers as $manager) {
            $id = (int) $manager['id'];
            if ($id !== (int) $source['id'] && in_array($id, array_map('intval', $targetIds), true)) {
                $targets[] = $manager;
            }
        }
        if (!$targets) {
            $errors[] = 'Choose at least one manager to copy to.';
        }
        if ($errors) {
            return array('errors' => $errors, 'plans' => array());
        }

        $plans = array();
        foreach ($targets as $old) {
            $new = $old;
            if (in_array('assistant', $parts, true)) {
                $new['assistant'] = (string) $source['assistant'];
            }
            if (in_array('screening', $parts, true)) {
                $new['screen_internal'] = (int) $source['screen_internal'];
                $new['screen_external'] = (int) $source['screen_external'];
            }
            if (in_array('mode', $parts, true)) {
                $new['mode'] = $source['mode'];
            }

            $added = array();
            $removed = array();
            foreach (array('allowed_extensions' => 'strval', 'allowed_groups' => 'intval') as $list => $cast) {
                $before = array_map($cast, $old[$list]);
                if (in_array($list, $parts, true)) {
                    $values = array_map($cast, $source[$list]);
                    if ($method === self::COPY_ADD) {
                        $values = array_merge($before, $values);
                    }
                    if ($list === 'allowed_extensions') {
                        // The manager and the assistant can always call, so they are not listed.
                        $values = array_diff($values, array((string) $new['extension'], (string) $new['assistant']));
                    }
                    $values = array_values(array_unique($values));
                    sort($values);
                    $new[$list] = array_map($cast, $values);
                }
                $added[$list] = array_values(array_diff(array_map($cast, $new[$list]), $before));
                $removed[$list] = array_values(array_diff($before, array_map($cast, $new[$list])));
            }

            $settings = array();
            foreach (array('assistant', 'screen_internal', 'screen_external', 'mode') as $field) {
                if ((string) $old[$field] !== (string) $new[$field]) {
                    $settings[$field] = array($old[$field], $new[$field]);
                }
            }
            $changed = $settings || array_filter($added) || array_filter($removed);
            $plans[] = array(
                'manager' => $new,
                'added' => $added,
                'removed' => $removed,
                'settings' => $settings,
                'changed' => (bool) $changed,
                'needs_apply' => isset($settings['assistant']),
            );
        }

        // Check the new records against how all managers would look after the copy.
        if (in_array('assistant', $parts, true)) {
            $after = array();
            foreach ($allManagers as $manager) {
                $after[(int) $manager['id']] = $manager;
            }
            foreach ($plans as $plan) {
                $after[(int) $plan['manager']['id']] = $plan['manager'];
            }
            foreach ($plans as $plan) {
                foreach (self::validateManager($plan['manager'], array_values($after)) as $error) {
                    $errors[] = $plan['manager']['extension'] . ': ' . $error;
                }
            }
        }
        return array('errors' => $errors, 'plans' => $plans);
    }

    /** Identifies a previewed result, so that only what was previewed can be saved. */
    public static function planFingerprint(array $plans)
    {
        return hash('sha256', json_encode($plans));
    }

    const PENDING_NEW = 'new';
    const PENDING_ASSISTANT = 'assistant';
    const NOT_IN_DIALPLAN = 'missing';

    /**
     * Compare the saved managers with what the last Apply Config put in the dialplan.
     *
     * @param array $managers Saved manager records
     * @param array $applied  extension => array(assistant, spliced)
     * @return array status (extension => PENDING_* or NOT_IN_DIALPLAN; up to date ones are left out),
     *               removed (extensions deleted since the last Apply Config)
     */
    public static function applyStatus(array $managers, array $applied)
    {
        $status = array();
        foreach ($managers as $manager) {
            $ext = (string) $manager['extension'];
            if (!isset($applied[$ext])) {
                $status[$ext] = self::PENDING_NEW;
            } elseif (empty($applied[$ext]['spliced'])) {
                $status[$ext] = self::NOT_IN_DIALPLAN;
            } elseif ((string) $applied[$ext]['assistant'] !== (string) $manager['assistant']) {
                $status[$ext] = self::PENDING_ASSISTANT;
            }
            unset($applied[$ext]);
        }
        $removed = array();
        foreach ($applied as $ext => $row) {
            if (!empty($row['spliced'])) {
                $removed[] = (string) $ext;
            }
        }
        return array('status' => $status, 'removed' => $removed);
    }

    private static function result($action, $destination, $reason)
    {
        return array('action' => $action, 'destination' => $destination, 'reason' => $reason);
    }
}
