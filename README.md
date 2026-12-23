# Backend email change confirmation for TYPO3

TYPO3 extension for TYPO3 13.4 LTS and 14.3 LTS. A backend user who changes the
own email address in the module "User Settings" must enter the password and
confirm the change with two codes: one sent to the current address and one sent
to the new address. Administrators can forbid users to change their own address.

| Key | Value |
|-----|-------|
| Extension key | `nr_be_email_confirm` |
| Composer package | `netresearch/nr-be-email-confirm` |
| TYPO3 | ^13.4.13 \|\| ^14.3 |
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
2. TYPO3 asks for the password (step-up authentication), unless the user
   entered it recently. One password dialog also covers a new password that is
   saved in the same form.
3. The extension keeps the stored address and sends one 6-digit code to the
   current address and another to the new address. A user without an address
   gets one code at the new address. This follows the OWASP process for a
   change of the registered email address.
4. The module header shows the button "Confirm new email address". It opens a
   confirmation page with the pending address, a field for each code,
   "Confirm" and "Cancel the change". "Go back" in the module header returns to
   "User Settings" and keeps the change pending.
5. TYPO3 asks for the password again if the earlier entry has expired. Correct
   codes then store the new address in the record of the logged-in user and
   return to "User Settings".

Limits:

- The codes expire after 15 minutes.
- Five wrong entries end the pending change. An entry with one code wrong counts
  as a wrong entry. An entry with one field empty does not count.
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
"User Settings". The extension then rejects every change and shows a message. A
change that waits for its codes ends when the user opens "User Settings" or the
confirmation page.

- Whole installation: extension configuration `disallowEmailChange`
  (TYPO3 14.3: System > Settings > Extension Configuration, TYPO3 13.4:
  Admin Tools > Settings > Extension Configuration, default off).
- Single users or groups: User TSconfig

  ```typoscript
  setup.fields.email.disabled = 1
  ```

Administrators still change the address of any user in the backend user record
(module "Records" on TYPO3 14.3, "List" on 13.4). The extension does not change that path. An
administrator who switched to another user changes the address in the user
settings directly, without codes.

## Development

Tests run in the TYPO3 core-testing container, once per TYPO3 version. See
`AGENTS.md` for the commands.
