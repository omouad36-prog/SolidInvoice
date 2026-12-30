<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Tests\Functional;

use DateTimeImmutable;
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
    }
}
