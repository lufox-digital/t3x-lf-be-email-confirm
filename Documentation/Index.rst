..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _start:

=================================
Backend email change confirmation
=================================

..  image:: /Images/lufox-underline.svg
    :alt:
    :width: 200px
    :class: no-border

:Extension key:
    nr_be_email_confirm

:Package name:
    netresearch/nr-be-email-confirm

:Version:
    |release|

:Language:
    en

:Author:
    Lufox Digital GmbH

:License:
    This document is published under the
    `GPL-2.0-or-later <https://www.gnu.org/licenses/gpl-2.0.html>`__
    license.

:Rendered:
    |today|

----

A backend user who changes the own email address in the module
:guilabel:`User Settings` must enter the password and two codes: one sent to
the current address and one sent to the new address. Administrators can forbid
users to change their own address.

----

..  card-grid::
    :columns: 1
    :columns-md: 2
    :gap: 4
    :class: pb-4
    :card-height: 100

    ..  card:: :ref:`Introduction <introduction>`

        What the extension does, for whom it is, and which versions of TYPO3
        and PHP it needs.

    ..  card:: :ref:`Installation <installation>`

        Install the extension with Composer and check that the backend can send
        emails.

    ..  card:: :ref:`Configuration <configuration>`

        Forbid the change of the own address for the whole installation or for
        single users and groups.

    ..  card:: :ref:`Changing the email address <usage>`

        What a backend user sees, step by step.

    ..  card:: :ref:`For administrators <administration>`

        Mail server, limits, accounts without an address, switch-user mode and
        log messages.

    ..  card:: :ref:`Known limits <known-limits>`

        What the extension does not cover, and why it needs TYPO3 13.4.13.

    ..  card:: A Lufox extension

        ..  image:: /Images/lufox-underline.svg
            :alt:
            :width: 120px
            :class: no-border

        Developed and maintained by Lufox Digital GmbH.

        ..  card-footer:: `lufox.de <https://www.lufox.de/>`__
            :button-style: btn btn-secondary stretched-link

..  toctree::
    :maxdepth: 2
    :titlesonly:
    :hidden:

    Introduction/Index
    Installation/Index
    Configuration/Index
    Usage/Index
    Administration/Index
    KnownLimits/Index
    Sitemap
