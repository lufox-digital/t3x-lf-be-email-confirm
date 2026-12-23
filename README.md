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

The manual describes every step, the limits and what administrators should know:
[docs.typo3.org](https://docs.typo3.org/p/netresearch/nr-be-email-confirm/main/en-us/)
(source in [`Documentation/`](Documentation/Index.rst)).

## Installation

```bash
composer require netresearch/nr-be-email-confirm
```

The backend must be able to send emails (`$GLOBALS['TYPO3_CONF_VARS']['MAIL']`).

## How a change works

1. The user saves a new email address in "User Settings". TYPO3 asks for the
   password, unless the user entered it recently.
2. The extension keeps the stored address and sends one 6-digit code to the
   current address and another to the new address. A user without an address gets
   one code at the new address.
3. The button "Confirm new email address" in the module header opens the
   confirmation page. Correct codes store the new address.

The codes expire after 15 minutes. Five wrong entries end the change, and the
requests and code entries of a user are limited per hour.

## Forbid the change of the own address

- Whole installation: extension configuration `disallowEmailChange`.
- Single users or groups: User TSconfig `setup.fields.email.disabled = 1`.

Administrators change the address of any user in the backend user record. The
extension does not take part there. An administrator who switched to another user
changes the address in the user settings directly, without codes.

## Development

Tests run in the TYPO3 core-testing container, once per TYPO3 version. See
`AGENTS.md` for the commands.
