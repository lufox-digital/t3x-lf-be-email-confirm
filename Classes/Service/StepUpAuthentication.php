<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Service;

use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Backend\Middleware\SudoModeInterceptor;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessFactory;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessGrant;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessStorage;
use TYPO3\CMS\Backend\Security\SudoMode\Access\TableAccessSubject;
use TYPO3\CMS\Backend\Security\SudoMode\Event\SudoModeRequiredEvent;
use TYPO3\CMS\Backend\Security\SudoMode\Exception\VerificationRequiredException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;

/**
 * Asks for the password (TYPO3 step-up authentication) before an email change.
 *
 * TYPO3 runs this check when the DataHandler writes be_users.email. The extension
 * stores the address without the DataHandler, so it runs the same check itself:
 * before it sends codes and before it uses them. The classes used here are
 * internal API of TYPO3 13.4 and 14.3.
 */
final readonly class StepUpAuthentication
{
    public function __construct(
        private AccessFactory $accessFactory,
        private AccessStorage $accessStorage,
        private SudoModeInterceptor $sudoModeInterceptor,
        private EventDispatcherInterface $eventDispatcher,
    ) {}

    /**
     * Throws the exception that makes TYPO3 show the password dialog and send the
     * request again afterwards, unless the user entered the password recently.
     *
     * Set $includePassword when the same request also stores a new password. One
     * dialog then covers both fields, because each dialog sends the request again.
     */
    public function requireForEmailChange(BackendUserAuthentication $backendUser, bool $includePassword = false): void
    {
        $request = $this->sudoModeInterceptor->currentRequest;

        if ($request === null) {
            return;
        }

        $subjects = [];

        foreach ($includePassword ? ['email', 'password'] : ['email'] as $fieldName) {
            $subject = $this->buildSubject($backendUser, $fieldName);

            if ($subject !== null && $this->accessStorage->findGrantsBySubject($subject) === []) {
                $subjects[] = $subject;
            }
        }

        if ($subjects === []) {
            return;
        }

        $claim = $this->accessFactory->buildClaimForSubjectRequest($request, self::class, ...$subjects);
        $event = new SudoModeRequiredEvent($claim);
        $this->eventDispatcher->dispatch($event);

        if ($event->isVerificationRequired()) {
            throw (new VerificationRequiredException('Password required for an email change', 1797927143))->withClaim($claim);
        }
    }

    /**
     * Removes the password entry after the address was stored, when the field "email" is
     * configured with "once". TYPO3 does this when the DataHandler writes the field, and not
     * for a check in advance. Sending the codes is such a check: it stores no address.
     */
    public function consumeForEmailChange(BackendUserAuthentication $backendUser): void
    {
        if ($this->sudoModeInterceptor->currentRequest === null) {
            return;
        }

        $subject = $this->buildSubject($backendUser, 'email');

        if ($subject === null || !$subject->isOnce()) {
            return;
        }

        /** @var AccessGrant $grant */
        foreach ($this->accessStorage->findGrantsBySubject($subject) as $grant) {
            $this->accessStorage->removeGrant($grant);
        }
    }

    /**
     * Returns null when TYPO3 does not ask for the password for this field.
     */
    private function buildSubject(BackendUserAuthentication $backendUser, string $fieldName): ?TableAccessSubject
    {
        $uid      = is_array($backendUser->user) ? ($backendUser->user['uid'] ?? 0) : 0;
        $settings = $this->getAuthenticationContext($fieldName);

        if ($settings === null || !is_numeric($uid) || (int) $uid <= 0) {
            return null;
        }

        return $this->accessFactory->buildTableAccessSubject('be_users', $fieldName, (string) (int) $uid, $settings);
    }

    /**
     * @return array<mixed>|null
     */
    private function getAuthenticationContext(string $fieldName): ?array
    {
        $tca      = $GLOBALS['TCA'] ?? null;
        $table    = is_array($tca) ? ($tca['be_users'] ?? null) : null;
        $columns  = is_array($table) ? ($table['columns'] ?? null) : null;
        $field    = is_array($columns) ? ($columns[$fieldName] ?? null) : null;
        $settings = is_array($field) ? ($field['authenticationContext'] ?? null) : null;

        return is_array($settings) ? $settings : null;
    }
}
