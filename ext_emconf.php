<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

// Do NOT add declare(strict_types=1) — TER cannot parse ext_emconf.php with it.

$EM_CONF[$_EXTKEY] = [
    'title' => 'Backend email change confirmation',
    'description' => 'Backend users confirm a change of their own email address with the password and two codes, one sent to the current and one to the new address. Administrators can forbid users to change their own address.',
    'category' => 'be',
    'author' => 'Lufox Digital GmbH',
    'author_email' => '',
    'author_company' => 'Lufox Digital GmbH',
    'state' => 'beta',
    'version' => '0.1.0',
    'constraints' => [
        'depends' => [
            'typo3' => '13.4.13-14.3.99',
            'php' => '8.2.0-8.99.99',
            'backend' => '13.4.13-14.3.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];
