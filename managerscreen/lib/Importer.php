<?php
/**
 * Reads hand-written screening rules of this form:
 *
 *   [from-internal-custom]
 *   exten => 600/_610,1,NoOp(...)      ; 610 is allowed to call 600
 *    same => n,Goto(ext-local,600,1)
 *   exten => 600,1,NoOp(...)           ; everyone else goes to the assistant
 *    same => n,Goto(ext-local,500,1)
 *
 *   [ivr-1-custom]
 *   exten => 600,1,NoOp(...)           ; external callers go to the assistant
 *    same => n,Goto(ext-local,500,1)
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenImporter
{
    /** @return array managers (keyed by extension), warnings, contexts (extension => context names) */
    public static function parse($text)
    {
        $warnings = array();
        $entries = array();
        $context = '';
        $current = null;

        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $number => $line) {
            // Everything after an unescaped ";" is a comment.
            $line = trim(preg_replace('/(?<!\\\\);.*$/', '', $line));
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\[([^\]]+)\]/', $line, $m)) {
                $context = $m[1];
                $current = null;
                continue;
            }
            if ($context !== 'from-internal-custom' && !preg_match('/^ivr-\d+-custom$/', $context)) {
                continue;
            }
            if (preg_match('/^exten\s*=>?\s*([^,]+?)\s*,\s*[^,]+,\s*(.*)$/i', $line, $m)) {
                $current = null;
                $parts = explode('/', $m[1], 2);
                if (!preg_match('/^\d+$/', $parts[0])) {
                    $warnings[] = 'Line ' . ($number + 1) . ": pattern \"{$m[1]}\" is not supported and was skipped.";
                    continue;
                }
                $caller = null;
                if (isset($parts[1])) {
                    if (!preg_match('/^_?(\d+)$/', $parts[1], $c)) {
                        $warnings[] = 'Line ' . ($number + 1) . ": caller pattern \"{$parts[1]}\" is not supported and was skipped.";
                        continue;
                    }
                    $caller = $c[1];
                }
                $entries[] = array('context' => $context, 'extension' => $parts[0], 'caller' => $caller, 'target' => null);
                $current = count($entries) - 1;
                $application = $m[2];
            } elseif ($current !== null && preg_match('/^same\s*=>?\s*[^,]+,\s*(.*)$/i', $line, $m)) {
                $application = $m[1];
            } else {
                continue;
            }
            if (preg_match('/^Goto\(\s*ext-local\s*,\s*(\d+)\s*,\s*1\s*\)/i', $application, $g)) {
                $entries[$current]['target'] = $g[1];
            }
        }

        $found = array();
        $contexts = array();
        foreach ($entries as $e) {
            $ext = $e['extension'];
            $contexts[$ext][$e['context']] = true;
            if (!isset($found[$ext])) {
                $found[$ext] = array('internal' => null, 'external' => array(), 'allowed' => array());
            }
            if ($e['target'] === null) {
                $warnings[] = "A rule for $ext in [{$e['context']}] has no Goto(ext-local,...) and was skipped.";
            } elseif ($e['caller'] !== null) {
                if ($e['target'] === $ext && $e['context'] === 'from-internal-custom') {
                    $found[$ext]['allowed'][] = $e['caller'];
                } else {
                    $warnings[] = "The rule for caller {$e['caller']} to $ext in [{$e['context']}] is not supported and was skipped.";
                }
            } elseif ($e['target'] !== $ext) {
                if ($e['context'] === 'from-internal-custom') {
                    $found[$ext]['internal'] = $e['target'];
                } else {
                    $found[$ext]['external'][] = $e['target'];
                }
            }
        }

        $managers = array();
        foreach ($found as $ext => $f) {
            $ext = (string) $ext;
            if ($f['internal'] === null && !$f['external']) {
                $warnings[] = "Extension $ext has no redirect rule, so it was not imported.";
                continue;
            }
            $assistant = $f['internal'] !== null ? $f['internal'] : $f['external'][0];
            if (array_diff($f['external'], array($assistant))) {
                $warnings[] = "Extension $ext redirects to different numbers in different places. Only $assistant is used.";
            }
            $allowed = array_values(array_diff(array_unique($f['allowed']), array($assistant, $ext)));
            sort($allowed, SORT_STRING);
            $managers[$ext] = array(
                'extension' => $ext,
                'assistant' => $assistant,
                'enabled' => 1,
                'screen_internal' => $f['internal'] !== null ? 1 : 0,
                'screen_external' => $f['external'] ? 1 : 0,
                'mode' => 'normal',
                'allowed_extensions' => $allowed,
                'allowed_groups' => array(),
            );
        }
        ksort($managers);

        return array(
            'managers' => $managers,
            'warnings' => $warnings,
            'contexts' => array_map('array_keys', $contexts),
        );
    }
}
