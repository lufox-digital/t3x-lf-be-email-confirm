<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Lufox\LfBeEmailConfirm\Tests\Functional;

use Lufox\LfBeEmailConfirm\Controller\EmailChangeConfirmationController;
use Lufox\LfBeEmailConfirm\Service\EmailChangeConfirmation;
use Lufox\LfBeEmailConfirm\Service\RequestOutcome;
use Lufox\LfBeEmailConfirm\Tests\Functional\Fixtures\SecondMailFailsTransport;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Controller\SwitchUserController;
use TYPO3\CMS\Backend\Middleware\SudoModeInterceptor;
use TYPO3\CMS\Backend\Routing\Router;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessFactory;
use TYPO3\CMS\Backend\Security\SudoMode\Access\AccessStorage;
use TYPO3\CMS\Backend\Security\SudoMode\Exception\VerificationRequiredException;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Core\SystemEnvironmentBuilder;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\FormProtection\FormProtectionFactory;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Information\Typo3Version;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Messaging\FlashMessageService;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

final class EmailChangeConfirmationTest extends FunctionalTestCase
{
    private const EDITOR = 2;

    private const NO_ADDRESS = 3;

    private const LOCKED = 4;

    private const OTHER = 5;

    private const LIMIT_MESSAGE = 'Try again in one hour';

    private const CONFIRMATION_PATH = 'user/email-change/confirm';

    private const ENDED_MESSAGE = 'The change of your email address ended';

    private const DISALLOWED_MESSAGE = 'You cannot change your email address yourself';

    protected array $testExtensionsToLoad = ['lufox/lf-be-email-confirm'];

    private ?BackendUserAuthentication $backendUser = null;

    protected function setUp(): void
    {
        $this->coreExtensionsToLoad = (new Typo3Version())->getMajorVersion() < 14 ? ['setup'] : [];
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/be_users.csv');
        $this->get(CacheManager::class)->getCache('ratelimiter')->flush();

        if (is_file($this->getMailboxFile())) {
            unlink($this->getMailboxFile());
        }

        $this->setConfigurationValue('MAIL', 'transport', 'mbox');
        $this->setConfigurationValue('MAIL', 'transport_mbox_file', $this->getMailboxFile());
        $this->setConfigurationValue('MAIL', 'defaultMailFromAddress', 'typo3@example.com');
    }

    #[Test]
    public function craftedPostOfUserWithDisabledEmailFieldDoesNotChangeTheAddress(): void
    {
        $this->logIn(self::LOCKED);
        $html = $this->submitSetupModule('attacker@example.com');

        self::assertSame('locked@example.com', $this->getStoredEmailAddress(self::LOCKED));
        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::DISALLOWED_MESSAGE, $html);
    }

    #[Test]
    public function changeIsNotStoredBeforeConfirmationAndCodeGoesToCurrentAddress(): void
    {
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(2, $this->countSentMails());
        $currentAddressMail = quoted_printable_decode($this->getMailTo('old@example.com'));
        $newAddressMail     = quoted_printable_decode($this->getMailTo('new@example.com'));
        self::assertStringContainsString('together with the code that was sent to the new address', $currentAddressMail);
        self::assertStringContainsString('Change your password', $currentAddressMail);
        self::assertStringContainsString('If you do not know this account, ignore this email', $newAddressMail);
        self::assertMatchesRegularExpression('/^To: new@example\.com\r?$/m', $newAddressMail);
        self::assertStringContainsString('Confirmation codes were sent to your current and to the new email address', $html);
        self::assertStringContainsString(self::CONFIRMATION_PATH, $html);
    }

    #[Test]
    public function mailsShowSpecialCharactersOfNamesAsText(): void
    {
        $this->setConfigurationValue('SYS', 'sitename', "Müller & Söhne's");
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['username' => "o'neil & co"], ['uid' => self::EDITOR]);
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        $currentAddressMail = $this->getMailTo('old@example.com');
        $newAddressMail     = $this->getMailTo('new@example.com');

        self::assertSame('Confirm the change of your email address at "Müller & Söhne\'s"', $this->getSubjectOf($currentAddressMail));
        self::assertSame('Confirm your email address at "Müller & Söhne\'s"', $this->getSubjectOf($newAddressMail));

        [$currentAddressText, $currentAddressHtml] = $this->getTextAndHtmlOf($currentAddressMail);
        [$newAddressText, $newAddressHtml]         = $this->getTextAndHtmlOf($newAddressMail);

        self::assertStringContainsString('The backend user o\'neil & co at "Müller & Söhne\'s" asked', $currentAddressText);
        self::assertStringContainsString('for a backend account at "Müller & Söhne\'s".', $newAddressText);
        self::assertStringContainsString('The backend user o&#039;neil &amp; co at &quot;Müller &amp; Söhne&#039;s&quot;', $currentAddressHtml);
        self::assertStringContainsString('for a backend account at &quot;Müller &amp; Söhne&#039;s&quot;.', $newAddressHtml);
    }

    #[Test]
    public function germanUserGetsGermanMessagesAndMails(): void
    {
        $this->setConfigurationValue('SYS', 'sitename', 'Müller & Söhne');
        $this->setLanguage(self::EDITOR, 'de');
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertStringContainsString('wurde je ein Bestätigungscode gesendet', $html);
        self::assertStringContainsString('Neue E-Mail-Adresse bestätigen', $html);
        self::assertStringContainsString('Code aus der E-Mail an die neue Adresse', (string) $this->openConfirmationPage()->getBody());

        $currentAddressMail = $this->getMailTo('old@example.com');
        $newAddressMail     = $this->getMailTo('new@example.com');
        self::assertSame('Bestätigen Sie die Änderung Ihrer E-Mail-Adresse bei „Müller & Söhne“', $this->getSubjectOf($currentAddressMail));
        self::assertSame('Bestätigen Sie Ihre E-Mail-Adresse bei „Müller & Söhne“', $this->getSubjectOf($newAddressMail));

        [$currentAddressText, $currentAddressHtml] = $this->getTextAndHtmlOf($currentAddressMail);
        [$newAddressText, $newAddressHtml]         = $this->getTextAndHtmlOf($newAddressMail);

        foreach ([$currentAddressText, $currentAddressHtml, $newAddressText, $newAddressHtml] as $body) {
            self::assertStringContainsString('Bestätigungscode für Ihre E-Mail-Adresse', $body);
            self::assertStringContainsString('Der Code läuft in 15 Minuten ab.', $body);
        }

        foreach ([$currentAddressText, $currentAddressHtml] as $body) {
            self::assertStringContainsString('hat angefordert, die E-Mail-Adresse des Kontos in new@example.com zu ändern.', $body);
            self::assertStringContainsString('zusammen mit dem Code, der an die neue Adresse gesendet wurde.', $body);
            self::assertStringContainsString('Ändern Sie Ihr Passwort', $body);
        }

        foreach ([$newAddressText, $newAddressHtml] as $body) {
            self::assertStringContainsString('Diese E-Mail-Adresse wurde für ein Backend-Konto bei', $body);
            self::assertStringContainsString('Geben Sie diesen Code auf der Bestätigungsseite der Benutzereinstellungen ein.', $body);
            self::assertStringContainsString('Wenn Sie dieses Konto nicht kennen, ignorieren Sie diese E-Mail.', $body);
        }
    }

    /**
     * Another user is the one of the current request, so its language must not decide.
     *
     * @param non-empty-string $subjectStart
     */
    #[Test]
    #[TestWith(['de', 'en', 'Bestätigen Sie '], 'German recipient, English user of the request')]
    #[TestWith(['en', 'de', 'Confirm '], 'English recipient, German user of the request')]
    #[TestWith(['', 'de', 'Confirm '], 'recipient without a language, German user of the request')]
    public function mailsUseTheLanguageOfTheirRecipient(string $recipientLanguage, string $otherLanguage, string $subjectStart): void
    {
        $this->setLanguage(self::EDITOR, $recipientLanguage);
        $this->setLanguage(1, $otherLanguage);
        $this->logIn(self::EDITOR);
        $recipient = $this->getBackendUser();
        $this->logIn(1);

        $outcome = $this->get(EmailChangeConfirmation::class)
            ->request($this->createRequest('user_setup', 'POST'), $recipient, 'new@example.com');

        self::assertSame(RequestOutcome::Requested, $outcome);
        self::assertStringStartsWith($subjectStart, $this->getSubjectOf($this->getMailTo('old@example.com')));
        self::assertStringStartsWith($subjectStart, $this->getSubjectOf($this->getMailTo('new@example.com')));
    }

    #[Test]
    public function correctCodeStoresTheNewAddressOfTheCurrentUserOnly(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation($this->getCodes());

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('module/user/setup', $response->getHeaderLine('Location'));
        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame('other@example.com', $this->getStoredEmailAddress(self::OTHER));
        self::assertSame('admin@example.com', $this->getStoredEmailAddress(1));
        self::assertNull($this->getPendingSession());
        self::assertSame(2, $this->countSentMails());
    }

    #[Test]
    public function administratorInSwitchUserModeStoresTheAddressDirectly(): void
    {
        $this->logIn(self::EDITOR);
        $GLOBALS['BE_USER']->setAndSaveSessionData('backuserid', 1);
        $this->submitSetupModule('new@example.com');

        self::assertSame(0, $this->countSentMails());
        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    #[TestWith([self::EDITOR, 'old@example.com'], 'user with another address')]
    #[TestWith([self::EDITOR, 'admin@example.com'], 'user with the same address')]
    #[TestWith([self::LOCKED, 'locked@example.com'], 'user who may not change the address')]
    public function pendingChangeOfAnAdministratorSurvivesSwitchingToAnotherUser(int $targetUser, string $targetAddress): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => $targetAddress], ['uid' => $targetUser]);
        $this->logIn(1);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();

        $this->switchUser(['targetUser' => (string) $targetUser]);

        self::assertSame($targetUser, $this->getUserId());
        self::assertSame(1, $this->getBackendUser()->getOriginalUserIdWhenInSwitchUserMode());

        $html = $this->openSetupModule();

        self::assertStringNotContainsString(self::CONFIRMATION_PATH, $html);
        self::assertStringNotContainsString(self::ENDED_MESSAGE, $html);

        $this->submitConfirmation($codes);

        self::assertStringContainsString('No change of your email address waits for confirmation', $this->getQueuedFlashMessages());
        self::assertSame($targetAddress, $this->getStoredEmailAddress($targetUser));

        $this->switchUser(null);

        self::assertSame(1, $this->getUserId());
        self::assertStringContainsString(self::CONFIRMATION_PATH, $this->openSetupModule());

        $this->submitConfirmation($codes);

        self::assertSame('new@example.com', $this->getStoredEmailAddress(1));
        self::assertSame($targetAddress, $this->getStoredEmailAddress($targetUser));
    }

    #[Test]
    public function storedAddressWithSurroundingSpacesStartsNoChange(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'old@example.com '], ['uid' => self::EDITOR]);
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('old@example.com ');

        self::assertSame(0, $this->countSentMails());
    }

    #[Test]
    public function codeDoesNotConfirmAfterAdministratorChangedTheAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'admin-set@example.com'], ['uid' => self::EDITOR]);
        $this->reloadBackendUser();
        $this->submitConfirmation($codes);

        self::assertSame('admin-set@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->get(EmailChangeConfirmation::class)->getPendingEmailAddress($GLOBALS['BE_USER']));
    }

    #[Test]
    public function addressChangedDuringTheConfirmationIsNotOverwritten(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        // The logged-in user still holds the address from the start of the request
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'admin-set@example.com'], ['uid' => self::EDITOR]);
        $response = $this->submitConfirmation($this->getCodes());

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('admin-set@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::ENDED_MESSAGE, $this->getQueuedFlashMessages());
        self::assertStringNotContainsString('Your email address was changed', $this->getQueuedFlashMessages());
    }

    #[Test]
    public function wrongCodeDoesNotStoreTheNewAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation($this->getWrongCodes());

        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('At least one confirmation code is wrong', $html);
        self::assertFieldsAreMarked(['currentCode', 'code'], $html);
        // The field for the current address comes first, so the JavaScript module gives it the focus
        self::assertSame(1, substr_count($html, 'data-lf-be-email-confirm-focus'));
        self::assertMatchesRegularExpression('/name="currentCode"[^>]*data-lf-be-email-confirm-focus/', $html);
        self::assertMatchesRegularExpression('/<script[^>]*src="[^"]*focus-code-field\.js/', $html);
        self::assertStringContainsString('new@example.com', $html);
        self::assertStringContainsString('maxlength="6"', $html);
        self::assertStringNotContainsString('pattern=', $html);
        // The browser must send empty fields, because only the server knows whether the change ended
        self::assertDoesNotMatchRegularExpression('/<input[^>]*\srequired[\s\/>]/', $html);
        self::assertStringContainsString('autocomplete="one-time-code"', $html);
        self::assertStringContainsString('inputmode="numeric"', $html);
        self::assertMatchesRegularExpression('/name="formToken" value="[0-9a-f]{20,}"/', $html);
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNotNull($this->getPendingSession());
    }

    #[Test]
    public function wrongCodeOfCurrentAddressDoesNotStoreTheNewAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes                = $this->getCodes();
        $codes['currentCode'] = $this->getWrongCodes()['currentCode'];
        $html                 = (string) $this->submitConfirmation($codes)->getBody();

        self::assertStringContainsString('At least one confirmation code is wrong', $html);
        self::assertFieldsAreMarked(['currentCode', 'code'], $html);
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(1, $this->getPendingSession()['attempts'] ?? null);
    }

    #[Test]
    public function wrongCodeOfNewAddressDoesNotStoreTheNewAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes         = $this->getCodes();
        $codes['code'] = $this->getWrongCodes()['code'];
        $this->submitConfirmation($codes);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(1, $this->getPendingSession()['attempts'] ?? null);
    }

    #[Test]
    public function swappedCodesDoNotStoreTheNewAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        // Two random codes can be equal; a new request then sends other codes
        for ($request = 1; $request < 3 && $this->getCodes()['currentCode'] === $this->getCodes()['code']; ++$request) {
            $this->submitSetupModule('new@example.com');
        }

        $codes = $this->getCodes();
        self::assertNotSame($codes['currentCode'], $codes['code']);
        $this->submitConfirmation(['currentCode' => $codes['code'], 'code' => $codes['currentCode']]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function oneOfTwoCodesAsksForTheOtherCode(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();
        $html  = (string) $this->submitConfirmation(['code' => $codes['code']])->getBody();

        self::assertStringContainsString('Enter the code from each email', $html);
        self::assertFieldsAreMarked(['currentCode', 'code'], $html);
        self::assertSame(0, $this->getPendingSession()['attempts'] ?? null);

        $this->submitConfirmation($codes);

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function passwordIsRequiredBeforeCodesAreSent(): void
    {
        $this->logIn(self::EDITOR);
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');

        try {
            $this->submitSetupModule('new@example.com');
            self::fail('The password was not required');
        } catch (VerificationRequiredException) {
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function recentPasswordEntrySendsTheCodesWithoutAskingAgain(): void
    {
        $this->logIn(self::EDITOR);
        $accessFactory = $this->get(AccessFactory::class);
        $subject       = $accessFactory->buildTableAccessSubject('be_users', 'email', (string) self::EDITOR, ['group' => 'be.userManagement']);
        $this->get(AccessStorage::class)->addGrant($accessFactory->buildGrantForSubject($subject));
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');

        try {
            $this->submitSetupModule('new@example.com');
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame(2, $this->countSentMails());
    }

    #[Test]
    public function oneDialogCoversEmailAndPasswordWithoutEarlierEntry(): void
    {
        $this->logIn(self::EDITOR);
        $oldPasswordHash = $this->getStoredUserField(self::EDITOR, 'password');
        $claim           = null;

        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');

        try {
            $this->submitSetupModule('new@example.com', 'Th1s!sA-New-Passw0rd');
            self::fail('The password was not required');
        } catch (VerificationRequiredException $exception) {
            $claim = $exception->getClaim();
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertCount(2, $claim->subjects);
        self::assertSame(0, $this->countSentMails());

        // The password dialog grants every subject of the claim and sends the request again
        $accessFactory = $this->get(AccessFactory::class);
        foreach ($claim->subjects as $subject) {
            $this->get(AccessStorage::class)->addGrant($accessFactory->buildGrantForSubject($subject));
        }
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');

        try {
            $this->submitSetupModule('new@example.com', 'Th1s!sA-New-Passw0rd');
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame(2, $this->countSentMails());
        self::assertNotSame($oldPasswordHash, $this->getStoredUserField(self::EDITOR, 'password'));
    }

    #[Test]
    public function oneStepUpCoversEmailAndPasswordSavedTogether(): void
    {
        $this->logIn(self::EDITOR);
        $accessFactory = $this->get(AccessFactory::class);
        $subject       = $accessFactory->buildTableAccessSubject('be_users', 'email', (string) self::EDITOR, ['group' => 'be.userManagement']);
        $this->get(AccessStorage::class)->addGrant($accessFactory->buildGrantForSubject($subject));
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');

        try {
            $this->submitSetupModule('new@example.com', 'Th1s!sA-New-Passw0rd');
            self::fail('The password was not required');
        } catch (VerificationRequiredException) {
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        // No codes go out before the one password dialog, so the repeated request sends them once
        self::assertSame(0, $this->countSentMails());
    }

    #[Test]
    public function passwordIsRequiredBeforeCodesAreUsed(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();

        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest(EmailChangeConfirmationController::ROUTE, 'POST');

        try {
            $this->submitConfirmation($codes);
            self::fail('The password was not required');
        } catch (VerificationRequiredException) {
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(0, $this->getPendingSession()['attempts'] ?? null);

        // The password dialog stores a grant and sends the request again; the same codes then confirm the change
        $accessFactory = $this->get(AccessFactory::class);
        $subject       = $accessFactory->buildTableAccessSubject('be_users', 'email', (string) self::EDITOR, ['group' => 'be.userManagement']);
        $this->get(AccessStorage::class)->addGrant($accessFactory->buildGrantForSubject($subject));
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest(EmailChangeConfirmationController::ROUTE, 'POST');

        try {
            $this->submitConfirmation($codes);
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    /**
     * TYPO3 removes the grant of a field with "once" when it writes the field, not when it checks the
     * password in advance. Sending the codes writes nothing, so one dialog covers one change.
     */
    #[Test]
    #[TestWith([true], 'password for each change')]
    #[TestWith([false], 'TYPO3 default')]
    public function confirmedChangeUsesUpAPasswordEntryThatIsValidOnce(bool $once): void
    {
        $settings = ['group' => 'be.userManagement'] + ($once ? ['once' => true] : []);
        $this->setAuthenticationContextOfEmailField($settings);
        $this->logIn(self::EDITOR);
        $accessFactory = $this->get(AccessFactory::class);
        $accessStorage = $this->get(AccessStorage::class);
        $subject       = $accessFactory->buildTableAccessSubject('be_users', 'email', (string) self::EDITOR, $settings);
        $accessStorage->addGrant($accessFactory->buildGrantForSubject($subject));

        try {
            $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest('user_setup', 'POST');
            $this->submitSetupModule('new@example.com');
            self::assertCount(1, $accessStorage->findGrantsBySubject($subject));

            $this->submitConfirmation($this->getWrongCodes());
            self::assertCount(1, $accessStorage->findGrantsBySubject($subject));

            $this->submitConfirmation($this->getCodes());
            self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
            self::assertCount($once ? 0 : 1, $accessStorage->findGrantsBySubject($subject));

            if ($once) {
                $this->expectException(VerificationRequiredException::class);
            }

            $this->submitSetupModule('second@example.com');
            self::assertSame(4, $this->countSentMails());
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }
    }

    #[Test]
    public function fiveWrongCodesEndThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->submitConfirmation($this->getWrongCodes());
        }

        self::assertStringContainsString('Too many confirmation codes were entered.', $this->getQueuedFlashMessages());
        self::assertStringContainsString(self::LIMIT_MESSAGE, $this->getQueuedFlashMessages());

        $this->get(CacheManager::class)->getCache('ratelimiter')->flush();
        $this->submitConfirmation($this->getCodes());

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
    }

    #[Test]
    public function fifthWrongCodeWithinTheHourlyLimitReportsOnlyTheEnd(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        for ($attempt = 0; $attempt < 4; ++$attempt) {
            $this->submitConfirmation($this->getWrongCodes());
        }

        $this->get(CacheManager::class)->getCache('ratelimiter')->flush();
        $this->submitConfirmation($this->getWrongCodes());

        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('The change of your email address ended before it was confirmed', $this->getQueuedFlashMessages());
        self::assertStringNotContainsString(self::LIMIT_MESSAGE, $this->getQueuedFlashMessages());
    }

    #[Test]
    public function newRequestAfterFiveWrongCodesSendsNoMail(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->submitConfirmation($this->getWrongCodes());
        }

        $html = $this->submitSetupModule('other-new@example.com');

        self::assertSame(2, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('Too many confirmation codes were requested or entered.', $html);
        self::assertStringContainsString(self::LIMIT_MESSAGE, $html);
    }

    #[Test]
    public function wrongCodesAcrossRequestsCountAgainstTheHourlyLimit(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('first@example.com');

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->submitConfirmation($this->getWrongCodes());
        }

        $this->submitSetupModule('second@example.com');

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->submitConfirmation($this->getWrongCodes());
        }

        self::assertNull($this->getPendingSession());

        $response = $this->submitConfirmation($this->getCodes());

        self::assertSame(4, $this->countSentMails());
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::LIMIT_MESSAGE, $this->getQueuedFlashMessages());
    }

    #[Test]
    public function fourthRequestWithinOneHourSendsNoMail(): void
    {
        $this->logIn(self::EDITOR);

        foreach (['a@example.com', 'b@example.com', 'c@example.com'] as $address) {
            $this->submitSetupModule($address);
        }

        self::assertSame(6, $this->countSentMails());

        $html = $this->submitSetupModule('d@example.com');

        self::assertSame(6, $this->countSentMails());
        self::assertSame('c@example.com', $this->getPendingSession()['email'] ?? null);
        self::assertStringContainsString('Too many confirmation codes were requested or entered.', $html);
        self::assertStringContainsString(self::LIMIT_MESSAGE, $html);
    }

    #[Test]
    public function cancelEndsThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes    = $this->getCodes();
        $response = $this->submitConfirmation(['cancel' => '1']);

        self::assertSame(303, $response->getStatusCode());
        self::assertNull($this->getPendingSession());

        $this->submitConfirmation($codes);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function extensionConfigurationDisallowsTheChange(): void
    {
        $this->setConfigurationValue('EXTENSIONS', 'lf_be_email_confirm', ['disallowEmailChange' => '1']);
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::DISALLOWED_MESSAGE, $html);
    }

    #[Test]
    public function disallowingTheChangeEndsAPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->setConfigurationValue('EXTENSIONS', 'lf_be_email_confirm', ['disallowEmailChange' => '1']);
        $this->submitConfirmation($this->getCodes());

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
    }

    #[Test]
    public function codesDoNotConfirmAfterTsConfigDisabledTheField(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();
        $this->disableEmailFieldByTsConfig();
        $response = $this->submitConfirmation($codes);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::ENDED_MESSAGE, $this->getQueuedFlashMessages());
        self::assertStringContainsString(self::DISALLOWED_MESSAGE, $this->getQueuedFlashMessages());
    }

    #[Test]
    public function openingTheConfirmationPageEndsThePendingChangeAfterTsConfigDisabledTheField(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->disableEmailFieldByTsConfig();
        $response = $this->openConfirmationPage();

        self::assertSame(303, $response->getStatusCode());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::ENDED_MESSAGE, $this->getQueuedFlashMessages());
    }

    #[Test]
    public function openingTheUserSettingsEndsThePendingChangeAfterTsConfigDisabledTheField(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->disableEmailFieldByTsConfig();
        $html = $this->openSetupModule();

        self::assertNull($this->getPendingSession());
        self::assertStringContainsString(self::ENDED_MESSAGE, $html);
        self::assertStringNotContainsString(self::CONFIRMATION_PATH, $html);
    }

    #[Test]
    public function openingTheUserSettingsKeepsThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $html = $this->openSetupModule();

        self::assertNotNull($this->getPendingSession());
        self::assertStringNotContainsString(self::ENDED_MESSAGE, $html);
        self::assertStringContainsString(self::CONFIRMATION_PATH, $html);
    }

    #[Test]
    public function confirmationPageLinksBackToTheUserSettingsAndKeepsThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $html = (string) $this->openConfirmationPage()->getBody();

        self::assertSame(1, preg_match('/<a\b[^>]*href="([^"]*module\/user\/setup[^"]*)"[^>]*title="Go back"/', $html));
        self::assertSame(2, substr_count($html, 'aria-invalid="false"'));
        self::assertStringNotContainsString('aria-describedby', $html);
        self::assertStringNotContainsString('has-error', $html);
        self::assertStringNotContainsString('lf-be-email-confirm-error', $html);
        self::assertSame(1, preg_match('/<button[^>]*name="cancel"[^>]*>\s*Cancel the change\s*<\/button>/', $html));

        $this->openSetupModule();

        self::assertNotNull($this->getPendingSession());
    }

    #[Test]
    public function confirmationPageBelongsToTheUserSettingsModule(): void
    {
        $this->logIn(1);
        $this->submitSetupModule('new@example.com');
        $html = (string) $this->openConfirmationPage()->getBody();

        self::assertStringContainsString('data-module-name="user_setup"', $html);

        // TYPO3 13.4 has no breadcrumb for modules
        if ((new Typo3Version())->getMajorVersion() >= 14) {
            self::assertSame(1, preg_match("/<typo3-breadcrumb[^>]*nodes='([^']*)'/", $html, $matches));
            self::assertStringContainsString('"label":"User Settings"', html_entity_decode($matches[1]));
        }
    }

    #[Test]
    public function userWithoutAddressConfirmsTheFirstAddressWithCodeSentToIt(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['realName' => 'Jane Doe'], ['uid' => self::NO_ADDRESS]);
        $this->logIn(self::NO_ADDRESS);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('', $this->getStoredEmailAddress(self::NO_ADDRESS));
        self::assertSame(1, $this->countSentMails());
        self::assertMatchesRegularExpression('/^To: new@example\.com\r?$/m', $this->getSentMail());
        self::assertStringContainsString('A confirmation code was sent to the new email address', $html);
        $mailText = quoted_printable_decode($this->getSentMail());
        self::assertStringContainsString('If you do not know this account, ignore this email', $mailText);
        self::assertStringNotContainsString('Change your password', $mailText);
        self::assertStringNotContainsString('backend user noaddress', $mailText);

        $this->submitConfirmation($this->getCodes());

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::NO_ADDRESS));
    }

    #[Test]
    public function savingTheSettingsAfterConfirmationStartsNoSecondChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation($this->getCodes());
        self::assertSame(303, $response->getStatusCode());
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertSame(2, $this->countSentMails());
        self::assertStringNotContainsString(self::CONFIRMATION_PATH, $html);
    }

    #[Test]
    public function brokenCurrentAddressLeavesNothingPending(): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'old@invalid@example.com'], ['uid' => self::EDITOR]);
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('old@invalid@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertSame(0, $this->countSentMails());
        self::assertStringContainsString('At least one confirmation email could not be sent', $html);
    }

    #[Test]
    public function failureOfTheSecondMailLeavesNoValidCodes(): void
    {
        SecondMailFailsTransport::$messages = [];
        $this->setConfigurationValue('MAIL', 'transport', SecondMailFailsTransport::class);
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertCount(2, SecondMailFailsTransport::$messages);
        [$currentAddressMail, $newAddressMail] = array_map(quoted_printable_decode(...), SecondMailFailsTransport::$messages);
        self::assertStringContainsString('To: old@example.com', $currentAddressMail);
        self::assertStringContainsString('To: new@example.com', $newAddressMail);
        self::assertNull($this->getPendingSession());

        $this->submitConfirmation(['currentCode' => $this->getCodeOf($currentAddressMail), 'code' => $this->getCodeOf($newAddressMail)]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertStringContainsString('At least one confirmation email could not be sent', $html);
        self::assertStringContainsString('Codes that you have received are not valid', $html);
    }

    #[Test]
    public function storedAddressOfOnlySpacesCountsAsNoAddress(): void
    {
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['email' => ' '], ['uid' => self::EDITOR]);
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertMatchesRegularExpression('/^To: new@example\.com\r?$/m', $this->getSentMail());
        self::assertStringContainsString('A confirmation code was sent to the new email address', $html);
        $confirmationPage = (string) $this->submitConfirmation(['code' => ''])->getBody();
        self::assertStringContainsString('Enter the code from each email', $confirmationPage);
        self::assertFieldsAreMarked(['code'], $confirmationPage);
        self::assertSame(0, $this->getPendingSession()['attempts'] ?? null);
        self::assertStringContainsString('Enter it to store this email address', $confirmationPage);
        self::assertStringNotContainsString('name="currentCode"', $confirmationPage);
        self::assertMatchesRegularExpression('/name="code"[^>]*data-lf-be-email-confirm-focus/', $confirmationPage);

        $wrongCodePage = (string) $this->submitConfirmation($this->getWrongCodes())->getBody();
        self::assertStringContainsString('The confirmation code is wrong', $wrongCodePage);
        self::assertFieldsAreMarked(['code'], $wrongCodePage);
    }

    #[Test]
    public function refusedRequestKeepsTheEarlierPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('first@example.com');
        $this->submitSetupModule('second@example.com');
        $this->submitSetupModule('third@example.com');
        $codes = $this->getCodes();
        $this->submitSetupModule('fourth@example.com');
        $this->submitConfirmation($codes);

        self::assertSame('third@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function failedNewRequestEndsTheEarlierPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();
        self::assertNotNull($this->getPendingSession());
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'old@invalid@example.com'], ['uid' => self::EDITOR]);
        $this->reloadBackendUser();
        $this->submitSetupModule('second@example.com');

        self::assertNull($this->getPendingSession());
        $this->submitConfirmation($codes);
        self::assertSame('old@invalid@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function invalidAddressIsRejected(): void
    {
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('not-an-address');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('The new email address is not valid', $html);
    }

    #[Test]
    public function clearingTheAddressSaysThatItCannotBeRemoved(): void
    {
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule(' ');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(0, $this->countSentMails());
        self::assertStringContainsString('You cannot remove your email address in the user settings', $html);
        self::assertStringNotContainsString('The new email address is not valid', $html);
    }

    #[Test]
    public function confirmationWithInvalidFormTokenIsRejected(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation($this->getCodes(), 'invalid-token');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNotNull($this->getPendingSession());
    }

    #[Test]
    public function expiredCodeIsRejected(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->expirePendingChange();
        $this->submitConfirmation($this->getCodes());

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
    }

    #[Test]
    public function codesOfAnExpiredChangeReportTheEndWithoutPasswordDialog(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $codes = $this->getCodes();
        $this->expirePendingChange();
        $this->get(SudoModeInterceptor::class)->currentRequest = $this->createRequest(EmailChangeConfirmationController::ROUTE, 'POST');

        try {
            $response = $this->submitConfirmation($codes);
        } finally {
            $this->get(SudoModeInterceptor::class)->currentRequest = null;
        }

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString(self::ENDED_MESSAGE, $this->getQueuedFlashMessages());
    }

    #[Test]
    public function confirmWithoutCodesReportsThatTheChangeEnded(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->expirePendingChange();
        $response = $this->submitConfirmation(['currentCode' => '', 'code' => '']);

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString(self::ENDED_MESSAGE, $this->getQueuedFlashMessages());
        self::assertStringNotContainsString('Enter the code', $this->getQueuedFlashMessages());
    }

    #[Test]
    public function confirmationPageWithoutARequestedChangeReportsThatNothingWaits(): void
    {
        $this->logIn(self::EDITOR);
        $response = $this->openConfirmationPage();

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('No change of your email address waits for confirmation', $this->getQueuedFlashMessages());
        self::assertStringNotContainsString('ended', $this->getQueuedFlashMessages());
    }

    #[Test]
    public function administratorChangesAddressOfAnotherUserThroughDataHandler(): void
    {
        $this->logIn(1);
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['be_users' => [self::OTHER => ['email' => 'changed@example.com']]], [], $this->getBackendUser());
        $dataHandler->process_datamap();

        self::assertSame([], $dataHandler->errorLog);
        self::assertSame('changed@example.com', $this->getStoredEmailAddress(self::OTHER));
        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
    }

    /**
     * Every given field is invalid and described by the one message on the page.
     *
     * @param list<string> $names
     */
    private static function assertFieldsAreMarked(array $names, string $html): void
    {
        self::assertSame(1, substr_count($html, 'id="lf-be-email-confirm-error"'));
        self::assertSame(count($names), substr_count($html, 'aria-invalid="true"'));
        self::assertSame(count($names), substr_count($html, 'class="form-group has-error"'));

        foreach ($names as $name) {
            self::assertMatchesRegularExpression(
                '/<input[^>]*name="' . $name . '"[^>]*aria-invalid="true"[^>]*aria-describedby="lf-be-email-confirm-error"/',
                $html,
            );
        }
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        self::assertInstanceOf(BackendUserAuthentication::class, $this->backendUser);

        return $this->backendUser;
    }

    private function getUserId(): int
    {
        $uid = $this->getUserField('uid');

        return is_numeric($uid) ? (int) $uid : 0;
    }

    private function getUserField(string $field): string
    {
        $user = $this->getBackendUser()->user;
        self::assertIsArray($user);
        $value = $user[$field] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private function setConfigurationValue(string $section, string $key, mixed $value): void
    {
        $configuration              = is_array($GLOBALS['TYPO3_CONF_VARS'] ?? null) ? $GLOBALS['TYPO3_CONF_VARS'] : [];
        $sectionValues              = is_array($configuration[$section] ?? null) ? $configuration[$section] : [];
        $sectionValues[$key]        = $value;
        $configuration[$section]    = $sectionValues;
        $GLOBALS['TYPO3_CONF_VARS'] = $configuration;
    }

    /**
     * @param array{group: string, once?: bool} $settings
     */
    private function setAuthenticationContextOfEmailField(array $settings): void
    {
        $tca = is_array($GLOBALS['TCA'] ?? null) ? $GLOBALS['TCA'] : [];
        $tca = array_replace_recursive($tca, ['be_users' => ['columns' => ['email' => ['authenticationContext' => $settings]]]]);

        $GLOBALS['TCA'] = $tca;
    }

    private function setLanguage(int $uid, string $language): void
    {
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['lang' => $language], ['uid' => $uid]);
    }

    private function logIn(int $uid): void
    {
        $this->backendUser = $this->setUpBackendUser($uid);
        $GLOBALS['LANG']   = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->backendUser);
    }

    /**
     * Switches to another user, or back with null, and logs in with the session of the switched user
     * like the next request does.
     *
     * @param array{targetUser: string}|null $body
     */
    private function switchUser(?array $body): void
    {
        $controller = $this->get(SwitchUserController::class);
        $request    = new ServerRequest('https://typo3-testing.local/typo3/', 'POST', null, [], [
            'HTTP_HOST'   => 'typo3-testing.local',
            'HTTPS'       => 'on',
            'REMOTE_ADDR' => '127.0.0.1',
            'REQUEST_URI' => '/typo3/',
            'SCRIPT_NAME' => '/index.php',
        ]);
        $request  = $request->withAttribute('normalizedParams', NormalizedParams::createFromRequest($request));
        $response = $body === null
            ? $controller->exitSwitchUserAction($request)
            : $controller->switchUserAction($request->withParsedBody($body));
        self::assertStringContainsString('"success":true', (string) $response->getBody());

        $request            = $request->withCookieParams(['be_typo_user' => $this->getBackendUser()->getSession()->getJwt()]);
        $this->backendUser  = $this->authenticateBackendUser(GeneralUtility::makeInstance(BackendUserAuthentication::class), $request);
        $GLOBALS['BE_USER'] = $this->backendUser;
        $GLOBALS['LANG']    = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->backendUser);
    }

    private function disableEmailFieldByTsConfig(): void
    {
        $backendUser = $this->getBackendUser();
        self::assertIsArray($backendUser->user);
        $backendUser->user['TSconfig'] = 'setup.fields.email.disabled = 1';
        $backendUser->fetchGroupData();
    }

    private function expirePendingChange(): void
    {
        $pending = $this->getPendingSession();
        self::assertIsArray($pending);
        $pending['expires'] = time() - 1;
        $this->getBackendUser()->setAndSaveSessionData('tx_lfbeemailconfirm.pending', $pending);
    }

    private function openSetupModule(): string
    {
        return $this->runSetupModule($this->createRequest('user_setup', 'GET'));
    }

    private function submitSetupModule(string $emailAddress, string $newPassword = ''): string
    {
        $request   = $this->createRequest('user_setup', 'POST');
        $formToken = $this->get(FormProtectionFactory::class)
            ->createFromRequest($request)
            ->generateToken('BE user setup', 'edit');
        $uid = $this->getUserId();

        if ((new Typo3Version())->getMajorVersion() < 14) {
            $data = [
                'save'               => '1',
                'setValuesToDefault' => '0',
                'be_users'           => ['email' => $emailAddress, 'lang' => $this->getUserField('lang')],
            ];

            if ($newPassword !== '') {
                $data['be_users'] += ['password' => $newPassword, 'password2' => $newPassword];
            }
        } else {
            $data = [
                'save'              => '1',
                'be_users_settings' => [$uid => ['be_users__email' => $emailAddress, 'be_users__lang' => $this->getUserField('lang'), 'user_settings__titleLen' => '50']],
            ];

            if ($newPassword !== '') {
                $data['be_users_settings'][$uid] += ['be_users__password' => $newPassword, 'user_settings__password2' => $newPassword];
            }
        }

        return $this->runSetupModule($request->withParsedBody(['formToken' => $formToken, 'data' => $data]));
    }

    private function runSetupModule(ServerRequest $request): string
    {
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller               = $this->get((new Typo3Version())->getMajorVersion() < 14
            ? 'TYPO3\\CMS\\Setup\\Controller\\SetupModuleController'
            : 'TYPO3\\CMS\\Backend\\Controller\\SetupModuleController');
        self::assertIsObject($controller);
        self::assertTrue(method_exists($controller, 'mainAction'));
        $response = $controller->mainAction($request);
        self::assertInstanceOf(ResponseInterface::class, $response);
        $this->reloadBackendUser();

        return (string) $response->getBody();
    }

    private function openConfirmationPage(): ResponseInterface
    {
        return $this->get(EmailChangeConfirmationController::class)
            ->handleRequest($this->createRequest(EmailChangeConfirmationController::ROUTE, 'GET'));
    }

    /**
     * @param array<string, string> $body
     */
    private function submitConfirmation(array $body, ?string $formToken = null): ResponseInterface
    {
        $request = $this->createRequest('lf_be_email_confirm', 'POST');
        $formToken ??= $this->get(FormProtectionFactory::class)
            ->createFromRequest($request)
            ->generateToken('lfBeEmailConfirm', 'confirm');
        $request                  = $request->withParsedBody(['formToken' => $formToken] + $body);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller               = $this->get(EmailChangeConfirmationController::class);
        $response                 = $controller->handleRequest($request);
        $this->reloadBackendUser();

        return $response;
    }

    private function createRequest(string $routeIdentifier, string $method): ServerRequest
    {
        $route = $this->get(Router::class)->getRoute($routeIdentifier);
        self::assertNotNull($route);
        $route->setOption('_identifier', $routeIdentifier);
        $normalizedParams = self::createStub(NormalizedParams::class);
        $normalizedParams->method('getSitePath')->willReturn('/');
        $normalizedParams->method('getRequestUri')->willReturn('/typo3' . $route->getPath());
        $request = (new ServerRequest('https://example.com/typo3' . $route->getPath(), $method))
            ->withAttribute('applicationType', SystemEnvironmentBuilder::REQUESTTYPE_BE)
            ->withAttribute('normalizedParams', $normalizedParams)
            ->withAttribute('route', $route);
        $GLOBALS['TYPO3_REQUEST'] = $request;

        return $request;
    }

    /**
     * Mirrors the user record as the next request would read it from the database.
     */
    private function reloadBackendUser(): void
    {
        $backendUser = $this->getBackendUser();
        self::assertIsArray($backendUser->user);
        $backendUser->user['email'] = $this->getStoredEmailAddress($this->getUserId());
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function getPendingSession(): ?array
    {
        $pending = $this->getBackendUser()->getSessionData('tx_lfbeemailconfirm.pending');

        return is_array($pending) ? $pending : null;
    }

    private function getQueuedFlashMessages(): string
    {
        $text = '';

        foreach ($this->get(FlashMessageService::class)->getMessageQueueByIdentifier()->getAllMessages() as $message) {
            $text .= $message->getMessage() . "\n";
        }

        return $text;
    }

    private function getStoredEmailAddress(int $uid): string
    {
        return $this->getStoredUserField($uid, 'email');
    }

    private function getStoredUserField(int $uid, string $field): string
    {
        $value = $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->select([$field], 'be_users', ['uid' => $uid])
            ->fetchOne();

        return is_scalar($value) ? (string) $value : '';
    }

    private function getMailboxFile(): string
    {
        return Environment::getVarPath() . '/lf-be-email-confirm.mbox';
    }

    private function countSentMails(): int
    {
        if (!is_file($this->getMailboxFile())) {
            return 0;
        }

        return (int) preg_match_all('/^Subject: /m', (string) file_get_contents($this->getMailboxFile()));
    }

    private function getSentMail(): string
    {
        self::assertFileExists($this->getMailboxFile());
        $mails = preg_split('/^(?=From )/m', (string) file_get_contents($this->getMailboxFile()));
        self::assertIsArray($mails);

        return (string) end($mails);
    }

    /**
     * @return list<string>
     */
    private function getSentMails(): array
    {
        self::assertFileExists($this->getMailboxFile());

        // Each message in the mailbox file starts with its To header
        $mails = preg_split('/^(?=To: )/m', (string) file_get_contents($this->getMailboxFile()));
        self::assertIsArray($mails);

        return array_values(array_filter($mails, static fn (string $mail): bool => str_starts_with($mail, 'To: ')));
    }

    private function getMailTo(string $emailAddress): string
    {
        $found = '';

        foreach ($this->getSentMails() as $mail) {
            if (preg_match('/^To: .*' . preg_quote($emailAddress, '/') . '/m', $mail) === 1) {
                $found = $mail;
            }
        }

        self::assertNotSame('', $found, 'No mail to ' . $emailAddress);

        return $found;
    }

    private function getSubjectOf(string $mail): string
    {
        self::assertSame(1, preg_match('/^Subject: .*(?:\r?\n[ \t].*)*/m', $mail, $matches));

        return substr(mb_decode_mimeheader($matches[0]), strlen('Subject: '));
    }

    /**
     * @return array{string, string}
     */
    private function getTextAndHtmlOf(string $mail): array
    {
        $parts = explode('Content-Type: text/html', $mail, 2);
        self::assertCount(2, $parts);

        return [quoted_printable_decode($parts[0]), quoted_printable_decode($parts[1])];
    }

    private function getCodeOf(string $mail): string
    {
        $matchCount = preg_match_all('/^(\d{6})\r?$/m', $mail, $matches);
        self::assertGreaterThan(0, $matchCount, 'No confirmation code found in the mail');

        return (string) end($matches[1]);
    }

    /**
     * The codes of the last request. Its mail to the new address is the last mail; a mail to the
     * current address of the same request comes directly before it.
     *
     * @return array{currentCode: string, code: string}
     */
    private function getCodes(): array
    {
        $mails          = $this->getSentMails();
        $newAddressMail = (string) end($mails);
        $previousMail   = quoted_printable_decode((string) ($mails[count($mails) - 2] ?? ''));
        $currentCode    = str_contains($previousMail, 'together with the code that was sent to the new address')
            ? $this->getCodeOf($previousMail)
            : '';

        return ['currentCode' => $currentCode, 'code' => $this->getCodeOf($newAddressMail)];
    }

    /**
     * @return array{currentCode: string, code: string}
     */
    private function getWrongCodes(): array
    {
        $codes = $this->getCodes();

        foreach (['000000', '111111', '222222'] as $wrongCode) {
            if (!in_array($wrongCode, $codes, true)) {
                return ['currentCode' => $wrongCode, 'code' => $wrongCode];
            }
        }

        self::fail('No wrong code left');
    }
}
