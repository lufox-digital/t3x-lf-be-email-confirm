# Backend email change confirmation (nr_be_email_confirm)

TYPO3 extension for TYPO3 13.4 LTS and 14.3 LTS. A backend user who changes the
own email address in the module "User Settings" must confirm the change with a
code. Administrators can forbid users to change their own address.

| Key | Value |
|-----|-------|
| Extension key | `nr_be_email_confirm` |
| Composer package | `netresearch/nr-be-email-confirm` |
| TYPO3 | ^13.4 \|\| ^14.3 |
| PHP | ^8.2 |
| License | GPL-2.0-or-later |

## Installation

```bash
composer require netresearch/nr-be-email-confirm
```

The backend must be able to send emails (`$GLOBALS['TYPO3_CONF_VARS']['MAIL']`).

## What the extension does

### Confirmation of a new address

1. The user enters a new email address in "User Settings" and saves.
2. The extension keeps the stored address and sends a 6-digit code by email:
   - to the current address of the user,
   - or to the new address, if the user has no address yet.
   The extension sends nothing to the new address while a current address exists.
3. The module header shows the button "Confirm new email address". It opens a
   confirmation page with the pending address, a code field, "Confirm" and
   "Cancel".
4. A correct code stores the new address in the record of the logged-in user
   and returns to "User Settings".

Limits:

- A code expires after 15 minutes.
- Five wrong codes end the pending change.
- Per backend user and independent of the session: about 3 code requests per
  hour and about 5 code entries per hour. The limits use a sliding window, so
  a few more requests can pass at the boundary of two windows. When the request limit is reached,
  no mail goes out, an earlier pending change stays valid and the user is asked
  to try again in one hour. When the entry limit is reached, the pending change
  ends.

The extension rejects the change on the server: the user settings module never
stores the posted address.

### Forbid the change of the own address

Two switches stop backend users from changing their own email address in
"User Settings". The extension then rejects every change and shows a message.

- Whole installation: extension configuration `disallowEmailChange`
  (Admin Tools > Settings > Extension Configuration, default off).
- Single users or groups: User TSconfig

  ```typoscript
  setup.fields.email.disabled = 1
  ```

Administrators still change the address of any user in the backend user record
(List module, record editing). The extension does not change that path. An
administrator who switched to another user changes the address in the user
settings directly, without a code.

## Development

Tests run in the TYPO3 core-testing container, once per TYPO3 version. See
`AGENTS.md` for the commands.
