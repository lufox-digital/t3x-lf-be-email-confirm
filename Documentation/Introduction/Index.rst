..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _introduction:

============
Introduction
============

..  _what-it-does:

What the extension does
=======================

TYPO3 itself asks for the password when a user changes the own email address in
the module :guilabel:`User Settings`, and then stores the new address. It does
not check that the address is correct or that the owner of the account agrees.
The address matters because TYPO3 sends the link for a password reset to it.

With this extension, the module does not store the new address at once. The
change needs three proofs first:

*   The user knows the **password** of the account. TYPO3 asks for it
    (:ref:`step-up authentication <t3coreapi:backend-module-sudo>`).
*   The user can read emails sent to the **current address**.
*   The user can read emails sent to the **new address**.

The check runs on the server. OWASP recommends the same three proofs for a
`change of the registered email address <https://cheatsheetseries.owasp.org/cheatsheets/Authentication_Cheat_Sheet.html#changing-a-users-registered-email-address>`__
of an account without multi-factor authentication. The extension asks for them
also when the account has it.

Administrators can also :ref:`forbid the change <configuration>`, for the whole
installation or for single users and groups.

..  _for-whom:

For whom it is
==============

The extension is for installations where backend users maintain their own profile
and the email address matters for the security of the account, for example
because the password reset for the backend is on.

..  _requirements:

Requirements
============

*   TYPO3 13.4 LTS from 13.4.13, or TYPO3 14.3 LTS
*   PHP 8.2 or later
*   A TYPO3 installation that can send emails

:ref:`Known limits <known-limits-version>` gives the reason for the version
13.4.13.
