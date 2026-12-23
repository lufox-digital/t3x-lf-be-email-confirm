<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Utility;

use TYPO3\CMS\Core\Authentication\AbstractUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessage;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;

/**
 * Translated labels and flash messages of the extension.
 */
final readonly class Messages
{
    private const LANGUAGE_FILE = 'LLL:EXT:nr_be_email_confirm/Resources/Private/Language/locallang.xlf:';

    private const CORE_LANGUAGE_FILE = 'LLL:EXT:core/Resources/Private/Language/locallang_core.xlf:';

    public function __construct(
        private FlashMessageService $flashMessageService,
        private LanguageServiceFactory $languageServiceFactory,
    ) {}

    public function translate(string $key): string
    {
        $label = $this->getLanguageService()->sL(self::LANGUAGE_FILE . $key);

        return $label !== '' ? $label : $key;
    }

    /**
     * Returns a label of the TYPO3 Core, which is translated by its language packs.
     */
    public function translateCore(string $key): string
    {
        return $this->getLanguageService()->sL(self::CORE_LANGUAGE_FILE . $key);
    }

    public function add(string $key, ContextualFeedbackSeverity $severity, bool $storeInSession = false): void
    {
        $this->flashMessageService
            ->getMessageQueueByIdentifier()
            ->enqueue(new FlashMessage($this->translate($key), $this->translate('title'), $severity, $storeInSession));
    }

    private function getLanguageService(): LanguageService
    {
        $languageService = $GLOBALS['LANG'] ?? null;

        if ($languageService instanceof LanguageService) {
            return $languageService;
        }

        $backendUser = $GLOBALS['BE_USER'] ?? null;

        return $this->languageServiceFactory->createFromUserPreferences($backendUser instanceof AbstractUserAuthentication ? $backendUser : null);
    }
}
