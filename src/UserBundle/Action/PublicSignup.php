<?php

declare(strict_types=1);

namespace SolidInvoice\UserBundle\Action;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\CoreBundle\Company\DefaultData;
use SolidInvoice\CoreBundle\Entity\Company;
use SolidInvoice\CoreBundle\Security\PlatformOwnerChecker;
use SolidInvoice\MailerBundle\Service\CentralizedEmailPolicy;
use SolidInvoice\SettingsBundle\Entity\Setting;
use SolidInvoice\UserBundle\Entity\User;
use SolidInvoice\UserBundle\Enum\UserSettingType;
use SolidInvoice\UserBundle\Repository\UserSettingRepository;
use SolidInvoice\UserBundle\Security\PublicSignupToken;
use SolidWorx\Toggler\ToggleInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PublicSignup extends AbstractController
{
    public function __construct(
        private readonly PublicSignupToken $tokens,
        private readonly EntityManagerInterface $em,
        private readonly CompanySelector $selector,
        private readonly DefaultData $defaultData,
        private readonly UserSettingRepository $settings,
        private readonly PlatformOwnerChecker $ownerChecker,
        private readonly UserPasswordHasherInterface $hasher,
        private readonly MailerInterface $mailer,
        private readonly CentralizedEmailPolicy $mailPolicy,
        private readonly LoggerInterface $logger,
        private readonly TranslatorInterface $translator,
        private readonly ValidatorInterface $validator,
        private readonly ToggleInterface $toggle,
        #[Autowire(service: 'limiter.zfacture_signup_ip')] private readonly RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.zfacture_signup_email')] private readonly RateLimiterFactory $emailLimiter,
        #[Autowire('%env(bool:SOLIDINVOICE_PUBLIC_SIGNUP_V1)%')] private readonly bool $enabled,
        #[Autowire('%env(SOLIDINVOICE_APPLICATION_URL)%')] private readonly string $applicationUrl,
        #[Autowire('%kernel.environment%')] private readonly string $environment,
        #[Autowire('%env(bool:SOLIDINVOICE_COMMERCIAL_ACCESS_ENFORCEMENT)%')] private readonly bool $commercialEnforcement,
    ) {
    }

    public function request(Request $request): Response
    {
        $this->checkEnabled();
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('_dashboard');
        }

        if ($request->isMethod('POST')) {
            $email = mb_strtolower(trim($request->request->getString('email')));
            $company = trim($request->request->getString('company'));
            $locale = $request->request->getString('locale') === 'en' ? 'en' : 'fr';
            if (! $this->isCsrfTokenValid('public_signup', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $ipOk = $this->ipLimiter->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume()->isAccepted();
            $emailOk = $this->emailLimiter->create(hash('sha256', $email))->consume()->isAccepted();
            if ($ipOk && $emailOk && $this->validIdentity($email, $company) && ! $this->emailUnavailable($email) && $this->mailPolicy->isReadyToSend()) {
                $base = rtrim($this->applicationUrl, '/');
                $parts = parse_url($base);
                if (is_array($parts) && isset($parts['host']) && ! isset($parts['user']) && ! isset($parts['pass']) && ! isset($parts['query']) && ! isset($parts['fragment'])
                    && (($parts['scheme'] ?? '') === 'https' || ($this->environment === 'test' && ($parts['scheme'] ?? '') === 'http'))
                    && ($parts['path'] ?? '') === '') {
                    $token = $this->tokens->issue($email, $company, $locale);
                    // Fragment is not transmitted in HTTP access logs or referrers. The
                    // verification page explicitly POSTs it with a CSRF token.
                    $link = $base . '/signup/verify#' . $token;
                    try {
                        $this->mailer->send((new Email())->to($email)
                            ->subject($this->translator->trans('signup.email.subject', [], 'email', $locale))
                            ->text($this->translator->trans('signup.email.body', ['%link%' => $link], 'email', $locale)));
                    } catch (\Throwable) {
                        $this->logger->warning('Signup verification email delivery failed.');
                    }
                }
            }

            // All attempts, including existing/reserved email, rate limits and mail
            // failures, have the same response and never expose account existence.
            return $this->render('@SolidInvoiceUser/Security/public_signup.html.twig', ['stage' => 'sent']);
        }

        return $this->render('@SolidInvoiceUser/Security/public_signup.html.twig', ['stage' => 'request']);
    }

    public function verify(Request $request): Response
    {
        $this->checkEnabled();
        if ($this->getUser() !== null) {
            return $this->redirectToRoute('_dashboard');
        }

        if ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid('public_signup_verify', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $payload = $this->tokens->verify($request->request->getString('token'));
            $password = $request->request->getString('password');
            if ($payload !== null && $this->validIdentity($payload['email'], $payload['company'])
                && ! $this->emailUnavailable($payload['email'])
                && $this->ipLimiter->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume()->isAccepted()
                && $request->request->getString('confirm_password') === $password
                && count($this->validator->validate($password, [new Assert\Length(min: 12, max: 4096), new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM)])) === 0) {
                try {
                    $this->em->wrapInTransaction(function () use ($payload, $password): void {
                        $company = (new Company())->setName($payload['company']);
                        $company->currency = 'CAD';
                        $user = (new User())->setEmail($payload['email'])->setRoles(['ROLE_USER'])->setEnabled(true)->setVerified(true);
                        $user->setPassword($this->hasher->hashPassword($user, $password));
                        $company->addUser($user);
                        $this->em->persist($company);
                        $this->em->persist($user);
                        $this->em->flush();
                        $this->selector->switchCompany($company->getId());
                        if (! $this->em->getRepository(Setting::class)->findOneBy(['key' => 'system/company/currency'])) {
                            ($this->defaultData)($company, ['currency' => 'CAD']);
                        }
                        $this->settings->saveSetting($user, UserSettingType::Locale, $payload['locale']);
                        $this->settings->saveSetting($user, UserSettingType::OnboardComplete, 'true');
                    });
                    $this->selector->reset();

                    // No login session is created by following or prefetching a link.
                    return $this->render('@SolidInvoiceUser/Security/public_signup.html.twig', ['stage' => 'complete']);
                } catch (UniqueConstraintViolationException) {
                    // A concurrent verification can create this email only once.
                    $this->selector->reset();
                }
            }

            return $this->render('@SolidInvoiceUser/Security/public_signup.html.twig', ['stage' => 'verify', 'error' => true, 'token' => $request->request->getString('token')]);
        }

        return $this->render('@SolidInvoiceUser/Security/public_signup.html.twig', ['stage' => 'verify']);
    }

    private function checkEnabled(): void
    {
        if (! $this->enabled || ! $this->commercialEnforcement || ! $this->toggle->isActive('allow_registration')) {
            throw $this->createNotFoundException();
        }
    }

    private function validIdentity(string $email, string $company): bool
    {
        return strlen($email) <= 255 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && mb_strlen($company) >= 2 && mb_strlen($company) <= 45;
    }

    private function emailUnavailable(string $email): bool
    {
        // Anonymous public signup must never inherit a stale tenant filter.
        $this->selector->reset();
        $prospective = (new User())->setEmail($email)->setRoles(['ROLE_USER']);
        if ($this->ownerChecker->isPlatformOwner($prospective)) {
            return true;
        }

        return $this->em->getRepository(User::class)->createQueryBuilder('u')
            ->where('LOWER(u.email) = :email')->setParameter('email', $email)->setMaxResults(1)
            ->getQuery()->getOneOrNullResult() !== null;
    }
}
