..  Copyright (c) 2026 Lufox Digital GmbH
..  SPDX-License-Identifier: GPL-2.0-or-later

..  include:: /Includes.rst.txt

..  _installation:

============
Installation
============

#.  Install the package with Composer:

    ..  code-block:: bash
        :caption: In the root directory of the project

        composer require netresearch/nr-be-email-confirm

#.  Set up the extension and flush the caches:

    ..  code-block:: bash
        :caption: In the root directory of the project

        vendor/bin/typo3 extension:setup --extension=nr_be_email_confirm
        vendor/bin/typo3 cache:flush

#.  Check that TYPO3 can send emails. The settings are in
    :php:`$GLOBALS['TYPO3_CONF_VARS']['MAIL']`. The Install Tool has a mail test
    under :guilabel:`Environment > Test Mail Setup`.

The extension adds no database tables or fields. The confirmation is active
after the installation, without further configuration.

..  note::

    The automated tests cover installations with Composer. An installation
    without Composer is not tested.

..  _uninstall:

Removing the extension
======================

After the package is removed and the caches are flushed, the module
:guilabel:`User Settings` stores a new address without codes. A change that waits
for its codes is lost, and the stored address stays as it is.
