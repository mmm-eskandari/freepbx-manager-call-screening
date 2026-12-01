# Manager Call Screening (FreePBX 16 module)

Screens calls to managers. Allowed callers are put through; everyone else goes to the assistant.

**Status:** version 16.0.3.0. Tested locally with stand-ins for FreePBX and Asterisk.
**Not yet tested with real calls.** Version 16.0.1.0 installed successfully on FreePBX 16.0.50 with PHP 7.4.16.

## Features

- Protected managers, each with an assistant
- Allowed extensions and reusable allowed groups
- Separate internal and external screening
- Quick modes: Normal, Block all (assistant only), Open (everyone)
- Copy rules between managers (add or replace, with preview) and duplicate a manager
- Download a backup of all settings, and restore it with a preview
- Automatic restore points before a restore, delete, copy or import
- Labels for managers that are waiting for Apply Config
- Call log export to CSV
- Built-in Help tab
- Rule tester and call log (entries are kept for 180 days)
- Import from `extensions_custom.conf`

## Install

Back up first (**Admin > Backup & Restore**), then keep a copy of your rules:

```bash
cp /etc/asterisk/extensions_custom.conf /root/extensions_custom.conf.before-managerscreen
```

Copy `managerscreen.tar.gz` to `/tmp` on the PBX, then run as root:

```bash
tar -xzf /tmp/managerscreen.tar.gz -C /var/www/html/admin/modules/
fwconsole chown
fwconsole ma install managerscreen
fwconsole reload
```

Open **Applications > Manager Call Screening**.
FreePBX may warn that the module is unsigned. This is expected for a custom module.
Installing it changes no call routing until you add a manager and click **Apply Config**.

## Upgrade

Copy the new `managerscreen.tar.gz` to `/tmp` on the PBX, then run as root:

```bash
tar -xzf /tmp/managerscreen.tar.gz -C /var/www/html/admin/modules/
fwconsole chown
fwconsole ma install managerscreen
fwconsole reload
fwconsole ma list | grep managerscreen   # shows the new version
```

Settings and the call log are kept.

## Backup and restore

On the **Backup & Import** tab, **Download backup** saves managers and groups as a JSON file. Restore replaces all of them,
after a preview. Download a backup before upgrading or uninstalling, and keep the file private.

The module also saves a restore point before a restore, delete, copy or import, and keeps the newest 10.
They are stored in the database and deleted on uninstall.

## Build the package

```bash
tar --mode='u=rwX,go=rX' -czf managerscreen.tar.gz managerscreen
```

## Step 1: test with unused extensions

1. Add a manager using a spare extension, with another spare extension as assistant.
2. Click **Apply Config**.
3. Check that the call check is in place (replace `301` with your test manager):

   ```bash
   asterisk -rx "dialplan show 301@ext-local"        # first step: Gosub(sub-managerscreen,...)
   ls -l /var/lib/asterisk/agi-bin/managerscreen.php # must exist and be executable
   ```

4. Run these calls and compare each one with the **Call Log** tab:

| # | Test | Expected |
|---|------|----------|
| 1 | Unlisted extension calls the manager | Assistant rings |
| 2 | Allowed extension calls the manager | Manager rings |
| 3 | Assistant calls the manager | Manager rings |
| 4 | Outside call, manager chosen in an IVR | Assistant rings |
| 5 | Assistant answers an outside call, **blind** transfers it to the manager | Manager rings |
| 6 | Same with an **attended** transfer | Manager rings |
| 7 | Unlisted extension blind transfers a call to the manager | Assistant rings |
| 8 | Turn on Follow Me for the manager and repeat tests 1 and 2 | Same results, one log entry per call |
| 9 | Switch to Block all, then Open | Applies to the next call without Apply Config |
| 10 | Assistant does not answer | The assistant's voicemail/no-answer settings apply |

If a call is not screened or not logged, watch it live with `asterisk -rvvv` and look for
`sub-managerscreen` and `managerscreen:` messages.

## Step 2: switch over your real rules

Do this outside busy hours.

1. On the **Backup & Import** tab, open **Import old rules**, paste your current rules, click **Preview**, check the table, then click **Import**.
2. Remove your test manager.
3. In `extensions_custom.conf`, comment out (start each line with `;`) the old screening rules for each imported manager,
   in `[from-internal-custom]` and any `[ivr-N-custom]` contexts. Keep any unrelated rules.
4. Click **Apply Config** once. This removes the old rules and starts the module together.
   If no Apply Config button appears, run `fwconsole reload`.
5. Repeat the tests above for your real managers. A red warning on the module page means old rules are still present.

## Roll back

```bash
cp /root/extensions_custom.conf.before-managerscreen /etc/asterisk/extensions_custom.conf
fwconsole ma disable managerscreen
fwconsole reload
```

If you edited `extensions_custom.conf` for other reasons after installing, restore only the screening rules by hand.
`fwconsole ma uninstall managerscreen` also deletes the module's settings and call log.

## When changes take effect

| Change | Takes effect |
|--------|--------------|
| Mode, allowed callers, groups, internal/external setting, enable/disable | Immediately |
| New manager, or a different manager extension | After Apply Config |
| Different assistant | Immediately for normal calls; Apply Config updates the fail-safe rule |
| Deleting a manager | Screening stops immediately; Apply Config cleans up |

## How routing works

The module adds one check at the start of each protected extension in `ext-local`
(and `ext-findmefollow` if Follow Me exists). A script, `agi-bin/managerscreen.php`, reads the rules
from the database. The rule tester uses the same decision code.

- A call counts as **external** if it entered through an inbound route. External caller ID is never trusted.
- On a **blind transfer**, the rules apply to the extension doing the transfer.
- If the script or database fails, calls go to the assistant. Calls from the assistant still get through.
  This uses the assistant saved at the last Apply Config, and applies even to disabled or Open managers.

## Differences from the old hand-written rules

- External screening covers **all** IVRs and direct inbound routes to the manager, not only the IVRs named in the old rules.
- A manager can call their own extension.
- An assistant can blind transfer a call to the manager.
- A protected manager cannot also be someone's assistant, which prevents routing loops.

## Not screened

- Ring groups and queues that include the manager
- Call pickup, intercom and paging
- Direct-to-voicemail destinations and the "Force Follow Me" destination
- Calls that ring the manager's devices without passing through the manager's extension

Check these on your PBX, along with the company directory, before relying on screening.

## Limits of this version

- Only FreePBX administrators can use the page.
- The module's settings are not included in FreePBX Backup & Restore. Use the **Backup & Import** tab to download them.
  The file does not include the call log. To back up the database tables, including the log:

  ```bash
  mysqldump asterisk managerscreen_managers managerscreen_allowed managerscreen_groups \
    managerscreen_group_members managerscreen_log > /root/managerscreen.sql
  ```

- The call log shows where each call was sent, not whether it was answered.

## License

GPLv3 or later. See [LICENSE](LICENSE).

## Author

Mohammad Eskandari ([GitHub](https://github.com/mmm-eskandari))

## Development

Code must stay compatible with PHP 7.4. Run the local tests with:

```bash
php -d extension=pdo_sqlite tests/run.php
```
