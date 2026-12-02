<?php
/**
 * Wording for the Activity Log (who changed what) and its CSV export.
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenAudit
{
    const MAX_ROWS = 50000;

    /** @return array event key => label */
    public static function events()
    {
        return array(
            'manager_added' => 'Manager added',
            'manager_changed' => 'Manager changed',
            'manager_deleted' => 'Manager deleted',
            'mode_changed' => 'Mode changed',
            'group_added' => 'Group added',
            'group_changed' => 'Group changed',
            'group_deleted' => 'Group deleted',
            'rules_copied' => 'Rules copied',
            'rules_imported' => 'Old rules imported',
            'settings_restored' => 'Settings restored',
            'applied' => 'Apply Config',
            'backup_downloaded' => 'Backup downloaded',
            'log_exported' => 'Call log exported',
            'activity_exported' => 'Activity log exported',
        );
    }

    public static function eventLabel($event)
    {
        $events = self::events();
        return isset($events[$event]) ? $events[$event] : (string) $event;
    }

    /** One line that describes a new manager. */
    public static function describeManager(array $m, array $groups)
    {
        $parts = array(
            'assistant ' . $m['assistant'],
            'mode ' . self::mode($m['mode']),
            'internal ' . (empty($m['screen_internal']) ? 'not screened' : 'screened'),
            'external ' . (empty($m['screen_external']) ? 'not screened' : 'screened'),
            'screening ' . (empty($m['enabled']) ? 'disabled' : 'enabled'),
        );
        $parts[] = 'allowed extensions: ' . self::listText($m['allowed_extensions']);
        $parts[] = 'allowed groups: ' . self::listText(self::groupNames($m['allowed_groups'], $groups));
        return implode('; ', $parts);
    }

    /**
     * What differs between two versions of a manager.
     *
     * @return array of short sentences, empty when nothing differs
     */
    public static function managerChanges(array $before, array $after, array $groups)
    {
        $changes = array();
        if ((string) $before['extension'] !== (string) $after['extension']) {
            $changes[] = 'extension ' . $before['extension'] . ' to ' . $after['extension'];
        }
        if ((string) $before['assistant'] !== (string) $after['assistant']) {
            $changes[] = 'assistant ' . $before['assistant'] . ' to ' . $after['assistant'];
        }
        if ((string) $before['mode'] !== (string) $after['mode']) {
            $changes[] = 'mode ' . self::mode($before['mode']) . ' to ' . self::mode($after['mode']);
        }
        $flags = array(
            'enabled' => array('screening', 'enabled', 'disabled'),
            'screen_internal' => array('internal calls', 'screened', 'not screened'),
            'screen_external' => array('external calls', 'screened', 'not screened'),
        );
        foreach ($flags as $key => $text) {
            if (empty($before[$key]) !== empty($after[$key])) {
                $changes[] = $text[0] . ' ' . (empty($after[$key]) ? $text[2] : $text[1]);
            }
        }
        $lists = array(
            'allowed extensions' => array($before['allowed_extensions'], $after['allowed_extensions']),
            'allowed groups' => array(
                self::groupNames($before['allowed_groups'], $groups), self::groupNames($after['allowed_groups'], $groups),
            ),
        );
        foreach ($lists as $title => $pair) {
            $change = self::listChange($pair[0], $pair[1]);
            if ($change !== '') {
                $changes[] = $title . ' ' . $change;
            }
        }
        return $changes;
    }

    /** "added 150, 151; removed 152", or '' when the lists are equal. */
    public static function listChange(array $before, array $after)
    {
        $before = array_map('strval', $before);
        $after = array_map('strval', $after);
        $added = array_values(array_diff($after, $before));
        $removed = array_values(array_diff($before, $after));
        sort($added, SORT_STRING);
        sort($removed, SORT_STRING);
        $parts = array();
        if ($added) {
            $parts[] = 'added ' . implode(', ', $added);
        }
        if ($removed) {
            $parts[] = 'removed ' . implode(', ', $removed);
        }
        return implode('; ', $parts);
    }

    /** What differs between two versions of a group. */
    public static function groupChanges(array $before, array $after)
    {
        $changes = array();
        if ($before['name'] !== $after['name']) {
            $changes[] = 'name "' . $before['name'] . '" to "' . $after['name'] . '"';
        }
        $members = self::listChange($before['members'], $after['members']);
        if ($members !== '') {
            $changes[] = 'members ' . $members;
        }
        return $changes;
    }

    /** @return array of group names for the given ids */
    private static function groupNames(array $ids, array $groups)
    {
        $names = array();
        foreach ($ids as $id) {
            $names[] = isset($groups[$id]) ? $groups[$id]['name'] : 'group ' . $id;
        }
        sort($names, SORT_STRING);
        return $names;
    }

    private static function listText(array $values)
    {
        $values = array_map('strval', $values);
        sort($values, SORT_STRING);
        return $values ? implode(', ', $values) : 'none';
    }

    private static function mode($mode)
    {
        $modes = ManagerScreenEngine::modes();
        return isset($modes[$mode]) ? $modes[$mode] : (string) $mode;
    }

    /** @param array $rows Activity log rows from the repository */
    public static function csv(array $rows)
    {
        $handle = fopen('php://temp', 'r+');
        // The byte order mark makes Excel read the file as UTF-8.
        fwrite($handle, "\xEF\xBB\xBF");
        $lines = array(array('Time', 'User', 'IP address', 'Event', 'Subject', 'Details'));
        foreach ($rows as $row) {
            $lines[] = array(
                $row['created'], $row['username'], $row['ip'], self::eventLabel($row['event']),
                $row['subject'], $row['details'],
            );
        }
        foreach ($lines as $cells) {
            // Details can contain text typed by users (group names), so make formulas harmless.
            fputcsv($handle, array_map(array('ManagerScreenLogCsv', 'safeCell'), $cells), ',', '"', '');
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }
}
