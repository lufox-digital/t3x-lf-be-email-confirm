..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _configuration:

=============
Configuration
=============

The confirmation itself has no settings. Two switches forbid users to change
their own email address in :guilabel:`User Settings`. One of them is enough.

When the change is forbidden, the extension rejects it on the server. A change
that already waits for its codes ends when the user opens
:guilabel:`User Settings` or the confirmation page, and the user sees a message.

..  _configuration-extension:

Whole installation: extension configuration
===========================================

Open the extension configuration of `lf_be_email_confirm`:

*   TYPO3 14.3: :guilabel:`System > Settings > Extension Configuration`
*   TYPO3 13.4: :guilabel:`Admin Tools > Settings > Extension Configuration`

..  confval:: disallowEmailChange
    :name: extconf-disallowemailchange
    :type: boolean
    :Default: false

    If set, no backend user can change the own email address in
    :guilabel:`User Settings`. The field stays visible. When a user saves
    another address, the extension keeps the stored one and shows the message
    "You cannot change your email address yourself. Ask an administrator to
    change it."

    The switch also applies to administrators in their own user settings. It
    does not apply in :ref:`switch-user mode <administration-switch-user>`.

..  _configuration-tsconfig:

Single users or groups: user TSconfig
=====================================

..  confval:: setup.fields.email.disabled
    :name: usertsconfig-setup-fields-email-disabled
    :type: boolean
    :Default: 0

    If set, the users this TSconfig applies to cannot change their own email
    address.

    ..  code-block:: typoscript
        :caption: TSconfig of a backend user or a backend user group

        setup.fields.email.disabled = 1

This is an option of TYPO3, see
:confval:`setup.fields.[fieldName].disabled <t3tsconfig:user-setup-fields-fieldname-disabled>`.
TYPO3 removes the field from the form. The extension also rejects a new address
in a request that was not sent with the form, and it ends a waiting change.
