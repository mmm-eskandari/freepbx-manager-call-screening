<?php
/**
 * Manager Call Screening for FreePBX 16.
 */
namespace FreePBX\modules;

require_once __DIR__ . '/lib/Engine.php';
require_once __DIR__ . '/lib/Repository.php';
require_once __DIR__ . '/lib/Importer.php';
require_once __DIR__ . '/lib/Backup.php';
require_once __DIR__ . '/lib/LogCsv.php';

class Managerscreen extends \FreePBX_Helpers implements \BMO
{
    const LOG_DAYS = 180;
    const PAGE_SIZE = 50;
    const KEEP_SNAPSHOTS = 10;

    private $FreePBX;
    private $repository;

    public function __construct($freepbx = null)
    {
        if ($freepbx === null) {
            throw new \Exception('Not given a FreePBX object');
        }
        $this->FreePBX = $freepbx;
        $this->repository = new \ManagerScreenRepository($freepbx->Database);
    }

    public function install()
    {
        $this->repository->install();
    }

    public function uninstall()
    {
        $this->repository->uninstall();
    }

    public function backup()
    {
    }

    public function restore($backup)
    {
    }

    // ---- Dialplan ----------------------------------------------------------

    public static function myDialplanHooks()
    {
        // After Core and Follow Me have generated the extensions we add to.
        return 900;
    }

    public function doDialplanHook(&$ext, $engine, $priority)
    {
        if ($engine !== 'asterisk') {
            return;
        }
        $this->repository->pruneLog(self::LOG_DAYS);
        $managers = $this->repository->getManagers();
        if (!$managers) {
            $this->repository->saveApplied(array());
            return;
        }
        $applied = array();

        // ARG1 = manager, ARG2 = entry context, ARG3 = assistant (fail-safe only)
        $c = 'sub-managerscreen';
        $ext->add($c, 's', '', new \ext_gotoif('$["${MANAGERSCREEN_PASS}" = "${ARG1}"]', 'done'));
        $ext->add($c, 's', '', new \ext_set('MANAGERSCREEN_ACTION', ''));
        $ext->add($c, 's', '', new \ext_set('MANAGERSCREEN_TARGET', ''));
        $ext->add($c, 's', '', new \ext_agi('managerscreen.php,${ARG1},${ARG2}'));
        $ext->add($c, 's', '', new \ext_gotoif('$["${MANAGERSCREEN_ACTION}" = "ALLOW"]', 'allow'));
        $ext->add($c, 's', '', new \ext_gotoif('$["${MANAGERSCREEN_ACTION}" = "REDIRECT"]', 'redirect'));
        $ext->add($c, 's', '', new \ext_noop('Manager screening script failed, using the fail-safe rule'));
        $ext->add($c, 's', '', new \ext_gotoif('$["${CALLERID(num)}" = "${ARG3}"]', 'allow'));
        $ext->add($c, 's', '', new \ext_set('MANAGERSCREEN_TARGET', '${ARG3}'));
        $ext->add($c, 's', 'redirect', new \ext_stackpop());
        $ext->add($c, 's', '', new \ext_goto('1', '${MANAGERSCREEN_TARGET}', 'ext-local'));
        // The flag stops a second check when Follow Me passes the call on to ext-local.
        $ext->add($c, 's', 'allow', new \ext_set('MANAGERSCREEN_PASS', '${ARG1}'));
        $ext->add($c, 's', 'done', new \ext_return(''));

        foreach ($managers as $manager) {
            $number = $manager['extension'];
            // Both values are written into the dialplan, so they must be plain digits.
            if (!ctype_digit((string) $number) || !ctype_digit((string) $manager['assistant'])) {
                continue;
            }
            $spliced = false;
            foreach (array('ext-local', 'ext-findmefollow') as $context) {
                if (isset($ext->_exts[$context][' ' . $number . ' '])) {
                    $ext->splice($context, $number, 0, new \ext_gosub(
                        '1', 's', $c, $number . ',${CONTEXT},' . $manager['assistant']
                    ));
                    $spliced = true;
                }
            }
            $applied[$number] = array('assistant' => $manager['assistant'], 'spliced' => $spliced);
        }
        $this->repository->saveApplied($applied);
    }

    // ---- Web interface -----------------------------------------------------

    public function doConfigPageInit($page)
    {
        if ($page !== 'managerscreen' || empty($_POST['ms_action'])) {
            return;
        }
        if (!isset($_POST['ms_token']) || !hash_equals($this->token(), (string) $_POST['ms_token'])) {
            $this->flash('danger', 'Your session expired. Please try again.');
            $this->redirect('managers');
        }

        switch ($_POST['ms_action']) {
            case 'save_manager':
                $this->handleSaveManager();
                break;
            case 'set_mode':
                $mode = $this->post('mode');
                if (array_key_exists($mode, \ManagerScreenEngine::modes())) {
                    $this->repository->setMode($this->post('id'), $mode);
                    $this->flash('success', 'Mode changed. It is active now.');
                }
                $this->redirect('managers');
                break;
            case 'export_log':
                $this->handleExportLog();
                break;
            case 'copy_apply':
                $this->handleCopy();
                break;
            case 'export':
                $this->handleExport();
                break;
            case 'restore_apply':
                $this->handleRestore();
                break;
            case 'delete_manager':
                $manager = $this->repository->getManager($this->post('id'));
                if ($manager) {
                    $this->createSnapshot('Before deleting manager ' . $manager['extension']);
                    $this->repository->deleteManager($manager['id']);
                    needreload();
                    $this->flash('success', 'Manager removed. Screening has stopped. Click Apply Config to finish.');
                }
                $this->redirect('managers');
                break;
            case 'save_group':
                $this->handleSaveGroup();
                break;
            case 'delete_group':
                $groups = $this->repository->getGroups();
                $id = (int) $this->post('id');
                if (isset($groups[$id])) {
                    $this->createSnapshot('Before deleting group ' . $groups[$id]['name']);
                    $this->repository->deleteGroup($id);
                    $this->flash('success', 'Group deleted. The change is active now.');
                }
                $this->redirect('groups');
                break;
            case 'import_apply':
                $this->handleImport();
                break;
            // The "..._preview" actions change nothing; showPage() renders them.
        }
    }

    private function handleSaveManager()
    {
        $data = array(
            'id' => (int) $this->post('id'),
            'extension' => $this->post('extension'),
            'assistant' => $this->post('assistant'),
            'enabled' => !empty($_POST['enabled']),
            'screen_internal' => !empty($_POST['screen_internal']),
            'screen_external' => !empty($_POST['screen_external']),
            'mode' => $this->post('mode'),
            'allowed_extensions' => $this->postDigits('allowed_extensions'),
            'allowed_groups' => $this->postDigits('allowed_groups'),
        );
        // The manager and the assistant can always call, so they are not listed.
        $data['allowed_extensions'] = array_values(array_diff(
            $data['allowed_extensions'], array($data['extension'], $data['assistant'])
        ));
        $errors = \ManagerScreenEngine::validateManager($data, $this->repository->getManagers());
        if ($errors) {
            $_SESSION['managerscreen_form'] = $data;
            $this->flash('danger', implode(' ', $errors));
            $this->redirect('edit', $data['id'] ? array('id' => $data['id']) : array());
        }
        $before = $data['id'] ? $this->repository->getManager($data['id']) : null;
        $this->repository->saveManager($data);
        // Only these two values are written into the dialplan.
        if (!$before || $before['extension'] !== $data['extension']) {
            needreload();
            $this->flash('warning', 'Saved. Click Apply Config to start screening this manager.');
        } elseif ($before['assistant'] !== $data['assistant']) {
            needreload();
            $this->flash('warning', 'Saved and used for calls now. Click Apply Config to update the fail-safe rule too.');
        } else {
            $this->flash('success', 'Saved. The change is active now.');
        }
        $this->redirect('managers');
    }

    /** @return array|null source, input, errors, plans */
    private function buildCopyPlan($sourceId)
    {
        $source = $this->repository->getManager($sourceId);
        if (!$source) {
            return null;
        }
        $input = array(
            'targets' => $this->postDigits('targets'),
            'parts' => isset($_POST['parts']) && is_array($_POST['parts'])
                ? array_values(array_filter($_POST['parts'], 'is_string')) : array(),
            'method' => $this->post('method'),
        );
        $plan = \ManagerScreenEngine::planCopy(
            $source, $input['targets'], $input['parts'], $input['method'], $this->repository->getManagers()
        );
        return array('source' => $source, 'input' => $input) + $plan;
    }

    private function handleCopy()
    {
        $copy = $this->buildCopyPlan($this->post('id'));
        if (!$copy) {
            $this->flash('danger', 'The manager to copy from no longer exists.');
            $this->redirect('managers');
        }
        if ($copy['errors']
            || !hash_equals(\ManagerScreenEngine::planFingerprint($copy['plans']), $this->post('fingerprint'))) {
            $this->flash('danger', 'Nothing was copied. The choices or rules changed after the preview. Preview again.');
            $this->redirect('copy', array('id' => $copy['source']['id']));
        }
        $managers = array();
        $apply = false;
        foreach ($copy['plans'] as $plan) {
            if ($plan['changed']) {
                $managers[] = $plan['manager'];
                $apply = $apply || $plan['needs_apply'];
            }
        }
        if (!$managers) {
            $this->flash('success', 'Nothing to change.');
            $this->redirect('managers');
        }
        $this->createSnapshot('Before copying rules from ' . $copy['source']['extension']);
        $this->repository->saveManagers($managers);
        $message = 'Rules copied to ' . implode(', ', array_column($managers, 'extension')) . '. ';
        if ($apply) {
            needreload();
            $this->flash('warning', $message . 'The change is active now. Click Apply Config to update the fail-safe rule too.');
        } else {
            $this->flash('success', $message . 'The change is active now.');
        }
        $this->redirect('managers');
    }

    private function handleExport()
    {
        $this->download($this->exportSettings(), 'application/json',
            'managerscreen-backup-' . date('Y-m-d-His') . '.json');
    }

    private function handleExportLog()
    {
        $result = $this->repository->searchLog($this->logFilters($_POST), \ManagerScreenLogCsv::MAX_ROWS, 0);
        $this->download(\ManagerScreenLogCsv::build($result['rows']), 'text/csv',
            'managerscreen-calls-' . date('Y-m-d-His') . '.csv');
    }

    private function download($content, $type, $filename)
    {
        // Send only the file, without any page output FreePBX has buffered.
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header("Content-Type: $type; charset=utf-8");
        header("Content-Disposition: attachment; filename=\"$filename\"");
        header('Content-Length: ' . strlen($content));
        header('Cache-Control: no-store');
        echo $content;
        exit;
    }

    private function logFilters(array $request)
    {
        $filters = array();
        foreach (array('manager', 'caller', 'action', 'from', 'to') as $key) {
            $filters[$key] = isset($request[$key]) && is_scalar($request[$key]) ? (string) $request[$key] : '';
        }
        return $filters;
    }

    /** The backup being restored: an upload, a restore point, or the copy carried over from the preview. */
    private function backupText()
    {
        if (isset($_FILES['backup_file']['tmp_name']) && is_uploaded_file($_FILES['backup_file']['tmp_name'])) {
            return (string) file_get_contents(
                $_FILES['backup_file']['tmp_name'], false, null, 0, \ManagerScreenBackup::MAX_BYTES + 1
            );
        }
        if ($this->post('snapshot') !== '') {
            return $this->repository->getSnapshotData($this->post('snapshot'));
        }
        return (string) base64_decode($this->post('backup'), true);
    }

    private function buildRestorePlan()
    {
        $text = $this->backupText();
        $plan = \ManagerScreenBackup::parse($text) + array('text' => $text, 'diff' => null, 'fingerprint' => '');
        if ($plan['data']) {
            $current = \ManagerScreenBackup::settings(
                $this->repository->getManagers(), $this->repository->getGroups()
            );
            $plan['diff'] = \ManagerScreenBackup::compare($current, $plan['data']);
            $plan['fingerprint'] = \ManagerScreenBackup::fingerprint($current, $plan['data']);
        }
        return $plan;
    }

    private function handleRestore()
    {
        $plan = $this->buildRestorePlan();
        if (!$plan['data'] || !hash_equals($plan['fingerprint'], $this->post('fingerprint'))) {
            $this->flash('danger', 'Nothing was restored. The settings changed after the preview. Preview again.');
            $this->redirect('backup');
        }
        if ($plan['diff']['changed']) {
            $this->createSnapshot('Before restoring a backup');
            $this->repository->replaceSettings($plan['data']);
        }
        if ($plan['diff']['needs_apply']) {
            needreload();
            $this->flash('warning', 'Settings restored. Click Apply Config to finish manager and assistant changes.');
        } else {
            $this->flash('success', 'Settings restored. They are active now.');
        }
        $this->redirect('managers');
    }

    /** Save the current settings. If this fails, the change that follows does not happen. */
    private function createSnapshot($reason)
    {
        $this->repository->addSnapshot($reason, $this->exportSettings(), self::KEEP_SNAPSHOTS);
    }

    private function exportSettings()
    {
        return \ManagerScreenBackup::export(
            $this->repository->getManagers(), $this->repository->getGroups(), $this->version(), date('c')
        );
    }

    private function version()
    {
        $info = simplexml_load_file(__DIR__ . '/module.xml');
        return $info ? (string) $info->version : '';
    }

    private function handleSaveGroup()
    {
        $id = (int) $this->post('id');
        $name = trim($this->post('name'));
        $duplicate = false;
        foreach ($this->repository->getGroups() as $group) {
            if ($group['id'] !== $id && strcasecmp($group['name'], $name) === 0) {
                $duplicate = true;
            }
        }
        if ($name === '' || strlen($name) > 100 || $duplicate) {
            $this->flash('danger', 'Enter a unique group name (up to 100 characters).');
            $this->redirect('group_edit', $id ? array('id' => $id) : array());
        }
        $this->repository->saveGroup($id, $name, $this->postDigits('members'));
        $this->flash('success', 'Group saved. The change is active now.');
        $this->redirect('groups');
    }

    private function handleImport()
    {
        $parsed = \ManagerScreenImporter::parse($this->post('config'));
        $imported = array();
        $skipped = array();
        foreach ($parsed['managers'] as $manager) {
            $errors = \ManagerScreenEngine::validateManager($manager, $this->repository->getManagers());
            if ($errors) {
                $skipped[] = $manager['extension'] . ': ' . implode(' ', $errors);
                continue;
            }
            if (!$imported) {
                $this->createSnapshot('Before importing old rules');
            }
            $this->repository->saveManager($manager);
            $imported[] = $manager['extension'];
        }
        if ($imported) {
            needreload();
        }
        $message = $imported
            ? 'Imported: ' . implode(', ', $imported) . '. Remove the old rules from extensions_custom.conf, then click Apply Config.'
            : 'Nothing was imported.';
        if ($skipped) {
            $message .= ' Skipped - ' . implode(' | ', $skipped);
        }
        $this->flash($imported ? 'warning' : 'danger', $message);
        $this->redirect('managers');
    }

    public function showPage()
    {
        $views = array('managers', 'edit', 'copy', 'groups', 'group_edit', 'tester', 'log', 'backup', 'help');
        $view = isset($_GET['view']) && in_array($_GET['view'], $views, true) ? $_GET['view'] : 'managers';
        // Import is now part of the Backup & Import tab; keep old links working.
        $importLink = isset($_GET['view']) && $_GET['view'] === 'import';
        if ($importLink) {
            $view = 'backup';
        }

        $data = array(
            'view' => $view,
            'token' => $this->token(),
            'flash' => isset($_SESSION['managerscreen_flash']) ? $_SESSION['managerscreen_flash'] : null,
            'users' => $this->getExtensions(),
            'managers' => $this->repository->getManagers(),
            'groups' => $this->repository->getGroups(),
            'conflicts' => $this->findConflicts(),
        );
        unset($_SESSION['managerscreen_flash']);

        if ($view === 'managers') {
            $data['apply'] = \ManagerScreenEngine::applyStatus($data['managers'], $this->repository->getApplied());
        }

        if ($view === 'copy') {
            $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
            $isPreview = $this->post('ms_action') === 'copy_preview';
            $copy = $isPreview ? $this->buildCopyPlan($id) : null;
            $data['source'] = $this->repository->getManager($id);
            $data['input'] = $copy ? $copy['input'] : array(
                'targets' => array(), 'parts' => array('allowed_extensions', 'allowed_groups'), 'method' => 'add',
            );
            $data['copy'] = $copy;
        } elseif ($view === 'backup') {
            $data['restore'] = $this->post('ms_action') === 'restore_preview' ? $this->buildRestorePlan() : null;
            $data['snapshots'] = $this->repository->getSnapshots();
            $data['keep'] = self::KEEP_SNAPSHOTS;
            $isPreview = $this->post('ms_action') === 'import_preview';
            $data['config'] = $isPreview ? $this->post('config') : '';
            $data['preview'] = $isPreview ? \ManagerScreenImporter::parse($data['config']) : null;
            $data['import_open'] = $isPreview || $importLink;
        } elseif ($view === 'help') {
            $data['version'] = $this->version();
            $data['log_days'] = self::LOG_DAYS;
        } elseif ($view === 'edit') {
            $form = isset($_SESSION['managerscreen_form']) ? $_SESSION['managerscreen_form'] : null;
            unset($_SESSION['managerscreen_form']);
            if (!$form && !empty($_GET['id'])) {
                $form = $this->repository->getManager($_GET['id']);
            }
            $data['duplicate_of'] = '';
            if (!$form && !empty($_GET['duplicate'])) {
                $original = $this->repository->getManager($_GET['duplicate']);
                if ($original) {
                    $data['duplicate_of'] = $original['extension'];
                    $form = array('id' => 0, 'extension' => '') + $original;
                }
            }
            $data['form'] = $form ? $form : array(
                'id' => 0, 'extension' => '', 'assistant' => '', 'enabled' => 1,
                'screen_internal' => 1, 'screen_external' => 1, 'mode' => 'normal',
                'allowed_extensions' => array(), 'allowed_groups' => array(),
            );
        } elseif ($view === 'group_edit') {
            $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
            $data['form'] = isset($data['groups'][$id])
                ? $data['groups'][$id]
                : array('id' => 0, 'name' => '', 'members' => array());
        } elseif ($view === 'tester') {
            $data += $this->runTest();
        } elseif ($view === 'log') {
            $this->repository->pruneLog(self::LOG_DAYS);
            $filters = $this->logFilters($_GET);
            $number = max(1, (int) $this->get('p'));
            $result = $this->repository->searchLog($filters, self::PAGE_SIZE, ($number - 1) * self::PAGE_SIZE);
            $data['filters'] = $filters;
            $data['page_number'] = $number;
            $data['page_count'] = max(1, (int) ceil($result['total'] / self::PAGE_SIZE));
            $data['total'] = $result['total'];
            $data['rows'] = $result['rows'];
            $data['log_days'] = self::LOG_DAYS;
        }

        return load_view(__DIR__ . '/views/main.php', $data);
    }

    private function runTest()
    {
        $input = array(
            'manager' => $this->get('manager'),
            'source' => $this->get('source') !== '' ? $this->get('source') : 'internal',
            'caller' => trim($this->get('caller')),
        );
        $result = null;
        if ($input['manager'] !== '' && array_key_exists($input['source'], \ManagerScreenEngine::sources())) {
            $record = $this->repository->getManagerByExtension($input['manager']);
            $result = \ManagerScreenEngine::decide(
                $record, $this->repository->getGroupMembers(), $input['source'], $input['caller']
            );
            if ($result['destination'] === '') {
                $result['destination'] = $input['manager'];
            }
        }
        return array('input' => $input, 'result' => $result);
    }

    /** @return array extension => display name */
    private function getExtensions()
    {
        $list = array();
        foreach ((array) $this->FreePBX->Core->getAllUsers() as $user) {
            $list[(string) $user['extension']] = (string) $user['name'];
        }
        return $list;
    }

    /**
     * Hand-written rules take priority over the module, so warn about any
     * that still cover a protected manager.
     *
     * @return array extension => context names
     */
    private function findConflicts()
    {
        $file = $this->FreePBX->Config->get('ASTETCDIR') . '/extensions_custom.conf';
        if (!is_readable($file)) {
            return array();
        }
        $parsed = \ManagerScreenImporter::parse(file_get_contents($file));
        $conflicts = array();
        foreach ($this->repository->getManagers() as $manager) {
            if (isset($parsed['contexts'][$manager['extension']])) {
                $conflicts[$manager['extension']] = $parsed['contexts'][$manager['extension']];
            }
        }
        return $conflicts;
    }

    // ---- Request helpers ---------------------------------------------------

    private function post($key)
    {
        return isset($_POST[$key]) && is_scalar($_POST[$key]) ? (string) $_POST[$key] : '';
    }

    private function get($key)
    {
        return isset($_GET[$key]) && is_scalar($_GET[$key]) ? (string) $_GET[$key] : '';
    }

    private function postDigits($key)
    {
        $values = isset($_POST[$key]) && is_array($_POST[$key]) ? $_POST[$key] : array();
        return array_values(array_filter($values, function ($v) {
            return is_scalar($v) && ctype_digit((string) $v);
        }));
    }

    private function token()
    {
        if (empty($_SESSION['managerscreen_token'])) {
            $_SESSION['managerscreen_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['managerscreen_token'];
    }

    private function flash($type, $message)
    {
        $_SESSION['managerscreen_flash'] = array('type' => $type, 'message' => $message);
    }

    private function redirect($view, array $params = array())
    {
        $query = http_build_query(array('display' => 'managerscreen', 'view' => $view) + $params);
        header('Location: config.php?' . $query);
        exit;
    }
}
