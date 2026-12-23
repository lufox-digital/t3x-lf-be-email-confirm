<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Hook;

use Netresearch\NrBeEmailConfirm\Service\EmailChangeConfirmation;
use Netresearch\NrBeEmailConfirm\Service\RequestOutcome;
use Netresearch\NrBeEmailConfirm\Service\StepUpAuthentication;
use Netresearch\NrBeEmailConfirm\Utility\Messages;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Hook "modifyUserDataBeforeSave" of the user settings module. It keeps the stored
 * email address in the submitted data, so the module never saves a new address,
 * and starts the confirmation of the new address instead.
 */
final readonly class SetupModuleEmailChangeHook
{
    public function __construct(
        private EmailChangeConfirmation $emailChangeConfirmation,
        private Messages $messages,
        private StepUpAuthentication $stepUpAuthentication,
    ) {}

    /**
     * @param array<array-key, mixed> $params
     */
    public function modifyUserDataBeforeSave(array &$params, ?object $parentObject = null): void
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;

        if (!$backendUser instanceof BackendUserAuthentication || !is_array($backendUser->user)) {
            return;
        }

        if (!is_array($params['be_user_data'] ?? null) || !array_key_exists('email', $params['be_user_data'])) {
            return;
        }

        // An administrator in switch-user mode can change the address in the user record anyway
        if ($backendUser->getOriginalUserIdWhenInSwitchUserMode() !== null) {
            return;
        }

        $submitted                       = $params['be_user_data']['email'];
        $storedValue                     = $backendUser->user['email'] ?? null;
        $params['be_user_data']['email'] = $storedValue;

        $stored          = is_scalar($storedValue) ? (string) $storedValue : '';
        $newEmailAddress = is_scalar($submitted) ? trim((string) $submitted) : '';

        if ($newEmailAddress === trim($stored)) {
            return;
        }

        $refusal = $this->getRefusal($backendUser, $newEmailAddress);

        if ($refusal !== null) {
            $this->messages->add($refusal, ContextualFeedbackSeverity::ERROR);

            return;
        }

        $request = $GLOBALS['TYPO3_REQUEST'] ?? null;

        if (!$request instanceof ServerRequestInterface) {
            return;
        }

        $password = $params['be_user_data']['password'] ?? '';
        $this->stepUpAuthentication->requireForEmailChange(
            $backendUser,
            is_string($password) && $password !== '' && $password === ($params['be_user_data']['password2'] ?? null),
        );
        $outcome = $this->emailChangeConfirmation->request($request, $backendUser, $newEmailAddress);

        $this->messages->add(
            'change.' . $outcome->value . (trim($stored) === '' && $outcome === RequestOutcome::Requested ? '.firstAddress' : ''),
            $outcome === RequestOutcome::Requested ? ContextualFeedbackSeverity::INFO : ContextualFeedbackSeverity::ERROR,
        );
    }

    /**
     * Returns the key of the message that says why the change is refused, or null when it may start.
     */
    private function getRefusal(BackendUserAuthentication $backendUser, string $newEmailAddress): ?string
    {
        return match (true) {
            $this->emailChangeConfirmation->isChangeDisallowed($backendUser)       => 'change.disallowed',
            $newEmailAddress === ''                                                => 'change.removalNotAllowed',
            !$this->emailChangeConfirmation->isValidEmailAddress($newEmailAddress) => 'change.invalidAddress',
            default                                                                => null,
        };
    }
}
