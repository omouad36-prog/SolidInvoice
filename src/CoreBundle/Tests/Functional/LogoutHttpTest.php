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

namespace SolidInvoice\CoreBundle\Tests\Functional;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\Attributes\After;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class LogoutHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    private array $commercialAccessEnvironment = [];

    #[Before(priority: 200)]
    public function enableCommercialAccess(): void
    {
        self::ensureKernelShutdown();
        $key = 'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT';
        $this->commercialAccessEnvironment = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
        $_SERVER[$key] = $_ENV[$key] = '1';
    }

    #[After]
    public function restoreCommercialAccess(): void
    {
        $key = 'SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT';
        [$server, $env] = $this->commercialAccessEnvironment;
        if ($server === null) { unset($_SERVER[$key]); } else { $_SERVER[$key] = $server; }
        if ($env === null) { unset($_ENV[$key]); } else { $_ENV[$key] = $env; }
    }

    public static function accessStatuses(): iterable
    {
        yield 'pending workspace' => [false, 403];
        yield 'active workspace' => [true, 200];
    }

    #[DataProvider('accessStatuses')]
    public function testActualLogoutFormClearsSessionAndReturnsToLogin(bool $active, int $workspaceStatus): void
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $user = (new User())
            ->setEmail('logout-' . ($active ? 'active' : 'pending') . '@example.invalid')
            ->setPassword('$2y$10$dummyhashfortestingonly123456789012345678901234567890')
            ->setEnabled(true)
            ->setVerified(true)
            ->setRoles(['ROLE_USER']);
        $company = new Company();
        $company->setName('Synthetic logout test');
        $company->currency = 'CAD';
        if ($active) {
            $company->activateAnnual(new DateTimeImmutable('now'), 'SYNTHETIC-LOGOUT');
        }
        $company->addUser($user);
        $em->persist($user);
        $em->persist($company);
        $em->flush();
        self::getContainer()->get(CompanySelector::class)->reset();

        $browser->loginUser($user);
        $browser->request('GET', '/select-company/' . $company->getId());
        $page = $browser->request('GET', '/dashboard');
        self::assertResponseStatusCodeSame($workspaceStatus);

        // A bare logout navigation must remain rejected by the CSRF-protected firewall.
        $browser->request('GET', '/logout');
        self::assertResponseStatusCodeSame(403);
        $page = $browser->request('GET', '/dashboard');
        self::assertResponseStatusCodeSame($workspaceStatus);

        // Submit the actual same-origin browser form, for both restricted and normal navigation.
        $form = $page->filter('form[action*="/logout"]')->first()->form();
        self::assertSame('POST', $form->getMethod());
        self::assertNotEmpty($form->getValues()['_csrf_token'] ?? null);
        $origin = $browser->getRequest()->getSchemeAndHttpHost();
        $browser->submit($form, [], ['HTTP_ORIGIN' => $origin]);
        self::assertResponseRedirects();
        self::assertSame('/login', parse_url((string) $browser->getResponse()->headers->get('Location'), PHP_URL_PATH));
        $browser->followRedirect();
        self::assertResponseIsSuccessful();

        $browser->request('GET', '/dashboard');
        self::assertResponseRedirects();
        self::assertSame('/login', parse_url((string) $browser->getResponse()->headers->get('Location'), PHP_URL_PATH));
    }
}
