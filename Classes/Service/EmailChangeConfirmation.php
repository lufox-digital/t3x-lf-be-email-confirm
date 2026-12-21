<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Service;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Throwable;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Crypto\HashService;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Locking\LockFactory;
use TYPO3\CMS\Core\Mail\FluidEmail;
use TYPO3\CMS\Core\Mail\MailerInterface;
use TYPO3\CMS\Core\Mail\TemplatedEmailFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Keeps a requested change of the own email address in the backend user session
 * until the user enters the code that was sent by mail.
 *
 * The code goes to the current address. A user without a current address gets
 * it at the new address. Two limits per user, kept outside the session, stop
 * guessing: code requests per hour and wrong codes per hour.
 */
final readonly class EmailChangeConfirmation
{
    public const EXTENSION_KEY = 'nr_be_email_confirm';

    private const SESSION_KEY = 'tx_nrbeemailconfirm.pending';

    private const LIFETIME = 900;

    private const MAXIMUM_ATTEMPTS = 5;

    public function __construct(
        private MailerInterface $mailer,
        private HashService $hashService,
        private ExtensionConfiguration $extensionConfiguration,
        private ConnectionPool $connectionPool,
        private RateLimiterFactory $requestRateLimiterFactory,
        private RateLimiterFactory $failureRateLimiterFactory,
        private LoggerInterface $logger,
        private LockFactory $lockFactory,
    ) {}

    /**
     * True when the installation or the User TSconfig "setup.fields.email.disabled" forbids the change.
     */
    public function isChangeDisallowed(BackendUserAuthentication $backendUser): bool
    {
        try {
            $disallowed = $this->extensionConfiguration->get(self::EXTENSION_KEY, 'disallowEmailChange');
        } catch (Throwable) {
            $disallowed = false;
        }

        if ((bool) $disallowed) {
            return true;
        }

        $setup  = $backendUser->getTSConfig()['setup.'] ?? null;
        $fields = is_array($setup) ? ($setup['fields.'] ?? null) : null;
        $email  = is_array($fields) ? ($fields['email.'] ?? null) : null;

        return is_array($email) && (bool) ($email['disabled'] ?? false);
    }

    public function isValidEmailAddress(string $emailAddress): bool
    {
        return $emailAddress !== '' && strlen($emailAddress) <= 255 && GeneralUtility::validEmail($emailAddress);
    }

    /**
     * Stores the requested address in the session and mails the code.
     * The caller must not store the new address.
     */
    public function request(ServerRequestInterface $request, BackendUserAuthentication $backendUser, string $newEmailAddress): RequestOutcome
    {
        $userKey = $this->getUserKey($backendUser);

        if ($this->isLockedByFailures($userKey)
            || !$this->consume($this->requestRateLimiterFactory, $userKey)
        ) {
            return RequestOutcome::RateLimited;
        }

        $currentEmailAddress = $this->getCurrentEmailAddress($backendUser);
        $recipient           = trim($currentEmailAddress) !== '' ? $currentEmailAddress : $newEmailAddress;
        $code                = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        try {
            $email = $this->createEmail($request)
                ->to(new Address($recipient, $recipient === $newEmailAddress ? '' : $this->getUserField($backendUser, 'realName')))
                ->assign('code', $code)
                ->assign('newEmailAddress', $newEmailAddress)
                ->assign('firstAddress', $recipient === $newEmailAddress)
                ->assign('username', $this->getUserField($backendUser, 'username'))
                ->assign('validMinutes', intdiv(self::LIFETIME, 60))
                ->setTemplate('NrBeEmailConfirm/ConfirmationCode');
            $backendUser->setAndSaveSessionData(self::SESSION_KEY, [
                'email'    => $newEmailAddress,
                'current'  => $currentEmailAddress,
                'hmac'     => $this->createHmac($backendUser, $newEmailAddress, $code),
                'expires'  => time() + self::LIFETIME,
                'attempts' => 0,
            ]);
            $this->mailer->send($email);
        } catch (Throwable $exception) {
            $this->cancel($backendUser);
            $this->logger->error('Could not send the email change confirmation code of user {username}: {message}', [
                'username' => $this->getUserField($backendUser, 'username'),
                'message'  => $exception->getMessage(),
            ]);

            return RequestOutcome::MailFailed;
        }

        return RequestOutcome::Requested;
    }

    public function getPendingEmailAddress(BackendUserAuthentication $backendUser): ?string
    {
        return $this->getPending($backendUser)['email'] ?? null;
    }

    /**
     * Checks the code against the pending change. A correct code stores the new
     * address in be_users.email of the given user.
     */
    public function confirm(BackendUserAuthentication $backendUser, string $code): ConfirmationOutcome
    {
        $pending = $this->getPending($backendUser);

        if ($pending === null) {
            return ConfirmationOutcome::Ended;
        }

        if (!$this->consume($this->failureRateLimiterFactory, $this->getUserKey($backendUser))) {
            $this->cancel($backendUser);

            return ConfirmationOutcome::RateLimited;
        }

        if (hash_equals($pending['hmac'], $this->createHmac($backendUser, $pending['email'], trim($code)))) {
            $this->cancel($backendUser);
            $this->storeEmailAddress($backendUser, $pending['email']);

            return ConfirmationOutcome::Confirmed;
        }

        ++$pending['attempts'];

        if ($pending['attempts'] >= self::MAXIMUM_ATTEMPTS) {
            $this->cancel($backendUser);
            $this->logger->warning('Email change confirmation of user {username} ended after too many wrong codes', [
                'username' => $this->getUserField($backendUser, 'username'),
            ]);

            return ConfirmationOutcome::Ended;
        }

        if ($this->isLockedByFailures($this->getUserKey($backendUser))) {
            $this->cancel($backendUser);

            return ConfirmationOutcome::RateLimited;
        }

        $backendUser->setAndSaveSessionData(self::SESSION_KEY, $pending);

        return ConfirmationOutcome::WrongCode;
    }

    public function cancel(BackendUserAuthentication $backendUser): void
    {
        $backendUser->setAndSaveSessionData(self::SESSION_KEY, null);
    }

    public function getCurrentEmailAddress(BackendUserAuthentication $backendUser): string
    {
        return $this->getUserField($backendUser, 'email');
    }

    private function storeEmailAddress(BackendUserAuthentication $backendUser, string $emailAddress): void
    {
        $uid = $this->getUserId($backendUser);

        if ($uid <= 0) {
            return;
        }

        $this->connectionPool
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => $emailAddress], ['uid' => $uid]);

        if (is_array($backendUser->user)) {
            $backendUser->user['email'] = $emailAddress;
        }

        $this->logger->info('Backend user {username} confirmed a new email address', [
            'username' => $this->getUserField($backendUser, 'username'),
        ]);
    }

    /**
     * @return array{email: string, current: string, hmac: string, expires: int, attempts: int}|null
     */
    private function getPending(BackendUserAuthentication $backendUser): ?array
    {
        $pending = $backendUser->getSessionData(self::SESSION_KEY);

        if (!is_array($pending)) {
            return null;
        }

        $email    = $pending['email'] ?? null;
        $current  = $pending['current'] ?? null;
        $hmac     = $pending['hmac'] ?? null;
        $expires  = $pending['expires'] ?? null;
        $attempts = $pending['attempts'] ?? null;

        if (!is_string($email) || !is_string($current) || !is_string($hmac) || !is_int($expires) || !is_int($attempts)) {
            return null;
        }

        if ($expires < time() || $current !== $this->getCurrentEmailAddress($backendUser)) {
            $this->cancel($backendUser);

            return null;
        }

        return ['email' => $email, 'current' => $current, 'hmac' => $hmac, 'expires' => $expires, 'attempts' => $attempts];
    }

    /**
     * The limiter storage has no lock of its own, so parallel requests of one user
     * are serialized here.
     */
    private function consume(RateLimiterFactory $factory, string $userKey): bool
    {
        $lock = $this->lockFactory->createLocker('nr-be-email-confirm-' . $userKey);
        $lock->acquire();

        try {
            return $factory->create($userKey)->consume()->isAccepted();
        } finally {
            $lock->release();
        }
    }

    private function isLockedByFailures(string $userKey): bool
    {
        return $this->failureRateLimiterFactory->create($userKey)->consume(0)->getRemainingTokens() === 0;
    }

    private function createHmac(BackendUserAuthentication $backendUser, string $newEmailAddress, string $code): string
    {
        // The current address is part of the input: a code ends being valid when the address changes
        return $this->hashService->hmac(
            $this->getUserId($backendUser) . '|' . $this->getCurrentEmailAddress($backendUser) . '|' . $newEmailAddress . '|' . $code,
            self::class,
        );
    }

    private function createEmail(ServerRequestInterface $request): FluidEmail
    {
        if (class_exists(TemplatedEmailFactory::class)) {
            return GeneralUtility::makeInstance(TemplatedEmailFactory::class)->create($request);
        }

        $email = new FluidEmail();
        $email->setRequest($request);

        return $email;
    }

    private function getUserKey(BackendUserAuthentication $backendUser): string
    {
        return (string) $this->getUserId($backendUser);
    }

    private function getUserId(BackendUserAuthentication $backendUser): int
    {
        $uid = is_array($backendUser->user) ? ($backendUser->user['uid'] ?? 0) : 0;

        return is_numeric($uid) ? (int) $uid : 0;
    }

    private function getUserField(BackendUserAuthentication $backendUser, string $field): string
    {
        $value = is_array($backendUser->user) ? ($backendUser->user[$field] ?? '') : '';

        return is_scalar($value) ? (string) $value : '';
    }
}
