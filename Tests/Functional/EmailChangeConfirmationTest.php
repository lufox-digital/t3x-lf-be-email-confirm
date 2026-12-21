<?php

/*
 * Copyright (c) 2026 Lufox Digital GmbH
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

declare(strict_types=1);

namespace Netresearch\NrBeEmailConfirm\Tests\Functional;

use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;
use TYPO3\CMS\Backend\Routing\Router;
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

    protected array $testExtensionsToLoad = ['netresearch/nr-be-email-confirm'];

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
        self::assertStringContainsString('You cannot change your email address yourself', $html);
    }

    #[Test]
    public function changeIsNotStoredBeforeConfirmationAndCodeGoesToCurrentAddress(): void
    {
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(1, $this->countSentMails());
        $mail = $this->getSentMail();
        self::assertMatchesRegularExpression('/^To: old@example\.com\r?$/m', $mail);
        self::assertDoesNotMatchRegularExpression('/^To: .*new@example\.com/m', $mail);
        self::assertStringContainsString('A confirmation code was sent to your current email address', $html);
        self::assertStringContainsString('user/email-change/confirm', $html);
    }

    #[Test]
    public function correctCodeStoresTheNewAddressOfTheCurrentUserOnly(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame(303, $response->getStatusCode());
        self::assertStringContainsString('module/user/setup', $response->getHeaderLine('Location'));
        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame('other@example.com', $this->getStoredEmailAddress(self::OTHER));
        self::assertSame('admin@example.com', $this->getStoredEmailAddress(1));
        self::assertNull($this->getPendingSession());
        self::assertSame(1, $this->countSentMails());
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
        $code = $this->getSentCode();
        $this->get(ConnectionPool::class)->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'admin-set@example.com'], ['uid' => self::EDITOR]);
        $this->reloadBackendUser();
        $this->submitConfirmation(['code' => $code]);

        self::assertSame('admin-set@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->get(\Netresearch\NrBeEmailConfirm\Service\EmailChangeConfirmation::class)->getPendingEmailAddress($GLOBALS['BE_USER']));
    }

    #[Test]
    public function wrongCodeDoesNotStoreTheNewAddress(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation(['code' => $this->getWrongCode()]);

        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('The confirmation code is wrong', $html);
        self::assertStringContainsString('new@example.com', $html);
        self::assertStringContainsString('maxlength="6"', $html);
        self::assertStringNotContainsString('pattern=', $html);
        self::assertStringContainsString('autocomplete="one-time-code"', $html);
        self::assertStringContainsString('inputmode="numeric"', $html);
        self::assertMatchesRegularExpression('/name="formToken" value="[0-9a-f]{20,}"/', $html);
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNotNull($this->getPendingSession());
    }

    #[Test]
    public function fiveWrongCodesEndThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->submitConfirmation(['code' => $this->getWrongCode()]);
        }

        $this->get(CacheManager::class)->getCache('ratelimiter')->flush();
        $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
    }

    #[Test]
    public function newRequestAfterFiveWrongCodesSendsNoMail(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');

        for ($attempt = 0; $attempt < 5; ++$attempt) {
            $this->submitConfirmation(['code' => $this->getWrongCode()]);
        }

        $html = $this->submitSetupModule('other-new@example.com');

        self::assertSame(1, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('Try again in one hour', $html);
    }

    #[Test]
    public function wrongCodesAcrossRequestsCountAgainstTheHourlyLimit(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('first@example.com');

        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $this->submitConfirmation(['code' => $this->getWrongCode()]);
        }

        $this->submitSetupModule('second@example.com');

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $this->submitConfirmation(['code' => $this->getWrongCode()]);
        }

        self::assertNull($this->getPendingSession());

        $response = $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame(2, $this->countSentMails());
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('Try again in one hour', $this->getQueuedFlashMessages());
    }

    #[Test]
    public function fourthRequestWithinOneHourSendsNoMail(): void
    {
        $this->logIn(self::EDITOR);

        foreach (['a@example.com', 'b@example.com', 'c@example.com'] as $address) {
            $this->submitSetupModule($address);
        }

        self::assertSame(3, $this->countSentMails());

        $html = $this->submitSetupModule('d@example.com');

        self::assertSame(3, $this->countSentMails());
        self::assertSame('c@example.com', $this->getPendingSession()['email'] ?? null);
        self::assertStringContainsString('Try again in one hour', $html);
    }

    #[Test]
    public function cancelEndsThePendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $code     = $this->getSentCode();
        $response = $this->submitConfirmation(['cancel' => '1']);

        self::assertSame(303, $response->getStatusCode());
        self::assertNull($this->getPendingSession());

        $this->submitConfirmation(['code' => $code]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function extensionConfigurationDisallowsTheChange(): void
    {
        $this->setConfigurationValue('EXTENSIONS', 'nr_be_email_confirm', ['disallowEmailChange' => '1']);
        $this->logIn(self::EDITOR);
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertSame(0, $this->countSentMails());
        self::assertNull($this->getPendingSession());
        self::assertStringContainsString('You cannot change your email address yourself', $html);
    }

    #[Test]
    public function disallowingTheChangeEndsAPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $this->setConfigurationValue('EXTENSIONS', 'nr_be_email_confirm', ['disallowEmailChange' => '1']);
        $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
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

        $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::NO_ADDRESS));
    }

    #[Test]
    public function savingTheSettingsAfterConfirmationStartsNoSecondChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation(['code' => $this->getSentCode()]);
        self::assertSame(303, $response->getStatusCode());
        $html = $this->submitSetupModule('new@example.com');

        self::assertSame('new@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
        self::assertSame(1, $this->countSentMails());
        self::assertStringNotContainsString('user/email-change/confirm', $html);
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
        self::assertStringContainsString('The confirmation code could not be sent', $html);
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
        $confirmationPage = (string) $this->submitConfirmation([])->getBody();
        self::assertStringContainsString('Enter it to store this email address', $confirmationPage);
    }

    #[Test]
    public function refusedRequestKeepsTheEarlierPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('first@example.com');
        $this->submitSetupModule('second@example.com');
        $this->submitSetupModule('third@example.com');
        $code = $this->getSentCode();
        $this->submitSetupModule('fourth@example.com');
        $this->submitConfirmation(['code' => $code]);

        self::assertSame('third@example.com', $this->getStoredEmailAddress(self::EDITOR));
    }

    #[Test]
    public function failedNewRequestEndsTheEarlierPendingChange(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $code = $this->getSentCode();
        self::assertNotNull($this->getPendingSession());
        $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->update('be_users', ['email' => 'old@invalid@example.com'], ['uid' => self::EDITOR]);
        $this->reloadBackendUser();
        $this->submitSetupModule('second@example.com');

        self::assertNull($this->getPendingSession());
        $this->submitConfirmation(['code' => $code]);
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
    public function confirmationWithInvalidFormTokenIsRejected(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $response = $this->submitConfirmation(['code' => $this->getSentCode()], 'invalid-token');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNotNull($this->getPendingSession());
    }

    #[Test]
    public function expiredCodeIsRejected(): void
    {
        $this->logIn(self::EDITOR);
        $this->submitSetupModule('new@example.com');
        $pending = $this->getPendingSession();
        self::assertIsArray($pending);
        $pending['expires'] = time() - 1;
        $this->getBackendUser()->setAndSaveSessionData('tx_nrbeemailconfirm.pending', $pending);
        $this->submitConfirmation(['code' => $this->getSentCode()]);

        self::assertSame('old@example.com', $this->getStoredEmailAddress(self::EDITOR));
        self::assertNull($this->getPendingSession());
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

    private function logIn(int $uid): void
    {
        $this->backendUser = $this->setUpBackendUser($uid);
        $GLOBALS['LANG']   = $this->get(LanguageServiceFactory::class)->createFromUserPreferences($this->backendUser);
    }

    private function submitSetupModule(string $emailAddress): string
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
            $controllerClass = 'TYPO3\\CMS\\Setup\\Controller\\SetupModuleController';
        } else {
            $data = [
                'save'              => '1',
                'be_users_settings' => [$uid => ['be_users__email' => $emailAddress, 'user_settings__titleLen' => '50']],
            ];
            $controllerClass = 'TYPO3\\CMS\\Backend\\Controller\\SetupModuleController';
        }

        $request                  = $request->withParsedBody(['formToken' => $formToken, 'data' => $data]);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller               = $this->get($controllerClass);
        self::assertIsObject($controller);
        self::assertTrue(method_exists($controller, 'mainAction'));
        $response = $controller->mainAction($request);
        self::assertInstanceOf(ResponseInterface::class, $response);
        $this->reloadBackendUser();

        return (string) $response->getBody();
    }

    /**
     * @param array<string, string> $body
     */
    private function submitConfirmation(array $body, ?string $formToken = null): ResponseInterface
    {
        $request = $this->createRequest('nr_be_email_confirm', 'POST');
        $formToken ??= $this->get(FormProtectionFactory::class)
            ->createFromRequest($request)
            ->generateToken('nrBeEmailConfirm', 'confirm');
        $request                  = $request->withParsedBody(['formToken' => $formToken] + $body);
        $GLOBALS['TYPO3_REQUEST'] = $request;
        $controller               = $this->get(\Netresearch\NrBeEmailConfirm\Controller\EmailChangeConfirmationController::class);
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
        $pending = $this->getBackendUser()->getSessionData('tx_nrbeemailconfirm.pending');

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
        $value = $this->getConnectionPool()
            ->getConnectionForTable('be_users')
            ->select(['email'], 'be_users', ['uid' => $uid])
            ->fetchOne();

        return is_scalar($value) ? (string) $value : '';
    }

    private function getMailboxFile(): string
    {
        return Environment::getVarPath() . '/nr-be-email-confirm.mbox';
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

    private function getSentCode(): string
    {
        $matchCount = preg_match_all('/^(\d{6})\r?$/m', $this->getSentMail(), $matches);
        self::assertGreaterThan(0, $matchCount, 'No confirmation code found in the sent mail');

        return (string) end($matches[1]);
    }

    private function getWrongCode(): string
    {
        return $this->getSentCode() === '000000' ? '111111' : '000000';
    }
}
