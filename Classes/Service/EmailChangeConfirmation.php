<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Lufox\LfBeEmailConfirm\Service;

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
 * One code goes to the current address and one to the new address, as the OWASP
 * process for a change of the registered email address recommends. A user
 * without a current address gets one code at the new address. Two limits per
 * user, kept outside the session, stop guessing: code requests per hour and
 * code entries per hour.
 */
final readonly class EmailChangeConfirmation
{
    public const EXTENSION_KEY = 'lf_be_email_confirm';

    private const SESSION_KEY = 'tx_lfbeemailconfirm.pending';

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
     * Stores the requested address in the session and mails the codes.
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
        // The code to the current address shows that the owner of the account agrees,
        // the code to the new address shows that the user can read the new address
        $newAddressCode     = $this->createCode();
        $currentAddressCode = trim($currentEmailAddress) === '' ? '' : $this->createCode();

        try {
            $emails = [];

            if ($currentAddressCode !== '') {
                $emails[] = $this->createCodeEmail($request, $backendUser, trim($currentEmailAddress), $currentAddressCode, $newEmailAddress, false);
            }

            $emails[] = $this->createCodeEmail($request, $backendUser, $newEmailAddress, $newAddressCode, $newEmailAddress, true);
            $backendUser->setAndSaveSessionData(self::SESSION_KEY, [
                'user'     => $this->getUserId($backendUser),
                'email'    => $newEmailAddress,
                'current'  => $currentEmailAddress,
                'hmac'     => $this->createHmac($backendUser, $newEmailAddress, $currentAddressCode . ':' . $newAddressCode),
                'expires'  => time() + self::LIFETIME,
                'attempts' => 0,
                'twoCodes' => $currentAddressCode !== '',
            ]);

            foreach ($emails as $email) {
                $this->mailer->send($email);
            }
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

    /**
     * True when a change was requested and neither confirmed nor cancelled, also when it
     * can no longer be confirmed. Read it before getPendingEmailAddress(), which removes
     * such a change.
     */
    public function hasRequestedChange(BackendUserAuthentication $backendUser): bool
    {
        return $this->getOwnEntry($backendUser) !== null;
    }

    /**
     * Ends a requested change when the user may not change the address. Returns true
     * when a change ended.
     */
    public function endDisallowedChange(BackendUserAuthentication $backendUser): bool
    {
        if (!$this->hasRequestedChange($backendUser) || !$this->isChangeDisallowed($backendUser)) {
            return false;
        }

        $this->cancel($backendUser);

        return true;
    }

    public function getPendingEmailAddress(BackendUserAuthentication $backendUser): ?string
    {
        return $this->getPending($backendUser)['email'] ?? null;
    }

    /**
     * True when the pending change needs a code from the current and a code from the new address.
     */
    public function needsTwoCodes(BackendUserAuthentication $backendUser): bool
    {
        return $this->getPending($backendUser)['twoCodes'] ?? false;
    }

    /**
     * Checks the codes against the pending change. Correct codes store the new
     * address in be_users.email of the given user, unless the address was changed
     * in the meantime. $currentAddressCode is ignored when the user had no address.
     */
    public function confirm(BackendUserAuthentication $backendUser, string $currentAddressCode, string $newAddressCode): ConfirmationOutcome
    {
        $pending = $this->getPending($backendUser);

        if ($pending === null) {
            return ConfirmationOutcome::Ended;
        }

        if (!$this->consume($this->failureRateLimiterFactory, $this->getUserKey($backendUser))) {
            $this->cancel($backendUser);

            return ConfirmationOutcome::RateLimited;
        }

        $codes = ($pending['twoCodes'] ? trim($currentAddressCode) : '') . ':' . trim($newAddressCode);

        if (hash_equals($pending['hmac'], $this->createHmac($backendUser, $pending['email'], $codes))) {
            $this->cancel($backendUser);

            return $this->storeEmailAddress($backendUser, $pending['email']) ? ConfirmationOutcome::Confirmed : ConfirmationOutcome::Ended;
        }

        ++$pending['attempts'];

        $limitReached = $this->isLockedByFailures($this->getUserKey($backendUser));

        if ($limitReached || $pending['attempts'] >= self::MAXIMUM_ATTEMPTS) {
            $this->cancel($backendUser);
            $this->logger->warning('Email change confirmation of user {username} ended after too many code entries', [
                'username' => $this->getUserField($backendUser, 'username'),
            ]);

            return $limitReached ? ConfirmationOutcome::RateLimited : ConfirmationOutcome::Ended;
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

    /**
     * Replaces the address that the user had at the start of the request. Returns false when
     * the record holds another address by now. The new address always differs from the replaced
     * one, so also a database that counts only changed rows reports one row.
     */
    private function storeEmailAddress(BackendUserAuthentication $backendUser, string $emailAddress): bool
    {
        $uid = $this->getUserId($backendUser);

        if ($uid <= 0 || !is_array($backendUser->user)) {
            return false;
        }

        $affectedRows = $this->connectionPool
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => $emailAddress], ['uid' => $uid, 'email' => $backendUser->user['email'] ?? null]);

        if ($affectedRows === 0) {
            return false;
        }

        $backendUser->user['email'] = $emailAddress;

        $this->logger->info('Backend user {username} confirmed a new email address', [
            'username' => $this->getUserField($backendUser, 'username'),
        ]);

        return true;
    }

    /**
     * @return array{user: int, email: string, current: string, hmac: string, expires: int, attempts: int, twoCodes: bool}|null
     */
    private function getPending(BackendUserAuthentication $backendUser): ?array
    {
        $pending = $this->getOwnEntry($backendUser);

        if ($pending === null) {
            return null;
        }

        $email    = $pending['email'] ?? null;
        $current  = $pending['current'] ?? null;
        $hmac     = $pending['hmac'] ?? null;
        $expires  = $pending['expires'] ?? null;
        $attempts = $pending['attempts'] ?? null;
        $twoCodes = $pending['twoCodes'] ?? null;

        if (!is_string($email) || !is_string($current) || !is_string($hmac) || !is_int($expires) || !is_int($attempts) || !is_bool($twoCodes)) {
            return null;
        }

        if ($expires < time() || $current !== $this->getCurrentEmailAddress($backendUser)) {
            $this->cancel($backendUser);

            return null;
        }

        return ['user' => $this->getUserId($backendUser), 'email' => $email, 'current' => $current, 'hmac' => $hmac, 'expires' => $expires, 'attempts' => $attempts, 'twoCodes' => $twoCodes];
    }

    /**
     * The session keeps its data when an administrator switches to another user. An entry
     * of the administrator is not a change of that user and stays for the switch back.
     *
     * @return array<mixed>|null
     */
    private function getOwnEntry(BackendUserAuthentication $backendUser): ?array
    {
        $entry = $backendUser->getSessionData(self::SESSION_KEY);

        return is_array($entry) && ($entry['user'] ?? null) === $this->getUserId($backendUser) ? $entry : null;
    }

    /**
     * The limiter storage has no lock of its own, so parallel requests of one user
     * are serialized here.
     */
    private function consume(RateLimiterFactory $factory, string $userKey): bool
    {
        $lock = $this->lockFactory->createLocker('lf-be-email-confirm-' . $userKey);
        $lock->acquire();

        try {
            return $factory->create($userKey)->consume()->isAccepted();
        } finally {
            $lock->release();
        }
    }

    private function isLockedByFailures(string $userKey): bool
    {
        return $this->failureRateLimiterFactory->create($userKey)->consume(0)->getRemainingTokens() <= 0;
    }

    private function createHmac(BackendUserAuthentication $backendUser, string $newEmailAddress, string $code): string
    {
        // The current address is part of the input: a code ends being valid when the address changes
        return $this->hashService->hmac(
            $this->getUserId($backendUser) . '|' . $this->getCurrentEmailAddress($backendUser) . '|' . $newEmailAddress . '|' . $code,
            self::class,
        );
    }

    private function createCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    private function createCodeEmail(
        ServerRequestInterface $request,
        BackendUserAuthentication $backendUser,
        string $recipient,
        string $code,
        string $newEmailAddress,
        bool $toNewAddress,
    ): FluidEmail {
        $language = $this->getUserField($backendUser, 'lang');

        // An address that is not confirmed yet does not get the real name
        return $this->createEmail($request)
            ->to(new Address($recipient, $toNewAddress ? '' : $this->getUserField($backendUser, 'realName')))
            ->assign('code', $code)
            ->assign('newEmailAddress', $newEmailAddress)
            ->assign('toNewAddress', $toNewAddress)
            ->assign('username', $this->getUserField($backendUser, 'username'))
            ->assign('validMinutes', intdiv(self::LIFETIME, 60))
            ->assign('language', $language !== '' ? $language : 'en')
            ->setTemplate('LfBeEmailConfirm/ConfirmationCode');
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
