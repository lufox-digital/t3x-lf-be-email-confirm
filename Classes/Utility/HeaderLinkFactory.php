<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Utility;

use TYPO3\CMS\Backend\Template\Components\ButtonBar;
use TYPO3\CMS\Backend\Template\Components\Buttons\LinkButton;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Creates links with icon and text for the module header.
 */
final readonly class HeaderLinkFactory
{
    public function __construct(
        private IconFactory $iconFactory,
    ) {}

    public function create(ButtonBar $buttonBar, string $uri, string $title, string $iconIdentifier): LinkButton
    {
        return $this->createLinkButton($buttonBar)
            ->setHref($uri)
            ->setTitle($title)
            ->setIcon($this->iconFactory->getIcon($iconIdentifier, IconSize::SMALL))
            ->setShowLabelText(true);
    }

    private function createLinkButton(ButtonBar $buttonBar): LinkButton
    {
        if (class_exists(ComponentFactory::class)) {
            return GeneralUtility::makeInstance(ComponentFactory::class)->createLinkButton();
        }

        return $buttonBar->makeLinkButton();
    }
}
