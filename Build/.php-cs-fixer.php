<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

$createConfig = require __DIR__ . '/../.Build/vendor/netresearch/typo3-ci-workflows/config/php-cs-fixer/config.php';

$config = $createConfig(
    "Copyright (c) 2026 Lufox Digital GmbH\nSPDX-License-Identifier: GPL-2.0-or-later",
    __DIR__ . '/..',
);

$config
    ->getFinder()
    ->append([__FILE__]);

return $config;
