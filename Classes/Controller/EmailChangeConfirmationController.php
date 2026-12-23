<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Controller;

use Netresearch\NrBeEmailConfirm\Service\ConfirmationOutcome;
use Netresearch\NrBeEmailConfirm\Service\EmailChangeConfirmation;
use Netresearch\NrBeEmailConfirm\Service\StepUpAuthentication;
use Netresearch\NrBeEmailConfirm\Utility\HeaderLinkFactory;
use Netresearch\NrBeEmailConfirm\Utility\Messages;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Module\ModuleProvider;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Page\PageRenderer;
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
        private StepUpAuthentication $stepUpAuthentication,
        private HeaderLinkFactory $headerLinkFactory,
        private ModuleProvider $moduleProvider,
        private PageRenderer $pageRenderer,
    ) {}

    public function handleRequest(ServerRequestInterface $request): ResponseInterface
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;

        if (!$backendUser instanceof BackendUserAuthentication) {
            return $this->redirectToUserSettings();
        }

        if ($this->emailChangeConfirmation->endDisallowedChange($backendUser)) {
            $this->messages->add('confirm.disallowed', ContextualFeedbackSeverity::ERROR, true);

            return $this->redirectToUserSettings();
        }

        $changeWasRequested  = $this->emailChangeConfirmation->hasRequestedChange($backendUser);
        $pendingEmailAddress = $this->emailChangeConfirmation->getPendingEmailAddress($backendUser);

        if ($pendingEmailAddress === null) {
            if ($changeWasRequested) {
                $this->messages->add('confirm.ended', ContextualFeedbackSeverity::ERROR, true);
            } else {
                $this->messages->add('confirm.nothingPending', ContextualFeedbackSeverity::INFO, true);
            }

            return $this->redirectToUserSettings();
        }

        $twoCodes       = $this->emailChangeConfirmation->needsTwoCodes($backendUser);
        $error          = '';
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
            } elseif ($this->getCode($body, 'code') === ''
                || ($twoCodes && $this->getCode($body, 'currentCode') === '')
            ) {
                $error = $this->messages->translate('confirm.codeMissing');
            } else {
                $this->stepUpAuthentication->requireForEmailChange($backendUser);
                $outcome = $this->emailChangeConfirmation->confirm($backendUser, $this->getCode($body, 'currentCode'), $this->getCode($body, 'code'));

                if ($outcome === ConfirmationOutcome::Confirmed) {
                    $this->stepUpAuthentication->consumeForEmailChange($backendUser);
                }

                if ($outcome !== ConfirmationOutcome::WrongCode) {
                    $this->messages->add(
                        'confirm.' . $outcome->value,
                        $outcome === ConfirmationOutcome::Confirmed ? ContextualFeedbackSeverity::OK : ContextualFeedbackSeverity::ERROR,
                        true,
                    );

                    return $this->redirectToUserSettings();
                }

                $error = $this->messages->translate($twoCodes ? 'confirm.wrongCode.twoCodes' : 'confirm.wrongCode');
            }
        }

        // The page is a part of the user settings: module menu and breadcrumb show that module
        $moduleTemplate = $this->moduleTemplateFactory->create(
            $request->withAttribute('module', $this->moduleProvider->getModule('user_setup', $backendUser)),
        );
        $moduleTemplate->setTitle($this->messages->translate('confirm.title'));
        $this->pageRenderer->loadJavaScriptModule('@netresearch/nr-be-email-confirm/focus-code-field.js');
        $buttonBar = $moduleTemplate->getDocHeaderComponent()->getButtonBar();
        $buttonBar->addButton($this->headerLinkFactory->create(
            $buttonBar,
            (string) $this->uriBuilder->buildUriFromRoute('user_setup'),
            $this->messages->translateCore('labels.goBack'),
            'actions-view-go-back',
        ));
        $moduleTemplate->assignMultiple([
            'pendingEmailAddress' => $pendingEmailAddress,
            'twoCodes'            => $twoCodes,
            'error'               => $error,
            'errorTitle'          => $this->messages->translate('title'),
            'errorState'          => ContextualFeedbackSeverity::ERROR->value,
            'formToken'           => $formProtection->generateToken(self::FORM_NAME, self::FORM_ACTION),
            'actionUri'           => (string) $this->uriBuilder->buildUriFromRoute(self::ROUTE),
        ]);

        return $moduleTemplate->renderResponse('EmailChangeConfirmation/Confirm');
    }

    /**
     * @param array<mixed> $body
     */
    private function getCode(array $body, string $field): string
    {
        $code = $body[$field] ?? '';

        return is_string($code) ? trim($code) : '';
    }

    private function redirectToUserSettings(): ResponseInterface
    {
        return new RedirectResponse((string) $this->uriBuilder->buildUriFromRoute('user_setup'), 303);
    }
}
