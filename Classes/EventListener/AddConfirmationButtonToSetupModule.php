<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\EventListener;

use Netresearch\NrBeEmailConfirm\Controller\EmailChangeConfirmationController;
use Netresearch\NrBeEmailConfirm\Service\EmailChangeConfirmation;
use Netresearch\NrBeEmailConfirm\Utility\Messages;
use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\Components\ModifyButtonBarEvent;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Shows a link to the confirmation page in the header of the user settings
 * module while a change of the email address waits for its code. Ends the change
 * when the user may not change the address.
 */
final readonly class AddConfirmationButtonToSetupModule
{
    public function __construct(
        private EmailChangeConfirmation $emailChangeConfirmation,
        private UriBuilder $uriBuilder,
        private IconFactory $iconFactory,
        private Messages $messages,
    ) {}

    public function __invoke(ModifyButtonBarEvent $event): void
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        $request     = $GLOBALS['TYPO3_REQUEST'] ?? null;

        if (!$backendUser instanceof BackendUserAuthentication || !$request instanceof ServerRequestInterface) {
            return;
        }

        $route = $request->getAttribute('route');

        if (!is_object($route) || !method_exists($route, 'getOption') || $route->getOption('_identifier') !== 'user_setup') {
            return;
        }

        // The buttons are collected before the module renders its messages
        if ($this->emailChangeConfirmation->endDisallowedChange($backendUser)) {
            $this->messages->add('confirm.disallowed', ContextualFeedbackSeverity::ERROR);

            return;
        }

        if ($this->emailChangeConfirmation->getPendingEmailAddress($backendUser) === null) {
            return;
        }

        $button = $this->createLinkButton($event->getButtonBar())
            ->setHref((string) $this->uriBuilder->buildUriFromRoute(EmailChangeConfirmationController::ROUTE))
            ->setTitle($this->messages->translate('button.confirm'))
            ->setIcon($this->iconFactory->getIcon('actions-envelope', IconSize::SMALL))
            ->setShowLabelText(true);

        $buttons                                        = $event->getButtons();
        $buttons[ButtonBar::BUTTON_POSITION_LEFT][10][] = $button;
        $event->setButtons($buttons);
    }

    private function createLinkButton(ButtonBar $buttonBar): LinkButton
    {
        if (class_exists(ComponentFactory::class)) {
            return GeneralUtility::makeInstance(ComponentFactory::class)->createLinkButton();
        }

        return $buttonBar->makeLinkButton();
    }
}
