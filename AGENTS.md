<!-- Copyright (c) 2026 Lufox Digital GmbH -->
<!-- SPDX-License-Identifier: GPL-2.0-or-later -->

# AGENTS.md

## Project overview

**nr_be_email_confirm** -- TYPO3 extension: a backend user confirms a change of the own
email address in "User Settings" with a code mailed to the current address (or to the new
address when there is none). Administrators can forbid the change (extension configuration
`disallowEmailChange`, User TSconfig `setup.fields.email.disabled = 1`).

| Key | Value |
|-----|-------|
| Vendor | Lufox Digital GmbH |
| Composer | `netresearch/nr-be-email-confirm` |
| Extension key | `nr_be_email_confirm` |
| Namespace | `Netresearch\NrBeEmailConfirm` |
| TYPO3 | ^13.4 \|\| ^14.3 |
| PHP | ^8.2 |

The extension key appears in `EmailChangeConfirmation::EXTENSION_KEY`, `composer.json`,
the `LLL:EXT:` paths and `ext_localconf.php`. A rename touches all of them.

## Global rules

- Call reusable workflows of lufox-digital/netresearch at `@main`, never pinned.
- Conventional Commits; commit with `git commit -S --signoff`.
- `declare(strict_types=1)` in all PHP files except `ext_emconf.php`.
- PHPStan level 10, php-cs-fixer with the shared config of `netresearch/typo3-ci-workflows`.
- Do not commit `composer.lock`.
- Never store a new email address from the user settings without a confirmed code.
- Never touch DataHandler writes outside the user settings module.

## Code map

```
Classes/Hook/SetupModuleEmailChangeHook.php     -> hook modifyUserDataBeforeSave of the setup module
Classes/Service/EmailChangeConfirmation.php     -> pending change, code, mail, rate limits, storing
Classes/Controller/EmailChangeConfirmationController.php -> backend route nr_be_email_confirm
Classes/EventListener/AddConfirmationButtonToSetupModule.php -> docheader button while pending
Configuration/Services.yaml                     -> DI, rate limiter factories (3 requests/h, 5 codes/h)
Tests/Functional/                               -> functional suite (sqlite locally)
```

## Commands

Run each in a TYPO3 version specific install (`composer require typo3/cms-core:^13.4
typo3/cms-backend:^13.4 typo3/cms-fluid:^13.4 typo3/cms-setup:^13.4`, same with `^14.3`):

| Task | Command |
|------|---------|
| CGL check / fix | `composer ci:test:php:cgl` / `composer ci:cgl` |
| Static analysis | `composer ci:test:php:phpstan` |
| Functional tests | `typo3DatabaseDriver=pdo_sqlite composer ci:test:php:functional` |

Container example: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD"
-e typo3DatabaseDriver=pdo_sqlite ghcr.io/typo3/core-testing-php84:latest
.Build/bin/phpunit -c Build/phpunit.functional.xml`.

## Version differences

- Setup module controller: `TYPO3\CMS\Setup\Controller\SetupModuleController` (13.4),
  `TYPO3\CMS\Backend\Controller\SetupModuleController` (14.3); POST shape differs, see the test.
- `TemplatedEmailFactory` and `ComponentFactory` exist on 14.3 only; the code falls back on 13.4.
- `typo3/cms-setup` is replaced by `typo3/cms-backend` on 14.3.
