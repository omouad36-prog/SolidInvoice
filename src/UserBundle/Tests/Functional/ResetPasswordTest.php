<?php

declare(strict_types=1);

/*
 * This file is part of SolidInvoice project.
 *
 * (c) Pierre du Plessis <open-source@solidworx.co>
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace SolidInvoice\UserBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\After;
use SolidInvoice\CoreBundle\Test\Traits\DoctrineTestTrait;
use SolidInvoice\Test\Mail\WithCapturedMail;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use SolidInvoice\UserBundle\Security\SignupOrigin;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SolidInvoice\UserBundle\Repository\UserRepository;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Browser\Test\HasBrowser;
use Zenstruck\Mailer\Test\Bridge\Zenstruck\Browser\MailerComponent;
use Zenstruck\Mailer\Test\InteractsWithMailer;
use Zenstruck\Mailer\Test\TestEmail;

#[Group('functional')]
final class ResetPasswordTest extends WebTestCase
{
    use HasBrowser;
    use DoctrineTestTrait;
    use InteractsWithMailer;
    use WithCapturedMail;

    private UserRepository $userRepository;
    private array $originEnv = [];

    #[Before(priority: 200)]
    public function configureResetOrigin(): void
    {
        self::ensureKernelShutdown();
        $this->originEnv = [$_SERVER['SOLIDINVOICE_APPLICATION_URL'] ?? null, $_ENV['SOLIDINVOICE_APPLICATION_URL'] ?? null];
        $_SERVER['SOLIDINVOICE_APPLICATION_URL'] = $_ENV['SOLIDINVOICE_APPLICATION_URL'] = 'https://reset.example.test';
    }

    #[After]
    public function restoreResetOrigin(): void
    {
        [$server, $env] = $this->originEnv;
        if ($server === null) { unset($_SERVER['SOLIDINVOICE_APPLICATION_URL']); } else { $_SERVER['SOLIDINVOICE_APPLICATION_URL'] = $server; }
        if ($env === null) { unset($_ENV['SOLIDINVOICE_APPLICATION_URL']); } else { $_ENV['SOLIDINVOICE_APPLICATION_URL'] = $env; }
    }

    protected function setUp(): void
    {
        $this->userRepository = self::getContainer()->get(UserRepository::class);

        foreach ($this->userRepository->findAll() as $user) {
            $this->em->remove($user);
        }

        $this->em->flush();
    }

    public function testPasswordReset(): void
    {
        // Create a test user
        $user = new User()
            ->setEmail('me@example.com')
            ->setPassword('temporary');
        $oldPassword = 'oldPass1';
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $oldPassword));
        $this->em->persist($user);
        $this->em->flush();

        self::getContainer()->get(UserSettingRepository::class)->saveSetting($user, UserSettingType::Locale, 'en');
        self::assertSame('https://reset.example.test', self::getContainer()->get(SignupOrigin::class)->canonical());
        self::assertTrue(self::getContainer()->get(CentralizedEmailPolicy::class)->isReadyToSend());
        $emailLink = '';
        $recoveryToken = '';
        self::assertLessThan(\Symfony\Component\Validator\Constraints\PasswordStrength::STRENGTH_MEDIUM, \Symfony\Component\Validator\Constraints\PasswordStrengthValidator::estimateStrength('twelve words'));

        $this->browser()
            ->throwExceptions()
            ->withProfiling()
            ->request('GET', '/forgot-password')
            ->assertSuccessful()
            // ->assertSeeIn('title', 'Reset your password')
            ->use(static fn (MailerComponent $component) => $component->assertNoEmailSent())
            ->withProfiling()
            ->interceptRedirects()
            ->fillField('reset_password_request_form[email]', 'me@example.com')
            ->click('Reset Password')
            ->use(static function (MailerComponent $component) use (&$emailLink, &$recoveryToken): void {
                $component
                    ->assertSentEmailCount(1)
                    ->assertEmailSentTo('me@example.com', function (TestEmail $email) use (&$emailLink, &$recoveryToken): void {
                        $email
                            ->assertSubject('Your password reset request')
                            ->assertTextContains('We received a request to reset the password for your ZFacture account.')
                            ->assertTextContains('Account: me@example.com')
                            ->assertTextContains('If you did not request this, ignore this email. Your password will not be changed.')
                            ->assertTextContains('https://reset.example.test/forgot-password/recover?lang=en#')
                            ->assertHtmlContains('Reset my password')
                            ->assertHtmlContains('https://reset.example.test/forgot-password/recover?lang=en#');
                        self::assertStringNotContainsString('&lt;strong&gt;', (string) $email->getHtmlBody());
                        self::assertStringNotContainsString('&lt;/strong&gt;', (string) $email->getHtmlBody());
                        self::assertStringNotContainsString('<strong>', (string) $email->getTextBody());
                        self::assertStringContainsString('lang="en-CA"', (string) $email->getHtmlBody());
                        self::assertSame(1, substr_count((string) $email->getTextBody(), 'https://reset.example.test/forgot-password/recover?lang=en#'));
                        if (getenv('ZFACTURE_AUTH_MAIL_FIXTURE') === '1') { file_put_contents('build/logs/auth-reset-en.html', (string) $email->getHtmlBody()); }

                        self::assertSame(1, preg_match('~(/forgot-password/recover\?lang=en)#([a-zA-Z0-9]+)~', $email->getTextBody(), $resetLink));
                        $emailLink = $resetLink[1];
                        $recoveryToken = $resetLink[2];
                    });

                $component->sentEmails();
            })
            ->assertRedirectedTo('/forgot-password/check')
            ->followRedirect()
            ->assertOn('/forgot-password/check')
            ->assertSee('An email has been sent. It contains a link you must click to reset your password')
            ->visit($emailLink)
            ->assertSuccessful()
            ->assertSee('Recovery code')
            ->fillField('token', $recoveryToken)
            ->click('Continue')
            ->assertRedirectedTo('/forgot-password/reset')
            ->followRedirect()
            ->assertOn('/forgot-password/reset')
            ->assertSee('Choose at least 12 characters.')
            ->fillField('change_password_form[plainPassword][first]', 'short')
            ->fillField('change_password_form[plainPassword][second]', 'short')
            ->click('Reset Password')
            ->assertSee('Your password must be at least 12 characters long')
            ->assertOn('/forgot-password/reset')
            ->fillField('change_password_form[plainPassword][first]', 'aaaaaaaaaaaa')
            ->fillField('change_password_form[plainPassword][second]', 'aaaaaaaaaaaa')
            ->click('Reset Password')
            ->assertSee('A password cannot consist of a single repeated character.')
            ->assertOn('/forgot-password/reset')
            ->fillField('change_password_form[plainPassword][first]', 'a clear phrase')
            ->fillField('change_password_form[plainPassword][second]', 'another phrase')
            ->click('Reset Password')
            ->assertSee('The password fields must match.')
            ->assertOn('/forgot-password/reset')
            // Deliberately use an exactly 12-character lowercase passphrase,
            // rather than relying on a strength score or composition rule.
            ->fillField('change_password_form[plainPassword][first]', 'twelve words')
            ->fillField('change_password_form[plainPassword][second]', 'twelve words')
            ->click('Reset Password')
            ->assertRedirectedTo('/login')
            ->followRedirect()
            ->assertOn('/login')
            ->assertSeeIn('.alert-success', 'Your password has been changed successfully. You can now log in.')
        ;

        $user = $this->userRepository->findOneBy(['email' => 'me@example.com']);

        self::assertInstanceOf(User::class, $user);

        /** @var UserPasswordHasherInterface $passwordHasher */
        $passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($passwordHasher->isPasswordValid($user, 'twelve words'));
        self::assertFalse($passwordHasher->isPasswordValid($user, $oldPassword));
        self::expectException(ResetPasswordExceptionInterface::class);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->validateTokenAndFetchUser($recoveryToken);
    }
    public function testFrenchPasswordResetUsesAccountLanguage(): void
    {
        $user = (new User())->setEmail('recovery-fr@example.test')->setPassword('synthetic-password');
        $this->em->persist($user);
        $this->em->flush();
        self::getContainer()->get(UserSettingRepository::class)->saveSetting($user, UserSettingType::Locale, 'fr');
        $this->browser()
            ->throwExceptions()
            ->withProfiling()
            ->request('GET', '/forgot-password')
            ->assertSuccessful()
            ->withProfiling()
            ->interceptRedirects()
            ->fillField('reset_password_request_form[email]', 'recovery-fr@example.test')
            ->click('Reset Password')
            ->use(static function (MailerComponent $component): void {
                $component->assertSentEmailCount(1)->assertEmailSentTo('recovery-fr@example.test', static function (TestEmail $email): void {
                    $email->assertSubject('Votre demande de réinitialisation du mot de passe')
                        ->assertTextContains('https://reset.example.test/forgot-password/recover?lang=fr#')
                        ->assertTextContains('Compte concerné: recovery-fr@example.test')
                        ->assertHtmlContains('Réinitialiser mon mot de passe');
                    self::assertStringContainsString('lang="fr-CA"', (string) $email->getHtmlBody());
                    self::assertStringNotContainsString('&lt;strong&gt;', (string) $email->getHtmlBody());
                    self::assertStringNotContainsString('&lt;/strong&gt;', (string) $email->getHtmlBody());
                    self::assertStringNotContainsString('<strong>', (string) $email->getTextBody());
                    self::assertSame(1, substr_count((string) $email->getTextBody(), 'https://reset.example.test/forgot-password/recover?lang=fr#'));
                    if (getenv('ZFACTURE_AUTH_MAIL_FIXTURE') === '1') { file_put_contents('build/logs/auth-reset-fr.html', (string) $email->getHtmlBody()); }
                });
            })
            ->assertRedirectedTo('/forgot-password/check');
    }

    public function testLegacyLinkAndRecoveryRejections(): void
    {
        $user = (new User())->setEmail('legacy-recovery@example.test')->setPassword('synthetic-password');
        $this->em->persist($user);
        $this->em->flush();
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $token = $helper->generateResetToken($user)->getToken();
        $browser = $this->browser()->interceptRedirects();
        $browser->request('GET', '/forgot-password/recover?lang=en')
            ->assertSuccessful()
            ->assertSee('Recovery code')
            ->request('POST', '/forgot-password/recover?lang=en', ['_token' => 'invalid', 'token' => $token])
            ->assertStatus(403)
            ->request('GET', '/forgot-password/recover?lang=en')
            ->fillField('token', 'invalid-token')
            ->click('Continue')
            ->assertSuccessful()
            ->assertSee('This recovery link is invalid')
            ->visit('/forgot-password/reset/' . $token)
            ->assertRedirectedTo('/forgot-password/reset')
            ->followRedirect()
            ->assertSee('Choose at least 12 characters.');
        self::assertSame($user->getEmail(), $helper->validateTokenAndFetchUser($token)->getEmail());
    }
}
