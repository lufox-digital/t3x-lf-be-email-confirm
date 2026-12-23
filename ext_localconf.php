<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

use Netresearch\NrBeEmailConfirm\Hook\SetupModuleEmailChangeHook;

defined('TYPO3') or exit;

$GLOBALS['TYPO3_CONF_VARS']['SC_OPTIONS']['ext/setup/mod/index.php']['modifyUserDataBeforeSave'][1797750000]
    = SetupModuleEmailChangeHook::class . '->modifyUserDataBeforeSave';

$GLOBALS['TYPO3_CONF_VARS']['MAIL']['templateRootPaths'][1797750000]
    = 'EXT:nr_be_email_confirm/Resources/Private/Templates/Email/';
