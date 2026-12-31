<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\Test\Mail\WithCapturedMail;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Security\PublicSignupToken;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Mime\Email;

final class PublicSignupTest extends WebTestCase
{
    use EnsureApplicationInstalled;
    use WithCapturedMail;

    private array $signupEnvironment = [];

    #[Before(priority: 200)]
    public function enablePublicSignup(): void
    {
        self::ensureKernelShutdown();
        foreach ([
            'SOLIDINVOICE_PUBLIC_SIGNUP_V1' => '1',
            'SOLIDINVOICE_ALLOW_REGISTRATION' => '1',
            'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT' => '1',
            'SOLIDINVOICE_PLATFORM_OWNERS' => 'reserved-owner@example.test',
            'SOLIDINVOICE_APPLICATION_URL' => 'https://signup.example.test',
        ] as $key => $value) {
            $this->signupEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
            $_SERVER[$key] = $_ENV[$key] = $value;
        }
    }

    #[After]
    public function restoreSignupEnvironment(): void
    {
        foreach ($this->signupEnvironment as $key => [$server, $env]) {
            if ($server === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $server; }
            if ($env === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $env; }
        }
    }

    public function testPlatformOwnerWithoutCompanyCanReachRecoveryWithoutChangingMembership(): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $owner = (new User())->setEmail('reserved-owner@example.test')->setPassword('synthetic-owner-password-hash')->setEnabled(true)->setVerified(true)->setRoles(['ROLE_USER']);
        $em->persist($owner);
        $em->flush();
        self::getContainer()->get(CompanySelector::class)->reset();
        $client->loginUser($owner);
        $client->request('GET', '/forgot-password/recover?lang=en');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="token"]');
        $client->request('GET', '/forgot-password');
        self::assertResponseIsSuccessful();
        $client->request('GET', '/platform/access');
        self::assertResponseIsSuccessful();
        $current = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $owner->getId());
        self::assertCount(0, $current->getCompanies());
    }

    public function testPremiumAccountShellRendersBothLanguagesWithExistingForms(): void
    {
        self::ensureKernelShutdown();
        $key = 'SOLIDINVOICE_ENABLE_DEVELOPER_FEATURES';
        $this->signupEnvironment[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
        $_SERVER[$key] = $_ENV[$key] = '0';
        $client = self::createClient();

        foreach (['fr', 'en'] as $locale) {
            $client->request('GET', '/locale/' . $locale);
            foreach ([
                'login' => ['/login', 'form input[autocomplete="username"]'],
                'signup' => ['/signup', 'form input[name="company"]'],
                'verify' => ['/signup/verify', 'form input[name="confirm_password"]'],
                'recovery' => ['/forgot-password', 'form input[name="reset_password_request_form[email]"]'],
            ] as $name => [$path, $selector]) {
                $client->request('GET', $path);
                self::assertResponseIsSuccessful();
                self::assertSame($locale, $client->getRequest()->getLocale());
                self::assertSelectorExists('[data-zfacture-account-shell]');
                self::assertSelectorExists('.zf-account-form ' . $selector);
                self::assertSelectorExists('.zf-account-languages a[hreflang="fr-CA"]');
                self::assertSelectorExists('.zf-account-languages a[hreflang="en-CA"]');
                self::assertSelectorExists('.zf-account-story .zf-account-preview');
                self::assertSelectorExists('link[href*="zfacture-account-v2.css"]');
                if (getenv('ZFACTURE_ACCOUNT_UI_FIXTURE') === '1') {
                    file_put_contents('build/logs/account-ui-' . $name . '-' . $locale . '.html', (string) $client->getResponse()->getContent());
                }
            }
        }
    }

    public function testExpiredAndTamperedSignupTokensAreRejected(): void
    {
        $secret = 'synthetic-expiry-test';
        $service = new PublicSignupToken($secret);
        $nonce = random_bytes(12);
        $tag = '';
        $data = json_encode(['email' => 'expired@example.test', 'company' => 'Expired Company', 'locale' => 'en', 'exp' => time() - 1], JSON_THROW_ON_ERROR);
        $ciphertext = openssl_encrypt($data, 'aes-256-gcm', hash('sha256', 'zfacture-signup-v1:' . $secret, true), OPENSSL_RAW_DATA, $nonce, $tag);
        $expired = rtrim(strtr(base64_encode($nonce . $tag . $ciphertext), '+/', '-_'), '=');
        self::assertNull($service->verify($expired));
        self::assertNull($service->verify($service->issue('test@example.test', 'Test Company', 'en') . 'x'));
    }

    public function testEnglishSignupEmailHasPremiumHtmlAndTextWithoutCreatingAccount(): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $crawler = $client->request('GET', '/signup');
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $client->enableProfiler();
        $client->request('POST', '/signup', ['_token' => $csrf, 'email' => 'signup-premium-en@example.test', 'company' => 'Synthetic English Signup', 'locale' => 'en']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Verify your ZFacture email', $email->getSubject());
        self::assertStringContainsString('Confirm my email address', (string) $email->getHtmlBody());
        self::assertStringContainsString('lang="en-CA"', (string) $email->getHtmlBody());
        self::assertStringContainsString('https://signup.example.test/signup/verify#', (string) $email->getHtmlBody());
        self::assertStringContainsString('https://signup.example.test/signup/verify#', (string) $email->getTextBody());
        self::assertStringContainsString('30 minutes', (string) $email->getTextBody());
        self::assertStringNotContainsString('&lt;strong&gt;', (string) $email->getHtmlBody());
        if (getenv('ZFACTURE_AUTH_MAIL_FIXTURE') === '1') { file_put_contents('build/logs/auth-signup-en.html', (string) $email->getHtmlBody()); }
        self::getContainer()->get(CompanySelector::class)->reset();
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'signup-premium-en@example.test']));
    }

    public function testPublicSignupRequestCapturesCanonicalVerificationMailWithoutCreatingAccount(): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $crawler = $client->request('GET', '/signup');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $client->enableProfiler();
        $client->request('POST', '/signup', ['_token' => $csrf, 'email' => 'signup-capture@example.test', 'company' => 'Synthetic Capture', 'locale' => 'fr']);
        self::assertResponseIsSuccessful();
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertSame('Vérifiez votre courriel ZFacture', $email->getSubject());
        self::assertSame('support@example.test', $email->getFrom()[0]->getAddress());
        self::assertSame('signup-capture@example.test', $email->getTo()[0]->getAddress());
        self::assertStringContainsString('https://signup.example.test/signup/verify#', (string) $email->getTextBody());
        self::assertStringContainsString('Confirmer mon adresse', (string) $email->getHtmlBody());
        self::assertStringContainsString('lang="fr-CA"', (string) $email->getHtmlBody());
        self::assertStringContainsString('https://signup.example.test/signup/verify#', (string) $email->getHtmlBody());
        self::assertStringNotContainsString('&lt;strong&gt;', (string) $email->getHtmlBody());
        if (getenv('ZFACTURE_AUTH_MAIL_FIXTURE') === '1') { file_put_contents('build/logs/auth-signup-fr.html', (string) $email->getHtmlBody()); }
        self::assertStringContainsString('30 minutes', (string) $email->getTextBody());
        self::getContainer()->get(CompanySelector::class)->reset();
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'signup-capture@example.test']));

        // Follow the exact synthetic emailed link, not a newly minted test token.
        self::assertSame(1, preg_match('#https://signup\.example\.test/signup/verify\#([A-Za-z0-9_-]+)#', (string) $email->getTextBody(), $match));
        $token = $match[1];
        $crawler = $client->request('GET', '/signup/verify');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $fields = ['_token' => $csrf, 'token' => $token];
        foreach ([
            ['short', 'short', 'password'],
            ['aaaaaaaaaaaa', 'aaaaaaaaaaaa', 'password'],
            ['twelve-plus-ab', 'twelve-plus-cd', 'mismatch'],
        ] as [$password, $confirm, $reason]) {
            $crawler = $client->request('POST', '/signup/verify', $fields + ['password' => $password, 'confirm_password' => $confirm]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-signup-error="' . $reason . '"]');
            self::assertSame($token, $crawler->filter('#signup-token')->attr('value'));
            self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'signup-capture@example.test']));
            self::assertNull($crawler->filter('#signup-password')->attr('value'));
        }

        // Long memorable passphrases are accepted without hidden scoring.
        $passphrase = 'blue river seven';
        $client->request('POST', '/signup/verify', $fields + ['password' => $passphrase, 'confirm_password' => $passphrase]);
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-signup-error]');
        self::getContainer()->get(CompanySelector::class)->reset();
        $user = self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'signup-capture@example.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $passphrase));
        self::assertSame(CompanyAccessStatus::Pending, $user->getCompanies()->first()->getAccessStatus());
        $crawler = $client->request('POST', '/signup/verify', $fields + ['password' => $passphrase, 'confirm_password' => $passphrase]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-signup-error="token"]');
        self::assertSame('', $crawler->filter('#signup-token')->attr('value'));

    }

    public function testVerificationRetriesHaveSeparateTokenRateLimit(): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient([], ['REMOTE_ADDR' => '203.0.113.50']);
        self::getContainer()->get('cache.zfacture_verify')->clear();
        $crawler = $client->request('GET', '/signup/verify');
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $token = self::getContainer()->get(PublicSignupToken::class)->issue('signup-rate@example.test', 'Synthetic Rate', 'en');
        $signupIp = self::getContainer()->get('limiter.zfacture_signup_ip')->create(hash('sha256', '203.0.113.50'));
        $signupIp->consume(10);
        $fields = ['_token' => $csrf, 'token' => $token, 'password' => 'short', 'confirm_password' => 'short'];
        for ($i = 0; $i < 12; ++$i) {
            $client->request('POST', '/signup/verify', $fields);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-signup-error="password"]');
        }
        $crawler = $client->request('POST', '/signup/verify', $fields);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-signup-error="rate"]');
        self::assertSame($token, $crawler->filter('#signup-token')->attr('value'));
        self::assertNull(self::getContainer()->get(EntityManagerInterface::class)->getRepository(User::class)->findOneBy(['email' => 'signup-rate@example.test']));
    }

    public function testPublicSignupVerificationIsolatedPendingWorkspaceAndReplayProtection(): void
    {
        self::ensureKernelShutdown();
        $client = self::createClient();
        $client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/forgot-password"]');
        self::assertSelectorExists('a[href="/register"]');
        $client->request('GET', '/register');
        self::assertResponseRedirects('/signup');
        $client->request('GET', '/register?invitation=invalid');
        self::assertResponseStatusCodeSame(404);

        // Verification GET never creates records, regardless of link prefetch.
        $selector = self::getContainer()->get(CompanySelector::class);
        $selector->reset();
        $service = self::getContainer()->get(PublicSignupToken::class);
        $token = $service->issue('signup-test@example.test', 'Synthetic Signup Company', 'fr');
        $reservedToken = $service->issue('reserved-owner@example.test', 'Reserved Owner', 'en');
        self::assertNull($service->verify($token . 'x'));
        $client->request('GET', '/signup/verify');
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertNull($em->getRepository(User::class)->findOneBy(['email' => 'signup-test@example.test']));
        $crawler = $client->getCrawler();
        $csrf = $crawler->filter('input[name="_token"]')->attr('value');
        $fields = ['_token' => $csrf, 'password' => 'V3ry-Strong-Unique#2027', 'confirm_password' => 'V3ry-Strong-Unique#2027'];
        $client->request('POST', '/signup/verify', $fields + ['token' => $reservedToken]);
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertNull($em->getRepository(User::class)->findOneBy(['email' => 'reserved-owner@example.test']));

        $client->request('POST', '/signup/verify', $fields + ['token' => $token]);
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::getContainer()->get(CompanySelector::class)->reset();
        $user = $em->getRepository(User::class)->findOneBy(['email' => 'signup-test@example.test']);
        self::assertInstanceOf(User::class, $user);
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertTrue($user->isVerified());
        self::assertCount(1, $user->getCompanies());
        $company = $user->getCompanies()->first();
        self::assertInstanceOf(Company::class, $company);
        self::assertSame('CAD', $company->currency);
        self::assertSame(CompanyAccessStatus::Pending, $company->getAccessStatus());
        self::assertFalse($company->getId()->equals($this->company->getId()));
        self::assertCount(1, $company->getUsers());
        self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, $fields['password']));

        $id = $user->getId();
        $companyId = $company->getId();
        $client->request('POST', '/signup/verify', $fields + ['token' => $token]);
        self::assertResponseIsSuccessful();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = $em->find(User::class, $id);
        self::assertCount(1, $user->getCompanies());
        self::assertSame($companyId->toString(), $user->getCompanies()->first()->getId()->toString());

        $client->loginUser($user);
        $client->request('GET', '/select-company/' . $companyId);
        $client->request('GET', '/dashboard');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/invoices/create');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/platform/access');
        self::assertResponseStatusCodeSame(403);
        $client->request('GET', '/users/invite');
        self::assertResponseStatusCodeSame(404);
        // The pending account cannot change its email through crafted profile submissions.
        $client->request('POST', '/profile/edit', ['profile' => ['email' => 'reserved-owner@example.test']]);
        self::assertResponseStatusCodeSame(403);
        // Account recovery remains available in every restricted workspace;
        // this is not a billing permission or access bypass.
        foreach ([CompanyAccessStatus::Pending, CompanyAccessStatus::Suspended, CompanyAccessStatus::Expired] as $status) {
            $em = self::getContainer()->get(EntityManagerInterface::class);
            $restricted = $em->find(Company::class, $companyId);
            $restricted->setAccessStatus($status);
            $em->flush();
            $client->request('GET', '/forgot-password/recover?lang=fr');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('input[name="token"]');
            self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
            $client->request('GET', '/dashboard');
            self::assertResponseStatusCodeSame(403);
        }

        // Simulate owner activation only on this disposable fixture, then check the existing form.
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $active = $em->find(Company::class, $companyId);
        $active->activateAnnual(new \DateTimeImmutable('now'), 'SYNTHETIC-TEST');
        $em->flush();
        $client->request('GET', '/profile/edit');
        self::assertResponseIsSuccessful();
        $form = self::getContainer()->get('form.factory')->create(\SolidInvoice\UserBundle\Form\Type\ProfileType::class);
        self::assertTrue($form->get('email')->isDisabled());
        $client->request('POST', '/profile/edit', ['profile' => ['email' => 'reserved-owner@example.test']]);
        self::assertResponseStatusCodeSame(403);
        $reloaded = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);
        self::assertSame('signup-test@example.test', $reloaded->getEmail());
    }
}
