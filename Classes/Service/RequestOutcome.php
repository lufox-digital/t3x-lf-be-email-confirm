<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Service;

enum RequestOutcome: string
{
    case Requested   = 'requested';
    case RateLimited = 'rateLimited';
    case MailFailed  = 'mailFailed';
}
