<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Controller;

use Netresearch\NrBeEmailConfirm\Service\ConfirmationOutcome;
use Netresearch\NrBeEmailConfirm\Service\EmailChangeConfirmation;
use Netresearch\NrBeEmailConfirm\Utility\Messages;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Backend page that takes the confirmation code of a pending email change.
 */
final readonly class EmailChangeConfirmationController
{
    public const ROUTE = 'nr_be_email_confirm';

    private const FORM_NAME = 'nrBeEmailConfirm';

    private const FORM_ACTION = 'confirm';

    public function __construct(
        private EmailChangeConfirmation $emailChangeConfirmation,
        private ModuleTemplateFactory $moduleTemplateFactory,
        private FormProtectionFactory $formProtectionFactory,
        private UriBuilder $uriBuilder,
        private Messages $messages,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;

        if (!$backendUser instanceof BackendUserAuthentication) {
            return $this->redirectToUserSettings();
        }

        $pendingEmailAddress = $this->emailChangeConfirmation->getPendingEmailAddress($backendUser);

        if ($pendingEmailAddress === null) {
            $this->messages->add('confirm.nothingPending', ContextualFeedbackSeverity::INFO, true);

            return $this->redirectToUserSettings();
        }

        $formProtection = $this->formProtectionFactory->createFromRequest($request);
        $body           = $request->getParsedBody();

        if ($request->getMethod() === 'POST' && is_array($body)) {
            $formToken = $body['formToken'] ?? '';

            if (!is_string($formToken) || !$formProtection->validateToken($formToken, self::FORM_NAME, self::FORM_ACTION)) {
                $this->messages->add('confirm.invalidForm', ContextualFeedbackSeverity::ERROR);
            } elseif (($body['cancel'] ?? '') !== '') {
                $this->emailChangeConfirmation->cancel($backendUser);
                $this->messages->add('confirm.cancelled', ContextualFeedbackSeverity::OK, true);

                return $this->redirectToUserSettings();
            } elseif ($this->emailChangeConfirmation->isChangeDisallowed($backendUser)) {
                $this->emailChangeConfirmation->cancel($backendUser);
                $this->messages->add('change.disallowed', ContextualFeedbackSeverity::ERROR, true);

                return $this->redirectToUserSettings();
            } else {
                $code    = $body['code'] ?? '';
                $outcome = $this->emailChangeConfirmation->confirm($backendUser, is_string($code) ? $code : '');

                if ($outcome !== ConfirmationOutcome::WrongCode) {
                    $this->messages->add(
                        'confirm.' . $outcome->value,
                        $outcome === ConfirmationOutcome::Confirmed ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR,
                        true,
                    );

                    return $this->redirectToUserSettings();
                }

                $this->messages->add('confirm.wrongCode', ContextualFeedbackSeverity::ERROR);
            }
        }

        $moduleTemplate = $this->moduleTemplateFactory->create($request);
        $moduleTemplate->setTitle($this->messages->translate('confirm.title'));
        $moduleTemplate->assignMultiple([
            'pendingEmailAddress' => $pendingEmailAddress,
            'currentEmailAddress' => trim($this->emailChangeConfirmation->getCurrentEmailAddress($backendUser)),
            'formToken'           => $formProtection->generateToken(self::FORM_NAME, self::FORM_ACTION),
            'actionUri'           => (string) $this->uriBuilder->buildUriFromRoute(self::ROUTE),
            'userSettingsUri'     => (string) $this->uriBuilder->buildUriFromRoute('user_setup'),
        ]);

        return $moduleTemplate->renderResponse('EmailChangeConfirmation/Confirm');
    }

    private function redirectToUserSettings(): ResponseInterface
    {
        return new RedirectResponse((string) $this->uriBuilder->buildUriFromRoute('user_setup'), 303);
    }
}
