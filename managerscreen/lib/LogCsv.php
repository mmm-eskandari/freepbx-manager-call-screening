<?php
/**
 * Call log as a CSV file that opens in Excel.
 *
 * Must stay compatible with PHP 7.4.
 */
class ManagerScreenLogCsv
{
    const MAX_ROWS = 50000;

    /** @param array $rows Log rows from the repository */
    public static function build(array $rows)
    {
        $sources = ManagerScreenEngine::sources();
        $modes = ManagerScreenEngine::modes();
        $handle = fopen('php://temp', 'r+');
        // The byte order mark makes Excel read the file as UTF-8.
        fwrite($handle, "\xEF\xBB\xBF");
        self::line($handle, array('Time', 'Manager', 'Caller', 'Caller ID', 'Caller name', 'Type', 'Mode',
            'Result', 'Sent to', 'Reason', 'Call ID'));
        foreach ($rows as $row) {
            self::line($handle, array(
                $row['created'],
                $row['manager'],
                $row['caller'],
                $row['caller_id'],
                $row['caller_name'],
                isset($sources[$row['source']]) ? $sources[$row['source']] : $row['source'],
                isset($modes[$row['mode']]) ? $modes[$row['mode']] : $row['mode'],
                $row['action'] === ManagerScreenEngine::ALLOW ? 'Allowed' : 'Redirected',
                $row['destination'],
                ManagerScreenEngine::reasonText($row['reason']),
                $row['uniqueid'],
            ));
        }
        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);
        return $csv;
    }

    /**
     * Caller names and numbers come from outside. A spreadsheet would run a cell
     * starting with these characters as a formula, so show it as text instead.
     */
    public static function safeCell($value)
    {
        $value = (string) $value;
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }

    private static function line($handle, array $cells)
    {
        // An empty escape character gives standard CSV quoting.
        fputcsv($handle, array_map(array(__CLASS__, 'safeCell'), $cells), ',', '"', '');
    }
}
