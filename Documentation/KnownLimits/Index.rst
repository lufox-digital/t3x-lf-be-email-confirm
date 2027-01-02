..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _known-limits:

============
Known limits
============

..  _known-limits-scope:

Only the user settings are covered
==================================

The extension covers the module :guilabel:`User Settings`. Other ways to write
the address, such as the backend user record, an import or a script, work as
they do without the extension.

..  _known-limits-internal-api:

Internal TYPO3 API
==================

TYPO3 offers no public API that starts the password dialog for a single field of
the user settings. The extension therefore uses classes of the step-up
authentication that TYPO3 marks as internal, in the namespace
:php:`TYPO3\CMS\Backend\Security\SudoMode`, and the property
:php:`currentRequest` of
:php:`TYPO3\CMS\Backend\Middleware\SudoModeInterceptor`.

TYPO3 can change internal classes in any release. Test the change of an email
address after an update of TYPO3 before you use the new version in production.

..  _known-limits-version:

Why TYPO3 13.4.13 is the lowest version
=======================================

The extension uses the PSR-14 event
:php:`TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeRequiredEvent`. In the
13.4 series, TYPO3 13.4.13 is the first version that contains it.

..  _known-limits-language:

English and German
==================

The labels, messages and emails of the extension are in English and German.
Backend languages for which TYPO3 falls back to German, such as Luxembourgish,
show the German text, and all others show the English text. The emails use the
backend language of the user who changes the address, also the email to the new
address.

These texts do not come from the language files of the extension:

*   The footer of the emails is part of the layout :file:`SystemEmail` of TYPO3
    and is in English. On TYPO3 14.3, a language pack can translate its last line.
*   Labels of TYPO3 itself, such as :guilabel:`Go back`, need the language pack
    of TYPO3.
*   TYPO3 shows the extension configuration in English only.
