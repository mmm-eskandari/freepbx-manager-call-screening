<?php
/**
 * Export and restore of the module's settings as JSON. The call log is not included.
 *
 * Groups are referred to by name, because database ids differ between servers.
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenBackup
{
    const FORMAT = 'managerscreen-backup';
    const FORMAT_VERSION = 1;
    const MAX_BYTES = 1048576;

    /**
     * @param array $managers Manager records from the repository
     * @param array $groups   Groups from the repository, keyed by id
     * @return array Settings in a stable order
     */
    public static function settings(array $managers, array $groups)
    {
        $data = array('groups' => array(), 'managers' => array());
        foreach ($groups as $group) {
            $data['groups'][] = array(
                'name' => (string) $group['name'],
                'members' => self::sorted($group['members']),
            );
        }
        usort($data['groups'], function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        foreach ($managers as $m) {
            $names = array();
            foreach ($m['allowed_groups'] as $id) {
                if (isset($groups[$id])) {
                    $names[] = $groups[$id]['name'];
                }
            }
            $data['managers'][] = array(
                'extension' => (string) $m['extension'],
                'assistant' => (string) $m['assistant'],
                'enabled' => !empty($m['enabled']),
                'screen_internal' => !empty($m['screen_internal']),
                'screen_external' => !empty($m['screen_external']),
                'mode' => (string) $m['mode'],
                'allowed_extensions' => self::sorted($m['allowed_extensions']),
                'allowed_groups' => self::sorted($names),
            );
        }
        usort($data['managers'], function ($a, $b) {
            return strcmp($a['extension'], $b['extension']);
        });
        return $data;
    }

    /** @return string JSON file contents */
    public static function export(array $managers, array $groups, $moduleVersion, $created)
    {
        $file = array(
            'format' => self::FORMAT,
            'format_version' => self::FORMAT_VERSION,
            'module_version' => (string) $moduleVersion,
            'created' => (string) $created,
        ) + self::settings($managers, $groups);
        return json_encode($file, JSON_PRETTY_PRINT) . "\n";
    }

    /**
     * Read and strictly check a backup file. Values from it can end up in the
     * dialplan, so anything unexpected rejects the whole file.
     *
     * @return array errors, data (null when there are errors)
     */
    public static function parse($json)
    {
        if (strlen((string) $json) > self::MAX_BYTES) {
            return self::fail('The file is too large.');
        }
        $file = json_decode((string) $json, true);
        if (!is_array($file) || !isset($file['format']) || $file['format'] !== self::FORMAT) {
            return self::fail('This is not a Manager Call Screening backup file.');
        }
        if (!isset($file['format_version']) || $file['format_version'] !== self::FORMAT_VERSION) {
            return self::fail('This backup version is not supported.');
        }
        if (!isset($file['groups'], $file['managers']) || !is_array($file['groups']) || !is_array($file['managers'])) {
            return self::fail('The backup file is incomplete.');
        }

        $errors = array();
        $groups = array();
        $names = array();
        foreach ($file['groups'] as $g) {
            $name = is_array($g) && isset($g['name']) && is_string($g['name']) ? trim($g['name']) : '';
            if ($name === '' || strlen($name) > 100 || !isset($g['members']) || !self::isExtensionList($g['members'])) {
                $errors[] = 'A group in the file is not valid.';
                continue;
            }
            if (isset($names[strtolower($name)])) {
                $errors[] = "Group \"$name\" appears twice.";
                continue;
            }
            $names[strtolower($name)] = $name;
            $groups[] = array('name' => $name, 'members' => self::sorted(array_unique($g['members'])));
        }

        $managers = array();
        foreach ($file['managers'] as $m) {
            if (!self::isManager($m)) {
                $errors[] = 'A manager in the file is not valid.';
                continue;
            }
            foreach ($m['allowed_groups'] as $name) {
                if (!in_array($name, $names, true)) {
                    $errors[] = "Manager {$m['extension']} uses a group that is not in the file.";
                }
            }
            $managers[] = array(
                'extension' => $m['extension'],
                'assistant' => $m['assistant'],
                'enabled' => $m['enabled'],
                'screen_internal' => $m['screen_internal'],
                'screen_external' => $m['screen_external'],
                'mode' => $m['mode'],
                'allowed_extensions' => self::sorted(array_unique($m['allowed_extensions'])),
                'allowed_groups' => self::sorted(array_unique($m['allowed_groups'])),
            );
        }

        // The same rules as the edit form: no duplicates and no protected assistants.
        foreach ($managers as $index => $m) {
            $others = array();
            foreach ($managers as $otherIndex => $other) {
                if ($otherIndex !== $index) {
                    $others[] = array('id' => $otherIndex + 1) + $other;
                }
            }
            foreach (ManagerScreenEngine::validateManager($m, $others) as $error) {
                $errors[] = $m['extension'] . ': ' . $error;
            }
        }

        if ($errors) {
            return array('errors' => array_values(array_unique($errors)), 'data' => null);
        }
        return array('errors' => array(), 'data' => array(
            'groups' => $groups,
            'managers' => $managers,
            'module_version' => isset($file['module_version']) && is_string($file['module_version']) ? $file['module_version'] : '',
            'created' => isset($file['created']) && is_string($file['created']) ? $file['created'] : '',
        ));
    }

    /**
     * What a restore would change.
     *
     * @param array $current Result of settings()
     * @param array $new     Data returned by parse()
     * @return array managers and groups (each with added, removed, changed), changed, needs_apply
     */
    public static function compare(array $current, array $new)
    {
        $result = array(
            'managers' => self::difference($current['managers'], $new['managers'], 'extension'),
            'groups' => self::difference($current['groups'], $new['groups'], 'name'),
        );
        $result['changed'] = (bool) array_filter(array_merge(
            array_values($result['managers']), array_values($result['groups'])
        ));
        // Only manager and assistant numbers are written into the dialplan.
        $result['needs_apply'] = self::routing($current['managers']) !== self::routing($new['managers']);
        return $result;
    }

    /** Identifies a previewed restore: the same file applied to the same settings. */
    public static function fingerprint(array $current, array $new)
    {
        return hash('sha256', json_encode(array($current, $new['groups'], $new['managers'])));
    }

    private static function difference(array $old, array $new, $key)
    {
        $oldMap = array();
        foreach ($old as $row) {
            $oldMap[$row[$key]] = $row;
        }
        $result = array('added' => array(), 'removed' => array(), 'changed' => array());
        foreach ($new as $row) {
            $id = $row[$key];
            if (!isset($oldMap[$id])) {
                $result['added'][] = (string) $id;
            } elseif ($oldMap[$id] != $row) {
                $result['changed'][] = (string) $id;
            }
            unset($oldMap[$id]);
        }
        foreach ($oldMap as $row) {
            $result['removed'][] = (string) $row[$key];
        }
        return $result;
    }

    private static function routing(array $managers)
    {
        $map = array();
        foreach ($managers as $m) {
            $map[$m['extension']] = $m['assistant'];
        }
        ksort($map);
        return $map;
    }

    private static function isManager($m)
    {
        if (!is_array($m) || !isset($m['extension'], $m['assistant'], $m['enabled'], $m['screen_internal'],
            $m['screen_external'], $m['mode'], $m['allowed_extensions'], $m['allowed_groups'])) {
            return false;
        }
        return self::isExtension($m['extension']) && self::isExtension($m['assistant'])
            && is_bool($m['enabled']) && is_bool($m['screen_internal']) && is_bool($m['screen_external'])
            && is_string($m['mode']) && array_key_exists($m['mode'], ManagerScreenEngine::modes())
            && self::isExtensionList($m['allowed_extensions'])
            && is_array($m['allowed_groups'])
            && count(array_filter($m['allowed_groups'], 'is_string')) === count($m['allowed_groups']);
    }

    private static function isExtension($value)
    {
        // \z, not $, so a trailing newline is rejected.
        return is_string($value) && preg_match('/^\d{2,10}\z/', $value) === 1;
    }

    private static function isExtensionList($list)
    {
        if (!is_array($list)) {
            return false;
        }
        // These are only compared with caller numbers, never written into the dialplan.
        foreach ($list as $value) {
            if (!is_string($value) || !preg_match('/^\d{1,20}\z/', $value)) {
                return false;
            }
        }
        return true;
    }

    private static function sorted(array $values)
    {
        $values = array_values(array_map('strval', $values));
        sort($values, SORT_STRING);
        return $values;
    }

    private static function fail($message)
    {
        return array('errors' => array($message), 'data' => null);
    }
}
