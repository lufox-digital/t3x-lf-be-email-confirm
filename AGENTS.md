<!-- Copyright (c) 2026 Lufox Digital GmbH -->
<!-- SPDX-License-Identifier: GPL-2.0-or-later -->

# AGENTS.md

## Project overview

**lf_be_email_confirm** -- TYPO3 extension: a backend user confirms a change of the own
email address in "User Settings" with two codes, one mailed to the current address and one
to the new address (one code at the new address when there is no address), after the
TYPO3 password check (step-up). Administrators can forbid the change (extension configuration
`disallowEmailChange`, User TSconfig `setup.fields.email.disabled = 1`).

| Key | Value |
|-----|-------|
| Vendor | Lufox Digital GmbH |
| Composer | `lufox/lf-be-email-confirm` |
| Extension key | `lf_be_email_confirm` |
| Namespace | `Lufox\LfBeEmailConfirm` |
| TYPO3 | ^13.4.13 \|\| ^14.3 |
| PHP | ^8.2 |

A rename of the extension key touches every hit of
`grep -rn lf_be_email_confirm --exclude-dir=.Build .`, the backend route name and the tests
included.

## Global rules

- Call reusable workflows of the lufox-digital and netresearch organisations (here
  `lufox-digital/typo3-ci-workflows`) at `@main`, never pinned.
- Conventional Commits; commit with `git commit -S --signoff`.
- `declare(strict_types=1)` in all PHP files except `ext_emconf.php`.
- PHPStan level 10, php-cs-fixer with the shared config of `netresearch/typo3-ci-workflows`.
- Every label of the extension and every text in its email templates stands in
  `Resources/Private/Language/locallang.xlf` and, translated with "Sie", in
  `Resources/Private/Language/de.locallang.xlf`. Exceptions: `ext_conf_template.txt`, labels of
  TYPO3 itself and the email footer of TYPO3. Change both files together: the same keys in the
  same order, the English `<source>` repeated in the German file, the same placeholders.
  `Tests/Functional/GermanTranslationTest.php` checks this, but not the wording. A change of
  `button.confirm` also changes its name inside `change.requested` and
  `change.requested.firstAddress`.
- Do not commit `composer.lock`.
- Never store a new email address from the user settings without a confirmed code. One
  exception is intended: an administrator in switch-user mode stores the address directly,
  because an administrator can change it in the backend user record anyway.
- Never touch DataHandler writes outside the user settings module.

## Code map

```
Classes/Hook/SetupModuleEmailChangeHook.php     -> hook modifyUserDataBeforeSave of the setup module
Classes/Service/EmailChangeConfirmation.php     -> pending change, codes, mails, rate limits, storing
Classes/Service/StepUpAuthentication.php        -> password check (TYPO3 sudo mode, internal API)
Classes/Controller/EmailChangeConfirmationController.php -> backend route lf_be_email_confirm
Classes/EventListener/AddConfirmationButtonToSetupModule.php -> docheader button while pending, ends a disallowed change
Classes/Utility/HeaderLinkFactory.php           -> links in the module header (14.3 and 13.4 API)
Resources/Public/JavaScript/focus-code-field.js -> focus on the first code field
Configuration/Services.yaml                     -> DI, rate limiter factories (3 requests/h, 5 codes/h)
Tests/Functional/                               -> functional suite (sqlite locally)
Documentation/                                  -> manual for docs.typo3.org (reStructuredText)
```

## Commands

Install one TYPO3 line in the repository, run the commands of the table, then restore
`composer.json`, because the install rewrites its tracked constraints:

```bash
composer require --no-update typo3/cms-core:^14.3 typo3/cms-backend:^14.3 typo3/cms-fluid:^14.3 typo3/cms-setup:^14.3
composer update -W
# run the commands of the table
git restore composer.json
```

For TYPO3 13.4 write `^13.4` instead of `^14.3`. To switch an existing install to the other
line, first delete it with `rm -rf .Build composer.lock`: an update across the two lines fails
in the class-alias-loader plugin. Never commit the changed constraints.

| Task | Command |
|------|---------|
| CGL check / fix | `composer ci:test:php:cgl` / `composer ci:cgl` |
| Static analysis | `composer ci:test:php:phpstan` |
| Functional tests | `typo3DatabaseDriver=pdo_sqlite composer ci:test:php:functional` |

Render the manual, which must log no warning, and open `Documentation-GENERATED-temp/Index.html`:

```bash
docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:/project" \
  ghcr.io/typo3-documentation/render-guides:latest --config=Documentation --no-progress --fail-on-log
```

A change of the behaviour, the limits or the labels also changes the manual. The screenshots in
`Documentation/Images/Usage/` show TYPO3 14.3.

The functional tests check that the first code field is marked for the focus and that the
JavaScript module is loaded, not the focus itself. After a change of the template or of
`focus-code-field.js`, open the confirmation page in the backend on 13.4 and 14.3 and check that
the first code field has the focus, also after a wrong code.

Container example: `docker run --rm -u "$(id -u):$(id -g)" -v "$PWD:$PWD" -w "$PWD"
-e typo3DatabaseDriver=pdo_sqlite ghcr.io/typo3/core-testing-php84:latest
.Build/bin/phpunit -c Build/phpunit.functional.xml`.

## Version differences

- Setup module controller: `TYPO3\CMS\Setup\Controller\SetupModuleController` (13.4),
  `TYPO3\CMS\Backend\Controller\SetupModuleController` (14.3); POST shape differs, see the test.
- `TemplatedEmailFactory` and `ComponentFactory` exist on 14.3 only; the code falls back on 13.4.
- `typo3/cms-setup` is replaced by `typo3/cms-backend` on 14.3.
