..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _usage:

==========================
Changing the email address
==========================

This page describes what a backend user sees. The screenshots show TYPO3 14.3.

#.  **Enter the new address.** Open :guilabel:`User Settings`, enter the new
    address in the field :guilabel:`Email` and save.

#.  **Enter the password.** TYPO3 asks for the password of the account, unless
    it was entered shortly before. If the form also contains a new password, one
    dialog covers both changes.

#.  **Read both emails.** The extension sends a code of six digits to the current
    address and another code to the new address. The current address stays in
    use. Other changes in the form are saved.

    ..  figure:: /Images/Usage/CodesSent.png
        :alt: User Settings with the button "Confirm new email address" in the module header and a message that codes were sent to both addresses
        :class: with-border with-shadow
        :zoom: lightbox

        The button :guilabel:`Confirm new email address` stays in the module
        header while the change waits for its codes.

#.  **Enter both codes.** Click :guilabel:`Confirm new email address`, enter the
    codes and click :guilabel:`Confirm`. TYPO3 asks for the password again if the
    earlier entry has expired.

    ..  figure:: /Images/Usage/ConfirmationPage.png
        :alt: Confirmation page with the new address, one field for each code and the buttons "Confirm" and "Cancel the change"
        :class: with-border with-shadow
        :zoom: lightbox

        The confirmation page names the new address.

#.  **Done.** The new address is stored, and :guilabel:`User Settings` shows the
    message "Your email address was changed."

The codes are valid for 15 minutes. Enter them in the same backend session in
which the change was started: the change ends with the session.

..  _usage-no-address:

Accounts without an email address
=================================

A user whose account has no email address gets one code, at the new address. The
confirmation page then has one field.

..  _usage-wrong-code:

Wrong or missing codes
======================

If a code is wrong, the page says so and does not tell which of the two it was.
Enter both codes again.

..  figure:: /Images/Usage/WrongCode.png
    :alt: Confirmation page with the message that at least one confirmation code is wrong and both code fields marked
    :class: with-border with-shadow
    :zoom: lightbox

    A wrong code does not change the address.

The change ends after five wrong entries. If a field is empty, the page asks for
the code from each email, and the entry does not count.

..  _usage-cancel:

Going back or cancelling
========================

*   :guilabel:`Go back` returns to :guilabel:`User Settings`. The change keeps
    waiting for its codes.
*   :guilabel:`Cancel the change` ends the change. The codes are no longer valid.
*   Saving a different address in :guilabel:`User Settings` starts a new change.
    Only the codes of the last change are valid. If the
    :ref:`limit for requests <administration-limits>` is reached, no new change
    starts, and the earlier change and its codes stay valid.

A user cannot remove the own address. An administrator can do that in the
backend user record.
