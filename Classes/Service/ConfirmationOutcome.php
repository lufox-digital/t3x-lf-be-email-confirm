<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Service;

enum ConfirmationOutcome: string
{
    case Confirmed   = 'confirmed';
    case WrongCode   = 'wrongCode';
    case Ended       = 'ended';
    case RateLimited = 'rateLimited';
}
