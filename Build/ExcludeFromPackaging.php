<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

/*
 * Files and directories that "tailor ter:publish" leaves out of the TER zip.
 * The release workflow passes this file in TYPO3_EXCLUDE_FROM_PACKAGING.
 *
 * tailor packages the working directory and does not read .gitattributes. This
 * list replaces the list of tailor, so it starts with a copy of it.
 *
 * tailor matches without regard to case and does not quote the entries:
 *   directories  start of the path relative to the extension root
 *   files        end of the file name, in every directory
 */

$tailorDefaults = require __DIR__ . '/TailorDefaults-1.7.0.php';

return [
    'directories' => array_merge($tailorDefaults['directories'], [
        'Documentation-GENERATED-temp',
    ]),
    'files' => array_merge($tailorDefaults['files'], [
        'AGENTS.md',
        'sonarcloud.properties',
    ]),
];
