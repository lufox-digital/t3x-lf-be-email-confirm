<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Tests\Functional\Fixtures;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Mail transport that accepts the first message and fails for every further one.
 */
final class SecondMailFailsTransport implements TransportInterface
{
    /** @var list<string> */
    public static array $messages = [];

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        self::$messages[] = $message->toString();

        if (count(self::$messages) > 1) {
            throw new TransportException('The second mail fails', 1797990001);
        }

        return null;
    }

    public function __toString(): string
    {
        return 'second-mail-fails://';
    }
}
