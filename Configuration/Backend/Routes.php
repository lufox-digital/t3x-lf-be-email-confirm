<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

use Lufox\LfBeEmailConfirm\Controller\EmailChangeConfirmationController;

return [
    'lf_be_email_confirm' => [
        'path'   => '/user/email-change/confirm',
        'target' => EmailChangeConfirmationController::class . '::handleRequest',
    ],
];
