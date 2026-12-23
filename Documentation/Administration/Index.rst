..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _administration:

==================
For administrators
==================

..  _administration-mail:

A working mail server is required
=================================

Without working mail delivery, users cannot change their own address. If TYPO3
cannot hand over one of the emails, the change ends, the stored address stays,
and the user is told to ask an administrator. The extension cannot detect an
email that is lost after the mail server accepted it.

A user who no longer has access to the current address cannot finish the change.
An administrator changes the address in the backend user record instead.

..  _administration-record:

Changing the address of a user
==============================

Administrators change the address of any user in the backend user record, in the
module :guilabel:`Records` (TYPO3 14.3) or :guilabel:`List` (TYPO3 13.4). The
extension does not take part there: it sends no codes, and the switches of the
:ref:`configuration` do not apply.

If the address in the record changes while a change of the user waits for its
codes, the waiting change ends and its codes are no longer valid.

..  _administration-switch-user:

Switch-user mode
================

An administrator who switched to another user can change the address in
:guilabel:`User Settings` directly, without codes. This is intended, because the
administrator can change the address in the backend user record as well.

:confval:`disallowEmailChange <extconf-disallowemailchange>` does not apply in
this mode. With
:confval:`setup.fields.email.disabled <usertsconfig-setup-fields-email-disabled>`,
TYPO3 does not show the field in this mode either.

..  _administration-limits:

Limits
======

..  list-table::
    :header-rows: 1

    *   -   Limit
        -   Value
        -   When it is reached
    *   -   Validity of the codes
        -   15 minutes
        -   The change ends.
    *   -   Wrong entries per change
        -   5
        -   The change ends.
    *   -   Requests for codes per user
        -   about 3 per hour
        -   No email is sent. A change that already waits stays valid.
    *   -   Code entries per user, correct ones included
        -   about 5 per hour
        -   The change ends, unless the last entry was correct. The user cannot
            request new codes until the limit allows it again.

The values are fixed. The two limits per hour belong to the backend user, not to
the session, so a new login does not reset them. They use a sliding window: a few
more requests can pass where two windows meet. A request also counts if its
emails cannot be sent.

The counters are in the TYPO3 cache `ratelimiter`, which belongs to the cache
group `system`. Flushing the system caches resets them.

..  _administration-password:

Password check
==============

The extension asks for the password with the step-up authentication of TYPO3, by
the rules that TYPO3 applies to the field `email` of the backend user record. By
default, one entry is valid for five minutes. TYPO3 checks the password with the
authentication services of the backend. A user who logs in without a password
that one of these services accepts, for example only through single sign-on,
cannot pass the dialog.

A listener for the PSR-14 event
:php:`TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeRequiredEvent` can switch
off the dialog. The codes are still required.

..  _administration-log:

Log messages
============

The extension writes to the :ref:`TYPO3 logging framework <t3coreapi:logging>`
and names the username, never a code:

..  list-table::
    :header-rows: 1

    *   -   Level
        -   Event
    *   -   `error`
        -   An email with a code could not be sent.
    *   -   `warning`
        -   A wrong entry reached a limit and ended the change.
    *   -   `info`
        -   A user confirmed a new address.
