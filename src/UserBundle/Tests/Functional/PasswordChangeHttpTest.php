<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\InstallBundle\Test\EnsureApplicationInstalled;
use SolidInvoice\UserBundle\Entity\User;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class PasswordChangeHttpTest extends WebTestCase
{
    use EnsureApplicationInstalled;

    public function testExistingShortPasswordCanLoginAndCurrentPasswordAndCsrfProtectChange(): void
    {
        $old = 'oldPass1';
        $new = 'twelve words';
        $user = (new User())->setEmail('change-password-fixture@example.test')->setRoles(['ROLE_USER'])->setEnabled(true)->setVerified(true);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, $old));
        $this->company->addUser($user);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->persist($user);
        $em->flush();
        $id = $user->getId();
        $companyId = $this->company->getId();

        self::ensureKernelShutdown();
        $client = self::createClient();
        $crawler = $client->request('GET', '/login');
        $form = $crawler->filter('form')->first()->form(['_username' => 'change-password-fixture@example.test', '_password' => $old]);
        $client->submit($form);
        self::assertResponseRedirects();
        $client->request('GET', '/select-company/' . $companyId);
        $crawler = $client->request('GET', '/profile/change-password');
        self::assertResponseIsSuccessful();
        $csrf = $crawler->filter('input[name="change_password[_token]"]')->attr('value');

        foreach ([
            ['wrong', $new, $new, $csrf],
            [$old, 'short', 'short', $csrf],
            [$old, $new, 'different phrase', $csrf],
            [$old, $new, $new, 'invalid-csrf'],
        ] as [$current, $first, $second, $token]) {
            $client->request('POST', '/profile/change-password', ['change_password' => [
                '_token' => $token,
                'currentPassword' => $current,
                'plainPassword' => ['first' => $first, 'second' => $second],
            ]]);
            self::assertFalse($client->getResponse()->isRedirection());
            $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);
            self::assertTrue(self::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($fresh, $old));
        }

        $client->request('POST', '/profile/change-password', ['change_password' => [
            '_token' => $csrf,
            'currentPassword' => $old,
            'plainPassword' => ['first' => $new, 'second' => $new],
        ]]);
        self::assertResponseRedirects('/profile');
        $fresh = self::getContainer()->get(EntityManagerInterface::class)->find(User::class, $id);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($hasher->isPasswordValid($fresh, $new));
        self::assertFalse($hasher->isPasswordValid($fresh, $old));
    }
}
