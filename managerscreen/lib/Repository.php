<?php
/**
 * Database access. Takes any PDO connection (FreePBX uses MySQL/MariaDB;
 * the local tests use SQLite).
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenRepository
{
    private $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    public function install()
    {
        $sqlite = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $id = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $suffix = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

        $tables = array(
            "managerscreen_managers (
                id $id,
                extension VARCHAR(20) NOT NULL UNIQUE,
                assistant VARCHAR(20) NOT NULL,
                enabled INT NOT NULL DEFAULT 1,
                screen_internal INT NOT NULL DEFAULT 1,
                screen_external INT NOT NULL DEFAULT 1,
                mode VARCHAR(20) NOT NULL DEFAULT 'normal'
            )",
            "managerscreen_allowed (
                manager_id INT NOT NULL,
                type VARCHAR(5) NOT NULL,
                value VARCHAR(20) NOT NULL,
                PRIMARY KEY (manager_id, type, value)
            )",
            "managerscreen_groups (
                id $id,
                name VARCHAR(100) NOT NULL UNIQUE
            )",
            "managerscreen_group_members (
                group_id INT NOT NULL,
                extension VARCHAR(20) NOT NULL,
                PRIMARY KEY (group_id, extension)
            )",
            "managerscreen_log (
                id $id,
                created DATETIME NOT NULL,
                uniqueid VARCHAR(150) NOT NULL DEFAULT '',
                manager VARCHAR(20) NOT NULL,
                caller VARCHAR(80) NOT NULL DEFAULT '',
                caller_id VARCHAR(80) NOT NULL DEFAULT '',
                caller_name VARCHAR(150) NOT NULL DEFAULT '',
                source VARCHAR(10) NOT NULL,
                mode VARCHAR(20) NOT NULL DEFAULT '',
                action VARCHAR(10) NOT NULL,
                destination VARCHAR(20) NOT NULL DEFAULT '',
                reason VARCHAR(40) NOT NULL
            )",
            "managerscreen_snapshots (
                id $id,
                created DATETIME NOT NULL,
                reason VARCHAR(190) NOT NULL,
                data MEDIUMTEXT NOT NULL
            )",
            "managerscreen_audit (
                id $id,
                created DATETIME NOT NULL,
                username VARCHAR(80) NOT NULL DEFAULT '',
                ip VARCHAR(45) NOT NULL DEFAULT '',
                event VARCHAR(30) NOT NULL,
                subject VARCHAR(190) NOT NULL DEFAULT '',
                details TEXT NOT NULL
            )",
            "managerscreen_applied (
                extension VARCHAR(20) NOT NULL PRIMARY KEY,
                assistant VARCHAR(20) NOT NULL,
                spliced INT NOT NULL
            )",
        );
        foreach ($tables as $table) {
            $this->db->exec("CREATE TABLE IF NOT EXISTS $table$suffix");
        }
    }

    public function uninstall()
    {
        foreach (array('managers', 'allowed', 'groups', 'group_members', 'log', 'snapshots', 'applied', 'audit') as $name) {
            $this->db->exec("DROP TABLE IF EXISTS managerscreen_$name");
        }
    }

    // ---- Managers ----------------------------------------------------------

    public function getManagers()
    {
        $rows = $this->all('SELECT * FROM managerscreen_managers ORDER BY extension');
        return array_map(array($this, 'withAllowed'), $rows);
    }

    public function getManager($id)
    {
        $rows = $this->all('SELECT * FROM managerscreen_managers WHERE id = ?', array((int) $id));
        return $rows ? $this->withAllowed($rows[0]) : null;
    }

    public function getManagerByExtension($extension)
    {
        $rows = $this->all('SELECT * FROM managerscreen_managers WHERE extension = ?', array((string) $extension));
        return $rows ? $this->withAllowed($rows[0]) : null;
    }

    /** @return int The manager id */
    public function saveManager(array $m)
    {
        return $this->transaction(function () use ($m) {
            return $this->writeManager($m);
        });
    }

    /** Saves several managers, all or none. */
    public function saveManagers(array $managers)
    {
        $this->transaction(function () use ($managers) {
            foreach ($managers as $m) {
                $this->writeManager($m);
            }
        });
    }

    private function writeManager(array $m)
    {
        $values = array(
            (string) $m['extension'],
            (string) $m['assistant'],
            empty($m['enabled']) ? 0 : 1,
            empty($m['screen_internal']) ? 0 : 1,
            empty($m['screen_external']) ? 0 : 1,
            (string) $m['mode'],
        );
        if (!empty($m['id'])) {
            $id = (int) $m['id'];
            $values[] = $id;
            $this->run('UPDATE managerscreen_managers SET extension = ?, assistant = ?, enabled = ?,
                screen_internal = ?, screen_external = ?, mode = ? WHERE id = ?', $values);
        } else {
            $this->run('INSERT INTO managerscreen_managers
                (extension, assistant, enabled, screen_internal, screen_external, mode)
                VALUES (?, ?, ?, ?, ?, ?)', $values);
            $id = (int) $this->db->lastInsertId();
        }
        $this->run('DELETE FROM managerscreen_allowed WHERE manager_id = ?', array($id));
        $lists = array('ext' => $m['allowed_extensions'], 'group' => $m['allowed_groups']);
        foreach ($lists as $type => $list) {
            foreach (array_unique(array_map('strval', $list)) as $value) {
                $this->run('INSERT INTO managerscreen_allowed (manager_id, type, value) VALUES (?, ?, ?)',
                    array($id, $type, $value));
            }
        }
        return $id;
    }

    public function setMode($id, $mode)
    {
        $this->run('UPDATE managerscreen_managers SET mode = ? WHERE id = ?', array($mode, (int) $id));
    }

    public function deleteManager($id)
    {
        $this->run('DELETE FROM managerscreen_allowed WHERE manager_id = ?', array((int) $id));
        $this->run('DELETE FROM managerscreen_managers WHERE id = ?', array((int) $id));
    }

    private function withAllowed(array $row)
    {
        $row['allowed_extensions'] = array();
        $row['allowed_groups'] = array();
        $allowed = $this->all('SELECT type, value FROM managerscreen_allowed WHERE manager_id = ? ORDER BY value',
            array((int) $row['id']));
        foreach ($allowed as $a) {
            if ($a['type'] === 'group') {
                $row['allowed_groups'][] = (int) $a['value'];
            } else {
                $row['allowed_extensions'][] = (string) $a['value'];
            }
        }
        return $row;
    }

    // ---- Groups ------------------------------------------------------------

    /** @return array id => array(id, name, members) */
    public function getGroups()
    {
        $groups = array();
        foreach ($this->all('SELECT id, name FROM managerscreen_groups ORDER BY name') as $g) {
            $groups[(int) $g['id']] = array('id' => (int) $g['id'], 'name' => $g['name'], 'members' => array());
        }
        foreach ($this->all('SELECT group_id, extension FROM managerscreen_group_members ORDER BY extension') as $m) {
            if (isset($groups[(int) $m['group_id']])) {
                $groups[(int) $m['group_id']]['members'][] = (string) $m['extension'];
            }
        }
        return $groups;
    }

    /** @return array id => member extensions */
    public function getGroupMembers()
    {
        $map = array();
        foreach ($this->getGroups() as $id => $group) {
            $map[$id] = $group['members'];
        }
        return $map;
    }

    public function saveGroup($id, $name, array $members)
    {
        return $this->transaction(function () use ($id, $name, $members) {
            return $this->writeGroup($id, $name, $members);
        });
    }

    private function writeGroup($id, $name, array $members)
    {
        if ($id) {
            $this->run('UPDATE managerscreen_groups SET name = ? WHERE id = ?', array($name, (int) $id));
            $groupId = (int) $id;
        } else {
            $this->run('INSERT INTO managerscreen_groups (name) VALUES (?)', array($name));
            $groupId = (int) $this->db->lastInsertId();
        }
        $this->run('DELETE FROM managerscreen_group_members WHERE group_id = ?', array($groupId));
        foreach (array_unique(array_map('strval', $members)) as $extension) {
            $this->run('INSERT INTO managerscreen_group_members (group_id, extension) VALUES (?, ?)',
                array($groupId, $extension));
        }
        return $groupId;
    }

    public function deleteGroup($id)
    {
        $this->run("DELETE FROM managerscreen_allowed WHERE type = 'group' AND value = ?", array((string) (int) $id));
        $this->run('DELETE FROM managerscreen_group_members WHERE group_id = ?', array((int) $id));
        $this->run('DELETE FROM managerscreen_groups WHERE id = ?', array((int) $id));
    }

    // ---- Restore -----------------------------------------------------------

    /**
     * Replace all managers and groups, all or nothing. The call log is kept.
     *
     * @param array $data Checked data from ManagerScreenBackup::parse()
     */
    public function replaceSettings(array $data)
    {
        $this->transaction(function () use ($data) {
            foreach (array('allowed', 'managers', 'group_members', 'groups') as $name) {
                $this->run("DELETE FROM managerscreen_$name");
            }
            $ids = array();
            foreach ($data['groups'] as $group) {
                $ids[$group['name']] = $this->writeGroup(0, $group['name'], $group['members']);
            }
            foreach ($data['managers'] as $manager) {
                $groupIds = array();
                foreach ($manager['allowed_groups'] as $name) {
                    $groupIds[] = $ids[$name];
                }
                $manager['id'] = 0;
                $manager['allowed_groups'] = $groupIds;
                $this->writeManager($manager);
            }
        });
    }

    // ---- Restore points ----------------------------------------------------

    public function addSnapshot($reason, $data, $keep)
    {
        preg_match('/^.{0,190}/us', (string) $reason, $m);
        $this->run('INSERT INTO managerscreen_snapshots (created, reason, data) VALUES (?, ?, ?)',
            array(date('Y-m-d H:i:s'), isset($m[0]) ? $m[0] : '', $data));
        $rows = $this->all('SELECT id FROM managerscreen_snapshots ORDER BY id DESC LIMIT 1 OFFSET ' . (int) $keep);
        if ($rows) {
            $this->run('DELETE FROM managerscreen_snapshots WHERE id <= ?', array((int) $rows[0]['id']));
        }
    }

    /** Newest first, without the data. */
    public function getSnapshots()
    {
        return $this->all('SELECT id, created, reason FROM managerscreen_snapshots ORDER BY id DESC');
    }

    /** @return string The backup JSON, or '' when there is no such restore point */
    public function getSnapshotData($id)
    {
        $rows = $this->all('SELECT data FROM managerscreen_snapshots WHERE id = ?', array((int) $id));
        return $rows ? (string) $rows[0]['data'] : '';
    }

    // ---- Applied state -----------------------------------------------------

    /** @param array $applied extension => array(assistant, spliced) */
    public function saveApplied(array $applied)
    {
        $this->transaction(function () use ($applied) {
            $this->run('DELETE FROM managerscreen_applied');
            foreach ($applied as $extension => $row) {
                $this->run('INSERT INTO managerscreen_applied (extension, assistant, spliced) VALUES (?, ?, ?)',
                    array((string) $extension, (string) $row['assistant'], empty($row['spliced']) ? 0 : 1));
            }
        });
    }

    public function getApplied()
    {
        $applied = array();
        foreach ($this->all('SELECT extension, assistant, spliced FROM managerscreen_applied') as $row) {
            $applied[(string) $row['extension']] = array(
                'assistant' => (string) $row['assistant'], 'spliced' => (int) $row['spliced'],
            );
        }
        return $applied;
    }

    // ---- Call log ----------------------------------------------------------

    public function addLog(array $entry)
    {
        $limits = array(
            'created' => 19, 'uniqueid' => 150, 'manager' => 20, 'caller' => 80, 'caller_id' => 80,
            'caller_name' => 150, 'source' => 10, 'mode' => 20, 'action' => 10, 'destination' => 20,
            'reason' => 40,
        );
        $values = array();
        foreach ($limits as $column => $length) {
            $value = isset($entry[$column]) ? (string) $entry[$column] : '';
            // Caller names come from outside, so make sure they are valid UTF-8 and fit.
            $value = preg_replace('/[^\x20-\x7E\x{80}-\x{10FFFF}]/u', '', $value);
            if ($value === null) {
                $value = '';
            }
            preg_match('/^.{0,' . $length . '}/u', $value, $m);
            $values[] = $m[0];
        }
        $columns = implode(', ', array_keys($limits));
        $marks = implode(', ', array_fill(0, count($limits), '?'));
        $this->run("INSERT INTO managerscreen_log ($columns) VALUES ($marks)", $values);
    }

    /**
     * @param array $filters manager, caller, action, from (Y-m-d), to (Y-m-d)
     * @return array rows, total
     */
    public function searchLog(array $filters, $limit, $offset)
    {
        $where = array();
        $params = array();
        if (!empty($filters['manager'])) {
            $where[] = 'manager = ?';
            $params[] = $filters['manager'];
        }
        if (!empty($filters['caller'])) {
            $where[] = '(caller LIKE ? OR caller_id LIKE ? OR caller_name LIKE ?)';
            $like = '%' . $filters['caller'] . '%';
            array_push($params, $like, $like, $like);
        }
        if (!empty($filters['action'])) {
            $where[] = 'action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['from'])) {
            $where[] = 'created >= ?';
            $params[] = $filters['from'] . ' 00:00:00';
        }
        if (!empty($filters['to'])) {
            $where[] = 'created <= ?';
            $params[] = $filters['to'] . ' 23:59:59';
        }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = $this->all("SELECT COUNT(*) AS c FROM managerscreen_log$sql", $params);
        $rows = $this->all("SELECT * FROM managerscreen_log$sql ORDER BY id DESC LIMIT "
            . (int) $limit . ' OFFSET ' . (int) $offset, $params);
        return array('rows' => $rows, 'total' => (int) $total[0]['c']);
    }

    public function pruneLog($days)
    {
        $this->run('DELETE FROM managerscreen_log WHERE created < ?',
            array(date('Y-m-d H:i:s', time() - (int) $days * 86400)));
    }

    // ---- Activity log ------------------------------------------------------

    public function addAudit(array $entry)
    {
        $limits = array('username' => 80, 'ip' => 45, 'event' => 30, 'subject' => 190, 'details' => 4000);
        $values = array(date('Y-m-d H:i:s'));
        foreach ($limits as $column => $length) {
            $value = isset($entry[$column]) ? (string) $entry[$column] : '';
            $value = preg_replace('/[^\x20-\x7E\x{80}-\x{10FFFF}]/u', '', $value);
            if ($value === null) {
                $value = '';
            }
            preg_match('/^.{0,' . $length . '}/u', $value, $m);
            $values[] = $m[0];
        }
        $this->run('INSERT INTO managerscreen_audit (created, username, ip, event, subject, details)
            VALUES (?, ?, ?, ?, ?, ?)', $values);
    }

    /**
     * @param array $filters event, user, text (subject or details), from (Y-m-d), to (Y-m-d)
     * @return array rows, total
     */
    public function searchAudit(array $filters, $limit, $offset)
    {
        $where = array();
        $params = array();
        if (!empty($filters['event'])) {
            $where[] = 'event = ?';
            $params[] = $filters['event'];
        }
        if (!empty($filters['user'])) {
            $where[] = 'username = ?';
            $params[] = $filters['user'];
        }
        if (!empty($filters['text'])) {
            $where[] = '(subject LIKE ? OR details LIKE ?)';
            $like = '%' . $filters['text'] . '%';
            array_push($params, $like, $like);
        }
        if (!empty($filters['from'])) {
            $where[] = 'created >= ?';
            $params[] = $filters['from'] . ' 00:00:00';
        }
        if (!empty($filters['to'])) {
            $where[] = 'created <= ?';
            $params[] = $filters['to'] . ' 23:59:59';
        }
        $sql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = $this->all("SELECT COUNT(*) AS c FROM managerscreen_audit$sql", $params);
        $rows = $this->all("SELECT * FROM managerscreen_audit$sql ORDER BY id DESC LIMIT "
            . (int) $limit . ' OFFSET ' . (int) $offset, $params);
        return array('rows' => $rows, 'total' => (int) $total[0]['c']);
    }

    /** @return array The user names that appear in the activity log */
    public function auditUsers()
    {
        return array_column($this->all("SELECT DISTINCT username FROM managerscreen_audit
            WHERE username <> '' ORDER BY username"), 'username');
    }

    public function pruneAudit($days)
    {
        $this->run('DELETE FROM managerscreen_audit WHERE created < ?',
            array(date('Y-m-d H:i:s', time() - (int) $days * 86400)));
    }

    // ---- Helpers -----------------------------------------------------------

    private function run($sql, array $params = array())
    {
        $statement = $this->db->prepare($sql);
        if (!$statement || !$statement->execute($params)) {
            throw new RuntimeException('Database query failed.');
        }
        return $statement;
    }

    private function all($sql, array $params = array())
    {
        return $this->run($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
    }

    private function transaction($work)
    {
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Exception $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
